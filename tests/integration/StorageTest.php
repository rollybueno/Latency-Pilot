<?php
/**
 * Migrations, persistence, aggregation, retention, fail-open, REST auth.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\integration;

require_once __DIR__ . '/TestCase.php';

use LatencyPilot\Aggregation\Aggregator;
use LatencyPilot\Classification\RequestContext;
use LatencyPilot\Config;
use LatencyPilot\Meta;
use LatencyPilot\Plugin;
use LatencyPilot\Query\MetricsQuery;
use LatencyPilot\Query\TimeRange;
use LatencyPilot\Storage\DatabaseWriter;
use LatencyPilot\Storage\Migrator;
use LatencyPilot\Storage\Retention;
use LatencyPilot\Storage\Schema;
use LatencyPilot\Storage\State;
use LatencyPilot\Storage\Tables;

final class StorageTest extends TestCase {

	public function test_activation_creates_schema_caps_and_schedules(): void {
		global $wpdb;
		foreach ( Tables::all() as $t ) {
			$this->assertSame( Tables::name( $t ), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Tables::name( $t ) ) ) );
		}
		$this->assertSame( Schema::latest(), (int) State::load()->get( 'db_version' ) );
		$this->assertSame( Schema::latest(), Migrator::migrate(), 'Re-running migrations is a no-op.' );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Meta::CAP_VIEW ) );
		$this->assertNotFalse( wp_next_scheduled( Meta::CRON_AGGREGATE ) );
		\LatencyPilot\Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( Meta::CRON_AGGREGATE ) );
		\LatencyPilot\Lifecycle::ensure_schedules();
	}

	public function test_no_telemetry_in_posts_or_autoloaded_options(): void {
		global $wpdb;
		$c = $this->collector( array( 'trace_sample_rate' => 1.0 ) );
		$c->finish();
		$this->assertCount( 1, $this->rows( Tables::TRANSACTIONS ) );
		$autoloaded = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE option_name LIKE 'latency\\_pilot\\_%'" );
		$this->assertLessThan( 4096, $autoloaded, 'Only small settings/state options exist.' );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type LIKE '%latency%'" ) );
	}

	public function test_end_to_end_aggregation_with_weights_and_percentiles(): void {
		global $wpdb;
		// 20 sampled rows at weight 2 (sample rate 0.5): 1..20 ms; one out-of-sample slow trace.
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->insert_txn( $i * 1000, true, 2.0, 0 === $i % 10 );
		}
		$this->insert_txn( 9000000, false, 0.0, false );
		$wpdb->insert( Tables::name( Tables::HTTP_CALLS ), array( 'blog_id' => 1, 'trace_id' => str_repeat( 'b', 32 ), 'started_ms' => (int) ( microtime( true ) * 1000 ), 'recorded_ms' => 1, 'host' => 'api.test', 'endpoint' => '/v1', 'method' => 'GET', 'status' => 503, 'duration_us' => 5000, 'error_class' => 'http_5xx', 'component' => 'plugin:x', 'weight' => 2, 'in_sample' => 1 ) );

		$result = ( new Aggregator( new Config() ) )->run( 5000 );
		$this->assertSame( 20, $result['transactions'] );
		$this->assertSame( 1, $result['http_calls'] );

		$q     = new MetricsQuery( new Config(), null );
		$range = TimeRange::create( '1h' );
		$s     = $q->summary( $range, 'all', '*' )->stats( $range->seconds() );
		$this->assertSame( 40.0, $s['count'], 'Weighted estimate.' );
		$this->assertSame( 20, $s['samples'] );
		$this->assertSame( 0.1, $s['error_rate'] );
		$this->assertSame( 20.0, $s['max_ms'], 'Out-of-sample trace excluded from aggregates.' );
		$this->assertGreaterThanOrEqual( 19.0, $s['p95_ms'] );
		$this->assertLessThanOrEqual( 20.0, $s['p95_ms'] );

		$http = $q->summary( $range, 'http_host', 'api.test' )->stats( 3600 );
		$this->assertSame( 1.0, $http['error_rate'] );
		$this->assertSame( 'api.test', $wpdb->get_var( 'SELECT host FROM ' . Tables::name( Tables::SERVICES ) ) );

		// Idempotent: running again processes nothing new and does not double count.
		$this->assertSame( 0, ( new Aggregator( new Config() ) )->run( 5000 )['transactions'] );
		$this->assertSame( 40.0, $q->summary( $range, 'all', '*' )->stats( 3600 )['count'] );

		// Late rows merge into existing buckets.
		$this->insert_txn( 1000, true, 2.0, false );
		( new Aggregator( new Config() ) )->run( 5000 );
		$this->assertSame( 42.0, $q->summary( $range, 'all', '*' )->stats( 3600 )['count'] );

		$ranked = $q->ranked( $range, 'txn', null, 'count', 'desc', 1, 10 );
		$this->assertSame( 1, $ranked['total'] );
		$this->assertSame( 'frontend|GET front-page', $ranked['items'][0]['key'] );
	}

	public function test_multisite_isolation_in_queries(): void {
		$this->insert_txn( 5000, true, 1.0, false, 1 );
		$this->insert_txn( 7000, true, 1.0, false, 2 );
		( new Aggregator( new Config() ) )->run( 5000 );
		$range = TimeRange::create( '1h' );
		$this->assertSame( 1.0, ( new MetricsQuery( new Config(), array( 2 ) ) )->summary( $range, 'all', '*' )->count );
		$this->assertSame( 2.0, ( new MetricsQuery( new Config(), null ) )->summary( $range, 'all', '*' )->count );
		$this->assertSame( 0.0, ( new MetricsQuery( new Config(), array() ) )->summary( $range, 'all', '*' )->count, 'Empty scope sees nothing.' );
	}

	public function test_cardinality_cap_folds_names(): void {
		for ( $i = 0; $i < 60; $i++ ) {
			$this->insert_txn( 1000, true, 1.0, false, 1, "GET name-{$i}" );
		}
		( new Aggregator( new Config( array( 'max_names_per_type' => 50 ) ) ) )->run( 5000 );
		$ranked = ( new MetricsQuery( new Config(), null ) )->ranked( TimeRange::create( '1h' ), 'txn', null, 'count', 'desc', 1, 100 );
		$this->assertSame( 51, $ranked['total'] );
		$this->assertSame( 'frontend|(other)', $ranked['items'][0]['key'] );
	}

	public function test_retention_prunes_old_data(): void {
		$old = (int) ( microtime( true ) * 1000 ) - 10 * 86400000;
		$this->insert_txn( 1000, true, 1.0, true, 1, 'GET old', $old );
		$this->insert_txn( 1000, true, 1.0, true );
		$out = ( new Retention( new Config( array( 'raw_retention_days' => 7 ) ) ) )->run( 5000 );
		$this->assertSame( 1, $out['transactions'] );
		$this->assertCount( 1, $this->rows( Tables::TRANSACTIONS ) );
		$this->assertGreaterThan( 0, $out['storage_bytes'] );
	}

	public function test_fail_open_and_circuit_breaker(): void {
		global $wpdb;
		$state = State::load();
		$state->update( array( 'breaker_failures' => 0, 'breaker_open_until' => 0 ) );
		$t = Tables::name( Tables::TRANSACTIONS );
		$wpdb->query( "RENAME TABLE {$t} TO {$t}_moved" ); // phpcs:ignore
		try {
			for ( $i = 0; $i < 2; $i++ ) {
				$c = $this->collector( array( 'breaker_threshold' => 2, 'breaker_cooldown' => 300 ) );
				$c->finish(); // Must not throw.
				$this->assertNotSame( '', $c->last_error );
			}
		} finally {
			$wpdb->query( "RENAME TABLE {$t}_moved TO {$t}" ); // phpcs:ignore
		}
		$state = State::load();
		$this->assertTrue( $state->breaker_open( time() ) );
		$this->assertFalse( $state->collecting_allowed( time() ) );
		$this->assertNotSame( '', (string) $state->get( 'breaker_last_error' ) );
		$state->update( array( 'breaker_open_until' => 0 ) );
	}

	public function test_instrumentation_exception_aborts_only_collection(): void {
		$c = $this->collector();
		$c->on_finalize( static function () {
			throw new \RuntimeException( 'boom' );
		} );
		$c->finish();
		$this->assertFalse( $c->active() );
		$this->assertStringContainsString( 'boom', $c->last_error );
		$this->assertCount( 0, $this->rows( Tables::TRANSACTIONS ) );
	}

	public function test_exclusions(): void {
		$cfg = new Config( array( 'excluded_paths' => array( '/healthz' ) ) );
		$this->assertTrue( Plugin::excluded( new RequestContext( 'GET', '/wp-json/latency-pilot/v1/overview', 'index.php', array(), false ), $cfg ) );
		$this->assertTrue( Plugin::excluded( new RequestContext( 'GET', '/', 'index.php', array( 'rest_route' => '/latency-pilot/v1/traces' ), false ), $cfg ) );
		$this->assertTrue( Plugin::excluded( new RequestContext( 'GET', '/wp-admin/admin.php', 'wp-admin/admin.php', array( 'page' => 'latency-pilot' ), false ), $cfg ) );
		$this->assertTrue( Plugin::excluded( new RequestContext( 'GET', '/healthz/live', 'index.php', array(), false ), $cfg ) );
		$this->assertFalse( Plugin::excluded( new RequestContext( 'GET', '/wp-json/wp/v2/posts', 'index.php', array(), false ), $cfg ) );
	}

	public function test_rest_authorization(): void {
		do_action( 'rest_api_init', rest_get_server() );
		$routes = array( '/overview', '/transactions', '/traces', '/http/services', '/deployments', '/settings', '/diagnostics' );

		wp_set_current_user( 0 );
		foreach ( $routes as $r ) {
			$this->assertSame( 401, rest_do_request( new \WP_REST_Request( 'GET', '/' . Meta::REST_NAMESPACE . $r ) )->get_status(), $r );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( $routes as $r ) {
			$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'GET', '/' . Meta::REST_NAMESPACE . $r ) )->get_status(), $r );
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			// Site admins are denied by default on multisite; only super admins manage.
			$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'GET', '/' . Meta::REST_NAMESPACE . '/overview' ) )->get_status() );
			$controller = new \LatencyPilot\Rest\AdminController( new Config( array( 'allow_site_dashboards' => true ) ) );
			$this->assertTrue( $controller->can_view(), 'Site dashboards enabled: site admin may view.' );
			$this->assertFalse( $controller->can_manage(), 'Site admins never manage network settings.' );
			$this->assertSame( array( get_current_blog_id() ), \LatencyPilot\Capabilities::visible_blogs() );
			grant_super_admin( $admin );
			$this->assertNull( \LatencyPilot\Capabilities::visible_blogs() );
		}
		foreach ( $routes as $r ) {
			$this->assertSame( 200, rest_do_request( new \WP_REST_Request( 'GET', '/' . Meta::REST_NAMESPACE . $r ) )->get_status(), $r );
		}
		$this->assertSame( 404, rest_do_request( new \WP_REST_Request( 'GET', '/' . Meta::REST_NAMESPACE . '/traces/' . str_repeat( 'f', 32 ) ) )->get_status() );

		$bad = new \WP_REST_Request( 'GET', '/' . Meta::REST_NAMESPACE . '/transactions' );
		$bad->set_param( 'orderby', 'sum_us; DROP TABLE x' );
		$this->assertSame( 400, rest_do_request( $bad )->get_status(), 'Order keys are allow-listed.' );

		$save = new \WP_REST_Request( 'POST', '/' . Meta::REST_NAMESPACE . '/settings' );
		$save->set_param( 'settings', array( 'sample_rate' => 7, 'evil' => 'x' ) );
		$res = rest_do_request( $save );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 1.0, $res->get_data()['settings']['sample_rate'] );
		$this->assertArrayNotHasKey( 'evil', \LatencyPilot\Storage\Options::get( Meta::OPTION_SETTINGS ) );
		\LatencyPilot\Storage\Options::update( Meta::OPTION_SETTINGS, array( 'enabled' => false ) );

		$dep = new \WP_REST_Request( 'POST', '/' . Meta::REST_NAMESPACE . '/deployments' );
		$dep->set_param( 'label', '<script>x</script>Release' );
		$dep->set_param( 'commit_hash', 'abc123' );
		$this->assertSame( 201, rest_do_request( $dep )->get_status() );
		$this->assertSame( 'Release', $this->rows( Tables::DEPLOYMENTS )[0]['label'] );
	}

	public function test_plugin_update_markers_record_outcome(): void {
		$d     = new \LatencyPilot\Deployment\Deployments();
		$extra = array( 'plugin' => 'hello.php', 'temp_backup' => array() );
		set_site_transient( 'update_plugins', (object) array( 'response' => array( 'hello.php' => (object) array( 'new_version' => '9.9.9' ) ) ) );
		$d->register();

		// Failed update ("Could not move the old version to the upgrade-temp-backup directory"): recorded, explicitly failed.
		apply_filters( 'upgrader_pre_install', true, $extra );
		delete_site_transient( 'update_plugins' ); // Core clears it before upgrader_process_complete listeners run.
		apply_filters( 'upgrader_install_package_result', new \WP_Error( 'fs_temp_backup_move', 'Could not move the old version to the upgrade-temp-backup directory.' ), $extra );
		$d->on_upgrade( null, array( 'type' => 'plugin', 'action' => 'update', 'plugins' => array( 'hello.php' ) ) );
		$items = \LatencyPilot\Deployment\Deployments::in_range( 0, time() + 60, null );
		$this->assertCount( 1, $items );
		$this->assertSame( 'failed', $items[0]['status'] );
		$this->assertSame( 'fs_temp_backup_move', $items[0]['error_code'] );
		$this->assertStringContainsString( 'upgrade-temp-backup', $items[0]['error'] );
		$this->assertSame( '9.9.9', $items[0]['version_to'], 'Shows the version that was attempted, not the unchanged one.' );
		$this->assertNotSame( $items[0]['version_from'], $items[0]['version_to'] );

		// Bulk update: one success, one failure, one with no outcome (e.g. already up to date).
		apply_filters( 'upgrader_install_package_result', array( 'destination_name' => 'hello' ), $extra );
		apply_filters( 'upgrader_install_package_result', new \WP_Error( 'download_failed', 'Download failed.' ), array( 'plugin' => 'akismet/akismet.php' ) );
		$d->on_upgrade( null, array( 'type' => 'plugin', 'action' => 'update', 'plugins' => array( 'hello.php', 'akismet/akismet.php', 'other/other.php' ) ) );
		$items = \LatencyPilot\Deployment\Deployments::in_range( 0, time() + 60, null );
		$this->assertCount( 3, $items );
		$statuses = array();
		foreach ( $items as $it ) {
			$statuses[ $it['component'] ][] = $it['status'];
		}
		sort( $statuses['plugin:hello'] );
		$this->assertSame( array( 'failed', 'success' ), $statuses['plugin:hello'], 'Earlier failed attempt plus this successful one.' );
		$this->assertSame( array( 'failed' ), $statuses['plugin:akismet'] );
		$this->assertCount( 0, array_filter( $items, static fn( array $it ): bool => 'plugin:other' === $it['component'] ), 'No outcome, no marker.' );

		// State does not leak into the next run.
		$d->on_upgrade( null, array( 'type' => 'plugin', 'action' => 'update', 'plugins' => array( 'hello.php' ) ) );
		$this->assertCount( 3, $this->rows( Tables::DEPLOYMENTS ) );
		delete_site_transient( 'update_plugins' );
	}

	/**
	 * Insert a summary row through the real writer.
	 */
	private function insert_txn( int $us, bool $in_sample, float $weight, bool $error, int $blog = 1, string $name = 'GET front-page', ?int $started = null ): void {
		$now = (int) ( microtime( true ) * 1000 );
		DatabaseWriter::insert(
			Tables::name( Tables::TRANSACTIONS ),
			array(
				array(
					'blog_id'      => $blog,
					'trace_id'     => bin2hex( random_bytes( 16 ) ),
					'started_ms'   => $started ?? $now,
					'recorded_ms'  => $now - 60000,
					'type'         => 'frontend',
					'name'         => $name,
					'method'       => 'GET',
					'status'       => $error ? 500 : 200,
					'duration_us'  => $us,
					'memory_peak'  => 1000,
					'db_queries'   => 5,
					'db_time_us'   => null,
					'http_count'   => 0,
					'http_time_us' => 0,
					'is_error'     => $error ? 1 : 0,
					'in_sample'    => $in_sample ? 1 : 0,
					'weight'       => $weight,
					'has_trace'    => $error ? 1 : 0,
					'trace_reason' => $error ? 'error' : '',
				),
			)
		);
	}
}
