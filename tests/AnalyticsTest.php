<?php
/**
 * Unit tests for OptiNotify\Analytics.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use OptiNotify\Activator;
use OptiNotify\Analytics;
use OptiNotify\Crypto;
use PHPUnit\Framework\TestCase;

/**
 * In-memory WPDB double implementing queries used by OptiNotify\Analytics.
 */
final class AnalyticsTestFakeWPDB extends OptiNotify_Test_WPDB {

	/** @var array<int, array<string, mixed>> */
	public array $subscribers = array();

	/** @var array<int, array<string, mixed>> */
	public array $campaigns = array();

	/** @var array<int, array<string, mixed>> */
	public array $events = array();

	public int $insert_id = 0;

	public bool $fail_insert = false;

	public bool $fail_query = false;

	public function insert( string $table, array $data, array|string|null $format = null ): int|false {
		unset( $format );
		if ( $this->fail_insert ) {
			return false;
		}

		if ( str_ends_with( $table, 'optinotify_events' ) ) {
			$this->insert_id                  = empty( $this->events ) ? 1 : max( array_keys( $this->events ) ) + 1;
			$data['id']                       = $this->insert_id;
			$this->events[ $this->insert_id ] = $data;
			return 1;
		}

		return false;
	}

	public function delete( string $table, array $where, array|string|null $where_format = null ): int|false {
		unset( $where_format );
		if ( str_ends_with( $table, 'optinotify_events' ) && isset( $where['id'] ) ) {
			$id = (int) $where['id'];
			if ( isset( $this->events[ $id ] ) ) {
				unset( $this->events[ $id ] );
				return 1;
			}
			return 0;
		}

		return false;
	}

	public function get_var( string $query ): mixed {
		if ( preg_match( "/FROM\s+\w+optinotify_events\s+WHERE\s+event_type\s*=\s*'attributed'\s+AND\s+order_id\s*=\s*(\d+)/i", $query, $m ) ) {
			$order_id = (int) $m[1];
			foreach ( $this->events as $event ) {
				if ( 'attributed' === ( $event['event_type'] ?? '' ) && (int) ( $event['order_id'] ?? 0 ) === $order_id ) {
					return (int) ( $event['id'] ?? 0 );
				}
			}
			return null;
		}

		return null;
	}

	public function query( string $sql ): int|bool {
		$this->queries[] = $sql;
		if ( $this->fail_query ) {
			return false;
		}

		if ( preg_match( '/UPDATE\s+\w+optinotify_campaigns\s+SET\s+total_revenue\s*=\s*total_revenue\s*\+\s*([0-9.]+)\s+WHERE\s+id\s*=\s*(\d+)/i', $sql, $m ) ) {
			$id = (int) $m[2];
			if ( ! isset( $this->campaigns[ $id ] ) ) {
				return 0;
			}
			$current                                  = (float) ( $this->campaigns[ $id ]['total_revenue'] ?? 0.0 );
			$this->campaigns[ $id ]['total_revenue']  = number_format( $current + (float) $m[1], 2, '.', '' );
			return 1;
		}

		return 0;
	}

	public function get_row( string $query, string $output = OBJECT ): array|object|null {
		if ( str_contains( $query, 'optinotify_events' ) && str_contains( $query, 'total_sent' ) ) {
			$since = $this->extract_since( $query );

			$sent              = 0;
			$failed            = 0;
			$clicks            = 0;
			$attributed_orders = 0;
			$revenue           = 0.0;

			foreach ( $this->events as $event ) {
				if ( '' !== $since && ( (string) ( $event['created_at'] ?? '' ) ) < $since ) {
					continue;
				}
				$type = (string) ( $event['event_type'] ?? '' );
				if ( 'sent' === $type ) {
					++$sent;
				} elseif ( 'failed' === $type ) {
					++$failed;
				} elseif ( 'clicked' === $type ) {
					++$clicks;
				} elseif ( 'attributed' === $type ) {
					++$attributed_orders;
					$revenue += (float) ( $event['revenue'] ?? 0.0 );
				}
			}

			$row = array(
				'total_sent'        => $sent,
				'total_failed'      => $failed,
				'total_clicks'      => $clicks,
				'attributed_orders' => $attributed_orders,
				'total_revenue'     => number_format( $revenue, 2, '.', '' ),
			);

			return ARRAY_A === $output ? $row : (object) $row;
		}

		return null;
	}

