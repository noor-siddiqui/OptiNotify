<?php
/**
 * Unit tests for OptiNotify\REST_API.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use OptiNotify\Crypto;
use OptiNotify\FCM_V1;
use OptiNotify\REST_API;
use PHPUnit\Framework\TestCase;

/**
 * In-memory WPDB double implementing the subset of SQL queries used by OptiNotify\REST_API.
 */
final class RestApiTestFakeWPDB extends OptiNotify_Test_WPDB {

	/** @var array<int, array<string, mixed>> */
	public array $subscribers = array();

	/** @var array<int, array<string, mixed>> */
	public array $campaigns = array();

	/** @var array<int, array<string, mixed>> */
	public array $events = array();

	public int $insert_id = 0;

	public bool $fail_insert = false;

	public bool $fail_update = false;

	public bool $fail_query = false;

	public bool $return_zero_on_update = false;

	public bool $return_zero_on_query = false;

	public function get_var( string $query ): mixed {
		if ( preg_match( "/FROM\s+\w+optinotify_subscribers\s+WHERE\s+token_hash\s*=\s*'([^']+)'/i", $query, $m ) ) {
			foreach ( $this->subscribers as $id => $row ) {
				if ( ( $row['token_hash'] ?? '' ) === stripslashes( $m[1] ) ) {
					return $id;
				}
			}
			return null;
		}

		if ( preg_match( "/SELECT\s+token_encrypted\s+FROM\s+\w+optinotify_subscribers\s+WHERE\s+user_id\s*=\s*(\d+)\s+AND\s+status\s*=\s*'active'/i", $query, $m ) ) {
			$target_user = (int) $m[1];
			$matches     = array();
			foreach ( $this->subscribers as $id => $row ) {
				if ( (int) ( $row['user_id'] ?? 0 ) === $target_user && 'active' === ( $row['status'] ?? '' ) ) {
					$row['id'] = $id;
					$matches[] = $row;
				}
			}
			if ( empty( $matches ) ) {
				return null;
			}
			usort(
				$matches,
				static function ( array $a, array $b ): int {
					$cmp = strcmp( (string) ( $b['last_seen_at'] ?? '' ), (string) ( $a['last_seen_at'] ?? '' ) );
					return 0 !== $cmp ? $cmp : ( (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 ) );
				}
			);
			return (string) ( $matches[0]['token_encrypted'] ?? '' );
		}

		return null;
	}

	public function get_row( string $query, string $output = OBJECT ): array|object|null {
		if ( preg_match( "/FROM\s+\w+optinotify_subscribers\s+WHERE\s+token_hash\s*=\s*'([^']+)'/i", $query, $m ) ) {
			foreach ( $this->subscribers as $row ) {
				if ( ( $row['token_hash'] ?? '' ) === stripslashes( $m[1] ) ) {
					return $this->format_row( $row, $output );
				}
			}
			return null;
		}

		if ( preg_match( '/FROM\s+\w+optinotify_campaigns\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $m ) ) {
			$row = $this->campaigns[ (int) $m[1] ] ?? null;
			return $this->format_row( $row, $output );
		}

		return null;
	}

	public function get_results( string $query, string $output = OBJECT ): array {
		if ( ! str_contains( $query, 'optinotify_campaigns' ) ) {
			return array();
		}

		$limit = 10;
		if ( preg_match( '/LIMIT\s+(\d+)/i', $query, $m ) ) {
			$limit = (int) $m[1];
		}

		$rows = array();
		foreach ( $this->campaigns as $row ) {
			if ( in_array( $row['status'] ?? '', array( 'sent', 'completed' ), true ) ) {
				$rows[] = $row;
			}
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$cmp = strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) );
				return 0 !== $cmp ? $cmp : ( (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 ) );
			}
		);

		$rows = array_slice( $rows, 0, $limit );

		return array_map(
			fn( array $row ): array|object => $this->format_row( $row, $output ),
			$rows
		);
	}

	public function insert( string $table, array $data, array|string|null $format = null ): int|false {
		if ( $this->fail_insert ) {
			return false;
		}

		if ( str_ends_with( $table, 'optinotify_subscribers' ) ) {
			$this->insert_id                       = count( $this->subscribers ) + 1;
			$data['id']                            = $this->insert_id;
			$this->subscribers[ $this->insert_id ] = $data;
			return 1;
		}

		if ( str_ends_with( $table, 'optinotify_events' ) ) {
			$this->insert_id                  = count( $this->events ) + 1;
			$data['id']                       = $this->insert_id;
			$this->events[ $this->insert_id ] = $data;
			return 1;
		}

		return false;
	}

	public function update( string $table, array $data, array $where, array|string|null $format = null, array|string|null $where_format = null ): int|false {
		if ( $this->fail_update ) {
			return false;
		}

		if ( $this->return_zero_on_update ) {
			return 0;
		}

		if ( str_ends_with( $table, 'optinotify_subscribers' ) ) {
			foreach ( $this->subscribers as $id => $row ) {
				$matches = true;
				foreach ( $where as $col => $val ) {
					if ( ( $row[ $col ] ?? null ) !== $val ) {
						$matches = false;
						break;
					}
				}
				if ( $matches ) {
					$this->subscribers[ $id ] = array_merge( $row, $data );
					return 1;
				}
			}
			return 0;
		}

		return 0;
	}

	public function query( string $sql ): int|bool {
		if ( $this->fail_query ) {
			return false;
		}

		if ( $this->return_zero_on_query ) {
			return 0;
		}

		$this->queries[] = $sql;
		if ( preg_match( '/UPDATE\s+\w+optinotify_campaigns\s+SET\s+total_clicked\s*=\s*total_clicked\s*\+\s*1\s+WHERE\s+id\s*=\s*(\d+)/i', $sql, $m ) ) {
			$id = (int) $m[1];
			if ( isset( $this->campaigns[ $id ] ) ) {
				$this->campaigns[ $id ]['total_clicked'] = (int) ( $this->campaigns[ $id ]['total_clicked'] ?? 0 ) + 1;
				return 1;
			}
			return 0;
		}

		return parent::query( $sql );
	}

	private function format_row( ?array $row, string $output ): array|object|null {
		if ( null === $row ) {
			return null;
		}
		if ( ARRAY_A === $output ) {
			return $row;
		}
		return (object) $row;
	}
}

