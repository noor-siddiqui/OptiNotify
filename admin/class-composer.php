<?php
/**
 * OptiNotify Campaign Composer, UTM builder, and live notification previews.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify\Admin;

use OptiNotify\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles campaign creation/editing, UTM URL construction, queueing, and preview rendering.
 */
final class Composer {

	/**
	 * Nonce action for campaign composer form submissions.
	 */
	public const NONCE_ACTION = 'optinotify_save_campaign';

	/**
	 * Nonce field name for campaign composer forms.
	 */
	public const NONCE_FIELD = 'optinotify_campaign_nonce';

	/**
	 * Campaign statuses that remain editable in the composer.
	 *
	 * @var array<int, string>
	 */
	private const EDITABLE_STATUSES = array(
		'draft',
		'scheduled',
		'paused',
	);

	/**
	 * Append OptiNotify UTM tracking parameters to a valid HTTP(S) URL, preserving query args and fragments.
	 *
	 * @param string $url          Destination URL.
	 * @param string $utm_campaign Optional campaign slug.
	 * @return string URL with UTM query parameters, or empty string if input URL is invalid.
	 */
	public static function build_target_url_with_utm( string $url, string $utm_campaign ): string {
		$clean_url = esc_url_raw( trim( $url ) );
		if ( '' === $clean_url || ! preg_match( '#^https?://#i', $clean_url ) ) {
			return '';
		}

		$fragment = '';
		$hash_pos = strpos( $clean_url, '#' );
		if ( false !== $hash_pos ) {
			$fragment  = substr( $clean_url, $hash_pos );
			$clean_url = substr( $clean_url, 0, $hash_pos );
		}

		$utm_params = array(
			'utm_source' => 'optinotify',
			'utm_medium' => 'webpush',
		);

		$campaign_slug = self::sanitize_utm_slug( $utm_campaign );
		if ( '' !== $campaign_slug ) {
			$utm_params['utm_campaign'] = $campaign_slug;
		}

		return add_query_arg( $utm_params, $clean_url ) . $fragment;
	}

