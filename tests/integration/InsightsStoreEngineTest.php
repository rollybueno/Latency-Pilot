<?php
/**
 * Finding lifecycle, engine concurrency and budgets, REST authorization, retention.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\integration;

require_once __DIR__ . '/TestCase.php';

use LatencyPilot\Config;
use LatencyPilot\Insights\Engine;
use LatencyPilot\Insights\FindingStore;
use LatencyPilot\Insights\InsightsConfig;
use LatencyPilot\Insights\Observation;
use LatencyPilot\Insights\RuleRegistry;
use LatencyPilot\Meta;
use LatencyPilot\Storage\DatabaseWriter;
use LatencyPilot\Storage\Lock;
use LatencyPilot\Storage\Retention;
use LatencyPilot\Storage\Tables;

final class InsightsStoreEngineTest extends TestCase {

	private const HOUR = 3600000;

	private function obs( string $subject = 'frontend|GET front-page', int $severity = 3 ): Observation {
		return new Observation( 'txn.slow', 'transaction', $subject, $severity, 'medium', array( 'p95_ms' => 1500 ), 100, 50, 5000, '', 'unknown', 'frontend' );
	}

	private function sync( FindingStore $s, array $obs, int $now_ms ): array {
		return $s->sync( 1, $obs, array( 'txn.slow' ), $now_ms, 48 * self::HOUR, 10 * 60000, array( 0, 86400 ) );
	}

	private function row( string $subject = 'frontend|GET front-page' ): array {
		return $this->rows( Tables::FINDINGS, "subject = '" . esc_sql( $subject ) . "'" )[0];
	}

	public function test_lifecycle_dedup_activate_autoresolve_reopen(): void {
		$s   = new FindingStore();
		$now = 1800000000000;

		$this->assertSame( 1, $this->sync( $s, array( $this->obs() ), $now )['created'] );
		$this->assertSame( 'new', $this->row()['status'] );

		$this->sync( $s, array( $this->obs() ), $now + self::HOUR );
		$this->assertCount( 1, $this->rows( Tables::FINDINGS ), 'Recurrence updates the same record.' );
		$this->assertSame( 'active', $this->row()['status'] );
		$this->assertSame( '2', $this->row()['detections'] );

		// Not detected for longer than the resolve window.
		$st = $this->sync( $s, array(), $now + 60 * self::HOUR );
		$this->assertSame( 1, $st['auto_resolved'] );
		$this->assertSame( 'resolved', $this->row()['status'] );
		$this->assertSame( 'auto', $this->row()['status_by'] );

		// Recurs: reopened.
		$st = $this->sync( $s, array( $this->obs() ), $now + 61 * self::HOUR );
		$this->assertSame( 1, $st['reopened'] );
		$this->assertSame( 'active', $this->row()['status'] );
		$this->assertSame( '1', $this->row()['reopened'] );
		$this->assertSame( '2', $this->row()['days_seen'], 'Detections fell on two distinct calendar days.' );
	}

	public function test_manual_resolution_waits_for_grace_and_dismissal_sticks(): void {
		$s   = new FindingStore();
		$now = (int) floor( microtime( true ) * 1000 );
		$this->sync( $s, array( $this->obs(), $this->obs( 'ajax|POST admin-ajax.php → x' ) ), $now );
		$a = (int) $this->row()['id'];
		$b = (int) $this->row( 'ajax|POST admin-ajax.php → x' )['id'];

		$this->assertTrue( $s->set_status( $a, 'resolved', null ) );
		$this->sync( $s, array( $this->obs() ), $now + 60000 );
		$this->assertSame( 'resolved', $this->row()['status'], 'Not reopened within the grace period.' );
		$this->sync( $s, array( $this->obs() ), $now + 20 * 60000 );
		$this->assertSame( 'active', $this->row()['status'], 'Reopened when it recurs after the grace period.' );

		$this->assertTrue( $s->set_status( $b, 'dismissed', null ) );
		$this->sync( $s, array( $this->obs( 'ajax|POST admin-ajax.php → x', 4 ) ), $now + 30 * 60000 );
		$row = $this->row( 'ajax|POST admin-ajax.php → x' );
		$this->assertSame( 'dismissed', $row['status'], 'Analysis never overrides a dismissal.' );
		$this->assertSame( '4', $row['severity'], 'Evidence keeps updating.' );

		$this->assertFalse( $s->set_status( $a, 'bogus', null ) );
		$this->assertFalse( $s->set_status( $a, 'resolved', array( 99 ) ), 'Other sites cannot change it.' );
		$this->assertNull( $s->get( $a, array( 99 ) ) );
	}

	public function test_query_filters_and_counts(): void {
		$s   = new FindingStore();
		$now = (int) floor( microtime( true ) * 1000 );
		$this->sync( $s, array( $this->obs( 'frontend|GET a', 5 ), $this->obs( 'frontend|GET b', 2 ) ), $now );
		$counts = $s->counts( null );
		$this->assertSame( 1, $counts['critical'] );
		$this->assertSame( 1, $counts['low'] );
		$this->assertSame( 1, $s->query( array( 'severity' => 5 ), null, 1, 10 )['total'] );
		$this->assertSame( 1, $s->query( array( 'search' => 'GET b' ), null, 1, 10 )['total'] );
		$this->assertSame( 2, $s->query( array( 'category' => 'transactions' ), null, 1, 10 )['total'] );
		$this->assertSame( 'frontend|GET a', $s->query( array(), null, 1, 10 )['items'][0]['subject'], 'Highest priority first.' );
	}

	public function test_retention_prunes_old_closed_findings(): void {
		$s   = new FindingStore();
		$old = (int) floor( microtime( true ) * 1000 ) - 200 * 24 * self::HOUR;
		$this->sync( $s, array( $this->obs() ), $old );
		$s->set_status( (int) $this->row()['id'], 'resolved', null );
		$out = ( new Retention( new Config() ) )->run( 5000 );
		$this->assertSame( 1, $out['findings'] );
		$this->assertCount( 0, $this->rows( Tables::FINDINGS ) );
	}

	private function seed_slow_ajax( int $n ): void {
		$now = (int) floor( microtime( true ) * 1000 );
		$rows = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$rows[] = array(
				'blog_id'      => 1,
				'trace_id'     => bin2hex( random_bytes( 16 ) ),
				'started_ms'   => $now - 60000,
				'recorded_ms'  => $now - 60000,
				'type'         => 'ajax',
				'name'         => 'POST admin-ajax.php → slow_thing',
				'method'       => 'POST',
				'status'       => 200,
				'duration_us'  => 2500000,
				'memory_peak'  => 1000,
				'db_queries'   => 10,
				'db_time_us'   => null,
				'http_count'   => 0,
				'http_time_us' => 0,
				'is_error'     => 0,
				'in_sample'    => 1,
				'weight'       => 1.0,
				'component'    => 'plugin:thing',
			);
		}
		DatabaseWriter::insert( Tables::name( Tables::TRANSACTIONS ), $rows );
	}

	public function test_engine_end_to_end_bounded_and_reported(): void {
		$this->seed_slow_ajax( 30 );
		$engine = new Engine( new Config(), new InsightsConfig(), new RuleRegistry(), new FindingStore() );
		$report = $engine->run( 20000 );
		$this->assertSame( 'complete', $report['status'] );
		$this->assertSame( array(), $report['errors'] );
		$this->assertGreaterThanOrEqual( 30, $report['rules'] );
		$this->assertArrayHasKey( 'queries', $report );
		$this->assertLessThan( 200, $report['queries'], 'Bounded number of queries.' );
		$found = $this->rows( Tables::FINDINGS, "rule = 'txn.slow'" );
		$this->assertCount( 1, $found );
		$this->assertSame( 'plugin:thing', $found[0]['component'] );
	}

	public function test_engine_respects_lock_disable_and_rule_switches(): void {
		$this->seed_slow_ajax( 30 );
		$this->assertTrue( Lock::acquire( Engine::LOCK, 0 ) );
		try {
			// Named locks are per connection; simulate a second process by checking the locked branch via a separate connection.
			$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$this->assertSame( '0', (string) $other->get_var( $other->prepare( 'SELECT IS_FREE_LOCK(%s)', 'latency_pilot_insights:' . md5( DB_NAME . $GLOBALS['wpdb']->base_prefix ) ) ), 'Lock is held while a run is in progress.' );
		} finally {
			Lock::release( Engine::LOCK );
		}

		$disabled = new Engine( new Config(), new InsightsConfig( array( 'enabled' => false ) ), new RuleRegistry(), new FindingStore() );
		$this->assertSame( 'disabled', $disabled->run()['status'] );

		$no_slow = new Engine( new Config(), new InsightsConfig( array( 'disabled_rules' => array( 'txn.slow' ) ) ), new RuleRegistry(), new FindingStore() );
		$no_slow->run();
		$this->assertCount( 0, $this->rows( Tables::FINDINGS, "rule = 'txn.slow'" ), 'Disabled rules are not evaluated.' );

		$tiny = new Engine( new Config(), new InsightsConfig(), new RuleRegistry(), new FindingStore() );
		$r    = $tiny->run( 0 );
		$this->assertSame( 'partial', $r['status'], 'A zero budget skips rules instead of overrunning.' );
		$this->assertNotEmpty( $r['skipped'] );
	}

	public function test_insights_rest_authorization(): void {
		do_action( 'rest_api_init', rest_get_server() );
		$this->seed_slow_ajax( 30 );
		( new Engine( new Config(), new InsightsConfig(), new RuleRegistry(), new FindingStore() ) )->run();
		$id = (int) $this->rows( Tables::FINDINGS )[0]['id'];
		$ns = '/' . Meta::REST_NAMESPACE;

		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( new \WP_REST_Request( 'GET', "{$ns}/insights" ) )->get_status() );
		$this->assertSame( 401, rest_do_request( new \WP_REST_Request( 'GET', "{$ns}/insights/{$id}" ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'GET', "{$ns}/insights" ) )->get_status() );

		// A role that may view but not manage.
		add_role( 'lp_viewer', 'Viewer', array( 'read' => true, Meta::CAP_VIEW => true ) );
		$viewer = self::factory()->user->create( array( 'role' => 'lp_viewer' ) );
		if ( is_multisite() ) {
			grant_super_admin( $viewer ); // Viewing on multisite requires network scope by default.
		}
		wp_set_current_user( $viewer );
		if ( ! is_multisite() ) {
			$this->assertSame( 200, rest_do_request( new \WP_REST_Request( 'GET', "{$ns}/insights" ) )->get_status() );
			$post = new \WP_REST_Request( 'POST', "{$ns}/insights/{$id}" );
			$post->set_param( 'status', 'dismissed' );
			$this->assertSame( 403, rest_do_request( $post )->get_status(), 'Viewers cannot change findings.' );
			$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'POST', "{$ns}/insights/run" ) )->get_status() );
		}

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$list = rest_do_request( new \WP_REST_Request( 'GET', "{$ns}/insights" ) );
		$this->assertSame( 200, $list->get_status() );
		$this->assertArrayHasKey( 'counts', $list->get_data() );

		$detail = rest_do_request( new \WP_REST_Request( 'GET', "{$ns}/insights/{$id}" ) )->get_data();
		foreach ( array( 'title', 'what', 'verified', 'suspected', 'recommendations', 'metrics', 'traces', 'impact_ms', 'occurrences', 'first_seen_ms' ) as $k ) {
			$this->assertArrayHasKey( $k, $detail, $k );
		}

		$bad = new \WP_REST_Request( 'POST', "{$ns}/insights/{$id}" );
		$bad->set_param( 'status', 'deleted' );
		$this->assertSame( 400, rest_do_request( $bad )->get_status() );

		$ok = new \WP_REST_Request( 'POST', "{$ns}/insights/{$id}" );
		$ok->set_param( 'status', 'resolved' );
		$res = rest_do_request( $ok );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'resolved', $res->get_data()['status'] );

		$this->assertSame( 404, rest_do_request( new \WP_REST_Request( 'GET', "{$ns}/insights/999999" ) )->get_status() );

		$set = new \WP_REST_Request( 'POST', "{$ns}/insights/settings" );
		$set->set_param( 'settings', array( 'window_hours' => 9999, 'disabled_rules' => array( 'txn.slow', '<script>' ), 'thresholds' => array( 'txn.slow.frontend_ms' => 5 ), 'evil' => 1 ) );
		$saved = rest_do_request( $set )->get_data()['settings'];
		$this->assertSame( 168, $saved['window_hours'] );
		$this->assertSame( array( 'txn.slow' ), $saved['disabled_rules'] );
		$this->assertArrayNotHasKey( 'evil', $saved );
		$rules = rest_do_request( new \WP_REST_Request( 'GET', "{$ns}/insights/settings" ) )->get_data()['rules'];
		$slow  = array_values( array_filter( $rules, static fn( array $r ): bool => 'txn.slow' === $r['id'] ) )[0];
		$this->assertFalse( $slow['enabled'] );
		$this->assertSame( 50.0, (float) $slow['params'][0]['value'], 'Out-of-range thresholds are clamped to the minimum.' );
		InsightsConfig::load()->save( InsightsConfig::defaults() );
	}
}
