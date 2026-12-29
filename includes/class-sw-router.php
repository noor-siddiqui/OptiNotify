<?php
/**
 * Service Worker & Optional iOS PWA Manifest Router.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers isolated rewrite endpoints for `/optinotify-sw.js` and `/optinotify-manifest.json`.
 */
final class SW_Router {

	/**
	 * Query variable for the Service Worker endpoint.
	 */
	public const QUERY_VAR_SW = 'optinotify_sw';

	/**
	 * Query variable for the optional PWA manifest endpoint.
	 */
	public const QUERY_VAR_MANIFEST = 'optinotify_manifest';

	/**
	 * Register WordPress rewrite, query variable, and template redirect hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_rewrites' ) );
		add_filter( 'query_vars', array( __CLASS__, 'register_query_vars' ) );
		add_filter( 'redirect_canonical', array( __CLASS__, 'disable_canonical_redirect' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve_endpoint' ), 0 );
	}

	/**
	 * Register rewrite rules for the Service Worker and optional iOS PWA manifest.
	 *
	 * @return void
	 */
	public static function register_rewrites(): void {
		add_rewrite_rule( '^optinotify-sw\.js$', 'index.php?' . self::QUERY_VAR_SW . '=1', 'top' );
		add_rewrite_rule( '^optinotify-manifest\.json$', 'index.php?' . self::QUERY_VAR_MANIFEST . '=1', 'top' );
	}

	/**
	 * Register custom query variables used by rewrite rules and plain permalink fallbacks.
	 *
	 * @param array<int, string> $vars Existing public query variables.
	 * @return array<int, string>
	 */
	public static function register_query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR_SW;
		$vars[] = self::QUERY_VAR_MANIFEST;