	/**
	 * Validate, sanitize, and insert or update a campaign row.
	 *
	 * @param array<string, mixed> $data    Campaign fields.
	 * @param int                  $user_id Author user ID.
	 * @return int|\WP_Error Saved campaign ID on success, or WP_Error on validation/DB error.
	 */
	public static function save_campaign( array $data, int $user_id ): int|\WP_Error {
		global $wpdb;

		$title        = sanitize_text_field( (string) ( $data['title'] ?? '' ) );
		$body         = sanitize_textarea_field( (string) ( $data['body'] ?? '' ) );
		$image_url    = esc_url_raw( (string) ( $data['image_url'] ?? '' ) );
		$raw_url      = (string) ( $data['target_url'] ?? '' );
		$utm_campaign = self::sanitize_utm_slug( (string) ( $data['utm_campaign'] ?? '' ) );
		$target_url   = self::build_target_url_with_utm( $raw_url, $utm_campaign );

		if ( '' === $title ) {
			return new \WP_Error( 'optinotify_invalid_title', __( 'Campaign title is required.', 'optinotify' ) );
		}

		if ( '' === $body ) {
			return new \WP_Error( 'optinotify_invalid_body', __( 'Campaign body message is required.', 'optinotify' ) );
		}

		if ( '' === $target_url ) {
			return new \WP_Error( 'optinotify_invalid_url', __( 'A valid HTTP or HTTPS target URL is required.', 'optinotify' ) );
		}

		$topics = array();
		if ( isset( $data['target_topics'] ) && is_array( $data['target_topics'] ) ) {
			foreach ( $data['target_topics'] as $topic ) {
				if ( ! is_scalar( $topic ) ) {
					continue;
				}
				$slug = sanitize_key( (string) $topic );
				if ( '' !== $slug && ! in_array( $slug, $topics, true ) ) {
					$topics[] = $slug;
				}
			}
		}

		$topics_json = wp_json_encode( $topics );
		if ( false === $topics_json ) {
			$topics_json = '[]';
		}

		$scheduled_at = self::normalize_scheduled_at( $data['scheduled_at'] ?? null );
		$table        = $wpdb->prefix . 'optinotify_campaigns';
		$campaign_id  = isset( $data['id'] ) ? absint( $data['id'] ) : 0;

		$row_data = array(
			'title'         => function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 191 ) : substr( $title, 0, 191 ),
			'body'          => $body,
			'image_url'     => $image_url,
			'target_url'    => $target_url,
			'utm_campaign'  => $utm_campaign,
			'target_topics' => $topics_json,
			'scheduled_at'  => $scheduled_at,
		);
		$formats  = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		if ( $campaign_id > 0 ) {
			$existing = self::get_campaign( $campaign_id );
			if ( null === $existing ) {
				return new \WP_Error( 'optinotify_not_found', __( 'Campaign not found.', 'optinotify' ) );
			}

			$existing_status = (string) ( $existing['status'] ?? '' );
			if ( ! in_array( $existing_status, self::EDITABLE_STATUSES, true ) ) {
				return new \WP_Error( 'optinotify_not_editable', __( 'Only draft, scheduled, or paused campaigns can be edited.', 'optinotify' ) );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table update.
			$updated = $wpdb->update(
				$table,
				$row_data,
				array( 'id' => $campaign_id ),
				$formats,
				array( '%d' )
			);

			if ( false === $updated ) {
				return new \WP_Error( 'optinotify_db_error', __( 'Failed to update campaign in the database.', 'optinotify' ) );
			}

			return $campaign_id;
		}

		$row_data['campaign_type'] = 'custom';
		$row_data['trigger_event'] = '';
		$row_data['status']        = 'draft';
		$row_data['created_by']    = max( 0, $user_id );
		$row_data['created_at']    = gmdate( 'Y-m-d H:i:s' );
		$formats                   = array_merge( $formats, array( '%s', '%s', '%s', '%d', '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table insert.
		$inserted = $wpdb->insert( $table, $row_data, $formats );
		if ( false === $inserted ) {
			return new \WP_Error( 'optinotify_db_error', __( 'Failed to create campaign in the database.', 'optinotify' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Process POST submissions from the Campaign Composer form.
	 *
	 * @return void
	 */
	public static function handle_post_action(): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage campaigns.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		$action      = isset( $_POST['optinotify_composer_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['optinotify_composer_action'] ) ) : 'save_draft';
		$campaign_id = isset( $_POST['campaign_id'] ) ? absint( wp_unslash( (string) $_POST['campaign_id'] ) ) : 0;

		$composer_url = admin_url( 'admin.php?page=' . Admin::SLUG_NEW_CAMPAIGN );

		if ( in_array( $action, array( 'pause', 'resume', 'cancel' ), true ) ) {
			$ok = false;
			if ( 'pause' === $action ) {
				$ok = Queue::pause_campaign( $campaign_id );
			} elseif ( 'resume' === $action ) {
				$ok = Queue::resume_campaign( $campaign_id );
			} elseif ( 'cancel' === $action ) {
				$ok = Queue::cancel_campaign( $campaign_id );
			}

			$notice   = $ok ? ( 'pause' === $action ? 'paused' : ( 'resume' === $action ? 'resumed' : 'cancelled' ) ) : 'action_failed';
			$redirect = add_query_arg(
				array(
					'campaign_id'       => $campaign_id,
					'optinotify_notice' => $notice,
				),
				$composer_url
			);
			wp_safe_redirect( $redirect );
			exit;
		}

		$raw_topics = isset( $_POST['target_topics'] ) && is_array( $_POST['target_topics'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['target_topics'] ) )
			: array();

		$scheduled_input = isset( $_POST['scheduled_at'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['scheduled_at'] ) ) : '';
		$scheduled_utc   = null;

		if ( 'schedule' === $action ) {
			$scheduled_utc = self::normalize_scheduled_at( $scheduled_input, true );
			if ( null === $scheduled_utc ) {
				set_transient( 'optinotify_admin_error_' . get_current_user_id(), __( 'Please choose a valid future schedule date and time (UTC).', 'optinotify' ), 60 );
				$redirect = add_query_arg(
					array(
						'campaign_id'       => $campaign_id > 0 ? $campaign_id : false,
						'optinotify_notice' => 'error',
					),
					$composer_url
				);
				wp_safe_redirect( $redirect );
				exit;
			}
		}

		$data = array(
			'id'            => $campaign_id,
			'title'         => isset( $_POST['title'] ) ? wp_unslash( (string) $_POST['title'] ) : '',
			'body'          => isset( $_POST['body'] ) ? wp_unslash( (string) $_POST['body'] ) : '',
			'image_url'     => isset( $_POST['image_url'] ) ? wp_unslash( (string) $_POST['image_url'] ) : '',
			'target_url'    => isset( $_POST['target_url'] ) ? wp_unslash( (string) $_POST['target_url'] ) : '',
			'utm_campaign'  => isset( $_POST['utm_campaign'] ) ? wp_unslash( (string) $_POST['utm_campaign'] ) : '',
			'target_topics' => $raw_topics,
			'scheduled_at'  => 'schedule' === $action ? $scheduled_utc : $scheduled_input,
		);

		$saved = self::save_campaign( $data, get_current_user_id() );
		if ( is_wp_error( $saved ) ) {
			set_transient( 'optinotify_admin_error_' . get_current_user_id(), $saved->get_error_message(), 60 );
			$redirect = add_query_arg(
				array(
					'campaign_id'       => $campaign_id > 0 ? $campaign_id : false,
					'optinotify_notice' => 'error',
				),
				$composer_url
			);
			wp_safe_redirect( $redirect );
			exit;
		}

		$notice = 'draft_saved';
		if ( 'schedule' === $action ) {
			$notice = Queue::enqueue_campaign( $saved, $scheduled_utc ) ? 'scheduled' : 'action_failed';
		} elseif ( 'send_now' === $action ) {
			$notice = Queue::enqueue_campaign( $saved, null ) ? 'queued' : 'action_failed';
		}

		$redirect = add_query_arg(
			array(
				'campaign_id'       => $saved,
				'optinotify_notice' => $notice,
			),
			$composer_url
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render the Campaign Composer screen with live Desktop, Android, and iOS previews.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only campaign ID lookup for edit screen.
		$campaign_id = isset( $_GET['campaign_id'] ) ? absint( wp_unslash( (string) $_GET['campaign_id'] ) ) : 0;
		$campaign    = $campaign_id > 0 ? self::get_campaign( $campaign_id ) : null;
		$status      = is_array( $campaign ) ? (string) ( $campaign['status'] ?? 'draft' ) : 'draft';
		$is_editing  = is_array( $campaign );
		$is_editable = ! $is_editing || in_array( $status, self::EDITABLE_STATUSES, true );

		$title         = $is_editing ? (string) ( $campaign['title'] ?? '' ) : '';
		$body          = $is_editing ? (string) ( $campaign['body'] ?? '' ) : '';
		$image_url     = $is_editing ? (string) ( $campaign['image_url'] ?? '' ) : '';
		$target_url    = $is_editing ? (string) ( $campaign['target_url'] ?? '' ) : home_url( '/' );
		$utm_campaign  = $is_editing ? (string) ( $campaign['utm_campaign'] ?? '' ) : '';
		$scheduled_raw = $is_editing && ! empty( $campaign['scheduled_at'] ) ? str_replace( ' ', 'T', substr( (string) $campaign['scheduled_at'], 0, 16 ) ) : '';

		$selected_topics = array();
		if ( $is_editing && ! empty( $campaign['target_topics'] ) ) {
			$decoded = json_decode( (string) $campaign['target_topics'], true );
			if ( is_array( $decoded ) ) {
				$selected_topics = array_map( 'strval', $decoded );
			}
		}

		$settings   = Settings::get_settings();
		$all_topics = is_array( $settings['topics'] ?? null ) ? $settings['topics'] : array();
		$site_name  = get_bloginfo( 'name' );
		$site_icon  = get_site_icon_url( 192 );
		$parsed     = wp_parse_url( home_url( '/' ) );
		$domain     = is_array( $parsed ) && ! empty( $parsed['host'] ) ? (string) $parsed['host'] : 'example.com';
		?>
		<div class="wrap optinotify-wrap">
			<h1>
				<?php
				echo $is_editing
					? esc_html__( 'Edit Campaign', 'optinotify' )
					: esc_html__( 'New Campaign', 'optinotify' );
				?>
				<?php if ( $is_editing ) : ?>
					<span class="optinotify-badge optinotify-status-<?php echo esc_attr( $status ); ?>">
						<?php echo esc_html( ucfirst( $status ) ); ?>
					</span>
				<?php endif; ?>
			</h1>

			<?php Admin::render_admin_notice(); ?>

			<div class="optinotify-composer-grid">
				<div class="optinotify-composer-main">
					<form method="post" class="optinotify-card optinotify-composer-form" id="optinotify-composer-form">
						<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
						<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $campaign_id ); ?>" />

						<table class="form-table" role="presentation">
							<tr>
								<th scope="row">
									<label for="optinotify-title"><?php esc_html_e( 'Title', 'optinotify' ); ?></label>
								</th>
								<td>
									<input type="text" id="optinotify-title" name="title" value="<?php echo esc_attr( $title ); ?>" maxlength="191" class="large-text" required="required" <?php disabled( ! $is_editable ); ?> />
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="optinotify-body"><?php esc_html_e( 'Message Body', 'optinotify' ); ?></label>
								</th>
								<td>
									<textarea id="optinotify-body" name="body" rows="3" class="large-text" required="required" <?php disabled( ! $is_editable ); ?>><?php echo esc_textarea( $body ); ?></textarea>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="optinotify-image-url"><?php esc_html_e( 'Hero Image', 'optinotify' ); ?></label>
								</th>
								<td>
									<input type="url" id="optinotify-image-url" name="image_url" value="<?php echo esc_attr( $image_url ); ?>" class="regular-text" placeholder="https://" <?php disabled( ! $is_editable ); ?> />
									<button type="button" class="button optinotify-media-btn" data-target="#optinotify-image-url" <?php disabled( ! $is_editable ); ?>>
										<?php esc_html_e( 'Media Library', 'optinotify' ); ?>
									</button>
									<button type="button" class="button button-link-delete" id="optinotify-clear-image" <?php disabled( ! $is_editable ); ?>>
										<?php esc_html_e( 'Clear', 'optinotify' ); ?>
									</button>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="optinotify-target-url"><?php esc_html_e( 'Target URL', 'optinotify' ); ?></label>
								</th>
								<td>
									<input type="url" id="optinotify-target-url" name="target_url" value="<?php echo esc_attr( $target_url ); ?>" class="large-text" required="required" <?php disabled( ! $is_editable ); ?> />
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="optinotify-utm-campaign"><?php esc_html_e( 'UTM Campaign', 'optinotify' ); ?></label>
								</th>
								<td>
									<input type="text" id="optinotify-utm-campaign" name="utm_campaign" value="<?php echo esc_attr( $utm_campaign ); ?>" class="regular-text code" placeholder="summer-launch" <?php disabled( ! $is_editable ); ?> />
									<p class="description">
										<?php esc_html_e( 'Computed URL:', 'optinotify' ); ?>
										<code id="optinotify-utm-preview"><?php echo esc_html( self::build_target_url_with_utm( $target_url, $utm_campaign ) ); ?></code>
									</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Target Topics', 'optinotify' ); ?></th>
								<td>
									<?php if ( empty( $all_topics ) ) : ?>
										<p class="description"><?php esc_html_e( 'No topics defined. Notification will target all active subscribers.', 'optinotify' ); ?></p>
									<?php else : ?>
										<fieldset <?php disabled( ! $is_editable ); ?>>
											<?php foreach ( $all_topics as $slug => $label ) : ?>
												<label class="optinotify-topic-check">
													<input type="checkbox" name="target_topics[]" value="<?php echo esc_attr( (string) $slug ); ?>" <?php checked( in_array( (string) $slug, $selected_topics, true ) ); ?> />
													<?php echo esc_html( (string) $label ); ?>
												</label>
											<?php endforeach; ?>
										</fieldset>
										<p class="description"><?php esc_html_e( 'Leave all unchecked to send to all active subscribers.', 'optinotify' ); ?></p>
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="optinotify-scheduled-at"><?php esc_html_e( 'Schedule (UTC)', 'optinotify' ); ?></label>
								</th>
								<td>
									<input type="datetime-local" id="optinotify-scheduled-at" name="scheduled_at" value="<?php echo esc_attr( $scheduled_raw ); ?>" <?php disabled( ! $is_editable ); ?> />
								</td>
							</tr>
						</table>

						<div class="optinotify-composer-actions">
							<?php if ( $is_editable ) : ?>
								<button type="submit" name="optinotify_composer_action" value="save_draft" class="button button-secondary">
									<?php esc_html_e( 'Save Draft', 'optinotify' ); ?>
								</button>
								<?php if ( ! $is_editing || in_array( $status, array( 'draft', 'scheduled' ), true ) ) : ?>
									<button type="submit" name="optinotify_composer_action" value="schedule" class="button button-secondary">
										<?php esc_html_e( 'Schedule', 'optinotify' ); ?>
									</button>
									<button type="submit" name="optinotify_composer_action" value="send_now" class="button button-primary">
										<?php esc_html_e( 'Send Now', 'optinotify' ); ?>
									</button>
								<?php endif; ?>
							<?php endif; ?>

							<?php if ( $is_editing && in_array( $status, array( 'queued', 'sending', 'scheduled' ), true ) ) : ?>
								<button type="submit" name="optinotify_composer_action" value="pause" class="button button-secondary" formnovalidate="formnovalidate">
									<?php esc_html_e( 'Pause', 'optinotify' ); ?>
								</button>
							<?php endif; ?>

							<?php if ( $is_editing && 'paused' === $status ) : ?>
								<button type="submit" name="optinotify_composer_action" value="resume" class="button button-primary" formnovalidate="formnovalidate">
									<?php esc_html_e( 'Resume', 'optinotify' ); ?>
								</button>
							<?php endif; ?>

							<?php if ( $is_editing && ! in_array( $status, array( 'completed', 'cancelled' ), true ) ) : ?>
								<button type="submit" name="optinotify_composer_action" value="cancel" class="button button-link-delete optinotify-confirm-cancel" formnovalidate="formnovalidate">
									<?php esc_html_e( 'Cancel Campaign', 'optinotify' ); ?>
								</button>
							<?php endif; ?>
						</div>
					</form>

					<div class="optinotify-card optinotify-test-send-card">
						<h2><?php esc_html_e( 'Send Test Notification', 'optinotify' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Dispatch the current title, body, and URL directly to a single FCM device token via POST /optinotify/v1/test.', 'optinotify' ); ?></p>
						<div class="optinotify-test-send-row">
							<input type="text" id="optinotify-test-token" class="large-text code" placeholder="<?php esc_attr_e( 'Paste FCM device registration token…', 'optinotify' ); ?>" />
							<button type="button" class="button button-secondary" id="optinotify-use-browser-token">
								<?php esc_html_e( 'Use This Browser’s Token', 'optinotify' ); ?>
							</button>
							<button type="button" class="button button-secondary" id="optinotify-send-test">
								<?php esc_html_e( 'Send Test', 'optinotify' ); ?>
							</button>
						</div>
						<p id="optinotify-test-status" class="optinotify-inline-status" role="status" aria-live="polite"></p>
					</div>
				</div>

				<aside class="optinotify-composer-previews" aria-label="<?php esc_attr_e( 'Live Notification Previews', 'optinotify' ); ?>">
					<div class="optinotify-card">
						<h2><?php esc_html_e( 'Live Previews', 'optinotify' ); ?></h2>

						<h3 class="optinotify-preview-label"><?php esc_html_e( 'Desktop', 'optinotify' ); ?></h3>
						<div class="optinotify-preview-card optinotify-preview-desktop">
							<div class="optinotify-preview-hero" <?php echo '' !== $image_url ? '' : 'hidden="hidden"'; ?>>
								<img src="<?php echo esc_url( $image_url ); ?>" alt="" data-preview="hero" />
							</div>
							<div class="optinotify-preview-row">
								<div class="optinotify-preview-icon">
									<?php if ( '' !== $site_icon ) : ?>
										<img src="<?php echo esc_url( $site_icon ); ?>" alt="" />
									<?php else : ?>
										<span class="dashicons dashicons-megaphone" aria-hidden="true"></span>
									<?php endif; ?>
								</div>
								<div class="optinotify-preview-content">
									<div class="optinotify-preview-title" data-preview="title"><?php echo esc_html( '' !== $title ? $title : __( 'Notification Title', 'optinotify' ) ); ?></div>
									<div class="optinotify-preview-body" data-preview="body"><?php echo esc_html( '' !== $body ? $body : __( 'Your notification message preview appears here.', 'optinotify' ) ); ?></div>
									<div class="optinotify-preview-domain"><?php echo esc_html( $domain ); ?></div>
								</div>
							</div>
						</div>

						<h3 class="optinotify-preview-label"><?php esc_html_e( 'Android', 'optinotify' ); ?></h3>
						<div class="optinotify-preview-card optinotify-preview-android">
							<div class="optinotify-preview-meta">
								<span class="optinotify-preview-app"><?php echo esc_html( $site_name ); ?></span>
								<span class="optinotify-preview-time"><?php esc_html_e( 'now', 'optinotify' ); ?></span>
							</div>
							<div class="optinotify-preview-title" data-preview="title"><?php echo esc_html( '' !== $title ? $title : __( 'Notification Title', 'optinotify' ) ); ?></div>
							<div class="optinotify-preview-body" data-preview="body"><?php echo esc_html( '' !== $body ? $body : __( 'Your notification message preview appears here.', 'optinotify' ) ); ?></div>
							<div class="optinotify-preview-hero" <?php echo '' !== $image_url ? '' : 'hidden="hidden"'; ?>>
								<img src="<?php echo esc_url( $image_url ); ?>" alt="" data-preview="hero" />
							</div>
						</div>

						<h3 class="optinotify-preview-label"><?php esc_html_e( 'iOS Safari', 'optinotify' ); ?></h3>
						<div class="optinotify-preview-card optinotify-preview-ios">
							<div class="optinotify-preview-row">
								<div class="optinotify-preview-icon optinotify-preview-icon-ios">
									<?php if ( '' !== $site_icon ) : ?>
										<img src="<?php echo esc_url( $site_icon ); ?>" alt="" />
									<?php else : ?>
										<span class="dashicons dashicons-megaphone" aria-hidden="true"></span>
									<?php endif; ?>
								</div>
								<div class="optinotify-preview-content">
									<div class="optinotify-preview-meta">
										<span class="optinotify-preview-title" data-preview="title"><?php echo esc_html( '' !== $title ? $title : __( 'Notification Title', 'optinotify' ) ); ?></span>
										<span class="optinotify-preview-time"><?php esc_html_e( 'now', 'optinotify' ); ?></span>
									</div>
									<div class="optinotify-preview-body" data-preview="body"><?php echo esc_html( '' !== $body ? $body : __( 'Your notification message preview appears here.', 'optinotify' ) ); ?></div>
								</div>
							</div>
						</div>
					</div>
				</aside>
			</div>
		</div>
		<?php
	}

	/**
	 * Sanitize a UTM campaign slug while preserving hyphens and underscores.
	 *
	 * @param string $value Raw campaign label/slug.
	 * @return string
	 */
	private static function sanitize_utm_slug( string $value ): string {
		$value = strtolower( trim( wp_strip_all_tags( $value ) ) );
		$value = preg_replace( '/\s+/', '-', $value ) ?? $value;
		$value = preg_replace( '/[^a-z0-9_\-]/', '', $value ) ?? $value;
		$value = preg_replace( '/-+/', '-', $value ) ?? $value;
		return trim( $value, '-_' );
	}

	/**
	 * Normalize a datetime string into UTC `Y-m-d H:i:s` or null.
	 *
	 * @param mixed $value          Raw datetime string.
	 * @param bool  $require_future When true, rejects timestamps at or before current UTC time.
	 * @return string|null
	 */
	public static function normalize_scheduled_at( mixed $value, bool $require_future = false ): ?string {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$raw = trim( (string) $value );
		if ( '' === $raw ) {
			return null;
		}
		$normalized = str_replace( 'T', ' ', $raw );
		$timestamp  = strtotime( $normalized . ( str_contains( $normalized, 'Z' ) || str_contains( $normalized, '+' ) ? '' : ' UTC' ) );
		if ( false === $timestamp ) {
			return null;
		}
		if ( $require_future && $timestamp <= time() ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Fetch a single campaign row by ID.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array<string, mixed>|null
	 */
	private static function get_campaign( int $campaign_id ): ?array {
		global $wpdb;

		if ( $campaign_id <= 0 ) {
			return null;
		}

		$table = $wpdb->prefix . 'optinotify_campaigns';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct admin lookup of custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from $wpdb->prefix.
				"SELECT * FROM {$table} WHERE id = %d",
				$campaign_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}
}
