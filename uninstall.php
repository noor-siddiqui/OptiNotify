<?php
/**
 * Plugin uninstall handler.
 *
 * Removes OptiNotify database tables, options, transients, and scheduled
 * actions only when the administrator explicitly enables data deletion on
 * uninstall via `optinotify_delete_on_uninstall`.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! get_option( 'optinotify_delete_on_uninstall', false ) ) {
	return;
}

global $wpdb;

$optinotify_hooks = array(
	'optinotify_dispatch_batch',
	'optinotify_retry_item',
	'optinotify_purge_events',
	'optinotify_scheduled_campaign',
);

foreach ( $optinotify_hooks as $optinotify_hook ) {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( $optinotify_hook );
	}
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( $optinotify_hook );
	}
}

$optinotify_tables = array(
	$wpdb->prefix . 'optinotify_events',
	$wpdb->prefix . 'optinotify_campaigns',
	$wpdb->prefix . 'optinotify_subscribers',
);

foreach ( $optinotify_tables as $optinotify_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$optinotify_table}" );
}

$optinotify_option_patterns = array(
	$wpdb->esc_like( 'optinotify_' ) . '%',
	$wpdb->esc_like( '_transient_optinotify_' ) . '%',
	$wpdb->esc_like( '_transient_timeout_optinotify_' ) . '%',
);

foreach ( $optinotify_option_patterns as $optinotify_pattern ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$optinotify_pattern
		)
	);
}
