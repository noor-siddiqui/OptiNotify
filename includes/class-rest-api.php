<?php
/**
 * Public & Admin REST API endpoints (`optinotify/v1`).
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and handles all `optinotify/v1` REST routes with rate limiting,
 * Origin validation, HMAC event verification, and cache-safe nonce refresh.
 */
final class REST_API {

	/**
	 * REST API namespace.
	 */
	public const REST_NAMESPACE = 'optinotify/v1';

	/**
	 * Object cache group used for rate-limit counters.
	 */
	private const RATE_LIMIT_GROUP = 'optinotify_rl';

	/**
	 * Rate-limit window length in seconds.
	 */
	private const RATE_LIMIT_TTL = 60;

	/**
	 * Attribution cookie name set on verified notification clicks.
	 */
	public const ATTR_COOKIE_NAME = 'optinotify_attr';

	/**
	 * Default attribution window in days when not configured in settings.
	 */
	private const DEFAULT_ATTRIBUTION_DAYS = 7;

	/**
	 * Maximum allowed device token length in bytes.
	 */
	private const MAX_TOKEN_LENGTH = 4096;

	/**
	 * Rate limits (requests per minute per client IP) by bucket.
	 */
	private const LIMIT_SUBSCRIBE   = 20;
	private const LIMIT_UNSUBSCRIBE = 30;
	private const LIMIT_PREFERENCES = 30;
	private const LIMIT_EVENT       = 60;
	private const LIMIT_RECENT      = 60;

	/**
	 * Optional injectable cookie writer for deterministic unit tests.
	 *
	 * Expected signature:
	 * fn( string $name, string $value, array $options ): void
	 *
	 * @var callable|null
	 */
	private static $cookie_writer = null;

	/**
	 * Override the cookie emission function for testing. Pass null to restore `setcookie()`.
	 *
	 * @param callable|null $writer Cookie writer callback or null.
	 * @return void
	 */
	public static function set_cookie_writer( ?callable $writer ): void {
		self::$cookie_writer = $writer;
	}

