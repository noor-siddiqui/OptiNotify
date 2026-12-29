<?php
/**
 * Unit tests for OptiNotify Admin Settings, Campaign Composer, and Campaigns Table.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use OptiNotify\Activator;
use OptiNotify\Admin\Admin;
use OptiNotify\Admin\Composer;
use OptiNotify\Admin\Settings;
use OptiNotify\Crypto;
use PHPUnit\Framework\TestCase;

/**
 * In-memory WPDB double supporting campaign insert/update/select for Composer tests.
 */
final class AdminComposerTestFakeWPDB extends OptiNotify_Test_WPDB {

	/** @var array<int, array<string, mixed>> */
	public array $campaigns = array();

	public int $insert_id = 0;

	public bool $fail_insert = false;

	public bool $fail_update = false;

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
		if ( $this->fail_insert ) {
			return false;
		}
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
		if ( $this->fail_update ) {
			return false;
		}
		$id = isset( $where['id'] ) ? (int) $where['id'] : 0;
		if ( str_ends_with( $table, 'optinotify_campaigns' ) && isset( $this->campaigns[ $id ] ) ) {
			$this->campaigns[ $id ] = array_merge( $this->campaigns[ $id ], $data );
			return 1;
		}
		return 0;
	}
}

/**
 * Tests for Admin UI helpers, settings sanitization, Firebase snippet parsing, and Composer saving.
 */
final class AdminComposerTest extends TestCase {

	private AdminComposerTestFakeWPDB $fake_wpdb;

	protected function setUp(): void {
		$this->fake_wpdb = new AdminComposerTestFakeWPDB();
		$GLOBALS['wpdb'] = $this->fake_wpdb;

		$GLOBALS['optinotify_test_options']             = array(
			'optinotify_settings' => Activator::get_default_settings(),
		);
		$GLOBALS['optinotify_test_transients']          = array();
		$GLOBALS['optinotify_test_hooks']               = array();
		$GLOBALS['optinotify_test_enqueued_styles']     = array();
		$GLOBALS['optinotify_test_enqueued_scripts']    = array();
		$GLOBALS['optinotify_test_localized_scripts']   = array();
		$GLOBALS['optinotify_test_capabilities']        = array( 'manage_options' => true );
		$GLOBALS['optinotify_test_current_user_id']     = 42;
		$GLOBALS['optinotify_test_home_url']            = 'https://shop.example.test';
	}

	public function test_parse_firebase_config_snippet_extracts_four_public_fields(): void {
		$json_snippet = wp_json_encode(
			array(
				'apiKey'            => 'AIzaSyJsonKey123',
				'authDomain'        => 'demo-app.firebaseapp.com',
				'projectId'         => 'demo-json-project',
				'storageBucket'     => 'demo-app.appspot.com',
				'messagingSenderId' => '123456789012',
				'appId'             => '1:123456789012:web:abcdef123456',
				'measurementId'     => 'G-IGNORED',
			)
		);

		$this->assertIsString( $json_snippet );
		$parsed_json = Settings::parse_firebase_config_snippet( $json_snippet );

		$this->assertSame(
			array(
				'apiKey'            => 'AIzaSyJsonKey123',
				'projectId'         => 'demo-json-project',
				'messagingSenderId' => '123456789012',
				'appId'             => '1:123456789012:web:abcdef123456',
			),
			$parsed_json
		);

		$js_snippet = <<<'JS'
// For Firebase JS SDK v9+
const firebaseConfig = {
  apiKey: "AIzaSyJsKey999",
  authDomain: "js-app.firebaseapp.com",
  projectId: 'demo-js-project',
  storageBucket: "js-app.appspot.com",
  messagingSenderId: "987654321098",
  appId: '1:987654321098:web:fedcba654321',
};
JS;

		$parsed_js = Settings::parse_firebase_config_snippet( $js_snippet );

		$this->assertSame(
			array(
				'apiKey'            => 'AIzaSyJsKey999',
				'projectId'         => 'demo-js-project',
				'messagingSenderId' => '987654321098',
				'appId'             => '1:987654321098:web:fedcba654321',
			),
			$parsed_js
		);
	}

