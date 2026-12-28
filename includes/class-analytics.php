<?php
/**
 * Analytics aggregation, HPOS-safe WooCommerce attribution, and CSV export.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tracks campaign KPIs, time-series metrics, error logs, HPOS-safe order attribution,
 * and formula-safe streaming CSV exports.
 */
final class Analytics {

	/**
	 * HttpOnly attribution cookie name set on notification click events.
	 */
	public const ATTR_COOKIE_NAME = 'optinotify_attr';

	/**
	 * HPOS-safe order meta key storing verified pending attribution captured at checkout.
	 */
	public const META_ATTR_PENDING = '_optinotify_attr_pending';

	/**
	 * HPOS-safe order meta key recording the attributed campaign ID once paid.
	 */
	public const META_ATTRIBUTED = '_optinotify_attributed';

	/**
	 * Admin-post nonce action used to authorize analytics CSV exports.
	 */
	public const CSV_NONCE_ACTION = 'optinotify_export_csv';

	/**
	 * Default attribution window in days.
	 */
	private const DEFAULT_ATTRIBUTION_WINDOW_DAYS = 7;

	/**
	 * Batch size used when streaming campaigns in CSV exports.
	 */
	private const CSV_EXPORT_CHUNK_SIZE = 200;

	/**
	 * CSV column headers for campaign analytics export.
	 *
	 * @var array<int, string>
	 */
	private const CSV_HEADERS = array(
		'id',
		'title',
		'campaign_type',
		'trigger_event',
		'status',
		'total_queued',
		'total_sent',
		'total_failed',
		'total_clicked',
		'ctr_percent',
		'total_revenue',
		'target_url',
		'utm_campaign',
		'scheduled_at',
		'created_at',
	);

	/**
	 * Register WooCommerce attribution hooks and the admin CSV export handler.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'handle_checkout_capture' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'handle_checkout_capture' ), 10, 1 );

		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'handle_order_paid_status' ), 10, 2 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'handle_order_paid_status' ), 10, 2 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'handle_thankyou' ), 10, 1 );

		add_action( 'admin_post_' . self::CSV_NONCE_ACTION, array( __CLASS__, 'handle_csv_export' ) );
	}

	/**
	 * Hook callback for Classic and Block Checkout order creation.
	 *
	 * @param mixed $order WooCommerce order object.
	 * @return void
	 */
	public static function handle_checkout_capture( mixed $order ): void {
		if ( ! ( $order instanceof \WC_Order ) ) {
			return;
		}

		self::capture_checkout_attribution( $order );
	}

	/**
	 * Hook callback for paid order status transitions (`processing`, `completed`).
	 *
	 * @param int|string $order_id WooCommerce order ID.
	 * @param mixed      $order    Optional WooCommerce order instance.
	 * @return void
	 */
	public static function handle_order_paid_status( int|string $order_id, mixed $order = null ): void {
		$order_id = (int) $order_id;
		if ( ! ( $order instanceof \WC_Order ) ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		}

		if ( ! ( $order instanceof \WC_Order ) ) {
			return;
		}

		self::finalize_order_attribution( $order );
	}

