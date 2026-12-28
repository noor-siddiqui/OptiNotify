<?php
/**
 * Unit tests for OptiNotify\Triggers and OptiNotify\Admin\Metabox.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use OptiNotify\Activator;
use OptiNotify\Admin\Metabox;
use OptiNotify\Queue;
use OptiNotify\Triggers;
use PHPUnit\Framework\TestCase;

/**
 * In-memory WPDB double supporting campaign inserts/updates for trigger tests.
 */
final class TriggersTestFakeWPDB extends OptiNotify_Test_WPDB {

	/** @var array<int, array<string, mixed>> */
	public array $campaigns = array();

	public int $insert_id = 0;

	public function get_row( string $query, string $output = OBJECT ): array|object|null {
		if ( preg_match( '/FROM\s+\w+optinotify_campaigns\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $m ) ) {
			$row = $this->campaigns[ (int) $m[1] ] ?? null;
			if ( null === $row ) {
				return null;
			}
			return ARRAY_A === $output ? $row : (object) $row;
		}
		return null;
	}

	public function insert( string $table, array $data, array|string|null $format = null ): int|false {
		unset( $format );
		if ( str_ends_with( $table, 'optinotify_campaigns' ) ) {
			$this->insert_id                     = empty( $this->campaigns ) ? 1 : max( array_keys( $this->campaigns ) ) + 1;
			$data['id']                          = $this->insert_id;
			$this->campaigns[ $this->insert_id ] = $data;
			return 1;
		}
		return false;
	}

	public function update( string $table, array $data, array $where, array|string|null $format = null, array|string|null $where_format = null ): int|false {
		unset( $format, $where_format );
		$id = isset( $where['id'] ) ? (int) $where['id'] : 0;
		if ( str_ends_with( $table, 'optinotify_campaigns' ) && isset( $this->campaigns[ $id ] ) ) {
			$this->campaigns[ $id ] = array_merge( $this->campaigns[ $id ], $data );
			return 1;
		}
		return 0;
	}
}

/**
 * Minimal WooCommerce product double for trigger tests.
 */
final class TriggersTestFakeProduct {

	public int $id;
	public int $parent_id;
	public string $name;
	public string $status;
	public string $regular_price;
	public string $sale_price;
	public string $price;
	public bool $on_sale;
	public string $stock_status;
	public int $image_id;

	public function __construct( array $props = array() ) {
		$this->id            = (int) ( $props['id'] ?? 0 );
		$this->parent_id     = (int) ( $props['parent_id'] ?? 0 );
		$this->name          = (string) ( $props['name'] ?? 'Sample Product' );
		$this->status        = (string) ( $props['status'] ?? 'publish' );
		$this->regular_price = (string) ( $props['regular_price'] ?? '100' );
		$this->sale_price    = (string) ( $props['sale_price'] ?? '' );
		$this->price         = (string) ( $props['price'] ?? $this->regular_price );
		$this->on_sale       = (bool) ( $props['on_sale'] ?? false );
		$this->stock_status  = (string) ( $props['stock_status'] ?? 'instock' );
		$this->image_id      = (int) ( $props['image_id'] ?? 0 );
	}

	public function get_id(): int {
		return $this->id;
	}

	public function get_parent_id(): int {
		return $this->parent_id;
	}

	public function get_name(): string {
		return $this->name;
	}

	public function get_status(): string {
		return $this->status;
	}

	public function get_regular_price(): string {
		return $this->regular_price;
	}

	public function get_sale_price(): string {
		return $this->sale_price;
	}

	public function get_price(): string {
		return $this->price;
	}

	public function is_on_sale(): bool {
		return $this->on_sale;
	}

	public function get_stock_status(): string {
		return $this->stock_status;
	}

	public function get_image_id(): int {
		return $this->image_id;
	}
}

$GLOBALS['optinotify_test_wc_products'] = array();

if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( int $product_id ): ?TriggersTestFakeProduct {
		return $GLOBALS['optinotify_test_wc_products'][ $product_id ] ?? null;
	}
}

final class TriggersTest extends TestCase {

	private TriggersTestFakeWPDB $fake_wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->fake_wpdb = new TriggersTestFakeWPDB();
		$GLOBALS['wpdb'] = $this->fake_wpdb;

