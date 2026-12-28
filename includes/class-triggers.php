<?php
/**
 * Automated WordPress and WooCommerce push notification triggers.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

use OptiNotify\Admin\Metabox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Listens for WordPress and WooCommerce lifecycle events and dispatches
 * deduplicated automated push campaigns through OptiNotify\Queue.
 */
final class Triggers {

	/**
	 * Post meta key storing the per-post/per-product override.
	 */
	public const OVERRIDE_META_KEY = '_optinotify_send_override';

	/**
	 * Short-window lock duration in seconds to prevent duplicate triggers on burst saves.
	 */
	private const LOCK_TTL_SECONDS = 120;

	/**
	 * Default minimum percentage drop required for the price_drop trigger.
	 */
	private const DEFAULT_MIN_PRICE_DROP_PERCENT = 5;

	/**
	 * Supported automated trigger keys.
	 *
	 * @var array<int, string>
	 */
	private const TRIGGER_KEYS = array(
		'new_product',
		'sale_started',
		'back_in_stock',
		'price_drop',
		'new_post',
	);

	/**
	 * Default topic mapping per trigger key (filtered against configured topics).
	 *
	 * @var array<string, array<int, string>>
	 */
	private const DEFAULT_TRIGGER_TOPICS = array(
		'new_product'   => array( 'new_products' ),
		'back_in_stock' => array( 'new_products' ),
		'sale_started'  => array( 'offers' ),
		'price_drop'    => array( 'offers' ),
		'new_post'      => array( 'announcements' ),
	);

	/**
	 * Per-request snapshots of product price/sale state captured before save.
	 *
	 * @var array<int, array{price: float, regular_price: float, on_sale: bool, stock_status: string}>
	 */
	private static array $product_save_snapshots = array();

	/**
	 * Per-request snapshots of previous stock statuses captured before meta update or transition.
	 *
	 * @var array<int, string>
	 */
	private static array $stock_status_snapshots = array();

	/**
	 * Product IDs captured before `wc_scheduled_sales` transitions them onto sale.
	 *
	 * @var array<int, int>
	 */
	private static array $scheduled_sale_ids = array();

	/**
	 * Reset in-memory per-request trigger snapshots (useful in unit tests).
	 *
	 * @return void
	 */
	public static function reset_runtime_state(): void {
		self::$product_save_snapshots = array();
		self::$stock_status_snapshots = array();
		self::$scheduled_sale_ids     = array();
	}