	public function get_results( string $query, string $output = OBJECT ): array {
		if ( str_contains( $query, 'optinotify_subscribers' ) && str_contains( $query, 'GROUP BY status' ) ) {
			$counts = array();
			foreach ( $this->subscribers as $sub ) {
				$status            = (string) ( $sub['status'] ?? 'active' );
				$counts[ $status ] = ( $counts[ $status ] ?? 0 ) + 1;
			}
			$rows = array();
			foreach ( $counts as $status => $cnt ) {
				$row    = array(
					'status' => $status,
					'cnt'    => $cnt,
				);
				$rows[] = ARRAY_A === $output ? $row : (object) $row;
			}
			return $rows;
		}

		if ( str_contains( $query, 'optinotify_events' ) && str_contains( $query, 'GROUP BY DATE(created_at)' ) ) {
			$since   = $this->extract_since( $query );
			$buckets = array();

			foreach ( $this->events as $event ) {
				$created_at = (string) ( $event['created_at'] ?? '' );
				if ( '' !== $since && $created_at < $since ) {
					continue;
				}
				$date = substr( $created_at, 0, 10 );
				if ( ! isset( $buckets[ $date ] ) ) {
					$buckets[ $date ] = array(
						'event_date' => $date,
						'sent'       => 0,
						'failed'     => 0,
						'clicked'    => 0,
						'attributed' => 0,
						'revenue'    => 0.0,
					);
				}
				$type = (string) ( $event['event_type'] ?? '' );
				if ( isset( $buckets[ $date ][ $type ] ) ) {
					++$buckets[ $date ][ $type ];
				}
				if ( 'attributed' === $type ) {
					$buckets[ $date ]['revenue'] += (float) ( $event['revenue'] ?? 0.0 );
				}
			}

			ksort( $buckets );
			return array_map(
				static fn( array $row ): array|object => ARRAY_A === $output ? $row : (object) $row,
				array_values( $buckets )
			);
		}

		if ( str_contains( $query, 'optinotify_events' ) && str_contains( $query, "event_type = 'failed'" ) ) {
			$limit = 100;
			if ( preg_match( '/LIMIT\s+(\d+)/i', $query, $m ) ) {
				$limit = (int) $m[1];
			}

			$failed_rows = array();
			foreach ( $this->events as $event ) {
				if ( 'failed' !== ( $event['event_type'] ?? '' ) ) {
					continue;
				}
				$cid           = (int) ( $event['campaign_id'] ?? 0 );
				$failed_rows[] = array(
					'id'             => (int) ( $event['id'] ?? 0 ),
					'campaign_id'    => $cid,
					'campaign_title' => (string) ( $this->campaigns[ $cid ]['title'] ?? '' ),
					'subscriber_id'  => (int) ( $event['subscriber_id'] ?? 0 ),
					'event_type'     => 'failed',
					'error_code'     => (string) ( $event['error_code'] ?? '' ),
					'created_at'     => (string) ( $event['created_at'] ?? '' ),
				);
			}

			usort(
				$failed_rows,
				static function ( array $a, array $b ): int {
					$cmp = strcmp( $b['created_at'], $a['created_at'] );
					return 0 !== $cmp ? $cmp : ( $b['id'] <=> $a['id'] );
				}
			);

			$failed_rows = array_slice( $failed_rows, 0, $limit );
			return array_map(
				static fn( array $row ): array|object => ARRAY_A === $output ? $row : (object) $row,
				$failed_rows
			);
		}

		if ( str_contains( $query, 'optinotify_campaigns' ) ) {
			$rows = array_values( $this->campaigns );
			usort(
				$rows,
				static fn( array $a, array $b ): int => ( (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 ) )
			);
			return array_map(
				static fn( array $row ): array|object => ARRAY_A === $output ? $row : (object) $row,
				$rows
			);
		}

		return array();
	}