		$GLOBALS['optinotify_test_options']               = array(
			'optinotify_settings' => Activator::get_default_settings(),
		);
		$GLOBALS['optinotify_test_transients']            = array();
		$GLOBALS['optinotify_test_transient_expirations'] = array();
		$GLOBALS['optinotify_test_hooks']                 = array();
		$GLOBALS['optinotify_test_as_actions']            = array();
		$GLOBALS['optinotify_test_wp_cron']               = array();
		$GLOBALS['optinotify_test_posts']                 = array();
		$GLOBALS['optinotify_test_post_meta']             = array();
		$GLOBALS['optinotify_test_meta_boxes']            = array();
		$GLOBALS['optinotify_test_autosaves']             = array();
		$GLOBALS['optinotify_test_revisions']             = array();
		$GLOBALS['optinotify_test_capabilities']          = array();
		$GLOBALS['optinotify_test_valid_nonces']          = array();
		$GLOBALS['optinotify_test_current_user_id']       = 7;
		$GLOBALS['optinotify_test_blogname']              = 'OptiNotify Test Shop';
		$GLOBALS['optinotify_test_home_url']              = 'https://example.test';
		$GLOBALS['optinotify_test_wc_products']           = array();
		$_POST                                            = array();

		Triggers::reset_runtime_state();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	public function test_sale_started_suppresses_price_drop_on_same_save(): void {
		$settings                                     = Activator::get_default_settings();
		$settings['triggers']['sale_started']['enabled'] = true;
		$settings['triggers']['price_drop']['enabled']   = true;
		$settings['triggers']['price_drop']['min_percent'] = 5;
		update_option( 'optinotify_settings', $settings );

		// Direct evaluator check: regular price 100 (not on sale) -> sale price 75 (on sale).
		$event = Triggers::handle_price_and_sale_change( 42, 100.0, 75.0, false, true );
		$this->assertSame( 'sale_started', $event );
		$this->assertNotSame( 'price_drop', $event );

		// Full WooCommerce save cycle check: must enqueue only ONE campaign ('sale_started'), never 'price_drop'.
		$GLOBALS['optinotify_test_posts'][42] = (object) array(
			'ID'          => 42,
			'post_type'   => 'product',
			'post_status' => 'publish',
			'post_title'  => 'Winter Jacket',
			'post_author' => 7,
			'permalink'   => 'https://example.test/product/winter-jacket/',
		);
		update_post_meta( 42, '_regular_price', '100' );
		update_post_meta( 42, '_sale_price', '' );
		update_post_meta( 42, '_price', '100' );

		$updated_product = new TriggersTestFakeProduct(
			array(
				'id'            => 42,
				'parent_id'     => 0,
				'name'          => 'Winter Jacket',
				'status'        => 'publish',
				'regular_price' => '100',
				'sale_price'    => '75',
				'price'         => '75',
				'on_sale'       => true,
			)
		);
		$GLOBALS['optinotify_test_wc_products'][42] = $updated_product;

		Triggers::init();
		do_action( 'woocommerce_before_product_object_save', $updated_product, null );

		// Simulate WC updating DB meta during save.
		update_post_meta( 42, '_sale_price', '75' );
		update_post_meta( 42, '_price', '75' );

		do_action( 'woocommerce_update_product', 42, $updated_product );

		$this->assertCount( 1, $this->fake_wpdb->campaigns );
		$campaign = reset( $this->fake_wpdb->campaigns );
		$this->assertSame( 'automated', $campaign['campaign_type'] );
		$this->assertSame( 'sale_started', $campaign['trigger_event'] );
		$this->assertSame( 'queued', $campaign['status'] );
		$this->assertCount( 1, $GLOBALS['optinotify_test_as_actions'] );
	}

