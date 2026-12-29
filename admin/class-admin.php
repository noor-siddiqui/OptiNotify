<?php
/**
 * OptiNotify WordPress Admin menu, screen routing, and asset loader.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the OptiNotify admin menu hierarchy and scopes admin asset loading.
 */
final class Admin {

	/**
	 * Top-level menu slug (Campaigns list).
	 */
	public const MENU_SLUG = 'optinotify';

	/**
	 * Submenu slug for the New / Edit Campaign composer.
	 */
	public const SLUG_NEW_CAMPAIGN = 'optinotify-new-campaign';

	/**
	 * Submenu slug for Analytics.
	 */
	public const SLUG_ANALYTICS = 'optinotify-analytics';

	/**
	 * Submenu slug for Diagnostics.
	 */
	public const SLUG_DIAGNOSTICS = 'optinotify-diagnostics';

	/**
	 * Submenu slug for Settings.
	 */
	public const SLUG_SETTINGS = 'optinotify-settings';

	/**
	 * Script handle for the admin JavaScript file.
	 */
	public const SCRIPT_HANDLE = 'optinotify-admin';

	/**
	 * Stylesheet handle for the admin CSS file.
	 */
	public const STYLE_HANDLE = 'optinotify-admin';

	/**
	 * Register WordPress admin hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_init', array( Settings::class, 'handle_save' ) );
		add_action( 'admin_init', array( Composer::class, 'handle_post_action' ) );
		add_action( 'admin_init', array( Campaigns_Table::class, 'handle_row_action' ) );
	}

	/**
	 * Return a base64-encoded monochrome SVG data URI for the admin menu icon.
	 *
	 * Falls back to dashicons-megaphone if the bundled SVG cannot be read.
	 *
	 * @return string
	 */
	public static function get_menu_icon(): string {
		static $icon_data = null;
		if ( null !== $icon_data ) {
			return $icon_data;
		}

		$icon_path = OPTINOTIFY_DIR . 'assets/img/menu_icon.svg';
		if ( is_readable( $icon_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local bundled SVG icon for admin menu.
			$svg = file_get_contents( $icon_path );
			if ( is_string( $svg ) && '' !== trim( $svg ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required data URI encoding for WordPress menu SVG icon.
				$icon_data = 'data:image/svg+xml;base64,' . base64_encode( $svg );
				return $icon_data;
			}
		}

		$icon_data = 'dashicons-megaphone';
		return $icon_data;
	}

	/**
	 * Register the top-level OptiNotify menu and all submenus.
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		add_menu_page(
			__( 'OptiNotify', 'optinotify' ),
			__( 'OptiNotify', 'optinotify' ),
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'render_campaigns_page' ),
			self::get_menu_icon(),
			56
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Campaigns', 'optinotify' ),
			__( 'Campaigns', 'optinotify' ),
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'render_campaigns_page' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'New Campaign', 'optinotify' ),
			__( 'New Campaign', 'optinotify' ),
			'manage_options',
			self::SLUG_NEW_CAMPAIGN,
			array( __CLASS__, 'render_composer_page' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Analytics', 'optinotify' ),
			__( 'Analytics', 'optinotify' ),
			'manage_options',
			self::SLUG_ANALYTICS,
			array( __CLASS__, 'render_analytics_page' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Diagnostics', 'optinotify' ),
			__( 'Diagnostics', 'optinotify' ),
			'manage_options',
			self::SLUG_DIAGNOSTICS,
			array( __CLASS__, 'render_diagnostics_page' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', 'optinotify' ),
			__( 'Settings', 'optinotify' ),
			'manage_options',
			self::SLUG_SETTINGS,
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Determine whether the given admin hook suffix belongs to an OptiNotify screen.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return bool
	 */
	public static function is_optinotify_screen( string $hook_suffix ): bool {
		if ( '' === $hook_suffix ) {
			return false;
		}

		$exact = 'toplevel_page_' . self::MENU_SLUG;
		if ( $exact === $hook_suffix ) {
			return true;
		}

		$slugs = array(
			self::MENU_SLUG,
			self::SLUG_NEW_CAMPAIGN,
			self::SLUG_ANALYTICS,
			self::SLUG_DIAGNOSTICS,
			self::SLUG_SETTINGS,
		);

		foreach ( $slugs as $slug ) {
			if ( str_ends_with( $hook_suffix, '_page_' . $slug ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Enqueue media uploader, admin script, and admin stylesheet only on OptiNotify screens.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( ! self::is_optinotify_screen( $hook_suffix ) ) {
			return;
		}

		if ( function_exists( 'wp_enqueue_media' ) ) {
			wp_enqueue_media();
		}

		$css_path = OPTINOTIFY_DIR . 'assets/css/optinotify-admin.css';
		$js_path  = OPTINOTIFY_DIR . 'assets/js/optinotify-admin.js';
		$css_ver  = file_exists( $css_path ) ? OPTINOTIFY_VERSION . '.' . (string) filemtime( $css_path ) : OPTINOTIFY_VERSION;
		$js_ver   = file_exists( $js_path ) ? OPTINOTIFY_VERSION . '.' . (string) filemtime( $js_path ) : OPTINOTIFY_VERSION;

		wp_enqueue_style(
			self::STYLE_HANDLE,
			OPTINOTIFY_URL . 'assets/css/optinotify-admin.css',
			array(),
			$css_ver
		);

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			OPTINOTIFY_URL . 'assets/js/optinotify-admin.js',
			array(),
			$js_ver,
			true
		);

		$parsed_home = wp_parse_url( home_url( '/' ) );
		$site_domain = is_array( $parsed_home ) && ! empty( $parsed_home['host'] )
			? (string) $parsed_home['host']
			: 'example.com';

		wp_localize_script(
			self::SCRIPT_HANDLE,
			'optiNotifyAdmin',
			array(
				'restUrl'    => esc_url_raw( rest_url( 'optinotify/v1/' ) ),
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'siteName'   => get_bloginfo( 'name' ),
				'siteDomain' => $site_domain,
				'siteIcon'   => get_site_icon_url( 192 ),
				'i18n'       => array(
					'selectImage'        => __( 'Select Image', 'optinotify' ),
					'useImage'           => __( 'Use This Image', 'optinotify' ),
					'parsedOk'           => __( 'Firebase Web Config fields populated from snippet.', 'optinotify' ),
					'parsedEmpty'        => __( 'Could not find apiKey, projectId, messagingSenderId, or appId in the snippet.', 'optinotify' ),
					'testSending'        => __( 'Sending test notification…', 'optinotify' ),
					'testSent'           => __( 'Test notification accepted by FCM.', 'optinotify' ),
					'testError'          => __( 'Failed to send test notification.', 'optinotify' ),
					'testMissingInput'   => __( 'Please enter a device FCM token, title, and body first.', 'optinotify' ),
					'tokenFilled'        => __( 'Browser FCM token loaded from this device.', 'optinotify' ),
					'tokenChecking'      => __( 'Checking for your subscribed device token…', 'optinotify' ),
					'tokenFilledAccount' => __( 'Loaded FCM token from your subscribed admin account.', 'optinotify' ),
					'tokenMissing'       => __( 'No FCM token found in this browser or your admin account yet. Subscribe on your site frontend first — if you already clicked Allow, open DevTools Console to check for [OptiNotify] errors or run OptiNotify → Diagnostics.', 'optinotify' ),
					'removeLabel'        => __( 'Remove', 'optinotify' ),
					'slugPlaceholder'    => __( 'topic_slug', 'optinotify' ),
					'labelPlaceholder'   => __( 'Topic Label', 'optinotify' ),
					'confirmCancel'      => __( 'Are you sure you want to cancel this campaign?', 'optinotify' ),
				),
			)
		);
	}

	/**
	 * Render the Campaigns list table screen.
	 *
	 * @return void
	 */
	public static function render_campaigns_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		$table = new Campaigns_Table();
		$table->prepare_items();

		$new_url = admin_url( 'admin.php?page=' . self::SLUG_NEW_CAMPAIGN );
		?>
		<div class="wrap optinotify-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'OptiNotify Campaigns', 'optinotify' ); ?></h1>
			<a href="<?php echo esc_url( $new_url ); ?>" class="page-title-action">
				<?php esc_html_e( 'New Campaign', 'optinotify' ); ?>
			</a>
			<hr class="wp-header-end" />

			<?php self::render_admin_notice(); ?>

			<?php $table->views(); ?>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render the New / Edit Campaign composer screen.
	 *
	 * @return void
	 */
	public static function render_composer_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		Composer::render_page();
	}

	/**
	 * Render the Analytics screen, delegating to Task 11's Analytics_Page when available.
	 *
	 * @return void
	 */
	public static function render_analytics_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		if ( class_exists( Analytics_Page::class ) && method_exists( Analytics_Page::class, 'render' ) ) {
			Analytics_Page::render();
			return;
		}
		?>
		<div class="wrap optinotify-wrap">
			<h1><?php esc_html_e( 'OptiNotify Analytics', 'optinotify' ); ?></h1>
			<div class="notice notice-info inline">
				<p><?php esc_html_e( 'The Analytics dashboard module is not yet loaded.', 'optinotify' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Diagnostics screen, delegating to Task 11's Diagnostics_Page when available.
	 *
	 * @return void
	 */
	public static function render_diagnostics_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		if ( class_exists( Diagnostics_Page::class ) && method_exists( Diagnostics_Page::class, 'render' ) ) {
			Diagnostics_Page::render();
			return;
		}
		?>
		<div class="wrap optinotify-wrap">
			<h1><?php esc_html_e( 'OptiNotify Diagnostics', 'optinotify' ); ?></h1>
			<div class="notice notice-info inline">
				<p><?php esc_html_e( 'The Diagnostics module is not yet loaded.', 'optinotify' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Settings screen.
	 *
	 * @return void
	 */
	public static function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		Settings::render_page();
	}

	/**
	 * Render transient- or query-parameter-backed admin notices on OptiNotify screens.
	 *
	 * @return void
	 */
	public static function render_admin_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice code after redirect.
		$notice = isset( $_GET['optinotify_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['optinotify_notice'] ) ) : '';
		if ( '' === $notice ) {
			return;
		}

		$messages = array(
			'saved'         => array( 'success', __( 'Settings saved.', 'optinotify' ) ),
			'draft_saved'   => array( 'success', __( 'Campaign draft saved.', 'optinotify' ) ),
			'scheduled'     => array( 'success', __( 'Campaign scheduled for background delivery.', 'optinotify' ) ),
			'queued'        => array( 'success', __( 'Campaign queued for immediate delivery.', 'optinotify' ) ),
			'paused'        => array( 'success', __( 'Campaign paused.', 'optinotify' ) ),
			'resumed'       => array( 'success', __( 'Campaign resumed.', 'optinotify' ) ),
			'cancelled'     => array( 'success', __( 'Campaign cancelled.', 'optinotify' ) ),
			'action_failed' => array( 'error', __( 'Unable to perform that campaign action.', 'optinotify' ) ),
			'error'         => array( 'error', __( 'An error occurred while saving.', 'optinotify' ) ),
		);

		$user_error_key = 'optinotify_admin_error_' . get_current_user_id();
		$custom_error   = get_transient( $user_error_key );
		if ( is_string( $custom_error ) && '' !== $custom_error ) {
			delete_transient( $user_error_key );
			?>
			<div class="notice notice-error is-dismissible">
				<p><?php echo esc_html( $custom_error ); ?></p>
			</div>
			<?php
			return;
		}

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		list( $type, $text ) = $messages[ $notice ];
		$css_class           = 'error' === $type ? 'notice-error' : 'notice-success';
		?>
		<div class="notice <?php echo esc_attr( $css_class ); ?> is-dismissible">
			<p><?php echo esc_html( $text ); ?></p>
		</div>
		<?php
	}
}
