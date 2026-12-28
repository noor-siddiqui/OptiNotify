<?php
/**
 * Site environment health checks and cache exclusion snippet helpers.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs environment diagnostics for OptiNotify and provides copyable cache rules.
 */
final class Diagnostics {

	/**
	 * Root Service Worker paths commonly left behind by other push plugins.
	 *
	 * @var array<int, string>
	 */
	private const SW_CONFLICT_PATHS = array(
		'/sw.js',
		'/firebase-messaging-sw.js',
		'/OneSignalSDKWorker.js',
	);

	/**
	 * HTTP loopback probe timeout in seconds.
	 */
	private const PROBE_TIMEOUT = 5;

	/**
	 * Run all environment health checks.
	 *
	 * @return array<string, array{label: string, status: string, message: string, details: string}>
	 */
	public static function run_checks(): array {
		return array(
			'https'            => self::check_https(),
			'sw_conflict'      => self::check_sw_conflicts(),
			'firebase_oauth'   => self::check_firebase_oauth(),
			'action_scheduler' => self::check_action_scheduler(),
			'rest_api'         => self::check_rest_api(),
			'cloudflare'       => self::check_cloudflare(),
		);
	}

	/**
	 * Return copyable cache exclusion snippets for LiteSpeed Cache and Cloudflare Pro.
	 *
	 * @return array{litespeed: string, cloudflare: string}
	 */
	public static function get_cache_rules(): array {
		$sw_path       = self::resolve_endpoint_path( SW_Router::get_sw_url(), '/optinotify-sw.js' );
		$manifest_path = self::resolve_endpoint_path( SW_Router::get_manifest_url(), '/optinotify-manifest.json' );

		$litespeed_uris = array(
			'/optinotify-sw.js',
			'/optinotify-manifest.json',
			'/wp-json/optinotify/',
		);
		if ( ! in_array( $sw_path, $litespeed_uris, true ) && str_starts_with( $sw_path, '/' ) ) {
			$litespeed_uris[] = $sw_path;
		}
		if ( ! in_array( $manifest_path, $litespeed_uris, true ) && str_starts_with( $manifest_path, '/' ) ) {
			$litespeed_uris[] = $manifest_path;
		}

		$litespeed_rule = implode(
			"\n",
			array(
				'# LiteSpeed Cache -> Cache -> Excludes -> Do Not Cache URIs',
				implode( "\n", $litespeed_uris ),
				'',
				'# LiteSpeed Cache -> Page Optimization -> Tuning -> JS Excludes',
				'/optinotify-sw.js',
				'/optinotify-manifest.json',
				'optinotify-frontend.js',
			)
		);

		$cf_clauses = array(
			'(http.request.uri.path eq "/optinotify-sw.js")',
			'(http.request.uri.path eq "/optinotify-manifest.json")',
			'(starts_with(http.request.uri.path, "/wp-json/optinotify/"))',
		);
		if ( '/optinotify-sw.js' !== $sw_path && str_starts_with( $sw_path, '/' ) ) {
			$cf_clauses[] = '(http.request.uri.path eq "' . $sw_path . '")';
		}
		if ( '/optinotify-manifest.json' !== $manifest_path && str_starts_with( $manifest_path, '/' ) ) {
			$cf_clauses[] = '(http.request.uri.path eq "' . $manifest_path . '")';
		}

		$cloudflare_rule = implode(
			"\n",
			array(
				'# Cloudflare -> Caching -> Cache Rules (Action: Bypass cache)',
				implode( ' or ', $cf_clauses ),
			)
		);

		return array(
			'litespeed'  => $litespeed_rule,
			'cloudflare' => $cloudflare_rule,
		);
	}

	/**
	 * Check whether the site is served over HTTPS.
	 *
	 * @return array{label: string, status: string, message: string, details: string}
	 */
	private static function check_https(): array {
		$home        = home_url( '/' );
		$home_scheme = wp_parse_url( $home, PHP_URL_SCHEME );
		$is_https    = is_ssl();
		$home_https  = is_string( $home_scheme ) && 'https' === strtolower( $home_scheme );

		if ( $is_https && $home_https ) {
			return array(
				'label'   => __( 'HTTPS / SSL', 'optinotify' ),
				'status'  => 'pass',
				'message' => __( 'Site is served over HTTPS.', 'optinotify' ),
				'details' => sprintf(
					/* translators: %s: Site home URL */
					__( 'Home URL: %s', 'optinotify' ),
					$home
				),
			);
		}

		if ( $is_https || $home_https ) {
			return array(
				'label'   => __( 'HTTPS / SSL', 'optinotify' ),
				'status'  => 'warn',
				'message' => __( 'HTTPS scheme mismatch detected between request and Home URL.', 'optinotify' ),
				'details' => sprintf(
					/* translators: %s: Site home URL */
					__( 'Home URL (%s) and current admin request SSL state do not match. Verify reverse-proxy HTTPS headers.', 'optinotify' ),
					$home
				),
			);
		}

		return array(
			'label'   => __( 'HTTPS / SSL', 'optinotify' ),
			'status'  => 'fail',
			'message' => __( 'HTTPS is not active. Web Push requires an HTTPS origin.', 'optinotify' ),
			'details' => sprintf(
				/* translators: %s: Site home URL */
				__( 'Current Home URL: %s. Browsers block Service Workers and Push APIs on non-HTTPS origins.', 'optinotify' ),
				$home
			),
		);
	}

