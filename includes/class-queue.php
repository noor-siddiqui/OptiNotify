<?php
/**
 * Chained background queue, exponential backoff retries, stale pruning, and retention purge.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates asynchronous campaign dispatch via Action Scheduler (with WP-Cron fallback).
 */
final class Queue {

	/**
	 * Action Scheduler group name for all OptiNotify background jobs.
	 */
	private const ACTION_GROUP = 'optinotify';

	/**
	 * Action hook for processing a single cursor batch of a campaign.
	 */
	public const HOOK_PROCESS_BATCH = 'optinotify_process_batch';

	/**
	 * Action hook for retrying a single retryable subscriber delivery.
	 */
	public const HOOK_PROCESS_RETRY = 'optinotify_process_retry';

	/**
	 * Daily recurring action hook for purging expired analytics events.
	 */
	public const HOOK_PURGE_EVENTS = 'optinotify_purge_events';

	/**
	 * Non-autoloaded option storing per-campaign cursor snapshots.
	 */
	private const CURSORS_OPTION = 'optinotify_campaign_cursors';

	/**
	 * Default subscriber batch size when not configured in settings.
	 */
	private const DEFAULT_BATCH_SIZE = 50;

	/**
	 * Maximum allowed subscriber batch size per worker run.
	 */
	private const MAX_BATCH_SIZE = 100;

	/**
	 * Maximum concurrent HTTP requests per FCM_V1::send_batch() call.
	 */
	private const BATCH_CONCURRENCY = 20;

	/**
	 * Default analytics event retention window in days.
	 */
	private const DEFAULT_RETENTION_DAYS = 90;

	/**
	 * Maximum retry attempts for retryable FCM errors (429 / 5xx / network).
	 */
	private const MAX_RETRY_ATTEMPTS = 3;

	/**
	 * Exponential backoff delays in seconds keyed by retry attempt number.
	 *
	 * @var array<int, int>
	 */
	private const RETRY_DELAYS = array(
		1 => 60,
		2 => 300,
		3 => 900,
	);