	/**
	 * Register WordPress REST API initialization and AJAX nonce-refresh hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_ajax_optinotify_refresh_nonce', array( __CLASS__, 'handle_ajax_refresh_nonce' ) );
		add_action( 'wp_ajax_nopriv_optinotify_refresh_nonce', array( __CLASS__, 'handle_ajax_refresh_nonce' ) );
	}

	/**
	 * Register all 7 routes under the `optinotify/v1` namespace.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/subscribe',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_subscribe' ),
				'permission_callback' => array( __CLASS__, 'check_subscribe_permission' ),
				'args'                => array(
					'token'    => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => array( __CLASS__, 'sanitize_token' ),
						'validate_callback' => array( __CLASS__, 'validate_token' ),
					),
					'platform' => array(
						'required'          => false,
						'default'           => 'desktop',
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => array( __CLASS__, 'validate_short_slug' ),
					),
					'browser'  => array(
						'required'          => false,
						'default'           => 'unknown',
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => array( __CLASS__, 'validate_short_slug' ),
					),
					'topics'   => array(
						'required'          => false,
						'default'           => array(),
						'type'              => 'array',
						'sanitize_callback' => array( __CLASS__, 'sanitize_topics' ),
						'validate_callback' => array( __CLASS__, 'validate_topics' ),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/unsubscribe',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_unsubscribe' ),
				'permission_callback' => array( __CLASS__, 'check_unsubscribe_permission' ),
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => array( __CLASS__, 'sanitize_token' ),
						'validate_callback' => array( __CLASS__, 'validate_token' ),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/preferences',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( __CLASS__, 'handle_preferences' ),
				'permission_callback' => array( __CLASS__, 'check_preferences_permission' ),
				'args'                => array(
					'token'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => array( __CLASS__, 'sanitize_token' ),
						'validate_callback' => array( __CLASS__, 'validate_token' ),
					),
					'topics' => array(
						'required'          => true,
						'type'              => 'array',
						'sanitize_callback' => array( __CLASS__, 'sanitize_topics' ),
						'validate_callback' => array( __CLASS__, 'validate_topics' ),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/event',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_event' ),
				'permission_callback' => array( __CLASS__, 'check_event_permission' ),
				'args'                => array(
					'campaign_id'   => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => array( __CLASS__, 'validate_positive_int' ),
					),
					'subscriber_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => array( __CLASS__, 'validate_positive_int' ),
					),
					'sig'           => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => array( __CLASS__, 'sanitize_signature' ),
						'validate_callback' => array( __CLASS__, 'validate_non_empty_string' ),
					),
					'event_type'    => array(
						'required'          => false,
						'default'           => 'clicked',
						'type'              => 'string',
						'enum'              => array( 'clicked' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => array( __CLASS__, 'validate_event_type' ),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_test' ),
				'permission_callback' => array( __CLASS__, 'check_test_permission' ),
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => array( __CLASS__, 'sanitize_token' ),
						'validate_callback' => array( __CLASS__, 'validate_token' ),
					),
					'title' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( __CLASS__, 'validate_title' ),
					),
					'body'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
						'validate_callback' => array( __CLASS__, 'validate_body' ),
					),
					'url'   => array(
						'required'          => false,
						'default'           => '',
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
						'validate_callback' => array( __CLASS__, 'validate_optional_url' ),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/recent',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_recent' ),
				'permission_callback' => array( __CLASS__, 'check_recent_permission' ),
				'args'                => array(
					'limit' => array(
						'required'          => false,
						'default'           => 10,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => array( __CLASS__, 'validate_recent_limit' ),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/session',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_session' ),
				'permission_callback' => array( __CLASS__, 'check_session_permission' ),
				'args'                => array(),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/my-token',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_my_token' ),
				'permission_callback' => array( __CLASS__, 'check_test_permission' ),
				'args'                => array(),
			)
		);
	}

	/**
	 * Resolve the client IP address safely without trusting spoofable Cloudflare headers by default.
	 *
	 * @param array<string, mixed> $server            Server environment array (typically `$_SERVER`).
	 * @param bool                 $behind_cloudflare Whether the site explicitly enabled `behind_cloudflare`.
	 * @return string Validated IP address string, or `'0.0.0.0'` if unavailable.
	 */
	public static function resolve_client_ip( array $server, bool $behind_cloudflare ): string {
		if ( $behind_cloudflare ) {
			$cf_ip = self::extract_server_header( $server, 'HTTP_CF_CONNECTING_IP' );
			if ( '' !== $cf_ip && false !== filter_var( $cf_ip, FILTER_VALIDATE_IP ) ) {
				return $cf_ip;
			}
		}

		$remote_addr = isset( $server['REMOTE_ADDR'] ) && is_string( $server['REMOTE_ADDR'] )
			? trim( $server['REMOTE_ADDR'] )
			: '';

		if ( '' !== $remote_addr && false !== filter_var( $remote_addr, FILTER_VALIDATE_IP ) ) {
			return $remote_addr;
		}

		return '0.0.0.0';
	}

	/**
	 * Enforce a per-IP, per-bucket fixed-window rate limit (60s window).
	 *
	 * Uses the persistent object cache (`wp_cache_get`/`wp_cache_set`, group `optinotify_rl`, TTL 60s)
	 * when an external object cache is active, falling back to WordPress transients otherwise.
	 *
	 * @param string $bucket        Logical endpoint bucket name (e.g. `subscribe`, `event`).
	 * @param string $ip            Client IP address string.
	 * @param int    $limit_per_min Maximum allowed requests per minute.
	 * @return bool True when the request is allowed, false when rate-limited.
	 */
	public static function check_rate_limit( string $bucket, string $ip, int $limit_per_min ): bool {
		if ( $limit_per_min <= 0 ) {
			return false;
		}

		$window = (int) floor( time() / self::RATE_LIMIT_TTL );
		$key    = 'optinotify_rl_' . substr( hash( 'sha256', $bucket . '|' . $ip ), 0, 24 ) . '_' . $window;

		$use_object_cache = function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();

		if ( $use_object_cache && function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_set' ) ) {
			$raw   = wp_cache_get( $key, self::RATE_LIMIT_GROUP );
			$count = false === $raw ? 0 : (int) $raw;

			if ( $count >= $limit_per_min ) {
				return false;
			}

			wp_cache_set( $key, $count + 1, self::RATE_LIMIT_GROUP, self::RATE_LIMIT_TTL );
			return true;
		}

		$raw   = get_transient( $key );
		$count = false === $raw ? 0 : (int) $raw;

		if ( $count >= $limit_per_min ) {
			return false;
		}

		set_transient( $key, $count + 1, self::RATE_LIMIT_TTL );
		return true;
	}

