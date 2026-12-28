<?php
/**
 * Unit tests for OptiNotify Diagnostics, GDPR Privacy, and Analytics/Diagnostics Admin pages.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use OptiNotify\Activator;
use OptiNotify\Admin\Analytics_Page;
use OptiNotify\Admin\Diagnostics_Page;
use OptiNotify\Crypto;
use OptiNotify\Diagnostics;
use OptiNotify\Privacy;
use PHPUnit\Framework\TestCase;

/**
 * In-memory WPDB double supporting Privacy, Analytics, and Diagnostics queries.
 */
final class DiagnosticsPrivacyTestFakeWPDB extends OptiNotify_Test_WPDB {

	/** @var array<int, array<string, mixed>> */
	public array $subscribers = array();

	/** @var array<int, array<string, mixed>> */
	public array $campaigns = array();

	/** @var array<int, array<string, mixed>> */
	public array $events = array();

	public bool $fail_delete = false;

	public function get_row( string $query, string $output = OBJECT ): array|object|null {
		if ( str_contains( $query, 'optinotify_events' ) && str_contains( $query, 'total_sent' ) ) {
			$sent              = 0;
			$failed            = 0;
			$clicks            = 0;
			$attributed_orders = 0;
			$revenue           = 0.0;

			foreach ( $this->events as $event ) {
				$type = (string) ( $event['event_type'] ?? '' );
				if ( 'sent' === $type ) {
					++$sent;
				} elseif ( 'failed' === $type ) {
					++$failed;
				} elseif ( 'clicked' === $type ) {
					++$clicks;
				} elseif ( 'attributed' === $type ) {
					++$attributed_orders;
					$revenue += (float) ( $event['revenue'] ?? 0.0 );
				}
			}

			$row = array(
				'total_sent'        => $sent,
				'total_failed'      => $failed,
				'total_clicks'      => $clicks,
				'attributed_orders' => $attributed_orders,
				'total_revenue'     => number_format( $revenue, 2, '.', '' ),
			);

			return ARRAY_A === $output ? $row : (object) $row;
		}

		return null;
	}