	public function test_parse_firebase_config_snippet_returns_empty_for_invalid_input(): void {
		$this->assertSame( array(), Settings::parse_firebase_config_snippet( '' ) );
		$this->assertSame( array(), Settings::parse_firebase_config_snippet( 'not a config at all' ) );
	}

	public function test_build_target_url_with_utm_appends_optinotify_params(): void {
		$url = Composer::build_target_url_with_utm(
			'https://shop.example.test/product/jacket?color=navy&size=lg#reviews',
			'Winter Sale 2026'
		);

		$parts = wp_parse_url( $url );
		$this->assertIsArray( $parts );
		$this->assertSame( 'https', $parts['scheme'] );
		$this->assertSame( 'shop.example.test', $parts['host'] );
		$this->assertSame( '/product/jacket', $parts['path'] );
		$this->assertSame( 'reviews', $parts['fragment'] );

		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$this->assertSame( 'navy', $query['color'] );
		$this->assertSame( 'lg', $query['size'] );
		$this->assertSame( 'optinotify', $query['utm_source'] );
		$this->assertSame( 'webpush', $query['utm_medium'] );
		$this->assertSame( 'winter-sale-2026', $query['utm_campaign'] );
	}

	public function test_build_target_url_with_utm_rejects_non_http_urls(): void {
		$this->assertSame( '', Composer::build_target_url_with_utm( 'javascript:alert(1)', 'promo' ) );
		$this->assertSame( '', Composer::build_target_url_with_utm( '', 'promo' ) );
	}

	public function test_sanitize_settings_clamps_batch_size_and_attribution_window(): void {
		$high = Settings::sanitize_settings(
			array(
				'batch_size'       => 500,
				'attribution_days' => 120,
				'retention_days'   => -10,
				'optin_mode'       => 'invalid_mode',
			)
		);

		$this->assertSame( 100, $high['batch_size'] );
		$this->assertSame( 90, $high['attribution_window_days'] );
		$this->assertSame( 0, $high['retention_days'] );
		$this->assertSame( 'slide_in', $high['optin_mode'] );

		$low = Settings::sanitize_settings(
			array(
				'batch_size'              => 5,
				'attribution_window_days' => 0,
				'triggers'                => array(
					'price_drop' => array(
						'enabled'     => true,
						'min_percent' => 150,
						'title'       => '<b>Drop</b>',
						'body'        => 'Save now',
					),
				),
			)
		);

		$this->assertSame( 50, $low['batch_size'] );
		$this->assertSame( 1, $low['attribution_window_days'] );
		$this->assertTrue( $low['triggers']['price_drop']['enabled'] );
		$this->assertSame( 99, $low['triggers']['price_drop']['min_percent'] );
		$this->assertSame( 'Drop', $low['triggers']['price_drop']['title'] );
	}

	public function test_save_campaign_inserts_sanitized_row_and_handles_db_errors(): void {
		$id = Composer::save_campaign(
			array(
				'title'         => '<b>Flash Sale</b>',
				'body'          => 'Up to 40% off jackets today.',
				'image_url'     => 'https://shop.example.test/media/hero.jpg',
				'target_url'    => 'https://shop.example.test/sale?cat=outerwear',
				'utm_campaign'  => 'flash_sale',
				'target_topics' => array( 'offers', 'Invalid Topic!' ),
			),
			42
		);

		$this->assertSame( 1, $id );
		$row = $this->fake_wpdb->campaigns[1];
		$this->assertSame( 'Flash Sale', $row['title'] );
		$this->assertSame( 'draft', $row['status'] );
		$this->assertSame( 42, $row['created_by'] );
		$this->assertStringContainsString( 'utm_source=optinotify', $row['target_url'] );
		$this->assertStringContainsString( 'utm_medium=webpush', $row['target_url'] );
		$this->assertStringContainsString( 'utm_campaign=flash_sale', $row['target_url'] );
		$this->assertStringContainsString( 'cat=outerwear', $row['target_url'] );
		$this->assertSame( array( 'offers', 'invalidtopic' ), json_decode( (string) $row['target_topics'], true ) );

		$invalid = Composer::save_campaign(
			array(
				'title'      => '',
				'body'       => 'Body',
				'target_url' => 'https://shop.example.test/',
			),
			42
		);
		$this->assertInstanceOf( \WP_Error::class, $invalid );

		$this->fake_wpdb->fail_insert = true;
		$db_err                       = Composer::save_campaign(
			array(
				'title'      => 'Valid',
				'body'       => 'Body',
				'target_url' => 'https://shop.example.test/',
			),
			42
		);
		$this->assertInstanceOf( \WP_Error::class, $db_err );
		$this->assertSame( 'optinotify_db_error', $db_err->get_error_code() );
	}

