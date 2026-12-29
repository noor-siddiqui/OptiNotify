<?php
/**
 * Unit tests for OptiNotify\Frontend.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use OptiNotify\Frontend;
use PHPUnit\Framework\TestCase;

final class FrontendTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['optinotify_test_options']           = array();
		$GLOBALS['optinotify_test_hooks']             = array();
		$GLOBALS['optinotify_test_home_url']          = 'https://example.test';
		$GLOBALS['optinotify_test_blogname']          = 'OptiNotify Test Store';
		$GLOBALS['optinotify_test_site_icon_url']     = '';
		$GLOBALS['optinotify_test_enqueued_styles']   = array();
		$GLOBALS['optinotify_test_enqueued_scripts']  = array();
		$GLOBALS['optinotify_test_localized_scripts'] = array();
		$GLOBALS['optinotify_test_shortcodes']        = array();
		$GLOBALS['optinotify_test_is_admin']          = false;
		Frontend::reset_nav_bell_state();
	}

	public function test_script_loader_tag_adds_litespeed_and_cloudflare_excludes(): void {
		$optinotify_tag = '<script src="https://example.test/wp-content/plugins/optinotify/assets/js/optinotify-client.js" id="optinotify-client-js"></script>';
		$filtered       = Frontend::filter_script_loader_tag( $optinotify_tag, 'optinotify-client' );

		$this->assertStringContainsString( 'data-no-optimize="1"', $filtered );
		$this->assertStringContainsString( 'data-cfasync="false"', $filtered );

		// Running twice must not duplicate attributes.
		$filtered_twice = Frontend::filter_script_loader_tag( $filtered, 'optinotify-client' );
		$this->assertSame( 1, substr_count( $filtered_twice, 'data-no-optimize="1"' ) );
		$this->assertSame( 1, substr_count( $filtered_twice, 'data-cfasync="false"' ) );

		// Unrelated handles remain untouched.
		$other_tag = '<script src="https://example.test/theme.js" id="theme-js"></script>';
		$this->assertSame( $other_tag, Frontend::filter_script_loader_tag( $other_tag, 'theme-script' ) );
	}

	public function test_bell_shortcode_renders_widget_container_and_topics(): void {
		update_option(
			'optinotify_settings',
			array(
				'topics' => array(
					'new_products' => 'New Products',
					'offers'       => 'Special Offers',
					'vip_drops'    => 'VIP Drops',
				),
			)
		);

		$html = Frontend::render_bell_shortcode();

		$this->assertStringContainsString( 'optinotify-bell', $html );
		$this->assertStringContainsString( 'type="checkbox"', $html );
		$this->assertStringContainsString( 'value="new_products"', $html );
		$this->assertStringContainsString( 'New Products', $html );
		$this->assertStringContainsString( 'value="offers"', $html );
		$this->assertStringContainsString( 'Special Offers', $html );
		$this->assertStringContainsString( 'value="vip_drops"', $html );
		$this->assertStringContainsString( 'VIP Drops', $html );
		$this->assertStringContainsString( 'optinotify-bell__recent', $html );
		$this->assertStringContainsString( 'optinotify-bell__unsubscribe-btn', $html );
	}

	public function test_render_manifest_link_outputs_only_when_enabled(): void {
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( 'optinotify_settings', array( 'serve_manifest' => false ) );

		ob_start();
		Frontend::render_manifest_link();
		$disabled_output = (string) ob_get_clean();
		$this->assertSame( '', $disabled_output );

		update_option( 'optinotify_settings', array( 'serve_manifest' => true ) );

		ob_start();
		Frontend::render_manifest_link();
		$enabled_output = (string) ob_get_clean();
		$this->assertStringContainsString( '<link rel="manifest"', $enabled_output );
		$this->assertStringContainsString( 'https://example.test/optinotify-manifest.json', $enabled_output );
	}

	public function test_enqueue_assets_localizes_public_config_without_secrets(): void {
		update_option( 'permalink_structure', '/%postname%/' );
		update_option(
			'optinotify_settings',
			array(
				'firebase_web_config'   => array(
					'apiKey'            => 'AIzaPublicKey',
					'projectId'         => 'optinotify-proj',
					'messagingSenderId' => '9876543210',
					'appId'             => '1:9876543210:web:abc123',
					'private_key'       => 'TOP-SECRET-KEY',
				),
				'service_account'       => array(
					'private_key'  => '-----BEGIN PRIVATE KEY-----SECRET',
					'client_email' => 'sa@optinotify-proj.iam.gserviceaccount.com',
				),
				'vapid_public_key'      => 'BVapidPublicKey',
				'optin_mode'            => 'slide_in',
				'slide_in_delay'        => 8,
				'slide_in_scroll'       => 45,
				'slide_in_pageviews'    => 2,
				'dismiss_cooldown_days' => 14,
				'ios_pwa_guide'         => true,
				'topics'                => array(
					'offers' => 'Offers',
				),
			)
		);

		Frontend::enqueue_assets();

		$this->assertArrayHasKey( 'optinotify-public', $GLOBALS['optinotify_test_enqueued_styles'] );
		$this->assertArrayHasKey( 'optinotify-client', $GLOBALS['optinotify_test_enqueued_scripts'] );
		$this->assertArrayHasKey( 'optiNotifyConfig', $GLOBALS['optinotify_test_localized_scripts']['optinotify-client'] );

		$cfg = $GLOBALS['optinotify_test_localized_scripts']['optinotify-client']['optiNotifyConfig'];
		$this->assertSame( 'AIzaPublicKey', $cfg['firebase']['apiKey'] );
		$this->assertSame( 'optinotify-proj', $cfg['firebase']['projectId'] );
		$this->assertSame( 'BVapidPublicKey', $cfg['vapidKey'] );
		$this->assertSame( 'https://example.test/optinotify-sw.js', $cfg['swUrl'] );
		$this->assertSame( 'https://example.test/?optinotify_sw=1', $cfg['swFallbackUrl'] );
		$this->assertSame( '/', $cfg['swScope'] );
		$this->assertSame( 'https://example.test/wp-json/optinotify/v1/subscribe', $cfg['rest']['subscribe'] );
		$this->assertSame( 'https://example.test/wp-json/optinotify/v1/session', $cfg['rest']['session'] );
		$this->assertSame( 'https://example.test/wp-json/optinotify/v1/recent', $cfg['rest']['recent'] );
		$this->assertNotEmpty( $cfg['nonce'] );
		$this->assertSame( 'slide_in', $cfg['optinMode'] );
		$this->assertSame( 8, $cfg['slideInDelay'] );
		$this->assertSame( 45, $cfg['slideInScroll'] );
		$this->assertSame( 2, $cfg['slideInPageviews'] );
		$this->assertSame( 14, $cfg['dismissCooldownDays'] );
		$this->assertTrue( $cfg['iosPwaGuide'] );
		$this->assertSame( array( 'offers' => 'Offers' ), $cfg['topics'] );

		$encoded = wp_json_encode( $cfg );
		$this->assertIsString( $encoded );
		$this->assertStringNotContainsString( 'TOP-SECRET-KEY', $encoded );
		$this->assertStringNotContainsString( 'BEGIN PRIVATE KEY', $encoded );
		$this->assertStringNotContainsString( 'iam.gserviceaccount.com', $encoded );
	}

	public function test_nav_menu_filter_appends_bell_only_when_enabled(): void {
		$items        = '<li class="menu-item"><a href="/">Home</a></li>';
		$primary_args = (object) array( 'theme_location' => 'primary' );
		$footer_args  = (object) array( 'theme_location' => 'footer' );
		$empty_args   = new stdClass();

		update_option( 'optinotify_settings', array( 'bell_in_nav' => false ) );
		$this->assertSame( $items, Frontend::filter_nav_menu_items( $items, $primary_args ) );

		update_option(
			'optinotify_settings',
			array(
				'bell_in_nav' => true,
				'topics'      => array( 'news' => 'News' ),
			)
		);

		// Non-primary and missing theme_location menus must not receive the bell.
		$this->assertSame( $items, Frontend::filter_nav_menu_items( $items, $footer_args ) );
		$this->assertSame( $items, Frontend::filter_nav_menu_items( $items, $empty_args ) );

		// Primary menu receives the bell once per request.
		$with_bell = Frontend::filter_nav_menu_items( $items, $primary_args );
		$this->assertStringStartsWith( $items, $with_bell );
		$this->assertStringContainsString( 'optinotify-nav-item', $with_bell );
		$this->assertStringContainsString( 'optinotify-bell', $with_bell );

		// Subsequent matching menus in the same request must not duplicate the bell.
		$header_args = (object) array( 'theme_location' => 'header-menu' );
		$this->assertSame( $items, Frontend::filter_nav_menu_items( $items, $header_args ) );

		// Filter `optinotify_nav_menu_locations` allows custom theme locations.
		Frontend::reset_nav_bell_state();
		add_filter(
			'optinotify_nav_menu_locations',
			static fn(): array => array( 'topbar' )
		);
		$this->assertSame( $items, Frontend::filter_nav_menu_items( $items, $primary_args ) );
		$topbar_args = (object) array( 'theme_location' => 'topbar' );
		$this->assertStringContainsString( 'optinotify-bell', Frontend::filter_nav_menu_items( $items, $topbar_args ) );
	}

	public function test_footer_containers_respect_optin_mode_and_ios_guide(): void {
		update_option(
			'optinotify_settings',
			array(
				'optin_mode'    => 'slide_in',
				'ios_pwa_guide' => true,
				'topics'        => array( 'offers' => 'Offers' ),
			)
		);

		ob_start();
		Frontend::render_footer_containers();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="optinotify-prompt"', $html );
		$this->assertStringContainsString( 'optinotify-prompt--slide-in', $html );
		$this->assertStringContainsString( 'value="offers"', $html );
		$this->assertStringContainsString( 'id="optinotify-ios-guide"', $html );

		update_option(
			'optinotify_settings',
			array(
				'optin_mode'    => 'bell_only',
				'ios_pwa_guide' => false,
			)
		);

		ob_start();
		Frontend::render_footer_containers();
		$empty_html = (string) ob_get_clean();
		$this->assertSame( '', $empty_html );
	}

	public function test_init_registers_expected_hooks_and_shortcode(): void {
		Frontend::init();

		$this->assertArrayHasKey( 'wp_enqueue_scripts', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 'wp_head', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 'wp_footer', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 'script_loader_tag', $GLOBALS['optinotify_test_hooks']['filter'] );
		$this->assertArrayHasKey( 'wp_nav_menu_items', $GLOBALS['optinotify_test_hooks']['filter'] );
		$this->assertArrayHasKey( 'optinotify_bell', $GLOBALS['optinotify_test_shortcodes'] );
	}

	public function test_client_config_includes_ajax_nonce_refresh_url(): void {
		$config = Frontend::get_client_config();

		$this->assertArrayHasKey( 'nonceRefreshUrl', $config );
		$this->assertSame( 'https://example.test/wp-admin/admin-ajax.php?action=optinotify_refresh_nonce', $config['nonceRefreshUrl'] );
	}
}