	public function get_results( string $query, string $output = OBJECT ): array {
		if ( preg_match( '/FROM\s+\w+optinotify_subscribers\s+WHERE\s+user_id\s*=\s*(\d+)/i', $query, $m ) ) {
			$user_id = (int) $m[1];
			$offset  = 0;
			$limit   = 100;

			if ( preg_match( '/LIMIT\s+(\d+)(?:\s+OFFSET\s+(\d+))?/i', $query, $lm ) ) {
				$limit  = (int) $lm[1];
				$offset = isset( $lm[2] ) ? (int) $lm[2] : 0;
			}

			$matched = array();
			foreach ( $this->subscribers as $sub ) {
				if ( (int) ( $sub['user_id'] ?? 0 ) === $user_id ) {
					$matched[] = $sub;
				}
			}

			usort(
				$matched,
				static fn( array $a, array $b ): int => (int) ( $a['id'] ?? 0 ) <=> (int) ( $b['id'] ?? 0 )
			);

			$slice = array_slice( $matched, $offset, $limit );
			if ( ARRAY_A === $output ) {
				return $slice;
			}

			return array_map( static fn( array $row ): object => (object) $row, $slice );
		}

		if ( str_contains( $query, 'optinotify_subscribers' ) && str_contains( $query, 'GROUP BY status' ) ) {
			$counts = array();
			foreach ( $this->subscribers as $sub ) {
				$status            = (string) ( $sub['status'] ?? 'active' );
				$counts[ $status ] = ( $counts[ $status ] ?? 0 ) + 1;
			}
			$rows = array();
			foreach ( $counts as $status => $cnt ) {
				$row    = array(
					'status' => $status,
					'cnt'    => $cnt,
				);
				$rows[] = ARRAY_A === $output ? $row : (object) $row;
			}
			return $rows;
		}

		if ( str_contains( $query, 'optinotify_events' ) && str_contains( $query, 'GROUP BY DATE(created_at)' ) ) {
			$grouped = array();
			foreach ( $this->events as $event ) {
				$date = substr( (string) ( $event['created_at'] ?? '' ), 0, 10 );
				if ( '' === $date ) {
					continue;
				}
				if ( ! isset( $grouped[ $date ] ) ) {
					$grouped[ $date ] = array(
						'event_date' => $date,
						'sent'       => 0,
						'failed'     => 0,
						'clicked'    => 0,
						'attributed' => 0,
						'revenue'    => 0.0,
					);
				}
				$type = (string) ( $event['event_type'] ?? '' );
				if ( 'sent' === $type ) {
					++$grouped[ $date ]['sent'];
				} elseif ( 'failed' === $type ) {
					++$grouped[ $date ]['failed'];
				} elseif ( 'clicked' === $type ) {
					++$grouped[ $date ]['clicked'];
				} elseif ( 'attributed' === $type ) {
					++$grouped[ $date ]['attributed'];
					$grouped[ $date ]['revenue'] += (float) ( $event['revenue'] ?? 0.0 );
				}
			}
			ksort( $grouped );
			return array_values( $grouped );
		}

		if ( str_contains( $query, 'optinotify_events' ) && str_contains( $query, "event_type = 'failed'" ) ) {
			$rows = array();
			foreach ( $this->events as $event ) {
				if ( 'failed' !== ( $event['event_type'] ?? '' ) ) {
					continue;
				}
				$cid    = (int) ( $event['campaign_id'] ?? 0 );
				$rows[] = array(
					'id'             => (int) ( $event['id'] ?? 0 ),
					'campaign_id'    => $cid,
					'campaign_title' => (string) ( $this->campaigns[ $cid ]['title'] ?? '' ),
					'subscriber_id'  => (int) ( $event['subscriber_id'] ?? 0 ),
					'event_type'     => 'failed',
					'error_code'     => (string) ( $event['error_code'] ?? '' ),
					'created_at'     => (string) ( $event['created_at'] ?? '' ),
				);
			}
			return $rows;
		}

		if ( str_contains( $query, 'optinotify_campaigns' ) ) {
			$rows = array_values( $this->campaigns );
			usort(
				$rows,
				static fn( array $a, array $b ): int => (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 )
			);
			return ARRAY_A === $output ? $rows : array_map( static fn( array $r ): object => (object) $r, $rows );
		}

		return array();
	}

	public function delete( string $table, array $where, array|string|null $where_format = null ): int|false {
		unset( $where_format );
		if ( $this->fail_delete ) {
			return false;
		}

		if ( str_ends_with( $table, 'optinotify_subscribers' ) ) {
			$deleted = 0;
			if ( isset( $where['id'] ) ) {
				$id = (int) $where['id'];
				if ( isset( $this->subscribers[ $id ] ) ) {
					unset( $this->subscribers[ $id ] );
					++$deleted;
				}
			} elseif ( isset( $where['user_id'] ) ) {
				$uid = (int) $where['user_id'];
				foreach ( $this->subscribers as $id => $sub ) {
					if ( (int) ( $sub['user_id'] ?? 0 ) === $uid ) {
						unset( $this->subscribers[ $id ] );
						++$deleted;
					}
				}
			}
			return $deleted;
		}

		return false;
	}
}

/**
 * Tests for Diagnostics, Privacy, Analytics_Page, and Diagnostics_Page.
 */
final class DiagnosticsPrivacyTest extends TestCase {

	private DiagnosticsPrivacyTestFakeWPDB $fake_wpdb;

	/** @var array<string, mixed> */
	private array $original_server = array();

	protected function setUp(): void {
		$this->original_server = $_SERVER;
		$this->fake_wpdb       = new DiagnosticsPrivacyTestFakeWPDB();
		$GLOBALS['wpdb']       = $this->fake_wpdb;

		$GLOBALS['optinotify_test_options']             = array(
			'optinotify_settings' => Activator::get_default_settings(),
			'permalink_structure' => '/%postname%/',
		);
		$GLOBALS['optinotify_test_fail_update_options'] = array();
		$GLOBALS['optinotify_test_transients']          = array();
		$GLOBALS['optinotify_test_hooks']            = array();
		$GLOBALS['optinotify_test_users']            = array();
		$GLOBALS['optinotify_test_http_requests']    = array();
		$GLOBALS['optinotify_test_http_handler']     = null;
		$GLOBALS['optinotify_test_http_get_handler'] = null;
		$GLOBALS['optinotify_test_is_ssl']           = true;
		$GLOBALS['optinotify_test_home_url']         = 'https://shop.example.test';
		$GLOBALS['optinotify_test_capabilities']     = array( 'manage_options' => true );
		$GLOBALS['optinotify_test_current_user_id']  = 1;
	}