	public function test_project_id_mismatch_warning_and_credential_lock(): void {
		$service_account = wp_json_encode(
			array(
				'project_id'   => 'sa-project-alpha',
				'client_email' => 'firebase-admin@sa-project-alpha.iam.gserviceaccount.com',
				'private_key'  => "-----BEGIN PRIVATE KEY-----\nTESTKEY\n-----END PRIVATE KEY-----\n",
			)
		);
		$this->assertIsString( $service_account );
		$saved = Crypto::save_service_account( $service_account );
		$this->assertTrue( $saved );

		$settings                                     = Activator::get_default_settings();
		$settings['firebase_web_config']['projectId'] = 'web-project-beta';
		$this->assertTrue( Settings::has_project_id_mismatch( $settings ) );

		$settings['firebase_web_config']['projectId'] = 'sa-project-alpha';
		$this->assertFalse( Settings::has_project_id_mismatch( $settings ) );

		$this->assertFalse( Settings::is_credential_locked() );
	}

	public function test_admin_is_optinotify_screen_scopes_asset_enqueuing(): void {
		$this->assertTrue( Admin::is_optinotify_screen( 'toplevel_page_optinotify' ) );
		$this->assertTrue( Admin::is_optinotify_screen( 'optinotify_page_optinotify-settings' ) );
		$this->assertTrue( Admin::is_optinotify_screen( 'optinotify_page_optinotify-new-campaign' ) );
		$this->assertFalse( Admin::is_optinotify_screen( 'edit.php' ) );
		$this->assertFalse( Admin::is_optinotify_screen( 'options-general.php' ) );
	}

	public function test_deleted_default_topics_do_not_resurrect_on_read_or_save(): void {
		$stored           = Activator::get_default_settings();
		$stored['topics'] = array( 'vip' => 'VIP Deals' );
		$GLOBALS['optinotify_test_options']['optinotify_settings'] = $stored;

		$read = Settings::get_settings();
		$this->assertSame( array( 'vip' => 'VIP Deals' ), $read['topics'] );

		$sanitized = Settings::sanitize_settings( array( 'batch_size' => 60 ) );
		$this->assertSame( array( 'vip' => 'VIP Deals' ), $sanitized['topics'] );

		$stored['topics'] = array();
		$GLOBALS['optinotify_test_options']['optinotify_settings'] = $stored;
		$this->assertSame( array(), Settings::get_settings()['topics'] );
		$this->assertSame( array(), Settings::sanitize_settings( array( 'batch_size' => 60 ) )['topics'] );
	}

