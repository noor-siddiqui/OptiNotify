<?php
/**
 * WordPress GDPR Personal Data Exporter and Eraser integration.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and executes GDPR data export and erasure for OptiNotify subscriber records.
 */
final class Privacy {

	/**
	 * Number of subscriber rows processed per privacy batch.
	 */
	private const PER_PAGE = 100;

	/**
	 * Register WordPress GDPR privacy exporter, eraser, and policy guidance hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'add_privacy_policy_content' ) );
	}

	/**
	 * Register the OptiNotify personal data exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Registered WordPress exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['optinotify'] = array(
			'exporter_friendly_name' => __( 'OptiNotify Web Push Subscriptions', 'optinotify' ),
			'callback'               => array( __CLASS__, 'export_user_data' ),
		);

		return $exporters;
	}

	/**
	 * Register the OptiNotify personal data eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Registered WordPress erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['optinotify'] = array(
			'eraser_friendly_name' => __( 'OptiNotify Web Push Subscriptions', 'optinotify' ),
			'callback'             => array( __CLASS__, 'erase_user_data' ),
		);

		return $erasers;
	}

	/**
	 * Suggest OptiNotify privacy policy disclosures in WordPress Privacy Guide.
	 *
	 * @return void
	 */
	public static function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = wp_kses_post(
			sprintf(
				'<p>%s</p><p>%s</p>',
				__( 'When you opt in to browser push notifications, OptiNotify stores an encrypted Firebase Cloud Messaging (FCM) device registration token, your browser and platform type, subscribed notification topics, consent timestamp, and (when logged in) your WordPress user ID.', 'optinotify' ),
				__( 'When you click a notification, a first-party HttpOnly attribution cookie (optinotify_attr) may be stored for up to 7 days to attribute WooCommerce orders to the originating notification campaign.', 'optinotify' )
			)
		);

		wp_add_privacy_policy_content( 'OptiNotify', $content );
	}

	/**
	 * Export personal push subscription metadata linked to a user email address.
	 *
	 * Never exports encrypted tokens, raw FCM tokens, or token hashes.
	 *
	 * @param string $email User email address.
	 * @param int    $page  1-indexed pagination page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export_user_data( string $email, int $page = 1 ): array {
		global $wpdb;

		$clean_email = function_exists( 'sanitize_email' ) ? sanitize_email( $email ) : trim( $email );
		$user        = '' !== $clean_email ? get_user_by( 'email', $clean_email ) : false;

		if ( ! $user || empty( $user->ID ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page              = max( 1, $page );
		$offset            = ( $page - 1 ) * self::PER_PAGE;
		$user_id           = (int) $user->ID;
		$subscribers_table = $wpdb->prefix . 'optinotify_subscribers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR personal data export query excluding token columns.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT id, platform, browser, topics, status, consent_at, last_seen_at, created_at FROM {$subscribers_table} WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d",
				$user_id,
				self::PER_PAGE,
				$offset
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$export_items = array();
		foreach ( $rows as $row ) {
			$sub_id       = (int) ( $row['id'] ?? 0 );
			$topics_value = self::format_topics( (string) ( $row['topics'] ?? '' ) );

			$export_items[] = array(
				'group_id'          => 'optinotify-subscribers',
				'group_label'       => __( 'Push Notification Subscriptions', 'optinotify' ),
				'group_description' => __( 'Web push notification subscriptions linked to your account.', 'optinotify' ),
				'item_id'           => 'optinotify-subscriber-' . $sub_id,
				'data'              => array(
					array(
						'name'  => __( 'Subscription ID', 'optinotify' ),
						'value' => (string) $sub_id,
					),
					array(
						'name'  => __( 'Platform', 'optinotify' ),
						'value' => (string) ( $row['platform'] ?? '' ),
					),
					array(
						'name'  => __( 'Browser', 'optinotify' ),
						'value' => (string) ( $row['browser'] ?? '' ),
					),
					array(
						'name'  => __( 'Subscribed Topics', 'optinotify' ),
						'value' => $topics_value,
					),
					array(
						'name'  => __( 'Status', 'optinotify' ),
						'value' => (string) ( $row['status'] ?? '' ),
					),
					array(
						'name'  => __( 'Consent Date', 'optinotify' ),
						'value' => (string) ( $row['consent_at'] ?? '' ),
					),
					array(
						'name'  => __( 'Last Seen Date', 'optinotify' ),
						'value' => (string) ( $row['last_seen_at'] ?? '' ),
					),
					array(
						'name'  => __( 'Created Date', 'optinotify' ),
						'value' => (string) ( $row['created_at'] ?? '' ),
					),
				),
			);
		}

		return array(
			'data' => $export_items,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Erase subscriber records linked to a user email address while keeping aggregate campaign totals intact.
	 *
	 * @param string $email User email address.
	 * @param int    $page  1-indexed pagination page.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public static function erase_user_data( string $email, int $page = 1 ): array {
		unset( $page );
		global $wpdb;

		$clean_email = function_exists( 'sanitize_email' ) ? sanitize_email( $email ) : trim( $email );
		$user        = '' !== $clean_email ? get_user_by( 'email', $clean_email ) : false;

		if ( ! $user || empty( $user->ID ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$user_id           = (int) $user->ID;
		$subscribers_table = $wpdb->prefix . 'optinotify_subscribers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched GDPR erasure query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT id FROM {$subscribers_table} WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET 0",
				$user_id,
				self::PER_PAGE
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$items_removed  = false;
		$items_retained = false;
		$messages       = array();

		foreach ( $rows as $row ) {
			$sub_id = (int) ( $row['id'] ?? 0 );
			if ( $sub_id <= 0 ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deleting linked subscriber record for GDPR erasure.
			$deleted = $wpdb->delete( $subscribers_table, array( 'id' => $sub_id ), array( '%d' ) );
			if ( false === $deleted ) {
				$items_retained = true;
			} elseif ( $deleted > 0 ) {
				$items_removed = true;
			}
		}

		if ( $items_retained ) {
			$messages[] = __( 'One or more OptiNotify subscriber records could not be deleted.', 'optinotify' );
		}

		$done = count( $rows ) < self::PER_PAGE || $items_retained;

		return array(
			'items_removed'  => $items_removed,
			'items_retained' => $items_retained,
			'messages'       => $messages,
			'done'           => $done,
		);
	}

	/**
	 * Format a stored JSON topics array as a human-readable comma-separated string.
	 *
	 * @param string $raw_topics Raw topics JSON column value.
	 * @return string
	 */
	private static function format_topics( string $raw_topics ): string {
		$trimmed = trim( $raw_topics );
		if ( '' === $trimmed ) {
			return '';
		}

		$decoded = json_decode( $trimmed, true );
		if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
			$clean = array();
			foreach ( $decoded as $topic ) {
				if ( is_scalar( $topic ) && '' !== (string) $topic ) {
					$clean[] = (string) $topic;
				}
			}

			return implode( ', ', $clean );
		}

		return $trimmed;
	}
}
