<?php
/**
 * Frontend opt-in UX, bell widget, manifest link, and script exclusions.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues frontend push assets, localizes public config, renders opt-in UI,
 * and registers the `[optinotify_bell]` shortcode.
 */
final class Frontend {

	/**
	 * Frontend client script handle.
	 */
	public const SCRIPT_HANDLE = 'optinotify-client';

	/**
	 * Frontend stylesheet handle.
	 */
	public const STYLE_HANDLE = 'optinotify-public';

	/**
	 * Per-request bell widget instance counter for unique ARIA IDs.
	 *
	 * @var int
	 */
	private static int $bell_instance = 0;

	/**
	 * Whether the bell widget has already been appended to a navigation menu in this request.
	 *
	 * @var bool
	 */
	private static bool $nav_bell_rendered = false;

	/**
	 * Reset the per-request navigation bell guard (useful in unit tests).
	 *
	 * @return void
	 */
	public static function reset_nav_bell_state(): void {
		self::$nav_bell_rendered = false;
	}

	/**
	 * Register frontend hooks and shortcode.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_head', array( __CLASS__, 'render_manifest_link' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render_footer_containers' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'filter_script_loader_tag' ), 10, 2 );
		add_filter( 'wp_nav_menu_items', array( __CLASS__, 'filter_nav_menu_items' ), 10, 2 );
		add_shortcode( 'optinotify_bell', array( __CLASS__, 'handle_bell_shortcode' ) );
	}

	/**
	 * Enqueue the compiled frontend client bundle, stylesheet, and localized config.
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		if ( is_admin() ) {
			return;
		}

		$settings = self::get_settings();

		$css_path = OPTINOTIFY_DIR . 'assets/css/optinotify-public.css';
		$js_path  = OPTINOTIFY_DIR . 'assets/js/optinotify-client.js';
		$css_ver  = file_exists( $css_path ) ? OPTINOTIFY_VERSION . '.' . (string) filemtime( $css_path ) : OPTINOTIFY_VERSION;
		$js_ver   = file_exists( $js_path ) ? OPTINOTIFY_VERSION . '.' . (string) filemtime( $js_path ) : OPTINOTIFY_VERSION;

		wp_enqueue_style(
			self::STYLE_HANDLE,
			OPTINOTIFY_URL . 'assets/css/optinotify-public.css',
			array(),
			$css_ver
		);

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			OPTINOTIFY_URL . 'assets/js/optinotify-client.js',
			array(),
			$js_ver,
			true
		);

		wp_localize_script(
			self::SCRIPT_HANDLE,
			'optiNotifyConfig',
			self::get_client_config( $settings )
		);
	}

	/**
	 * Build the public configuration array localized to `window.optiNotifyConfig`.
	 *
	 * Contains strictly public Web App fields — never Service Account credentials.
	 *
	 * @param array<string, mixed>|null $settings Optional settings array override.
	 * @return array<string, mixed>
	 */
	public static function get_client_config( ?array $settings = null ): array {
		$settings   = null !== $settings ? $settings : self::get_settings();
		$web_config = isset( $settings['firebase_web_config'] ) && is_array( $settings['firebase_web_config'] )
			? $settings['firebase_web_config']
			: array();

		$optin_mode = isset( $settings['optin_mode'] ) && is_string( $settings['optin_mode'] )
			? sanitize_key( $settings['optin_mode'] )
			: 'slide_in';

		if ( ! in_array( $optin_mode, array( 'slide_in', 'modal', 'cold', 'bell_only' ), true ) ) {
			$optin_mode = 'slide_in';
		}

		$icon_url = self::resolve_notification_icon( $settings );

		return array(
			'firebase'            => array(
				'apiKey'            => isset( $web_config['apiKey'] ) && is_string( $web_config['apiKey'] ) ? $web_config['apiKey'] : '',
				'projectId'         => isset( $web_config['projectId'] ) && is_string( $web_config['projectId'] ) ? $web_config['projectId'] : '',
				'messagingSenderId' => isset( $web_config['messagingSenderId'] ) && is_string( $web_config['messagingSenderId'] ) ? $web_config['messagingSenderId'] : '',
				'appId'             => isset( $web_config['appId'] ) && is_string( $web_config['appId'] ) ? $web_config['appId'] : '',
			),
			'vapidKey'            => isset( $settings['vapid_public_key'] ) && is_string( $settings['vapid_public_key'] ) ? $settings['vapid_public_key'] : '',
			'swUrl'               => SW_Router::get_sw_url(),
			'swFallbackUrl'       => SW_Router::get_sw_fallback_url(),
			'swScope'             => SW_Router::get_sw_scope(),
			'rest'                => array(
				'subscribe'   => rest_url( 'optinotify/v1/subscribe' ),
				'unsubscribe' => rest_url( 'optinotify/v1/unsubscribe' ),
				'preferences' => rest_url( 'optinotify/v1/preferences' ),
				'event'       => rest_url( 'optinotify/v1/event' ),
				'recent'      => rest_url( 'optinotify/v1/recent' ),
				'session'     => rest_url( 'optinotify/v1/session' ),
			),
			'nonce'               => wp_create_nonce( 'wp_rest' ),
			'nonceRefreshUrl'     => admin_url( 'admin-ajax.php?action=optinotify_refresh_nonce' ),
			'siteName'            => (string) get_bloginfo( 'name' ),
			'icon'                => $icon_url,
			'badge'               => isset( $settings['notification_badge'] ) && is_string( $settings['notification_badge'] ) ? esc_url_raw( $settings['notification_badge'] ) : '',
			'optinMode'           => $optin_mode,
			'slideInDelay'        => isset( $settings['slide_in_delay'] ) ? max( 0, (int) $settings['slide_in_delay'] ) : 5,
			'slideInScroll'       => isset( $settings['slide_in_scroll'] ) ? max( 0, min( 100, (int) $settings['slide_in_scroll'] ) ) : 30,
			'slideInPageviews'    => isset( $settings['slide_in_pageviews'] ) ? max( 1, (int) $settings['slide_in_pageviews'] ) : 1,
			'dismissCooldownDays' => isset( $settings['dismiss_cooldown_days'] ) ? max( 1, (int) $settings['dismiss_cooldown_days'] ) : 7,
			'iosPwaGuide'         => ! empty( $settings['ios_pwa_guide'] ),
			'topics'              => self::normalize_topics( $settings ),
			'i18n'                => array(
				'subscribed'        => __( 'Subscribed', 'optinotify' ),
				'notSubscribed'     => __( 'Not subscribed', 'optinotify' ),
				'blocked'           => __( 'Blocked in browser', 'optinotify' ),
				'unsupported'       => __( 'Unsupported browser', 'optinotify' ),
				'subscribe'         => __( 'Enable notifications', 'optinotify' ),
				'unsubscribe'       => __( 'Unsubscribe', 'optinotify' ),
				'saving'            => __( 'Saving…', 'optinotify' ),
				'loadingRecent'     => __( 'Loading notifications…', 'optinotify' ),
				'noRecent'          => __( 'No recent notifications yet.', 'optinotify' ),
				'recentError'       => __( 'Could not load recent notifications.', 'optinotify' ),
				'subscribeError'    => __( 'Could not enable notifications. Please try again.', 'optinotify' ),
				'preferencesSaved'  => __( 'Preferences saved.', 'optinotify' ),
				'unsubscribedToast' => __( 'You have unsubscribed from notifications.', 'optinotify' ),
			),
		);
	}