	/**
	 * Validate that the request Origin (or Referer fallback) matches the site's `home_url()` host.
	 *
	 * @param array<string, mixed> $server   Server environment array (typically `$_SERVER`).
	 * @param string               $home_url WordPress site home URL.
	 * @return bool True when same-origin or when neither Origin nor Referer is present; false otherwise.
	 */
	public static function is_valid_origin( array $server, string $home_url ): bool {
		$home_host = wp_parse_url( $home_url, PHP_URL_HOST );
		if ( ! is_string( $home_host ) || '' === $home_host ) {
			return false;
		}
		$home_host = strtolower( $home_host );

		$origin = self::extract_server_header( $server, 'HTTP_ORIGIN' );
		if ( '' !== $origin ) {
			if ( 'null' === strtolower( $origin ) ) {
				return false;
			}
			$origin_host = wp_parse_url( $origin, PHP_URL_HOST );
			return is_string( $origin_host ) && '' !== $origin_host && strtolower( $origin_host ) === $home_host;
		}

		$referer = self::extract_server_header( $server, 'HTTP_REFERER' );
		if ( '' !== $referer ) {
			$referer_host = wp_parse_url( $referer, PHP_URL_HOST );
			return is_string( $referer_host ) && '' !== $referer_host && strtolower( $referer_host ) === $home_host;
		}

		return true;
	}

	/**
	 * Permission callback for `POST /subscribe`.
	 *
	 * Requires same-origin host, valid `wp_rest` nonce, and rate limit (20/min).
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return bool|\WP_Error True if allowed, WP_Error (403/429) otherwise.
	 */
	public static function check_subscribe_permission( \WP_REST_Request $request ): bool|\WP_Error {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside is_valid_origin().
		if ( ! self::is_valid_origin( $_SERVER, home_url() ) ) {
			return self::origin_error();
		}

		if ( ! self::verify_rest_nonce( $request ) ) {
			return self::nonce_error();
		}

		if ( ! self::enforce_request_rate_limit( 'subscribe', self::LIMIT_SUBSCRIBE ) ) {
			return self::rate_limit_error();
		}

		return true;
	}

	/**
	 * Permission callback for `POST /unsubscribe`.
	 *
	 * @return bool|\WP_Error True if allowed, WP_Error (429) when rate-limited.
	 */
	public static function check_unsubscribe_permission(): bool|\WP_Error {
		if ( ! self::enforce_request_rate_limit( 'unsubscribe', self::LIMIT_UNSUBSCRIBE ) ) {
			return self::rate_limit_error();
		}

		return true;
	}

	/**
	 * Permission callback for `PATCH /preferences`.
	 *
	 * @return bool|\WP_Error True if allowed, WP_Error (429) when rate-limited.
	 */
	public static function check_preferences_permission(): bool|\WP_Error {
		if ( ! self::enforce_request_rate_limit( 'preferences', self::LIMIT_PREFERENCES ) ) {
			return self::rate_limit_error();
		}

		return true;
	}

	/**
	 * Permission callback for `POST /event`.
	 *
	 * @return bool|\WP_Error True if allowed, WP_Error (429) when rate-limited.
	 */
	public static function check_event_permission(): bool|\WP_Error {
		if ( ! self::enforce_request_rate_limit( 'event', self::LIMIT_EVENT ) ) {
			return self::rate_limit_error();
		}

		return true;
	}