	/**
	 * Hook callback for `woocommerce_thankyou` fallback attribution when the order is already paid.
	 *
	 * @param int|string $order_id WooCommerce order ID.
	 * @return void
	 */
	public static function handle_thankyou( int|string $order_id ): void {
		$order_id = (int) $order_id;
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof \WC_Order ) ) {
			return;
		}

		if ( ! self::is_order_paid( $order ) ) {
			return;
		}

		self::finalize_order_attribution( $order );
	}

	/**
	 * Parse and HMAC-verify an attribution cookie or pending meta payload (`{campaign_id}.{subscriber_id}.{sig}`).
	 *
	 * @param string $cookie_value Raw cookie or meta string.
	 * @return array{campaign_id: int, subscriber_id: int}|null Verified IDs or null if invalid/tampered.
	 */
	public static function parse_and_verify_cookie( string $cookie_value ): ?array {
		$trimmed = trim( $cookie_value );
		if ( '' === $trimmed ) {
			return null;
		}

		$parts = explode( '.', $trimmed );
		if ( 3 !== count( $parts ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/^[1-9]\d*$/', $parts[0] ) || 1 !== preg_match( '/^[1-9]\d*$/', $parts[1] ) ) {
			return null;
		}

		$campaign_id   = (int) $parts[0];
		$subscriber_id = (int) $parts[1];
		$sig           = $parts[2];

		if ( $campaign_id <= 0 || $subscriber_id <= 0 || '' === $sig ) {
			return null;
		}

		if ( ! Crypto::verify_event( $campaign_id, $subscriber_id, $sig ) ) {
			return null;
		}

		return array(
			'campaign_id'   => $campaign_id,
			'subscriber_id' => $subscriber_id,
		);
	}

	/**
	 * Capture and verify the `optinotify_attr` cookie onto HPOS-safe `_optinotify_attr_pending` order meta.
	 *
	 * @param \WC_Order   $order        WooCommerce order.
	 * @param string|null $cookie_value Optional explicit cookie value (defaults to `$_COOKIE['optinotify_attr']`).
	 * @return bool True when valid attribution metadata was stored, false otherwise.
	 */
	public static function capture_checkout_attribution( \WC_Order $order, ?string $cookie_value = null ): bool {
		if ( ! empty( $order->get_meta( self::META_ATTRIBUTED, true ) ) ) {
			return false;
		}

		if ( null === $cookie_value ) {
			if ( ! isset( $_COOKIE[ self::ATTR_COOKIE_NAME ] ) || ! is_string( $_COOKIE[ self::ATTR_COOKIE_NAME ] ) ) {
				return false;
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified via HMAC signature in parse_and_verify_cookie().
			$cookie_value = (string) wp_unslash( $_COOKIE[ self::ATTR_COOKIE_NAME ] );
		}

		$parsed = self::parse_and_verify_cookie( $cookie_value );
		if ( null === $parsed ) {
			return false;
		}

		$order->update_meta_data( self::META_ATTR_PENDING, trim( $cookie_value ) );
		if ( $order->get_id() > 0 ) {
			$order->save_meta_data();
		}

		return true;
	}

	/**
	 * Finalize order attribution once on a paid order using `_optinotify_attr_pending` meta.
	 *
	 * @param \WC_Order $order WooCommerce order.
	 * @return bool True when attribution was recorded, false if unpaid, unattributed, tampered, duplicate, or DB error.
	 */
	public static function finalize_order_attribution( \WC_Order $order ): bool {
		global $wpdb;

		if ( ! self::is_order_paid( $order ) ) {
			return false;
		}

		if ( ! empty( $order->get_meta( self::META_ATTRIBUTED, true ) ) ) {
			return false;
		}

		$pending = $order->get_meta( self::META_ATTR_PENDING, true );
		if ( ! is_string( $pending ) || '' === trim( $pending ) ) {
			return false;
		}

		$parsed = self::parse_and_verify_cookie( $pending );
		if ( null === $parsed ) {
			return false;
		}

		$campaign_id   = $parsed['campaign_id'];
		$subscriber_id = $parsed['subscriber_id'];
		$order_id      = (int) $order->get_id();
		$revenue       = round( max( 0.0, (float) $order->get_total() ), 2 );

		$events_table    = $wpdb->prefix . 'optinotify_events';
		$campaigns_table = $wpdb->prefix . 'optinotify_campaigns';

		if ( $order_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Idempotency guard against concurrent paid hooks.
			$existing_event_id = $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
					"SELECT id FROM {$events_table} WHERE event_type = 'attributed' AND order_id = %d LIMIT 1",
					$order_id
				)
			);
			if ( ! empty( $existing_event_id ) ) {
				return false;
			}
		}

		$event_data = array(
			'campaign_id'   => $campaign_id,
			'subscriber_id' => $subscriber_id,
			'event_type'    => 'attributed',
			'error_code'    => '',
			'revenue'       => $revenue,
			'created_at'    => gmdate( 'Y-m-d H:i:s' ),
		);
		$formats    = array( '%d', '%d', '%s', '%s', '%f', '%s' );

		if ( $order_id > 0 ) {
			$event_data['order_id'] = $order_id;
			$formats[]              = '%d';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin analytics event log.
		$inserted = $wpdb->insert( $events_table, $event_data, $formats );
		if ( false === $inserted ) {
			return false;
		}

		$inserted_event_id = (int) ( $wpdb->insert_id ?? 0 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic gross revenue increment on custom campaigns table.
		$updated = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"UPDATE {$campaigns_table} SET total_revenue = total_revenue + %f WHERE id = %d",
				$revenue,
				$campaign_id
			)
		);
		if ( false === $updated ) {
			if ( $inserted_event_id > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Roll back orphaned attribution event when campaign update fails.
				$wpdb->delete( $events_table, array( 'id' => $inserted_event_id ), array( '%d' ) );
			}
			return false;
		}

		$order->update_meta_data( self::META_ATTRIBUTED, $campaign_id );
		$order->save_meta_data();

		return true;
	}

	/**
	 * Retrieve summary KPIs for the analytics dashboard.
	 *
	 * @param int $days Lookback window in days (minimum 1, default 30).
	 * @return array{
	 *     days: int,
	 *     active_subscribers: int,
	 *     stale_subscribers: int,
	 *     unsubscribed_count: int,
	 *     inactive_subscribers: int,
	 *     total_sent: int,
	 *     total_failed: int,
	 *     delivery_success_rate: float,
	 *     total_clicks: int,
	 *     ctr: float,
	 *     attributed_orders: int,
	 *     total_revenue: float
	 * }
	 */
	public static function get_kpis( int $days = 30 ): array {
		global $wpdb;

		$days              = max( 1, $days );
		$since             = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		$subscribers_table = $wpdb->prefix . 'optinotify_subscribers';
		$events_table      = $wpdb->prefix . 'optinotify_events';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin analytics aggregation.
		$sub_rows = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$subscribers_table} GROUP BY status", ARRAY_A );

		$active       = 0;
		$stale        = 0;
		$unsubscribed = 0;

		if ( is_array( $sub_rows ) ) {
			foreach ( $sub_rows as $row ) {
				$status = (string) ( $row['status'] ?? '' );
				$count  = (int) ( $row['cnt'] ?? 0 );
				if ( 'active' === $status ) {
					$active = $count;
				} elseif ( 'stale' === $status ) {
					$stale = $count;
				} elseif ( 'unsubscribed' === $status ) {
					$unsubscribed = $count;
				}
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin analytics aggregation.
		$event_row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT SUM( CASE WHEN event_type = 'sent' THEN 1 ELSE 0 END ) AS total_sent, SUM( CASE WHEN event_type = 'failed' THEN 1 ELSE 0 END ) AS total_failed, SUM( CASE WHEN event_type = 'clicked' THEN 1 ELSE 0 END ) AS total_clicks, SUM( CASE WHEN event_type = 'attributed' THEN 1 ELSE 0 END ) AS attributed_orders, COALESCE( SUM( CASE WHEN event_type = 'attributed' THEN revenue ELSE 0 END ), 0 ) AS total_revenue FROM {$events_table} WHERE created_at >= %s",
				$since
			),
			ARRAY_A
		);

		$total_sent        = (int) ( $event_row['total_sent'] ?? 0 );
		$total_failed      = (int) ( $event_row['total_failed'] ?? 0 );
		$total_clicks      = (int) ( $event_row['total_clicks'] ?? 0 );
		$attributed_orders = (int) ( $event_row['attributed_orders'] ?? 0 );
		$total_revenue     = round( (float) ( $event_row['total_revenue'] ?? 0.0 ), 2 );

		$total_attempts = $total_sent + $total_failed;
		$delivery_rate  = $total_attempts > 0 ? round( ( $total_sent / $total_attempts ) * 100, 2 ) : 0.0;
		$ctr            = $total_sent > 0 ? round( ( $total_clicks / $total_sent ) * 100, 2 ) : 0.0;

		return array(
			'days'                  => $days,
			'active_subscribers'    => $active,
			'stale_subscribers'     => $stale,
			'unsubscribed_count'    => $unsubscribed,
			'inactive_subscribers'  => $stale + $unsubscribed,
			'total_sent'            => $total_sent,
			'total_failed'          => $total_failed,
			'delivery_success_rate' => $delivery_rate,
			'total_clicks'          => $total_clicks,
			'ctr'                   => $ctr,
			'attributed_orders'     => $attributed_orders,
			'total_revenue'         => $total_revenue,
		);
	}

	/**
	 * Retrieve daily time-series metrics for the analytics chart.
	 *
	 * @param int $days Number of days to include (minimum 1, default 30).
	 * @return array<int, array{date: string, sent: int, failed: int, clicked: int, attributed: int, revenue: float}>
	 */
	public static function get_timeseries( int $days = 30 ): array {
		global $wpdb;

		$days         = max( 1, $days );
		$today_start  = (int) strtotime( gmdate( 'Y-m-d 00:00:00' ) );
		$start_ts     = $today_start - ( ( $days - 1 ) * DAY_IN_SECONDS );
		$since        = gmdate( 'Y-m-d H:i:s', $start_ts );
		$events_table = $wpdb->prefix . 'optinotify_events';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin analytics time-series query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT DATE(created_at) AS event_date, SUM( CASE WHEN event_type = 'sent' THEN 1 ELSE 0 END ) AS sent, SUM( CASE WHEN event_type = 'failed' THEN 1 ELSE 0 END ) AS failed, SUM( CASE WHEN event_type = 'clicked' THEN 1 ELSE 0 END ) AS clicked, SUM( CASE WHEN event_type = 'attributed' THEN 1 ELSE 0 END ) AS attributed, COALESCE( SUM( CASE WHEN event_type = 'attributed' THEN revenue ELSE 0 END ), 0 ) AS revenue FROM {$events_table} WHERE created_at >= %s GROUP BY DATE(created_at) ORDER BY event_date ASC",
				$since
			),
			ARRAY_A
		);

		$by_date = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$date = (string) ( $row['event_date'] ?? '' );
				if ( '' !== $date ) {
					$by_date[ $date ] = $row;
				}
			}
		}

		$series = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$date     = gmdate( 'Y-m-d', $start_ts + ( $i * DAY_IN_SECONDS ) );
			$row      = $by_date[ $date ] ?? array();
			$series[] = array(
				'date'       => $date,
				'sent'       => (int) ( $row['sent'] ?? 0 ),
				'failed'     => (int) ( $row['failed'] ?? 0 ),
				'clicked'    => (int) ( $row['clicked'] ?? 0 ),
				'attributed' => (int) ( $row['attributed'] ?? 0 ),
				'revenue'    => round( (float) ( $row['revenue'] ?? 0.0 ), 2 ),
			);
		}

		return $series;
	}

	/**
	 * Retrieve recent delivery error/invalid-token log entries.
	 *
	 * @param int $limit Maximum number of rows to return (clamped to 1..500, default 100).
	 * @return array<int, array{id: int, campaign_id: int, campaign_title: string, subscriber_id: int, event_type: string, error_code: string, created_at: string}>
	 */
	public static function get_error_logs( int $limit = 100 ): array {
		global $wpdb;

		$limit           = max( 1, min( 500, $limit ) );
		$events_table    = $wpdb->prefix . 'optinotify_events';
		$campaigns_table = $wpdb->prefix . 'optinotify_campaigns';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin error log query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names use $wpdb->prefix.
				"SELECT e.id, e.campaign_id, c.title AS campaign_title, e.subscriber_id, e.event_type, e.error_code, e.created_at FROM {$events_table} AS e LEFT JOIN {$campaigns_table} AS c ON c.id = e.campaign_id WHERE e.event_type = 'failed' ORDER BY e.created_at DESC, e.id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);

		$logs = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$logs[] = array(
					'id'             => (int) ( $row['id'] ?? 0 ),
					'campaign_id'    => (int) ( $row['campaign_id'] ?? 0 ),
					'campaign_title' => (string) ( $row['campaign_title'] ?? '' ),
					'subscriber_id'  => (int) ( $row['subscriber_id'] ?? 0 ),
					'event_type'     => (string) ( $row['event_type'] ?? 'failed' ),
					'error_code'     => (string) ( $row['error_code'] ?? '' ),
					'created_at'     => (string) ( $row['created_at'] ?? '' ),
				);
			}
		}

		return $logs;
	}

	/**
	 * Format campaign rows into an RFC 4180 CSV string with formula injection neutralization.
	 *
	 * @param array<int, array<string, mixed>> $campaigns Campaign rows to format.
	 * @return string CSV payload including header row.
	 */
	public static function format_csv_rows( array $campaigns ): string {
		return self::format_csv_batch( $campaigns, true );
	}

	/**
	 * Handle the `admin_post_optinotify_export_csv` streaming CSV export endpoint.
	 *
	 * @return void
	 */
	public static function handle_csv_export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to export OptiNotify analytics.', 'optinotify' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( self::CSV_NONCE_ACTION );

		self::stream_csv_export();
		exit;
	}

	/**
	 * Stream all campaigns as an RFC 4180 CSV download in bounded batches.
	 *
	 * @return void
	 */
	public static function stream_csv_export(): void {
		global $wpdb;

		if ( ! headers_sent() ) {
			$filename = 'optinotify-analytics-' . gmdate( 'Y-m-d' ) . '.csv';
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Cache-Control: no-store, no-cache, must-revalidate' );
			header( 'Pragma: no-cache' );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Streaming raw RFC 4180 CSV header.
		echo self::encode_csv_line( self::CSV_HEADERS );

		$campaigns_table = $wpdb->prefix . 'optinotify_campaigns';
		$last_id         = PHP_INT_MAX;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Streaming analytics export.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
					"SELECT id, title, campaign_type, trigger_event, status, total_queued, total_sent, total_failed, total_clicked, total_revenue, target_url, utm_campaign, scheduled_at, created_at FROM {$campaigns_table} WHERE id < %d ORDER BY id DESC LIMIT %d",
					$last_id,
					self::CSV_EXPORT_CHUNK_SIZE
				),
				ARRAY_A
			);

			if ( ! is_array( $rows ) || empty( $rows ) ) {
				break;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Streaming formula-safe RFC 4180 CSV rows.
			echo self::format_csv_batch( $rows, false );

			if ( function_exists( 'flush' ) ) {
				flush();
			}

			$last_row = end( $rows );
			$next_id  = is_array( $last_row ) ? (int) ( $last_row['id'] ?? 0 ) : 0;
			if ( $next_id <= 0 || $next_id >= $last_id || count( $rows ) < self::CSV_EXPORT_CHUNK_SIZE ) {
				break;
			}

			$last_id = $next_id;
		}
	}

	/**
	 * Retrieve the configured attribution window in days.
	 *
	 * @return int Attribution window in days (minimum 1, default 7).
	 */
	public static function get_attribution_window_days(): int {
		$settings = get_option( 'optinotify_settings', array() );
		if ( is_array( $settings ) && isset( $settings['attribution_window_days'] ) ) {
			return max( 1, (int) $settings['attribution_window_days'] );
		}

		return self::DEFAULT_ATTRIBUTION_WINDOW_DAYS;
	}

	/**
	 * Format a batch of campaign rows into CSV lines, optionally including the header row.
	 *
	 * @param array<int, array<string, mixed>> $campaigns      Campaign rows.
	 * @param bool                             $include_header Whether to prepend the CSV header row.
	 * @return string
	 */
	private static function format_csv_batch( array $campaigns, bool $include_header ): string {
		$output = $include_header ? self::encode_csv_line( self::CSV_HEADERS ) : '';

		foreach ( $campaigns as $campaign ) {
			$row           = is_object( $campaign ) ? get_object_vars( $campaign ) : (array) $campaign;
			$total_sent    = max( 0, (int) ( $row['total_sent'] ?? 0 ) );
			$total_clicked = max( 0, (int) ( $row['total_clicked'] ?? 0 ) );
			$ctr           = $total_sent > 0 ? ( $total_clicked / $total_sent ) * 100 : 0.0;
			$revenue       = max( 0.0, (float) ( $row['total_revenue'] ?? 0.0 ) );

			$output .= self::encode_csv_line(
				array(
					(int) ( $row['id'] ?? 0 ),
					(string) ( $row['title'] ?? '' ),
					(string) ( $row['campaign_type'] ?? '' ),
					(string) ( $row['trigger_event'] ?? '' ),
					(string) ( $row['status'] ?? '' ),
					max( 0, (int) ( $row['total_queued'] ?? 0 ) ),
					$total_sent,
					max( 0, (int) ( $row['total_failed'] ?? 0 ) ),
					$total_clicked,
					number_format( $ctr, 2, '.', '' ),
					number_format( $revenue, 2, '.', '' ),
					(string) ( $row['target_url'] ?? '' ),
					(string) ( $row['utm_campaign'] ?? '' ),
					(string) ( $row['scheduled_at'] ?? '' ),
					(string) ( $row['created_at'] ?? '' ),
				)
			);
		}

		return $output;
	}

	/**
	 * Neutralize spreadsheet formula injection and encode a single RFC 4180 CSV line.
	 *
	 * @param array<int, scalar> $fields Ordered cell values.
	 * @return string
	 */
	private static function encode_csv_line( array $fields ): string {
		$encoded = array();

		foreach ( $fields as $field ) {
			$cell = self::sanitize_csv_cell( (string) $field );
			if ( str_contains( $cell, '"' ) || str_contains( $cell, ',' ) || str_contains( $cell, "\n" ) || str_contains( $cell, "\r" ) ) {
				$cell = '"' . str_replace( '"', '""', $cell ) . '"';
			}
			$encoded[] = $cell;
		}

		return implode( ',', $encoded ) . "\r\n";
	}

	/**
	 * Neutralize spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`) with a leading `'`.
	 *
	 * @param string $value Raw cell string.
	 * @return string
	 */
	private static function sanitize_csv_cell( string $value ): string {
		if ( '' !== $value && 1 === preg_match( '/^[=+\-@\t\r]/', $value ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * Determine whether a WooCommerce order is currently in a paid status.
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 * @return bool
	 */
	private static function is_order_paid( \WC_Order $order ): bool {
		if ( method_exists( $order, 'is_paid' ) ) {
			return (bool) $order->is_paid();
		}

		$paid_statuses = function_exists( 'wc_get_is_paid_statuses' )
			? (array) wc_get_is_paid_statuses()
			: array( 'processing', 'completed' );

		if ( method_exists( $order, 'has_status' ) ) {
			return (bool) $order->has_status( $paid_statuses );
		}

		if ( method_exists( $order, 'get_status' ) ) {
			$status = (string) $order->get_status();
			if ( '' !== $status ) {
				return in_array( $status, $paid_statuses, true );
			}
		}

		return false;
	}
}
