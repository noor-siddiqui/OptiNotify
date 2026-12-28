<?php
/**
 * Unit tests for OptiNotify\FCM_V1.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

final class FcmV1Test extends TestCase {

	/**
	 * Ephemeral RSA private key PEM generated for OAuth JWT tests.
	 *
	 * @var string
	 */
	private string $private_key_pem = '';

	/**
	 * Ephemeral RSA public key PEM corresponding to $private_key_pem.
	 *
	 * @var string
	 */
	private string $public_key_pem = '';

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['optinotify_test_options']               = array();
		$GLOBALS['optinotify_test_option_autoloads']      = array();
		$GLOBALS['optinotify_test_fail_update_options']   = array();
		$GLOBALS['optinotify_test_transients']            = array();
		$GLOBALS['optinotify_test_transient_expirations'] = array();
		$GLOBALS['optinotify_test_http_handler']          = null;
		$GLOBALS['optinotify_test_http_requests']         = array();

		if ( class_exists( \OptiNotify\FCM_V1::class ) ) {
			\OptiNotify\FCM_V1::set_http_runner( null );
		}

		$key_resource = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		$this->assertNotFalse( $key_resource );

		$exported = openssl_pkey_export( $key_resource, $this->private_key_pem );
		$this->assertTrue( $exported );

		$details = openssl_pkey_get_details( $key_resource );
		$this->assertIsArray( $details );
		$this->public_key_pem = (string) $details['key'];
	}

	protected function tearDown(): void {
		if ( class_exists( \OptiNotify\FCM_V1::class ) ) {
			\OptiNotify\FCM_V1::set_http_runner( null );
		}
		parent::tearDown();
	}

	private function save_test_service_account( string $project_id = 'optinotify-test-proj' ): void {
		$account = array(
			'project_id'   => $project_id,
			'client_email' => 'push@' . $project_id . '.iam.gserviceaccount.com',
			'private_key'  => $this->private_key_pem,
			'token_uri'    => 'https://oauth2.googleapis.com/token',
		);
		$saved   = \OptiNotify\Crypto::save_service_account( (string) wp_json_encode( $account ) );
		$this->assertTrue( $saved );
	}

	private function base64url_decode( string $data ): string {
		$remainder = strlen( $data ) % 4;
		if ( 0 !== $remainder ) {
			$data .= str_repeat( '=', 4 - $remainder );
		}
		$decoded = base64_decode( strtr( $data, '-_', '+/' ), true );
		$this->assertIsString( $decoded );
		return $decoded;
	}

	public function test_build_payload_matches_spec_section_5_4_contract(): void {
		$target_url = 'https://example.com/sale/?utm_source=optinotify&utm_medium=webpush&utm_campaign=flash-sale';
		$payload    = \OptiNotify\FCM_V1::build_payload(
			'device-token-abc',
			array(
				'title'              => 'Flash Sale: 25% Off New Arrivals',
				'body'               => 'Limited-time offers. Tap to shop now.',
				'image'              => 'https://example.com/wp-content/uploads/offer-banner.jpg',
				'campaign_id'        => 42,
				'subscriber_id'      => 1089,
				'target_url'         => $target_url,
				'event_sig'          => 'hmac-sig-hex',
				'icon'               => 'https://example.com/wp-content/uploads/optinotify-192.png',
				'badge'              => 'https://example.com/wp-content/uploads/optinotify-badge-96.png',
				'requireInteraction' => false,
			)
		);

		$this->assertSame(
			array(
				'message' => array(
					'token'        => 'device-token-abc',
					'notification' => array(
						'title' => 'Flash Sale: 25% Off New Arrivals',
						'body'  => 'Limited-time offers. Tap to shop now.',
						'image' => 'https://example.com/wp-content/uploads/offer-banner.jpg',
					),
					'data'         => array(
						'campaign_id'   => '42',
						'subscriber_id' => '1089',
						'target_url'    => $target_url,
						'event_sig'     => 'hmac-sig-hex',
					),
					'webpush'      => array(
						'headers'      => array(
							'Urgency' => 'high',
						),
						'notification' => array(
							'icon'               => 'https://example.com/wp-content/uploads/optinotify-192.png',
							'badge'              => 'https://example.com/wp-content/uploads/optinotify-badge-96.png',
							'requireInteraction' => false,
						),
						'fcm_options'  => array(
							'link' => $target_url,
						),
					),
				),
			),
			$payload
		);

		// Verify test push sets data.is_test = '1' and omits campaign_id, subscriber_id, and event_sig.
		$test_payload = \OptiNotify\FCM_V1::build_payload(
			'admin-token-xyz',
			array(
				'title'         => 'Test Notification',
				'body'          => 'Testing delivery.',
				'target_url'    => 'https://example.com/',
				'campaign_id'   => 99,
				'subscriber_id' => 77,
				'event_sig'     => 'should-be-omitted',
				'is_test'       => true,
			)
		);

		$this->assertSame( '1', $test_payload['message']['data']['is_test'] );
		$this->assertSame( 'https://example.com/', $test_payload['message']['data']['target_url'] );
		$this->assertArrayNotHasKey( 'campaign_id', $test_payload['message']['data'] );
		$this->assertArrayNotHasKey( 'subscriber_id', $test_payload['message']['data'] );
		$this->assertArrayNotHasKey( 'event_sig', $test_payload['message']['data'] );
		$this->assertArrayNotHasKey( 'image', $test_payload['message']['notification'] );
	}

	public function test_classify_response_maps_http_and_fcm_error_codes(): void {
		$this->assertSame(
			array(
				'status'     => 'sent',
				'error_code' => '',
			),
			\OptiNotify\FCM_V1::classify_response( 200, '{"name":"projects/p/messages/12345"}' )
		);

		$unregistered_body = (string) wp_json_encode(
			array(
				'error' => array(
					'code'    => 404,
					'message' => 'Requested entity was not found.',
					'status'  => 'NOT_FOUND',
					'details' => array(
						array(
							'@type'     => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
							'errorCode' => 'UNREGISTERED',
						),
					),
				),
			)
		);
		$this->assertSame(
			array(
				'status'     => 'stale',
				'error_code' => 'UNREGISTERED',
			),
			\OptiNotify\FCM_V1::classify_response( 404, $unregistered_body )
		);

		$invalid_arg_body = (string) wp_json_encode(
			array(
				'error' => array(
					'code'    => 400,
					'message' => 'The registration token is not a valid FCM registration token',
					'status'  => 'INVALID_ARGUMENT',
				),
			)
		);
		$this->assertSame(
			array(
				'status'     => 'stale',
				'error_code' => 'INVALID_ARGUMENT',
			),
			\OptiNotify\FCM_V1::classify_response( 400, $invalid_arg_body )
		);

		$quota_body = (string) wp_json_encode(
			array(
				'error' => array(
					'code'    => 429,
					'message' => 'Quota exceeded',
					'status'  => 'RESOURCE_EXHAUSTED',
					'details' => array(
						array(
							'@type'     => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
							'errorCode' => 'QUOTA_EXCEEDED',
						),
					),
				),
			)
		);
		$this->assertSame(
			array(
				'status'     => 'retryable',
				'error_code' => 'QUOTA_EXCEEDED',
			),
			\OptiNotify\FCM_V1::classify_response( 429, $quota_body )
		);

		$unavailable_body = (string) wp_json_encode(
			array(
				'error' => array(
					'code'   => 503,
					'status' => 'UNAVAILABLE',
				),
			)
		);
		$this->assertSame(
			array(
				'status'     => 'retryable',
				'error_code' => 'UNAVAILABLE',
			),
			\OptiNotify\FCM_V1::classify_response( 503, $unavailable_body )
		);

		$forbidden_body = (string) wp_json_encode(
			array(
				'error' => array(
					'code'   => 403,
					'status' => 'PERMISSION_DENIED',
				),
			)
		);
		$this->assertSame(
			array(
				'status'     => 'failed',
				'error_code' => 'PERMISSION_DENIED',
			),
			\OptiNotify\FCM_V1::classify_response( 403, $forbidden_body )
		);

		// A 404 without UNREGISTERED should not falsely prune valid subscribers.
		$this->assertSame(
			array(
				'status'     => 'failed',
				'error_code' => 'HTTP_404',
			),
			\OptiNotify\FCM_V1::classify_response( 404, '' )
		);

		// Network error (HTTP 0) should be retryable.
		$this->assertSame(
			array(
				'status'     => 'retryable',
				'error_code' => 'NETWORK_ERROR',
			),
			\OptiNotify\FCM_V1::classify_response( 0, '' )
		);
	}

	public function test_oauth_jwt_exchange_and_3000s_transient_cache(): void {
		$this->save_test_service_account( 'jwt-test-project' );

		$call_count = 0;
		$GLOBALS['optinotify_test_http_handler'] = static function ( string $url, array $args ) use ( &$call_count ): array {
			++$call_count;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) wp_json_encode(
					array(
						'access_token' => 'ya29.mock-access-token-' . $call_count,
						'expires_in'   => 3599,
						'token_type'   => 'Bearer',
					)
				),
			);
		};

		$token = \OptiNotify\FCM_V1::get_access_token();
		$this->assertSame( 'ya29.mock-access-token-1', $token );
		$this->assertSame( 1, $call_count );

		// Verify transient caching with 3000-second TTL.
		$this->assertSame( 'ya29.mock-access-token-1', get_transient( 'optinotify_fcm_oauth_token' ) );
		$this->assertSame( 3000, $GLOBALS['optinotify_test_transient_expirations']['optinotify_fcm_oauth_token'] );

		// Verify outgoing OAuth HTTP request and RS256 JWT header/claims/signature.
		$request = $GLOBALS['optinotify_test_http_requests'][0];
		$this->assertSame( 'https://oauth2.googleapis.com/token', $request['url'] );
		$this->assertSame( 'urn:ietf:params:oauth:grant-type:jwt-bearer', $request['args']['body']['grant_type'] );

		$jwt   = (string) $request['args']['body']['assertion'];
		$parts = explode( '.', $jwt );
		$this->assertCount( 3, $parts );

		$header = json_decode( $this->base64url_decode( $parts[0] ), true );
		$claims = json_decode( $this->base64url_decode( $parts[1] ), true );
		$sig    = $this->base64url_decode( $parts[2] );

		$this->assertSame(
			array(
				'alg' => 'RS256',
				'typ' => 'JWT',
			),
			$header
		);
		$this->assertSame( 'push@jwt-test-project.iam.gserviceaccount.com', $claims['iss'] );
		$this->assertSame( 'https://www.googleapis.com/auth/firebase.messaging', $claims['scope'] );
		$this->assertSame( 'https://oauth2.googleapis.com/token', $claims['aud'] );
		$this->assertSame( 3600, $claims['exp'] - $claims['iat'] );
		$this->assertSame( 1, openssl_verify( $parts[0] . '.' . $parts[1], $sig, $this->public_key_pem, OPENSSL_ALGO_SHA256 ) );

		// Second call hits cache without another HTTP request.
		$cached_token = \OptiNotify\FCM_V1::get_access_token();
		$this->assertSame( 'ya29.mock-access-token-1', $cached_token );
		$this->assertSame( 1, $call_count );

		// Force refresh bypasses cache and updates it.
		$refreshed = \OptiNotify\FCM_V1::get_access_token( true );
		$this->assertSame( 'ya29.mock-access-token-2', $refreshed );
		$this->assertSame( 2, $call_count );

		// Clearing cache causes the next call to mint a new token.
		\OptiNotify\FCM_V1::clear_token_cache();
		$this->assertFalse( get_transient( 'optinotify_fcm_oauth_token' ) );
		$after_clear = \OptiNotify\FCM_V1::get_access_token();
		$this->assertSame( 'ya29.mock-access-token-3', $after_clear );
		$this->assertSame( 3, $call_count );
	}

	public function test_send_batch_returns_classified_results_for_all_subscribers(): void {
		$this->save_test_service_account( 'batch-proj' );

		$oauth_calls = 0;
		$GLOBALS['optinotify_test_http_handler'] = static function () use ( &$oauth_calls ): array {
			++$oauth_calls;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '{"access_token":"ya29.batch-token","expires_in":3599}',
			);
		};

		$responses_by_token = array(
			'tok-101' => array(
				'http_code' => 200,
				'body'      => '{"name":"projects/batch-proj/messages/101"}',
			),
			'tok-102' => array(
				'http_code' => 404,
				'body'      => '{"error":{"status":"NOT_FOUND","details":[{"errorCode":"UNREGISTERED"}]}}',
			),
			'tok-103' => array(
				'http_code' => 429,
				'body'      => '{"error":{"status":"RESOURCE_EXHAUSTED","details":[{"errorCode":"QUOTA_EXCEEDED"}]}}',
			),
			'tok-104' => array(
				'http_code' => 503,
				'body'      => '{"error":{"status":"UNAVAILABLE"}}',
			),
			'tok-105' => array(
				'http_code' => 403,
				'body'      => '{"error":{"status":"PERMISSION_DENIED"}}',
			),
		);

		$captured_requests = array();
		\OptiNotify\FCM_V1::set_http_runner(
			static function ( string $url, array $headers, string $body ) use ( $responses_by_token, &$captured_requests ): array {
				$decoded             = json_decode( $body, true );
				$token               = (string) ( $decoded['message']['token'] ?? '' );
				$captured_requests[] = array(
					'url'     => $url,
					'headers' => $headers,
					'token'   => $token,
				);
				return $responses_by_token[ $token ];
			}
		);

		$items = array(
			array(
				'subscriber_id' => 101,
				'token'         => 'tok-101',
				'message_data'  => array(
					'title'         => 'Hello',
					'body'          => 'World',
					'campaign_id'   => 7,
					'subscriber_id' => 101,
					'target_url'    => 'https://example.com/a',
					'event_sig'     => 'sig-101',
				),
			),
			array(
				'subscriber_id' => 102,
				'token'         => 'tok-102',
				'message_data'  => array(
					'title'      => 'Hello',
					'body'       => 'World',
					'target_url' => 'https://example.com/a',
				),
			),
			array(
				'subscriber_id' => 103,
				'token'         => 'tok-103',
				'message_data'  => array(
					'title'      => 'Hello',
					'body'       => 'World',
					'target_url' => 'https://example.com/a',
				),
			),
			array(
				'subscriber_id' => 104,
				'token'         => 'tok-104',
				'message_data'  => array(
					'title'      => 'Hello',
					'body'       => 'World',
					'target_url' => 'https://example.com/a',
				),
			),
			array(
				'subscriber_id' => 105,
				'token'         => 'tok-105',
				'message_data'  => array(
					'title'      => 'Hello',
					'body'       => 'World',
					'target_url' => 'https://example.com/a',
				),
			),
		);

		$results = \OptiNotify\FCM_V1::send_batch( $items, 20 );

		// Token is fetched only once for the entire batch.
		$this->assertSame( 1, $oauth_calls );
		$this->assertCount( 5, $captured_requests );

		foreach ( $captured_requests as $req ) {
			$this->assertSame( 'https://fcm.googleapis.com/v1/projects/batch-proj/messages:send', $req['url'] );
			$this->assertSame( 'Bearer ya29.batch-token', $req['headers']['Authorization'] );
			$this->assertSame( 'application/json; UTF-8', $req['headers']['Content-Type'] );
		}

		$this->assertSame( array( 101, 102, 103, 104, 105 ), array_keys( $results ) );
		$this->assertSame( 'sent', $results[101]['status'] );
		$this->assertSame( '', $results[101]['error_code'] );
		$this->assertSame( 'stale', $results[102]['status'] );
		$this->assertSame( 'UNREGISTERED', $results[102]['error_code'] );
		$this->assertSame( 'retryable', $results[103]['status'] );
		$this->assertSame( 'QUOTA_EXCEEDED', $results[103]['error_code'] );
		$this->assertSame( 'retryable', $results[104]['status'] );
		$this->assertSame( 'UNAVAILABLE', $results[104]['error_code'] );
		$this->assertSame( 'failed', $results[105]['status'] );
		$this->assertSame( 'PERMISSION_DENIED', $results[105]['error_code'] );

		// Empty batch returns empty array without calling OAuth.
		$this->assertSame( array(), \OptiNotify\FCM_V1::send_batch( array() ) );
		$this->assertSame( 1, $oauth_calls );

		// send_single returns classified result for a single token.
		$single = \OptiNotify\FCM_V1::send_single(
			'tok-101',
			array(
				'title'      => 'Ping',
				'body'       => 'Test',
				'target_url' => 'https://example.com/',
				'is_test'    => true,
			)
		);
		$this->assertSame( 'sent', $single['status'] );
		$this->assertSame( '', $single['error_code'] );
		$this->assertSame( 200, $single['http_code'] );
	}

	public function test_classify_response_clears_oauth_token_cache_on_401(): void {
		set_transient( 'optinotify_fcm_oauth_token', 'ya29.revoked-token', 3000 );
		$this->assertSame( 'ya29.revoked-token', get_transient( 'optinotify_fcm_oauth_token' ) );

		$body = (string) wp_json_encode(
			array(
				'error' => array(
					'code'    => 401,
					'status'  => 'UNAUTHENTICATED',
					'message' => 'Request had invalid authentication credentials.',
				),
			)
		);

		$result = \OptiNotify\FCM_V1::classify_response( 401, $body );

		$this->assertSame(
			array(
				'status'     => 'failed',
				'error_code' => 'UNAUTHENTICATED',
			),
			$result
		);
		$this->assertFalse( get_transient( 'optinotify_fcm_oauth_token' ) );
	}
}