	/**
	 * Permission callback for `POST /test`.
	 *
	 * Requires `manage_options` capability and a valid `wp_rest` nonce.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return bool|\WP_Error True if allowed, WP_Error (403) otherwise.
	 */
	public static function check_test_permission( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'optinotify_forbidden',
				__( 'You do not have permission to send test notifications.', 'optinotify' ),
				array( 'status' => 403 )
			);
		}

		if ( ! self::verify_rest_nonce( $request ) ) {
			return self::nonce_error();
		}

		return true;
	}

	/**
	 * Permission callback for `GET /recent`.
	 *
	 * @return bool|\WP_Error True if allowed, WP_Error (429) when rate-limited.
	 */
	public static function check_recent_permission(): bool|\WP_Error {
		if ( ! self::enforce_request_rate_limit( 'recent', self::LIMIT_RECENT ) ) {
			return self::rate_limit_error();
		}

		return true;
	}

	/**
	 * Permission callback for `GET /session`.
	 *
	 * @return bool|\WP_Error True if same-origin, WP_Error (403) otherwise.
	 */
	public static function check_session_permission(): bool|\WP_Error {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside is_valid_origin().
		if ( ! self::is_valid_origin( $_SERVER, home_url() ) ) {
			return self::origin_error();
		}

		return true;
	}

	/**
	 * Handle `POST /wp-json/optinotify/v1/subscribe`.
	 *
	 * Upserts a subscriber keyed by `token_hash`, encrypting the raw token at rest.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_subscribe( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$token = self::sanitize_token( (string) $request->get_param( 'token' ) );
		if ( '' === $token ) {
			return new \WP_Error(
				'optinotify_invalid_token',
				__( 'A valid registration token is required.', 'optinotify' ),
				array( 'status' => 400 )
			);
		}

		$platform = sanitize_key( (string) ( $request->get_param( 'platform' ) ?? 'desktop' ) );
		$platform = '' !== $platform ? substr( $platform, 0, 32 ) : 'desktop';

		$browser = sanitize_key( (string) ( $request->get_param( 'browser' ) ?? 'unknown' ) );
		$browser = '' !== $browser ? substr( $browser, 0, 32 ) : 'unknown';

		$raw_topics = $request->get_param( 'topics' );
		$topics     = self::sanitize_topics( is_array( $raw_topics ) ? $raw_topics : array() );

		$token_hash      = Crypto::hash_token( $token );
		$token_encrypted = Crypto::encrypt( $token );
		if ( is_wp_error( $token_encrypted ) ) {
			return new \WP_Error(
				'optinotify_encrypt_failed',
				__( 'Failed to securely store subscription token.', 'optinotify' ),
				array( 'status' => 500 )
			);
		}

		$topics_json = wp_json_encode( $topics );
		if ( false === $topics_json ) {
			$topics_json = '[]';
		}

		$table   = $wpdb->prefix . 'optinotify_subscribers';
		$now     = gmdate( 'Y-m-d H:i:s' );
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup by unique token hash.
		$existing_id = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT id FROM {$table} WHERE token_hash = %s LIMIT 1",
				$token_hash
			)
		);

		if ( null !== $existing_id ) {
			$subscriber_id = (int) $existing_id;
			$update_data   = array(
				'token_encrypted' => $token_encrypted,
				'platform'        => $platform,
				'browser'         => $browser,
				'topics'          => $topics_json,
				'status'          => 'active',
				'consent_at'      => $now,
				'last_seen_at'    => $now,
			);
			$update_format = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

			if ( $user_id > 0 ) {
				$update_data['user_id'] = $user_id;
				$update_format[]        = '%d';
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table upsert.
			$updated = $wpdb->update(
				$table,
				$update_data,
				array( 'id' => $subscriber_id ),
				$update_format,
				array( '%d' )
			);

			if ( false === $updated ) {
				return self::db_error( __( 'Failed to update subscriber record.', 'optinotify' ) );
			}

			return new \WP_REST_Response(
				array(
					'success'       => true,
					'subscriber_id' => $subscriber_id,
					'status'        => 'active',
				),
				200
			);
		}

		$insert_data   = array(
			'token_hash'      => $token_hash,
			'token_encrypted' => $token_encrypted,
			'platform'        => $platform,
			'browser'         => $browser,
			'topics'          => $topics_json,
			'status'          => 'active',
			'consent_at'      => $now,
			'last_seen_at'    => $now,
			'created_at'      => $now,
		);
		$insert_format = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		if ( $user_id > 0 ) {
			$insert_data['user_id'] = $user_id;
			$insert_format[]        = '%d';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table insert.
		$inserted = $wpdb->insert( $table, $insert_data, $insert_format );
		if ( false === $inserted ) {
			return self::db_error( __( 'Failed to save subscriber record.', 'optinotify' ) );
		}

		return new \WP_REST_Response(
			array(
				'success'       => true,
				'subscriber_id' => (int) $wpdb->insert_id,
				'status'        => 'active',
			),
			201
		);
	}

	/**
	 * Handle `POST /wp-json/optinotify/v1/unsubscribe`.
	 *
	 * Marks a subscriber matching `token_hash` as `unsubscribed` while retaining analytics history.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_unsubscribe( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$token = self::sanitize_token( (string) $request->get_param( 'token' ) );
		if ( '' === $token ) {
			return new \WP_Error(
				'optinotify_invalid_token',
				__( 'A valid registration token is required.', 'optinotify' ),
				array( 'status' => 400 )
			);
		}

		$token_hash = Crypto::hash_token( $token );
		$table      = $wpdb->prefix . 'optinotify_subscribers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ownership check by token hash on custom table.
		$subscriber_id = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT id FROM {$table} WHERE token_hash = %s LIMIT 1",
				$token_hash
			)
		);

		if ( null === $subscriber_id ) {
			return new \WP_Error(
				'optinotify_not_found',
				__( 'Subscriber not found.', 'optinotify' ),
				array( 'status' => 404 )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table update.
		$updated = $wpdb->update(
			$table,
			array(
				'status'       => 'unsubscribed',
				'last_seen_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => (int) $subscriber_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return self::db_error( __( 'Failed to update subscriber status.', 'optinotify' ) );
		}

		return new \WP_REST_Response(
			array(
				'success' => true,
				'status'  => 'unsubscribed',
			),
			200
		);
	}

	/**
	 * Handle `PATCH /wp-json/optinotify/v1/preferences`.
	 *
	 * Updates topic opt-ins for the subscriber identified by `token_hash`.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_preferences( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$token = self::sanitize_token( (string) $request->get_param( 'token' ) );
		if ( '' === $token ) {
			return new \WP_Error(
				'optinotify_invalid_token',
				__( 'A valid registration token is required.', 'optinotify' ),
				array( 'status' => 400 )
			);
		}

		$raw_topics = $request->get_param( 'topics' );
		if ( ! is_array( $raw_topics ) ) {
			return new \WP_Error(
				'optinotify_invalid_topics',
				__( 'Topics must be provided as an array.', 'optinotify' ),
				array( 'status' => 400 )
			);
		}

		$topics      = self::sanitize_topics( $raw_topics );
		$topics_json = wp_json_encode( $topics );
		if ( false === $topics_json ) {
			$topics_json = '[]';
		}

		$token_hash = Crypto::hash_token( $token );
		$table      = $wpdb->prefix . 'optinotify_subscribers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ownership check by token hash on custom table.
		$subscriber_id = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT id FROM {$table} WHERE token_hash = %s LIMIT 1",
				$token_hash
			)
		);

		if ( null === $subscriber_id ) {
			return new \WP_Error(
				'optinotify_not_found',
				__( 'Subscriber not found.', 'optinotify' ),
				array( 'status' => 404 )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table update.
		$updated = $wpdb->update(
			$table,
			array(
				'topics'       => $topics_json,
				'last_seen_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => (int) $subscriber_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return self::db_error( __( 'Failed to update subscriber preferences.', 'optinotify' ) );
		}

		return new \WP_REST_Response(
			array(
				'success' => true,
				'topics'  => $topics,
			),
			200
		);
	}

	/**
	 * Handle `POST /wp-json/optinotify/v1/event`.
	 *
	 * Verifies HMAC signature, logs the `clicked` event, increments campaign `total_clicked`,
	 * and sets the HttpOnly `optinotify_attr` attribution cookie.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_event( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$campaign_id   = absint( $request->get_param( 'campaign_id' ) );
		$subscriber_id = absint( $request->get_param( 'subscriber_id' ) );
		$sig           = self::sanitize_signature( (string) $request->get_param( 'sig' ) );
		$event_type    = sanitize_key( (string) ( $request->get_param( 'event_type' ) ?? 'clicked' ) );

		if ( $campaign_id <= 0 || $subscriber_id <= 0 || 'clicked' !== $event_type ) {
			return new \WP_Error(
				'optinotify_invalid_event',
				__( 'Invalid notification event parameters.', 'optinotify' ),
				array( 'status' => 400 )
			);
		}

		if ( ! Crypto::verify_event( $campaign_id, $subscriber_id, $sig ) ) {
			return new \WP_Error(
				'optinotify_invalid_signature',
				__( 'Invalid event signature.', 'optinotify' ),
				array( 'status' => 403 )
			);
		}

		$events_table    = $wpdb->prefix . 'optinotify_events';
		$campaigns_table = $wpdb->prefix . 'optinotify_campaigns';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin analytics event log.
		$inserted = $wpdb->insert(
			$events_table,
			array(
				'campaign_id'   => $campaign_id,
				'subscriber_id' => $subscriber_id,
				'event_type'    => 'clicked',
				'error_code'    => '',
				'revenue'       => 0.00,
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%s', '%s', '%f', '%s' )
		);

		if ( false === $inserted ) {
			return self::db_error( __( 'Failed to record notification event.', 'optinotify' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic counter increment on custom campaigns table.
		$updated = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"UPDATE {$campaigns_table} SET total_clicked = total_clicked + 1 WHERE id = %d",
				$campaign_id
			)
		);

		if ( false === $updated ) {
			return self::db_error( __( 'Failed to update campaign click count.', 'optinotify' ) );
		}

		$settings    = self::get_settings();
		$window_days = isset( $settings['attribution_window_days'] )
			? max( 1, (int) $settings['attribution_window_days'] )
			: self::DEFAULT_ATTRIBUTION_DAYS;

		$cookie_value   = $campaign_id . '.' . $subscriber_id . '.' . $sig;
		$cookie_options = array(
			'expires'  => time() + ( $window_days * DAY_IN_SECONDS ),
			'path'     => '/',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);

		self::send_cookie( self::ATTR_COOKIE_NAME, $cookie_value, $cookie_options );

		return new \WP_REST_Response(
			array(
				'success'    => true,
				'recorded'   => true,
				'event_type' => 'clicked',
			),
			200
		);
	}

	/**
	 * Handle `POST /wp-json/optinotify/v1/test`.
	 *
	 * Sends an immediate single test push with `is_test = '1'` via `FCM_V1::send_single()`.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_test( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$token = self::sanitize_token( (string) $request->get_param( 'token' ) );
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		$body  = sanitize_textarea_field( (string) $request->get_param( 'body' ) );
		$url   = esc_url_raw( (string) ( $request->get_param( 'url' ) ?? '' ) );

		$result = FCM_V1::send_single(
			$token,
			array(
				'title'      => $title,
				'body'       => $body,
				'target_url' => '' !== $url ? $url : home_url( '/' ),
				'is_test'    => '1',
			)
		);

		$sent = 'sent' === ( $result['status'] ?? '' );

		return new \WP_REST_Response(
			array(
				'success'    => $sent,
				'status'     => (string) ( $result['status'] ?? 'failed' ),
				'error_code' => (string) ( $result['error_code'] ?? '' ),
				'http_code'  => (int) ( $result['http_code'] ?? 0 ),
			),
			$sent ? 200 : 502
		);
	}

	/**
	 * Handle `GET /wp-json/optinotify/v1/recent`.
	 *
	 * Returns recent sent/completed campaigns for the `[optinotify_bell]` widget
	 * with `Cache-Control: public, max-age=60`.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public static function handle_recent( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$raw_limit = $request->get_param( 'limit' );
		$limit     = null === $raw_limit ? 10 : max( 1, min( 20, absint( $raw_limit ) ) );
		$table     = $wpdb->prefix . 'optinotify_campaigns';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached publicly at HTTP layer (max-age=60).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT id, title, body, image_url, target_url, created_at FROM {$table} WHERE status IN ('sent', 'completed') ORDER BY created_at DESC, id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$items[] = array(
					'id'         => (int) ( $row['id'] ?? 0 ),
					'title'      => (string) ( $row['title'] ?? '' ),
					'body'       => (string) ( $row['body'] ?? '' ),
					'image_url'  => (string) ( $row['image_url'] ?? '' ),
					'target_url' => (string) ( $row['target_url'] ?? '' ),
					'created_at' => (string) ( $row['created_at'] ?? '' ),
				);
			}
		}

		$response = new \WP_REST_Response( $items, 200 );
		$response->header( 'Cache-Control', 'public, max-age=60' );

		return $response;
	}

	/**
	 * Handle `GET /wp-json/optinotify/v1/session`.
	 *
	 * Issues a fresh `wp_rest` nonce with `Cache-Control: no-store` after validating Origin.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_session( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		unset( $request );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside is_valid_origin().
		if ( ! self::is_valid_origin( $_SERVER, home_url() ) ) {
			return self::origin_error();
		}

		$response = new \WP_REST_Response(
			array(
				'nonce' => wp_create_nonce( 'wp_rest' ),
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Handle `GET /wp-json/optinotify/v1/my-token` for admin test-send convenience.
	 *
	 * Returns the decrypted FCM token for the current admin user's most recently
	 * seen active subscription, or an empty string when none exists.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_my_token(): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return new \WP_REST_Response( array( 'token' => '' ), 200 );
		}

		$table = $wpdb->prefix . 'optinotify_subscribers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only lookup of own latest active subscriber token.
		$encrypted = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT token_encrypted FROM {$table} WHERE user_id = %d AND status = 'active' ORDER BY last_seen_at DESC, id DESC LIMIT 1",
				$user_id
			)
		);

		if ( ! is_string( $encrypted ) || '' === $encrypted ) {
			return new \WP_REST_Response( array( 'token' => '' ), 200 );
		}

		$decrypted = Crypto::decrypt( $encrypted );
		if ( is_wp_error( $decrypted ) ) {
			return new \WP_REST_Response( array( 'token' => '' ), 200 );
		}

		$response = new \WP_REST_Response( array( 'token' => $decrypted ), 200 );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Handle `admin-ajax.php?action=optinotify_refresh_nonce` for logged-in and guest visitors.
	 *
	 * Unlike REST routes, admin-ajax.php preserves cookie authentication without requiring
	 * a pre-existing `wp_rest` nonce, allowing page-cached HTML to refresh a valid user nonce.
	 *
	 * @return void
	 */
	public static function handle_ajax_refresh_nonce(): void {
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store' );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside is_valid_origin().
		if ( ! self::is_valid_origin( $_SERVER, home_url() ) ) {
			wp_send_json_error(
				array(
					'code'    => 'optinotify_invalid_origin',
					'message' => __( 'Request origin does not match site origin.', 'optinotify' ),
				),
				403
			);
			return;
		}

		wp_send_json_success(
			array(
				'nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * Sanitize a raw FCM registration token.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return string
	 */
	public static function sanitize_token( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		return trim( sanitize_text_field( $value ) );
	}

	/**
	 * Validate a non-empty, length-bounded FCM registration token.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_token( mixed $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$trimmed = trim( $value );
		return '' !== $trimmed && strlen( $trimmed ) <= self::MAX_TOKEN_LENGTH;
	}

	/**
	 * Validate a short slug parameter such as platform or browser.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_short_slug( mixed $value ): bool {
		return is_string( $value ) && strlen( $value ) <= 32;
	}

	/**
	 * Sanitize an array of topic slugs, filtering against configured topics when present.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return array<int, string>
	 */
	public static function sanitize_topics( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$settings = self::get_settings();
		$allowed  = array();
		if ( isset( $settings['topics'] ) && is_array( $settings['topics'] ) && ! empty( $settings['topics'] ) ) {
			$allowed = array_map( 'sanitize_key', array_keys( $settings['topics'] ) );
		}

		$sanitized = array();
		foreach ( $value as $topic ) {
			if ( ! is_string( $topic ) ) {
				continue;
			}
			$slug = sanitize_key( $topic );
			if ( '' === $slug ) {
				continue;
			}
			if ( ! empty( $allowed ) && ! in_array( $slug, $allowed, true ) ) {
				continue;
			}
			$sanitized[] = $slug;
		}

		return array_values( array_unique( $sanitized ) );
	}

	/**
	 * Validate that topics is an array of strings.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_topics( mixed $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}

		foreach ( $value as $topic ) {
			if ( ! is_string( $topic ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Validate a strictly positive integer parameter.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_positive_int( mixed $value ): bool {
		return is_numeric( $value ) && (int) $value > 0;
	}

	/**
	 * Sanitize an HMAC hexadecimal signature string.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return string
	 */
	public static function sanitize_signature( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		return strtolower( trim( preg_replace( '/[^a-fA-F0-9]/', '', $value ) ?? '' ) );
	}

	/**
	 * Validate a non-empty string parameter.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_non_empty_string( mixed $value ): bool {
		return is_string( $value ) && '' !== trim( $value );
	}

	/**
	 * Validate supported event types for `POST /event`.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_event_type( mixed $value ): bool {
		return is_string( $value ) && 'clicked' === sanitize_key( $value );
	}

	/**
	 * Validate notification title for `POST /test`.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_title( mixed $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$trimmed = trim( $value );
		return '' !== $trimmed && strlen( $trimmed ) <= 191;
	}

	/**
	 * Validate notification body for `POST /test`.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_body( mixed $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$trimmed = trim( $value );
		return '' !== $trimmed && strlen( $trimmed ) <= 1000;
	}

	/**
	 * Validate an optional HTTP/HTTPS target URL.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_optional_url( mixed $value ): bool {
		if ( '' === $value || null === $value ) {
			return true;
		}

		if ( ! is_string( $value ) || strlen( $value ) > 512 ) {
			return false;
		}

		$sanitized = esc_url_raw( $value, array( 'http', 'https' ) );
		return '' !== $sanitized
			&& 1 === preg_match( '/^https?:\/\//i', $sanitized )
			&& false !== filter_var( $sanitized, FILTER_VALIDATE_URL );
	}

	/**
	 * Validate the `limit` parameter for `GET /recent`.
	 *
	 * @param mixed $value Raw parameter value.
	 * @return bool
	 */
	public static function validate_recent_limit( mixed $value ): bool {
		if ( ! is_numeric( $value ) ) {
			return false;
		}

		$limit = (int) $value;
		return $limit >= 1 && $limit <= 20;
	}

	/**
	 * Verify the `wp_rest` nonce from `X-WP-Nonce` header or `_wpnonce` parameter.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return bool
	 */
	private static function verify_rest_nonce( \WP_REST_Request $request ): bool {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! is_string( $nonce ) || '' === $nonce ) {
			$param = $request->get_param( '_wpnonce' );
			$nonce = is_string( $param ) ? $param : '';
		}

		if ( '' === $nonce ) {
			return false;
		}

		return false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * Resolve client IP from settings + `$_SERVER` and apply a bucket rate limit.
	 *
	 * @param string $bucket        Rate-limit bucket name.
	 * @param int    $limit_per_min Maximum requests per minute.
	 * @return bool
	 */
	private static function enforce_request_rate_limit( string $bucket, int $limit_per_min ): bool {
		$settings          = self::get_settings();
		$behind_cloudflare = ! empty( $settings['behind_cloudflare'] );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated via FILTER_VALIDATE_IP in resolve_client_ip().
		$client_ip = self::resolve_client_ip( $_SERVER, $behind_cloudflare );

		return self::check_rate_limit( $bucket, $client_ip, $limit_per_min );
	}

	/**
	 * Extract an HTTP header value from a `$_SERVER`-like array using case-insensitive key lookup.
	 *
	 * @param array<string, mixed> $server     Server environment array.
	 * @param string               $header_key Uppercase server key (e.g. `HTTP_CF_CONNECTING_IP`).
	 * @return string Trimmed header value or empty string.
	 */
	private static function extract_server_header( array $server, string $header_key ): string {
		if ( isset( $server[ $header_key ] ) && is_string( $server[ $header_key ] ) ) {
			return trim( $server[ $header_key ] );
		}

		$target_lower = strtolower( $header_key );
		foreach ( $server as $key => $value ) {
			if ( is_string( $key ) && strtolower( $key ) === $target_lower && is_string( $value ) ) {
				return trim( $value );
			}
		}

		return '';
	}

	/**
	 * Emit an HTTP cookie via the injected test writer or PHP's `setcookie()`.
	 *
	 * @param string               $name    Cookie name.
	 * @param string               $value   Cookie value.
	 * @param array<string, mixed> $options Options array (`expires`, `path`, `secure`, `httponly`, `samesite`).
	 * @return void
	 */
	private static function send_cookie( string $name, string $value, array $options ): void {
		if ( null !== self::$cookie_writer ) {
			call_user_func( self::$cookie_writer, $name, $value, $options );
			return;
		}

		if ( headers_sent() ) {
			return;
		}

		setcookie( $name, $value, $options );
	}

	/**
	 * Retrieve plugin settings as an associative array.
	 *
	 * @return array<string, mixed>
	 */
	private static function get_settings(): array {
		$settings = get_option( 'optinotify_settings', array() );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Build a standard 403 invalid-origin error response.
	 *
	 * @return \WP_Error
	 */
	private static function origin_error(): \WP_Error {
		return new \WP_Error(
			'optinotify_invalid_origin',
			__( 'Request origin is not allowed.', 'optinotify' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Build a standard 403 invalid-nonce error response.
	 *
	 * @return \WP_Error
	 */
	private static function nonce_error(): \WP_Error {
		return new \WP_Error(
			'optinotify_invalid_nonce',
			__( 'Security nonce verification failed.', 'optinotify' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Build a standard 429 rate-limit exceeded error response.
	 *
	 * @return \WP_Error
	 */
	private static function rate_limit_error(): \WP_Error {
		return new \WP_Error(
			'optinotify_rate_limited',
			__( 'Too many requests. Please try again shortly.', 'optinotify' ),
			array( 'status' => 429 )
		);
	}

	/**
	 * Build a standard 500 database error response.
	 *
	 * @param string $message Error message.
	 * @return \WP_Error
	 */
	private static function db_error( string $message ): \WP_Error {
		return new \WP_Error(
			'optinotify_db_error',
			$message,
			array( 'status' => 500 )
		);
	}
}