final class RestApiTest extends TestCase {

	private RestApiTestFakeWPDB $wpdb;

	/** @var array<string, mixed> */
	private array $original_server = array();

	/** @var array<int, array{name: string, value: string, options: array<string, mixed>}> */
	private array $captured_cookies = array();

	protected function setUp(): void {
		parent::setUp();

		$this->original_server = $_SERVER;
		$this->wpdb            = new RestApiTestFakeWPDB();
		$GLOBALS['wpdb']       = $this->wpdb;

		$GLOBALS['optinotify_test_options']         = array();
		$GLOBALS['optinotify_test_transients']      = array();
		$GLOBALS['optinotify_test_rest_routes']     = array();
		$GLOBALS['optinotify_test_object_cache']    = array();
		$GLOBALS['optinotify_test_cache_ttls']      = array();
		$GLOBALS['optinotify_test_use_ext_cache']   = false;
		$GLOBALS['optinotify_test_is_ssl']          = false;
		$GLOBALS['optinotify_test_current_user_id'] = 0;
		$GLOBALS['optinotify_test_capabilities']    = array();
		$GLOBALS['optinotify_test_valid_nonces']    = array();
		$GLOBALS['optinotify_test_home_url']        = 'https://example.test';
		$GLOBALS['optinotify_test_hooks']           = array();

		$this->captured_cookies = array();
		REST_API::set_cookie_writer(
			function ( string $name, string $value, array $options ): void {
				$this->captured_cookies[] = array(
					'name'    => $name,
					'value'   => $value,
					'options' => $options,
				);
			}
		);

		FCM_V1::set_http_runner( null );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
		unset( $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_CF_Connecting_IP'] );
	}

	protected function tearDown(): void {
		$_SERVER = $this->original_server;
		REST_API::set_cookie_writer( null );
		FCM_V1::set_http_runner( null );
		parent::tearDown();
	}

	public function test_resolve_client_ip_ignores_cf_header_unless_enabled(): void {
		$server = array(
			'REMOTE_ADDR'           => '203.0.113.10',
			'HTTP_CF_Connecting_IP' => '198.51.100.42',
		);

		$this->assertSame( '203.0.113.10', REST_API::resolve_client_ip( $server, false ) );
		$this->assertSame( '198.51.100.42', REST_API::resolve_client_ip( $server, true ) );

		$server_upper = array(
			'REMOTE_ADDR'           => '203.0.113.10',
			'HTTP_CF_CONNECTING_IP' => '198.51.100.99',
		);

		$this->assertSame( '203.0.113.10', REST_API::resolve_client_ip( $server_upper, false ) );
		$this->assertSame( '198.51.100.99', REST_API::resolve_client_ip( $server_upper, true ) );

		$server_invalid = array(
			'REMOTE_ADDR'           => '203.0.113.10',
			'HTTP_CF_CONNECTING_IP' => 'not-an-ip',
		);
		$this->assertSame( '203.0.113.10', REST_API::resolve_client_ip( $server_invalid, true ) );
		$this->assertSame( '0.0.0.0', REST_API::resolve_client_ip( array(), false ) );
	}

	public function test_session_endpoint_returns_nonce_with_no_store_and_checks_origin(): void {
		$_SERVER['HTTP_ORIGIN'] = 'https://example.test';
		$request                = new WP_REST_Request( 'GET', '/optinotify/v1/session' );

		$permission = REST_API::check_session_permission();
		$this->assertTrue( $permission );

		$response = REST_API::handle_session( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'Cache-Control', $headers );
		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );

		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertNotEmpty( $data['nonce'] );
		$this->assertNotFalse( wp_verify_nonce( $data['nonce'], 'wp_rest' ) );

		// Foreign origin must be rejected with 403.
		$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
		$foreign_perm           = REST_API::check_session_permission();
		$this->assertInstanceOf( WP_Error::class, $foreign_perm );
		$this->assertSame( 403, $foreign_perm->get_error_data()['status'] );

		$foreign_response = REST_API::handle_session( $request );
		$this->assertInstanceOf( WP_Error::class, $foreign_response );
		$this->assertSame( 403, $foreign_response->get_error_data()['status'] );

		// Verify Origin helper directly.
		$this->assertTrue( REST_API::is_valid_origin( array( 'HTTP_ORIGIN' => 'https://example.test' ), 'https://example.test' ) );
		$this->assertFalse( REST_API::is_valid_origin( array( 'HTTP_ORIGIN' => 'https://evil.example' ), 'https://example.test' ) );
		$this->assertFalse( REST_API::is_valid_origin( array( 'HTTP_ORIGIN' => 'null' ), 'https://example.test' ) );
		$this->assertTrue( REST_API::is_valid_origin( array( 'HTTP_REFERER' => 'https://example.test/shop/' ), 'https://example.test' ) );
		$this->assertFalse( REST_API::is_valid_origin( array( 'HTTP_REFERER' => 'https://evil.example/page' ), 'https://example.test' ) );
		$this->assertTrue( REST_API::is_valid_origin( array(), 'https://example.test' ) );
	}

