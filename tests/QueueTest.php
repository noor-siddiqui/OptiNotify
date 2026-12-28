<?php
/**
 * Unit tests for OptiNotify\Queue.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

/**
 * In-memory WPDB double implementing the subset of SQL queries used by OptiNotify\Queue.
 */
final class QueueTestFakeWPDB extends OptiNotify_Test_WPDB {

	/** @var array<int, array<string, mixed>> */
	public array $subscribers = array();

	/** @var array<int, array<string, mixed>> */
	public array $campaigns = array();

	/** @var array<int, array<string, mixed>> */
	public array $events = array();

	public int $insert_id = 0;

	public function get_row( string $query, string $output = OBJECT ): array|object|null {
		if ( preg_match( '/FROM\s+\w+optinotify_campaigns\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $m ) ) {
			$row = $this->campaigns[ (int) $m[1] ] ?? null;
			return $this->format_row( $row, $output );
		}

		if ( preg_match( '/FROM\s+\w+optinotify_subscribers\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $m ) ) {
			$row = $this->subscribers[ (int) $m[1] ] ?? null;
			if ( null !== $row && preg_match( "/AND\s+status\s*=\s*'active'/i", $query ) && 'active' !== $row['status'] ) {
				return null;
			}
			return $this->format_row( $row, $output );
		}

		return null;
	}

	public function get_var( string $query ): mixed {
		if ( preg_match( '/SELECT\s+(?:COALESCE\(\s*)?MAX\(\s*id\s*\)/i', $query ) && str_contains( $query, 'optinotify_subscribers' ) ) {
			if ( empty( $this->subscribers ) ) {
				return 0;
			}
			return max( array_keys( $this->subscribers ) );
		}

		return null;
	}

	public function get_results( string $query, string $output = OBJECT ): array {
		if ( ! str_contains( $query, 'optinotify_subscribers' ) ) {
			return array();
		}

		$min_id = 0;
		$max_id = PHP_INT_MAX;
		$limit  = PHP_INT_MAX;

		if ( preg_match( '/id\s*>\s*(\d+)/i', $query, $m ) ) {
			$min_id = (int) $m[1];
		}
		if ( preg_match( '/id\s*<=\s*(\d+)/i', $query, $m ) ) {
			$max_id = (int) $m[1];
		}
		if ( preg_match( '/LIMIT\s+(\d+)/i', $query, $m ) ) {
			$limit = (int) $m[1];
		}

		$only_active = (bool) preg_match( "/status\s*=\s*'active'/i", $query );

		ksort( $this->subscribers );
		$results = array();

		foreach ( $this->subscribers as $id => $row ) {
			if ( $only_active && 'active' !== ( $row['status'] ?? '' ) ) {
				continue;
			}
			if ( $id <= $min_id || $id > $max_id ) {
				continue;
			}
			$results[] = $this->format_row( $row, $output );
			if ( count( $results ) >= $limit ) {
				break;
			}
		}

		return $results;
	}

	public function insert( string $table, array $data, array|string|null $format = null ): int|false {
		if ( str_ends_with( $table, 'optinotify_events' ) ) {
			$this->insert_id                  = count( $this->events ) + 1;
			$data['id']                       = $this->insert_id;
			$this->events[ $this->insert_id ] = $data;
			return 1;
		}

		if ( str_ends_with( $table, 'optinotify_campaigns' ) ) {
			$this->insert_id                     = empty( $this->campaigns ) ? 1 : max( array_keys( $this->campaigns ) ) + 1;
			$data['id']                          = $this->insert_id;
			$this->campaigns[ $this->insert_id ] = $data;
			return 1;
		}

		if ( str_ends_with( $table, 'optinotify_subscribers' ) ) {
			$this->insert_id                       = empty( $this->subscribers ) ? 1 : max( array_keys( $this->subscribers ) ) + 1;
			$data['id']                            = $this->insert_id;
			$this->subscribers[ $this->insert_id ] = $data;
			return 1;
		}

		return false;
	}

	public function update( string $table, array $data, array $where, array|string|null $format = null, array|string|null $where_format = null ): int|false {
		$id = isset( $where['id'] ) ? (int) $where['id'] : 0;

		if ( str_ends_with( $table, 'optinotify_campaigns' ) && isset( $this->campaigns[ $id ] ) ) {
			$this->campaigns[ $id ] = array_merge( $this->campaigns[ $id ], $data );
			return 1;
		}

		if ( str_ends_with( $table, 'optinotify_subscribers' ) && isset( $this->subscribers[ $id ] ) ) {
			$this->subscribers[ $id ] = array_merge( $this->subscribers[ $id ], $data );
			return 1;
		}

		return 0;
	}

	public function query( string $sql ): int|bool {
		$this->queries[] = $sql;

		if ( preg_match( '/UPDATE\s+\w+optinotify_campaigns\s+SET\s+total_queued\s*=\s*total_queued\s*\+\s*(\d+),\s*total_sent\s*=\s*total_sent\s*\+\s*(\d+),\s*total_failed\s*=\s*total_failed\s*\+\s*(\d+)\s+WHERE\s+id\s*=\s*(\d+)/i', $sql, $m ) ) {
			$id = (int) $m[4];
			if ( ! isset( $this->campaigns[ $id ] ) ) {
				return 0;
			}
			$this->campaigns[ $id ]['total_queued'] = (int) $this->campaigns[ $id ]['total_queued'] + (int) $m[1];
			$this->campaigns[ $id ]['total_sent']   = (int) $this->campaigns[ $id ]['total_sent'] + (int) $m[2];
			$this->campaigns[ $id ]['total_failed'] = (int) $this->campaigns[ $id ]['total_failed'] + (int) $m[3];
			return 1;
		}

		if ( preg_match( "/DELETE\s+FROM\s+\w+optinotify_events\s+WHERE\s+created_at\s*<\s*'([^']+)'/i", $sql, $m ) ) {
			$cutoff  = $m[1];
			$deleted = 0;
			foreach ( $this->events as $id => $event ) {
				if ( (string) ( $event['created_at'] ?? '' ) < $cutoff ) {
					unset( $this->events[ $id ] );
					++$deleted;
				}
			}
			return $deleted;
		}

		return parent::query( $sql );
	}

	private function format_row( ?array $row, string $output ): array|object|null {
		if ( null === $row ) {
			return null;
		}
		return ARRAY_A === $output ? $row : (object) $row;
	}
}

final class QueueTest extends TestCase {

	private QueueTestFakeWPDB $wpdb;
	private mixed $original_wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->original_wpdb = $GLOBALS['wpdb'];
		$this->wpdb          = new QueueTestFakeWPDB();
		$GLOBALS['wpdb']     = $this->wpdb;

		$GLOBALS['optinotify_test_options']               = array();
		$GLOBALS['optinotify_test_option_autoloads']      = array();
		$GLOBALS['optinotify_test_fail_update_options']   = array();
		$GLOBALS['optinotify_test_transients']            = array();
		$GLOBALS['optinotify_test_transient_expirations'] = array();
		$GLOBALS['optinotify_test_http_handler']          = null;
		$GLOBALS['optinotify_test_http_requests']         = array();
		$GLOBALS['optinotify_test_hooks']                 = array();
		$GLOBALS['optinotify_test_as_actions']            = array();
		$GLOBALS['optinotify_test_wp_cron']               = array();
		$GLOBALS['optinotify_test_unscheduled']           = array();

		$this->seed_fcm_credentials();
	}

	protected function tearDown(): void {
		\OptiNotify\FCM_V1::set_http_runner( null );
		$GLOBALS['wpdb'] = $this->original_wpdb;
		parent::tearDown();
	}

	private function seed_fcm_credentials(): void {
		$key = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		$pem = '';
		openssl_pkey_export( $key, $pem );

		\OptiNotify\Crypto::save_service_account(
			(string) wp_json_encode(
				array(
					'project_id'   => 'optinotify-queue-test',
					'client_email' => 'push@optinotify-queue-test.iam.gserviceaccount.com',
					'private_key'  => $pem,
				)
			)
		);

		set_transient( 'optinotify_fcm_oauth_token', 'test-bearer-token', 3000 );
	}

	private function seed_subscriber( int $id, string $raw_token, array $topics = array(), string $status = 'active' ): void {
		$encrypted = \OptiNotify\Crypto::encrypt( $raw_token );
		$this->assertIsString( $encrypted );

		$this->wpdb->subscribers[ $id ] = array(
			'id'              => $id,
			'user_id'         => null,
			'token_hash'      => \OptiNotify\Crypto::hash_token( $raw_token ),
			'token_encrypted' => $encrypted,
			'platform'        => 'desktop',
			'browser'         => 'chrome',
			'topics'          => (string) wp_json_encode( $topics ),
			'status'          => $status,
			'consent_at'      => '2026-12-01 00:00:00',
			'last_seen_at'    => '2026-12-01 00:00:00',
			'created_at'      => '2026-12-01 00:00:00',
		);
	}

	private function seed_campaign( int $id, array $overrides = array() ): void {
		$this->wpdb->campaigns[ $id ] = array_merge(
			array(
				'id'            => $id,
				'title'         => 'Flash Sale',
				'body'          => '25% off everything today!',
				'image_url'     => '',
				'target_url'    => 'https://example.test/sale/',
				'utm_campaign'  => 'flash-sale',
				'campaign_type' => 'custom',
				'trigger_event' => '',
				'target_topics' => '[]',
				'status'        => 'draft',
				'scheduled_at'  => null,
				'total_queued'  => 0,
				'total_sent'    => 0,
				'total_failed'  => 0,
				'total_clicked' => 0,
				'total_revenue' => '0.00',
				'created_by'    => 1,
				'created_at'    => '2026-12-28 00:00:00',
			),
			$overrides
		);
	}

	public function test_pause_resume_preserves_cursor_and_snapshot_bounds(): void {
		update_option( 'optinotify_settings', array( 'batch_size' => 2 ) );

		$this->seed_subscriber( 1, 'token-sub-1', array( 'offers' ) );
		$this->seed_subscriber( 2, 'token-sub-2', array( 'offers' ) );
		$this->seed_subscriber( 3, 'token-sub-3', array( 'offers' ) );
		$this->seed_subscriber( 4, 'token-sub-4', array( 'offers' ) );
		$this->seed_campaign( 10 );

		$sent_subscriber_ids = array();
		\OptiNotify\FCM_V1::set_http_runner(
			static function ( string $url, array $headers, string $body ) use ( &$sent_subscriber_ids ): array {
				$decoded = json_decode( $body, true );
				$sent_subscriber_ids[] = (int) ( $decoded['message']['data']['subscriber_id'] ?? 0 );
				return array(
					'http_code' => 200,
					'body'      => '{"name":"projects/optinotify-queue-test/messages/1"}',
				);
			}
		);

		$this->assertTrue( \OptiNotify\Queue::enqueue_campaign( 10 ) );
		$this->assertSame( 'queued', $this->wpdb->campaigns[10]['status'] );
		$this->assertCount( 1, $GLOBALS['optinotify_test_as_actions'] );
		$this->assertSame( 'optinotify_process_batch', $GLOBALS['optinotify_test_as_actions'][0]['hook'] );
		$this->assertSame( array( 10 ), $GLOBALS['optinotify_test_as_actions'][0]['args'] );

		// First batch processes subscribers 1 and 2, snapshots max_subscriber_id = 4.
		\OptiNotify\Queue::process_batch( 10 );

		$this->assertSame( array( 1, 2 ), $sent_subscriber_ids );
		$this->assertSame( 'sending', $this->wpdb->campaigns[10]['status'] );
		$this->assertSame( 2, $this->wpdb->campaigns[10]['total_sent'] );

		$cursors = get_option( 'optinotify_campaign_cursors' );
		$this->assertSame( false, $GLOBALS['optinotify_test_option_autoloads']['optinotify_campaign_cursors'] );
		$this->assertSame(
			array(
				'last_subscriber_id' => 2,
				'max_subscriber_id'  => 4,
			),
			$cursors[10]
		);

		// Pause campaign and insert subscriber 5 mid-send.
		$this->assertTrue( \OptiNotify\Queue::pause_campaign( 10 ) );
		$this->assertSame( 'paused', $this->wpdb->campaigns[10]['status'] );
		$this->seed_subscriber( 5, 'token-sub-5', array( 'offers' ) );

		// While paused, process_batch must be a no-op.
		\OptiNotify\Queue::process_batch( 10 );
		$this->assertSame( array( 1, 2 ), $sent_subscriber_ids );

		// Resume campaign; cursor bounds must remain intact.
		$this->assertTrue( \OptiNotify\Queue::resume_campaign( 10 ) );
		$this->assertSame( 'queued', $this->wpdb->campaigns[10]['status'] );

		$sent_subscriber_ids = array();
		\OptiNotify\Queue::process_batch( 10 );

		// Only subscribers 3 and 4 may be sent (never 1, 2, or 5).
		$this->assertSame( array( 3, 4 ), $sent_subscriber_ids );
		$this->assertSame( 'completed', $this->wpdb->campaigns[10]['status'] );
		$this->assertSame( 4, $this->wpdb->campaigns[10]['total_queued'] );
		$this->assertSame( 4, $this->wpdb->campaigns[10]['total_sent'] );
		$this->assertSame( 0, $this->wpdb->campaigns[10]['total_failed'] );

		$cursors_after = get_option( 'optinotify_campaign_cursors', array() );
		$this->assertArrayNotHasKey( 10, $cursors_after );
	}

	public function test_stale_tokens_are_pruned_and_retryable_tokens_schedule_backoff(): void {
		update_option( 'optinotify_settings', array( 'batch_size' => 50 ) );

		$this->seed_subscriber( 1, 'raw-secret-token-stale', array() );
		$this->seed_subscriber( 2, 'raw-secret-token-retry', array() );
		$this->seed_campaign( 20 );

		$runner_responses = array(
			'raw-secret-token-stale' => array(
				'http_code' => 404,
				'body'      => '{"error":{"status":"NOT_FOUND","details":[{"@type":"type.googleapis.com/google.firebase.fcm.v1.FcmError","errorCode":"UNREGISTERED"}]}}',
			),
			'raw-secret-token-retry' => array(
				'http_code' => 503,
				'body'      => '{"error":{"status":"UNAVAILABLE"}}',
			),
		);

		\OptiNotify\FCM_V1::set_http_runner(
			static function ( string $url, array $headers, string $body ) use ( &$runner_responses ): array {
				$decoded = json_decode( $body, true );
				$token   = (string) ( $decoded['message']['token'] ?? '' );
				return $runner_responses[ $token ];
			}
		);

		\OptiNotify\Queue::enqueue_campaign( 20 );
		$GLOBALS['optinotify_test_as_actions'] = array();

		$before_batch = time();
		\OptiNotify\Queue::process_batch( 20 );

		// Subscriber 1 must be pruned as stale.
		$this->assertSame( 'stale', $this->wpdb->subscribers[1]['status'] );
		$this->assertSame( 'active', $this->wpdb->subscribers[2]['status'] );

		// Subscriber 2 must be scheduled for retry attempt 1 with delay 60s and NO raw token in args.
		$retry_actions = array_values(
			array_filter(
				$GLOBALS['optinotify_test_as_actions'],
				static fn( array $a ): bool => 'optinotify_process_retry' === $a['hook']
			)
		);
		$this->assertCount( 1, $retry_actions );
		$this->assertSame( array( 20, 2, 1 ), $retry_actions[0]['args'] );
		$this->assertStringNotContainsString( 'raw-secret-token-retry', (string) wp_json_encode( $retry_actions[0] ) );
		$this->assertGreaterThanOrEqual( $before_batch + 55, $retry_actions[0]['timestamp'] );
		$this->assertLessThanOrEqual( $before_batch + 65, $retry_actions[0]['timestamp'] );

		// Attempt 1 fails retryably -> schedules attempt 2 with delay 300s.
		$GLOBALS['optinotify_test_as_actions'] = array();
		$before_r1 = time();
		\OptiNotify\Queue::process_retry( 20, 2, 1 );
		$this->assertCount( 1, $GLOBALS['optinotify_test_as_actions'] );
		$this->assertSame( array( 20, 2, 2 ), $GLOBALS['optinotify_test_as_actions'][0]['args'] );
		$this->assertGreaterThanOrEqual( $before_r1 + 295, $GLOBALS['optinotify_test_as_actions'][0]['timestamp'] );
		$this->assertLessThanOrEqual( $before_r1 + 305, $GLOBALS['optinotify_test_as_actions'][0]['timestamp'] );

		// Attempt 2 fails retryably -> schedules attempt 3 with delay 900s.
		$GLOBALS['optinotify_test_as_actions'] = array();
		$before_r2 = time();
		\OptiNotify\Queue::process_retry( 20, 2, 2 );
		$this->assertCount( 1, $GLOBALS['optinotify_test_as_actions'] );
		$this->assertSame( array( 20, 2, 3 ), $GLOBALS['optinotify_test_as_actions'][0]['args'] );
		$this->assertGreaterThanOrEqual( $before_r2 + 895, $GLOBALS['optinotify_test_as_actions'][0]['timestamp'] );
		$this->assertLessThanOrEqual( $before_r2 + 905, $GLOBALS['optinotify_test_as_actions'][0]['timestamp'] );

		// Attempt 3 fails retryably -> stops retrying and records failure.
		$GLOBALS['optinotify_test_as_actions'] = array();
		\OptiNotify\Queue::process_retry( 20, 2, 3 );
		$this->assertCount( 0, $GLOBALS['optinotify_test_as_actions'] );
		$this->assertSame( 2, $this->wpdb->campaigns[20]['total_failed'] );
		$this->assertCount( 2, $this->wpdb->events );
	}

	public function test_topic_matching_uses_or_logic_and_empty_targets_all(): void {
		$this->assertTrue( \OptiNotify\Queue::subscriber_matches_topics( array(), array() ) );
		$this->assertTrue( \OptiNotify\Queue::subscriber_matches_topics( array( 'offers' ), array() ) );
		$this->assertTrue( \OptiNotify\Queue::subscriber_matches_topics( array( 'offers' ), array( 'offers', 'new_products' ) ) );
		$this->assertTrue( \OptiNotify\Queue::subscriber_matches_topics( array( 'announcements', 'new_products' ), array( 'offers', 'new_products' ) ) );
		$this->assertFalse( \OptiNotify\Queue::subscriber_matches_topics( array( 'announcements' ), array( 'offers', 'new_products' ) ) );
		$this->assertFalse( \OptiNotify\Queue::subscriber_matches_topics( array(), array( 'offers' ) ) );
	}

	public function test_purge_old_events_respects_retention_days_and_zero_disables(): void {
		$old_date    = gmdate( 'Y-m-d H:i:s', time() - ( 100 * DAY_IN_SECONDS ) );
		$recent_date = gmdate( 'Y-m-d H:i:s', time() - ( 10 * DAY_IN_SECONDS ) );

		$this->wpdb->events[1] = array(
			'id'            => 1,
			'campaign_id'   => 1,
			'subscriber_id' => 1,
			'event_type'    => 'sent',
			'error_code'    => '',
			'created_at'    => $old_date,
		);
		$this->wpdb->events[2] = array(
			'id'            => 2,
			'campaign_id'   => 1,
			'subscriber_id' => 2,
			'event_type'    => 'sent',
			'error_code'    => '',
			'created_at'    => $recent_date,
		);

		// retention_days = 0 disables auto-purge.
		update_option( 'optinotify_settings', array( 'retention_days' => 0 ) );
		$this->assertSame( 0, \OptiNotify\Queue::purge_old_events() );
		$this->assertCount( 2, $this->wpdb->events );

		// retention_days = 90 deletes only events older than 90 days.
		update_option( 'optinotify_settings', array( 'retention_days' => 90 ) );
		$this->assertSame( 1, \OptiNotify\Queue::purge_old_events() );
		$this->assertCount( 1, $this->wpdb->events );
		$this->assertArrayHasKey( 2, $this->wpdb->events );
	}

	public function test_init_registers_hooks_and_schedules_daily_purge(): void {
		\OptiNotify\Queue::init();

		$this->assertArrayHasKey( 'optinotify_process_batch', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 'optinotify_process_retry', $GLOBALS['optinotify_test_hooks']['action'] );
		$this->assertArrayHasKey( 'optinotify_purge_events', $GLOBALS['optinotify_test_hooks']['action'] );

		do_action( 'init' );

		$purge_actions = array_values(
			array_filter(
				$GLOBALS['optinotify_test_as_actions'],
				static fn( array $a ): bool => 'optinotify_purge_events' === $a['hook']
			)
		);
		$this->assertCount( 1, $purge_actions );
		$this->assertSame( 'recurring', $purge_actions[0]['type'] );
		$this->assertSame( DAY_IN_SECONDS, $purge_actions[0]['interval'] );
	}

	public function test_enqueue_scheduled_and_cancel_clear_cursor(): void {
		$this->seed_campaign( 30 );
		$future = gmdate( 'Y-m-d H:i:s', time() + 3600 );

		$this->assertTrue( \OptiNotify\Queue::enqueue_campaign( 30, $future ) );
		$this->assertSame( 'scheduled', $this->wpdb->campaigns[30]['status'] );
		$this->assertSame( $future, $this->wpdb->campaigns[30]['scheduled_at'] );
		$this->assertCount( 1, $GLOBALS['optinotify_test_as_actions'] );
		$this->assertSame( 'single', $GLOBALS['optinotify_test_as_actions'][0]['type'] );

		update_option(
			'optinotify_campaign_cursors',
			array(
				30 => array(
					'last_subscriber_id' => 2,
					'max_subscriber_id'  => 10,
				),
			),
			false
		);

		$this->assertTrue( \OptiNotify\Queue::cancel_campaign( 30 ) );
		$this->assertSame( 'cancelled', $this->wpdb->campaigns[30]['status'] );
		$this->assertArrayNotHasKey( 30, get_option( 'optinotify_campaign_cursors', array() ) );
		$this->assertFalse( \OptiNotify\Queue::cancel_campaign( 30 ) );
	}

	public function test_malformed_payload_is_logged_failed_without_pruning_subscriber(): void {
		$this->seed_subscriber( 1, 'valid-token-1', array() );
		$this->seed_campaign(
			40,
			array(
				'target_url' => 'not-a-valid-url',
			)
		);

		$http_called = false;
		\OptiNotify\FCM_V1::set_http_runner(
			static function () use ( &$http_called ): array {
				$http_called = true;
				return array(
					'http_code' => 200,
					'body'      => '{}',
				);
			}
		);

		\OptiNotify\Queue::enqueue_campaign( 40 );
		\OptiNotify\Queue::process_batch( 40 );

		$this->assertFalse( $http_called );
		$this->assertSame( 'active', $this->wpdb->subscribers[1]['status'] );
		$this->assertSame( 1, $this->wpdb->campaigns[40]['total_failed'] );
		$this->assertSame( 'MALFORMED_PAYLOAD', $this->wpdb->events[1]['error_code'] );
		$this->assertSame( 'completed', $this->wpdb->campaigns[40]['status'] );
	}

	public function test_enqueue_campaign_rejects_disallowed_statuses_and_allows_draft_and_scheduled(): void {
		$disallowed_statuses = array( 'queued', 'sending', 'paused', 'completed', 'cancelled' );
		$next_id             = 50;

		foreach ( $disallowed_statuses as $status ) {
			$this->seed_campaign( $next_id, array( 'status' => $status ) );
			$GLOBALS['optinotify_test_as_actions'] = array();

			$this->assertFalse( \OptiNotify\Queue::enqueue_campaign( $next_id ), "Expected enqueue_campaign() to reject status '{$status}'." );
			$this->assertSame( $status, $this->wpdb->campaigns[ $next_id ]['status'] );
			$this->assertCount( 0, $GLOBALS['optinotify_test_as_actions'] );
			++$next_id;
		}

		// Allowed: 'draft'.
		$this->seed_campaign( 60, array( 'status' => 'draft' ) );
		$GLOBALS['optinotify_test_as_actions'] = array();
		$this->assertTrue( \OptiNotify\Queue::enqueue_campaign( 60 ) );
		$this->assertSame( 'queued', $this->wpdb->campaigns[60]['status'] );
		$this->assertCount( 1, $GLOBALS['optinotify_test_as_actions'] );

		// Allowed: 'scheduled' (unschedules prior batch job before re-queuing).
		$this->seed_campaign( 61, array( 'status' => 'scheduled' ) );
		$GLOBALS['optinotify_test_as_actions']  = array();
		$GLOBALS['optinotify_test_unscheduled'] = array();
		$this->assertTrue( \OptiNotify\Queue::enqueue_campaign( 61 ) );
		$this->assertSame( 'queued', $this->wpdb->campaigns[61]['status'] );
		$this->assertCount( 1, $GLOBALS['optinotify_test_as_actions'] );
		$this->assertNotEmpty( $GLOBALS['optinotify_test_unscheduled'] );
	}
}
