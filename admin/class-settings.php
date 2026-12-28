<?php
/**
 * OptiNotify Admin Settings tabs, sanitization, and Firebase config parsing.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify\Admin;

use OptiNotify\Activator;
use OptiNotify\Crypto;
use OptiNotify\FCM_V1;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and persists all OptiNotify plugin settings across 5 tabbed sections.
 */
final class Settings {

	/**
	 * Option key for main plugin settings.
	 */
	public const OPTION_NAME = 'optinotify_settings';

	/**
	 * Option key for opt-in full data removal on plugin uninstall.
	 */
	public const UNINSTALL_OPTION = 'optinotify_delete_on_uninstall';

	/**
	 * Nonce action for saving settings.
	 */
	public const NONCE_ACTION = 'optinotify_save_settings';

	/**
	 * Nonce field name for saving settings.
	 */
	public const NONCE_FIELD = 'optinotify_settings_nonce';

	/**
	 * Public Firebase Web App configuration keys.
	 *
	 * @var array<int, string>
	 */
	private const FIREBASE_WEB_KEYS = array(
		'apiKey',
		'projectId',
		'messagingSenderId',
		'appId',
	);

	/**
	 * Allowed opt-in UX modes.
	 *
	 * @var array<int, string>
	 */
	private const OPTIN_MODES = array(
		'slide_in',
		'cold',
		'modal',
		'bell_only',
	);

	/**
	 * Supported automated trigger keys.
	 *
	 * @var array<int, string>
	 */
	private const TRIGGER_KEYS = array(
		'new_product',
		'sale_started',
		'back_in_stock',
		'price_drop',
		'new_post',
	);

	/**
	 * Parse a Firebase Web App config snippet (JSON or JS object literal) into its 4 public fields.
	 *
	 * @param string $snippet Raw JSON or `const firebaseConfig = { ... };` snippet.
	 * @return array<string, string> Associative array containing only extracted public fields.
	 */
	public static function parse_firebase_config_snippet( string $snippet ): array {
		$trimmed = trim( $snippet );
		if ( '' === $trimmed ) {
			return array();
		}

		$result = array();

		$decoded = json_decode( $trimmed, true );
		if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
			foreach ( self::FIREBASE_WEB_KEYS as $key ) {
				if ( isset( $decoded[ $key ] ) && is_scalar( $decoded[ $key ] ) ) {
					$value = sanitize_text_field( (string) $decoded[ $key ] );
					if ( '' !== $value ) {
						$result[ $key ] = $value;
					}
				}
			}
			return $result;
		}

		// Strip single-line and block comments before regex parsing JS object literals.
		$cleaned = preg_replace( '#/\*.*?\*/#s', '', $trimmed ) ?? $trimmed;
		$cleaned = preg_replace( '#^\s*//.*$#m', '', $cleaned ) ?? $cleaned;

		foreach ( self::FIREBASE_WEB_KEYS as $key ) {
			$pattern = '/(?:["\']?' . preg_quote( $key, '/' ) . '["\']?)\s*:\s*(?:"([^"]*)"|\'([^\']*)\')/';
			if ( 1 === preg_match( $pattern, $cleaned, $matches ) ) {
				$raw_value = ( isset( $matches[1] ) && '' !== $matches[1] ) ? $matches[1] : ( $matches[2] ?? '' );
				$value     = sanitize_text_field( $raw_value );
				if ( '' !== $value ) {
					$result[ $key ] = $value;
				}
			}
		}