	/**
	 * Probe common root Service Worker paths for conflicting files or routes.
	 *
	 * @return array{label: string, status: string, message: string, details: string}
	 */
	private static function check_sw_conflicts(): array {
		$conflicts       = array();
		$http_successes  = 0;
		$last_http_error = '';

		foreach ( self::SW_CONFLICT_PATHS as $path ) {
			$local_file = ABSPATH . ltrim( $path, '/' );
			$found      = is_file( $local_file );

			if ( ! $found ) {
				$response = wp_remote_get(
					home_url( $path ),
					array(
						'timeout'     => self::PROBE_TIMEOUT,
						'redirection' => 2,
					)
				);

				if ( is_wp_error( $response ) ) {
					$last_http_error = $response->get_error_message();
				} else {
					++$http_successes;
					$code = (int) wp_remote_retrieve_response_code( $response );
					$body = ltrim( wp_remote_retrieve_body( $response ) );

					if ( $code >= 200 && $code < 300 && ! self::looks_like_html( $body ) ) {
						$found = true;
					}
				}
			}

			if ( $found ) {
				$conflicts[] = $path;
			}
		}

		$sw_url = SW_Router::get_sw_url();

		if ( ! empty( $conflicts ) ) {
			return array(
				'label'   => __( 'Root Service Worker Conflicts', 'optinotify' ),
				'status'  => 'warn',
				'message' => __( 'Conflicting root Service Worker file or route detected.', 'optinotify' ),
				'details' => sprintf(
					/* translators: 1: Comma-separated paths, 2: OptiNotify SW URL */
					__( 'Detected: %1$s. OptiNotify uses an isolated Service Worker at %2$s, but leftover workers at the root can intercept notifications if still registered by browsers.', 'optinotify' ),
					implode( ', ', $conflicts ),
					$sw_url
				),
			);
		}

		if ( 0 === $http_successes && '' !== $last_http_error ) {
			return array(
				'label'   => __( 'Root Service Worker Conflicts', 'optinotify' ),
				'status'  => 'warn',
				'message' => __( 'Could not probe root Service Worker paths via loopback HTTP.', 'optinotify' ),
				'details' => sprintf(
					/* translators: 1: Error message, 2: OptiNotify SW URL */
					__( 'Probe error: %1$s. OptiNotify Service Worker URL: %2$s', 'optinotify' ),
					$last_http_error,
					$sw_url
				),
			);
		}

		return array(
			'label'   => __( 'Root Service Worker Conflicts', 'optinotify' ),
			'status'  => 'pass',
			'message' => __( 'No conflicting root Service Workers detected.', 'optinotify' ),
			'details' => sprintf(
				/* translators: 1: OptiNotify SW URL, 2: Service Worker scope */
				__( 'OptiNotify Service Worker: %1$s (Scope: %2$s)', 'optinotify' ),
				$sw_url,
				SW_Router::get_sw_scope()
			),
		);
	}