	public function test_price_drop_respects_minimum_percent_threshold(): void {
		$settings                                          = Activator::get_default_settings();
		$settings['triggers']['price_drop']['min_percent'] = 5;
		update_option( 'optinotify_settings', $settings );

		// 3% drop (100 -> 97) is below 5% threshold.
		$this->assertNull( Triggers::handle_price_and_sale_change( 10, 100.0, 97.0, false, false ) );

		// 10% drop (100 -> 90) meets 5% threshold.
		$this->assertSame( 'price_drop', Triggers::handle_price_and_sale_change( 10, 100.0, 90.0, false, false ) );

		// Exact boundary 5% drop (100 -> 95) meets threshold.
		$this->assertSame( 'price_drop', Triggers::handle_price_and_sale_change( 10, 100.0, 95.0, false, false ) );

		// Custom 15% threshold suppresses 10% drop and allows 20% drop.
		$settings['triggers']['price_drop']['min_percent'] = 15;
		update_option( 'optinotify_settings', $settings );
		$this->assertNull( Triggers::handle_price_and_sale_change( 10, 100.0, 90.0, false, false ) );
		$this->assertSame( 'price_drop', Triggers::handle_price_and_sale_change( 10, 100.0, 80.0, false, false ) );
	}

	public function test_variation_restock_deduplicates_to_parent_product_with_lock(): void {
		$settings                                         = Activator::get_default_settings();
		$settings['triggers']['back_in_stock']['enabled'] = true;
		update_option( 'optinotify_settings', $settings );

		$GLOBALS['optinotify_test_posts'][50] = (object) array(
			'ID'          => 50,
			'post_type'   => 'product',
			'post_status' => 'publish',
			'post_title'  => 'Classic Tee',
			'post_author' => 7,
			'permalink'   => 'https://example.test/product/classic-tee/',
		);
		$GLOBALS['optinotify_test_wc_products'][50] = new TriggersTestFakeProduct(
			array(
				'id'           => 50,
				'parent_id'    => 0,
				'name'         => 'Classic Tee',
				'status'       => 'publish',
				'stock_status' => 'instock',
			)
		);

		foreach ( array( 51, 52, 53 ) as $variation_id ) {
			$GLOBALS['optinotify_test_posts'][ $variation_id ] = (object) array(
				'ID'          => $variation_id,
				'post_type'   => 'product_variation',
				'post_status' => 'publish',
				'post_parent' => 50,
			);
			$GLOBALS['optinotify_test_wc_products'][ $variation_id ] = new TriggersTestFakeProduct(
				array(
					'id'           => $variation_id,
					'parent_id'    => 50,
					'name'         => 'Classic Tee - Variant ' . $variation_id,
					'status'       => 'publish',
					'stock_status' => 'outofstock',
				)
			);
			update_post_meta( $variation_id, '_stock_status', 'outofstock' );
			$this->assertSame( 50, Triggers::resolve_parent_product_id( $variation_id ) );
		}

		Triggers::init();

		// Restock all 3 variations from outofstock -> instock in the same burst.
		foreach ( array( 51, 52, 53 ) as $variation_id ) {
			$var_product               = $GLOBALS['optinotify_test_wc_products'][ $variation_id ];
			$var_product->stock_status = 'instock';
			update_post_meta( $variation_id, '_stock_status', 'instock' );
			do_action( 'woocommerce_product_set_stock_status', $variation_id, 'instock', $var_product );
		}

		$this->assertCount( 1, $this->fake_wpdb->campaigns );
		$campaign = reset( $this->fake_wpdb->campaigns );
		$this->assertSame( 'automated', $campaign['campaign_type'] );
		$this->assertSame( 'back_in_stock', $campaign['trigger_event'] );
		$this->assertStringContainsString( 'Classic Tee', $campaign['title'] );
		$this->assertStringContainsString( 'https://example.test/product/classic-tee/', $campaign['target_url'] );
		$this->assertSame( 'queued', $campaign['status'] );

		$this->assertCount( 1, $GLOBALS['optinotify_test_as_actions'] );
		$this->assertSame( Queue::HOOK_PROCESS_BATCH, $GLOBALS['optinotify_test_as_actions'][0]['hook'] );

		// Lock transient must exist for parent product #50 with 120s TTL.
		$this->assertNotFalse( get_transient( 'optinotify_trig_lock_back_in_stock_50' ) );
		$this->assertSame( 120, $GLOBALS['optinotify_test_transient_expirations']['optinotify_trig_lock_back_in_stock_50'] );
	}

