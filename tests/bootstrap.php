<?php
/**
 * PHPUnit bootstrap for OptiNotify unit tests.
 *
 * Provides lightweight WordPress constant and function stubs so unit tests run
 * without requiring a full WordPress test suite installation.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

if ( ! defined( 'OPTINOTIFY_VERSION' ) ) {
	define( 'OPTINOTIFY_VERSION', '1.0.0' );
}

if ( ! defined( 'OPTINOTIFY_FILE' ) ) {
	define( 'OPTINOTIFY_FILE', dirname( __DIR__ ) . '/optinotify.php' );
}

if ( ! defined( 'OPTINOTIFY_DIR' ) ) {
	define( 'OPTINOTIFY_DIR', dirname( __DIR__ ) . '/' );
}

if ( ! defined( 'OPTINOTIFY_URL' ) ) {
	define( 'OPTINOTIFY_URL', 'https://example.test/wp-content/plugins/optinotify/' );
}

if ( ! defined( 'OPTINOTIFY_DB_VERSION' ) ) {
	define( 'OPTINOTIFY_DB_VERSION', '1.0.0' );
}

if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'test-auth-key-0123456789abcdef0123456789abcdef' );
}

if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
	define( 'SECURE_AUTH_KEY', 'test-secure-auth-key-0123456789abcdef0123456789abcdef' );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	// Left undefined by default; individual tests define it when exercising uninstall.php.
}

$vendor_autoload = dirname( __DIR__ ) . '/vendor/autoload.php';
if ( file_exists( $vendor_autoload ) ) {
	require_once $vendor_autoload;
}

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'OptiNotify\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$parts    = explode( '\\', $relative );
		$class    = array_pop( $parts );
		$filename = 'class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';
		$base_dir = dirname( __DIR__ ) . '/';

		if ( ! empty( $parts ) ) {
			$subdir = strtolower( implode( '/', $parts ) );
			$path   = $base_dir . $subdir . '/' . $filename;
			if ( file_exists( $path ) ) {
				require_once $path;
			}
			return;
		}

		$directories = array( 'includes', 'admin', 'public' );
		foreach ( $directories as $dir ) {
			$path = $base_dir . $dir . '/' . $filename;
			if ( file_exists( $path ) ) {
				require_once $path;
				return;
			}
		}
	}
);

$GLOBALS['optinotify_test_options']             = array();
$GLOBALS['optinotify_test_option_autoloads']    = array();
$GLOBALS['optinotify_test_fail_update_options'] = array();
$GLOBALS['optinotify_test_transients']            = array();
$GLOBALS['optinotify_test_transient_expirations'] = array();
$GLOBALS['optinotify_test_http_handler']          = null;
$GLOBALS['optinotify_test_http_requests']         = array();
$GLOBALS['optinotify_test_hooks']           = array();
$GLOBALS['optinotify_test_as_actions']      = array();
$GLOBALS['optinotify_test_wp_cron']         = array();
$GLOBALS['optinotify_test_unscheduled']     = array();
$GLOBALS['optinotify_test_rewrite_flushed'] = false;
$GLOBALS['optinotify_test_dbdelta_queries'] = array();
$GLOBALS['optinotify_test_home_url']        = 'https://example.test';
$GLOBALS['optinotify_test_blogname']        = 'OptiNotify Test Site';
$GLOBALS['optinotify_test_site_icon_url']   = '';
$GLOBALS['optinotify_test_rewrite_rules']   = array();
$GLOBALS['optinotify_test_query_vars']      = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		/** @var string */
		private string $code;
		/** @var string */
		private string $message;
		/** @var mixed */
		private mixed $data;

		public function __construct( string $code = '', string $message = '', mixed $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

class OptiNotify_Test_WPDB {
	public string $prefix  = 'wp_';
	public string $options = 'wp_options';
	/** @var array<int, string> */
	public array $queries = array();

	public function get_charset_collate(): string {
		return 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
	}

	public function query( string $sql ): int|bool {
		$this->queries[] = $sql;
		if ( preg_match( "/DELETE FROM .* WHERE option_name LIKE '([^']+)'/", $sql, $matches ) ) {
			$like    = stripslashes( $matches[1] );
			$pattern = '/^' . preg_replace_callback(
				'/\\\\.|%|_|./s',
				static function ( array $tok ): string {
					$ch = $tok[0];
					if ( '%' === $ch ) {
						return '.*';
					}
					if ( '_' === $ch ) {
						return '.';
					}
					if ( 2 === strlen( $ch ) && '\\' === $ch[0] ) {
						return preg_quote( $ch[1], '/' );
					}
					return preg_quote( $ch, '/' );
				},
				$like
			) . '$/';
			foreach ( array_keys( $GLOBALS['optinotify_test_options'] ) as $key ) {
				if ( preg_match( $pattern, (string) $key ) ) {
					unset( $GLOBALS['optinotify_test_options'][ $key ] );
				}
			}
			foreach ( array_keys( $GLOBALS['optinotify_test_transients'] ) as $key ) {
				$option_key  = '_transient_' . $key;
				$timeout_key = '_transient_timeout_' . $key;
				if ( preg_match( $pattern, $option_key ) || preg_match( $pattern, $timeout_key ) ) {
					unset( $GLOBALS['optinotify_test_transients'][ $key ] );
				}
			}
		}
		return 1;
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%[sdf]/',
			static function ( array $matches ) use ( $args, &$index ): string {
				$value = $args[ $index++ ] ?? '';
				if ( '%d' === $matches[0] ) {
					return (string) (int) $value;
				}
				if ( '%f' === $matches[0] ) {
					return (string) (float) $value;
				}
				return "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}
}

$GLOBALS['wpdb'] = new OptiNotify_Test_WPDB();

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $option, mixed $default_value = false ): mixed {
		return array_key_exists( $option, $GLOBALS['optinotify_test_options'] )
			? $GLOBALS['optinotify_test_options'][ $option ]
			: $default_value;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $option, mixed $value, bool|string|null $autoload = null ): bool {
		if ( in_array( $option, $GLOBALS['optinotify_test_fail_update_options'] ?? array(), true ) ) {
			return false;
		}
		$GLOBALS['optinotify_test_options'][ $option ]          = $value;
		$GLOBALS['optinotify_test_option_autoloads'][ $option ] = $autoload;
		return true;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( string $option, mixed $value = '', string $deprecated = '', bool|string $autoload = 'yes' ): bool {
		if ( array_key_exists( $option, $GLOBALS['optinotify_test_options'] ) ) {
			return false;
		}
		$GLOBALS['optinotify_test_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $option ): bool {
		unset( $GLOBALS['optinotify_test_options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( string $transient ): mixed {
		return array_key_exists( $transient, $GLOBALS['optinotify_test_transients'] )
			? $GLOBALS['optinotify_test_transients'][ $transient ]
			: false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
		$GLOBALS['optinotify_test_transients'][ $transient ]            = $value;
		$GLOBALS['optinotify_test_transient_expirations'][ $transient ] = $expiration;
		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( string $transient ): bool {
		unset(
			$GLOBALS['optinotify_test_transients'][ $transient ],
			$GLOBALS['optinotify_test_transient_expirations'][ $transient ]
		);
		return true;
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( string $url, array $args = array() ): array|WP_Error {
		$GLOBALS['optinotify_test_http_requests'][] = array(
			'method' => 'POST',
			'url'    => $url,
			'args'   => $args,
		);

		$handler = $GLOBALS['optinotify_test_http_handler'] ?? null;
		if ( is_callable( $handler ) ) {
			return call_user_func( $handler, $url, $args );
		}

		return new WP_Error( 'http_request_failed', 'No test HTTP handler registered.' );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( array|WP_Error $response ): int|string {
		if ( is_wp_error( $response ) || ! isset( $response['response']['code'] ) ) {
			return '';
		}
		return (int) $response['response']['code'];
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( array|WP_Error $response ): string {
		if ( is_wp_error( $response ) || ! isset( $response['body'] ) ) {
			return '';
		}
		return (string) $response['body'];
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook_name, callable|array|string $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['optinotify_test_hooks']['action'][ $hook_name ][ $priority ][] = array(
			'callback'      => $callback,
			'accepted_args' => $accepted_args,
		);
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook_name, callable|array|string $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['optinotify_test_hooks']['filter'][ $hook_name ][ $priority ][] = array(
			'callback'      => $callback,
			'accepted_args' => $accepted_args,
		);
		return true;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $hook_name, mixed ...$args ): void {
		if ( empty( $GLOBALS['optinotify_test_hooks']['action'][ $hook_name ] ) ) {
			return;
		}
		ksort( $GLOBALS['optinotify_test_hooks']['action'][ $hook_name ] );
		foreach ( $GLOBALS['optinotify_test_hooks']['action'][ $hook_name ] as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				call_user_func_array( $entry['callback'], array_slice( $args, 0, $entry['accepted_args'] ) );
			}
		}
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
		if ( empty( $GLOBALS['optinotify_test_hooks']['filter'][ $hook_name ] ) ) {
			return $value;
		}
		ksort( $GLOBALS['optinotify_test_hooks']['filter'][ $hook_name ] );
		foreach ( $GLOBALS['optinotify_test_hooks']['filter'][ $hook_name ] as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$call_args = array_merge( array( $value ), $args );
				$value     = call_user_func_array( $entry['callback'], array_slice( $call_args, 0, $entry['accepted_args'] ) );
			}
		}
		return $value;
	}
}

if ( ! function_exists( 'flush_rewrite_rules' ) ) {
	function flush_rewrite_rules( bool $hard = true ): void {
		$GLOBALS['optinotify_test_rewrite_flushed'] = true;
	}
}

if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
	function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {
		$GLOBALS['optinotify_test_unscheduled'][] = array(
			'hook'  => $hook,
			'args'  => $args,
			'group' => $group,
		);
	}
}

if ( ! function_exists( 'as_enqueue_async_action' ) ) {
	function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false, int $priority = 10 ): int {
		$id = count( $GLOBALS['optinotify_test_as_actions'] ) + 1;

		$GLOBALS['optinotify_test_as_actions'][] = array(
			'id'        => $id,
			'type'      => 'async',
			'timestamp' => null,
			'interval'  => null,
			'hook'      => $hook,
			'args'      => $args,
			'group'     => $group,
			'unique'    => $unique,
			'priority'  => $priority,
		);

		return $id;
	}
}

if ( ! function_exists( 'as_schedule_single_action' ) ) {
	function as_schedule_single_action( int $timestamp, string $hook, array $args = array(), string $group = '', bool $unique = false, int $priority = 10 ): int {
		$id = count( $GLOBALS['optinotify_test_as_actions'] ) + 1;

		$GLOBALS['optinotify_test_as_actions'][] = array(
			'id'        => $id,
			'type'      => 'single',
			'timestamp' => $timestamp,
			'interval'  => null,
			'hook'      => $hook,
			'args'      => $args,
			'group'     => $group,
			'unique'    => $unique,
			'priority'  => $priority,
		);

		return $id;
	}
}

if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
	function as_schedule_recurring_action( int $timestamp, int $interval_in_seconds, string $hook, array $args = array(), string $group = '', bool $unique = false, int $priority = 10 ): int {
		$id = count( $GLOBALS['optinotify_test_as_actions'] ) + 1;

		$GLOBALS['optinotify_test_as_actions'][] = array(
			'id'        => $id,
			'type'      => 'recurring',
			'timestamp' => $timestamp,
			'interval'  => $interval_in_seconds,
			'hook'      => $hook,
			'args'      => $args,
			'group'     => $group,
			'unique'    => $unique,
			'priority'  => $priority,
		);

		return $id;
	}
}

if ( ! function_exists( 'as_next_scheduled_action' ) ) {
	function as_next_scheduled_action( string $hook, ?array $args = null, string $group = '' ): int|bool {
		foreach ( $GLOBALS['optinotify_test_as_actions'] as $action ) {
			if ( $action['hook'] !== $hook ) {
				continue;
			}
			if ( '' !== $group && $action['group'] !== $group ) {
				continue;
			}
			if ( null !== $args && $action['args'] !== $args ) {
				continue;
			}
			return (int) ( $action['timestamp'] ?? time() );
		}

		return false;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( int $timestamp, string $hook, array $args = array(), bool $wp_error = false ): bool {
		$GLOBALS['optinotify_test_wp_cron'][] = array(
			'type'      => 'single',
			'timestamp' => $timestamp,
			'hook'      => $hook,
			'args'      => $args,
		);
		return true;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = array(), bool $wp_error = false ): bool {
		$GLOBALS['optinotify_test_wp_cron'][] = array(
			'type'       => 'recurring',
			'timestamp'  => $timestamp,
			'recurrence' => $recurrence,
			'hook'       => $hook,
			'args'       => $args,
		);
		return true;
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( string $hook, array $args = array() ): int|false {
		foreach ( $GLOBALS['optinotify_test_wp_cron'] as $event ) {
			if ( $event['hook'] === $hook && $event['args'] === $args ) {
				return (int) $event['timestamp'];
			}
		}
		return false;
	}
}

if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( string|array $queries = '', bool $execute = true ): array {
		if ( is_array( $queries ) ) {
			$GLOBALS['optinotify_test_dbdelta_queries'] = array_merge(
				$GLOBALS['optinotify_test_dbdelta_queries'],
				$queries
			);
		} elseif ( '' !== $queries ) {
			$GLOBALS['optinotify_test_dbdelta_queries'][] = $queries;
		}
		return array();
	}
}

if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( mixed $args, array|object $defaults = array() ): array {
		if ( is_object( $args ) ) {
			$parsed_args = get_object_vars( $args );
		} elseif ( is_array( $args ) ) {
			$parsed_args = $args;
		} else {
			parse_str( (string) $args, $parsed_args );
		}
		return array_merge( (array) $defaults, $parsed_args );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $value, $flags, $depth );
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( string $hook, array $args = array() ): int {
		$GLOBALS['optinotify_test_unscheduled'][] = array(
			'hook'  => $hook,
			'args'  => $args,
			'group' => 'wp_cron',
		);
		return 0;
	}
}


if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( string $value ): string {
		return rtrim( $value, '/\\' );
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ): mixed {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( string $path = '', ?string $scheme = null ): string {
		$url = untrailingslashit( (string) ( $GLOBALS['optinotify_test_home_url'] ?? 'https://example.test' ) );

		if ( null !== $scheme && '' !== $scheme ) {
			$url = preg_replace( '#^https?://#', $scheme . '://', $url ) ?? $url;
		}

		if ( '' !== $path ) {
			$url .= '/' . ltrim( $path, '/' );
		}

		return $url;
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( string|array $key, mixed $value = '', string $url = '' ): string {
		if ( is_array( $key ) ) {
			$url    = is_string( $value ) ? $value : '';
			$params = $key;
		} else {
			$params = array( $key => $value );
		}

		$parts = parse_url( $url );
		$query = array();
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
		}

		foreach ( $params as $k => $v ) {
			if ( null === $v || false === $v ) {
				unset( $query[ $k ] );
			} else {
				$query[ $k ] = (string) $v;
			}
		}

		$base = strtok( $url, '?' );
		if ( false === $base ) {
			$base = $url;
		}

		return empty( $query ) ? $base : $base . '?' . http_build_query( $query );
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( string $path = '', string $scheme = 'rest' ): string {
		$permalink_structure = (string) get_option( 'permalink_structure', '' );
		$trimmed_path        = ltrim( $path, '/' );

		if ( '' !== $permalink_structure ) {
			return home_url( '/wp-json/' . $trimmed_path );
		}

		return add_query_arg( 'rest_route', '/' . $trimmed_path, home_url( '/' ) );
	}
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( string $show = '', string $filter = 'raw' ): string {
		if ( 'name' === $show ) {
			return (string) ( $GLOBALS['optinotify_test_blogname'] ?? 'OptiNotify Test Site' );
		}
		if ( 'url' === $show ) {
			return home_url();
		}
		return '';
	}
}

if ( ! function_exists( 'get_site_icon_url' ) ) {
	function get_site_icon_url( int $size = 512, string $url = '', int $blog_id = 0 ): string {
		$icon = (string) ( $GLOBALS['optinotify_test_site_icon_url'] ?? '' );
		return '' !== $icon ? $icon : $url;
	}
}

if ( ! function_exists( 'add_rewrite_rule' ) ) {
	function add_rewrite_rule( string $regex, string|array $query, string $after = 'bottom' ): void {
		$GLOBALS['optinotify_test_rewrite_rules'][] = array(
			'regex' => $regex,
			'query' => $query,
			'after' => $after,
		);
	}
}

if ( ! function_exists( 'get_query_var' ) ) {
	function get_query_var( string $query_var, mixed $default_value = '' ): mixed {
		return array_key_exists( $query_var, $GLOBALS['optinotify_test_query_vars'] )
			? $GLOBALS['optinotify_test_query_vars'][ $query_var ]
			: $default_value;
	}
}

$GLOBALS['optinotify_test_rest_routes']     = array();
$GLOBALS['optinotify_test_object_cache']    = array();
$GLOBALS['optinotify_test_cache_ttls']      = array();
$GLOBALS['optinotify_test_use_ext_cache']   = false;
$GLOBALS['optinotify_test_is_ssl']          = false;
$GLOBALS['optinotify_test_current_user_id'] = 0;
$GLOBALS['optinotify_test_capabilities']    = array();
$GLOBALS['optinotify_test_valid_nonces']    = array();

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		/** @var string */
		private string $method;
		/** @var string */
		private string $route;
		/** @var array<string, mixed> */
		private array $params = array();
		/** @var array<string, string> */
		private array $headers = array();

		public function __construct( string $method = 'GET', string $route = '' ) {
			$this->method = strtoupper( $method );
			$this->route  = $route;
		}

		public function get_method(): string {
			return $this->method;
		}

		public function get_route(): string {
			return $this->route;
		}

		public function set_param( string $key, mixed $value ): void {
			$this->params[ $key ] = $value;
		}

		public function get_param( string $key ): mixed {
			return $this->params[ $key ] ?? null;
		}

		/** @return array<string, mixed> */
		public function get_params(): array {
			return $this->params;
		}

		public function set_header( string $key, string $value ): void {
			$normalized                   = strtolower( str_replace( '-', '_', $key ) );
			$this->headers[ $normalized ] = $value;
		}

		public function get_header( string $key ): ?string {
			$normalized = strtolower( str_replace( '-', '_', $key ) );
			return $this->headers[ $normalized ] ?? null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		/** @var mixed */
		private mixed $data;
		/** @var int */
		private int $status;
		/** @var array<string, string> */
		private array $headers = array();

		public function __construct( mixed $data = null, int $status = 200, array $headers = array() ) {
			$this->data    = $data;
			$this->status  = $status;
			$this->headers = $headers;
		}

		public function get_data(): mixed {
			return $this->data;
		}

		public function get_status(): int {
			return $this->status;
		}

		public function set_status( int $status ): void {
			$this->status = $status;
		}

		public function header( string $key, string $value, bool $replace = true ): void {
			if ( ! $replace && isset( $this->headers[ $key ] ) ) {
				$this->headers[ $key ] .= ', ' . $value;
				return;
			}
			$this->headers[ $key ] = $value;
		}

		/** @return array<string, string> */
		public function get_headers(): array {
			return $this->headers;
		}
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( string $route_namespace, string $route, array $args = array(), bool $override = false ): bool {
		$GLOBALS['optinotify_test_rest_routes'][ $route_namespace ][ $route ] = $args;
		return true;
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( mixed $response ): WP_REST_Response|WP_Error {
		if ( $response instanceof WP_Error || $response instanceof WP_REST_Response ) {
			return $response;
		}
		return new WP_REST_Response( $response );
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( string|int $nonce, string|int $action = -1 ): int|false {
		$nonce_str  = (string) $nonce;
		$action_str = (string) $action;
		$valid      = $GLOBALS['optinotify_test_valid_nonces'][ $action_str ] ?? array();
		if ( in_array( $nonce_str, $valid, true ) ) {
			return 1;
		}
		return false;
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( string|int $action = -1 ): string {
		$action_str = (string) $action;
		$nonce      = substr( hash( 'sha256', 'optinotify-nonce:' . $action_str ), 0, 10 );
		if ( ! isset( $GLOBALS['optinotify_test_valid_nonces'][ $action_str ] ) ) {
			$GLOBALS['optinotify_test_valid_nonces'][ $action_str ] = array();
		}
		if ( ! in_array( $nonce, $GLOBALS['optinotify_test_valid_nonces'][ $action_str ], true ) ) {
			$GLOBALS['optinotify_test_valid_nonces'][ $action_str ][] = $nonce;
		}
		return $nonce;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $capability, mixed ...$args ): bool {
		return ! empty( $GLOBALS['optinotify_test_capabilities'][ $capability ] );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) ( $GLOBALS['optinotify_test_current_user_id'] ?? 0 );
	}
}

if ( ! function_exists( 'is_ssl' ) ) {
	function is_ssl(): bool {
		return ! empty( $GLOBALS['optinotify_test_is_ssl'] );
	}
}

if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
	function wp_using_ext_object_cache( ?bool $using = null ): bool {
		if ( null !== $using ) {
			$GLOBALS['optinotify_test_use_ext_cache'] = $using;
		}
		return ! empty( $GLOBALS['optinotify_test_use_ext_cache'] );
	}
}

if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( int|string $key, string $group = '', bool $force = false, bool &$found = false ): mixed {
		$group_key = '' !== $group ? $group : 'default';
		if ( isset( $GLOBALS['optinotify_test_object_cache'][ $group_key ] ) && array_key_exists( $key, $GLOBALS['optinotify_test_object_cache'][ $group_key ] ) ) {
			$found = true;
			return $GLOBALS['optinotify_test_object_cache'][ $group_key ][ $key ];
		}
		$found = false;
		return false;
	}
}

if ( ! function_exists( 'wp_cache_set' ) ) {
	function wp_cache_set( int|string $key, mixed $data, string $group = '', int $expire = 0 ): bool {
		$group_key = '' !== $group ? $group : 'default';
		$GLOBALS['optinotify_test_object_cache'][ $group_key ][ $key ] = $data;
		$GLOBALS['optinotify_test_cache_ttls'][ $group_key ][ $key ]   = $expire;
		return true;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( int|string $key, string $group = '' ): bool {
		$group_key = '' !== $group ? $group : 'default';
		unset( $GLOBALS['optinotify_test_object_cache'][ $group_key ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( string $str ): string {
		$filtered = strip_tags( $str );
		$filtered = preg_replace( '/[\r\n\t ]+/', ' ', $filtered ) ?? $filtered;
		return trim( $filtered );
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( string $str ): string {
		return trim( strip_tags( $str ) );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		$key = strtolower( $key );
		return preg_replace( '/[^a-z0-9_\-]/', '', $key ) ?? '';
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( string $url, ?array $protocols = null ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}
		return filter_var( $url, FILTER_SANITIZE_URL ) ?: '';
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( mixed $maybeint ): int {
		return abs( (int) $maybeint );
	}
}

$GLOBALS['optinotify_test_enqueued_styles']    = array();
$GLOBALS['optinotify_test_enqueued_scripts']   = array();
$GLOBALS['optinotify_test_localized_scripts']  = array();
$GLOBALS['optinotify_test_shortcodes']         = array();
$GLOBALS['optinotify_test_is_admin']           = false;

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin(): bool {
		return ! empty( $GLOBALS['optinotify_test_is_admin'] );
	}
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string|bool|null $ver = false, string $media = 'all' ): void {
		$GLOBALS['optinotify_test_enqueued_styles'][ $handle ] = array(
			'src'   => $src,
			'deps'  => $deps,
			'ver'   => $ver,
			'media' => $media,
		);
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string|bool|null $ver = false, array|bool $args = false ): void {
		$GLOBALS['optinotify_test_enqueued_scripts'][ $handle ] = array(
			'src'  => $src,
			'deps' => $deps,
			'ver'  => $ver,
			'args' => $args,
		);
	}
}

if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( string $handle, string $object_name, array $l10n ): bool {
		$GLOBALS['optinotify_test_localized_scripts'][ $handle ][ $object_name ] = $l10n;
		return true;
	}
}

if ( ! function_exists( 'add_shortcode' ) ) {
	function add_shortcode( string $tag, callable|array|string $callback ): void {
		$GLOBALS['optinotify_test_shortcodes'][ $tag ] = $callback;
	}
}

if ( ! function_exists( 'shortcode_atts' ) ) {
	function shortcode_atts( array $pairs, array|string $atts, string $shortcode = '' ): array {
		unset( $shortcode );
		$atts = (array) $atts;
		$out  = array();
		foreach ( $pairs as $name => $default ) {
			if ( array_key_exists( $name, $atts ) ) {
				$out[ $name ] = $atts[ $name ];
			} else {
				$out[ $name ] = $default;
			}
		}
		return $out;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( string $url, ?array $protocols = null ): string {
		unset( $protocols );
		$sanitized = esc_url_raw( $url );
		return htmlspecialchars( $sanitized, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( string $text, string $domain = 'default' ): string {
		return esc_html( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( string $text, string $domain = 'default' ): string {
		return esc_attr( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( string $text, string $domain = 'default' ): void {
		echo esc_html__( $text, $domain );
	}
}

if ( ! function_exists( '__return_true' ) ) {
	function __return_true(): bool {
		return true;
	}
}

if ( ! function_exists( '__return_false' ) ) {
	function __return_false(): bool {
		return false;
	}
}

$GLOBALS['optinotify_test_posts']      = array();
$GLOBALS['optinotify_test_post_meta']  = array();
$GLOBALS['optinotify_test_meta_boxes'] = array();
$GLOBALS['optinotify_test_autosaves']  = array();
$GLOBALS['optinotify_test_revisions']  = array();

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( string|array $value ): string|array {
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return stripslashes( $value );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( string $text, bool $remove_breaks = false ): string {
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text ) ?? $text;
		$text = strip_tags( $text );
		if ( $remove_breaks ) {
			$text = preg_replace( '/[\r\n\t ]+/', ' ', $text ) ?? $text;
		}
		return trim( $text );
	}
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( int|string $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true ): string {
		unset( $referer );
		$nonce = wp_create_nonce( $action );
		$field = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $nonce ) . '" />';
		if ( $display ) {
			echo $field;
		}
		return $field;
	}
}

if ( ! function_exists( 'add_meta_box' ) ) {
	function add_meta_box( string $id, string $title, callable $callback, string|array|null $screen = null, string $context = 'advanced', string $priority = 'default', ?array $callback_args = null ): void {
		$screens = is_array( $screen ) ? $screen : array( (string) $screen );
		foreach ( $screens as $scr ) {
			$GLOBALS['optinotify_test_meta_boxes'][ (string) $scr ][ $id ] = array(
				'id'            => $id,
				'title'         => $title,
				'callback'      => $callback,
				'context'       => $context,
				'priority'      => $priority,
				'callback_args' => $callback_args,
			);
		}
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( int $post_id, string $key = '', bool $single = false ): mixed {
		$meta = $GLOBALS['optinotify_test_post_meta'][ $post_id ] ?? array();
		if ( '' === $key ) {
			return $meta;
		}
		if ( ! array_key_exists( $key, $meta ) ) {
			return $single ? '' : array();
		}
		return $single ? $meta[ $key ] : array( $meta[ $key ] );
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $post_id, string $meta_key, mixed $meta_value, mixed $prev_value = '' ): int|bool {
		unset( $prev_value );
		do_action( 'update_post_meta', 1, $post_id, $meta_key, $meta_value );
		$GLOBALS['optinotify_test_post_meta'][ $post_id ][ $meta_key ] = $meta_value;
		do_action( 'updated_post_meta', 1, $post_id, $meta_key, $meta_value );
		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( int $post_id, string $meta_key, mixed $meta_value = '' ): bool {
		unset( $meta_value );
		unset( $GLOBALS['optinotify_test_post_meta'][ $post_id ][ $meta_key ] );
		return true;
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( int|object|null $post = null, string $output = OBJECT, string $filter = 'raw' ): object|array|null {
		unset( $filter );
		if ( is_object( $post ) ) {
			return ARRAY_A === $output ? get_object_vars( $post ) : $post;
		}
		$post_id = (int) $post;
		$row     = $GLOBALS['optinotify_test_posts'][ $post_id ] ?? null;
		if ( null === $row ) {
			return null;
		}
		if ( is_array( $row ) ) {
			return ARRAY_A === $output ? $row : (object) $row;
		}
		return ARRAY_A === $output ? get_object_vars( $row ) : $row;
	}
}

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( int|object|null $post = null ): string|false {
		$obj = get_post( $post );
		if ( is_object( $obj ) && isset( $obj->post_type ) ) {
			return (string) $obj->post_type;
		}
		return false;
	}
}

if ( ! function_exists( 'get_post_status' ) ) {
	function get_post_status( int|object|null $post = null ): string|false {
		$obj = get_post( $post );
		if ( is_object( $obj ) && isset( $obj->post_status ) ) {
			return (string) $obj->post_status;
		}
		return false;
	}
}

if ( ! function_exists( 'get_post_field' ) ) {
	function get_post_field( string $field, int|object|null $post = null, string $context = 'display' ): string {
		unset( $context );
		$obj = get_post( $post );
		if ( is_object( $obj ) && isset( $obj->$field ) ) {
			return (string) $obj->$field;
		}
		return '';
	}
}

if ( ! function_exists( 'wp_get_post_parent_id' ) ) {
	function wp_get_post_parent_id( int|object $post ): int {
		$obj = get_post( $post );
		if ( is_object( $obj ) && isset( $obj->post_parent ) ) {
			return (int) $obj->post_parent;
		}
		return 0;
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( int|object $post = 0, bool $leavename = false ): string|false {
		unset( $leavename );
		$obj = get_post( $post );
		if ( is_object( $obj ) ) {
			if ( ! empty( $obj->permalink ) ) {
				return (string) $obj->permalink;
			}
			$id = (int) ( $obj->ID ?? 0 );
			if ( $id > 0 ) {
				return home_url( '/?p=' . $id );
			}
		}
		$id = is_int( $post ) ? $post : 0;
		return $id > 0 ? home_url( '/?p=' . $id ) : false;
	}
}

if ( ! function_exists( 'get_the_post_thumbnail_url' ) ) {
	function get_the_post_thumbnail_url( int|object|null $post = null, string|array $size = 'post-thumbnail' ): string|false {
		unset( $size );
		$obj = get_post( $post );
		if ( is_object( $obj ) && ! empty( $obj->thumbnail_url ) ) {
			return (string) $obj->thumbnail_url;
		}
		return false;
	}
}

if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
	function wp_get_attachment_image_url( int $attachment_id, string|array $size = 'thumbnail', bool $icon = false ): string|false {
		unset( $size, $icon );
		if ( $attachment_id <= 0 ) {
			return false;
		}
		$obj = get_post( $attachment_id );
		if ( is_object( $obj ) && ! empty( $obj->guid ) ) {
			return (string) $obj->guid;
		}
		return false;
	}
}

if ( ! function_exists( 'wp_is_post_autosave' ) ) {
	function wp_is_post_autosave( int|object $post ): int|false {
		$id = is_object( $post ) ? (int) ( $post->ID ?? 0 ) : (int) $post;
		return ! empty( $GLOBALS['optinotify_test_autosaves'][ $id ] ) ? $id : false;
	}
}

if ( ! function_exists( 'wp_is_post_revision' ) ) {
	function wp_is_post_revision( int|object $post ): int|false {
		$id = is_object( $post ) ? (int) ( $post->ID ?? 0 ) : (int) $post;
		return ! empty( $GLOBALS['optinotify_test_revisions'][ $id ] ) ? $id : false;
	}
}

if ( ! function_exists( 'selected' ) ) {
	function selected( mixed $selected, mixed $current = true, bool $display = true ): string {
		$result = ( (string) $selected === (string) $current ) ? ' selected="selected"' : '';
		if ( $display ) {
			echo $result;
		}
		return $result;
	}
}

if ( ! function_exists( 'checked' ) ) {
	function checked( mixed $checked, mixed $current = true, bool $display = true ): string {
		$result = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
		if ( $display ) {
			echo $result;
		}
		return $result;
	}
}

if ( ! function_exists( 'disabled' ) ) {
	function disabled( mixed $disabled, mixed $current = true, bool $display = true ): string {
		$result = ( (string) $disabled === (string) $current ) ? ' disabled="disabled"' : '';
		if ( $display ) {
			echo $result;
		}
		return $result;
	}
}

$GLOBALS['optinotify_test_wc_orders'] = array();

if ( ! function_exists( 'wc_get_is_paid_statuses' ) ) {
	function wc_get_is_paid_statuses(): array {
		return array( 'processing', 'completed' );
	}
}

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {
		private int $id;
		private string $total;
		private string $status;
		/** @var array<string, mixed> */
		private array $meta = array();
		/** @var array<string, mixed> */
		private array $saved_meta = array();
		public int $save_meta_calls = 0;

		public function __construct( array $props = array() ) {
			$this->id         = (int) ( $props['id'] ?? 0 );
			$this->total      = (string) ( $props['total'] ?? '0.00' );
			$this->status     = (string) ( $props['status'] ?? 'pending' );
			$initial_meta     = isset( $props['meta'] ) && is_array( $props['meta'] ) ? $props['meta'] : array();
			$this->meta       = $initial_meta;
			$this->saved_meta = $initial_meta;
		}

		public function get_id(): int {
			return $this->id;
		}

		public function get_total( string $context = 'view' ): string {
			unset( $context );
			return $this->total;
		}

		public function set_total( string|float $total ): void {
			$this->total = (string) $total;
		}

		public function get_status( string $context = 'view' ): string {
			unset( $context );
			return $this->status;
		}

		public function set_status( string $status ): void {
			$this->status = $status;
		}

		public function has_status( string|array $status ): bool {
			$statuses = is_array( $status ) ? $status : array( $status );
			return in_array( $this->status, $statuses, true );
		}

		public function is_paid(): bool {
			return $this->has_status( wc_get_is_paid_statuses() );
		}

		public function get_meta( string $key = '', bool $single = true, string $context = 'view' ): mixed {
			unset( $context );
			if ( '' === $key ) {
				return $this->meta;
			}
			if ( ! array_key_exists( $key, $this->meta ) ) {
				return $single ? '' : array();
			}
			return $single ? $this->meta[ $key ] : array( $this->meta[ $key ] );
		}

		public function get_saved_meta( string $key = '' ): mixed {
			if ( '' === $key ) {
				return $this->saved_meta;
			}
			return $this->saved_meta[ $key ] ?? '';
		}

		public function update_meta_data( string $key, mixed $value, int|string $meta_id = '' ): void {
			unset( $meta_id );
			$this->meta[ $key ] = $value;
		}

		public function delete_meta_data( string $key ): void {
			unset( $this->meta[ $key ] );
		}

		public function save_meta_data(): void {
			$this->saved_meta = $this->meta;
			++$this->save_meta_calls;
		}

		public function save(): int {
			$this->save_meta_data();
			return $this->id;
		}
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	function wc_get_order( int $order_id ): ?WC_Order {
		return $GLOBALS['optinotify_test_wc_orders'][ $order_id ] ?? null;
	}
}

if ( ! function_exists( 'check_admin_referer' ) ) {
	function check_admin_referer( int|string $action = -1, string $query_arg = '_wpnonce' ): int|false {
		$nonce = '';
		if ( isset( $_REQUEST[ $query_arg ] ) && is_string( $_REQUEST[ $query_arg ] ) ) {
			$nonce = (string) wp_unslash( $_REQUEST[ $query_arg ] );
		}
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, $action ) ) {
			wp_die( 'Security check failed.', '', array( 'response' => 403 ) );
		}
		return 1;
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( string $message = '', string|int $title = '', string|array|int $args = array() ): never {
		if ( is_array( $args ) && isset( $args['response'] ) ) {
			$code = (int) $args['response'];
		} elseif ( is_int( $args ) ) {
			$code = $args;
		} else {
			$code = 500;
		}
		throw new RuntimeException( $message, $code );
	}
}

$GLOBALS['optinotify_test_users']            = array();
$GLOBALS['optinotify_test_http_get_handler'] = null;

if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( string $field, int|string $value ): object|false {
		foreach ( $GLOBALS['optinotify_test_users'] as $user ) {
			$obj = is_array( $user ) ? (object) $user : $user;
			if ( 'email' === $field && isset( $obj->user_email ) && strtolower( (string) $obj->user_email ) === strtolower( (string) $value ) ) {
				return $obj;
			}
			if ( 'id' === $field && isset( $obj->ID ) && (int) $obj->ID === (int) $value ) {
				return $obj;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( string $url, array $args = array() ): array|WP_Error {
		$GLOBALS['optinotify_test_http_requests'][] = array(
			'method' => 'GET',
			'url'    => $url,
			'args'   => $args,
		);

		$handler = $GLOBALS['optinotify_test_http_get_handler'] ?? null;
		if ( is_callable( $handler ) ) {
			return call_user_func( $handler, $url, $args );
		}

		return new WP_Error( 'http_request_failed', 'No test HTTP GET handler registered.' );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( string $path = '', string $scheme = 'admin' ): string {
		unset( $scheme );
		$base = untrailingslashit( home_url( '/wp-admin' ) );
		if ( '' !== $path ) {
			return $base . '/' . ltrim( $path, '/' );
		}
		return $base . '/';
	}
}

if ( ! function_exists( 'wp_nonce_url' ) ) {
	function wp_nonce_url( string $actionurl, int|string $action = -1, string $name = '_wpnonce' ): string {
		return add_query_arg( $name, wp_create_nonce( $action ), $actionurl );
	}
}

if ( ! function_exists( 'esc_textarea' ) ) {
	function esc_textarea( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( string $text, string $domain = 'default' ): void {
		unset( $domain );
		echo esc_attr( $text );
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	function submit_button( ?string $text = null, string $type = 'primary', string $name = 'submit', bool $wrap = true, array|string $other_attributes = '' ): void {
		unset( $wrap, $other_attributes );
		$label = null === $text ? 'Save Changes' : $text;
		echo '<button type="submit" name="' . esc_attr( $name ) . '" class="button button-' . esc_attr( $type ) . '">' . esc_html( $label ) . '</button>';
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( float $number, int $decimals = 0 ): string {
		return number_format( $number, $decimals, '.', ',' );
	}
}

$GLOBALS['optinotify_test_json_response'] = null;

if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( mixed $value = null, ?int $status_code = null, int $flags = 0 ): void {
		unset( $flags );
		$GLOBALS['optinotify_test_json_response'] = array(
			'success'     => true,
			'status_code' => $status_code ?? 200,
			'payload'     => array(
				'success' => true,
				'data'    => $value,
			),
		);
	}
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( mixed $value = null, ?int $status_code = null, int $flags = 0 ): void {
		unset( $flags );
		$GLOBALS['optinotify_test_json_response'] = array(
			'success'     => false,
			'status_code' => $status_code ?? 200,
			'payload'     => array(
				'success' => false,
				'data'    => $value,
			),
		);
	}
}