		return $result;
	}

	/**
	 * Sanitize and clamp plugin settings, merging onto defaults and existing saved values.
	 *
	 * @param array<string, mixed> $input Raw settings input array.
	 * @return array<string, mixed> Sanitized canonical settings array.
	 */
	public static function sanitize_settings( array $input ): array {
		$defaults = Activator::get_default_settings();
		$existing = get_option( self::OPTION_NAME, array() );
		$base     = is_array( $existing ) ? array_replace_recursive( $defaults, $existing ) : $defaults;
		if ( is_array( $existing ) && array_key_exists( 'topics', $existing ) && is_array( $existing['topics'] ) ) {
			$base['topics'] = $existing['topics'];
		}
		$output = $base;

		if ( isset( $input['firebase_web_config'] ) && is_array( $input['firebase_web_config'] ) ) {
			$web_out = array();
			foreach ( self::FIREBASE_WEB_KEYS as $key ) {
				$raw             = $input['firebase_web_config'][ $key ] ?? ( $base['firebase_web_config'][ $key ] ?? '' );
				$web_out[ $key ] = is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
			}
			$output['firebase_web_config'] = $web_out;
		}

		if ( array_key_exists( 'vapid_public_key', $input ) ) {
			$output['vapid_public_key'] = is_scalar( $input['vapid_public_key'] )
				? sanitize_text_field( (string) $input['vapid_public_key'] )
				: '';
		}

		if ( isset( $input['topics'] ) && is_array( $input['topics'] ) ) {
			$topics = array();
			foreach ( $input['topics'] as $slug => $label ) {
				if ( is_array( $label ) ) {
					$raw_slug  = isset( $label['slug'] ) ? (string) $label['slug'] : '';
					$raw_label = isset( $label['label'] ) ? (string) $label['label'] : '';
				} else {
					$raw_slug  = (string) $slug;
					$raw_label = is_scalar( $label ) ? (string) $label : '';
				}
				$clean_slug  = sanitize_key( $raw_slug );
				$clean_label = sanitize_text_field( $raw_label );
				if ( '' !== $clean_slug && '' !== $clean_label ) {
					$topics[ $clean_slug ] = $clean_label;
				}
			}
			$output['topics'] = $topics;
		}

		if ( array_key_exists( 'optin_mode', $input ) ) {
			$mode                 = is_scalar( $input['optin_mode'] ) ? sanitize_key( (string) $input['optin_mode'] ) : 'slide_in';
			$output['optin_mode'] = in_array( $mode, self::OPTIN_MODES, true ) ? $mode : 'slide_in';
		}

		if ( array_key_exists( 'slide_in_delay', $input ) ) {
			$output['slide_in_delay'] = self::clamp_int( $input['slide_in_delay'], 0, 300, 5 );
		}

		if ( array_key_exists( 'slide_in_scroll', $input ) ) {
			$output['slide_in_scroll'] = self::clamp_int( $input['slide_in_scroll'], 0, 100, 30 );
		}

		if ( array_key_exists( 'slide_in_pageviews', $input ) ) {
			$output['slide_in_pageviews'] = self::clamp_int( $input['slide_in_pageviews'], 1, 20, 1 );
		}

		if ( array_key_exists( 'dismiss_cooldown_days', $input ) ) {
			$output['dismiss_cooldown_days'] = self::clamp_int( $input['dismiss_cooldown_days'], 1, 365, 7 );
		}

		$bool_fields = array(
			'ios_pwa_guide',
			'serve_manifest',
			'bell_in_nav',
			'behind_cloudflare',
		);
		foreach ( $bool_fields as $bool_key ) {
			if ( array_key_exists( $bool_key, $input ) ) {
				$output[ $bool_key ] = ! empty( $input[ $bool_key ] ) && '0' !== (string) $input[ $bool_key ];
			}
		}

		if ( array_key_exists( 'notification_icon', $input ) ) {
			$output['notification_icon'] = is_scalar( $input['notification_icon'] )
				? esc_url_raw( (string) $input['notification_icon'] )
				: '';
		}

		if ( array_key_exists( 'notification_badge', $input ) ) {
			$output['notification_badge'] = is_scalar( $input['notification_badge'] )
				? esc_url_raw( (string) $input['notification_badge'] )
				: '';
		}

		if ( array_key_exists( 'batch_size', $input ) ) {
			$output['batch_size'] = self::clamp_int( $input['batch_size'], 50, 100, 50 );
		}

		if ( array_key_exists( 'retention_days', $input ) ) {
			$output['retention_days'] = self::clamp_int( $input['retention_days'], 0, 3650, 90 );
		}

		if ( array_key_exists( 'attribution_window_days', $input ) ) {
			$output['attribution_window_days'] = self::clamp_int( $input['attribution_window_days'], 1, 90, 7 );
		} elseif ( array_key_exists( 'attribution_days', $input ) ) {
			$output['attribution_window_days'] = self::clamp_int( $input['attribution_days'], 1, 90, 7 );
		}

		if ( isset( $input['triggers'] ) && is_array( $input['triggers'] ) ) {
			$triggers = is_array( $base['triggers'] ) ? $base['triggers'] : $defaults['triggers'];
			foreach ( self::TRIGGER_KEYS as $trigger_key ) {
				if ( ! isset( $input['triggers'][ $trigger_key ] ) || ! is_array( $input['triggers'][ $trigger_key ] ) ) {
					continue;
				}
				$raw_trigger = $input['triggers'][ $trigger_key ];
				$cur_trigger = isset( $triggers[ $trigger_key ] ) && is_array( $triggers[ $trigger_key ] )
					? $triggers[ $trigger_key ]
					: $defaults['triggers'][ $trigger_key ];

				$entry = array(
					'enabled' => ! empty( $raw_trigger['enabled'] ) && '0' !== (string) $raw_trigger['enabled'],
					'title'   => array_key_exists( 'title', $raw_trigger ) && is_scalar( $raw_trigger['title'] )
						? sanitize_text_field( (string) $raw_trigger['title'] )
						: (string) ( $cur_trigger['title'] ?? '' ),
					'body'    => array_key_exists( 'body', $raw_trigger ) && is_scalar( $raw_trigger['body'] )
						? sanitize_textarea_field( (string) $raw_trigger['body'] )
						: (string) ( $cur_trigger['body'] ?? '' ),
				);

				if ( 'price_drop' === $trigger_key ) {
					$raw_pct              = $raw_trigger['min_percent'] ?? ( $cur_trigger['min_percent'] ?? 5 );
					$entry['min_percent'] = self::clamp_int( $raw_pct, 1, 99, 5 );
				}

				$triggers[ $trigger_key ] = $entry;
			}
			$output['triggers'] = $triggers;
		}

		return $output;
	}

	/**
	 * Determine whether the Service Account credential input should be locked read-only.
	 *
	 * @return bool True when credentials are supplied by wp-config.php constants.
	 */
	public static function is_credential_locked(): bool {
		$source = Crypto::get_credential_source();
		return in_array( $source, array( 'constant_path', 'constant_base64' ), true );
	}

	/**
	 * Check whether the Web Config projectId mismatches the Service Account project_id.
	 *
	 * @param array<string, mixed>|null $settings Optional settings override.
	 * @return bool True if both values exist and do not match.
	 */
	public static function has_project_id_mismatch( ?array $settings = null ): bool {
		$settings       = null !== $settings ? $settings : self::get_settings();
		$web_project_id = trim( (string) ( $settings['firebase_web_config']['projectId'] ?? '' ) );

		if ( '' === $web_project_id ) {
			return false;
		}

		$account = Crypto::get_service_account();
		if ( is_wp_error( $account ) ) {
			return false;
		}

		$sa_project_id = trim( (string) ( $account['project_id'] ?? '' ) );
		if ( '' === $sa_project_id ) {
			return false;
		}

		return $web_project_id !== $sa_project_id;
	}

	/**
	 * Handle settings form submissions.
	 *
	 * @return void
	 */
	public static function handle_save(): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to modify OptiNotify settings.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		$tab = isset( $_POST['optinotify_tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['optinotify_tab'] ) ) : 'firebase';
		if ( ! in_array( $tab, array( 'firebase', 'optin', 'topics', 'triggers', 'queue' ), true ) ) {
			$tab = 'firebase';
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized inside self::sanitize_settings().
		$raw_settings = isset( $_POST['optinotify_settings'] ) && is_array( $_POST['optinotify_settings'] ) ? wp_unslash( $_POST['optinotify_settings'] ) : array();

		if ( 'topics' === $tab && ! isset( $raw_settings['topics'] ) ) {
			$raw_settings['topics'] = array();
		}

		$sanitized = self::sanitize_settings( $raw_settings );
		update_option( self::OPTION_NAME, $sanitized );

		$error_message = '';

		if ( 'firebase' === $tab && ! self::is_credential_locked() ) {
			$uploaded_json = self::read_uploaded_service_account();
			if ( is_wp_error( $uploaded_json ) ) {
				$error_message = $uploaded_json->get_error_message();
			} else {
				$pasted_json = isset( $_POST['optinotify_service_account_json'] )
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as JSON inside Crypto::save_service_account().
					? trim( (string) wp_unslash( $_POST['optinotify_service_account_json'] ) )
					: '';

				$raw_json = '' !== $uploaded_json ? $uploaded_json : $pasted_json;
				if ( '' !== $raw_json ) {
					$saved = Crypto::save_service_account( $raw_json );
					if ( is_wp_error( $saved ) ) {
						$error_message = $saved->get_error_message();
					} else {
						FCM_V1::clear_token_cache();
					}
				}
			}
		}

		if ( 'queue' === $tab ) {
			$delete_on_uninstall = ! empty( $_POST[ self::UNINSTALL_OPTION ] ) && '0' !== sanitize_text_field( wp_unslash( (string) $_POST[ self::UNINSTALL_OPTION ] ) );
			update_option( self::UNINSTALL_OPTION, $delete_on_uninstall );
		}

		$redirect_url = admin_url( 'admin.php?page=' . Admin::SLUG_SETTINGS . '&tab=' . $tab );

		if ( '' !== $error_message ) {
			set_transient( 'optinotify_admin_error_' . get_current_user_id(), $error_message, 60 );
			$redirect_url = add_query_arg( 'optinotify_notice', 'error', $redirect_url );
		} else {
			$redirect_url = add_query_arg( 'optinotify_notice', 'saved', $redirect_url );
		}

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Render the tabbed OptiNotify settings screen.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		$tabs = array(
			'firebase' => __( 'Firebase', 'optinotify' ),
			'optin'    => __( 'Opt-In UX', 'optinotify' ),
			'topics'   => __( 'Topics', 'optinotify' ),
			'triggers' => __( 'Triggers', 'optinotify' ),
			'queue'    => __( 'Queue & Attribution', 'optinotify' ),
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector.
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'firebase';
		if ( ! array_key_exists( $active_tab, $tabs ) ) {
			$active_tab = 'firebase';
		}

		$settings = self::get_settings();
		?>
		<div class="wrap optinotify-wrap">
			<h1><?php esc_html_e( 'OptiNotify Settings', 'optinotify' ); ?></h1>

			<?php Admin::render_admin_notice(); ?>

			<nav class="nav-tab-wrapper optinotify-tabs" aria-label="<?php esc_attr_e( 'Settings Sections', 'optinotify' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<?php
					$url   = admin_url( 'admin.php?page=' . Admin::SLUG_SETTINGS . '&tab=' . $slug );
					$class = $slug === $active_tab ? 'nav-tab nav-tab-active' : 'nav-tab';
					?>
					<a href="<?php echo esc_url( $url ); ?>" class="<?php echo esc_attr( $class ); ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<form method="post" enctype="multipart/form-data" class="optinotify-settings-form">
				<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
				<input type="hidden" name="optinotify_tab" value="<?php echo esc_attr( $active_tab ); ?>" />

				<?php
				if ( 'firebase' === $active_tab ) {
					self::render_firebase_tab( $settings );
				} elseif ( 'optin' === $active_tab ) {
					self::render_optin_tab( $settings );
				} elseif ( 'topics' === $active_tab ) {
					self::render_topics_tab( $settings );
				} elseif ( 'triggers' === $active_tab ) {
					self::render_triggers_tab( $settings );
				} else {
					self::render_queue_tab( $settings );
				}

				submit_button( __( 'Save Settings', 'optinotify' ) );
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Retrieve merged plugin settings with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings(): array {
		$defaults = Activator::get_default_settings();
		$stored   = get_option( self::OPTION_NAME, array() );
		$merged   = is_array( $stored ) ? array_replace_recursive( $defaults, $stored ) : $defaults;
		if ( is_array( $stored ) && array_key_exists( 'topics', $stored ) && is_array( $stored['topics'] ) ) {
			$merged['topics'] = $stored['topics'];
		}
		return $merged;
	}

	/**
	 * Render the Firebase credentials and Web Config tab.
	 *
	 * @param array<string, mixed> $settings Current plugin settings.
	 * @return void
	 */
	private static function render_firebase_tab( array $settings ): void {
		$source     = Crypto::get_credential_source();
		$is_locked  = self::is_credential_locked();
		$account    = Crypto::get_service_account();
		$sa_project = ! is_wp_error( $account ) ? (string) ( $account['project_id'] ?? '' ) : '';
		$sa_email   = ! is_wp_error( $account ) ? (string) ( $account['client_email'] ?? '' ) : '';
		$web_config = is_array( $settings['firebase_web_config'] ?? null ) ? $settings['firebase_web_config'] : array();
		$mismatch   = self::has_project_id_mismatch( $settings );

		$source_labels       = array(
			'constant_path'   => __( 'wp-config.php (OPTINOTIFY_FCM_JSON_PATH)', 'optinotify' ),
			'constant_base64' => __( 'wp-config.php (OPTINOTIFY_FCM_JSON_BASE64)', 'optinotify' ),
			'database'        => __( 'Encrypted database option', 'optinotify' ),
			'none'            => __( 'Not configured', 'optinotify' ),
		);
		$badge_class         = 'none' === $source ? 'optinotify-badge-gray' : 'optinotify-badge-green';
		$is_fully_configured = 'none' !== $source
			&& '' !== trim( (string) ( $web_config['apiKey'] ?? '' ) )
			&& '' !== trim( (string) ( $web_config['projectId'] ?? '' ) )
			&& '' !== trim( (string) ( $web_config['messagingSenderId'] ?? '' ) )
			&& '' !== trim( (string) ( $web_config['appId'] ?? '' ) )
			&& '' !== trim( (string) ( $settings['vapid_public_key'] ?? '' ) );
		?>
		<div class="optinotify-card optinotify-setup-guide-card">
			<details class="optinotify-setup-guide"<?php echo $is_fully_configured ? '' : ' open="open"'; ?>>
				<summary>
					<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
					<?php esc_html_e( 'Need help? Step-by-step Firebase Setup Guide (Free, ~3 minutes)', 'optinotify' ); ?>
				</summary>
				<ol class="optinotify-setup-steps">
					<li>
						<strong><?php esc_html_e( 'Create a Free Firebase Project', 'optinotify' ); ?></strong>
						<p>
							<?php
							printf(
								/* translators: %s: Firebase Console link. */
								esc_html__( 'Open %s, click Add project, enter a project name, and finish the wizard. Google Analytics is optional. Web Push (FCM) is free on Firebase\'s Spark plan — no billing card is required.', 'optinotify' ),
								'<a href="' . esc_url( 'https://console.firebase.google.com/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Firebase Console', 'optinotify' ) . '</a>'
							);
							?>
						</p>
					</li>
					<li>
						<strong><?php esc_html_e( 'Get the Service Account JSON (Server Key)', 'optinotify' ); ?></strong>
						<p>
							<?php
							esc_html_e( 'Click the gear icon next to Project Overview → Project settings → Service accounts → Generate new private key → Generate key. Upload the downloaded .json file (or paste its contents) in the Firebase Service Account box below.', 'optinotify' );
							?>
						</p>
						<p class="description">
							<?php
							printf(
								/* translators: 1: OPTINOTIFY_FCM_JSON_PATH constant, 2: OPTINOTIFY_FCM_JSON_BASE64 constant. */
								esc_html__( 'Tip for advanced/VPS users: You can define %1$s (path outside public_html) or %2$s in wp-config.php instead of saving credentials in the database.', 'optinotify' ),
								'<code>OPTINOTIFY_FCM_JSON_PATH</code>',
								'<code>OPTINOTIFY_FCM_JSON_BASE64</code>'
							);
							?>
						</p>
					</li>
					<li>
						<strong><?php esc_html_e( 'Get the Web App Config (4 Public Fields)', 'optinotify' ); ?></strong>
						<p>
							<?php
							esc_html_e( 'Go to Project settings → General → scroll to Your apps → click the </> (Web) icon to register a web app (skip Firebase Hosting). Copy the firebaseConfig snippet, paste it into Auto-Parse Snippet below, and click Parse Snippet to fill apiKey, projectId, messagingSenderId, and appId automatically.', 'optinotify' );
							?>
						</p>
					</li>
					<li>
						<strong><?php esc_html_e( 'Generate the VAPID Public Key (Web Push Certificate)', 'optinotify' ); ?></strong>
						<p>
							<?php
							esc_html_e( 'Go to Project settings → Cloud Messaging → scroll to Web configuration → Web Push certificates → click Generate key pair. Copy the Key pair string into VAPID Public Key below, click Save Settings, and open OptiNotify → Diagnostics to verify the connection.', 'optinotify' );
							?>
						</p>
					</li>
				</ol>
			</details>
		</div>

		<?php if ( $mismatch ) : ?>
			<div class="notice notice-warning inline">
				<p>
					<?php
					printf(
						/* translators: 1: Web Config projectId, 2: Service Account project_id. */
						esc_html__( 'Warning: Firebase Web Config projectId (%1$s) does not match the Service Account project_id (%2$s). Push deliveries will fail until both belong to the same Firebase project.', 'optinotify' ),
						esc_html( (string) ( $web_config['projectId'] ?? '' ) ),
						esc_html( $sa_project )
					);
					?>
				</p>
			</div>
		<?php endif; ?>

		<div class="optinotify-card">
			<h2><?php esc_html_e( 'Firebase Service Account (FCM HTTP v1)', 'optinotify' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Credential source:', 'optinotify' ); ?>
				<span class="optinotify-badge <?php echo esc_attr( $badge_class ); ?>">
					<?php echo esc_html( $source_labels[ $source ] ?? $source ); ?>
				</span>
			</p>

			<?php if ( '' !== $sa_project ) : ?>
				<p class="description">
					<?php
					printf(
						/* translators: 1: Service Account project_id, 2: Service Account client_email. */
						esc_html__( 'Active project: %1$s (%2$s). Private keys are never displayed in the browser.', 'optinotify' ),
						esc_html( $sa_project ),
						esc_html( $sa_email )
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( $is_locked ) : ?>
				<div class="notice notice-info inline">
					<p><?php esc_html_e( 'Service Account credentials are locked read-only because they are defined in wp-config.php.', 'optinotify' ); ?></p>
				</div>
			<?php endif; ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="optinotify-sa-file"><?php esc_html_e( 'Upload JSON File', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="file" id="optinotify-sa-file" name="optinotify_service_account_file" accept=".json,application/json" <?php disabled( $is_locked ); ?> />
						<p class="description"><?php esc_html_e( 'Upload your Firebase Service Account JSON key file. Saving replaces existing credentials and clears the OAuth token cache.', 'optinotify' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="optinotify-sa-json"><?php esc_html_e( 'Or Paste Service Account JSON', 'optinotify' ); ?></label>
					</th>
					<td>
						<textarea id="optinotify-sa-json" name="optinotify_service_account_json" rows="6" class="large-text code" placeholder="<?php esc_attr_e( 'Leave blank to keep existing credentials.', 'optinotify' ); ?>" <?php disabled( $is_locked ); ?> <?php echo $is_locked ? 'readonly="readonly"' : ''; ?>></textarea>
						<p class="description"><?php esc_html_e( 'Stored encrypted at rest (libsodium / AES-256-GCM) in a non-autoloaded option. This field is always cleared after saving.', 'optinotify' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<div class="optinotify-card">
			<h2><?php esc_html_e( 'Firebase Web App Config (Public)', 'optinotify' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="optinotify-firebase-snippet"><?php esc_html_e( 'Auto-Parse Snippet', 'optinotify' ); ?></label>
					</th>
					<td>
						<textarea id="optinotify-firebase-snippet" rows="5" class="large-text code" placeholder="const firebaseConfig = { apiKey: &quot;...&quot;, projectId: &quot;...&quot;, messagingSenderId: &quot;...&quot;, appId: &quot;...&quot; };"></textarea>
						<p>
							<button type="button" class="button button-secondary" id="optinotify-parse-snippet">
								<?php esc_html_e( 'Parse Snippet', 'optinotify' ); ?>
							</button>
							<span id="optinotify-parse-status" class="optinotify-inline-status" role="status" aria-live="polite"></span>
						</p>
						<p class="description"><?php esc_html_e( 'Paste either the JSON object or JavaScript snippet from Firebase Console to populate the 4 public fields below.', 'optinotify' ); ?></p>
					</td>
				</tr>
				<?php
				$field_labels = array(
					'apiKey'            => __( 'apiKey', 'optinotify' ),
					'projectId'         => __( 'projectId', 'optinotify' ),
					'messagingSenderId' => __( 'messagingSenderId', 'optinotify' ),
					'appId'             => __( 'appId', 'optinotify' ),
				);
				foreach ( $field_labels as $key => $label ) :
					$input_id = 'optinotify-fb-' . $key;
					$value    = (string) ( $web_config[ $key ] ?? '' );
					?>
					<tr>
						<th scope="row">
							<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $label ); ?></label>
						</th>
						<td>
							<input type="text" id="<?php echo esc_attr( $input_id ); ?>" name="optinotify_settings[firebase_web_config][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>" class="regular-text code" data-firebase-field="<?php echo esc_attr( $key ); ?>" />
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row">
						<label for="optinotify-vapid-key"><?php esc_html_e( 'VAPID Public Key', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="text" id="optinotify-vapid-key" name="optinotify_settings[vapid_public_key]" value="<?php echo esc_attr( (string) ( $settings['vapid_public_key'] ?? '' ) ); ?>" class="large-text code" />
						<p class="description"><?php esc_html_e( 'Found in Firebase Console → Project Settings → Cloud Messaging → Web Push certificates.', 'optinotify' ); ?></p>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the Opt-In UX configuration tab.
	 *
	 * @param array<string, mixed> $settings Current plugin settings.
	 * @return void
	 */
	private static function render_optin_tab( array $settings ): void {
		$mode = (string) ( $settings['optin_mode'] ?? 'slide_in' );
		?>
		<div class="optinotify-card">
			<h2><?php esc_html_e( 'Opt-In Experience', 'optinotify' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="optinotify-optin-mode"><?php esc_html_e( 'Prompt Mode', 'optinotify' ); ?></label>
					</th>
					<td>
						<select id="optinotify-optin-mode" name="optinotify_settings[optin_mode]">
							<option value="slide_in" <?php selected( $mode, 'slide_in' ); ?>><?php esc_html_e( 'Slide-In Pre-Prompt (Recommended)', 'optinotify' ); ?></option>
							<option value="modal" <?php selected( $mode, 'modal' ); ?>><?php esc_html_e( 'Centered Modal Pre-Prompt', 'optinotify' ); ?></option>
							<option value="bell_only" <?php selected( $mode, 'bell_only' ); ?>><?php esc_html_e( 'Bell Widget Only (No Auto Prompt)', 'optinotify' ); ?></option>
							<option value="cold" <?php selected( $mode, 'cold' ); ?>><?php esc_html_e( 'Cold Native Browser Prompt', 'optinotify' ); ?></option>
						</select>
						<div id="optinotify-cold-warning" class="optinotify-warning-badge" <?php echo 'cold' === $mode ? '' : 'hidden="hidden"'; ?>>
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<span><?php esc_html_e( 'Warning: Cold Prompt triggers the native browser permission dialog immediately, which typically lowers conversion rates and risks automatic browser permission throttling or quiet-UI blocking.', 'optinotify' ); ?></span>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="optinotify-slide-delay"><?php esc_html_e( 'Slide-In Delay (seconds)', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="number" id="optinotify-slide-delay" name="optinotify_settings[slide_in_delay]" value="<?php echo esc_attr( (string) ( $settings['slide_in_delay'] ?? 5 ) ); ?>" min="0" max="300" class="small-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="optinotify-slide-scroll"><?php esc_html_e( 'Scroll Threshold (%)', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="number" id="optinotify-slide-scroll" name="optinotify_settings[slide_in_scroll]" value="<?php echo esc_attr( (string) ( $settings['slide_in_scroll'] ?? 30 ) ); ?>" min="0" max="100" class="small-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="optinotify-slide-pageviews"><?php esc_html_e( 'Minimum Pageviews', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="number" id="optinotify-slide-pageviews" name="optinotify_settings[slide_in_pageviews]" value="<?php echo esc_attr( (string) ( $settings['slide_in_pageviews'] ?? 1 ) ); ?>" min="1" max="20" class="small-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="optinotify-cooldown"><?php esc_html_e( 'Dismiss Cooldown (days)', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="number" id="optinotify-cooldown" name="optinotify_settings[dismiss_cooldown_days]" value="<?php echo esc_attr( (string) ( $settings['dismiss_cooldown_days'] ?? 7 ) ); ?>" min="1" max="365" class="small-text" />
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'iOS Safari & PWA', 'optinotify' ); ?></th>
					<td>
						<input type="hidden" name="optinotify_settings[ios_pwa_guide]" value="0" />
						<label>
							<input type="checkbox" name="optinotify_settings[ios_pwa_guide]" value="1" <?php checked( ! empty( $settings['ios_pwa_guide'] ) ); ?> />
							<?php esc_html_e( 'Show "Add to Home Screen" guide for non-installed iOS Safari visitors', 'optinotify' ); ?>
						</label>
						<br />
						<input type="hidden" name="optinotify_settings[serve_manifest]" value="0" />
						<label>
							<input type="checkbox" name="optinotify_settings[serve_manifest]" value="1" <?php checked( ! empty( $settings['serve_manifest'] ) ); ?> />
							<?php esc_html_e( 'Serve built-in Web App Manifest (/optinotify-manifest.json) for iOS web push', 'optinotify' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Navigation Bell', 'optinotify' ); ?></th>
					<td>
						<input type="hidden" name="optinotify_settings[bell_in_nav]" value="0" />
						<label>
							<input type="checkbox" name="optinotify_settings[bell_in_nav]" value="1" <?php checked( ! empty( $settings['bell_in_nav'] ) ); ?> />
							<?php esc_html_e( 'Append notification bell icon to primary navigation menu', 'optinotify' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="optinotify-notif-icon"><?php esc_html_e( 'Default Notification Icon', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="url" id="optinotify-notif-icon" name="optinotify_settings[notification_icon]" value="<?php echo esc_attr( (string) ( $settings['notification_icon'] ?? '' ) ); ?>" class="regular-text" />
						<button type="button" class="button optinotify-media-btn" data-target="#optinotify-notif-icon"><?php esc_html_e( 'Choose Image', 'optinotify' ); ?></button>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="optinotify-notif-badge"><?php esc_html_e( 'Default Notification Badge', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="url" id="optinotify-notif-badge" name="optinotify_settings[notification_badge]" value="<?php echo esc_attr( (string) ( $settings['notification_badge'] ?? '' ) ); ?>" class="regular-text" />
						<button type="button" class="button optinotify-media-btn" data-target="#optinotify-notif-badge"><?php esc_html_e( 'Choose Image', 'optinotify' ); ?></button>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the subscriber Topics management tab.
	 *
	 * @param array<string, mixed> $settings Current plugin settings.
	 * @return void
	 */
	private static function render_topics_tab( array $settings ): void {
		$topics = is_array( $settings['topics'] ?? null ) ? $settings['topics'] : array();
		?>
		<div class="optinotify-card">
			<h2><?php esc_html_e( 'Subscription Topics', 'optinotify' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Define optional topics visitors can subscribe to and campaigns can target.', 'optinotify' ); ?></p>

			<table class="widefat striped optinotify-topics-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Slug', 'optinotify' ); ?></th>
						<th><?php esc_html_e( 'Label', 'optinotify' ); ?></th>
						<th class="optinotify-col-actions"><?php esc_html_e( 'Action', 'optinotify' ); ?></th>
					</tr>
				</thead>
				<tbody id="optinotify-topics-rows">
					<?php
					$row_index = 0;
					foreach ( $topics as $slug => $label ) :
						?>
						<tr>
							<td>
								<input type="text" name="optinotify_settings[topics][<?php echo esc_attr( (string) $row_index ); ?>][slug]" value="<?php echo esc_attr( (string) $slug ); ?>" class="regular-text code" />
							</td>
							<td>
								<input type="text" name="optinotify_settings[topics][<?php echo esc_attr( (string) $row_index ); ?>][label]" value="<?php echo esc_attr( (string) $label ); ?>" class="regular-text" />
							</td>
							<td>
								<button type="button" class="button button-link-delete optinotify-remove-topic"><?php esc_html_e( 'Remove', 'optinotify' ); ?></button>
							</td>
						</tr>
						<?php
						++$row_index;
					endforeach;
					?>
				</tbody>
			</table>
			<p>
				<button type="button" class="button button-secondary" id="optinotify-add-topic" data-next-index="<?php echo esc_attr( (string) $row_index ); ?>">
					<?php esc_html_e( 'Add Topic', 'optinotify' ); ?>
				</button>
			</p>
		</div>
		<?php
	}

	/**
	 * Render the automated WordPress/WooCommerce Triggers tab.
	 *
	 * @param array<string, mixed> $settings Current plugin settings.
	 * @return void
	 */
	private static function render_triggers_tab( array $settings ): void {
		$triggers = is_array( $settings['triggers'] ?? null ) ? $settings['triggers'] : array();
		$meta     = array(
			'new_product'   => __( 'New WooCommerce Product', 'optinotify' ),
			'sale_started'  => __( 'Product Sale Started', 'optinotify' ),
			'back_in_stock' => __( 'Product Back in Stock', 'optinotify' ),
			'price_drop'    => __( 'Product Price Drop', 'optinotify' ),
			'new_post'      => __( 'New Blog Post', 'optinotify' ),
		);
		?>
		<div class="optinotify-card">
			<h2><?php esc_html_e( 'Automated Triggers', 'optinotify' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Available placeholders: {title}, {price}, {sale_price}, {discount_pct}, {site_name}', 'optinotify' ); ?>
			</p>

			<?php foreach ( $meta as $key => $heading ) : ?>
				<?php
				$trigger = is_array( $triggers[ $key ] ?? null ) ? $triggers[ $key ] : array();
				?>
				<div class="optinotify-trigger-block">
					<h3>
						<input type="hidden" name="optinotify_settings[triggers][<?php echo esc_attr( $key ); ?>][enabled]" value="0" />
						<label>
							<input type="checkbox" name="optinotify_settings[triggers][<?php echo esc_attr( $key ); ?>][enabled]" value="1" <?php checked( ! empty( $trigger['enabled'] ) ); ?> />
							<?php echo esc_html( $heading ); ?>
						</label>
					</h3>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="optinotify-trigger-title-<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Title Template', 'optinotify' ); ?></label>
							</th>
							<td>
								<input type="text" id="optinotify-trigger-title-<?php echo esc_attr( $key ); ?>" name="optinotify_settings[triggers][<?php echo esc_attr( $key ); ?>][title]" value="<?php echo esc_attr( (string) ( $trigger['title'] ?? '' ) ); ?>" class="large-text" />
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="optinotify-trigger-body-<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Body Template', 'optinotify' ); ?></label>
							</th>
							<td>
								<textarea id="optinotify-trigger-body-<?php echo esc_attr( $key ); ?>" name="optinotify_settings[triggers][<?php echo esc_attr( $key ); ?>][body]" rows="2" class="large-text"><?php echo esc_textarea( (string) ( $trigger['body'] ?? '' ) ); ?></textarea>
							</td>
						</tr>
						<?php if ( 'price_drop' === $key ) : ?>
							<tr>
								<th scope="row">
									<label for="optinotify-trigger-min-pct"><?php esc_html_e( 'Minimum Drop (%)', 'optinotify' ); ?></label>
								</th>
								<td>
									<input type="number" id="optinotify-trigger-min-pct" name="optinotify_settings[triggers][price_drop][min_percent]" value="<?php echo esc_attr( (string) ( $trigger['min_percent'] ?? 5 ) ); ?>" min="1" max="99" class="small-text" />
								</td>
							</tr>
						<?php endif; ?>
					</table>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Render the Queue, Attribution, Retention & Uninstall tab.
	 *
	 * @param array<string, mixed> $settings Current plugin settings.
	 * @return void
	 */
	private static function render_queue_tab( array $settings ): void {
		$delete_on_uninstall = (bool) get_option( self::UNINSTALL_OPTION, false );
		?>
		<div class="optinotify-card">
			<h2><?php esc_html_e( 'Queue & Attribution', 'optinotify' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="optinotify-batch-size"><?php esc_html_e( 'Batch Size', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="number" id="optinotify-batch-size" name="optinotify_settings[batch_size]" value="<?php echo esc_attr( (string) ( $settings['batch_size'] ?? 50 ) ); ?>" min="50" max="100" class="small-text" />
						<p class="description"><?php esc_html_e( 'Subscribers processed per background batch (50–100).', 'optinotify' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="optinotify-attribution-days"><?php esc_html_e( 'Attribution Window (days)', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="number" id="optinotify-attribution-days" name="optinotify_settings[attribution_window_days]" value="<?php echo esc_attr( (string) ( $settings['attribution_window_days'] ?? 7 ) ); ?>" min="1" max="90" class="small-text" />
						<p class="description"><?php esc_html_e( 'Window for attributing WooCommerce orders to notification clicks (1–90 days, default 7).', 'optinotify' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="optinotify-retention-days"><?php esc_html_e( 'Event Retention (days)', 'optinotify' ); ?></label>
					</th>
					<td>
						<input type="number" id="optinotify-retention-days" name="optinotify_settings[retention_days]" value="<?php echo esc_attr( (string) ( $settings['retention_days'] ?? 90 ) ); ?>" min="0" max="3650" class="small-text" />
						<p class="description"><?php esc_html_e( 'Days to keep detailed event logs before automatic daily purge (0 disables purging, default 90).', 'optinotify' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Behind Cloudflare', 'optinotify' ); ?></th>
					<td>
						<input type="hidden" name="optinotify_settings[behind_cloudflare]" value="0" />
						<label>
							<input type="checkbox" name="optinotify_settings[behind_cloudflare]" value="1" <?php checked( ! empty( $settings['behind_cloudflare'] ) ); ?> />
							<?php esc_html_e( 'Trust CF-Connecting-IP header for REST API rate limiting', 'optinotify' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Delete Data on Uninstall', 'optinotify' ); ?></th>
					<td>
						<input type="hidden" name="<?php echo esc_attr( self::UNINSTALL_OPTION ); ?>" value="0" />
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::UNINSTALL_OPTION ); ?>" value="1" <?php checked( $delete_on_uninstall ); ?> />
							<?php esc_html_e( 'Remove all OptiNotify database tables, options, and encrypted credentials when uninstalling the plugin', 'optinotify' ); ?>
						</label>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Read uploaded Service Account JSON file contents if provided.
	 *
	 * Ignores UPLOAD_ERR_NO_FILE (no file chosen) and returns WP_Error for upload errors,
	 * empty files, oversized files (> 64 KB), or unreadable/unverified uploads.
	 *
	 * @return string|\WP_Error File contents, empty string when no file uploaded, or WP_Error on failure.
	 */
	public static function read_uploaded_service_account(): string|\WP_Error {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by check_admin_referer() in handle_save().
		if ( ! isset( $_FILES['optinotify_service_account_file'] ) || ! is_array( $_FILES['optinotify_service_account_file'] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in handle_save(); validated via upload error/size and JSON parser.
		$file  = $_FILES['optinotify_service_account_file'];
		$error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;

		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return '';
		}

		if ( UPLOAD_ERR_OK !== $error ) {
			return new \WP_Error(
				'optinotify_upload_failed',
				sprintf(
					/* translators: %d: PHP file upload error code. */
					__( 'Service Account JSON file upload failed (error code %d).', 'optinotify' ),
					$error
				)
			);
		}

		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		if ( $size <= 0 ) {
			return new \WP_Error(
				'optinotify_upload_empty',
				__( 'Uploaded Service Account JSON file is empty.', 'optinotify' )
			);
		}

		if ( $size > 65536 ) {
			return new \WP_Error(
				'optinotify_upload_too_large',
				__( 'Uploaded Service Account JSON file exceeds the 64 KB size limit.', 'optinotify' )
			);
		}

		$tmp_name = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			return new \WP_Error(
				'optinotify_upload_invalid',
				__( 'Uploaded Service Account JSON file could not be verified.', 'optinotify' )
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading uploaded temporary JSON file.
		$content = file_get_contents( $tmp_name );
		if ( false === $content ) {
			return new \WP_Error(
				'optinotify_upload_unreadable',
				__( 'Uploaded Service Account JSON file could not be read.', 'optinotify' )
			);
		}

		return trim( $content );
	}

	/**
	 * Clamp an arbitrary scalar value into an integer range.
	 *
	 * @param mixed $value         Input value.
	 * @param int   $min           Minimum allowed value.
	 * @param int   $max           Maximum allowed value.
	 * @param int   $default_value Default when non-scalar.
	 * @return int
	 */
	private static function clamp_int( mixed $value, int $min, int $max, int $default_value ): int {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
			return $default_value;
		}
		return max( $min, min( $max, (int) $value ) );
	}
}