	/**
	 * Test live Firebase OAuth 2.0 token minting without exposing secrets.
	 *
	 * @return array{label: string, status: string, message: string, details: string}
	 */
	private static function check_firebase_oauth(): array {
		$source  = Crypto::get_credential_source();
		$account = Crypto::get_service_account();

		if ( is_wp_error( $account ) ) {
			return array(
				'label'   => __( 'Firebase OAuth 2.0 Credentials', 'optinotify' ),
				'status'  => 'fail',
				'message' => __( 'Firebase service account credentials are not configured or invalid.', 'optinotify' ),
				'details' => sprintf(
					/* translators: 1: Error message, 2: Credential source */
					__( '%1$s (Source: %2$s)', 'optinotify' ),
					$account->get_error_message(),
					$source
				),
			);
		}

		$token = FCM_V1::get_access_token( true );
		if ( is_wp_error( $token ) ) {
			return array(
				'label'   => __( 'Firebase OAuth 2.0 Credentials', 'optinotify' ),
				'status'  => 'fail',
				'message' => __( 'Live Firebase OAuth 2.0 token exchange failed.', 'optinotify' ),
				'details' => sprintf(
					/* translators: 1: Error message, 2: Credential source */
					__( '%1$s (Source: %2$s)', 'optinotify' ),
					$token->get_error_message(),
					$source
				),
			);
		}

		if ( '' === trim( $token ) ) {
			return array(
				'label'   => __( 'Firebase OAuth 2.0 Credentials', 'optinotify' ),
				'status'  => 'fail',
				'message' => __( 'Firebase OAuth 2.0 token endpoint returned an empty token.', 'optinotify' ),
				'details' => sprintf(
					/* translators: %s: Credential source */
					__( 'Credential source: %s', 'optinotify' ),
					$source
				),
			);
		}

		$project_id = isset( $account['project_id'] ) && is_string( $account['project_id'] )
			? sanitize_text_field( $account['project_id'] )
			: '';

		return array(
			'label'   => __( 'Firebase OAuth 2.0 Credentials', 'optinotify' ),
			'status'  => 'pass',
			'message' => __( 'Live Firebase OAuth 2.0 token minted successfully.', 'optinotify' ),
			'details' => sprintf(
				/* translators: 1: Firebase project ID, 2: Credential source */
				__( 'Project ID: %1$s | Credential source: %2$s', 'optinotify' ),
				'' !== $project_id ? $project_id : __( 'unknown', 'optinotify' ),
				$source
			),
		);
	}

	/**
	 * Check Action Scheduler availability and failed OptiNotify action count.
	 *
	 * @return array{label: string, status: string, message: string, details: string}
	 */
	private static function check_action_scheduler(): array {
		$available = function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_schedule_single_action' );
		if ( ! $available ) {
			return array(
				'label'   => __( 'Action Scheduler Queue', 'optinotify' ),
				'status'  => 'fail',
				'message' => __( 'Action Scheduler functions are unavailable.', 'optinotify' ),
				'details' => __( 'Campaign background dispatch falls back to WP-Cron, which may delay high-volume sends.', 'optinotify' ),
			);
		}

		$failed_count = 0;
		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			$can_query = ! class_exists( 'ActionScheduler' ) || \ActionScheduler::is_initialized( __METHOD__ );
			if ( $can_query ) {
				$failed_status = class_exists( 'ActionScheduler_Store' )
					? \ActionScheduler_Store::STATUS_FAILED
					: 'failed';

				$failed_ids = as_get_scheduled_actions(
					array(
						'group'    => 'optinotify',
						'status'   => $failed_status,
						'per_page' => 100,
					),
					'ids'
				);

				if ( is_array( $failed_ids ) ) {
					$failed_count = count( $failed_ids );
				}
			}
		}

		if ( $failed_count > 0 ) {
			return array(
				'label'   => __( 'Action Scheduler Queue', 'optinotify' ),
				'status'  => 'warn',
				'message' => sprintf(
					/* translators: %d: Number of failed scheduled actions */
					__( 'Action Scheduler is active, with %d failed OptiNotify action(s).', 'optinotify' ),
					$failed_count
				),
				'details' => __( 'Inspect Tools -> Scheduled Actions (group: optinotify) to review failed background jobs.', 'optinotify' ),
			);
		}