	public function test_metabox_override_force_on_and_force_off(): void {
		$settings = Activator::get_default_settings();

		// Globally disabled: force_on overrides, default suppresses.
		$settings['triggers']['new_post']['enabled'] = false;
		update_option( 'optinotify_settings', $settings );

		$this->assertFalse( Triggers::should_fire( 'new_post', 'default' ) );
		$this->assertTrue( Triggers::should_fire( 'new_post', 'force_on' ) );
		$this->assertFalse( Triggers::should_fire( 'new_post', 'force_off' ) );

		// Globally enabled: force_off suppresses, default fires.
		$settings['triggers']['new_post']['enabled'] = true;
		update_option( 'optinotify_settings', $settings );

		$this->assertTrue( Triggers::should_fire( 'new_post', 'default' ) );
		$this->assertTrue( Triggers::should_fire( 'new_post', 'force_on' ) );
		$this->assertFalse( Triggers::should_fire( 'new_post', 'force_off' ) );

		// Unknown trigger key never fires even with force_on.
		$this->assertFalse( Triggers::should_fire( 'unknown_event', 'force_on' ) );
	}

	public function test_render_template_replaces_placeholders(): void {
		$template = 'Sale on {title} at {site_name}! Now {sale_price} (was {price}, {discount_pct}% off).';
		$rendered = Triggers::render_template(
			$template,
			array(
				'title'        => 'Running Shoes',
				'price'        => '$100.00',
				'sale_price'   => '$75.00',
				'discount_pct' => '25',
				'site_name'    => 'Acme Store',
			)
		);

		$this->assertSame(
			'Sale on Running Shoes at Acme Store! Now $75.00 (was $100.00, 25% off).',
			$rendered
		);

		// Single-pass replacement prevents secondary placeholder injection from title.
		$safe = Triggers::render_template(
			'{title} - {site_name}',
			array(
				'title'     => 'Shirt {site_name}',
				'site_name' => 'My Shop',
			)
		);
		$this->assertSame( 'Shirt {site_name} - My Shop', $safe );
	}

	public function test_metabox_registers_renders_and_saves_with_nonce_and_capability(): void {
		Metabox::init();
		do_action( 'add_meta_boxes' );

		$this->assertArrayHasKey( 'optinotify-trigger-override', $GLOBALS['optinotify_test_meta_boxes']['post'] );
		$this->assertArrayHasKey( 'optinotify-trigger-override', $GLOBALS['optinotify_test_meta_boxes']['product'] );
		$this->assertSame(
			'OptiNotify Push Notification',
			$GLOBALS['optinotify_test_meta_boxes']['post']['optinotify-trigger-override']['title']
		);

		$post = (object) array(
			'ID'          => 88,
			'post_type'   => 'post',
			'post_status' => 'draft',
		);
		update_post_meta( 88, Metabox::META_KEY, 'force_off' );

		ob_start();
		Metabox::render_meta_box( $post );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( Metabox::NONCE_FIELD, $html );
		$this->assertStringContainsString( 'value="default"', $html );
		$this->assertStringContainsString( 'value="force_on"', $html );
		$this->assertStringContainsString( 'value="force_off" selected="selected"', $html );

		// Reject save without capability.
		$GLOBALS['optinotify_test_capabilities']['edit_post'] = false;
		$_POST = array(
			Metabox::NONCE_FIELD       => wp_create_nonce( Metabox::NONCE_ACTION ),
			'optinotify_send_override' => 'force_on',
		);
		Metabox::save_meta_box( 88, $post );
		$this->assertSame( 'force_off', get_post_meta( 88, Metabox::META_KEY, true ) );

		// Reject save with bad nonce.
		$GLOBALS['optinotify_test_capabilities']['edit_post'] = true;
		$_POST = array(
			Metabox::NONCE_FIELD       => 'bad-nonce',
			'optinotify_send_override' => 'force_on',
		);
		Metabox::save_meta_box( 88, $post );
		$this->assertSame( 'force_off', get_post_meta( 88, Metabox::META_KEY, true ) );

		// Reject autosave.
		$GLOBALS['optinotify_test_autosaves'][88] = true;
		$_POST = array(
			Metabox::NONCE_FIELD       => wp_create_nonce( Metabox::NONCE_ACTION ),
			'optinotify_send_override' => 'force_on',
		);
		Metabox::save_meta_box( 88, $post );
		$this->assertSame( 'force_off', get_post_meta( 88, Metabox::META_KEY, true ) );
		unset( $GLOBALS['optinotify_test_autosaves'][88] );

		// Accept valid save.
		Metabox::save_meta_box( 88, $post );
		$this->assertSame( 'force_on', get_post_meta( 88, Metabox::META_KEY, true ) );

		// Invalid override value normalizes to 'default'.
		$_POST['optinotify_send_override'] = 'bogus_value';
		Metabox::save_meta_box( 88, $post );
		$this->assertSame( 'default', get_post_meta( 88, Metabox::META_KEY, true ) );
	}

