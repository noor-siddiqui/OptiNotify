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
	}
}
