<?php
/**
 * Unit tests for OptiNotify\SW_Router.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use OptiNotify\SW_Router;
use PHPUnit\Framework\TestCase;

final class SwRouterTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['optinotify_test_options']       = array();
		$GLOBALS['optinotify_test_hooks']         = array();
		$GLOBALS['optinotify_test_home_url']      = 'https://example.test';
		$GLOBALS['optinotify_test_blogname']      = 'OptiNotify Test Store';
		$GLOBALS['optinotify_test_site_icon_url'] = '';
		$GLOBALS['optinotify_test_rewrite_rules'] = array();
		$GLOBALS['optinotify_test_query_vars']    = array();
	}

	public function test_build_sw_response_body_prepends_firebase_config_json(): void {
		update_option( 'permalink_structure', '/%postname%/' );

		$settings = array(
			'firebase_web_config' => array(
				'apiKey'            => 'AIzaSyTestPublicApiKey',
				'projectId'         => 'optinotify-demo',
				'messagingSenderId' => '123456789012',
				'appId'             => '1:123456789012:web:abcdef123456',
				'private_key'       => 'MUST-NOT-LEAK',
			),
			'vapid_public_key'    => 'BPublicVapidKeyExample',
			'notification_icon'   => 'https://example.test/wp-content/uploads/icon-192.png',
			'notification_badge'  => 'https://example.test/wp-content/uploads/badge-96.png',
			'service_account'     => array(
				'private_key'  => '-----BEGIN PRIVATE KEY-----SECRET',
				'client_email' => 'secret@optinotify-demo.iam.gserviceaccount.com',
			),
			'private_key'         => 'ANOTHER-SECRET',
			'client_email'        => 'secret-email@example.com',
		);

		$compiled_sw = "self.addEventListener('push', function () {});\n";
		$body        = SW_Router::build_sw_response_body( $compiled_sw, $settings );

		$this->assertStringStartsWith( 'self.OPTINOTIFY_CONFIG = ', $body );
		$this->assertStringEndsWith( $compiled_sw, $body );

		$matched = preg_match( '/^self\.OPTINOTIFY_CONFIG = (\{.*?\});\n/s', $body, $matches );
		$this->assertSame( 1, $matched );

		$decoded = json_decode( $matches[1], true );
		$this->assertIsArray( $decoded );

		$this->assertSame( 'AIzaSyTestPublicApiKey', $decoded['apiKey'] );
		$this->assertSame( 'optinotify-demo', $decoded['projectId'] );
		$this->assertSame( '123456789012', $decoded['messagingSenderId'] );
		$this->assertSame( '1:123456789012:web:abcdef123456', $decoded['appId'] );
		$this->assertSame( 'https://example.test/wp-json/optinotify/v1/event', $decoded['eventUrl'] );
		$this->assertSame( 'BPublicVapidKeyExample', $decoded['vapidKey'] );
		$this->assertSame( 'https://example.test/wp-content/uploads/icon-192.png', $decoded['icon'] );
		$this->assertSame( 'https://example.test/wp-content/uploads/badge-96.png', $decoded['badge'] );

		$this->assertArrayNotHasKey( 'private_key', $decoded );
		$this->assertArrayNotHasKey( 'client_email', $decoded );
		$this->assertArrayNotHasKey( 'service_account', $decoded );
		$this->assertStringNotContainsString( 'MUST-NOT-LEAK', $body );
		$this->assertStringNotContainsString( 'BEGIN PRIVATE KEY', $body );
		$this->assertStringNotContainsString( 'iam.gserviceaccount.com', $body );
		$this->assertStringNotContainsString( 'ANOTHER-SECRET', $body );
	}

	public function test_build_manifest_payload_sets_standalone_display(): void {
		$GLOBALS['optinotify_test_home_url']      = 'https://example.test/shop';
		$GLOBALS['optinotify_test_blogname']      = 'OptiNotify Mega Store';
		$GLOBALS['optinotify_test_site_icon_url'] = 'https://example.test/shop/wp-content/uploads/site-icon-192.png';

		$manifest = SW_Router::build_manifest_payload( array() );

		$this->assertSame( 'standalone', $manifest['display'] );
		$this->assertSame( '/shop/', $manifest['start_url'] );
		$this->assertSame( 'OptiNotify Mega Store', $manifest['name'] );
		$this->assertNotEmpty( $manifest['short_name'] );
		$this->assertLessThanOrEqual( 12, strlen( $manifest['short_name'] ) );
		$this->assertIsArray( $manifest['icons'] );
		$this->assertCount( 1, $manifest['icons'] );
		$this->assertSame( 'https://example.test/shop/wp-content/uploads/site-icon-192.png', $manifest['icons'][0]['src'] );
		$this->assertSame( '192x192', $manifest['icons'][0]['sizes'] );
		$this->assertSame( 'image/png', $manifest['icons'][0]['type'] );

		// Notification icon setting takes precedence over site icon.
		$manifest_custom = SW_Router::build_manifest_payload(
			array(
				'notification_icon' => 'https://example.test/shop/wp-content/uploads/custom-icon.webp',
			)
		);
		$this->assertSame( 'https://example.test/shop/wp-content/uploads/custom-icon.webp', $manifest_custom['icons'][0]['src'] );
		$this->assertSame( 'image/webp', $manifest_custom['icons'][0]['type'] );
	}

	public function test_sw_url_supports_subdirectory_and_plain_permalinks(): void {
		// Root site with pretty permalinks.
		$GLOBALS['optinotify_test_home_url'] = 'https://example.test';
		update_option( 'permalink_structure', '/%postname%/' );
		$this->assertSame( 'https://example.test/optinotify-sw.js', SW_Router::get_sw_url() );
		$this->assertSame( '/', SW_Router::get_sw_scope() );

		// Subdirectory install with pretty permalinks.
		$GLOBALS['optinotify_test_home_url'] = 'https://example.test/shop';
		$this->assertSame( 'https://example.test/shop/optinotify-sw.js', SW_Router::get_sw_url() );
		$this->assertSame( '/shop/', SW_Router::get_sw_scope() );

		// Plain permalinks on root install.
		$GLOBALS['optinotify_test_home_url'] = 'https://example.test';
		update_option( 'permalink_structure', '' );
		$this->assertSame( 'https://example.test/?optinotify_sw=1', SW_Router::get_sw_url() );

		// Plain permalinks on subdirectory install.
		$GLOBALS['optinotify_test_home_url'] = 'https://example.test/shop';
		$this->assertSame( 'https://example.test/shop/?optinotify_sw=1', SW_Router::get_sw_url() );
	}

	public function test_register_rewrites_and_query_vars_and_init_hooks(): void {
		SW_Router::init();

		$this->assertArrayHasKey( 'init', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 'template_redirect', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 0, $GLOBALS['optinotify_test_hooks']['action']['template_redirect'] );
		$this->assertSame(
			array( SW_Router::class, 'maybe_serve_endpoint' ),
			$GLOBALS['optinotify_test_hooks']['action']['template_redirect'][0][0]['callback']
		);
		$this->assertArrayHasKey( 'query_vars', $GLOBALS['optinotify_test_hooks']['filter'] );
		$this->assertArrayHasKey( 'redirect_canonical', $GLOBALS['optinotify_test_hooks']['filter'] );

		// Canonical redirect passes through for normal URLs.
		$this->assertSame(
			'https://example.test/sample-post/',
			apply_filters( 'redirect_canonical', 'https://example.test/sample-post/' )
		);

		// Canonical redirect is cancelled when optinotify_sw=1 is set.
		$GLOBALS['optinotify_test_query_vars'] = array( SW_Router::QUERY_VAR_SW => '1' );
		$this->assertFalse( apply_filters( 'redirect_canonical', 'https://example.test/optinotify-sw.js/' ) );

		// Canonical redirect is cancelled when optinotify_manifest=1 is set.
		$GLOBALS['optinotify_test_query_vars'] = array( SW_Router::QUERY_VAR_MANIFEST => '1' );
		$this->assertFalse( apply_filters( 'redirect_canonical', 'https://example.test/optinotify-manifest.json/' ) );
		$GLOBALS['optinotify_test_query_vars'] = array();

		SW_Router::register_rewrites();
		$this->assertCount( 2, $GLOBALS['optinotify_test_rewrite_rules'] );
		$this->assertSame( '^optinotify-sw\.js$', $GLOBALS['optinotify_test_rewrite_rules'][0]['regex'] );
		$this->assertSame( 'index.php?optinotify_sw=1', $GLOBALS['optinotify_test_rewrite_rules'][0]['query'] );
		$this->assertSame( '^optinotify-manifest\.json$', $GLOBALS['optinotify_test_rewrite_rules'][1]['regex'] );
		$this->assertSame( 'index.php?optinotify_manifest=1', $GLOBALS['optinotify_test_rewrite_rules'][1]['query'] );

		$vars = SW_Router::register_query_vars( array( 'existing_var' ) );
		$this->assertSame( array( 'existing_var', 'optinotify_sw', 'optinotify_manifest' ), $vars );

		$sw_headers = SW_Router::get_sw_headers();
		$this->assertSame( 'application/javascript; charset=utf-8', $sw_headers['Content-Type'] );
		$this->assertSame( '/', $sw_headers['Service-Worker-Allowed'] );
		$this->assertSame( 'no-store, no-cache, must-revalidate', $sw_headers['Cache-Control'] );

		$manifest_headers = SW_Router::get_manifest_headers();
		$this->assertSame( 'application/manifest+json; charset=utf-8', $manifest_headers['Content-Type'] );
		$this->assertSame( 'public, max-age=3600', $manifest_headers['Cache-Control'] );

		$this->assertFalse( SW_Router::is_manifest_enabled( array() ) );
		$this->assertTrue( SW_Router::is_manifest_enabled( array( 'enable_manifest' => true ) ) );
		$this->assertTrue( SW_Router::is_manifest_enabled( array( 'serve_manifest' => true ) ) );
	}

	public function test_sw_fallback_url_and_request_uri_matching_without_rewrite_flush(): void {
		$GLOBALS['optinotify_test_home_url'] = 'https://example.test';
		update_option( 'permalink_structure', '/%postname%/' );
		$this->assertSame( 'https://example.test/?optinotify_sw=1', SW_Router::get_sw_fallback_url() );

		$original_uri = $_SERVER['REQUEST_URI'] ?? null;
		try {
			$GLOBALS['optinotify_test_query_vars'] = array();
			$_SERVER['REQUEST_URI']                = '/optinotify-sw.js';
			$this->assertFalse( SW_Router::disable_canonical_redirect( 'https://example.test/optinotify-sw.js/' ) );

			$_SERVER['REQUEST_URI'] = '/some-normal-page/';
			$this->assertSame(
				'https://example.test/some-normal-page/',
				SW_Router::disable_canonical_redirect( 'https://example.test/some-normal-page/' )
			);
		} finally {
			if ( null === $original_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $original_uri;
			}
		}
	}
}