	public function test_transition_post_status_handles_new_post_new_product_and_overrides(): void {
		$settings                                     = Activator::get_default_settings();
		$settings['triggers']['new_post']['enabled']  = true;
		$settings['triggers']['new_product']['enabled'] = false;
		update_option( 'optinotify_settings', $settings );

		Triggers::init();

		$post = (object) array(
			'ID'          => 101,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => 'Launch Day Announcement',
			'post_author' => 7,
			'permalink'   => 'https://example.test/launch-day/',
		);
		$GLOBALS['optinotify_test_posts'][101] = $post;

		// Draft -> Publish fires once.
		do_action( 'transition_post_status', 'publish', 'draft', $post );
		$this->assertCount( 1, $this->fake_wpdb->campaigns );
		$this->assertSame( 'new_post', $this->fake_wpdb->campaigns[1]['trigger_event'] );

		// Publish -> Publish update must NOT re-fire.
		do_action( 'transition_post_status', 'publish', 'publish', $post );
		$this->assertCount( 1, $this->fake_wpdb->campaigns );

		// New product globally disabled, but force_on override triggers it.
		$product_post = (object) array(
			'ID'          => 102,
			'post_type'   => 'product',
			'post_status' => 'publish',
			'post_title'  => 'Limited Edition Mug',
			'post_author' => 7,
			'permalink'   => 'https://example.test/product/mug/',
		);
		$GLOBALS['optinotify_test_posts'][102]       = $product_post;
		$GLOBALS['optinotify_test_wc_products'][102] = new TriggersTestFakeProduct(
			array(
				'id'            => 102,
				'name'          => 'Limited Edition Mug',
				'status'        => 'publish',
				'regular_price' => '29',
				'price'         => '29',
			)
		);
		update_post_meta( 102, Metabox::META_KEY, 'force_on' );

		do_action( 'transition_post_status', 'publish', 'draft', $product_post );
		$this->assertCount( 2, $this->fake_wpdb->campaigns );
		$this->assertSame( 'new_product', $this->fake_wpdb->campaigns[2]['trigger_event'] );
	}