	/**
	 * Register WordPress and (when active) WooCommerce automated trigger hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'transition_post_status', array( __CLASS__, 'handle_transition_post_status' ), 10, 3 );

		if ( self::is_woocommerce_active() ) {
			self::register_woocommerce_hooks();
		} else {
			add_action( 'woocommerce_loaded', array( __CLASS__, 'register_woocommerce_hooks' ) );
		}
	}

	/**
	 * Register WooCommerce product, stock, price, and scheduled sale hooks.
	 *
	 * @return void
	 */
	public static function register_woocommerce_hooks(): void {
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'snapshot_before_product_save' ), 10, 2 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'handle_product_update' ), 10, 2 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'handle_product_update' ), 10, 2 );
		add_action( 'update_post_meta', array( __CLASS__, 'snapshot_stock_status_before_meta_update' ), 10, 4 );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'handle_stock_status_change' ), 10, 3 );
		add_action( 'woocommerce_scheduled_sales', array( __CLASS__, 'snapshot_scheduled_sales' ), 5, 0 );
		add_action( 'woocommerce_scheduled_sales', array( __CLASS__, 'handle_scheduled_sales' ), 20, 1 );
		add_action( 'wc_after_products_starting_sales', array( __CLASS__, 'handle_scheduled_sales' ), 10, 1 );
	}

	/**
	 * Determine whether a trigger should fire given global settings and a per-post override.
	 *
	 * @param string $trigger_key Canonical trigger key.
	 * @param string $override    Per-post override ('default', 'force_on', or 'force_off').
	 * @return bool
	 */
	public static function should_fire( string $trigger_key, string $override ): bool {
		if ( ! in_array( $trigger_key, self::TRIGGER_KEYS, true ) ) {
			return false;
		}

		$normalized = Metabox::normalize_override( $override );

		if ( 'force_off' === $normalized ) {
			return false;
		}

		if ( 'force_on' === $normalized ) {
			return true;
		}

		$settings = self::get_settings();
		return ! empty( $settings['triggers'][ $trigger_key ]['enabled'] );
	}

	/**
	 * Render a notification template string using single-pass placeholder substitution.
	 *
	 * Supported placeholders: `{title}`, `{price}`, `{sale_price}`, `{discount_pct}`, `{site_name}`.
	 *
	 * @param string               $template Template text with `{placeholder}` tokens.
	 * @param array<string, mixed> $vars     Variable map keyed with or without curly braces.
	 * @return string
	 */
	public static function render_template( string $template, array $vars ): string {
		$site_name = array_key_exists( 'site_name', $vars )
			? (string) $vars['site_name']
			: (string) get_bloginfo( 'name' );

		$replacements = array(
			'{title}'        => '',
			'{price}'        => '',
			'{sale_price}'   => '',
			'{discount_pct}' => '',
			'{site_name}'    => $site_name,
		);

		foreach ( $vars as $key => $value ) {
			$raw_key = (string) $key;
			$token   = ( str_starts_with( $raw_key, '{' ) && str_ends_with( $raw_key, '}' ) )
				? $raw_key
				: '{' . $raw_key . '}';

			$replacements[ $token ] = is_scalar( $value ) ? (string) $value : '';
		}

		return strtr( $template, $replacements );
	}

	/**
	 * Resolve a product ID (including variations) to its parent product ID.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return int Parent product ID, or the original ID when already a parent/simple product.
	 */
	public static function resolve_parent_product_id( int $product_id ): int {
		if ( $product_id <= 0 ) {
			return 0;
		}

		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( is_object( $product ) && method_exists( $product, 'get_parent_id' ) ) {
				$parent_id = (int) $product->get_parent_id();
				if ( $parent_id > 0 ) {
					return $parent_id;
				}
			}
		}

		if ( function_exists( 'wp_get_post_parent_id' ) ) {
			$parent_id = (int) wp_get_post_parent_id( $product_id );
			if ( $parent_id > 0 ) {
				return $parent_id;
			}
		}

		return $product_id;
	}

	/**
	 * Classify a product price or sale transition into `sale_started`, `price_drop`, or null.
	 *
	 * Transitioning from not on sale to on sale returns `sale_started` and suppresses
	 * `price_drop` on the same save to prevent duplicate notifications.
	 *
	 * @param int   $product_id  Product ID.
	 * @param float $old_price   Previously persisted effective price.
	 * @param float $new_price   New effective price.
	 * @param bool  $was_on_sale Whether the product was previously on sale.
	 * @param bool  $is_on_sale  Whether the product is now on sale.
	 * @return string|null Trigger key ('sale_started' or 'price_drop') or null when no trigger qualifies.
	 */
	public static function handle_price_and_sale_change(
		int $product_id,
		float $old_price,
		float $new_price,
		bool $was_on_sale,
		bool $is_on_sale
	): ?string {
		$event = null;

		if ( ! $was_on_sale && $is_on_sale && $new_price > 0.0 ) {
			$event = 'sale_started';
		} elseif ( $old_price > 0.0 && $new_price > 0.0 && $new_price < $old_price ) {
			$drop_pct    = round( ( ( $old_price - $new_price ) / $old_price ) * 100.0, 4 );
			$min_percent = self::get_min_price_drop_percent();

			if ( $drop_pct >= (float) $min_percent ) {
				$event = 'price_drop';
			}
		}

		/**
		 * Filter the resolved price/sale trigger event for a product save.
		 *
		 * @param string|null $event       Resolved trigger key or null.
		 * @param int         $product_id  Product ID.
		 * @param float       $old_price   Previous price.
		 * @param float       $new_price   New price.
		 * @param bool        $was_on_sale Previous sale state.
		 * @param bool        $is_on_sale  New sale state.
		 */
		$filtered = apply_filters(
			'optinotify_price_change_trigger',
			$event,
			$product_id,
			$old_price,
			$new_price,
			$was_on_sale,
			$is_on_sale
		);

		return is_string( $filtered ) && '' !== $filtered ? $filtered : null;
	}

	/**
	 * Handle `transition_post_status` for New Post and New Product triggers.
	 *
	 * @param string      $new_status New post status.
	 * @param string      $old_status Previous post status.
	 * @param object|null $post       Post object.
	 * @return void
	 */
	public static function handle_transition_post_status( string $new_status, string $old_status, ?object $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		if ( ! is_object( $post ) || empty( $post->ID ) ) {
			return;
		}

		$post_id = (int) $post->ID;
		if ( $post_id <= 0 || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		$post_type = isset( $post->post_type ) ? (string) $post->post_type : (string) get_post_type( $post_id );

		if ( 'post' === $post_type ) {
			$trigger_key = 'new_post';
		} elseif ( 'product' === $post_type && self::is_woocommerce_active() ) {
			$trigger_key = 'new_product';
		} else {
			return;
		}

		$override = Metabox::resolve_effective_override( $post_id );
		if ( ! self::should_fire( $trigger_key, $override ) ) {
			return;
		}

		$vars = self::build_post_template_vars( $post_id, $post );
		self::dispatch_trigger( $trigger_key, $post_id, $vars );
	}

	/**
	 * Capture a product's persisted price, sale, and stock state before WooCommerce saves it.
	 *
	 * @param mixed $product    WooCommerce product object.
	 * @param mixed $data_store Optional WooCommerce data store instance.
	 * @return void
	 */
	public static function snapshot_before_product_save( mixed $product, mixed $data_store = null ): void {
		unset( $data_store );

		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return;
		}

		$product_id = (int) $product->get_id();
		if ( $product_id <= 0 ) {
			return;
		}

		$snapshot = self::read_persisted_product_snapshot( $product_id );
		if ( null === $snapshot ) {
			return;
		}

		self::$product_save_snapshots[ $product_id ] = $snapshot;
		if ( '' !== $snapshot['stock_status'] ) {
			self::$stock_status_snapshots[ $product_id ] = $snapshot['stock_status'];
		}
	}

	/**
	 * Handle `woocommerce_update_product` and `woocommerce_update_product_variation`
	 * to dispatch `sale_started` or `price_drop` campaigns.
	 *
	 * @param int   $product_id Saved product or variation ID.
	 * @param mixed $product    Optional WooCommerce product object.
	 * @return void
	 */
	public static function handle_product_update( int $product_id, mixed $product = null ): void {
		if ( $product_id <= 0 ) {
			return;
		}

		$snapshot = self::$product_save_snapshots[ $product_id ] ?? null;
		unset( self::$product_save_snapshots[ $product_id ] );

		if ( null === $snapshot ) {
			return;
		}

		if ( ! is_object( $product ) && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
		}

		if ( ! is_object( $product ) ) {
			return;
		}

		$parent_id = self::resolve_parent_product_id( $product_id );
		if ( $parent_id <= 0 || ! self::is_product_published( $parent_id ) ) {
			return;
		}

		// Suppress price/sale notifications if this product was just published in the same burst.
		if ( self::is_locked( 'new_product', $parent_id ) ) {
			return;
		}

		$is_on_sale = method_exists( $product, 'is_on_sale' ) ? (bool) $product->is_on_sale() : false;
		$new_price  = self::extract_product_effective_price( $product, $is_on_sale );

		$trigger_key = self::handle_price_and_sale_change(
			$product_id,
			$snapshot['price'],
			$new_price,
			$snapshot['on_sale'],
			$is_on_sale
		);

		if ( null === $trigger_key ) {
			return;
		}

		$override = Metabox::resolve_effective_override( $parent_id );
		if ( ! self::should_fire( $trigger_key, $override ) ) {
			return;
		}

		if ( 'price_drop' === $trigger_key && ! $is_on_sale ) {
			$reference_price = $snapshot['price'] > 0.0 ? $snapshot['price'] : $snapshot['regular_price'];
		} else {
			$reference_price = self::extract_product_regular_price( $product, $snapshot['regular_price'], $snapshot['price'] );
		}

		$vars = self::build_product_template_vars( $parent_id, $product, $reference_price, $new_price );

		self::dispatch_trigger( $trigger_key, $parent_id, $vars );
	}

	/**
	 * Snapshot `_stock_status` right before WordPress updates the post meta row.
	 *
	 * @param int    $meta_id    Meta row ID.
	 * @param int    $object_id  Product or variation post ID.
	 * @param string $meta_key   Meta key being updated.
	 * @param mixed  $meta_value New meta value.
	 * @return void
	 */
	public static function snapshot_stock_status_before_meta_update(
		int $meta_id,
		int $object_id,
		string $meta_key,
		mixed $meta_value
	): void {
		unset( $meta_id, $meta_value );

		if ( '_stock_status' !== $meta_key || $object_id <= 0 ) {
			return;
		}

		$previous = get_post_meta( $object_id, '_stock_status', true );
		if ( is_string( $previous ) && '' !== $previous ) {
			self::$stock_status_snapshots[ $object_id ] = sanitize_key( $previous );
		}
	}

	/**
	 * Handle `woocommerce_product_set_stock_status` for the Back-in-Stock trigger.
	 *
	 * Variable product restocks deduplicate to the parent product ID with a 120s lock.
	 *
	 * @param int    $product_id   Product or variation ID.
	 * @param string $stock_status New stock status ('instock', 'outofstock', 'onbackorder').
	 * @param mixed  $product      Optional WooCommerce product object.
	 * @return void
	 */
	public static function handle_stock_status_change( int $product_id, string $stock_status, mixed $product = null ): void {
		if ( $product_id <= 0 ) {
			return;
		}

		$new_status = sanitize_key( $stock_status );
		$old_status = self::$stock_status_snapshots[ $product_id ] ?? '';
		if ( '' === $old_status ) {
			$meta_status = get_post_meta( $product_id, '_stock_status', true );
			$old_status  = is_string( $meta_status ) ? sanitize_key( $meta_status ) : '';
		}

		self::$stock_status_snapshots[ $product_id ] = $new_status;

		if ( 'instock' !== $new_status || 'outofstock' !== $old_status ) {
			return;
		}

		$parent_id = self::resolve_parent_product_id( $product_id );
		if ( $parent_id <= 0 || ! self::is_product_published( $parent_id ) ) {
			return;
		}

		$override = Metabox::resolve_effective_override( $parent_id );
		if ( ! self::should_fire( 'back_in_stock', $override ) ) {
			return;
		}

		$parent_product = ( $parent_id !== $product_id && function_exists( 'wc_get_product' ) )
			? wc_get_product( $parent_id )
			: $product;

		$vars = self::build_product_template_vars( $parent_id, is_object( $parent_product ) ? $parent_product : null );
		self::dispatch_trigger( 'back_in_stock', $parent_id, $vars );
	}

	/**
	 * Capture product IDs scheduled to begin sales before WooCommerce updates them.
	 *
	 * @return void
	 */
	public static function snapshot_scheduled_sales(): void {
		if ( ! class_exists( 'WC_Data_Store' ) ) {
			return;
		}

		try {
			$data_store = \WC_Data_Store::load( 'product' );
			if ( is_object( $data_store ) && method_exists( $data_store, 'get_starting_sales' ) ) {
				$ids                      = $data_store->get_starting_sales();
				self::$scheduled_sale_ids = is_array( $ids ) ? array_map( 'absint', $ids ) : array();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Handle scheduled sales transitioning onto sale via `wc_after_products_starting_sales`
	 * or `woocommerce_scheduled_sales`.
	 *
	 * @param mixed $product_ids Optional list of product IDs starting sales.
	 * @return void
	 */
	public static function handle_scheduled_sales( mixed $product_ids = array() ): void {
		$ids = ( is_array( $product_ids ) && ! empty( $product_ids ) )
			? array_map( 'absint', $product_ids )
			: self::$scheduled_sale_ids;

		self::$scheduled_sale_ids = array();

		if ( empty( $ids ) ) {
			return;
		}

		foreach ( $ids as $product_id ) {
			if ( $product_id <= 0 ) {
				continue;
			}

			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
			if ( ! is_object( $product ) ) {
				continue;
			}

			if ( method_exists( $product, 'is_on_sale' ) && ! $product->is_on_sale() ) {
				continue;
			}

			$parent_id = self::resolve_parent_product_id( $product_id );
			if ( $parent_id <= 0 || ! self::is_product_published( $parent_id ) ) {
				continue;
			}

			$override = Metabox::resolve_effective_override( $parent_id );
			if ( ! self::should_fire( 'sale_started', $override ) ) {
				continue;
			}

			$regular_price = self::extract_product_regular_price( $product );
			$sale_price    = self::extract_product_effective_price( $product, true );
			$vars          = self::build_product_template_vars( $parent_id, $product, $regular_price, $sale_price );

			self::dispatch_trigger( 'sale_started', $parent_id, $vars );
		}
	}

	/**
	 * Create an automated campaign row and enqueue it via `Queue::enqueue_campaign()`,
	 * guarded by a 120-second transient lock keyed by trigger event and target ID.
	 *
	 * @param string               $trigger_key Canonical trigger key.
	 * @param int                  $target_id   Parent product ID or post ID.
	 * @param array<string, mixed> $vars        Template placeholder values.
	 * @return bool True when a campaign was created and enqueued, false otherwise.
	 */
	private static function dispatch_trigger( string $trigger_key, int $target_id, array $vars ): bool {
		global $wpdb;

		if ( $target_id <= 0 || self::is_locked( $trigger_key, $target_id ) ) {
			return false;
		}

		$settings       = self::get_settings();
		$trigger_config = self::get_trigger_config( $trigger_key, $settings );

		$title_raw = self::render_template( (string) ( $trigger_config['title'] ?? '' ), $vars );
		$body_raw  = self::render_template( (string) ( $trigger_config['body'] ?? '' ), $vars );

		$title = self::clean_notification_text( $title_raw, 191, false );
		$body  = self::clean_notification_text( $body_raw, 0, true );

		if ( '' === $title || '' === $body ) {
			return false;
		}

		$permalink = get_permalink( $target_id );
		$base_url  = is_string( $permalink ) && '' !== $permalink ? $permalink : home_url( '/' );

		$utm_campaign = substr( sanitize_key( 'auto_' . $trigger_key . '_' . $target_id ), 0, 128 );
		$target_url   = esc_url_raw(
			add_query_arg(
				array(
					'utm_source'   => 'optinotify',
					'utm_medium'   => 'webpush',
					'utm_campaign' => $utm_campaign,
				),
				$base_url
			)
		);

		if ( '' === $target_url ) {
			return false;
		}

		$image_url     = self::resolve_image_url( $target_id );
		$target_topics = self::resolve_target_topics( $trigger_key, $target_id, $settings );
		$created_by    = get_current_user_id();
		if ( $created_by <= 0 ) {
			$created_by = absint( get_post_field( 'post_author', $target_id ) );
		}

		$lock_key = self::build_lock_key( $trigger_key, $target_id );
		set_transient( $lock_key, time(), self::LOCK_TTL_SECONDS );

		$encoded_topics  = wp_json_encode( $target_topics );
		$campaigns_table = $wpdb->prefix . 'optinotify_campaigns';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin campaigns table.
		$inserted = $wpdb->insert(
			$campaigns_table,
			array(
				'title'         => $title,
				'body'          => $body,
				'image_url'     => substr( $image_url, 0, 512 ),
				'target_url'    => substr( $target_url, 0, 512 ),
				'utm_campaign'  => $utm_campaign,
				'campaign_type' => 'automated',
				'trigger_event' => substr( $trigger_key, 0, 64 ),
				'target_topics' => is_string( $encoded_topics ) ? $encoded_topics : '[]',
				'status'        => 'draft',
				'created_by'    => $created_by,
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( false === $inserted || (int) $wpdb->insert_id <= 0 ) {
			delete_transient( $lock_key );
			return false;
		}

		$campaign_id = (int) $wpdb->insert_id;
		$enqueued    = Queue::enqueue_campaign( $campaign_id );

		if ( ! $enqueued ) {
			delete_transient( $lock_key );
			return false;
		}

		return true;
	}

	/**
	 * Build the 120s lock transient key for a trigger event and parent target ID.
	 *
	 * @param string $trigger_key Trigger event key.
	 * @param int    $target_id   Parent product or post ID.
	 * @return string
	 */
	private static function build_lock_key( string $trigger_key, int $target_id ): string {
		return 'optinotify_trig_lock_' . sanitize_key( $trigger_key ) . '_' . $target_id;
	}

	/**
	 * Check whether a trigger lock is currently active for the given event and target ID.
	 *
	 * @param string $trigger_key Trigger event key.
	 * @param int    $target_id   Parent product or post ID.
	 * @return bool
	 */
	private static function is_locked( string $trigger_key, int $target_id ): bool {
		return false !== get_transient( self::build_lock_key( $trigger_key, $target_id ) );
	}

	/**
	 * Check whether WooCommerce is active in the current environment.
	 *
	 * @return bool
	 */
	private static function is_woocommerce_active(): bool {
		$active = class_exists( 'WooCommerce', false ) || function_exists( 'wc_get_product' );

		/**
		 * Filter whether WooCommerce automated triggers should register.
		 *
		 * @param bool $active True when WooCommerce is detected.
		 */
		return (bool) apply_filters( 'optinotify_is_woocommerce_active', $active );
	}

	/**
	 * Check whether a product (or parent product) has published status.
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	private static function is_product_published( int $product_id ): bool {
		$status = get_post_status( $product_id );
		if ( is_string( $status ) && '' !== $status ) {
			return 'publish' === $status;
		}

		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( is_object( $product ) && method_exists( $product, 'get_status' ) ) {
				return 'publish' === (string) $product->get_status();
			}
		}

		return false;
	}

	/**
	 * Read persisted price, sale, and stock meta for a product before a save overwrites it.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return array{price: float, regular_price: float, on_sale: bool, stock_status: string}|null
	 */
	private static function read_persisted_product_snapshot( int $product_id ): ?array {
		$regular_raw  = get_post_meta( $product_id, '_regular_price', true );
		$sale_raw     = get_post_meta( $product_id, '_sale_price', true );
		$price_raw    = get_post_meta( $product_id, '_price', true );
		$stock_status = get_post_meta( $product_id, '_stock_status', true );

		$regular_price = is_numeric( $regular_raw ) ? (float) $regular_raw : 0.0;
		$effective     = is_numeric( $price_raw ) ? (float) $price_raw : $regular_price;

		$was_on_sale = false;
		if ( is_numeric( $sale_raw ) && $regular_price > 0.0 && (float) $sale_raw < $regular_price ) {
			$from        = (int) get_post_meta( $product_id, '_sale_price_dates_from', true );
			$to          = (int) get_post_meta( $product_id, '_sale_price_dates_to', true );
			$now         = time();
			$was_on_sale = ( 0 === $from || $from <= $now ) && ( 0 === $to || $to >= $now );
		}

		return array(
			'price'         => $effective,
			'regular_price' => $regular_price,
			'on_sale'       => $was_on_sale,
			'stock_status'  => is_string( $stock_status ) ? sanitize_key( $stock_status ) : '',
		);
	}

	/**
	 * Extract the effective price from a WooCommerce product object.
	 *
	 * @param object $product    Product object.
	 * @param bool   $is_on_sale Whether the product is currently on sale.
	 * @return float
	 */
	private static function extract_product_effective_price( object $product, bool $is_on_sale ): float {
		if ( $is_on_sale && method_exists( $product, 'get_sale_price' ) ) {
			$sale_raw = $product->get_sale_price();
			if ( is_numeric( $sale_raw ) ) {
				return (float) $sale_raw;
			}
		}

		if ( method_exists( $product, 'get_price' ) ) {
			$price_raw = $product->get_price();
			if ( is_numeric( $price_raw ) ) {
				return (float) $price_raw;
			}
		}

		return 0.0;
	}

	/**
	 * Extract a product's regular/reference price for template rendering.
	 *
	 * @param object $product          Product object.
	 * @param float  $fallback_regular Fallback regular price from prior snapshot.
	 * @param float  $fallback_price   Fallback effective price from prior snapshot.
	 * @return float
	 */
	private static function extract_product_regular_price(
		object $product,
		float $fallback_regular = 0.0,
		float $fallback_price = 0.0
	): float {
		if ( method_exists( $product, 'get_regular_price' ) ) {
			$regular_raw = $product->get_regular_price();
			if ( is_numeric( $regular_raw ) && (float) $regular_raw > 0.0 ) {
				return (float) $regular_raw;
			}
		}

		if ( $fallback_regular > 0.0 ) {
			return $fallback_regular;
		}

		return $fallback_price;
	}

	/**
	 * Build template variables for a WordPress post or newly published product.
	 *
	 * @param int    $post_id Post or product ID.
	 * @param object $post    Post object.
	 * @return array<string, mixed>
	 */
	private static function build_post_template_vars( int $post_id, object $post ): array {
		$title = isset( $post->post_title ) ? (string) $post->post_title : get_post_field( 'post_title', $post_id );
		$vars  = array(
			'title'     => self::decode_entities( $title ),
			'site_name' => self::decode_entities( (string) get_bloginfo( 'name' ) ),
		);

		if ( isset( $post->post_type ) && 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post_id );
			if ( is_object( $product ) ) {
				$is_on_sale    = method_exists( $product, 'is_on_sale' ) ? (bool) $product->is_on_sale() : false;
				$regular_price = self::extract_product_regular_price( $product );
				$current_price = self::extract_product_effective_price( $product, $is_on_sale );
				return self::build_product_template_vars( $post_id, $product, $regular_price, $current_price );
			}
		}

		return $vars;
	}

	/**
	 * Build template variables for a WooCommerce product trigger.
	 *
	 * @param int         $parent_id     Parent product ID.
	 * @param object|null $product       Product object (parent or variation).
	 * @param float|null  $regular_price Optional regular/old price for discount calculation.
	 * @param float|null  $sale_price    Optional current/sale price.
	 * @return array<string, mixed>
	 */
	private static function build_product_template_vars(
		int $parent_id,
		?object $product = null,
		?float $regular_price = null,
		?float $sale_price = null
	): array {
		$parent_post  = get_post( $parent_id );
		$parent_title = ( is_object( $parent_post ) && isset( $parent_post->post_title ) )
			? (string) $parent_post->post_title
			: '';

		if ( '' === $parent_title && is_object( $product ) && method_exists( $product, 'get_name' ) ) {
			$parent_title = (string) $product->get_name();
		}

		if ( null === $regular_price && is_object( $product ) ) {
			$regular_price = self::extract_product_regular_price( $product );
		}

		if ( null === $sale_price && is_object( $product ) ) {
			$is_on_sale = method_exists( $product, 'is_on_sale' ) ? (bool) $product->is_on_sale() : false;
			$sale_price = self::extract_product_effective_price( $product, $is_on_sale );
		}

		$reg  = (float) ( $regular_price ?? 0.0 );
		$sale = (float) ( $sale_price ?? $reg );

		$discount_pct = 0;
		if ( $reg > 0.0 && $sale >= 0.0 && $sale < $reg ) {
			$discount_pct = (int) round( ( ( $reg - $sale ) / $reg ) * 100.0 );
		}

		return array(
			'title'        => self::decode_entities( $parent_title ),
			'price'        => $reg > 0.0 ? self::format_price( $reg ) : '',
			'sale_price'   => $sale > 0.0 ? self::format_price( $sale ) : '',
			'discount_pct' => (string) $discount_pct,
			'site_name'    => self::decode_entities( (string) get_bloginfo( 'name' ) ),
		);
	}

	/**
	 * Format a numeric price into plain text suitable for push notification copy.
	 *
	 * @param float $amount Monetary amount.
	 * @return string
	 */
	private static function format_price( float $amount ): string {
		if ( function_exists( 'wc_price' ) ) {
			$formatted = wp_strip_all_tags( (string) wc_price( $amount ) );
			return trim( self::decode_entities( $formatted ) );
		}

		return number_format( $amount, 2, '.', '' );
	}

	/**
	 * Resolve a featured image URL for a post or product.
	 *
	 * @param int $target_id Parent product or post ID.
	 * @return string Valid HTTP(S) image URL or empty string.
	 */
	private static function resolve_image_url( int $target_id ): string {
		$thumb_url = get_the_post_thumbnail_url( $target_id, 'large' );
		if ( is_string( $thumb_url ) && '' !== $thumb_url ) {
			return esc_url_raw( $thumb_url );
		}

		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $target_id );
			if ( is_object( $product ) && method_exists( $product, 'get_image_id' ) ) {
				$image_id = (int) $product->get_image_id();
				if ( $image_id > 0 ) {
					$url = wp_get_attachment_image_url( $image_id, 'large' );
					if ( is_string( $url ) && '' !== $url ) {
						return esc_url_raw( $url );
					}
				}
			}
		}

		return '';
	}

	/**
	 * Resolve target topic slugs for an automated trigger campaign.
	 *
	 * @param string               $trigger_key Trigger event key.
	 * @param int                  $target_id   Parent product or post ID.
	 * @param array<string, mixed> $settings    Plugin settings array.
	 * @return array<int, string>
	 */
	private static function resolve_target_topics( string $trigger_key, int $target_id, array $settings ): array {
		$default_topics    = self::DEFAULT_TRIGGER_TOPICS[ $trigger_key ] ?? array();
		$configured_topics = isset( $settings['topics'] ) && is_array( $settings['topics'] )
			? array_keys( $settings['topics'] )
			: array();

		$topics = ! empty( $configured_topics )
			? array_values( array_intersect( $default_topics, $configured_topics ) )
			: $default_topics;

		/**
		 * Filter target topic slugs for an automated trigger campaign.
		 *
		 * @param array<int, string> $topics      Topic slugs (empty array targets all active subscribers).
		 * @param string             $trigger_key Trigger event key.
		 * @param int                $target_id   Parent product or post ID.
		 */
		$filtered = apply_filters( 'optinotify_trigger_target_topics', $topics, $trigger_key, $target_id );

		if ( ! is_array( $filtered ) ) {
			return array();
		}

		return array_values( array_filter( array_map( 'sanitize_key', $filtered ) ) );
	}

	/**
	 * Retrieve plugin settings array merged with trigger defaults.
	 *
	 * @return array<string, mixed>
	 */
	private static function get_settings(): array {
		$settings = get_option( 'optinotify_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Retrieve configuration for a single trigger merged with canonical defaults.
	 *
	 * @param string               $trigger_key Trigger key.
	 * @param array<string, mixed> $settings    Current settings array.
	 * @return array<string, mixed>
	 */
	private static function get_trigger_config( string $trigger_key, array $settings ): array {
		$defaults = Activator::get_default_settings();
		$base     = $defaults['triggers'][ $trigger_key ] ?? array();
		$saved    = $settings['triggers'][ $trigger_key ] ?? array();

		return is_array( $saved ) ? array_merge( $base, $saved ) : $base;
	}

	/**
	 * Read the configured minimum percentage drop for the `price_drop` trigger.
	 *
	 * @return int
	 */
	private static function get_min_price_drop_percent(): int {
		$settings = self::get_settings();
		$raw      = $settings['triggers']['price_drop']['min_percent'] ?? self::DEFAULT_MIN_PRICE_DROP_PERCENT;
		$percent  = (int) $raw;

		return max( 1, min( 99, $percent ) );
	}

	/**
	 * Decode HTML entities in text used for push notification titles and bodies.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function decode_entities( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Sanitize, decode, and optionally truncate notification copy.
	 *
	 * @param string $text      Raw rendered template text.
	 * @param int    $max_len   Maximum byte/char length (0 for unlimited).
	 * @param bool   $multiline Whether to preserve line breaks.
	 * @return string
	 */
	private static function clean_notification_text( string $text, int $max_len, bool $multiline ): string {
		$decoded = self::decode_entities( $text );
		$cleaned = $multiline ? sanitize_textarea_field( $decoded ) : sanitize_text_field( $decoded );

		if ( $max_len > 0 ) {
			$cleaned = function_exists( 'mb_substr' )
				? mb_substr( $cleaned, 0, $max_len, 'UTF-8' )
				: substr( $cleaned, 0, $max_len );
		}

		return trim( $cleaned );
	}
}