	public function test_event_endpoint_verifies_hmac_and_sets_httponly_attribution_cookie(): void {
		$this->wpdb->campaigns[42] = array(
			'id'            => 42,
			'title'         => 'Flash Sale',
			'total_clicked' => 3,
			'status'        => 'completed',
		);

		update_option(
			'optinotify_settings',
			array(
				'attribution_window_days' => 14,
			)
		);
		$GLOBALS['optinotify_test_is_ssl'] = true;

		$valid_sig = Crypto::sign_event( 42, 1089 );
		$request   = new WP_REST_Request( 'POST', '/optinotify/v1/event' );
		$request->set_param( 'campaign_id', 42 );
		$request->set_param( 'subscriber_id', 1089 );
		$request->set_param( 'sig', $valid_sig );
		$request->set_param( 'event_type', 'clicked' );

		$before   = time();
		$response = REST_API::handle_event( $request );
		$after    = time();

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $this->wpdb->events );
		$this->assertSame( 42, $this->wpdb->events[1]['campaign_id'] );
		$this->assertSame( 1089, $this->wpdb->events[1]['subscriber_id'] );
		$this->assertSame( 'clicked', $this->wpdb->events[1]['event_type'] );
		$this->assertSame( 4, $this->wpdb->campaigns[42]['total_clicked'] );

		$this->assertCount( 1, $this->captured_cookies );
		$cookie = $this->captured_cookies[0];
		$this->assertSame( 'optinotify_attr', $cookie['name'] );
		$this->assertSame( "42.1089.{$valid_sig}", $cookie['value'] );
		$this->assertSame( '/', $cookie['options']['path'] );
		$this->assertTrue( $cookie['options']['secure'] );
		$this->assertTrue( $cookie['options']['httponly'] );
		$this->assertSame( 'Lax', $cookie['options']['samesite'] );
		$this->assertGreaterThanOrEqual( $before + ( 14 * DAY_IN_SECONDS ), $cookie['options']['expires'] );
		$this->assertLessThanOrEqual( $after + ( 14 * DAY_IN_SECONDS ), $cookie['options']['expires'] );