	public function test_scheduled_sales_and_wc_inactive_behavior(): void {
		$settings                                        = Activator::get_default_settings();
		$settings['triggers']['sale_started']['enabled'] = true;
		update_option( 'optinotify_settings', $settings );

		// When WooCommerce is inactive, WooCommerce hooks must not register.
		add_filter( 'optinotify_is_woocommerce_active', '__return_false' );
		Triggers::init();
		$this->assertArrayHasKey( 'transition_post_status', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayNotHasKey( 'woocommerce_product_set_stock_status', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayNotHasKey( 'woocommerce_update_product_variation', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayNotHasKey( 'woocommerce_scheduled_sales', $GLOBALS['optinotify_test_hooks']['action'] );

		// Re-initialize with WooCommerce active and test scheduled sales.
		$GLOBALS['optinotify_test_hooks'] = array();
		Triggers::init();
		$this->assertArrayHasKey( 'woocommerce_update_product', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 'woocommerce_update_product_variation', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 'woocommerce_scheduled_sales', $GLOBALS['optinotify_test_hooks']['action'] );

		$GLOBALS['optinotify_test_posts'][77] = (object) array(
			'ID'          => 77,
			'post_type'   => 'product',
			'post_status' => 'publish',
			'post_title'  => 'Flash Deal Watch',
			'post_author' => 7,
			'permalink'   => 'https://example.test/product/flash-watch/',
		);
		$GLOBALS['optinotify_test_wc_products'][77] = new TriggersTestFakeProduct(
			array(
				'id'            => 77,
				'name'          => 'Flash Deal Watch',
				'status'        => 'publish',
				'regular_price' => '200',
				'sale_price'    => '140',
				'price'         => '140',
				'on_sale'       => true,
			)
		);

		do_action( 'wc_after_products_starting_sales', array( 77 ) );
		// Repeating via woocommerce_scheduled_sales within 120s lock must deduplicate.
		do_action( 'woocommerce_scheduled_sales', array( 77 ) );

		$this->assertCount( 1, $this->fake_wpdb->campaigns );
		$this->assertSame( 'sale_started', $this->fake_wpdb->campaigns[1]['trigger_event'] );
	}

	public function test_non_sale_regular_price_drop_and_variation_update_hook_render_correct_discount(): void {
		$settings                                          = Activator::get_default_settings();
		$settings['triggers']['price_drop']['enabled']     = true;
		$settings['triggers']['price_drop']['min_percent'] = 5;
		$settings['triggers']['price_drop']['body']        = 'Was {price}, now {sale_price} ({discount_pct}% off) at {site_name}.';
		update_option( 'optinotify_settings', $settings );

		Triggers::init();

		// 1. Non-sale simple product regular price drop: 100 -> 90 (10% drop).
		$GLOBALS['optinotify_test_posts'][61] = (object) array(
			'ID'          => 61,
			'post_type'   => 'product',
			'post_status' => 'publish',
			'post_title'  => 'Canvas Backpack',
			'post_author' => 7,
			'permalink'   => 'https://example.test/product/canvas-backpack/',
		);
		update_post_meta( 61, '_regular_price', '100' );
		update_post_meta( 61, '_sale_price', '' );
		update_post_meta( 61, '_price', '100' );

		$simple_product = new TriggersTestFakeProduct(
			array(
				'id'            => 61,
				'parent_id'     => 0,
				'name'          => 'Canvas Backpack',
				'status'        => 'publish',
				'regular_price' => '90',
				'sale_price'    => '',
				'price'         => '90',
				'on_sale'       => false,
			)
		);
		$GLOBALS['optinotify_test_wc_products'][61] = $simple_product;

		do_action( 'woocommerce_before_product_object_save', $simple_product, null );
		update_post_meta( 61, '_regular_price', '90' );
		update_post_meta( 61, '_price', '90' );
		do_action( 'woocommerce_update_product', 61, $simple_product );

		$this->assertCount( 1, $this->fake_wpdb->campaigns );
		$this->assertSame( 'price_drop', $this->fake_wpdb->campaigns[1]['trigger_event'] );
		$this->assertSame(
			'Was 100.00, now 90.00 (10% off) at OptiNotify Test Shop.',
			$this->fake_wpdb->campaigns[1]['body']
		);

		// 2. Variation regular price drop: 200 -> 150 (25% drop) fired via woocommerce_update_product_variation.
		$GLOBALS['optinotify_test_posts'][62] = (object) array(
			'ID'          => 62,
			'post_type'   => 'product',
			'post_status' => 'publish',
			'post_title'  => 'Merino Sweater',
			'post_author' => 7,
			'permalink'   => 'https://example.test/product/merino-sweater/',
		);
		$GLOBALS['optinotify_test_posts'][63] = (object) array(
			'ID'          => 63,
			'post_type'   => 'product_variation',
			'post_status' => 'publish',
			'post_parent' => 62,
		);
		update_post_meta( 63, '_regular_price', '200' );
		update_post_meta( 63, '_sale_price', '' );
		update_post_meta( 63, '_price', '200' );

		$variation_product = new TriggersTestFakeProduct(
			array(
				'id'            => 63,
				'parent_id'     => 62,
				'name'          => 'Merino Sweater - Large',
				'status'        => 'publish',
				'regular_price' => '150',
				'sale_price'    => '',
				'price'         => '150',
				'on_sale'       => false,
			)
		);
		$GLOBALS['optinotify_test_wc_products'][63] = $variation_product;

		do_action( 'woocommerce_before_product_object_save', $variation_product, null );
		update_post_meta( 63, '_regular_price', '150' );
		update_post_meta( 63, '_price', '150' );
		do_action( 'woocommerce_update_product_variation', 63, $variation_product );

		$this->assertCount( 2, $this->fake_wpdb->campaigns );
		$this->assertSame( 'price_drop', $this->fake_wpdb->campaigns[2]['trigger_event'] );
		$this->assertSame( 'Price Drop: Merino Sweater', $this->fake_wpdb->campaigns[2]['title'] );
		$this->assertSame(
			'Was 200.00, now 150.00 (25% off) at OptiNotify Test Shop.',
			$this->fake_wpdb->campaigns[2]['body']
		);
	}
}
