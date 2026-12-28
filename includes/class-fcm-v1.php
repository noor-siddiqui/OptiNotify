<?php
/**
 * FCM HTTP v1 OAuth 2.0 authentication and concurrent batch transport.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles RS256 JWT minting, OAuth 2.0 token caching, payload building,
 * response classification, and concurrent FCM HTTP v1 delivery.
 */
final class FCM_V1 {

	/**
	 * Transient key caching the OAuth 2.0 bearer access token.
	 */
	private const TOKEN_TRANSIENT = 'optinotify_fcm_oauth_token';

	/**
	 * Access token cache lifetime in seconds (50 minutes).
	 */
	private const TOKEN_TTL = 3000;

	/**
	 * Default Google OAuth 2.0 token endpoint URI.
	 */
	private const DEFAULT_TOKEN_URI = 'https://oauth2.googleapis.com/token';

	/**
	 * OAuth 2.0 scope required for Firebase Cloud Messaging HTTP v1.
	 */
	private const MESSAGING_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

	/**
	 * OAuth 2.0 JWT bearer grant type.
	 */
	private const JWT_GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

	/**
	 * FCM HTTP v1 send endpoint template.
	 */
	private const FCM_ENDPOINT_TEMPLATE = 'https://fcm.googleapis.com/v1/projects/%s/messages:send';

	/**
	 * Default per-request HTTP timeout in seconds.
	 */
	private const DEFAULT_TIMEOUT = 15;

	/**
	 * Optional injectable HTTP runner for deterministic unit tests.
	 *
	 * Expected signature:
	 * fn( string $url, array $headers, string $body ): array{http_code: int, body: string}
	 *
	 * @var callable|null
	 */
	private static $http_runner = null;

	/**
	 * Override the FCM message HTTP runner for testing. Pass null to restore default transport.
	 *
	 * @param callable|null $runner Transport callback or null.
	 * @return void
	 */
	public static function set_http_runner( ?callable $runner ): void {
		self::$http_runner = $runner;
	}

