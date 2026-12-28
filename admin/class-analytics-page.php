<?php
/**
 * OptiNotify Admin Analytics Dashboard page.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify\Admin;

use OptiNotify\Analytics;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders KPI summary cards, inline SVG time-series chart, campaign metrics, error logs, and CSV export.
 */
final class Analytics_Page {

	/**
	 * Allowed lookback windows in days.
	 *
	 * @var array<int, int>
	 */
	private const ALLOWED_DAYS = array( 7, 30, 90 );

	/**
	 * Render the Analytics dashboard admin page.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only time-window filter on analytics view.
		$requested_days = isset( $_GET['days'] ) ? absint( wp_unslash( (string) $_GET['days'] ) ) : 30;
		$days           = in_array( $requested_days, self::ALLOWED_DAYS, true ) ? $requested_days : 30;

		$kpis       = Analytics::get_kpis( $days );
		$timeseries = Analytics::get_timeseries( $days );
		$error_logs = Analytics::get_error_logs( 100 );
		$campaigns  = self::get_recent_campaigns();

		$export_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=' . Analytics::CSV_NONCE_ACTION ),
			Analytics::CSV_NONCE_ACTION
		);
		?>
		<div class="wrap optinotify-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'OptiNotify Analytics', 'optinotify' ); ?></h1>
			<a href="<?php echo esc_url( $export_url ); ?>" class="page-title-action">
				<?php esc_html_e( 'Export CSV', 'optinotify' ); ?>
			</a>
			<hr class="wp-header-end" />

			<h2 class="nav-tab-wrapper optinotify-tabs">
				<?php foreach ( self::ALLOWED_DAYS as $window ) : ?>
					<?php
					$tab_url = add_query_arg(
						array(
							'page' => Admin::SLUG_ANALYTICS,
							'days' => $window,
						),
						admin_url( 'admin.php' )
					);
					$active  = $window === $days ? ' nav-tab-active' : '';
					?>
					<a href="<?php echo esc_url( $tab_url ); ?>" class="nav-tab<?php echo esc_attr( $active ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: Number of days in analytics window */
								__( 'Last %d Days', 'optinotify' ),
								$window
							)
						);
						?>
					</a>
				<?php endforeach; ?>
			</h2>

			<div class="optinotify-kpi-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:16px;margin-top:16px;">
				<div class="optinotify-card" style="margin-top:0;">
					<p style="margin:0 0 6px;color:#646970;font-size:12px;text-transform:uppercase;font-weight:600;">
						<?php esc_html_e( 'Active Subscribers', 'optinotify' ); ?>
					</p>
					<p style="margin:0;font-size:28px;font-weight:700;color:#1d2327;">
						<?php echo esc_html( number_format_i18n( (float) $kpis['active_subscribers'] ) ); ?>
					</p>
					<p style="margin:6px 0 0;color:#646970;font-size:12px;">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: Stale count, 2: Unsubscribed count */
								__( '%1$s stale / %2$s unsubscribed', 'optinotify' ),
								number_format_i18n( (float) $kpis['stale_subscribers'] ),
								number_format_i18n( (float) $kpis['unsubscribed_count'] )
							)
						);
						?>
					</p>
				</div>

				<div class="optinotify-card" style="margin-top:0;">
					<p style="margin:0 0 6px;color:#646970;font-size:12px;text-transform:uppercase;font-weight:600;">
						<?php esc_html_e( 'Notifications Sent', 'optinotify' ); ?>
					</p>
					<p style="margin:0;font-size:28px;font-weight:700;color:#1d2327;">
						<?php echo esc_html( number_format_i18n( (float) $kpis['total_sent'] ) ); ?>
					</p>
					<p style="margin:6px 0 0;color:#646970;font-size:12px;">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: Delivery success rate percent, 2: Failed count */
								__( '%1$s%% delivery rate (%2$s failed)', 'optinotify' ),
								number_format_i18n( (float) $kpis['delivery_success_rate'], 1 ),
								number_format_i18n( (float) $kpis['total_failed'] )
							)
						);
						?>
					</p>
				</div>

				<div class="optinotify-card" style="margin-top:0;">
					<p style="margin:0 0 6px;color:#646970;font-size:12px;text-transform:uppercase;font-weight:600;">
						<?php esc_html_e( 'Notification Clicks', 'optinotify' ); ?>
					</p>
					<p style="margin:0;font-size:28px;font-weight:700;color:#1d2327;">
						<?php echo esc_html( number_format_i18n( (float) $kpis['total_clicks'] ) ); ?>
					</p>
					<p style="margin:6px 0 0;color:#646970;font-size:12px;">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: Click-through rate percentage */
								__( '%s%% CTR', 'optinotify' ),
								number_format_i18n( (float) $kpis['ctr'], 2 )
							)
						);
						?>
					</p>
				</div>

				<div class="optinotify-card" style="margin-top:0;">
					<p style="margin:0 0 6px;color:#646970;font-size:12px;text-transform:uppercase;font-weight:600;">
						<?php esc_html_e( 'Attributed Revenue', 'optinotify' ); ?>
					</p>
					<p style="margin:0;font-size:28px;font-weight:700;color:#137333;">
						<?php echo esc_html( self::format_revenue( (float) $kpis['total_revenue'] ) ); ?>
					</p>
					<p style="margin:6px 0 0;color:#646970;font-size:12px;">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: Attributed order count */
								__( '%s attributed order(s)', 'optinotify' ),
								number_format_i18n( (float) $kpis['attributed_orders'] )
							)
						);
						?>
					</p>
				</div>
			</div>

			<div class="optinotify-card">
				<h2>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: Days in chart window */
							__( 'Delivery & Engagement Trend (Last %d Days)', 'optinotify' ),
							$days
						)
					);
					?>
				</h2>
				<?php self::render_timeseries_svg( $timeseries ); ?>
			</div>

			<div class="optinotify-card">
				<h2><?php esc_html_e( 'Campaign Performance', 'optinotify' ); ?></h2>
				<?php self::render_campaigns_table( $campaigns ); ?>
			</div>

			<div class="optinotify-card">
				<h2><?php esc_html_e( 'Recent Delivery Errors & Invalid Tokens', 'optinotify' ); ?></h2>
				<?php self::render_error_log_table( $error_logs ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a zero-dependency inline SVG chart for daily sent, clicked, and failed counts.
	 *
	 * @param array<int, array<string, mixed>> $timeseries Ordered daily time-series rows.
	 * @return void
	 */
	private static function render_timeseries_svg( array $timeseries ): void {
		$count = count( $timeseries );
		if ( 0 === $count ) {
			echo '<p>' . esc_html__( 'No time-series data available.', 'optinotify' ) . '</p>';
			return;
		}

		$width   = 760;
		$height  = 220;
		$pad_l   = 44;
		$pad_r   = 20;
		$pad_t   = 18;
		$pad_b   = 32;
		$plot_w  = $width - $pad_l - $pad_r;
		$plot_h  = $height - $pad_t - $pad_b;
		$max_val = 1;

		foreach ( $timeseries as $point ) {
			$max_val = max(
				$max_val,
				(int) ( $point['sent'] ?? 0 ),
				(int) ( $point['clicked'] ?? 0 ),
				(int) ( $point['failed'] ?? 0 )
			);
		}

		$sent_points    = array();
		$clicked_points = array();
		$failed_points  = array();

		foreach ( $timeseries as $index => $point ) {
			$x_ratio = $count > 1 ? ( $index / ( $count - 1 ) ) : 0.5;
			$x       = round( $pad_l + ( $x_ratio * $plot_w ), 2 );

			$sent_y    = round( $pad_t + $plot_h - ( ( (int) ( $point['sent'] ?? 0 ) / $max_val ) * $plot_h ), 2 );
			$clicked_y = round( $pad_t + $plot_h - ( ( (int) ( $point['clicked'] ?? 0 ) / $max_val ) * $plot_h ), 2 );
			$failed_y  = round( $pad_t + $plot_h - ( ( (int) ( $point['failed'] ?? 0 ) / $max_val ) * $plot_h ), 2 );

			$sent_points[]    = $x . ',' . $sent_y;
			$clicked_points[] = $x . ',' . $clicked_y;
			$failed_points[]  = $x . ',' . $failed_y;
		}

		$first_date = (string) ( $timeseries[0]['date'] ?? '' );
		$mid_date   = (string) ( $timeseries[ (int) floor( $count / 2 ) ]['date'] ?? '' );
		$last_date  = (string) ( $timeseries[ $count - 1 ]['date'] ?? '' );
		$mid_val    = (int) round( $max_val / 2 );
		?>
		<div style="overflow-x:auto;">
			<svg viewBox="0 0 <?php echo esc_attr( (string) $width ); ?> <?php echo esc_attr( (string) $height ); ?>" width="100%" height="220" role="img" aria-label="<?php echo esc_attr__( 'Daily notification delivery and click chart', 'optinotify' ); ?>" style="max-width:100%;display:block;">
				<title><?php esc_html_e( 'Daily notification delivery, click, and failure counts', 'optinotify' ); ?></title>
				<?php for ( $step = 0; $step <= 2; $step++ ) : ?>
					<?php $grid_y = round( $pad_t + ( ( $step / 2 ) * $plot_h ), 2 ); ?>
					<line x1="<?php echo esc_attr( (string) $pad_l ); ?>" y1="<?php echo esc_attr( (string) $grid_y ); ?>" x2="<?php echo esc_attr( (string) ( $width - $pad_r ) ); ?>" y2="<?php echo esc_attr( (string) $grid_y ); ?>" stroke="#dcdcde" stroke-width="1" />
				<?php endfor; ?>

				<text x="<?php echo esc_attr( (string) ( $pad_l - 8 ) ); ?>" y="<?php echo esc_attr( (string) ( $pad_t + 4 ) ); ?>" text-anchor="end" font-size="11" fill="#646970"><?php echo esc_html( (string) $max_val ); ?></text>
				<text x="<?php echo esc_attr( (string) ( $pad_l - 8 ) ); ?>" y="<?php echo esc_attr( (string) ( $pad_t + ( $plot_h / 2 ) + 4 ) ); ?>" text-anchor="end" font-size="11" fill="#646970"><?php echo esc_html( (string) $mid_val ); ?></text>
				<text x="<?php echo esc_attr( (string) ( $pad_l - 8 ) ); ?>" y="<?php echo esc_attr( (string) ( $pad_t + $plot_h + 4 ) ); ?>" text-anchor="end" font-size="11" fill="#646970">0</text>

				<polyline fill="none" stroke="#1967d2" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" points="<?php echo esc_attr( implode( ' ', $sent_points ) ); ?>" />
				<polyline fill="none" stroke="#137333" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" points="<?php echo esc_attr( implode( ' ', $clicked_points ) ); ?>" />
				<polyline fill="none" stroke="#c5221f" stroke-width="2" stroke-dasharray="4 3" stroke-linejoin="round" stroke-linecap="round" points="<?php echo esc_attr( implode( ' ', $failed_points ) ); ?>" />

				<text x="<?php echo esc_attr( (string) $pad_l ); ?>" y="<?php echo esc_attr( (string) ( $height - 8 ) ); ?>" text-anchor="start" font-size="11" fill="#646970"><?php echo esc_html( $first_date ); ?></text>
				<text x="<?php echo esc_attr( (string) round( $pad_l + ( $plot_w / 2 ), 2 ) ); ?>" y="<?php echo esc_attr( (string) ( $height - 8 ) ); ?>" text-anchor="middle" font-size="11" fill="#646970"><?php echo esc_html( $mid_date ); ?></text>
				<text x="<?php echo esc_attr( (string) ( $width - $pad_r ) ); ?>" y="<?php echo esc_attr( (string) ( $height - 8 ) ); ?>" text-anchor="end" font-size="11" fill="#646970"><?php echo esc_html( $last_date ); ?></text>
			</svg>
		</div>
		<p style="margin:8px 0 0;font-size:12px;color:#50575e;">
			<span style="display:inline-block;margin-right:16px;"><strong style="color:#1967d2;">&#9632;</strong> <?php esc_html_e( 'Sent', 'optinotify' ); ?></span>
			<span style="display:inline-block;margin-right:16px;"><strong style="color:#137333;">&#9632;</strong> <?php esc_html_e( 'Clicked', 'optinotify' ); ?></span>
			<span style="display:inline-block;"><strong style="color:#c5221f;">&#9632;</strong> <?php esc_html_e( 'Failed', 'optinotify' ); ?></span>
		</p>
		<?php
	}

	/**
	 * Render the per-campaign performance summary table.
	 *
	 * @param array<int, array<string, mixed>> $campaigns Recent campaign rows.
	 * @return void
	 */
	private static function render_campaigns_table( array $campaigns ): void {
		if ( empty( $campaigns ) ) {
			echo '<p>' . esc_html__( 'No campaigns have been created yet.', 'optinotify' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Campaign', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Type', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Status', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Sent', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Failed', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Clicked', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'CTR', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Revenue', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Created', 'optinotify' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $campaigns as $campaign ) : ?>
					<?php
					$sent    = (int) ( $campaign['total_sent'] ?? 0 );
					$clicked = (int) ( $campaign['total_clicked'] ?? 0 );
					$ctr     = $sent > 0 ? ( $clicked / $sent ) * 100 : 0.0;
					$status  = sanitize_key( (string) ( $campaign['status'] ?? 'draft' ) );
					$type    = (string) ( $campaign['campaign_type'] ?? 'custom' );
					$trigger = (string) ( $campaign['trigger_event'] ?? '' );
					$label   = '' !== $trigger ? $type . ' (' . $trigger . ')' : $type;
					?>
					<tr>
						<td><strong><?php echo esc_html( (string) ( $campaign['title'] ?? '' ) ); ?></strong></td>
						<td><?php echo esc_html( $label ); ?></td>
						<td>
							<span class="optinotify-badge optinotify-status-<?php echo esc_attr( $status ); ?>">
								<?php echo esc_html( ucfirst( $status ) ); ?>
							</span>
						</td>
						<td><?php echo esc_html( number_format_i18n( (float) $sent ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) ( $campaign['total_failed'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $clicked ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $ctr, 2 ) ); ?>%</td>
						<td><?php echo esc_html( self::format_revenue( (float) ( $campaign['total_revenue'] ?? 0.0 ) ) ); ?></td>
						<td><?php echo esc_html( (string) ( $campaign['created_at'] ?? '' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the recent delivery error and invalid-token log table.
	 *
	 * @param array<int, array<string, mixed>> $error_logs Error rows from Analytics::get_error_logs().
	 * @return void
	 */
	private static function render_error_log_table( array $error_logs ): void {
		if ( empty( $error_logs ) ) {
			echo '<p>' . esc_html__( 'No delivery errors recorded.', 'optinotify' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date (UTC)', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Campaign', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Subscriber ID', 'optinotify' ); ?></th>
					<th><?php esc_html_e( 'Error Code', 'optinotify' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $error_logs as $entry ) : ?>
					<?php
					$campaign_id    = (int) ( $entry['campaign_id'] ?? 0 );
					$campaign_title = trim( (string) ( $entry['campaign_title'] ?? '' ) );
					$campaign_label = '' !== $campaign_title ? $campaign_title : '#' . $campaign_id;
					$error_code     = (string) ( $entry['error_code'] ?? '' );
					?>
					<tr>
						<td><?php echo esc_html( (string) ( $entry['created_at'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( $campaign_label ); ?></td>
						<td>#<?php echo esc_html( (string) (int) ( $entry['subscriber_id'] ?? 0 ) ); ?></td>
						<td><code><?php echo esc_html( '' !== $error_code ? $error_code : 'UNKNOWN' ); ?></code></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Fetch recent campaign performance records.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function get_recent_campaigns(): array {
		global $wpdb;

		$campaigns_table = $wpdb->prefix . 'optinotify_campaigns';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only admin analytics campaign table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix.
				"SELECT id, title, campaign_type, trigger_event, status, total_queued, total_sent, total_failed, total_clicked, total_revenue, created_at FROM {$campaigns_table} ORDER BY id DESC LIMIT %d",
				50
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Format attributed revenue safely with WooCommerce currency symbol when available.
	 *
	 * @param float $amount Monetary amount.
	 * @return string
	 */
	private static function format_revenue( float $amount ): string {
		$formatted = number_format_i18n( $amount, 2 );
		if ( function_exists( 'get_woocommerce_currency_symbol' ) ) {
			return html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) . $formatted;
		}

		return '$' . $formatted;
	}
}