		return array(
			'label'   => __( 'Action Scheduler Queue', 'optinotify' ),
			'status'  => 'pass',
			'message' => __( 'Action Scheduler is available with 0 failed OptiNotify actions.', 'optinotify' ),
			'details' => __( 'Background batch dispatching and retry jobs are ready.', 'optinotify' ),
		);
	}

	/**
	 * Probe the OptiNotify REST API namespace for reachability.
	 *
	 * @return array{label: string, status: string, message: string, details: string}
	 */
	private static function check_rest_api(): array {
		$endpoint = rest_url( 'optinotify/v1' );
		$response = wp_remote_get(
			$endpoint,
			array(
				'timeout' => self::PROBE_TIMEOUT,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'label'   => __( 'REST API Reachability', 'optinotify' ),
				'status'  => 'fail',
				'message' => __( 'Unable to reach the OptiNotify REST API endpoint.', 'optinotify' ),
				'details' => sprintf(
					/* translators: 1: REST endpoint URL, 2: Error message */
					__( 'URL: %1$s | Error: %2$s', 'optinotify' ),
					$endpoint,
					$response->get_error_message()
				),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'label'   => __( 'REST API Reachability', 'optinotify' ),
				'status'  => 'pass',
				'message' => __( 'OptiNotify REST API namespace is reachable.', 'optinotify' ),
				'details' => sprintf(
					/* translators: 1: REST endpoint URL, 2: HTTP status code */
					__( 'URL: %1$s (HTTP %2$d)', 'optinotify' ),
					$endpoint,
					$code
				),
			);
		}

		if ( 401 === $code || 403 === $code ) {
			return array(
				'label'   => __( 'REST API Reachability', 'optinotify' ),
				'status'  => 'warn',
				'message' => sprintf(
					/* translators: %d: HTTP status code */
					__( 'REST API returned HTTP %d. A security plugin or firewall may be blocking public routes.', 'optinotify' ),
					$code
				),
				'details' => sprintf(
					/* translators: %s: REST endpoint URL */
					__( 'Ensure /wp-json/optinotify/v1/* is permitted for browser subscription and click tracking (%s).', 'optinotify' ),
					$endpoint
				),
			);
		}

		return array(
			'label'   => __( 'REST API Reachability', 'optinotify' ),
			'status'  => 'fail',
			'message' => sprintf(
				/* translators: %d: HTTP status code */
				__( 'OptiNotify REST API probe returned unexpected HTTP %d.', 'optinotify' ),
				$code
			),
			'details' => sprintf(
				/* translators: %s: REST endpoint URL */
				__( 'URL: %s. Re-save WordPress Permalinks if pretty REST routes return 404.', 'optinotify' ),
				$endpoint
			),
		);
	}

	/**
	 * Detect Cloudflare proxy headers and provide cache-bypass guidance.
	 *
	 * @return array{label: string, status: string, message: string, details: string}
	 */
	private static function check_cloudflare(): array {
		$cf_ray = '';
		if ( isset( $_SERVER['HTTP_CF_RAY'] ) && is_string( $_SERVER['HTTP_CF_RAY'] ) ) {
			$cf_ray = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_RAY'] ) );
		}

		if ( '' !== $cf_ray ) {
			return array(
				'label'   => __( 'Cloudflare Proxy Detection', 'optinotify' ),
				'status'  => 'warn',
				'message' => __( 'Cloudflare proxy detected via HTTP_CF_RAY header.', 'optinotify' ),
				'details' => __( 'Apply the Cloudflare Pro Cache Rule below to bypass caching for /optinotify-sw.js, /optinotify-manifest.json, and /wp-json/optinotify/*.', 'optinotify' ),
			);
		}

		$settings          = get_option( 'optinotify_settings', array() );
		$behind_cloudflare = is_array( $settings ) && ! empty( $settings['behind_cloudflare'] );

		if ( $behind_cloudflare ) {
			return array(
				'label'   => __( 'Cloudflare Proxy Detection', 'optinotify' ),
				'status'  => 'pass',
				'message' => __( 'Behind Cloudflare setting is enabled (HTTP_CF_RAY not present on current request).', 'optinotify' ),
				'details' => __( 'Verify your Cloudflare Cache Rule bypasses /optinotify-sw.js and /optinotify-manifest.json.', 'optinotify' ),
			);
		}

		return array(
			'label'   => __( 'Cloudflare Proxy Detection', 'optinotify' ),
			'status'  => 'pass',
			'message' => __( 'Cloudflare proxy header (HTTP_CF_RAY) was not detected on this request.', 'optinotify' ),
			'details' => __( 'If you enable Cloudflare proxy in the future, configure the Cache Rule below.', 'optinotify' ),
		);
	}

	/**
	 * Determine whether an HTTP response body looks like an HTML document (soft 404).
	 *
	 * @param string $body Trimmed HTTP response body.
	 * @return bool
	 */
	private static function looks_like_html( string $body ): bool {
		if ( '' === $body ) {
			return false;
		}

		$prefix = strtolower( substr( $body, 0, 64 ) );
		return str_starts_with( $prefix, '<!doctype' ) || str_starts_with( $prefix, '<html' );
	}

	/**
	 * Extract the URL path from a full endpoint URL, falling back to a default path.
	 *
	 * @param string $url      Full endpoint URL.
	 * @param string $fallback Default path starting with `/`.
	 * @return string
	 */
	private static function resolve_endpoint_path( string $url, string $fallback ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( is_string( $path ) && '' !== $path && '/' !== $path ) {
			return $path;
		}

		return $fallback;
	}
}