	/**
	 * Retrieve a cached or freshly minted OAuth 2.0 bearer token for FCM HTTP v1.
	 *
	 * @param bool $force_refresh Bypass the transient cache and mint a new token.
	 * @return string|\WP_Error Bearer access token string on success, or WP_Error on failure.
	 */
	public static function get_access_token( bool $force_refresh = false ): string|\WP_Error {
		if ( ! $force_refresh ) {
			$cached = get_transient( self::TOKEN_TRANSIENT );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		$account = Crypto::get_service_account();
		if ( is_wp_error( $account ) ) {
			return $account;
		}

		$client_email = (string) $account['client_email'];
		$private_key  = (string) $account['private_key'];
		$token_uri    = ! empty( $account['token_uri'] ) && is_string( $account['token_uri'] )
			? trim( $account['token_uri'] )
			: self::DEFAULT_TOKEN_URI;

		if ( ! str_starts_with( $token_uri, 'https://' ) || false === filter_var( $token_uri, FILTER_VALIDATE_URL ) ) {
			return new \WP_Error(
				'optinotify_fcm_invalid_token_uri',
				__( 'The Firebase service account token_uri must be a valid HTTPS URL.', 'optinotify' )
			);
		}

		$jwt = self::create_signed_jwt( $client_email, $private_key, $token_uri );
		if ( is_wp_error( $jwt ) ) {
			return $jwt;
		}

		$response = wp_remote_post(
			$token_uri,
			array(
				'timeout' => self::DEFAULT_TIMEOUT,
				'headers' => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
				),
				'body'    => array(
					'grant_type' => self::JWT_GRANT_TYPE,
					'assertion'  => $jwt,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = (string) wp_remote_retrieve_body( $response );
		$decoded   = json_decode( $raw_body, true );

		if ( 200 !== $http_code || ! is_array( $decoded ) || empty( $decoded['access_token'] ) || ! is_string( $decoded['access_token'] ) ) {
			$error_detail = '';
			if ( is_array( $decoded ) && ! empty( $decoded['error'] ) && is_string( $decoded['error'] ) ) {
				$error_detail = $decoded['error'];
			}

			return new \WP_Error(
				'optinotify_fcm_oauth_failed',
				sprintf(
					/* translators: 1: HTTP status code, 2: optional OAuth error code. */
					__( 'Failed to exchange Firebase OAuth 2.0 token (HTTP %1$d)%2$s.', 'optinotify' ),
					$http_code,
					'' !== $error_detail ? ': ' . $error_detail : ''
				),
				array(
					'http_code' => $http_code,
					'error'     => $error_detail,
				)
			);
		}

		$access_token = $decoded['access_token'];
		set_transient( self::TOKEN_TRANSIENT, $access_token, self::TOKEN_TTL );

		return $access_token;
	}

	/**
	 * Delete the cached OAuth 2.0 access token transient.
	 *
	 * @return void
	 */
	public static function clear_token_cache(): void {
		delete_transient( self::TOKEN_TRANSIENT );
	}

	/**
	 * Build an FCM HTTP v1 message payload matching Design Spec Section 5.4.
	 *
	 * @param string               $token        Raw FCM device registration token.
	 * @param array<string, mixed> $message_data Message fields (title, body, image/image_url, target_url/url,
	 *                                           campaign_id, subscriber_id, event_sig, icon, badge,
	 *                                           requireInteraction/require_interaction, urgency, is_test).
	 * @return array<string, mixed> FCM HTTP v1 request payload array.
	 */
	public static function build_payload( string $token, array $message_data ): array {
		$title      = (string) ( $message_data['title'] ?? '' );
		$body       = (string) ( $message_data['body'] ?? '' );
		$image      = (string) ( $message_data['image'] ?? $message_data['image_url'] ?? '' );
		$target_url = (string) ( $message_data['target_url'] ?? $message_data['url'] ?? '' );
		$icon       = (string) ( $message_data['icon'] ?? '' );
		$badge      = (string) ( $message_data['badge'] ?? '' );
		$urgency    = (string) ( $message_data['urgency'] ?? 'high' );
		$is_test    = ! empty( $message_data['is_test'] );

		$require_interaction = (bool) ( $message_data['requireInteraction'] ?? $message_data['require_interaction'] ?? false );

		$notification = array(
			'title' => $title,
			'body'  => $body,
		);
		if ( '' !== $image ) {
			$notification['image'] = $image;
		}

		$data = array();

		if ( $is_test ) {
			$data['target_url'] = $target_url;
			$data['is_test']    = '1';
		} else {
			if ( isset( $message_data['campaign_id'] ) && '' !== (string) $message_data['campaign_id'] ) {
				$data['campaign_id'] = (string) $message_data['campaign_id'];
			}
			if ( isset( $message_data['subscriber_id'] ) && '' !== (string) $message_data['subscriber_id'] ) {
				$data['subscriber_id'] = (string) $message_data['subscriber_id'];
			}
			$data['target_url'] = $target_url;
			if ( isset( $message_data['event_sig'] ) && '' !== (string) $message_data['event_sig'] ) {
				$data['event_sig'] = (string) $message_data['event_sig'];
			}
		}

		$webpush_notification = array();
		if ( '' !== $icon ) {
			$webpush_notification['icon'] = $icon;
		}
		if ( '' !== $badge ) {
			$webpush_notification['badge'] = $badge;
		}
		$webpush_notification['requireInteraction'] = $require_interaction;

		$webpush = array(
			'headers'      => array(
				'Urgency' => $urgency,
			),
			'notification' => $webpush_notification,
		);
		if ( '' !== $target_url ) {
			$webpush['fcm_options'] = array(
				'link' => $target_url,
			);
		}

		return array(
			'message' => array(
				'token'        => $token,
				'notification' => $notification,
				'data'         => $data,
				'webpush'      => $webpush,
			),
		);
	}

	/**
	 * Classify an FCM HTTP v1 response code and JSON body.
	 *
	 * @param int    $http_code HTTP response status code (0 for transport errors).
	 * @param string $body      Raw HTTP response body.
	 * @return array{status: string, error_code: string} Classification result.
	 */
	public static function classify_response( int $http_code, string $body ): array {
		if ( $http_code >= 200 && $http_code < 300 ) {
			return array(
				'status'     => 'sent',
				'error_code' => '',
			);
		}

		if ( 0 === $http_code ) {
			return array(
				'status'     => 'retryable',
				'error_code' => 'NETWORK_ERROR',
			);
		}

		$error_code = self::extract_error_code( $body, $http_code );

		if ( 401 === $http_code || 'UNAUTHENTICATED' === $error_code ) {
			self::clear_token_cache();
		}

		if ( 'UNREGISTERED' === $error_code ) {
			return array(
				'status'     => 'stale',
				'error_code' => $error_code,
			);
		}

		if ( 400 === $http_code && 'INVALID_ARGUMENT' === $error_code ) {
			return array(
				'status'     => 'stale',
				'error_code' => $error_code,
			);
		}

		if ( 429 === $http_code || $http_code >= 500 ) {
			return array(
				'status'     => 'retryable',
				'error_code' => $error_code,
			);
		}

		return array(
			'status'     => 'failed',
			'error_code' => $error_code,
		);
	}

	/**
	 * Send a single FCM HTTP v1 notification.
	 *
	 * @param string               $token        Raw FCM device registration token.
	 * @param array<string, mixed> $message_data Message payload data.
	 * @return array{status: string, error_code: string, http_code: int} Classified delivery result.
	 */
	public static function send_single( string $token, array $message_data ): array {
		$results = self::send_batch(
			array(
				array(
					'subscriber_id' => 0,
					'token'         => $token,
					'message_data'  => $message_data,
				),
			),
			1
		);

		return $results[0];
	}

	/**
	 * Send a batch of FCM HTTP v1 notifications concurrently using curl_multi_* (with wp_remote_post fallback).
	 *
	 * @param array<int, array{subscriber_id: int, token: string, message_data: array<string, mixed>}> $items Batch items.
	 * @param int                                                                                      $concurrency Max parallel HTTP requests.
	 * @return array<int, array{status: string, error_code: string, http_code: int}> Results keyed by subscriber_id.
	 */
	public static function send_batch( array $items, int $concurrency = 20 ): array {
		if ( empty( $items ) ) {
			return array();
		}

		$concurrency = max( 1, $concurrency );
		$results     = array();

		foreach ( $items as $item ) {
			$subscriber_id             = (int) ( $item['subscriber_id'] ?? 0 );
			$results[ $subscriber_id ] = array(
				'status'     => 'failed',
				'error_code' => 'NOT_SENT',
				'http_code'  => 0,
			);
		}

		$account = Crypto::get_service_account();
		if ( is_wp_error( $account ) ) {
			return self::fill_batch_error( $results, $account->get_error_code() );
		}

		$access_token = self::get_access_token();
		if ( is_wp_error( $access_token ) ) {
			return self::fill_batch_error( $results, $access_token->get_error_code() );
		}

		$endpoint = sprintf( self::FCM_ENDPOINT_TEMPLATE, rawurlencode( (string) $account['project_id'] ) );
		$headers  = array(
			'Authorization' => 'Bearer ' . $access_token,
			'Content-Type'  => 'application/json; UTF-8',
		);

		$prepared = array();
		foreach ( $items as $item ) {
			$subscriber_id = (int) ( $item['subscriber_id'] ?? 0 );
			$payload       = self::build_payload( (string) ( $item['token'] ?? '' ), (array) ( $item['message_data'] ?? array() ) );
			$encoded       = wp_json_encode( $payload );

			if ( false === $encoded ) {
				$results[ $subscriber_id ] = array(
					'status'     => 'failed',
					'error_code' => 'JSON_ENCODE_FAILED',
					'http_code'  => 0,
				);
				continue;
			}

			$prepared[ $subscriber_id ] = $encoded;
		}

		if ( empty( $prepared ) ) {
			return $results;
		}

		if ( null !== self::$http_runner ) {
			$raw_responses = self::dispatch_with_runner( $endpoint, $headers, $prepared );
		} elseif ( function_exists( 'curl_multi_init' ) && function_exists( 'curl_init' ) ) {
			$raw_responses = self::dispatch_with_curl_multi( $endpoint, $headers, $prepared, $concurrency );
		} else {
			$raw_responses = self::dispatch_with_wp_remote_post( $endpoint, $headers, $prepared );
		}

		foreach ( $raw_responses as $subscriber_id => $response ) {
			$http_code                 = (int) ( $response['http_code'] ?? 0 );
			$body                      = (string) ( $response['body'] ?? '' );
			$classified                = self::classify_response( $http_code, $body );
			$classified['http_code']   = $http_code;
			$results[ $subscriber_id ] = $classified;
		}

		return $results;
	}

	/**
	 * Execute prepared HTTP requests via the injected test runner.
	 *
	 * @param string                $url      FCM endpoint URL.
	 * @param array<string, string> $headers  HTTP headers map.
	 * @param array<int, string>    $prepared JSON request bodies keyed by subscriber_id.
	 * @return array<int, array{http_code: int, body: string}> Raw responses keyed by subscriber_id.
	 */
	private static function dispatch_with_runner( string $url, array $headers, array $prepared ): array {
		$responses = array();

		foreach ( $prepared as $subscriber_id => $body ) {
			$res                         = call_user_func( self::$http_runner, $url, $headers, $body );
			$responses[ $subscriber_id ] = array(
				'http_code' => (int) ( $res['http_code'] ?? 0 ),
				'body'      => (string) ( $res['body'] ?? '' ),
			);
		}

		return $responses;
	}

	/**
	 * Execute prepared HTTP POST requests concurrently via curl_multi_* with a bounded window.
	 *
	 * @param string                $url         FCM endpoint URL.
	 * @param array<string, string> $headers     HTTP headers map.
	 * @param array<int, string>    $prepared    JSON request bodies keyed by subscriber_id.
	 * @param int                   $concurrency Maximum simultaneous connections.
	 * @return array<int, array{http_code: int, body: string}> Raw responses keyed by subscriber_id.
	 */
	private static function dispatch_with_curl_multi( string $url, array $headers, array $prepared, int $concurrency ): array {
		$responses    = array();
		$curl_headers = array();

		foreach ( $headers as $name => $value ) {
			$curl_headers[] = $name . ': ' . $value;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_init -- Concurrent batch delivery requires curl_multi_*; falls back to wp_remote_post() when unavailable.
		$mh = curl_multi_init();
		if ( false === $mh ) {
			return self::dispatch_with_wp_remote_post( $url, $headers, $prepared );
		}

		$pending_ids    = array_keys( $prepared );
		$active_handles = array();

		$add_next_handle = static function () use ( $mh, $url, $curl_headers, $prepared, &$pending_ids, &$active_handles, &$responses ): bool {
			if ( empty( $pending_ids ) ) {
				return false;
			}

			$subscriber_id = array_shift( $pending_ids );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- Part of bounded curl_multi_* batch dispatcher.
			$ch = curl_init( $url );
			if ( false === $ch ) {
				$responses[ $subscriber_id ] = array(
					'http_code' => 0,
					'body'      => '',
				);
				return false;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Part of bounded curl_multi_* batch dispatcher.
			curl_setopt_array(
				$ch,
				array(
					CURLOPT_POST           => true,
					CURLOPT_POSTFIELDS     => $prepared[ $subscriber_id ],
					CURLOPT_HTTPHEADER     => $curl_headers,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => self::DEFAULT_TIMEOUT,
					CURLOPT_CONNECTTIMEOUT => 5,
					CURLOPT_SSL_VERIFYPEER => true,
					CURLOPT_SSL_VERIFYHOST => 2,
				)
			);

			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_add_handle -- Part of bounded curl_multi_* batch dispatcher.
			curl_multi_add_handle( $mh, $ch );
			$active_handles[ spl_object_id( $ch ) ] = $subscriber_id;

			return true;
		};

		for ( $slot = 0; $slot < $concurrency && ! empty( $pending_ids ); ) {
			if ( $add_next_handle() ) {
				++$slot;
			}
		}

		$active = 0;
		do {
			do {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_exec -- Part of bounded curl_multi_* batch dispatcher.
				$mrc = curl_multi_exec( $mh, $active );
			} while ( CURLM_CALL_MULTI_PERFORM === $mrc );

			$added_handle = false;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_info_read -- Part of bounded curl_multi_* batch dispatcher.
			$info = curl_multi_info_read( $mh );
			while ( false !== $info ) {
				$handle        = $info['handle'];
				$handle_id     = spl_object_id( $handle );
				$subscriber_id = $active_handles[ $handle_id ] ?? null;

				if ( null !== $subscriber_id ) {
					if ( CURLE_OK !== $info['result'] ) {
						$responses[ $subscriber_id ] = array(
							'http_code' => 0,
							'body'      => '',
						);
					} else {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Reading HTTP status code for completed curl_multi handle.
						$http_code = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_getcontent -- Reading response body for completed curl_multi handle.
						$body = (string) curl_multi_getcontent( $handle );

						$responses[ $subscriber_id ] = array(
							'http_code' => $http_code,
							'body'      => $body,
						);
					}
					unset( $active_handles[ $handle_id ] );
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_remove_handle -- Releasing completed handle from curl_multi stack.
				curl_multi_remove_handle( $mh, $handle );
				unset( $handle );

				while ( ! empty( $pending_ids ) ) {
					if ( $add_next_handle() ) {
						$added_handle = true;
						break;
					}
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_info_read -- Part of bounded curl_multi_* batch dispatcher.
				$info = curl_multi_info_read( $mh );
			}

			if ( $added_handle ) {
				continue;
			}

			if ( $active > 0 || ! empty( $active_handles ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_select -- Waiting on active curl_multi handles without busy looping.
				if ( -1 === curl_multi_select( $mh, 0.2 ) ) {
					usleep( 10000 );
				}
			}
		} while ( $active > 0 || ! empty( $active_handles ) );

		// Handles are automatically closed when freed on PHP 8.0+ (curl_close/curl_multi_close deprecated in PHP 8.5).
		unset( $mh );

		return $responses;
	}

	/**
	 * Sequential HTTP POST fallback using WordPress HTTP API when curl_multi_* is unavailable.
	 *
	 * @param string                $url      FCM endpoint URL.
	 * @param array<string, string> $headers  HTTP headers map.
	 * @param array<int, string>    $prepared JSON request bodies keyed by subscriber_id.
	 * @return array<int, array{http_code: int, body: string}> Raw responses keyed by subscriber_id.
	 */
	private static function dispatch_with_wp_remote_post( string $url, array $headers, array $prepared ): array {
		$responses = array();

		foreach ( $prepared as $subscriber_id => $body ) {
			$response = wp_remote_post(
				$url,
				array(
					'timeout' => self::DEFAULT_TIMEOUT,
					'headers' => $headers,
					'body'    => $body,
				)
			);

			if ( is_wp_error( $response ) ) {
				$responses[ $subscriber_id ] = array(
					'http_code' => 0,
					'body'      => '',
				);
				continue;
			}

			$responses[ $subscriber_id ] = array(
				'http_code' => (int) wp_remote_retrieve_response_code( $response ),
				'body'      => (string) wp_remote_retrieve_body( $response ),
			);
		}

		return $responses;
	}

	/**
	 * Create and sign an RS256 OAuth 2.0 JWT assertion.
	 *
	 * @param string $client_email Service account client_email.
	 * @param string $private_key  PEM-encoded RSA private key.
	 * @param string $token_uri    OAuth 2.0 token endpoint URI.
	 * @return string|\WP_Error Signed compact JWT string, or WP_Error on signing failure.
	 */
	private static function create_signed_jwt( string $client_email, string $private_key, string $token_uri ): string|\WP_Error {
		$now    = time();
		$header = wp_json_encode(
			array(
				'alg' => 'RS256',
				'typ' => 'JWT',
			)
		);
		$claims = wp_json_encode(
			array(
				'iss'   => $client_email,
				'scope' => self::MESSAGING_SCOPE,
				'aud'   => $token_uri,
				'iat'   => $now,
				'exp'   => $now + 3600,
			)
		);

		if ( false === $header || false === $claims ) {
			return new \WP_Error(
				'optinotify_fcm_jwt_encode_failed',
				__( 'Failed to encode Firebase OAuth 2.0 JWT claims.', 'optinotify' )
			);
		}

		$key = openssl_pkey_get_private( $private_key );
		if ( false === $key ) {
			return new \WP_Error(
				'optinotify_fcm_invalid_private_key',
				__( 'The Firebase service account private key could not be loaded.', 'optinotify' )
			);
		}

		$signing_input = self::base64url_encode( $header ) . '.' . self::base64url_encode( $claims );
		$signature     = '';
		$signed        = openssl_sign( $signing_input, $signature, $key, OPENSSL_ALGO_SHA256 );

		if ( ! $signed ) {
			return new \WP_Error(
				'optinotify_fcm_jwt_sign_failed',
				__( 'Failed to sign Firebase OAuth 2.0 JWT assertion.', 'optinotify' )
			);
		}

		return $signing_input . '.' . self::base64url_encode( $signature );
	}

	/**
	 * Extract the most specific FCM error code from a JSON error response body.
	 *
	 * @param string $body      Raw HTTP response body.
	 * @param int    $http_code HTTP status code used as fallback.
	 * @return string Extracted error code string.
	 */
	private static function extract_error_code( string $body, int $http_code ): string {
		if ( '' !== $body ) {
			$decoded = json_decode( $body, true );
			if ( is_array( $decoded ) && isset( $decoded['error'] ) && is_array( $decoded['error'] ) ) {
				$error = $decoded['error'];

				if ( isset( $error['details'] ) && is_array( $error['details'] ) ) {
					$first_code = '';
					foreach ( $error['details'] as $detail ) {
						if ( ! is_array( $detail ) || empty( $detail['errorCode'] ) || ! is_string( $detail['errorCode'] ) ) {
							continue;
						}
						$type = isset( $detail['@type'] ) && is_string( $detail['@type'] ) ? $detail['@type'] : '';
						if ( str_ends_with( $type, 'FcmError' ) ) {
							return $detail['errorCode'];
						}
						if ( '' === $first_code ) {
							$first_code = $detail['errorCode'];
						}
					}
					if ( '' !== $first_code ) {
						return $first_code;
					}
				}

				if ( ! empty( $error['status'] ) && is_string( $error['status'] ) ) {
					return $error['status'];
				}
			}
		}

		return 'HTTP_' . $http_code;
	}

	/**
	 * Populate every result entry with a batch-level failure error code.
	 *
	 * @param array<int, array{status: string, error_code: string, http_code: int}> $results    Initialized results map.
	 * @param string                                                                $error_code Error code to assign.
	 * @return array<int, array{status: string, error_code: string, http_code: int}> Updated results map.
	 */
	private static function fill_batch_error( array $results, string $error_code ): array {
		foreach ( array_keys( $results ) as $subscriber_id ) {
			$results[ $subscriber_id ] = array(
				'status'     => 'failed',
				'error_code' => $error_code,
				'http_code'  => 0,
			);
		}

		return $results;
	}

	/**
	 * Encode binary or text data using RFC 7515 unpadded base64url encoding.
	 *
	 * @param string $data Raw input string.
	 * @return string Base64url-encoded string.
	 */
	private static function base64url_encode( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by RFC 7515 for JWT encoding.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
