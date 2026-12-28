<?php
/**
 * Unit tests for OptiNotify\Activator, OptiNotify\Plugin, and uninstall.php.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

final class ActivatorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['optinotify_test_options']         = array();
		$GLOBALS['optinotify_test_transients']      = array();
		$GLOBALS['optinotify_test_hooks']           = array();
		$GLOBALS['optinotify_test_unscheduled']     = array();
		$GLOBALS['optinotify_test_rewrite_flushed'] = false;
		$GLOBALS['optinotify_test_dbdelta_queries'] = array();
		$GLOBALS['wpdb']->queries                   = array();
	}

	public function test_schema_sql_defines_three_tables_with_required_indexes(): void {
		$sql = \OptiNotify\Activator::get_schema_sql( 'wp_', 'DEFAULT CHARSET=utf8mb4' );

		$this->assertCount( 3, $sql );

		// Subscribers table.
		$this->assertStringContainsString( 'CREATE TABLE wp_optinotify_subscribers', $sql[0] );
		$this->assertStringContainsString( 'UNIQUE KEY token_hash (token_hash)', $sql[0] );
		$this->assertStringContainsString( 'KEY status_platform (status, platform)', $sql[0] );
		$this->assertStringContainsString( 'KEY user_id (user_id)', $sql[0] );
		$this->assertStringContainsString( 'DEFAULT CHARSET=utf8mb4', $sql[0] );

		// Campaigns table.
		$this->assertStringContainsString( 'CREATE TABLE wp_optinotify_campaigns', $sql[1] );
		$this->assertStringContainsString( 'KEY status_scheduled (status, scheduled_at)', $sql[1] );
		$this->assertStringContainsString( 'KEY campaign_type (campaign_type)', $sql[1] );
		$this->assertStringContainsString( 'DEFAULT CHARSET=utf8mb4', $sql[1] );

		// Events table.
		$this->assertStringContainsString( 'CREATE TABLE wp_optinotify_events', $sql[2] );
		$this->assertStringContainsString( 'KEY campaign_event (campaign_id, event_type)', $sql[2] );
		$this->assertStringContainsString( 'KEY subscriber_id (subscriber_id)', $sql[2] );
		$this->assertStringContainsString( 'KEY order_id (order_id)', $sql[2] );
		$this->assertStringContainsString( 'KEY created_at (created_at)', $sql[2] );
		$this->assertStringContainsString( 'DEFAULT CHARSET=utf8mb4', $sql[2] );
	}

	public function test_activate_sets_db_version_default_settings_and_flushes_rewrites(): void {
		\OptiNotify\Activator::activate();

		$this->assertCount( 3, $GLOBALS['optinotify_test_dbdelta_queries'] );
		$this->assertSame( OPTINOTIFY_DB_VERSION, get_option( 'optinotify_db_version' ) );
		$this->assertIsArray( get_option( 'optinotify_settings' ) );
		$this->assertFalse( get_option( 'optinotify_delete_on_uninstall', false ) );
		$this->assertTrue( $GLOBALS['optinotify_test_rewrite_flushed'] );

		// Existing settings must not be overwritten on re-activation.
		update_option( 'optinotify_settings', array( 'custom_marker' => 'keep-me' ) );
		\OptiNotify\Activator::activate();
		$this->assertSame( array( 'custom_marker' => 'keep-me' ), get_option( 'optinotify_settings' ) );
	}

	public function test_plugin_instance_is_singleton(): void {
		$first  = \OptiNotify\Plugin::instance();
		$second = \OptiNotify\Plugin::instance();

		$this->assertSame( $first, $second );
	}

	public function test_plugin_init_wires_all_modules_and_guards_admin(): void {
		$plugin = \OptiNotify\Plugin::instance();
		$ref    = new ReflectionProperty( \OptiNotify\Plugin::class, 'initialized' );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}
		$previous_initialized = $ref->getValue( $plugin );
		$previous_is_admin    = $GLOBALS['optinotify_test_is_admin'] ?? false;

		try {
			$ref->setValue( $plugin, false );

			$GLOBALS['optinotify_test_is_admin'] = false;
			$GLOBALS['optinotify_test_hooks']    = array();
			$loaded_instance                     = null;
			add_action(
				'optinotify_loaded',
				static function ( $instance ) use ( &$loaded_instance ): void {
					$loaded_instance = $instance;
				}
			);

			$plugin->init();

			$actions = $GLOBALS['optinotify_test_hooks']['action'] ?? array();
			$filters = $GLOBALS['optinotify_test_hooks']['filter'] ?? array();

			// Core / public modules.
			$this->assertArrayHasKey( 'template_redirect', $actions );
			$this->assertArrayHasKey( \OptiNotify\Queue::HOOK_PROCESS_BATCH, $actions );
			$this->assertArrayHasKey( \OptiNotify\Queue::HOOK_PROCESS_RETRY, $actions );
			$this->assertArrayHasKey( \OptiNotify\Queue::HOOK_PURGE_EVENTS, $actions );
			$this->assertArrayHasKey( 'rest_api_init', $actions );
			$this->assertArrayHasKey( 'transition_post_status', $actions );
			$this->assertArrayHasKey( 'woocommerce_checkout_create_order', $actions );
			$this->assertArrayHasKey( 'wp_privacy_personal_data_exporters', $filters );
			$this->assertArrayHasKey( 'wp_privacy_personal_data_erasers', $filters );
			$this->assertArrayHasKey( 'wp_enqueue_scripts', $actions );
			$this->assertSame( $plugin, $loaded_instance );

			// Admin modules must not hook outside is_admin().
			$this->assertArrayNotHasKey( 'admin_menu', $actions );
			$this->assertArrayNotHasKey( 'add_meta_boxes', $actions );

			// Re-run under is_admin() = true.
			$ref->setValue( $plugin, false );
			$GLOBALS['optinotify_test_is_admin'] = true;
			$GLOBALS['optinotify_test_hooks']    = array();

			$plugin->init();

			$admin_actions = $GLOBALS['optinotify_test_hooks']['action'] ?? array();
			$this->assertArrayHasKey( 'admin_menu', $admin_actions );
			$this->assertArrayHasKey( 'add_meta_boxes', $admin_actions );
		} finally {
			$GLOBALS['optinotify_test_is_admin'] = $previous_is_admin;
			$ref->setValue( $plugin, $previous_initialized );
		}
	}

	public function test_uninstall_retains_data_by_default(): void {
		update_option( 'optinotify_settings', array( 'keep' => true ) );
		update_option( 'optinotify_db_version', '1.0.0' );
		$this->assertFalse( get_option( 'optinotify_delete_on_uninstall', false ) );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'optinotify/optinotify.php' );
		}

		require dirname( __DIR__ ) . '/uninstall.php';

		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
		$this->assertSame( array( 'keep' => true ), get_option( 'optinotify_settings' ) );
		$this->assertSame( '1.0.0', get_option( 'optinotify_db_version' ) );
		$this->assertSame( array(), $GLOBALS['optinotify_test_unscheduled'] );
	}

	public function test_uninstall_cleans_data_when_opted_in(): void {
		update_option( 'optinotify_delete_on_uninstall', true );
		update_option( 'optinotify_settings', array( 'remove' => true ) );
		update_option( 'optinotify_db_version', '1.0.0' );
		update_option( 'optinotify_fcm_credentials', 'encrypted-blob' );
		update_option( 'optinotify_campaign_cursors', array( 1 => array() ) );
		set_transient( 'optinotify_fcm_oauth_token', 'cached-token', 3000 );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'optinotify/optinotify.php' );
		}

		require dirname( __DIR__ ) . '/uninstall.php';

		$joined = implode( "\n", $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS wp_optinotify_events', $joined );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS wp_optinotify_campaigns', $joined );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS wp_optinotify_subscribers', $joined );
		$this->assertFalse( get_option( 'optinotify_settings', false ) );
		$this->assertFalse( get_option( 'optinotify_db_version', false ) );
		$this->assertFalse( get_option( 'optinotify_fcm_credentials', false ) );
		$this->assertFalse( get_option( 'optinotify_campaign_cursors', false ) );
		$this->assertFalse( get_option( 'optinotify_delete_on_uninstall', false ) );
		$this->assertFalse( get_transient( 'optinotify_fcm_oauth_token' ) );
		$this->assertNotEmpty( $GLOBALS['optinotify_test_unscheduled'] );
		$unscheduled_hooks = array_values( array_unique( array_column( $GLOBALS['optinotify_test_unscheduled'], 'hook' ) ) );
		$this->assertSame(
			array(
				\OptiNotify\Queue::HOOK_PROCESS_BATCH,
				\OptiNotify\Queue::HOOK_PROCESS_RETRY,
				\OptiNotify\Queue::HOOK_PURGE_EVENTS,
			),
			$unscheduled_hooks
		);
	}
}