	public function test_read_uploaded_service_account_returns_wp_error_on_failure_or_oversize(): void {
		$original_files = $_FILES;

		try {
			$_FILES = array();
			$this->assertSame( '', Settings::read_uploaded_service_account() );

			$_FILES['optinotify_service_account_file'] = array(
				'name'     => 'none.json',
				'tmp_name' => '',
				'error'    => UPLOAD_ERR_NO_FILE,
				'size'     => 0,
			);
			$this->assertSame( '', Settings::read_uploaded_service_account() );

			$_FILES['optinotify_service_account_file'] = array(
				'name'     => 'broken.json',
				'tmp_name' => '',
				'error'    => UPLOAD_ERR_PARTIAL,
				'size'     => 128,
			);
			$upload_err = Settings::read_uploaded_service_account();
			$this->assertInstanceOf( \WP_Error::class, $upload_err );
			$this->assertSame( 'optinotify_upload_failed', $upload_err->get_error_code() );

			$_FILES['optinotify_service_account_file'] = array(
				'name'     => 'huge.json',
				'tmp_name' => '/tmp/huge.json',
				'error'    => UPLOAD_ERR_OK,
				'size'     => 70000,
			);
			$size_err = Settings::read_uploaded_service_account();
			$this->assertInstanceOf( \WP_Error::class, $size_err );
			$this->assertSame( 'optinotify_upload_too_large', $size_err->get_error_code() );
		} finally {
			$_FILES = $original_files;
		}
	}

	public function test_normalize_scheduled_at_rejects_past_or_current_when_future_required(): void {
		$past   = gmdate( 'Y-m-d\TH:i', time() - 3600 );
		$future = gmdate( 'Y-m-d\TH:i', time() + 7200 );

		$this->assertNotNull( Composer::normalize_scheduled_at( $past, false ) );
		$this->assertNull( Composer::normalize_scheduled_at( $past, true ) );
		$this->assertNull( Composer::normalize_scheduled_at( gmdate( 'Y-m-d H:i:s', time() ), true ) );
		$this->assertSame( gmdate( 'Y-m-d H:i:00', time() + 7200 ), Composer::normalize_scheduled_at( $future, true ) );
	}

	public function test_paused_campaign_hides_schedule_and_send_now_and_adds_formnovalidate(): void {
		$this->fake_wpdb->campaigns[77] = array(
			'id'            => 77,
			'title'         => 'Paused Flash Sale',
			'body'          => 'Body text',
			'image_url'     => '',
			'target_url'    => 'https://shop.example.test/sale',
			'utm_campaign'  => 'flash',
			'target_topics' => '[]',
			'status'        => 'paused',
			'scheduled_at'  => null,
		);

		$original_get       = $_GET;
		$_GET['campaign_id'] = '77';
		try {
			ob_start();
			Composer::render_page();
			$html = (string) ob_get_clean();
		} finally {
			$_GET = $original_get;
		}

		$this->assertStringContainsString( 'value="save_draft"', $html );
		$this->assertStringNotContainsString( 'value="schedule"', $html );
		$this->assertStringNotContainsString( 'value="send_now"', $html );
		$this->assertMatchesRegularExpression( '/value="resume"[^>]*formnovalidate="formnovalidate"/', $html );
		$this->assertMatchesRegularExpression( '/value="cancel"[^>]*formnovalidate="formnovalidate"/', $html );

		$this->fake_wpdb->campaigns[78] = array(
			'id'            => 78,
			'title'         => 'Scheduled Promo',
			'body'          => 'Body text',
			'image_url'     => '',
			'target_url'    => 'https://shop.example.test/promo',
			'utm_campaign'  => 'promo',
			'target_topics' => '[]',
			'status'        => 'scheduled',
			'scheduled_at'  => gmdate( 'Y-m-d H:i:s', time() + 7200 ),
		);

		$_GET['campaign_id'] = '78';
		try {
			ob_start();
			Composer::render_page();
			$scheduled_html = (string) ob_get_clean();
		} finally {
			$_GET = $original_get;
		}

		$this->assertStringContainsString( 'value="schedule"', $scheduled_html );
		$this->assertStringContainsString( 'value="send_now"', $scheduled_html );
		$this->assertMatchesRegularExpression( '/value="pause"[^>]*formnovalidate="formnovalidate"/', $scheduled_html );
	}

	public function test_settings_optin_tab_displays_manifest_json_path(): void {
		$original_get = $_GET;
		$_GET['tab']  = 'optin';
		try {
			ob_start();
			Settings::render_page();
			$html = (string) ob_get_clean();
		} finally {
			$_GET = $original_get;
		}

		$this->assertStringContainsString( '/optinotify-manifest.json', $html );
		$this->assertStringNotContainsString( '/optinotify-manifest.webmanifest', $html );
	}