		// Invalid signature returns 403 and records nothing.
		$this->captured_cookies = array();
		$bad_request            = new WP_REST_Request( 'POST', '/optinotify/v1/event' );
		$bad_request->set_param( 'campaign_id', 42 );
		$bad_request->set_param( 'subscriber_id', 1089 );
		$bad_request->set_param( 'sig', str_repeat( '0', 64 ) );
		$bad_request->set_param( 'event_type', 'clicked' );

		$bad_response = REST_API::handle_event( $bad_request );
		$this->assertInstanceOf( WP_Error::class, $bad_response );
		$this->assertSame( 403, $bad_response->get_error_data()['status'] );
		$this->assertCount( 1, $this->wpdb->events );
		$this->assertSame( 4, $this->wpdb->campaigns[42]['total_clicked'] );
		$this->assertCount( 0, $this->captured_cookies );
	}

	public function test_rate_limit_blocks_requests_over_threshold(): void {
		// Object cache path (group optinotify_rl, TTL 60).
		$GLOBALS['optinotify_test_use_ext_cache'] = true;

		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertTrue( REST_API::check_rate_limit( 'subscribe', '203.0.113.50', 3 ) );
		}
		$this->assertFalse( REST_API::check_rate_limit( 'subscribe', '203.0.113.50', 3 ) );

		$this->assertArrayHasKey( 'optinotify_rl', $GLOBALS['optinotify_test_object_cache'] );
		$this->assertArrayHasKey( 'optinotify_rl', $GLOBALS['optinotify_test_cache_ttls'] );
		foreach ( $GLOBALS['optinotify_test_cache_ttls']['optinotify_rl'] as $ttl ) {
			$this->assertSame( 60, $ttl );
		}

		// Transient fallback path.
		$GLOBALS['optinotify_test_use_ext_cache'] = false;
		$GLOBALS['optinotify_test_transients']    = array();

		for ( $i = 1; $i <= 2; $i++ ) {
			$this->assertTrue( REST_API::check_rate_limit( 'event', '198.51.100.7', 2 ) );
		}
		$this->assertFalse( REST_API::check_rate_limit( 'event', '198.51.100.7', 2 ) );
		$this->assertNotEmpty( $GLOBALS['optinotify_test_transients'] );

		// Route permission callback returns 429 when limit exceeded.
		$_SERVER['REMOTE_ADDR'] = '192.0.2.88';
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->assertTrue( REST_API::check_rate_limit( 'subscribe', '192.0.2.88', 20 ) );
		}

		$_SERVER['HTTP_ORIGIN'] = 'https://example.test';
		$nonce                  = wp_create_nonce( 'wp_rest' );
		$req                    = new WP_REST_Request( 'POST', '/optinotify/v1/subscribe' );
		$req->set_header( 'X-WP-Nonce', $nonce );

		$perm = REST_API::check_subscribe_permission( $req );
		$this->assertInstanceOf( WP_Error::class, $perm );
		$this->assertSame( 429, $perm->get_error_data()['status'] );
	}

	public function test_test_endpoint_requires_manage_options(): void {
		$nonce = wp_create_nonce( 'wp_rest' );
		$req   = new WP_REST_Request( 'POST', '/optinotify/v1/test' );
		$req->set_header( 'X-WP-Nonce', $nonce );
		$req->set_param( 'token', 'fake-device-token-123' );
		$req->set_param( 'title', 'Test Push' );
		$req->set_param( 'body', 'Hello from OptiNotify' );
		$req->set_param( 'url', 'https://example.test/promo' );

		// Non-admin must receive 403.
		$GLOBALS['optinotify_test_capabilities']['manage_options'] = false;
		$perm = REST_API::check_test_permission( $req );
		$this->assertInstanceOf( WP_Error::class, $perm );
		$this->assertSame( 403, $perm->get_error_data()['status'] );

		// Admin without valid nonce must receive 403.
		$GLOBALS['optinotify_test_capabilities']['manage_options'] = true;
		$bad_nonce_req = new WP_REST_Request( 'POST', '/optinotify/v1/test' );
		$bad_nonce_req->set_header( 'X-WP-Nonce', 'invalid-nonce' );
		$perm_bad_nonce = REST_API::check_test_permission( $bad_nonce_req );
		$this->assertInstanceOf( WP_Error::class, $perm_bad_nonce );
		$this->assertSame( 403, $perm_bad_nonce->get_error_data()['status'] );

		// Admin with valid nonce passes permission check and sends is_test = '1'.
		$this->assertTrue( REST_API::check_test_permission( $req ) );

		$account_json = wp_json_encode(
			array(
				'project_id'   => 'optinotify-test',
				'client_email' => 'svc@optinotify-test.iam.gserviceaccount.com',
				'private_key'  => 'unused-with-cached-token',
			)
		);
		update_option( 'optinotify_fcm_credentials', Crypto::encrypt( (string) $account_json ), false );
		set_transient( 'optinotify_fcm_oauth_token', 'test-bearer-token', 3000 );

		$captured_payload = null;
		FCM_V1::set_http_runner(
			static function ( string $url, array $headers, string $body ) use ( &$captured_payload ): array {
				$captured_payload = json_decode( $body, true );
				return array(
					'http_code' => 200,
					'body'      => '{"name":"projects/optinotify-test/messages/1"}',
				);
			}
		);

		$response = REST_API::handle_test( $req );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['success'] );
		$this->assertIsArray( $captured_payload );
		$this->assertSame( '1', $captured_payload['message']['data']['is_test'] );
		$this->assertSame( 'fake-device-token-123', $captured_payload['message']['token'] );
	}

	public function test_register_routes_registers_all_seven_routes(): void {
		REST_API::register_routes();

		$routes = $GLOBALS['optinotify_test_rest_routes']['optinotify/v1'] ?? array();
		$expected = array(
			'/subscribe'   => 'POST',
			'/unsubscribe' => 'POST',
			'/preferences' => 'PATCH',
			'/event'       => 'POST',
			'/test'        => 'POST',
			'/recent'      => 'GET',
			'/session'     => 'GET',
			'/my-token'    => 'GET',
		);

		$this->assertCount( 8, $routes );
		foreach ( $expected as $path => $method ) {
			$this->assertArrayHasKey( $path, $routes );
			$this->assertSame( $method, $routes[ $path ]['methods'] );
			$this->assertIsCallable( $routes[ $path ]['callback'] );
			$this->assertIsCallable( $routes[ $path ]['permission_callback'] );
		}
	}

	public function test_subscribe_unsubscribe_and_preferences_flow(): void {
		$GLOBALS['optinotify_test_current_user_id'] = 17;
		$_SERVER['HTTP_ORIGIN']                     = 'https://example.test';
		$nonce                                      = wp_create_nonce( 'wp_rest' );

		update_option(
			'optinotify_settings',
			array(
				'topics' => array(
					'new_products'  => 'New Products',
					'offers'        => 'Offers',
					'announcements' => 'Announcements',
				),
			)
		);

		$sub_req = new WP_REST_Request( 'POST', '/optinotify/v1/subscribe' );
		$sub_req->set_header( 'X-WP-Nonce', $nonce );
		$sub_req->set_param( 'token', 'fcm-device-token-xyz' );
		$sub_req->set_param( 'platform', 'android' );
		$sub_req->set_param( 'browser', 'chrome' );
		$sub_req->set_param( 'topics', array( 'new_products', 'unknown_topic', 'offers' ) );

		$this->assertTrue( REST_API::check_subscribe_permission( $sub_req ) );
		$sub_res = REST_API::handle_subscribe( $sub_req );
		$this->assertInstanceOf( WP_REST_Response::class, $sub_res );
		$this->assertSame( 201, $sub_res->get_status() );
		$this->assertCount( 1, $this->wpdb->subscribers );

		$stored = $this->wpdb->subscribers[1];
		$this->assertSame( 17, $stored['user_id'] );
		$this->assertSame( Crypto::hash_token( 'fcm-device-token-xyz' ), $stored['token_hash'] );
		$this->assertSame( 'fcm-device-token-xyz', Crypto::decrypt( $stored['token_encrypted'] ) );
		$this->assertSame( 'active', $stored['status'] );
		$this->assertSame( array( 'new_products', 'offers' ), json_decode( $stored['topics'], true ) );

		// Re-subscribing with same token updates existing row instead of duplicating.
		$sub_req->set_param( 'browser', 'edge' );
		$sub_res_2 = REST_API::handle_subscribe( $sub_req );
		$this->assertSame( 200, $sub_res_2->get_status() );
		$this->assertCount( 1, $this->wpdb->subscribers );
		$this->assertSame( 'edge', $this->wpdb->subscribers[1]['browser'] );

		// PATCH /preferences updates topics.
		$pref_req = new WP_REST_Request( 'PATCH', '/optinotify/v1/preferences' );
		$pref_req->set_param( 'token', 'fcm-device-token-xyz' );
		$pref_req->set_param( 'topics', array( 'announcements' ) );
		$pref_res = REST_API::handle_preferences( $pref_req );
		$this->assertInstanceOf( WP_REST_Response::class, $pref_res );
		$this->assertSame( 200, $pref_res->get_status() );
		$this->assertSame( array( 'announcements' ), json_decode( $this->wpdb->subscribers[1]['topics'], true ) );

		// Unknown token returns 404.
		$unknown_pref = new WP_REST_Request( 'PATCH', '/optinotify/v1/preferences' );
		$unknown_pref->set_param( 'token', 'nonexistent-token' );
		$unknown_pref->set_param( 'topics', array( 'offers' ) );
		$unknown_res = REST_API::handle_preferences( $unknown_pref );
		$this->assertInstanceOf( WP_Error::class, $unknown_res );
		$this->assertSame( 404, $unknown_res->get_error_data()['status'] );

		// POST /unsubscribe marks status = unsubscribed.
		$unsub_req = new WP_REST_Request( 'POST', '/optinotify/v1/unsubscribe' );
		$unsub_req->set_param( 'token', 'fcm-device-token-xyz' );
		$unsub_res = REST_API::handle_unsubscribe( $unsub_req );
		$this->assertInstanceOf( WP_REST_Response::class, $unsub_res );
		$this->assertSame( 200, $unsub_res->get_status() );
		$this->assertSame( 'unsubscribed', $this->wpdb->subscribers[1]['status'] );
	}

	public function test_recent_endpoint_returns_completed_campaigns_with_cache_header(): void {
		$this->wpdb->campaigns = array(
			1 => array(
				'id'         => 1,
				'title'      => 'Draft Campaign',
				'body'       => 'Not sent yet',
				'image_url'  => '',
				'target_url' => 'https://example.test/draft',
				'status'     => 'draft',
				'created_at' => '2026-12-28 10:00:00',
			),
			2 => array(
				'id'         => 2,
				'title'      => 'Sent Campaign',
				'body'       => 'Body two',
				'image_url'  => 'https://example.test/img2.jpg',
				'target_url' => 'https://example.test/2',
				'status'     => 'sent',
				'created_at' => '2026-12-28 11:00:00',
			),
			3 => array(
				'id'         => 3,
				'title'      => 'Completed Campaign',
				'body'       => 'Body three',
				'image_url'  => 'https://example.test/img3.jpg',
				'target_url' => 'https://example.test/3',
				'status'     => 'completed',
				'created_at' => '2026-12-28 12:00:00',
			),
		);

		$req = new WP_REST_Request( 'GET', '/optinotify/v1/recent' );
		$res = REST_API::handle_recent( $req );

		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'public, max-age=60', $res->get_headers()['Cache-Control'] );

		$items = $res->get_data();
		$this->assertCount( 2, $items );
		$this->assertSame( 'Completed Campaign', $items[0]['title'] );
		$this->assertSame( 'Sent Campaign', $items[1]['title'] );
	}

	public function test_rate_limit_uses_fixed_minute_window_buckets(): void {
		$GLOBALS['optinotify_test_use_ext_cache'] = true;

		$prev_window = (int) floor( time() / 60 ) - 1;
		$prev_key    = 'optinotify_rl_' . substr( hash( 'sha256', 'subscribe|203.0.113.77' ), 0, 24 ) . '_' . $prev_window;
		wp_cache_set( $prev_key, 99, 'optinotify_rl', 60 );

		// Current minute window must start fresh and ignore the exhausted previous window.
		$this->assertTrue( REST_API::check_rate_limit( 'subscribe', '203.0.113.77', 2 ) );
		$this->assertTrue( REST_API::check_rate_limit( 'subscribe', '203.0.113.77', 2 ) );
		$this->assertFalse( REST_API::check_rate_limit( 'subscribe', '203.0.113.77', 2 ) );

		$cache_keys = array_keys( $GLOBALS['optinotify_test_object_cache']['optinotify_rl'] );
		$this->assertCount( 2, $cache_keys );
		$this->assertContains( $prev_key, $cache_keys );

		// Transient fallback also scopes keys by fixed minute bucket.
		$GLOBALS['optinotify_test_use_ext_cache'] = false;
		$GLOBALS['optinotify_test_transients']    = array();

		$prev_transient_key = 'optinotify_rl_' . substr( hash( 'sha256', 'event|198.51.100.88' ), 0, 24 ) . '_' . $prev_window;
		set_transient( $prev_transient_key, 99, 60 );

		$this->assertTrue( REST_API::check_rate_limit( 'event', '198.51.100.88', 1 ) );
		$this->assertFalse( REST_API::check_rate_limit( 'event', '198.51.100.88', 1 ) );
		$this->assertCount( 2, $GLOBALS['optinotify_test_transients'] );
	}

	public function test_db_write_failures_return_500_and_zero_rows_allowed(): void {
		$token_hash = Crypto::hash_token( 'existing-token' );
		$this->wpdb->subscribers[1] = array(
			'id'              => 1,
			'token_hash'      => $token_hash,
			'token_encrypted' => Crypto::encrypt( 'existing-token' ),
			'platform'        => 'desktop',
			'browser'         => 'chrome',
			'topics'          => '["offers"]',
			'status'          => 'active',
		);
		$this->wpdb->campaigns[7] = array(
			'id'            => 7,
			'total_clicked' => 0,
			'status'        => 'completed',
		);

		$sub_req = new WP_REST_Request( 'POST', '/optinotify/v1/subscribe' );
		$sub_req->set_param( 'token', 'existing-token' );
		$sub_req->set_param( 'platform', 'desktop' );
		$sub_req->set_param( 'browser', 'firefox' );
		$sub_req->set_param( 'topics', array( 'offers' ) );

		// update() failure on existing subscriber -> 500.
		$this->wpdb->fail_update = true;
		$res                     = REST_API::handle_subscribe( $sub_req );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'optinotify_db_error', $res->get_error_code() );
		$this->assertSame( 500, $res->get_error_data()['status'] );

		// insert() failure on new subscriber -> 500.
		$new_sub_req = new WP_REST_Request( 'POST', '/optinotify/v1/subscribe' );
		$new_sub_req->set_param( 'token', 'brand-new-token' );
		$this->wpdb->fail_insert = true;
		$res_insert              = REST_API::handle_subscribe( $new_sub_req );
		$this->assertInstanceOf( WP_Error::class, $res_insert );
		$this->assertSame( 'optinotify_db_error', $res_insert->get_error_code() );
		$this->assertSame( 500, $res_insert->get_error_data()['status'] );

		// update() failure on unsubscribe -> 500.
		$unsub_req = new WP_REST_Request( 'POST', '/optinotify/v1/unsubscribe' );
		$unsub_req->set_param( 'token', 'existing-token' );
		$res_unsub = REST_API::handle_unsubscribe( $unsub_req );
		$this->assertInstanceOf( WP_Error::class, $res_unsub );
		$this->assertSame( 500, $res_unsub->get_error_data()['status'] );

		// update() failure on preferences -> 500.
		$pref_req = new WP_REST_Request( 'PATCH', '/optinotify/v1/preferences' );
		$pref_req->set_param( 'token', 'existing-token' );
		$pref_req->set_param( 'topics', array( 'offers' ) );
		$res_pref = REST_API::handle_preferences( $pref_req );
		$this->assertInstanceOf( WP_Error::class, $res_pref );
		$this->assertSame( 500, $res_pref->get_error_data()['status'] );

		// insert() failure on event -> 500 and no cookie emitted.
		$sig       = Crypto::sign_event( 7, 1 );
		$event_req = new WP_REST_Request( 'POST', '/optinotify/v1/event' );
		$event_req->set_param( 'campaign_id', 7 );
		$event_req->set_param( 'subscriber_id', 1 );
		$event_req->set_param( 'sig', $sig );
		$event_req->set_param( 'event_type', 'clicked' );

		$res_event_insert = REST_API::handle_event( $event_req );
		$this->assertInstanceOf( WP_Error::class, $res_event_insert );
		$this->assertSame( 500, $res_event_insert->get_error_data()['status'] );
		$this->assertCount( 0, $this->captured_cookies );

		// query() failure on event -> 500 and no cookie emitted.
		$this->wpdb->fail_insert = false;
		$this->wpdb->fail_query  = true;
		$res_event_query         = REST_API::handle_event( $event_req );
		$this->assertInstanceOf( WP_Error::class, $res_event_query );
		$this->assertSame( 500, $res_event_query->get_error_data()['status'] );
		$this->assertCount( 0, $this->captured_cookies );

		// 0 rows affected is allowed (not treated as an error).
		$this->wpdb->fail_update           = false;
		$this->wpdb->fail_query            = false;
		$this->wpdb->return_zero_on_update = true;
		$this->wpdb->return_zero_on_query  = true;

		$ok_pref = REST_API::handle_preferences( $pref_req );
		$this->assertInstanceOf( WP_REST_Response::class, $ok_pref );
		$this->assertSame( 200, $ok_pref->get_status() );

		$ok_unsub = REST_API::handle_unsubscribe( $unsub_req );
		$this->assertInstanceOf( WP_REST_Response::class, $ok_unsub );
		$this->assertSame( 200, $ok_unsub->get_status() );

		$ok_event = REST_API::handle_event( $event_req );
		$this->assertInstanceOf( WP_REST_Response::class, $ok_event );
		$this->assertSame( 200, $ok_event->get_status() );
		$this->assertCount( 1, $this->captured_cookies );
	}

	public function test_init_registers_ajax_nonce_refresh_hooks_and_handler_checks_origin(): void {
		$GLOBALS['optinotify_test_hooks']         = array();
		$GLOBALS['optinotify_test_json_response'] = null;

		REST_API::init();
		$this->assertArrayHasKey( 'wp_ajax_optinotify_refresh_nonce', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 'wp_ajax_nopriv_optinotify_refresh_nonce', $GLOBALS['optinotify_test_hooks']['action'] );

		$original_origin       = $_SERVER['HTTP_ORIGIN'] ?? null;
		$_SERVER['HTTP_ORIGIN'] = 'https://evil.example.net';
		try {
			REST_API::handle_ajax_refresh_nonce();
			$denied = $GLOBALS['optinotify_test_json_response'];
			$this->assertIsArray( $denied );
			$this->assertFalse( $denied['success'] );
			$this->assertSame( 403, $denied['status_code'] );
			$this->assertSame( 'optinotify_invalid_origin', $denied['payload']['data']['code'] );

			$_SERVER['HTTP_ORIGIN'] = 'https://example.test';
			REST_API::handle_ajax_refresh_nonce();
			$allowed = $GLOBALS['optinotify_test_json_response'];
			$this->assertIsArray( $allowed );
			$this->assertTrue( $allowed['success'] );
			$this->assertSame( 200, $allowed['status_code'] );
			$this->assertIsString( $allowed['payload']['data']['nonce'] );
			$this->assertNotSame( '', $allowed['payload']['data']['nonce'] );
		} finally {
			if ( null === $original_origin ) {
				unset( $_SERVER['HTTP_ORIGIN'] );
			} else {
				$_SERVER['HTTP_ORIGIN'] = $original_origin;
			}
		}
	}

	public function test_validate_optional_url_allows_only_http_and_https(): void {
		$this->assertTrue( REST_API::validate_optional_url( '' ) );
		$this->assertTrue( REST_API::validate_optional_url( null ) );
		$this->assertTrue( REST_API::validate_optional_url( 'https://example.test/sale' ) );
		$this->assertTrue( REST_API::validate_optional_url( 'http://example.test/sale' ) );

		$this->assertFalse( REST_API::validate_optional_url( 'ftp://example.test/file' ) );
		$this->assertFalse( REST_API::validate_optional_url( 'mailto:test@example.test' ) );
		$this->assertFalse( REST_API::validate_optional_url( 'javascript:alert(1)' ) );
	}

	public function test_handle_my_token_returns_decrypted_active_user_token_or_empty(): void {
		$GLOBALS['optinotify_test_current_user_id'] = 0;
		$guest_res                                  = REST_API::handle_my_token();
		$this->assertInstanceOf( \WP_REST_Response::class, $guest_res );
		$this->assertSame( 200, $guest_res->get_status() );
		$this->assertSame( '', $guest_res->get_data()['token'] );

		$GLOBALS['optinotify_test_current_user_id'] = 42;
		$empty_res                                  = REST_API::handle_my_token();
		$this->assertSame( '', $empty_res->get_data()['token'] );

		$older_encrypted  = Crypto::encrypt( 'fcm-token-older' );
		$latest_encrypted = Crypto::encrypt( 'fcm-token-latest' );
		$unsub_encrypted  = Crypto::encrypt( 'fcm-token-unsubscribed' );
		$this->assertIsString( $older_encrypted );
		$this->assertIsString( $latest_encrypted );
		$this->assertIsString( $unsub_encrypted );

		$this->wpdb->subscribers = array(
			1 => array(
				'user_id'         => 42,
				'token_encrypted' => $older_encrypted,
				'status'          => 'active',
				'last_seen_at'    => '2026-12-28 10:00:00',
			),
			2 => array(
				'user_id'         => 42,
				'token_encrypted' => $latest_encrypted,
				'status'          => 'active',
				'last_seen_at'    => '2026-12-29 06:00:00',
			),
			3 => array(
				'user_id'         => 42,
				'token_encrypted' => $unsub_encrypted,
				'status'          => 'unsubscribed',
				'last_seen_at'    => '2026-12-29 07:00:00',
			),
		);

		$found_res = REST_API::handle_my_token();
		$this->assertSame( 200, $found_res->get_status() );
		$this->assertSame( 'fcm-token-latest', $found_res->get_data()['token'] );
	}
}
