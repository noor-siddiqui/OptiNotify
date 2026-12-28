<?php
/**
 * OptiNotify Admin Diagnostics Page.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify\Admin;

use OptiNotify\Diagnostics;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders live environment health checks and one-click copy cache rule boxes.
 */
final class Diagnostics_Page {

	/**
	 * Render the Diagnostics admin page.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		$checks      = Diagnostics::run_checks();
		$cache_rules = Diagnostics::get_cache_rules();

		$status_labels = array(
			'pass' => __( 'Pass', 'optinotify' ),
			'warn' => __( 'Warning', 'optinotify' ),
			'fail' => __( 'Fail', 'optinotify' ),
		);
		$badge_classes = array(
			'pass' => 'optinotify-badge-green',
			'warn' => 'optinotify-status-paused',
			'fail' => 'optinotify-status-failed',
		);
		?>
		<div class="wrap optinotify-wrap">
			<h1><?php esc_html_e( 'OptiNotify Diagnostics', 'optinotify' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Verify HTTPS, Service Worker isolation, Firebase OAuth 2.0 credentials, Action Scheduler queue health, REST API reachability, and CDN/cache rules.', 'optinotify' ); ?>
			</p>

			<div class="optinotify-card">
				<h2><?php esc_html_e( 'Environment Health Checks', 'optinotify' ); ?></h2>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Check', 'optinotify' ); ?></th>
							<th style="width:110px;"><?php esc_html_e( 'Status', 'optinotify' ); ?></th>
							<th><?php esc_html_e( 'Result', 'optinotify' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $checks as $check ) : ?>
							<?php
							$status = isset( $check['status'] ) ? sanitize_key( (string) $check['status'] ) : 'warn';
							if ( ! isset( $status_labels[ $status ] ) ) {
								$status = 'warn';
							}
							?>
							<tr>
								<td><strong><?php echo esc_html( (string) ( $check['label'] ?? '' ) ); ?></strong></td>
								<td>
									<span class="optinotify-badge <?php echo esc_attr( $badge_classes[ $status ] ); ?>" style="margin-left:0;">
										<?php echo esc_html( $status_labels[ $status ] ); ?>
									</span>
								</td>
								<td>
									<div><?php echo esc_html( (string) ( $check['message'] ?? '' ) ); ?></div>
									<?php if ( ! empty( $check['details'] ) ) : ?>
										<p class="description" style="margin:4px 0 0;"><?php echo esc_html( (string) $check['details'] ); ?></p>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<div class="optinotify-card">
				<h2><?php esc_html_e( 'LiteSpeed Cache Exclusion Rules', 'optinotify' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Add these paths to LiteSpeed Cache Do Not Cache URIs and JS Excludes so the Service Worker and manifest are never cached or combined.', 'optinotify' ); ?>
				</p>
				<textarea id="optinotify-litespeed-rules" class="large-text code" rows="7" readonly="readonly"><?php echo esc_textarea( $cache_rules['litespeed'] ); ?></textarea>
				<p style="margin-top:8px;">
					<button type="button" class="button button-secondary optinotify-copy-rule" data-copy-target="optinotify-litespeed-rules">
						<?php esc_html_e( 'Copy LiteSpeed Rules', 'optinotify' ); ?>
					</button>
					<span class="optinotify-inline-status" data-copy-status="optinotify-litespeed-rules"></span>
				</p>
			</div>

			<div class="optinotify-card">
				<h2><?php esc_html_e( 'Cloudflare Pro Cache Rule (Bypass Cache)', 'optinotify' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Create a Cloudflare Cache Rule with Action = Bypass cache using this expression.', 'optinotify' ); ?>
				</p>
				<textarea id="optinotify-cloudflare-rules" class="large-text code" rows="4" readonly="readonly"><?php echo esc_textarea( $cache_rules['cloudflare'] ); ?></textarea>
				<p style="margin-top:8px;">
					<button type="button" class="button button-secondary optinotify-copy-rule" data-copy-target="optinotify-cloudflare-rules">
						<?php esc_html_e( 'Copy Cloudflare Rule', 'optinotify' ); ?>
					</button>
					<span class="optinotify-inline-status" data-copy-status="optinotify-cloudflare-rules"></span>
				</p>
			</div>
		</div>
		<?php

		if ( function_exists( 'wp_print_inline_script_tag' ) ) {
			$copied_label = wp_json_encode( __( 'Copied to clipboard.', 'optinotify' ) );
			$failed_label = wp_json_encode( __( 'Unable to copy automatically; please copy from the box above.', 'optinotify' ) );
			$script       = sprintf(
				'(function(){document.addEventListener("click",function(e){var b=e.target.closest(".optinotify-copy-rule");if(!b){return;}var id=b.getAttribute("data-copy-target");var el=id?document.getElementById(id):null;var st=id?document.querySelector(\'[data-copy-status="\'+id+\'"]\'):null;if(!el){return;}var done=function(ok){if(st){st.textContent=ok?%s:%s;st.className="optinotify-inline-status "+(ok?"is-success":"is-error");}};if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(el.value).then(function(){done(true);},function(){done(false);});}else{el.select();try{done(document.execCommand("copy"));}catch(err){done(false);}}});})();',
				false !== $copied_label ? $copied_label : '"Copied."',
				false !== $failed_label ? $failed_label : '"Copy failed."'
			);
			wp_print_inline_script_tag( $script );
		}
	}
}
