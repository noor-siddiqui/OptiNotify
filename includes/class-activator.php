<?php
/**
 * Plugin activation and database schema installer.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles database table creation, default options, and rewrite flushing on activation.
 */
final class Activator {

	/**
	 * Run plugin activation routines.
	 *
	 * @return void
	 */
	public static function activate(): void {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			$upgrade_file = ABSPATH . 'wp-admin/includes/upgrade.php';
			if ( file_exists( $upgrade_file ) ) {
				require_once $upgrade_file;
			}
		}

		$queries = self::get_schema_sql( $wpdb->prefix, $wpdb->get_charset_collate() );

		if ( function_exists( 'dbDelta' ) ) {
			dbDelta( $queries );
		}

		update_option( 'optinotify_db_version', OPTINOTIFY_DB_VERSION );
		add_option( 'optinotify_settings', self::get_default_settings() );
		add_option( 'optinotify_delete_on_uninstall', false );

		SW_Router::register_rewrites();
		flush_rewrite_rules();
	}

	/**
	 * Build dbDelta-compatible CREATE TABLE SQL statements for all OptiNotify tables.
	 *
	 * @param string $prefix          Database table prefix (e.g. `$wpdb->prefix`).
	 * @param string $charset_collate Charset/collation clause from `$wpdb->get_charset_collate()`.
	 * @return array<int, string>
	 */
	public static function get_schema_sql( string $prefix, string $charset_collate ): array {
		$subscribers_sql = "CREATE TABLE {$prefix}optinotify_subscribers (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned DEFAULT NULL,
  token_hash char(64) NOT NULL,
  token_encrypted text NOT NULL,
  platform varchar(32) NOT NULL DEFAULT 'desktop',
  browser varchar(32) NOT NULL DEFAULT 'unknown',
  topics text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  consent_at datetime NOT NULL,
  last_seen_at datetime NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY status_platform (status, platform),
  KEY user_id (user_id)
) {$charset_collate};";

		$campaigns_sql = "CREATE TABLE {$prefix}optinotify_campaigns (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(191) NOT NULL,
  body text NOT NULL,
  image_url varchar(512) DEFAULT '',
  target_url varchar(512) NOT NULL,
  utm_campaign varchar(128) DEFAULT '',
  campaign_type varchar(24) NOT NULL DEFAULT 'custom',
  trigger_event varchar(64) DEFAULT '',
  target_topics text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'draft',
  scheduled_at datetime DEFAULT NULL,
  total_queued int(11) unsigned NOT NULL DEFAULT 0,
  total_sent int(11) unsigned NOT NULL DEFAULT 0,
  total_failed int(11) unsigned NOT NULL DEFAULT 0,
  total_clicked int(11) unsigned NOT NULL DEFAULT 0,
  total_revenue decimal(14,2) NOT NULL DEFAULT 0.00,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status_scheduled (status, scheduled_at),
  KEY campaign_type (campaign_type)
) {$charset_collate};";

		$events_sql = "CREATE TABLE {$prefix}optinotify_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  subscriber_id bigint(20) unsigned NOT NULL,
  event_type varchar(20) NOT NULL,
  error_code varchar(64) DEFAULT '',
  order_id bigint(20) unsigned DEFAULT NULL,
  revenue decimal(14,2) NOT NULL DEFAULT 0.00,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY campaign_event (campaign_id, event_type),
  KEY subscriber_id (subscriber_id),
  KEY order_id (order_id),
  KEY created_at (created_at)
) {$charset_collate};";

		return array(
			$subscribers_sql,
			$campaigns_sql,
			$events_sql,
		);
	}

	/**
	 * Return default plugin settings stored on first activation.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_settings(): array {
		return array(
			'firebase_web_config'     => array(
				'apiKey'            => '',
				'projectId'         => '',
				'messagingSenderId' => '',
				'appId'             => '',
			),
			'vapid_public_key'        => '',
			'topics'                  => array(
				'new_products'  => 'New Products',
				'offers'        => 'Offers',
				'announcements' => 'Announcements',
			),
			'optin_mode'              => 'slide_in',
			'slide_in_delay'          => 5,
			'slide_in_scroll'         => 30,
			'slide_in_pageviews'      => 1,
			'dismiss_cooldown_days'   => 7,
			'ios_pwa_guide'           => false,
			'serve_manifest'          => false,
			'bell_in_nav'             => false,
			'notification_icon'       => '',
			'notification_badge'      => '',
			'batch_size'              => 50,
			'retention_days'          => 90,
			'attribution_window_days' => 7,
			'behind_cloudflare'       => false,
			'triggers'                => array(
				'new_product'   => array(
					'enabled' => false,
					'title'   => 'New Arrival: {title}',
					'body'    => 'Check out {title} now on {site_name}!',
				),
				'sale_started'  => array(
					'enabled' => false,
					'title'   => 'On Sale: {title}',
					'body'    => 'Save {discount_pct}% — now {sale_price} (was {price}).',
				),
				'back_in_stock' => array(
					'enabled' => false,
					'title'   => 'Back in Stock: {title}',
					'body'    => '{title} is available again at {site_name}.',
				),
				'price_drop'    => array(
					'enabled'     => false,
					'min_percent' => 5,
					'title'       => 'Price Drop: {title}',
					'body'        => 'Now {sale_price} — down {discount_pct}% at {site_name}.',
				),
				'new_post'      => array(
					'enabled' => false,
					'title'   => 'New Post: {title}',
					'body'    => 'Read our latest article on {site_name}.',
				),
			),
		);
	}
}
