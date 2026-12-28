<?php
/**
 * OptiNotify Campaigns WP_List_Table implementation.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify\Admin;

use OptiNotify\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\WP_List_Table' ) && defined( 'ABSPATH' ) ) {
	$optinotify_list_table_file = ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
	if ( file_exists( $optinotify_list_table_file ) ) {
		require_once $optinotify_list_table_file;
	}
}

/**
 * Displays OptiNotify campaigns with status badges, delivery metrics, revenue, and row actions.
 */
final class Campaigns_Table extends \WP_List_Table {

	/**
	 * Rows per page.
	 */
	private const PER_PAGE = 20;

	/**
	 * Allowed status filter values.
	 *
	 * @var array<int, string>
	 */
	private const VALID_STATUSES = array(
		'draft',
		'scheduled',
		'queued',
		'sending',
		'paused',
		'completed',
		'cancelled',
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'campaign',
				'plural'   => 'campaigns',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Handle nonce-protected Pause, Resume, and Cancel row actions.
	 *
	 * @return void
	 */
	public static function handle_row_action(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below via check_admin_referer().
		if ( ! isset( $_GET['page'], $_GET['optinotify_action'], $_GET['campaign_id'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check before nonce verification.
		if ( Admin::MENU_SLUG !== sanitize_key( wp_unslash( (string) $_GET['page'] ) ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage campaigns.', 'optinotify' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
		$campaign_id = absint( wp_unslash( (string) $_GET['campaign_id'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
		$action = sanitize_key( wp_unslash( (string) $_GET['optinotify_action'] ) );

		check_admin_referer( 'optinotify_campaign_action_' . $campaign_id );

		$ok     = false;
		$notice = 'action_failed';

		if ( 'pause' === $action ) {
			$ok     = Queue::pause_campaign( $campaign_id );
			$notice = $ok ? 'paused' : 'action_failed';
		} elseif ( 'resume' === $action ) {
			$ok     = Queue::resume_campaign( $campaign_id );
			$notice = $ok ? 'resumed' : 'action_failed';
		} elseif ( 'cancel' === $action ) {
			$ok     = Queue::cancel_campaign( $campaign_id );
			$notice = $ok ? 'cancelled' : 'action_failed';
		}

		$redirect = add_query_arg(
			array(
				'page'              => Admin::MENU_SLUG,
				'optinotify_notice' => $notice,
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Define table columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'title'         => __( 'Campaign', 'optinotify' ),
			'status'        => __( 'Status', 'optinotify' ),
			'target_topics' => __( 'Topics', 'optinotify' ),
			'total_queued'  => __( 'Queued', 'optinotify' ),
			'total_sent'    => __( 'Sent', 'optinotify' ),
			'total_failed'  => __( 'Failed', 'optinotify' ),
			'total_clicked' => __( 'Clicked', 'optinotify' ),
			'total_revenue' => __( 'Revenue', 'optinotify' ),
			'created_at'    => __( 'Created', 'optinotify' ),
		);
	}

	/**
	 * Define sortable columns.
	 *
	 * @return array<string, array<int, string|bool>>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'title'         => array( 'title', false ),
			'status'        => array( 'status', false ),
			'total_sent'    => array( 'total_sent', true ),
			'total_clicked' => array( 'total_clicked', true ),
			'total_revenue' => array( 'total_revenue', true ),
			'created_at'    => array( 'created_at', true ),
		);
	}

	/**
	 * Define status filter view links above the table.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'optinotify_campaigns';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts_rows = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status", ARRAY_A );

		$counts = array();
		$total  = 0;
		if ( is_array( $counts_rows ) ) {
			foreach ( $counts_rows as $row ) {
				$st            = (string) ( $row['status'] ?? '' );
				$cnt           = (int) ( $row['cnt'] ?? 0 );
				$counts[ $st ] = $cnt;
				$total        += $cnt;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status filter link.
		$current  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : '';
		$base_url = admin_url( 'admin.php?page=' . Admin::MENU_SLUG );

		$views = array(
			'all' => sprintf(
				'<a href="%1$s" class="%2$s">%3$s <span class="count">(%4$d)</span></a>',
				esc_url( $base_url ),
				'' === $current ? 'current' : '',
				esc_html__( 'All', 'optinotify' ),
				$total
			),
		);

		foreach ( self::VALID_STATUSES as $status ) {
			if ( empty( $counts[ $status ] ) ) {
				continue;
			}
			$views[ $status ] = sprintf(
				'<a href="%1$s" class="%2$s">%3$s <span class="count">(%4$d)</span></a>',
				esc_url( add_query_arg( 'status', $status, $base_url ) ),
				$current === $status ? 'current' : '',
				esc_html( ucfirst( $status ) ),
				$counts[ $status ]
			);
		}

		return $views;
	}

	/**
	 * Query campaign rows and configure pagination.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		global $wpdb;

		$columns  = $this->get_columns();
		$hidden   = array();
		$sortable = $this->get_sortable_columns();

		$this->_column_headers = array( $columns, $hidden, $sortable );

		$table = $wpdb->prefix . 'optinotify_campaigns';
		$page  = $this->get_pagenum();
		$off   = ( $page - 1 ) * self::PER_PAGE;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only table filter.
		$status_filter = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : '';
		if ( ! in_array( $status_filter, self::VALID_STATUSES, true ) ) {
			$status_filter = '';
		}

		$allowed_orderby = array(
			'title'         => 'title',
			'status'        => 'status',
			'total_sent'    => 'total_sent',
			'total_clicked' => 'total_clicked',
			'total_revenue' => 'total_revenue',
			'created_at'    => 'created_at',
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only table sorting.
		$raw_orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( (string) $_GET['orderby'] ) ) : 'created_at';
		$orderby     = $allowed_orderby[ $raw_orderby ] ?? 'created_at';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only table sorting.
		$raw_order = isset( $_GET['order'] ) ? strtoupper( sanitize_key( wp_unslash( (string) $_GET['order'] ) ) ) : 'DESC';
		$order     = 'ASC' === $raw_order ? 'ASC' : 'DESC';

		if ( '' !== $status_filter ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total_items = (int) $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from $wpdb->prefix.
					"SELECT COUNT(*) FROM {$table} WHERE status = %s",
					$status_filter
				)
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$items = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted ORDER BY / direction and $wpdb->prefix table name.
					"SELECT * FROM {$table} WHERE status = %s ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d",
					$status_filter,
					self::PER_PAGE,
					$off
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_items = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$items = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted ORDER BY / direction and $wpdb->prefix table name.
					"SELECT * FROM {$table} ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d",
					self::PER_PAGE,
					$off
				),
				ARRAY_A
			);
		}

		$this->items = is_array( $items ) ? $items : array();

		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => self::PER_PAGE,
				'total_pages' => (int) ceil( $total_items / self::PER_PAGE ),
			)
		);
	}

	/**
	 * Render the primary Campaign column with row actions.
	 *
	 * @param array<string, mixed> $item Campaign row.
	 * @return string
	 */
	protected function column_title( $item ): string {
		$id       = (int) ( $item['id'] ?? 0 );
		$status   = (string) ( $item['status'] ?? 'draft' );
		$title    = (string) ( $item['title'] ?? __( '(Untitled)', 'optinotify' ) );
		$edit_url = add_query_arg(
			array(
				'page'        => Admin::SLUG_NEW_CAMPAIGN,
				'campaign_id' => $id,
			),
			admin_url( 'admin.php' )
		);

		$actions = array(
			'edit' => sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $edit_url ),
				esc_html__( 'Edit', 'optinotify' )
			),
		);

		if ( in_array( $status, array( 'queued', 'sending', 'scheduled' ), true ) ) {
			$pause_url        = wp_nonce_url(
				add_query_arg(
					array(
						'page'              => Admin::MENU_SLUG,
						'optinotify_action' => 'pause',
						'campaign_id'       => $id,
					),
					admin_url( 'admin.php' )
				),
				'optinotify_campaign_action_' . $id
			);
			$actions['pause'] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $pause_url ),
				esc_html__( 'Pause', 'optinotify' )
			);
		}

		if ( 'paused' === $status ) {
			$resume_url        = wp_nonce_url(
				add_query_arg(
					array(
						'page'              => Admin::MENU_SLUG,
						'optinotify_action' => 'resume',
						'campaign_id'       => $id,
					),
					admin_url( 'admin.php' )
				),
				'optinotify_campaign_action_' . $id
			);
			$actions['resume'] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $resume_url ),
				esc_html__( 'Resume', 'optinotify' )
			);
		}

		if ( ! in_array( $status, array( 'completed', 'cancelled' ), true ) ) {
			$cancel_url        = wp_nonce_url(
				add_query_arg(
					array(
						'page'              => Admin::MENU_SLUG,
						'optinotify_action' => 'cancel',
						'campaign_id'       => $id,
					),
					admin_url( 'admin.php' )
				),
				'optinotify_campaign_action_' . $id
			);
			$actions['cancel'] = sprintf(
				'<a href="%1$s" class="optinotify-confirm-cancel">%2$s</a>',
				esc_url( $cancel_url ),
				esc_html__( 'Cancel', 'optinotify' )
			);
		}

		return sprintf(
			'<strong><a class="row-title" href="%1$s">%2$s</a></strong>%3$s',
			esc_url( $edit_url ),
			esc_html( $title ),
			$this->row_actions( $actions )
		);
	}

	/**
	 * Render status badge column.
	 *
	 * @param array<string, mixed> $item Campaign row.
	 * @return string
	 */
	protected function column_status( $item ): string {
		$status = sanitize_key( (string) ( $item['status'] ?? 'draft' ) );
		return sprintf(
			'<span class="optinotify-badge optinotify-status-%1$s">%2$s</span>',
			esc_attr( $status ),
			esc_html( ucfirst( $status ) )
		);
	}

	/**
	 * Render target topics column.
	 *
	 * @param array<string, mixed> $item Campaign row.
	 * @return string
	 */
	protected function column_target_topics( $item ): string {
		$decoded = json_decode( (string) ( $item['target_topics'] ?? '[]' ), true );
		if ( ! is_array( $decoded ) || empty( $decoded ) ) {
			return esc_html__( 'All Subscribers', 'optinotify' );
		}
		return esc_html( implode( ', ', array_map( 'strval', $decoded ) ) );
	}

	/**
	 * Render default columns safely.
	 *
	 * @param array<string, mixed> $item        Campaign row.
	 * @param string               $column_name Column identifier.
	 * @return string
	 */
	protected function column_default( $item, $column_name ): string {
		if ( in_array( $column_name, array( 'total_queued', 'total_sent', 'total_failed', 'total_clicked' ), true ) ) {
			return esc_html( number_format_i18n( (int) ( $item[ $column_name ] ?? 0 ) ) );
		}

		if ( 'total_revenue' === $column_name ) {
			$amount = (float) ( $item['total_revenue'] ?? 0 );
			if ( function_exists( 'wc_price' ) ) {
				return wp_kses_post( (string) wc_price( $amount ) );
			}
			return esc_html( number_format_i18n( $amount, 2 ) );
		}

		if ( 'created_at' === $column_name ) {
			return esc_html( (string) ( $item['created_at'] ?? '' ) );
		}

		return '';
	}

	/**
	 * Empty state message when no campaigns exist.
	 *
	 * @return void
	 */
	public function no_items(): void {
		esc_html_e( 'No push notification campaigns found yet.', 'optinotify' );
	}
}