	private function extract_since( string $query ): string {
		if ( preg_match( "/created_at\s*>=\s*'([^']+)'/i", $query, $m ) ) {
			return stripslashes( $m[1] );
		}
		return '';
	}
}

final class AnalyticsTest extends TestCase {

	private AnalyticsTestFakeWPDB $fake_wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->fake_wpdb = new AnalyticsTestFakeWPDB();
		$GLOBALS['wpdb'] = $this->fake_wpdb;

		$GLOBALS['optinotify_test_options'] = array(
			'optinotify_settings' => Activator::get_default_settings(),
		);
		$GLOBALS['optinotify_test_hooks']     = array();
		$GLOBALS['optinotify_test_wc_orders'] = array();
		$_COOKIE                              = array();
		$_REQUEST                             = array();
	}

	protected function tearDown(): void {
		$_COOKIE  = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	public function test_async_webhook_attribution_uses_checkout_pending_meta_once(): void {
		$campaign_id   = 12;
		$subscriber_id = 44;

		$this->fake_wpdb->campaigns[ $campaign_id ] = array(
			'id'            => $campaign_id,
			'title'         => 'Flash Sale',
			'status'        => 'completed',
			'total_revenue' => '0.00',
		);

		$sig          = Crypto::sign_event( $campaign_id, $subscriber_id );
		$cookie_value = $campaign_id . '.' . $subscriber_id . '.' . $sig;

		$_COOKIE['optinotify_attr'] = $cookie_value;

		$order = new \WC_Order(
			array(
				'id'     => 501,
				'total'  => '149.95',
				'status' => 'pending',
			)
		);

		$captured = Analytics::capture_checkout_attribution( $order );
		$this->assertTrue( $captured );
		$this->assertSame( $cookie_value, $order->get_meta( '_optinotify_attr_pending', true ) );
		$this->assertSame( $cookie_value, $order->get_saved_meta( '_optinotify_attr_pending' ) );
		$this->assertSame( 1, $order->save_meta_calls );

		// Simulate async gateway webhook with no browser cookie available.
		$_COOKIE = array();
		$order->set_status( 'processing' );

		$first_finalize  = Analytics::finalize_order_attribution( $order );
		$second_finalize = Analytics::finalize_order_attribution( $order );

		$this->assertTrue( $first_finalize );
		$this->assertFalse( $second_finalize );

		$this->assertSame( $campaign_id, $order->get_meta( '_optinotify_attributed', true ) );
		$this->assertSame( $campaign_id, $order->get_saved_meta( '_optinotify_attributed' ) );
		$this->assertSame( '149.95', $this->fake_wpdb->campaigns[ $campaign_id ]['total_revenue'] );

		$this->assertCount( 1, $this->fake_wpdb->events );
		$event = array_values( $this->fake_wpdb->events )[0];
		$this->assertSame( $campaign_id, $event['campaign_id'] );
		$this->assertSame( $subscriber_id, $event['subscriber_id'] );
		$this->assertSame( 'attributed', $event['event_type'] );
		$this->assertSame( 501, $event['order_id'] );
		$this->assertEqualsWithDelta( 149.95, (float) $event['revenue'], 0.001 );
	}

	public function test_tampered_attribution_cookie_is_rejected(): void {
		$campaign_id   = 7;
		$subscriber_id = 19;
		$valid_sig     = Crypto::sign_event( $campaign_id, $subscriber_id );
		$tampered_sig  = substr( $valid_sig, 0, -1 ) . ( 'a' === substr( $valid_sig, -1 ) ? 'b' : 'a' );

		$this->assertNull( Analytics::parse_and_verify_cookie( $campaign_id . '.' . $subscriber_id . '.' . $tampered_sig ) );
		$this->assertNull( Analytics::parse_and_verify_cookie( '999.' . $subscriber_id . '.' . $valid_sig ) );
		$this->assertNull( Analytics::parse_and_verify_cookie( 'malformed-cookie' ) );
		$this->assertNull( Analytics::parse_and_verify_cookie( '0.1.' . $valid_sig ) );
		$this->assertNull( Analytics::parse_and_verify_cookie( '' ) );

		$order = new \WC_Order(
			array(
				'id'     => 502,
				'total'  => '89.00',
				'status' => 'pending',
			)
		);

		$captured = Analytics::capture_checkout_attribution( $order, $campaign_id . '.' . $subscriber_id . '.' . $tampered_sig );
		$this->assertFalse( $captured );
		$this->assertSame( '', $order->get_meta( '_optinotify_attr_pending', true ) );
		$this->assertSame( 0, $order->save_meta_calls );

		// Tampered _optinotify_attr_pending meta must also be rejected during finalization.
		$this->fake_wpdb->campaigns[ $campaign_id ] = array(
			'id'            => $campaign_id,
			'total_revenue' => '0.00',
		);
		$order->set_status( 'completed' );
		$order->update_meta_data( '_optinotify_attr_pending', $campaign_id . '.' . $subscriber_id . '.' . $tampered_sig );

		$this->assertFalse( Analytics::finalize_order_attribution( $order ) );
		$this->assertSame( '', $order->get_meta( '_optinotify_attributed', true ) );
		$this->assertCount( 0, $this->fake_wpdb->events );
		$this->assertSame( '0.00', $this->fake_wpdb->campaigns[ $campaign_id ]['total_revenue'] );
	}

	public function test_format_csv_rows_neutralizes_formula_injection_and_escapes_fields(): void {
		$campaigns = array(
			array(
				'id'            => 1,
				'title'         => '=CMD("calc")',
				'campaign_type' => 'custom',
				'trigger_event' => '',
				'status'        => 'completed',
				'total_queued'  => 100,
				'total_sent'    => 95,
				'total_failed'  => 5,
				'total_clicked' => 19,
				'total_revenue' => '320.50',
				'target_url'    => '+https://example.test/?q=1,2',
				'utm_campaign'  => '-spring_promo',
				'scheduled_at'  => '',
				'created_at'    => '2026-12-28 10:00:00',
			),
			array(
				'id'            => 2,
				'title'         => "@SUM(A1:A2), \"Special\" Deal\t",
				'campaign_type' => 'automated',
				'trigger_event' => 'sale_started',
				'status'        => 'sent',
				'total_queued'  => 50,
				'total_sent'    => 50,
				'total_failed'  => 0,
				'total_clicked' => 10,
				'total_revenue' => '100.00',
				'target_url'    => "\thttps://example.test/sale",
				'utm_campaign'  => "\rutm_bad",
				'scheduled_at'  => '',
				'created_at'    => '2026-12-28 11:00:00',
			),
		);

		$csv   = Analytics::format_csv_rows( $campaigns );
		$lines = preg_split( "/\r\n|\n/", trim( $csv ) );

		$this->assertIsArray( $lines );
		$this->assertCount( 3, $lines );

		$header = str_getcsv( $lines[0], ',', '"', '' );
		$this->assertSame(
			array(
				'id',
				'title',
				'campaign_type',
				'trigger_event',
				'status',
				'total_queued',
				'total_sent',
				'total_failed',
				'total_clicked',
				'ctr_percent',
				'total_revenue',
				'target_url',
				'utm_campaign',
				'scheduled_at',
				'created_at',
			),
			$header
		);

		$row1 = str_getcsv( $lines[1], ',', '"', '' );
		$this->assertSame( '1', $row1[0] );
		$this->assertSame( '\'=CMD("calc")', $row1[1] );
		$this->assertSame( '20.00', $row1[9] );
		$this->assertSame( '320.50', $row1[10] );
		$this->assertSame( '\'+https://example.test/?q=1,2', $row1[11] );
		$this->assertSame( '\'-spring_promo', $row1[12] );

		$row2 = str_getcsv( $lines[2], ',', '"', '' );
		$this->assertSame( '\'@SUM(A1:A2), "Special" Deal' . "\t", $row2[1] );
		$this->assertSame( "'\thttps://example.test/sale", $row2[11] );
		$this->assertSame( "'\rutm_bad", $row2[12] );
	}

	public function test_unpaid_orders_and_db_failures_do_not_set_attributed_meta(): void {
		$campaign_id   = 3;
		$subscriber_id = 88;
		$sig           = Crypto::sign_event( $campaign_id, $subscriber_id );
		$cookie        = $campaign_id . '.' . $subscriber_id . '.' . $sig;

		$this->fake_wpdb->campaigns[ $campaign_id ] = array(
			'id'            => $campaign_id,
			'total_revenue' => '0.00',
		);

		$order = new \WC_Order(
			array(
				'id'     => 601,
				'total'  => '55.00',
				'status' => 'pending',
			)
		);
		$this->assertTrue( Analytics::capture_checkout_attribution( $order, $cookie ) );

		// Unpaid, empty, and unknown statuses must never attribute.
		$this->assertFalse( Analytics::finalize_order_attribution( $order ) );
		$order->set_status( 'failed' );
		$this->assertFalse( Analytics::finalize_order_attribution( $order ) );
		$order->set_status( 'on-hold' );
		$this->assertFalse( Analytics::finalize_order_attribution( $order ) );
		$order->set_status( '' );
		$this->assertFalse( Analytics::finalize_order_attribution( $order ) );
		$order->set_status( 'unknown-status' );
		$this->assertFalse( Analytics::finalize_order_attribution( $order ) );
		$this->assertSame( '', $order->get_meta( '_optinotify_attributed', true ) );
		$this->assertCount( 0, $this->fake_wpdb->events );

		// DB insert failure must return false and NOT set _optinotify_attributed.
		$order->set_status( 'processing' );
		$this->fake_wpdb->fail_insert = true;
		$this->assertFalse( Analytics::finalize_order_attribution( $order ) );
		$this->assertSame( '', $order->get_meta( '_optinotify_attributed', true ) );

		// DB update query failure must roll back inserted event row, return false, and NOT set _optinotify_attributed.
		$this->fake_wpdb->fail_insert = false;
		$this->fake_wpdb->fail_query  = true;
		$this->assertFalse( Analytics::finalize_order_attribution( $order ) );
		$this->assertSame( '', $order->get_meta( '_optinotify_attributed', true ) );
		$this->assertCount( 0, $this->fake_wpdb->events );

		// Pre-existing attributed event row for the same order_id must block duplicate insert/increment even if meta is missing.
		$this->fake_wpdb->fail_query = false;
		$this->fake_wpdb->events[99] = array(
			'id'            => 99,
			'campaign_id'   => $campaign_id,
			'subscriber_id' => $subscriber_id,
			'event_type'    => 'attributed',
			'order_id'      => 601,
			'revenue'       => 55.00,
			'created_at'    => gmdate( 'Y-m-d H:i:s' ),
		);
		$this->assertFalse( Analytics::finalize_order_attribution( $order ) );
		$this->assertCount( 1, $this->fake_wpdb->events );
		$this->assertSame( '0.00', $this->fake_wpdb->campaigns[ $campaign_id ]['total_revenue'] );
	}

	public function test_init_registers_classic_block_paid_and_export_hooks(): void {
		Analytics::init();

		$campaign_id   = 9;
		$subscriber_id = 31;
		$sig           = Crypto::sign_event( $campaign_id, $subscriber_id );
		$cookie        = $campaign_id . '.' . $subscriber_id . '.' . $sig;

		$this->fake_wpdb->campaigns[ $campaign_id ] = array(
			'id'            => $campaign_id,
			'total_revenue' => '10.00',
		);

		$_COOKIE['optinotify_attr'] = $cookie;

		$order = new \WC_Order(
			array(
				'id'     => 701,
				'total'  => '40.00',
				'status' => 'pending',
			)
		);
		$GLOBALS['optinotify_test_wc_orders'][701] = $order;

		// Simulate Block Checkout capture hook.
		do_action( 'woocommerce_store_api_checkout_order_processed', $order );
		$this->assertSame( $cookie, $order->get_meta( '_optinotify_attr_pending', true ) );

		// Simulate Classic Checkout capture hook (order ID is 0 prior to WC save -> skips save_meta_data()).
		$classic_order = new \WC_Order(
			array(
				'id'     => 0,
				'total'  => '25.00',
				'status' => 'pending',
			)
		);
		do_action( 'woocommerce_checkout_create_order', $classic_order, array() );
		$this->assertSame( $cookie, $classic_order->get_meta( '_optinotify_attr_pending', true ) );
		$this->assertSame( 0, $classic_order->save_meta_calls );

		// Simulate thankyou while still unpaid: must NOT attribute.
		do_action( 'woocommerce_thankyou', 701 );
		$this->assertSame( '', $order->get_meta( '_optinotify_attributed', true ) );

		// Simulate paid transition + thankyou fallback: attributes once.
		$order->set_status( 'completed' );
		do_action( 'woocommerce_order_status_completed', 701, $order );
		do_action( 'woocommerce_thankyou', 701 );

		$this->assertSame( $campaign_id, $order->get_meta( '_optinotify_attributed', true ) );
		$this->assertSame( '50.00', $this->fake_wpdb->campaigns[ $campaign_id ]['total_revenue'] );
		$this->assertCount( 1, $this->fake_wpdb->events );
		$this->assertArrayHasKey( 'admin_post_optinotify_export_csv', $GLOBALS['optinotify_test_hooks']['action'] );

		// Verify permission and nonce gates on CSV export handler.
		$GLOBALS['optinotify_test_capabilities'] = array();
		try {
			Analytics::handle_csv_export();
			$this->fail( 'Expected wp_die for unauthorized user.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}

		$GLOBALS['optinotify_test_capabilities'] = array( 'manage_options' => true );
		$_REQUEST['_wpnonce']                     = 'bad-nonce';
		try {
			Analytics::handle_csv_export();
			$this->fail( 'Expected wp_die for invalid nonce.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}

		// Verify streaming CSV output with formula neutralization.
		$this->fake_wpdb->campaigns[ $campaign_id ]['title'] = '=EVIL()';
		ob_start();
		Analytics::stream_csv_export();
		$streamed = (string) ob_get_clean();
		$this->assertStringContainsString( 'id,title,campaign_type', $streamed );
		$this->assertStringContainsString( '\'=EVIL()', $streamed );
	}

	public function test_kpis_timeseries_and_error_logs(): void {
		$today     = gmdate( 'Y-m-d' );
		$yesterday = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );

		$this->fake_wpdb->subscribers = array(
			1 => array( 'id' => 1, 'status' => 'active' ),
			2 => array( 'id' => 2, 'status' => 'active' ),
			3 => array( 'id' => 3, 'status' => 'stale' ),
			4 => array( 'id' => 4, 'status' => 'unsubscribed' ),
		);

		$this->fake_wpdb->campaigns = array(
			10 => array( 'id' => 10, 'title' => 'Summer Drop' ),
		);

		$this->fake_wpdb->events = array(
			1 => array( 'id' => 1, 'campaign_id' => 10, 'subscriber_id' => 1, 'event_type' => 'sent', 'error_code' => '', 'revenue' => 0, 'created_at' => $yesterday . ' 12:00:00' ),
			2 => array( 'id' => 2, 'campaign_id' => 10, 'subscriber_id' => 2, 'event_type' => 'sent', 'error_code' => '', 'revenue' => 0, 'created_at' => $today . ' 10:00:00' ),
			3 => array( 'id' => 3, 'campaign_id' => 10, 'subscriber_id' => 3, 'event_type' => 'failed', 'error_code' => 'UNREGISTERED', 'revenue' => 0, 'created_at' => $today . ' 10:05:00' ),
			4 => array( 'id' => 4, 'campaign_id' => 10, 'subscriber_id' => 1, 'event_type' => 'clicked', 'error_code' => '', 'revenue' => 0, 'created_at' => $today . ' 10:10:00' ),
			5 => array( 'id' => 5, 'campaign_id' => 10, 'subscriber_id' => 1, 'event_type' => 'attributed', 'error_code' => '', 'revenue' => 75.25, 'created_at' => $today . ' 10:15:00' ),
		);

		$kpis = Analytics::get_kpis( 7 );
		$this->assertSame( 2, $kpis['active_subscribers'] );
		$this->assertSame( 1, $kpis['stale_subscribers'] );
		$this->assertSame( 1, $kpis['unsubscribed_count'] );
		$this->assertSame( 2, $kpis['inactive_subscribers'] );
		$this->assertSame( 2, $kpis['total_sent'] );
		$this->assertSame( 1, $kpis['total_failed'] );
		$this->assertEqualsWithDelta( 66.67, $kpis['delivery_success_rate'], 0.01 );
		$this->assertSame( 1, $kpis['total_clicks'] );
		$this->assertEqualsWithDelta( 50.0, $kpis['ctr'], 0.01 );
		$this->assertSame( 1, $kpis['attributed_orders'] );
		$this->assertEqualsWithDelta( 75.25, $kpis['total_revenue'], 0.001 );

		$series = Analytics::get_timeseries( 3 );
		$this->assertCount( 3, $series );
		$this->assertSame( $today, $series[2]['date'] );
		$this->assertSame( 1, $series[2]['sent'] );
		$this->assertSame( 1, $series[2]['failed'] );
		$this->assertSame( 1, $series[2]['clicked'] );
		$this->assertSame( 1, $series[2]['attributed'] );
		$this->assertEqualsWithDelta( 75.25, $series[2]['revenue'], 0.001 );

		$errors = Analytics::get_error_logs( 10 );
		$this->assertCount( 1, $errors );
		$this->assertSame( 'UNREGISTERED', $errors[0]['error_code'] );
		$this->assertSame( 'Summer Drop', $errors[0]['campaign_title'] );
	}

	public function test_wc_hook_callbacks_accept_numeric_string_order_ids(): void {
		$cookie_value = '10.20.' . Crypto::sign_event( 10, 20 );
		$order        = new \WC_Order(
			array(
				'id'     => 123,
				'total'  => '55.00',
				'status' => 'processing',
				'meta'   => array(
					'_optinotify_attr_pending' => $cookie_value,
				),
			)
		);
		$GLOBALS['optinotify_test_wc_orders'][123] = $order;

		$this->fake_wpdb->campaigns[10] = array(
			'id'            => 10,
			'total_revenue' => '0.00',
		);

		Analytics::handle_order_paid_status( '123' );
		$this->assertCount( 1, $this->fake_wpdb->events );
		$event = reset( $this->fake_wpdb->events );
		$this->assertSame( 123, $event['order_id'] );

		Analytics::handle_thankyou( '123' );
		// Deduplicated so event count remains 1, and no TypeError thrown.
		$this->assertCount( 1, $this->fake_wpdb->events );
	}
}