	protected function tearDown(): void {
		$_SERVER = $this->original_server;
	}

	public function test_diagnostics_cache_rules_include_sw_and_manifest_paths(): void {
		$rules = Diagnostics::get_cache_rules();

		$this->assertArrayHasKey( 'litespeed', $rules );
		$this->assertArrayHasKey( 'cloudflare', $rules );
		$this->assertIsString( $rules['litespeed'] );
		$this->assertIsString( $rules['cloudflare'] );

		$this->assertStringContainsString( '/optinotify-sw.js', $rules['litespeed'] );
		$this->assertStringContainsString( '/optinotify-manifest.json', $rules['litespeed'] );
		$this->assertStringContainsString( 'optinotify-client.js', $rules['litespeed'] );
		$this->assertStringNotContainsString( 'optinotify-frontend.js', $rules['litespeed'] );

		$this->assertStringContainsString( '/optinotify-sw.js', $rules['cloudflare'] );
		$this->assertStringContainsString( '/optinotify-manifest.json', $rules['cloudflare'] );
	}

	public function test_diagnostics_run_checks_probes_environment_and_never_leaks_secrets(): void {
		$rsa = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		$this->assertNotFalse( $rsa );
		$private_key = '';
		openssl_pkey_export( $rsa, $private_key );

		$service_account_json = wp_json_encode(
			array(
				'project_id'   => 'optinotify-diag-proj',
				'client_email' => 'firebase-adminsdk@optinotify-diag-proj.iam.gserviceaccount.com',
				'private_key'  => $private_key,
				'token_uri'    => 'https://oauth2.googleapis.com/token',
			)
		);
		$this->assertIsString( $service_account_json );
		$this->assertTrue( Crypto::save_service_account( $service_account_json ) );

		$settings                        = Activator::get_default_settings();
		$settings['firebase_web_config'] = array(
			'apiKey'            => 'AIzaDiagKey',
			'projectId'         => 'optinotify-diag-proj',
			'messagingSenderId' => '123456789',
			'appId'             => '1:123456789:web:abc',
		);
		update_option( 'optinotify_settings', $settings );

		$secret_oauth_token = 'ya29.super-secret-oauth-token-value';

		$GLOBALS['optinotify_test_http_handler'] = static function () use ( $secret_oauth_token ): array {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) wp_json_encode( array( 'access_token' => $secret_oauth_token ) ),
			);
		};

		$GLOBALS['optinotify_test_http_get_handler'] = static function ( string $url ): array {
			if ( str_ends_with( $url, '/firebase-messaging-sw.js' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => 'self.addEventListener("push", () => {});',
				);
			}
			if ( str_contains( $url, '/wp-json/optinotify/v1' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"namespace":"optinotify/v1"}',
				);
			}
			return array(
				'response' => array( 'code' => 404 ),
				'body'     => 'Not Found',
			);
		};

		$_SERVER['HTTP_CF_RAY'] = '8a1b2c3d4e5f6789-IAD';

		$checks = Diagnostics::run_checks();

		$this->assertArrayHasKey( 'https', $checks );
		$this->assertArrayHasKey( 'sw_conflict', $checks );
		$this->assertArrayHasKey( 'firebase_oauth', $checks );
		$this->assertArrayHasKey( 'action_scheduler', $checks );
		$this->assertArrayHasKey( 'rest_api', $checks );
		$this->assertArrayHasKey( 'cloudflare', $checks );

		$this->assertSame( 'pass', $checks['https']['status'] );
		$this->assertSame( 'warn', $checks['sw_conflict']['status'] );
		$this->assertStringContainsString( '/firebase-messaging-sw.js', $checks['sw_conflict']['message'] . ' ' . $checks['sw_conflict']['details'] );
		$this->assertSame( 'pass', $checks['firebase_oauth']['status'] );
		$this->assertSame( 'pass', $checks['action_scheduler']['status'] );
		$this->assertSame( 'pass', $checks['rest_api']['status'] );
		$this->assertSame( 'warn', $checks['cloudflare']['status'] );
		$this->assertStringContainsString( 'HTTP_CF_RAY', $checks['cloudflare']['message'] . ' ' . $checks['cloudflare']['details'] );

		$serialized_checks = (string) wp_json_encode( $checks );
		$this->assertStringNotContainsString( $secret_oauth_token, $serialized_checks );
		$this->assertStringNotContainsString( 'BEGIN PRIVATE KEY', $serialized_checks );
	}

	public function test_privacy_exporter_and_eraser_handle_linked_user_records(): void {
		Privacy::init();

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );

		$this->assertArrayHasKey( 'optinotify', $exporters );
		$this->assertArrayHasKey( 'optinotify', $erasers );

		$GLOBALS['optinotify_test_users'][] = (object) array(
			'ID'         => 77,
			'user_email' => 'customer@example.test',
		);

		$raw_token       = 'fcm_raw_secret_token_abc123xyz';
		$encrypted_token = Crypto::encrypt( $raw_token );
		$this->assertIsString( $encrypted_token );
		$token_hash = Crypto::hash_token( $raw_token );

		$this->fake_wpdb->subscribers[10] = array(
			'id'              => 10,
			'user_id'         => 77,
			'token_hash'      => $token_hash,
			'token_encrypted' => $encrypted_token,
			'platform'        => 'android',
			'browser'         => 'chrome',
			'topics'          => '["new_products","offers"]',
			'status'          => 'active',
			'consent_at'      => '2026-12-20 10:00:00',
			'last_seen_at'    => '2026-12-28 08:30:00',
			'created_at'      => '2026-12-20 10:00:00',
		);

		$this->fake_wpdb->subscribers[11] = array(
			'id'              => 11,
			'user_id'         => 999,
			'token_hash'      => Crypto::hash_token( 'other_user_token' ),
			'token_encrypted' => (string) Crypto::encrypt( 'other_user_token' ),
			'platform'        => 'desktop',
			'browser'         => 'firefox',
			'topics'          => '["announcements"]',
			'status'          => 'active',
			'consent_at'      => '2026-12-21 12:00:00',
			'last_seen_at'    => '2026-12-28 09:00:00',
			'created_at'      => '2026-12-21 12:00:00',
		);

		$this->fake_wpdb->campaigns[5] = array(
			'id'            => 5,
			'title'         => 'Holiday Flash Sale',
			'status'        => 'completed',
			'total_sent'    => 100,
			'total_clicked' => 25,
			'total_revenue' => '450.00',
		);

		$exported = Privacy::export_user_data( 'customer@example.test', 1 );

		$this->assertTrue( $exported['done'] );
		$this->assertCount( 1, $exported['data'] );
		$this->assertSame( 'optinotify-subscriber-10', $exported['data'][0]['item_id'] );

		$exported_json = (string) wp_json_encode( $exported );
		$this->assertStringContainsString( 'android', $exported_json );
		$this->assertStringContainsString( 'chrome', $exported_json );
		$this->assertStringContainsString( 'new_products', $exported_json );
		$this->assertStringContainsString( 'offers', $exported_json );
		$this->assertStringContainsString( '2026-12-20 10:00:00', $exported_json );

		// Privacy exporter must NEVER leak encrypted tokens, token hashes, or raw tokens.
		$this->assertStringNotContainsString( $raw_token, $exported_json );
		$this->assertStringNotContainsString( $encrypted_token, $exported_json );
		$this->assertStringNotContainsString( $token_hash, $exported_json );

		// Unknown user email returns empty cleanly.
		$unknown_export = Privacy::export_user_data( 'nobody@example.test', 1 );
		$this->assertSame( array(), $unknown_export['data'] );
		$this->assertTrue( $unknown_export['done'] );

		// Erase user data removes linked subscriber row while leaving other users and aggregated campaign totals intact.
		$erased = Privacy::erase_user_data( 'customer@example.test', 1 );

		$this->assertTrue( $erased['items_removed'] );
		$this->assertFalse( $erased['items_retained'] );
		$this->assertTrue( $erased['done'] );
		$this->assertArrayNotHasKey( 10, $this->fake_wpdb->subscribers );
		$this->assertArrayHasKey( 11, $this->fake_wpdb->subscribers );
		$this->assertSame( 100, $this->fake_wpdb->campaigns[5]['total_sent'] );
		$this->assertSame( '450.00', $this->fake_wpdb->campaigns[5]['total_revenue'] );
	}

	public function test_analytics_and_diagnostics_pages_render_expected_sections(): void {
		$this->fake_wpdb->campaigns[1] = array(
			'id'            => 1,
			'title'         => 'Weekend Promo',
			'campaign_type' => 'custom',
			'trigger_event' => '',
			'status'        => 'completed',
			'total_queued'  => 10,
			'total_sent'    => 9,
			'total_failed'  => 1,
			'total_clicked' => 3,
			'total_revenue' => '120.50',
			'created_at'    => gmdate( 'Y-m-d H:i:s' ),
		);
		$this->fake_wpdb->events[]     = array(
			'id'            => 1,
			'campaign_id'   => 1,
			'subscriber_id' => 42,
			'event_type'    => 'failed',
			'error_code'    => 'UNREGISTERED',
			'created_at'    => gmdate( 'Y-m-d H:i:s' ),
		);

		ob_start();
		Analytics_Page::render();
		$analytics_html = (string) ob_get_clean();

		$this->assertStringContainsString( 'OptiNotify Analytics', $analytics_html );
		$this->assertStringContainsString( '<svg', $analytics_html );
		$this->assertStringContainsString( 'Weekend Promo', $analytics_html );
		$this->assertStringContainsString( 'UNREGISTERED', $analytics_html );
		$this->assertStringContainsString( 'admin-post.php?action=optinotify_export_csv', $analytics_html );

		ob_start();
		Diagnostics_Page::render();
		$diagnostics_html = (string) ob_get_clean();

		$this->assertStringContainsString( 'OptiNotify Diagnostics', $diagnostics_html );
		$this->assertStringContainsString( '/optinotify-sw.js', $diagnostics_html );
		$this->assertStringContainsString( '/optinotify-manifest.json', $diagnostics_html );
	}

	public function test_diagnostics_reports_failures_and_privacy_handles_delete_failure(): void {
		$GLOBALS['optinotify_test_is_ssl']   = false;
		$GLOBALS['optinotify_test_home_url'] = 'http://shop.example.test';
		unset( $_SERVER['HTTP_CF_RAY'] );

		$checks = Diagnostics::run_checks();
		$this->assertSame( 'fail', $checks['https']['status'] );
		$this->assertSame( 'fail', $checks['firebase_oauth']['status'] );
		$this->assertSame( 'fail', $checks['rest_api']['status'] );
		$this->assertSame( 'pass', $checks['cloudflare']['status'] );

		$GLOBALS['optinotify_test_users'][] = (object) array(
			'ID'         => 88,
			'user_email' => 'retain@example.test',
		);
		$this->fake_wpdb->subscribers[20]   = array(
			'id'      => 20,
			'user_id' => 88,
		);
		$this->fake_wpdb->fail_delete       = true;

		$erased = Privacy::erase_user_data( 'retain@example.test', 1 );
		$this->assertFalse( $erased['items_removed'] );
		$this->assertTrue( $erased['items_retained'] );
		$this->assertTrue( $erased['done'] );
		$this->assertNotEmpty( $erased['messages'] );

		$GLOBALS['optinotify_test_capabilities'] = array();

		$analytics_denied = false;
		try {
			Analytics_Page::render();
		} catch ( RuntimeException $e ) {
			$analytics_denied = true;
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertTrue( $analytics_denied );

		$diagnostics_denied = false;
		try {
			Diagnostics_Page::render();
		} catch ( RuntimeException $e ) {
			$diagnostics_denied = true;
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertTrue( $diagnostics_denied );
	}
}
