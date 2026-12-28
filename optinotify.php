<?php
/**
 * Plugin Name:       OptiNotify
 * Plugin URI:        https://github.com/noor-siddiqui/OptiNotify
 * Description:       WordPress and WooCommerce web push notifications powered directly by Firebase Cloud Messaging (FCM) HTTP v1.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Noor Nabiul Alam Siddiqui
 * Author URI:        https://github.com/noor-siddiqui
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       optinotify
 * Domain Path:       /languages
 * WC requires at least: 7.0
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OPTINOTIFY_VERSION', '1.0.0' );
define( 'OPTINOTIFY_FILE', __FILE__ );
define( 'OPTINOTIFY_DIR', plugin_dir_path( __FILE__ ) );
define( 'OPTINOTIFY_URL', plugin_dir_url( __FILE__ ) );
define( 'OPTINOTIFY_DB_VERSION', '1.0.0' );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'OptiNotify\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$parts    = explode( '\\', $relative );
		$class    = array_pop( $parts );
		$filename = 'class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';

		if ( ! empty( $parts ) ) {
			$subdir = strtolower( implode( '/', $parts ) );
			$path   = OPTINOTIFY_DIR . $subdir . '/' . $filename;
			if ( file_exists( $path ) ) {
				require_once $path;
			}
			return;
		}

		$directories = array( 'includes', 'admin', 'public' );
		foreach ( $directories as $dir ) {
			$path = OPTINOTIFY_DIR . $dir . '/' . $filename;
			if ( file_exists( $path ) ) {
				require_once $path;
				return;
			}
		}
	}
);

$optinotify_vendor_autoload = OPTINOTIFY_DIR . 'vendor/autoload.php';
if ( file_exists( $optinotify_vendor_autoload ) ) {
	require_once $optinotify_vendor_autoload;
}

$optinotify_action_scheduler = OPTINOTIFY_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
if ( ! class_exists( 'ActionScheduler' ) && file_exists( $optinotify_action_scheduler ) ) {
	require_once $optinotify_action_scheduler;
}

if ( class_exists( '\YahnisElsts\PluginUpdateChecker\v5\PucFactory' ) ) {
	$optinotify_update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/noor-siddiqui/OptiNotify',
		OPTINOTIFY_FILE,
		'optinotify'
	);

	$optinotify_vcs_api = $optinotify_update_checker->getVcsApi();
	if ( is_object( $optinotify_vcs_api ) && method_exists( $optinotify_vcs_api, 'enableReleaseAssets' ) ) {
		$optinotify_vcs_api->enableReleaseAssets();
	}
}

register_activation_hook( OPTINOTIFY_FILE, array( \OptiNotify\Activator::class, 'activate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		\OptiNotify\Plugin::instance()->init();
	}
);