		return $vars;
	}

	/**
	 * Resolve the public URL for the OptiNotify Service Worker.
	 *
	 * Respects subdirectory WordPress installs and falls back to `?optinotify_sw=1`
	 * when plain permalinks are active.
	 *
	 * @return string
	 */
	public static function get_sw_url(): string {
		return self::build_endpoint_url( '/optinotify-sw.js', self::QUERY_VAR_SW );
	}

	/**
	 * Return the plain-query Service Worker fallback URL (`/?optinotify_sw=1`).
	 *
	 * Useful when a web server (e.g. Nginx) intercepts `.js` requests as static 404s
	 * before they reach WordPress.
	 *
	 * @return string
	 */
	public static function get_sw_fallback_url(): string {
		return add_query_arg( self::QUERY_VAR_SW, '1', home_url( '/' ) );
	}

	/**
	 * Resolve the public URL for the optional OptiNotify PWA manifest.
	 *
	 * @return string
	 */
	public static function get_manifest_url(): string {
		return self::build_endpoint_url( '/optinotify-manifest.json', self::QUERY_VAR_MANIFEST );
	}

	/**
	 * Resolve the Service Worker scope path (matching the WordPress site root path).
	 *
	 * @return string
	 */
	public static function get_sw_scope(): string {
		$parsed_path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( ! is_string( $parsed_path ) || '' === $parsed_path ) {
			return '/';
		}

		return trailingslashit( '/' . ltrim( $parsed_path, '/' ) );
	}

	/**
	 * Prepend `self.OPTINOTIFY_CONFIG` containing only public Web App fields to compiled SW JS.
	 *
	 * @param string               $compiled_sw_js Compiled service worker bundle contents.
	 * @param array<string, mixed> $settings       Plugin settings array.
	 * @return string
	 */
	public static function build_sw_response_body( string $compiled_sw_js, array $settings ): string {
		$web_config = isset( $settings['firebase_web_config'] ) && is_array( $settings['firebase_web_config'] )
			? $settings['firebase_web_config']
			: array();

		$event_url = function_exists( 'rest_url' )
			? rest_url( 'optinotify/v1/event' )
			: home_url( '/wp-json/optinotify/v1/event' );

		$public_config = array(
			'apiKey'            => isset( $web_config['apiKey'] ) && is_string( $web_config['apiKey'] ) ? $web_config['apiKey'] : '',
			'projectId'         => isset( $web_config['projectId'] ) && is_string( $web_config['projectId'] ) ? $web_config['projectId'] : '',
			'messagingSenderId' => isset( $web_config['messagingSenderId'] ) && is_string( $web_config['messagingSenderId'] ) ? $web_config['messagingSenderId'] : '',
			'appId'             => isset( $web_config['appId'] ) && is_string( $web_config['appId'] ) ? $web_config['appId'] : '',
			'eventUrl'          => $event_url,
		);

		if ( isset( $settings['vapid_public_key'] ) && is_string( $settings['vapid_public_key'] ) && '' !== $settings['vapid_public_key'] ) {
			$public_config['vapidKey'] = $settings['vapid_public_key'];
		}

		if ( isset( $settings['notification_icon'] ) && is_string( $settings['notification_icon'] ) && '' !== $settings['notification_icon'] ) {
			$public_config['icon'] = $settings['notification_icon'];
		}

		if ( isset( $settings['notification_badge'] ) && is_string( $settings['notification_badge'] ) && '' !== $settings['notification_badge'] ) {
			$public_config['badge'] = $settings['notification_badge'];
		}

		$encoded_config = wp_json_encode( $public_config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG );
		if ( false === $encoded_config ) {
			$encoded_config = '{}';
		}

		return 'self.OPTINOTIFY_CONFIG = ' . $encoded_config . ";\n" . $compiled_sw_js;
	}

	/**
	 * Build the Web App Manifest payload used for iOS Safari 16.4+ PWA support.
	 *
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return array<string, mixed>
	 */
	public static function build_manifest_payload( array $settings ): array {
		$site_name  = trim( (string) get_bloginfo( 'name' ) );
		$name       = '' !== $site_name ? $site_name : 'OptiNotify';
		$short_name = function_exists( 'mb_substr' )
			? trim( mb_substr( $name, 0, 12 ) )
			: trim( substr( $name, 0, 12 ) );

		if ( '' === $short_name ) {
			$short_name = 'OptiNotify';
		}

		$scope = self::get_sw_scope();
		$icons = self::resolve_manifest_icons( $settings );

		return array(
			'name'       => $name,
			'short_name' => $short_name,
			'start_url'  => $scope,
			'scope'      => $scope,
			'display'    => 'standalone',
			'icons'      => $icons,
		);
	}

	/**
	 * Return HTTP response headers for the Service Worker endpoint.
	 *
	 * @return array<string, string>
	 */
	public static function get_sw_headers(): array {
		return array(
			'Content-Type'           => 'application/javascript; charset=utf-8',
			'Service-Worker-Allowed' => self::get_sw_scope(),
			'Cache-Control'          => 'no-store, no-cache, must-revalidate',
			'Pragma'                 => 'no-cache',
			'X-Content-Type-Options' => 'nosniff',
		);
	}

	/**
	 * Return HTTP response headers for the optional PWA manifest endpoint.
	 *
	 * @return array<string, string>
	 */
	public static function get_manifest_headers(): array {
		return array(
			'Content-Type'           => 'application/manifest+json; charset=utf-8',
			'Cache-Control'          => 'public, max-age=3600',
			'X-Content-Type-Options' => 'nosniff',
		);
	}

	/**
	 * Determine whether the optional PWA manifest endpoint is enabled in settings.
	 *
	 * Supports both `enable_manifest` and `serve_manifest` setting keys.
	 *
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return bool
	 */
	public static function is_manifest_enabled( array $settings ): bool {
		return ! empty( $settings['enable_manifest'] ) || ! empty( $settings['serve_manifest'] );
	}

	/**
	 * Disable canonical redirects on OptiNotify Service Worker and manifest endpoints.
	 *
	 * Prevents WordPress from issuing a 301 redirect (which browsers reject for Service Workers).
	 *
	 * @param string|false $redirect_url Canonical redirect URL, or false if already cancelled.
	 * @return string|false
	 */
	public static function disable_canonical_redirect( string|false $redirect_url ): string|false {
		if (
			self::matches_endpoint( self::QUERY_VAR_SW, '/optinotify-sw.js' )
			|| self::matches_endpoint( self::QUERY_VAR_MANIFEST, '/optinotify-manifest.json' )
		) {
			return false;
		}

		return $redirect_url;
	}

	/**
	 * Intercept `template_redirect` to serve `/optinotify-sw.js` or `/optinotify-manifest.json`.
	 *
	 * @return void
	 */
	public static function maybe_serve_endpoint(): void {
		if ( self::matches_endpoint( self::QUERY_VAR_SW, '/optinotify-sw.js' ) ) {
			self::serve_sw();
		}

		if ( self::matches_endpoint( self::QUERY_VAR_MANIFEST, '/optinotify-manifest.json' ) ) {
			self::serve_manifest();
		}
	}

	/**
	 * Determine whether the current request targets one of OptiNotify's virtual endpoints,
	 * even if rewrite rules have not been flushed yet.
	 *
	 * @param string $query_var   Custom query variable name.
	 * @param string $pretty_path Expected endpoint path relative to site root.
	 * @return bool
	 */
	private static function matches_endpoint( string $query_var, string $pretty_path ): bool {
		if ( '1' === (string) get_query_var( $query_var, '' ) ) {
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only public endpoint flag.
		if ( isset( $_GET[ $query_var ] ) && '1' === (string) wp_unslash( $_GET[ $query_var ] ) ) {
			return true;
		}

		if ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
			$req_path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
			if ( is_string( $req_path ) && '' !== $req_path ) {
				$normalized_req = '/' . ltrim( rtrim( $req_path, '/' ), '/' );
				$base_path      = rtrim( self::get_sw_scope(), '/' );
				$expected_path  = $base_path . '/' . ltrim( $pretty_path, '/' );

				if ( $normalized_req === $expected_path ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Serve the dynamic Service Worker bundle and terminate execution.
	 *
	 * @return void
	 */
	private static function serve_sw(): void {
		$sw_file = OPTINOTIFY_DIR . 'assets/sw/optinotify-sw.js';
		if ( ! file_exists( $sw_file ) || ! is_readable( $sw_file ) ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local compiled service worker asset.
		$compiled_sw_js = (string) file_get_contents( $sw_file );
		$settings       = self::get_settings();
		$body           = self::build_sw_response_body( $compiled_sw_js, $settings );

		self::send_headers( 200, self::get_sw_headers() );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Serving compiled JavaScript service worker bundle.
		echo $body;
		exit;
	}

	/**
	 * Serve the optional PWA manifest JSON when enabled, or 404 when disabled.
	 *
	 * @return void
	 */
	private static function serve_manifest(): void {
		$settings = self::get_settings();
		if ( ! self::is_manifest_enabled( $settings ) ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}

		$payload = self::build_manifest_payload( $settings );
		$json    = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			$json = '{}';
		}

		self::send_headers( 200, self::get_manifest_headers() );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Outputting JSON-encoded PWA manifest.
		echo $json;
		exit;
	}

	/**
	 * Build an endpoint URL respecting pretty permalinks and subdirectory installs.
	 *
	 * @param string $pretty_path Pretty URL path relative to site home (e.g. `/optinotify-sw.js`).
	 * @param string $query_var   Fallback query parameter name for plain permalinks.
	 * @return string
	 */
	private static function build_endpoint_url( string $pretty_path, string $query_var ): string {
		$permalink_structure = (string) get_option( 'permalink_structure', '' );
		if ( '' !== $permalink_structure ) {
			return home_url( $pretty_path );
		}

		return add_query_arg( $query_var, '1', home_url( '/' ) );
	}

	/**
	 * Resolve manifest icon entries from plugin settings or WordPress site icon.
	 *
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return array<int, array<string, string>>
	 */
	private static function resolve_manifest_icons( array $settings ): array {
		$icons     = array();
		$icon_url  = '';
		$from_site = false;

		if ( isset( $settings['notification_icon'] ) && is_string( $settings['notification_icon'] ) ) {
			$icon_url = trim( $settings['notification_icon'] );
		}

		if ( '' === $icon_url && function_exists( 'get_site_icon_url' ) ) {
			$icon_url  = trim( (string) get_site_icon_url( 192 ) );
			$from_site = '' !== $icon_url;
		}

		if ( '' !== $icon_url ) {
			$icons[] = array(
				'src'   => $icon_url,
				'sizes' => '192x192',
				'type'  => self::detect_image_mime_type( $icon_url ),
			);
		}

		if ( $from_site && function_exists( 'get_site_icon_url' ) ) {
			$icon_512 = trim( (string) get_site_icon_url( 512 ) );
			if ( '' !== $icon_512 && $icon_512 !== $icon_url ) {
				$icons[] = array(
					'src'   => $icon_512,
					'sizes' => '512x512',
					'type'  => self::detect_image_mime_type( $icon_512 ),
				);
			}
		}

		return $icons;
	}

	/**
	 * Infer an image MIME type from a URL path extension.
	 *
	 * @param string $url Image URL.
	 * @return string
	 */
	private static function detect_image_mime_type( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$ext  = is_string( $path ) ? strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ) : '';

		$map = array(
			'png'  => 'image/png',
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'webp' => 'image/webp',
			'svg'  => 'image/svg+xml',
			'ico'  => 'image/x-icon',
		);

		return $map[ $ext ] ?? 'image/png';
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
	 * Emit HTTP status and headers when headers have not yet been sent.
	 *
	 * @param int                   $status_code HTTP status code.
	 * @param array<string, string> $headers     Header name => value pairs.
	 * @return void
	 */
	private static function send_headers( int $status_code, array $headers ): void {
		status_header( $status_code );

		if ( headers_sent() ) {
			return;
		}

		foreach ( $headers as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}
}