	/**
	 * Add LiteSpeed Cache and Cloudflare Rocket Loader exclusion attributes to the client script tag.
	 *
	 * @param string $tag    The `<script>` tag HTML for the enqueued script.
	 * @param string $handle The registered script handle.
	 * @return string
	 */
	public static function filter_script_loader_tag( string $tag, string $handle ): string {
		if ( self::SCRIPT_HANDLE !== $handle ) {
			return $tag;
		}

		$attrs = array();

		if ( ! preg_match( '/\bdata-no-optimize\s*=/i', $tag ) ) {
			$attrs[] = 'data-no-optimize="1"';
		}

		if ( ! preg_match( '/\bdata-cfasync\s*=/i', $tag ) ) {
			$attrs[] = 'data-cfasync="false"';
		}

		if ( empty( $attrs ) ) {
			return $tag;
		}

		$updated = preg_replace( '/<script\b/i', '<script ' . implode( ' ', $attrs ), $tag, 1 );

		return is_string( $updated ) ? $updated : $tag;
	}

	/**
	 * Output `<link rel="manifest">` in `<head>` when the optional manifest endpoint is enabled.
	 *
	 * @return void
	 */
	public static function render_manifest_link(): void {
		$settings = self::get_settings();
		if ( ! SW_Router::is_manifest_enabled( $settings ) ) {
			return;
		}

		$manifest_url = SW_Router::get_manifest_url();
		echo '<link rel="manifest" href="' . esc_url( $manifest_url ) . '" />' . "\n";
	}