	/**
	 * Register queue worker hooks and daily event retention scheduling.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::HOOK_PROCESS_BATCH, array( __CLASS__, 'process_batch' ), 10, 1 );
		add_action( self::HOOK_PROCESS_RETRY, array( __CLASS__, 'process_retry' ), 10, 3 );
		add_action( self::HOOK_PURGE_EVENTS, array( __CLASS__, 'purge_old_events' ), 10, 0 );
		add_action( 'init', array( __CLASS__, 'ensure_purge_scheduled' ) );
	}

	/**
	 * Ensure the daily event retention purge job is scheduled.
	 *
	 * @return void
	 */
	public static function ensure_purge_scheduled(): void {
		if ( function_exists( 'as_next_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( false === as_next_scheduled_action( self::HOOK_PURGE_EVENTS, array(), self::ACTION_GROUP ) ) {
				as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::HOOK_PURGE_EVENTS, array(), self::ACTION_GROUP );
			}
			return;
		}

		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) ) {
			if ( false === wp_next_scheduled( self::HOOK_PURGE_EVENTS ) ) {
				wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::HOOK_PURGE_EVENTS );
			}
		}
	}

	/**
	 * Queue a campaign for immediate background dispatch or schedule it for a future UTC time.
	 *
	 * @param int         $campaign_id  Campaign ID.
	 * @param string|null $scheduled_at Optional UTC datetime string (e.g. 'Y-m-d H:i:s').
	 * @return bool True on success, false if campaign does not exist or cannot be queued.
	 */
	public static function enqueue_campaign( int $campaign_id, ?string $scheduled_at = null ): bool {
		$campaign = self::get_campaign( $campaign_id );
		if ( null === $campaign ) {
			return false;
		}

		$status = (string) ( $campaign['status'] ?? '' );
		if ( ! in_array( $status, array( 'draft', 'scheduled' ), true ) ) {
			return false;
		}

		if ( 'scheduled' === $status ) {
			self::unschedule_batch_actions( $campaign_id );
		}

		$timestamp = self::parse_future_utc_timestamp( $scheduled_at );

		if ( null !== $timestamp ) {
			$updated = self::update_campaign_fields(
				$campaign_id,
				array(
					'status'       => 'scheduled',
					'scheduled_at' => gmdate( 'Y-m-d H:i:s', $timestamp ),
				),
				array( '%s', '%s' )
			);

			if ( ! $updated ) {
				return false;
			}

			self::schedule_single( $timestamp, self::HOOK_PROCESS_BATCH, array( $campaign_id ) );
			return true;
		}

		$updated = self::update_campaign_fields(
			$campaign_id,
			array( 'status' => 'queued' ),
			array( '%s' )
		);

		if ( ! $updated ) {
			return false;
		}

		self::enqueue_async( self::HOOK_PROCESS_BATCH, array( $campaign_id ) );
		return true;
	}

	/**
	 * Pause an active, queued, or scheduled campaign while preserving its cursor snapshot.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool True when transitioned to paused, false otherwise.
	 */
	public static function pause_campaign( int $campaign_id ): bool {
		$campaign = self::get_campaign( $campaign_id );
		if ( null === $campaign ) {
			return false;
		}

		$status = (string) ( $campaign['status'] ?? '' );
		if ( ! in_array( $status, array( 'queued', 'sending', 'scheduled' ), true ) ) {
			return false;
		}

		$updated = self::update_campaign_fields(
			$campaign_id,
			array( 'status' => 'paused' ),
			array( '%s' )
		);

		if ( ! $updated ) {
			return false;
		}

		self::unschedule_batch_actions( $campaign_id );
		return true;
	}

	/**
	 * Resume a paused campaign from its preserved cursor snapshot.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool True when transitioned back to queued, false otherwise.
	 */
	public static function resume_campaign( int $campaign_id ): bool {
		$campaign = self::get_campaign( $campaign_id );
		if ( null === $campaign ) {
			return false;
		}

		if ( 'paused' !== (string) ( $campaign['status'] ?? '' ) ) {
			return false;
		}

		$updated = self::update_campaign_fields(
			$campaign_id,
			array( 'status' => 'queued' ),
			array( '%s' )
		);

		if ( ! $updated ) {
			return false;
		}

		self::enqueue_async( self::HOOK_PROCESS_BATCH, array( $campaign_id ) );
		return true;
	}

	/**
	 * Cancel a campaign, unschedule pending batch actions, and clear its cursor snapshot.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool True when transitioned to cancelled, false otherwise.
	 */
	public static function cancel_campaign( int $campaign_id ): bool {
		$campaign = self::get_campaign( $campaign_id );
		if ( null === $campaign ) {
			return false;
		}

		$status = (string) ( $campaign['status'] ?? '' );
		if ( in_array( $status, array( 'completed', 'cancelled' ), true ) ) {
			return false;
		}

		$updated = self::update_campaign_fields(
			$campaign_id,
			array( 'status' => 'cancelled' ),
			array( '%s' )
		);

		if ( ! $updated ) {
			return false;
		}

		self::unschedule_batch_actions( $campaign_id );
		self::clear_cursor( $campaign_id );
		return true;
	}

	/**
	 * Process a single cursor batch for a campaign and chain the next batch until complete.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return void
	 */
	public static function process_batch( int $campaign_id ): void {
		global $wpdb;

		$campaign = self::get_campaign( $campaign_id );
		if ( null === $campaign ) {
			return;
		}

		$status = (string) ( $campaign['status'] ?? '' );
		if ( ! in_array( $status, array( 'queued', 'sending', 'scheduled' ), true ) ) {
			return;
		}

		$cursor = self::get_or_init_cursor( $campaign_id );

		if ( in_array( $status, array( 'queued', 'scheduled' ), true ) ) {
			self::update_campaign_fields(
				$campaign_id,
				array( 'status' => 'sending' ),
				array( '%s' )
			);
		}

		if ( $cursor['max_subscriber_id'] <= 0 || $cursor['last_subscriber_id'] >= $cursor['max_subscriber_id'] ) {
			self::complete_campaign( $campaign_id );
			return;
		}

		$settings          = self::get_settings();
		$batch_size        = self::get_batch_size( $settings );
		$subscribers_table = $wpdb->prefix . 'optinotify_subscribers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from $wpdb->prefix.
				"SELECT id, token_encrypted, topics FROM {$subscribers_table} WHERE status = 'active' AND id > %d AND id <= %d ORDER BY id ASC LIMIT %d",
				$cursor['last_subscriber_id'],
				$cursor['max_subscriber_id'],
				$batch_size
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			self::complete_campaign( $campaign_id );
			return;
		}

		$target_topics = self::decode_topics( (string) ( $campaign['target_topics'] ?? '[]' ) );
		$new_last_id   = $cursor['last_subscriber_id'];
		$items         = array();
		$queued_count  = 0;
		$sent_count    = 0;
		$failed_count  = 0;

		foreach ( $rows as $row ) {
			$subscriber_id = (int) ( $row['id'] ?? 0 );
			if ( $subscriber_id <= 0 ) {
				continue;
			}

			if ( $subscriber_id > $new_last_id ) {
				$new_last_id = $subscriber_id;
			}

			$subscriber_topics = self::decode_topics( (string) ( $row['topics'] ?? '[]' ) );
			if ( ! self::subscriber_matches_topics( $subscriber_topics, $target_topics ) ) {
				continue;
			}

			$decrypted = Crypto::decrypt( (string) ( $row['token_encrypted'] ?? '' ) );
			if ( is_wp_error( $decrypted ) ) {
				++$queued_count;
				++$failed_count;
				self::log_event( $campaign_id, $subscriber_id, 'failed', $decrypted->get_error_code() );
				continue;
			}

			$item = self::build_batch_item( $campaign, $subscriber_id, $decrypted, $settings );
			if ( null === $item ) {
				++$queued_count;
				++$failed_count;
				self::log_event( $campaign_id, $subscriber_id, 'failed', 'MALFORMED_PAYLOAD' );
				continue;
			}

			++$queued_count;
			$items[] = $item;
		}

		if ( ! empty( $items ) ) {
			$results = FCM_V1::send_batch( $items, self::BATCH_CONCURRENCY );

			foreach ( $items as $item ) {
				$subscriber_id = $item['subscriber_id'];
				$result        = $results[ $subscriber_id ] ?? array(
					'status'     => 'failed',
					'error_code' => 'MISSING_RESULT',
				);

				$outcome = self::handle_delivery_result( $campaign_id, $subscriber_id, $result, 0 );
				if ( 'sent' === $outcome ) {
					++$sent_count;
				} elseif ( 'failed' === $outcome ) {
					++$failed_count;
				}
			}
		}

		if ( $queued_count > 0 || $sent_count > 0 || $failed_count > 0 ) {
			self::increment_campaign_counters( $campaign_id, $queued_count, $sent_count, $failed_count );
		}

		$cursor['last_subscriber_id'] = $new_last_id;
		self::save_cursor( $campaign_id, $cursor );

		if ( count( $rows ) < $batch_size || $new_last_id >= $cursor['max_subscriber_id'] ) {
			self::complete_campaign( $campaign_id );
			return;
		}

		self::enqueue_async( self::HOOK_PROCESS_BATCH, array( $campaign_id ) );
	}

	/**
	 * Retry sending a single campaign notification to one subscriber.
	 *
	 * Never accepts raw device tokens in queue arguments; decrypts on demand.
	 *
	 * @param int $campaign_id   Campaign ID.
	 * @param int $subscriber_id Subscriber ID.
	 * @param int $attempt       Current retry attempt number (1..3).
	 * @return void
	 */
	public static function process_retry( int $campaign_id, int $subscriber_id, int $attempt ): void {
		global $wpdb;

		$campaign = self::get_campaign( $campaign_id );
		if ( null === $campaign ) {
			return;
		}

		$status = (string) ( $campaign['status'] ?? '' );
		if ( in_array( $status, array( 'paused', 'cancelled' ), true ) ) {
			return;
		}

		$subscribers_table = $wpdb->prefix . 'optinotify_subscribers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$subscriber = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from $wpdb->prefix.
				"SELECT id, token_encrypted, status FROM {$subscribers_table} WHERE id = %d AND status = 'active'",
				$subscriber_id
			),
			ARRAY_A
		);

		if ( ! is_array( $subscriber ) ) {
			return;
		}

		$decrypted = Crypto::decrypt( (string) ( $subscriber['token_encrypted'] ?? '' ) );
		if ( is_wp_error( $decrypted ) ) {
			self::log_event( $campaign_id, $subscriber_id, 'failed', $decrypted->get_error_code() );
			self::increment_campaign_counters( $campaign_id, 0, 0, 1 );
			return;
		}

		$item = self::build_batch_item( $campaign, $subscriber_id, $decrypted, self::get_settings() );
		if ( null === $item ) {
			self::log_event( $campaign_id, $subscriber_id, 'failed', 'MALFORMED_PAYLOAD' );
			self::increment_campaign_counters( $campaign_id, 0, 0, 1 );
			return;
		}

		$results = FCM_V1::send_batch( array( $item ), 1 );
		$result  = $results[ $subscriber_id ] ?? array(
			'status'     => 'failed',
			'error_code' => 'MISSING_RESULT',
		);

		$outcome = self::handle_delivery_result( $campaign_id, $subscriber_id, $result, $attempt );
		if ( 'sent' === $outcome ) {
			self::increment_campaign_counters( $campaign_id, 0, 1, 0 );
		} elseif ( 'failed' === $outcome ) {
			self::increment_campaign_counters( $campaign_id, 0, 0, 1 );
		}
	}

	/**
	 * Delete analytics events older than the configured retention_days window.
	 *
	 * A retention_days value of 0 disables automatic purging.
	 *
	 * @return int Number of deleted event rows.
	 */
	public static function purge_old_events(): int {
		global $wpdb;

		$settings       = self::get_settings();
		$retention_days = isset( $settings['retention_days'] ) ? (int) $settings['retention_days'] : self::DEFAULT_RETENTION_DAYS;

		if ( $retention_days <= 0 ) {
			return 0;
		}

		$cutoff       = gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * DAY_IN_SECONDS ) );
		$events_table = $wpdb->prefix . 'optinotify_events';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from $wpdb->prefix.
				"DELETE FROM {$events_table} WHERE created_at < %s",
				$cutoff
			)
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Match a subscriber's topic slugs against campaign target topics using OR logic.
	 *
	 * An empty target topic list matches every active subscriber.
	 *
	 * @param array<int, string> $subscriber_topics Subscriber topic slugs.
	 * @param array<int, string> $target_topics     Campaign target topic slugs.
	 * @return bool True if the subscriber matches the campaign audience.
	 */
	public static function subscriber_matches_topics( array $subscriber_topics, array $target_topics ): bool {
		$targets = self::normalize_topic_list( $target_topics );
		if ( empty( $targets ) ) {
			return true;
		}

		$subscribed = self::normalize_topic_list( $subscriber_topics );
		if ( empty( $subscribed ) ) {
			return false;
		}

		return ! empty( array_intersect( $subscribed, $targets ) );
	}

	/**
	 * Handle a single FCM_V1 delivery result (log events, prune stale tokens, or schedule retry).
	 *
	 * @param int                  $campaign_id   Campaign ID.
	 * @param int                  $subscriber_id Subscriber ID.
	 * @param array<string, mixed> $result        Classified FCM_V1 result array.
	 * @param int                  $attempt       Current retry attempt (0 for initial batch send).
	 * @return string One of 'sent', 'failed', or 'retry_scheduled'.
	 */
	private static function handle_delivery_result( int $campaign_id, int $subscriber_id, array $result, int $attempt ): string {
		$status     = (string) ( $result['status'] ?? 'failed' );
		$error_code = (string) ( $result['error_code'] ?? '' );

		if ( 'sent' === $status ) {
			self::log_event( $campaign_id, $subscriber_id, 'sent', '' );
			return 'sent';
		}

		if ( 'stale' === $status ) {
			self::mark_subscriber_stale( $subscriber_id );
			self::log_event( $campaign_id, $subscriber_id, 'failed', $error_code );
			return 'failed';
		}

		if ( 'retryable' === $status && $attempt < self::MAX_RETRY_ATTEMPTS ) {
			$next_attempt = max( 1, $attempt + 1 );
			$delay        = self::RETRY_DELAYS[ $next_attempt ] ?? self::RETRY_DELAYS[ self::MAX_RETRY_ATTEMPTS ];
			self::schedule_single(
				time() + $delay,
				self::HOOK_PROCESS_RETRY,
				array( $campaign_id, $subscriber_id, $next_attempt )
			);
			return 'retry_scheduled';
		}

		self::log_event( $campaign_id, $subscriber_id, 'failed', $error_code );
		return 'failed';
	}

	/**
	 * Build and strictly validate an FCM_V1 batch item.
	 *
	 * Rejects malformed tokens, empty titles/bodies, or invalid URLs so FCM does not
	 * respond with 400 INVALID_ARGUMENT and wrongly prune active subscribers as stale.
	 *
	 * @param array<string, mixed> $campaign      Campaign database row.
	 * @param int                  $subscriber_id Subscriber ID.
	 * @param string               $raw_token     Decrypted FCM device token.
	 * @param array<string, mixed> $settings      Plugin settings array.
	 * @return array{subscriber_id: int, token: string, message_data: array<string, mixed>}|null Validated batch item or null.
	 */
	private static function build_batch_item( array $campaign, int $subscriber_id, string $raw_token, array $settings ): ?array {
		$token      = trim( $raw_token );
		$title      = trim( (string) ( $campaign['title'] ?? '' ) );
		$body       = trim( (string) ( $campaign['body'] ?? '' ) );
		$target_url = trim( (string) ( $campaign['target_url'] ?? '' ) );

		if ( '' === $token || '' === $title || '' === $body || ! self::is_valid_http_url( $target_url ) ) {
			return null;
		}

		$campaign_id = (int) ( $campaign['id'] ?? 0 );
		$image_url   = trim( (string) ( $campaign['image_url'] ?? '' ) );
		$icon_url    = trim( (string) ( $settings['notification_icon'] ?? '' ) );
		$badge_url   = trim( (string) ( $settings['notification_badge'] ?? '' ) );

		return array(
			'subscriber_id' => $subscriber_id,
			'token'         => $token,
			'message_data'  => array(
				'title'         => $title,
				'body'          => $body,
				'image'         => self::is_valid_http_url( $image_url ) ? $image_url : '',
				'target_url'    => $target_url,
				'campaign_id'   => $campaign_id,
				'subscriber_id' => $subscriber_id,
				'event_sig'     => Crypto::sign_event( $campaign_id, $subscriber_id ),
				'icon'          => self::is_valid_http_url( $icon_url ) ? $icon_url : '',
				'badge'         => self::is_valid_http_url( $badge_url ) ? $badge_url : '',
			),
		);
	}

	/**
	 * Load an existing campaign cursor snapshot or initialize one with MAX(id).
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array{last_subscriber_id: int, max_subscriber_id: int}
	 */
	private static function get_or_init_cursor( int $campaign_id ): array {
		global $wpdb;

		$cursors = self::get_all_cursors();
		if ( isset( $cursors[ $campaign_id ] ) && is_array( $cursors[ $campaign_id ] ) ) {
			return array(
				'last_subscriber_id' => max( 0, (int) ( $cursors[ $campaign_id ]['last_subscriber_id'] ?? 0 ) ),
				'max_subscriber_id'  => max( 0, (int) ( $cursors[ $campaign_id ]['max_subscriber_id'] ?? 0 ) ),
			);
		}

		$subscribers_table = $wpdb->prefix . 'optinotify_subscribers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$max_id = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$subscribers_table}" );
		$cursor = array(
			'last_subscriber_id' => 0,
			'max_subscriber_id'  => max( 0, $max_id ),
		);

		self::save_cursor( $campaign_id, $cursor );
		return $cursor;
	}

	/**
	 * Retrieve all campaign cursor snapshots from the non-autoloaded option.
	 *
	 * @return array<int, array{last_subscriber_id: int, max_subscriber_id: int}>
	 */
	private static function get_all_cursors(): array {
		$cursors = get_option( self::CURSORS_OPTION, array() );
		return is_array( $cursors ) ? $cursors : array();
	}

	/**
	 * Persist a campaign cursor snapshot with autoload disabled.
	 *
	 * @param int                                                    $campaign_id Campaign ID.
	 * @param array{last_subscriber_id: int, max_subscriber_id: int} $cursor      Cursor bounds.
	 * @return void
	 */
	private static function save_cursor( int $campaign_id, array $cursor ): void {
		$cursors                 = self::get_all_cursors();
		$cursors[ $campaign_id ] = $cursor;
		update_option( self::CURSORS_OPTION, $cursors, false );
	}

	/**
	 * Remove a campaign's cursor entry once completed or cancelled.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return void
	 */
	private static function clear_cursor( int $campaign_id ): void {
		$cursors = self::get_all_cursors();
		if ( ! array_key_exists( $campaign_id, $cursors ) ) {
			return;
		}
		unset( $cursors[ $campaign_id ] );
		update_option( self::CURSORS_OPTION, $cursors, false );
	}

	/**
	 * Mark a campaign as completed and remove its cursor snapshot.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return void
	 */
	private static function complete_campaign( int $campaign_id ): void {
		self::update_campaign_fields(
			$campaign_id,
			array( 'status' => 'completed' ),
			array( '%s' )
		);
		self::clear_cursor( $campaign_id );
	}

	/**
	 * Fetch a single campaign row by ID.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array<string, mixed>|null Associative row or null when not found.
	 */
	private static function get_campaign( int $campaign_id ): ?array {
		global $wpdb;

		if ( $campaign_id <= 0 ) {
			return null;
		}

		$campaigns_table = $wpdb->prefix . 'optinotify_campaigns';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from $wpdb->prefix.
				"SELECT * FROM {$campaigns_table} WHERE id = %d",
				$campaign_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Update fields on a campaign row.
	 *
	 * @param int                  $campaign_id Campaign ID.
	 * @param array<string, mixed> $data        Column values to update.
	 * @param array<int, string>   $format      wpdb format specifiers matching $data.
	 * @return bool True on success, false on failure.
	 */
	private static function update_campaign_fields( int $campaign_id, array $data, array $format ): bool {
		global $wpdb;

		$campaigns_table = $wpdb->prefix . 'optinotify_campaigns';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$campaigns_table,
			$data,
			array( 'id' => $campaign_id ),
			$format,
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Atomically increment delivery counters on a campaign row.
	 *
	 * @param int $campaign_id  Campaign ID.
	 * @param int $queued_delta Increment for total_queued.
	 * @param int $sent_delta   Increment for total_sent.
	 * @param int $failed_delta Increment for total_failed.
	 * @return void
	 */
	private static function increment_campaign_counters( int $campaign_id, int $queued_delta, int $sent_delta, int $failed_delta ): void {
		global $wpdb;

		$campaigns_table = $wpdb->prefix . 'optinotify_campaigns';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from $wpdb->prefix.
				"UPDATE {$campaigns_table} SET total_queued = total_queued + %d, total_sent = total_sent + %d, total_failed = total_failed + %d WHERE id = %d",
				$queued_delta,
				$sent_delta,
				$failed_delta,
				$campaign_id
			)
		);
	}

	/**
	 * Mark a subscriber token as stale so future campaigns skip it.
	 *
	 * @param int $subscriber_id Subscriber ID.
	 * @return void
	 */
	private static function mark_subscriber_stale( int $subscriber_id ): void {
		global $wpdb;

		$subscribers_table = $wpdb->prefix . 'optinotify_subscribers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$subscribers_table,
			array( 'status' => 'stale' ),
			array( 'id' => $subscriber_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Record a delivery event in the optinotify_events table.
	 *
	 * @param int    $campaign_id   Campaign ID.
	 * @param int    $subscriber_id Subscriber ID.
	 * @param string $event_type    Event type ('sent', 'failed', etc.).
	 * @param string $error_code    Optional error code (max 64 chars).
	 * @return void
	 */
	private static function log_event( int $campaign_id, int $subscriber_id, string $event_type, string $error_code ): void {
		global $wpdb;

		$events_table = $wpdb->prefix . 'optinotify_events';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$events_table,
			array(
				'campaign_id'   => $campaign_id,
				'subscriber_id' => $subscriber_id,
				'event_type'    => substr( $event_type, 0, 20 ),
				'error_code'    => substr( $error_code, 0, 64 ),
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Enqueue an asynchronous background action via Action Scheduler (WP-Cron fallback).
	 *
	 * @param string            $hook Action hook name.
	 * @param array<int, mixed> $args Action arguments.
	 * @return void
	 */
	private static function enqueue_async( string $hook, array $args ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( $hook, $args, self::ACTION_GROUP );
			return;
		}

		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time(), $hook, $args );
		}
	}

	/**
	 * Schedule a one-off background action via Action Scheduler (WP-Cron fallback).
	 *
	 * @param int               $timestamp Unix UTC timestamp.
	 * @param string            $hook      Action hook name.
	 * @param array<int, mixed> $args      Action arguments.
	 * @return void
	 */
	private static function schedule_single( int $timestamp, string $hook, array $args ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $timestamp, $hook, $args, self::ACTION_GROUP );
			return;
		}

		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( $timestamp, $hook, $args );
		}
	}

	/**
	 * Unschedule pending batch actions for a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return void
	 */
	private static function unschedule_batch_actions( int $campaign_id ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_PROCESS_BATCH, array( $campaign_id ), self::ACTION_GROUP );
		}

		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::HOOK_PROCESS_BATCH, array( $campaign_id ) );
		}
	}

	/**
	 * Retrieve plugin settings array safely.
	 *
	 * @return array<string, mixed>
	 */
	private static function get_settings(): array {
		$settings = get_option( 'optinotify_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Resolve a safe positive batch size clamped to MAX_BATCH_SIZE.
	 *
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return int
	 */
	private static function get_batch_size( array $settings ): int {
		$raw = isset( $settings['batch_size'] ) ? (int) $settings['batch_size'] : self::DEFAULT_BATCH_SIZE;
		if ( $raw <= 0 ) {
			return self::DEFAULT_BATCH_SIZE;
		}

		return min( self::MAX_BATCH_SIZE, $raw );
	}

	/**
	 * Decode a JSON-encoded topics column into a list of strings.
	 *
	 * @param string $json Raw JSON string.
	 * @return array<int, string>
	 */
	private static function decode_topics( string $json ): array {
		if ( '' === $json ) {
			return array();
		}

		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		return self::normalize_topic_list( $decoded );
	}

	/**
	 * Normalize a list of topic slugs to unique non-empty trimmed strings.
	 *
	 * @param array<int|string, mixed> $topics Raw topic list.
	 * @return array<int, string>
	 */
	private static function normalize_topic_list( array $topics ): array {
		$normalized = array();

		foreach ( $topics as $topic ) {
			if ( ! is_string( $topic ) ) {
				continue;
			}
			$slug = trim( $topic );
			if ( '' !== $slug ) {
				$normalized[] = $slug;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Parse a scheduled_at datetime string and return its Unix timestamp only if in the future.
	 *
	 * @param string|null $scheduled_at UTC datetime string or null.
	 * @return int|null Future Unix timestamp or null.
	 */
	private static function parse_future_utc_timestamp( ?string $scheduled_at ): ?int {
		if ( null === $scheduled_at ) {
			return null;
		}

		$trimmed = trim( $scheduled_at );
		if ( '' === $trimmed ) {
			return null;
		}

		$has_tz    = (bool) preg_match( '/[zZ]|[+-]\d{2}:?\d{2}$/', $trimmed );
		$timestamp = strtotime( $has_tz ? $trimmed : $trimmed . ' UTC' );

		if ( false === $timestamp || $timestamp <= time() ) {
			return null;
		}

		return $timestamp;
	}

	/**
	 * Validate that a URL is a well-formed HTTP or HTTPS URL.
	 *
	 * @param string $url Candidate URL string.
	 * @return bool
	 */
	private static function is_valid_http_url( string $url ): bool {
		if ( '' === $url ) {
			return false;
		}

		if ( ! str_starts_with( $url, 'https://' ) && ! str_starts_with( $url, 'http://' ) ) {
			return false;
		}

		return false !== filter_var( $url, FILTER_VALIDATE_URL );
	}
}
