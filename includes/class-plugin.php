<?php
/**
 * Main plugin orchestrator.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Singleton plugin orchestrator responsible for registering hooks.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether init() has already executed.
	 *
	 * @var bool
	 */
	private bool $initialized = false;

	/**
	 * Retrieve the singleton plugin instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Prevent direct instantiation.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Register core WordPress and WooCommerce hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}

		$this->initialized = true;

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'before_woocommerce_init', array( $this, 'declare_woocommerce_compatibility' ) );

		SW_Router::init();
		Queue::init();
		REST_API::init();
		Triggers::init();
		Analytics::init();
		Privacy::init();
		Frontend::init();

		if ( is_admin() ) {
			Admin\Admin::init();
			Admin\Metabox::init();
		}

		/**
		 * Fires once OptiNotify core hooks are registered.
		 *
		 * @param Plugin $plugin Plugin singleton instance.
		 */
		do_action( 'optinotify_loaded', $this );
	}

	/**
	 * Load plugin translation files.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'optinotify',
			false,
			dirname( plugin_basename( OPTINOTIFY_FILE ) ) . '/languages'
		);
	}

	/**
	 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
	 *
	 * @return void
	 */
	public function declare_woocommerce_compatibility(): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				OPTINOTIFY_FILE,
				true
			);
		}
	}
}