	/**
	 * WordPress shortcode callback accepting `array|string` attributes and delegating safely.
	 *
	 * @param array<string, mixed>|string $atts Raw shortcode attributes passed by WordPress.
	 * @return string
	 */
	public static function handle_bell_shortcode( array|string $atts = array() ): string {
		return self::render_bell_shortcode( is_array( $atts ) ? $atts : array() );
	}

	/**
	 * Render the `[optinotify_bell]` notification center and preference popover widget.
	 *
	 * @param array<string, mixed> $atts Optional shortcode attributes (`label`, `align`).
	 * @return string
	 */
	public static function render_bell_shortcode( array $atts = array() ): string {
		$parsed = shortcode_atts(
			array(
				'label' => __( 'Notifications', 'optinotify' ),
				'align' => 'right',
			),
			$atts,
			'optinotify_bell'
		);

		++self::$bell_instance;
		$popover_id = 'optinotify-bell-popover-' . self::$bell_instance;
		$align      = 'left' === sanitize_key( (string) $parsed['align'] ) ? 'left' : 'right';
		$label      = sanitize_text_field( (string) $parsed['label'] );
		$settings   = self::get_settings();
		$topics     = self::normalize_topics( $settings );

		ob_start();
		?>
		<div class="optinotify-bell optinotify-bell--align-<?php echo esc_attr( $align ); ?>" data-optinotify-bell="1">
			<button
				type="button"
				class="optinotify-bell__toggle"
				aria-expanded="false"
				aria-haspopup="true"
				aria-controls="<?php echo esc_attr( $popover_id ); ?>"
				aria-label="<?php echo esc_attr( $label ); ?>"
			>
				<svg class="optinotify-bell__icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
					<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"></path>
					<path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
				</svg>
				<span class="optinotify-bell__badge" aria-hidden="true"></span>
			</button>

			<div
				id="<?php echo esc_attr( $popover_id ); ?>"
				class="optinotify-bell__popover"
				role="dialog"
				aria-label="<?php echo esc_attr( $label ); ?>"
				hidden
			>
				<div class="optinotify-bell__header">
					<span class="optinotify-bell__title"><?php echo esc_html( $label ); ?></span>
					<span class="optinotify-bell__status" data-optinotify-status="unknown"><?php echo esc_html__( 'Not subscribed', 'optinotify' ); ?></span>
				</div>

				<div class="optinotify-bell__actions">
					<button type="button" class="optinotify-btn optinotify-btn--primary optinotify-bell__subscribe-btn">
						<?php echo esc_html__( 'Enable notifications', 'optinotify' ); ?>
					</button>
					<p class="optinotify-bell__message" role="status" aria-live="polite" hidden></p>
				</div>

				<?php if ( ! empty( $topics ) ) : ?>
					<fieldset class="optinotify-bell__topics">
						<legend class="optinotify-bell__section-title"><?php echo esc_html__( 'Topics', 'optinotify' ); ?></legend>
						<?php foreach ( $topics as $slug => $topic_label ) : ?>
							<label class="optinotify-bell__topic">
								<input
									type="checkbox"
									class="optinotify-bell__topic-checkbox"
									name="optinotify_topics[]"
									value="<?php echo esc_attr( $slug ); ?>"
									data-topic="<?php echo esc_attr( $slug ); ?>"
									checked
								/>
								<span><?php echo esc_html( $topic_label ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				<?php endif; ?>

				<div class="optinotify-bell__recent-wrap">
					<div class="optinotify-bell__section-title"><?php echo esc_html__( 'Recent alerts', 'optinotify' ); ?></div>
					<div class="optinotify-bell__recent" data-optinotify-recent="1">
						<p class="optinotify-bell__empty"><?php echo esc_html__( 'Loading notifications…', 'optinotify' ); ?></p>
					</div>
				</div>

				<div class="optinotify-bell__footer">
					<button type="button" class="optinotify-btn optinotify-btn--link optinotify-bell__unsubscribe-btn" hidden>
						<?php echo esc_html__( 'Unsubscribe', 'optinotify' ); ?>
					</button>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Append the bell widget item once to the first matching primary/header navigation menu
	 * when `bell_in_nav` is enabled.
	 *
	 * @param string $items HTML list content for the menu items.
	 * @param object $args  Arguments object passed to `wp_nav_menu()`.
	 * @return string
	 */
	public static function filter_nav_menu_items( string $items, object $args ): string {
		if ( self::$nav_bell_rendered ) {
			return $items;
		}

		$settings = self::get_settings();
		if ( empty( $settings['bell_in_nav'] ) ) {
			return $items;
		}

		/**
		 * Filter the theme menu locations eligible to receive the OptiNotify bell item.
		 *
		 * @param array<int, string> $locations Allowed `theme_location` slugs.
		 */
		$allowed_locations = apply_filters(
			'optinotify_nav_menu_locations',
			array( 'primary', 'main-menu', 'header', 'header-menu' )
		);

		if ( ! is_array( $allowed_locations ) || empty( $allowed_locations ) ) {
			return $items;
		}

		$allowed_locations = array_filter(
			array_map(
				static fn( mixed $loc ): string => is_string( $loc ) ? sanitize_key( $loc ) : '',
				$allowed_locations
			)
		);

		$location = isset( $args->theme_location ) && is_string( $args->theme_location )
			? sanitize_key( $args->theme_location )
			: '';

		if ( '' === $location || ! in_array( $location, $allowed_locations, true ) ) {
			return $items;
		}

		self::$nav_bell_rendered = true;

		return $items . '<li class="menu-item optinotify-nav-item">' . self::render_bell_shortcode() . '</li>';
	}

	/**
	 * Render the slide-in/modal prompt and optional iOS Safari PWA guide containers in `wp_footer`.
	 *
	 * @return void
	 */
	public static function render_footer_containers(): void {
		if ( is_admin() ) {
			return;
		}

		$settings   = self::get_settings();
		$optin_mode = isset( $settings['optin_mode'] ) && is_string( $settings['optin_mode'] )
			? sanitize_key( $settings['optin_mode'] )
			: 'slide_in';

		if ( in_array( $optin_mode, array( 'slide_in', 'modal' ), true ) ) {
			self::render_prompt_container( $settings, $optin_mode );
		}

		if ( ! empty( $settings['ios_pwa_guide'] ) ) {
			self::render_ios_pwa_guide( $settings );
		}
	}

	/**
	 * Render the custom slide-in or modal opt-in container.
	 *
	 * @param array<string, mixed> $settings   Plugin settings array.
	 * @param string               $optin_mode Either `slide_in` or `modal`.
	 * @return void
	 */
	private static function render_prompt_container( array $settings, string $optin_mode ): void {
		$icon_url   = self::resolve_notification_icon( $settings );
		$topics     = self::normalize_topics( $settings );
		$mode_class = 'modal' === $optin_mode ? 'optinotify-prompt--modal' : 'optinotify-prompt--slide-in';
		$site_name  = trim( (string) get_bloginfo( 'name' ) );
		$heading    = '' !== $site_name
			/* translators: %s: site name. */
			? sprintf( __( 'Get updates from %s', 'optinotify' ), $site_name )
			: __( 'Stay in the loop', 'optinotify' );
		?>
		<div
			id="optinotify-prompt"
			class="optinotify-prompt <?php echo esc_attr( $mode_class ); ?>"
			role="dialog"
			aria-modal="<?php echo 'modal' === $optin_mode ? 'true' : 'false'; ?>"
			aria-labelledby="optinotify-prompt-title"
			hidden
		>
			<?php if ( 'modal' === $optin_mode ) : ?>
				<div class="optinotify-prompt__backdrop" data-optinotify-dismiss="1" aria-hidden="true"></div>
			<?php endif; ?>
			<div class="optinotify-prompt__card">
				<button type="button" class="optinotify-prompt__close" data-optinotify-dismiss="1" aria-label="<?php echo esc_attr__( 'Close', 'optinotify' ); ?>">&times;</button>

				<div class="optinotify-prompt__head">
					<?php if ( '' !== $icon_url ) : ?>
						<img class="optinotify-prompt__icon" src="<?php echo esc_url( $icon_url ); ?>" alt="" width="48" height="48" loading="lazy" />
					<?php else : ?>
						<span class="optinotify-prompt__icon-fallback" aria-hidden="true">
							<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">
								<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"></path>
								<path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
							</svg>
						</span>
					<?php endif; ?>
					<div class="optinotify-prompt__copy">
						<h2 id="optinotify-prompt-title" class="optinotify-prompt__title"><?php echo esc_html( $heading ); ?></h2>
						<p class="optinotify-prompt__body"><?php echo esc_html__( 'Receive instant alerts for new arrivals, exclusive offers, and important announcements.', 'optinotify' ); ?></p>
					</div>
				</div>

				<?php if ( ! empty( $topics ) ) : ?>
					<fieldset class="optinotify-prompt__topics">
						<legend class="optinotify-sr-only"><?php echo esc_html__( 'Choose notification topics', 'optinotify' ); ?></legend>
						<?php foreach ( $topics as $slug => $topic_label ) : ?>
							<label class="optinotify-prompt__topic">
								<input
									type="checkbox"
									class="optinotify-prompt__topic-checkbox"
									name="optinotify_prompt_topics[]"
									value="<?php echo esc_attr( $slug ); ?>"
									data-topic="<?php echo esc_attr( $slug ); ?>"
									checked
								/>
								<span><?php echo esc_html( $topic_label ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				<?php endif; ?>

				<div class="optinotify-prompt__actions">
					<button type="button" class="optinotify-btn optinotify-btn--primary optinotify-prompt__allow">
						<?php echo esc_html__( 'Allow', 'optinotify' ); ?>
					</button>
					<button type="button" class="optinotify-btn optinotify-btn--secondary optinotify-prompt__dismiss" data-optinotify-dismiss="1">
						<?php echo esc_html__( 'Not now', 'optinotify' ); ?>
					</button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the iOS/iPadOS Safari "Add to Home Screen" PWA installation guide.
	 *
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return void
	 */
	private static function render_ios_pwa_guide( array $settings ): void {
		$icon_url = self::resolve_notification_icon( $settings );
		?>
		<div
			id="optinotify-ios-guide"
			class="optinotify-ios-guide"
			role="dialog"
			aria-labelledby="optinotify-ios-guide-title"
			hidden
		>
			<div class="optinotify-ios-guide__card">
				<button type="button" class="optinotify-ios-guide__close" data-optinotify-ios-dismiss="1" aria-label="<?php echo esc_attr__( 'Close', 'optinotify' ); ?>">&times;</button>

				<div class="optinotify-ios-guide__head">
					<?php if ( '' !== $icon_url ) : ?>
						<img class="optinotify-ios-guide__icon" src="<?php echo esc_url( $icon_url ); ?>" alt="" width="40" height="40" loading="lazy" />
					<?php endif; ?>
					<div>
						<h2 id="optinotify-ios-guide-title" class="optinotify-ios-guide__title"><?php echo esc_html__( 'Enable alerts on iPhone & iPad', 'optinotify' ); ?></h2>
						<p class="optinotify-ios-guide__subtitle"><?php echo esc_html__( 'Add this site to your Home Screen to receive push notifications in Safari.', 'optinotify' ); ?></p>
					</div>
				</div>

				<ol class="optinotify-ios-guide__steps">
					<li>
						<span class="optinotify-ios-guide__step-icon" aria-hidden="true">
							<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">
								<path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"></path>
								<polyline points="16 6 12 2 8 6"></polyline>
								<line x1="12" y1="2" x2="12" y2="15"></line>
							</svg>
						</span>
						<span><?php echo esc_html__( 'Tap the Share button in Safari.', 'optinotify' ); ?></span>
					</li>
					<li>
						<span class="optinotify-ios-guide__step-icon" aria-hidden="true">
							<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">
								<rect x="3" y="3" width="18" height="18" rx="3" ry="3"></rect>
								<line x1="12" y1="8" x2="12" y2="16"></line>
								<line x1="8" y1="12" x2="16" y2="12"></line>
							</svg>
						</span>
						<span><?php echo esc_html__( 'Scroll and tap "Add to Home Screen".', 'optinotify' ); ?></span>
					</li>
					<li>
						<span class="optinotify-ios-guide__step-icon" aria-hidden="true">
							<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">
								<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"></path>
								<path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
							</svg>
						</span>
						<span><?php echo esc_html__( 'Open the app from your Home Screen and tap Allow.', 'optinotify' ); ?></span>
					</li>
				</ol>

				<button type="button" class="optinotify-btn optinotify-btn--secondary optinotify-ios-guide__got-it" data-optinotify-ios-dismiss="1">
					<?php echo esc_html__( 'Got it', 'optinotify' ); ?>
				</button>
			</div>
		</div>
		<?php
	}

	/**
	 * Normalize configured topics into a sanitized `slug => label` map.
	 *
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return array<string, string>
	 */
	private static function normalize_topics( array $settings ): array {
		if ( ! isset( $settings['topics'] ) || ! is_array( $settings['topics'] ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $settings['topics'] as $slug => $label ) {
			if ( ! is_string( $slug ) || ! is_string( $label ) ) {
				continue;
			}
			$clean_slug  = sanitize_key( $slug );
			$clean_label = sanitize_text_field( $label );
			if ( '' === $clean_slug || '' === $clean_label ) {
				continue;
			}
			$normalized[ $clean_slug ] = $clean_label;
		}

		return $normalized;
	}

	/**
	 * Resolve the public notification icon URL from settings or the WordPress site icon.
	 *
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return string
	 */
	private static function resolve_notification_icon( array $settings ): string {
		$icon_url = '';
		if ( isset( $settings['notification_icon'] ) && is_string( $settings['notification_icon'] ) ) {
			$icon_url = esc_url_raw( $settings['notification_icon'] );
		}

		if ( '' === $icon_url && function_exists( 'get_site_icon_url' ) ) {
			$icon_url = esc_url_raw( (string) get_site_icon_url( 192 ) );
		}

		return $icon_url;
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
}