	public function test_settings_firebase_tab_renders_setup_guide_open_when_unconfigured_and_collapsed_when_configured(): void {
		$original_get = $_GET;
		$_GET['tab']  = 'firebase';
		try {
			update_option( 'optinotify_settings', \OptiNotify\Activator::get_default_settings() );
			delete_option( 'optinotify_fcm_credentials' );

			ob_start();
			Settings::render_page();
			$unconfigured_html = (string) ob_get_clean();

			$this->assertStringContainsString( 'class="optinotify-setup-guide" open="open"', $unconfigured_html );
			$this->assertStringContainsString( 'https://console.firebase.google.com/', $unconfigured_html );
			$this->assertStringContainsString( 'Create a Free Firebase Project', $unconfigured_html );
			$this->assertStringContainsString( 'Get the Service Account JSON', $unconfigured_html );
			$this->assertStringContainsString( 'Get the Web App Config', $unconfigured_html );
			$this->assertStringContainsString( 'Generate the VAPID Public Key', $unconfigured_html );
			$this->assertStringContainsString( 'OPTINOTIFY_FCM_JSON_PATH', $unconfigured_html );
			$this->assertStringContainsString( 'OPTINOTIFY_FCM_JSON_BASE64', $unconfigured_html );

			$sa_json = (string) wp_json_encode(
				array(
					'project_id'   => 'opti-test-proj',
					'client_email' => 'svc@opti-test-proj.iam.gserviceaccount.com',
					'private_key'  => "-----BEGIN PRIVATE KEY-----\nTEST\n-----END PRIVATE KEY-----\n",
				)
			);
			$saved   = \OptiNotify\Crypto::save_service_account( $sa_json );
			$this->assertTrue( $saved );

			$configured                        = \OptiNotify\Activator::get_default_settings();
			$configured['firebase_web_config'] = array(
				'apiKey'            => 'AIzaSyTest',
				'projectId'         => 'opti-test-proj',
				'messagingSenderId' => '123456789',
				'appId'             => '1:123456789:web:abcdef',
			);
			$configured['vapid_public_key']    = 'BTestVapidPublicKey123';
			update_option( 'optinotify_settings', $configured );

			ob_start();
			Settings::render_page();
			$configured_html = (string) ob_get_clean();

			$this->assertStringContainsString( '<details class="optinotify-setup-guide">', $configured_html );
			$this->assertStringNotContainsString( 'class="optinotify-setup-guide" open="open"', $configured_html );
		} finally {
			$_GET = $original_get;
		}
	}

	public function test_composer_renders_use_browser_token_button_and_localizes_strings(): void {
		ob_start();
		Composer::render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="optinotify-use-browser-token"', $html );
		$this->assertStringContainsString( 'Use This Browser’s Token', $html );

		Admin::enqueue_assets( 'optinotify_page_optinotify-new-campaign' );
		$i18n = $GLOBALS['optinotify_test_localized_scripts'][ Admin::SCRIPT_HANDLE ]['optiNotifyAdmin']['i18n'] ?? array();

		$this->assertArrayHasKey( 'tokenFilled', $i18n );
		$this->assertArrayHasKey( 'tokenMissing', $i18n );
		$this->assertNotSame( '', $i18n['tokenFilled'] );
		$this->assertNotSame( '', $i18n['tokenMissing'] );
	}

	public function test_admin_get_menu_icon_returns_valid_svg_data_uri(): void {
		$icon = Admin::get_menu_icon();

		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', $icon );
		$encoded = substr( $icon, strlen( 'data:image/svg+xml;base64,' ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Verifying data URI SVG payload in test.
		$decoded = base64_decode( $encoded, true );
		$this->assertIsString( $decoded );
		$this->assertStringContainsString( '<svg', $decoded );
		$this->assertStringContainsString( '</svg>', $decoded );
	}
}
