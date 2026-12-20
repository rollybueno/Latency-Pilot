<?php
/**
 * Spans, sampling, histograms, aggregation math, attribution, limits.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\unit;

use PHPUnit\Framework\TestCase;
use LatencyPilot\Aggregation\Histogram;
use LatencyPilot\Aggregation\MetricAccumulator;
use LatencyPilot\Attribution\CallbackInspector;
use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Attribution\StackTrace;
use LatencyPilot\Classification\RequestContext;
use LatencyPilot\Collector\Clock;
use LatencyPilot\Collector\RecordBuilder;
use LatencyPilot\Collector\SpanBuffer;
use LatencyPilot\Collector\Transaction;
use LatencyPilot\Config;
use LatencyPilot\Privacy\Redactor;
use LatencyPilot\Query\TimeRange;
use LatencyPilot\Sampling\Sampler;
use LatencyPilot\Storage\Retention;
use LatencyPilot\Storage\State;

final class CollectionTest extends TestCase {

	public function test_nested_spans_and_auto_close(): void {
		$b    = new SpanBuffer( 10 );
		$root = $b->start( 'request', 'r', 0 );
		$a    = $b->start( 'phase', 'a', 10 );
		$c    = $b->start( 'ajax', 'c', 20 );
		$d    = $b->start( 'http', 'd', 30 );
		$b->end( $d, 40 );
		$this->assertSame( $c, $b->get( $d )->parent_id );
		$this->assertSame( $a, $b->get( $c )->parent_id );
		// Handler exits: ending the phase closes the still-open handler.
		$b->end( $a, 100 );
		$this->assertSame( 80, $b->get( $c )->duration_us );
		$this->assertTrue( $b->get( $c )->meta['auto_closed'] );
		$this->assertSame( $root, $b->current() );
		$b->end( 999, 120 ); // Unknown id is ignored.
		$b->close_all( 150 );
		$this->assertSame( 150, $b->get( $root )->duration_us );
		$this->assertArrayNotHasKey( 'auto_closed', $b->get( $root )->meta );
	}

	public function test_span_limit_counts_drops(): void {
		$b = new SpanBuffer( 3 );
		for ( $i = 0; $i < 10; $i++ ) {
			$b->start( 'custom', "s{$i}", $i );
		}
		$this->assertCount( 3, $b->all() );
		$this->assertSame( 7, $b->dropped() );
		$b->end( 0, 5 ); // Dropped handle is a no-op.
		$b->remove( array( 2 ) );
		$this->assertSame( 1, $b->get( 3 )->parent_id );
	}

	public function test_transaction_phases_are_contiguous_children_of_root(): void {
		$t = new Transaction( new Clock( 1000.0, 1000.005 ), new RequestContext( 'GET', '/', 'index.php', array(), false ), 50, true, str_repeat( 'a', 32 ) );
		$t->phase( 'plugins loading' );
		$t->phase( 'init' );
		$t->close();
		$spans = $t->spans->all();
		$this->assertSame( 'bootstrap (before Latency Pilot)', $spans[2]->name );
		$this->assertSame( 5000, $spans[2]->duration_us );
		$this->assertSame( 1, $spans[3]->parent_id );
		$this->assertSame( 1, $spans[4]->parent_id );
		$this->assertSame( $spans[3]->start_us + $spans[3]->duration_us, $spans[4]->start_us );
	}

	public function test_sampler_separates_sample_and_trace_retention(): void {
		$seq     = array( 0.9, 0.0 );
		$sampler = new Sampler( 0.5, 0.01, 1000, static function () use ( &$seq ): float {
			return array_shift( $seq ) ?? 0.99;
		} );
		$this->assertFalse( $sampler->in_sample() ); // 0.9 >= 0.5.
		$this->assertTrue( $sampler->in_sample() );
		$this->assertSame( 2.0, $sampler->weight() );
		$this->assertSame( 'error', $sampler->trace_reason( false, 10, true, false ) );
		$this->assertSame( 'slow', $sampler->trace_reason( false, 2000000, false, false ) );
		$this->assertSame( 'forced', $sampler->trace_reason( false, 10, false, true ) );
		$this->assertSame( '', $sampler->trace_reason( false, 10, false, false ), 'Random traces only come from sampled requests.' );
		$this->assertSame( '', $sampler->trace_reason( true, 10, false, false ) ); // 0.99 >= 0.01.
	}

	public function test_histogram_percentiles_merge_and_never_understate(): void {
		$h = array();
		for ( $i = 1; $i <= 1000; $i++ ) {
			Histogram::add( $h, $i * 1000 ); // 1..1000 ms.
		}
		$p95 = Histogram::percentile( $h, 0.95, 1000000 );
		$this->assertGreaterThanOrEqual( 950000, $p95 );
		$this->assertLessThanOrEqual( 950000 * 1.1, $p95 );

		$a = array();
		$b = array();
		foreach ( range( 1, 500 ) as $i ) {
			Histogram::add( $a, $i * 1000 );
		}
		foreach ( range( 501, 1000 ) as $i ) {
			Histogram::add( $b, $i * 1000 );
		}
		$this->assertSame( $p95, Histogram::percentile( Histogram::merge( $a, $b ), 0.95, 1000000 ) );
		$this->assertEquals( $h, Histogram::decode( Histogram::encode( $h ) ) );
		$this->assertNull( Histogram::percentile( array(), 0.5 ) );

		$same = array();
		Histogram::add( $same, 20100, 10 );
		$this->assertSame( 20100.0, Histogram::percentile( $same, 0.95, 20100 ), 'Capped at observed max.' );
	}

	public function test_accumulator_weights_and_merge(): void {
		$row = static fn( int $us, int $err, float $w, ?int $db = null ): array => array(
			'duration_us'  => $us,
			'is_error'     => $err,
			'weight'       => $w,
			'memory_peak'  => 1000,
			'db_queries'   => 10,
			'db_time_us'   => $db,
			'http_count'   => 1,
			'http_time_us' => 500,
		);
		$a = new MetricAccumulator();
		$a->add_transaction( $row( 100000, 0, 2.0, 3000 ), 1000000 );
		$a->add_transaction( $row( 2000000, 1, 2.0 ), 1000000 );
		$b = MetricAccumulator::from_row( array_merge( $a->to_columns(), array() ) );
		$a->merge( $b );
		$s = $a->stats( 60 );
		$this->assertSame( 8.0, $s['count'] );
		$this->assertSame( 4, $s['samples'] );
		$this->assertSame( 0.5, $s['error_rate'] );
		$this->assertSame( 4.0, $s['slow'] );
		$this->assertSame( 3.0, $s['avg_db_ms'], 'DB average only over rows where it was measured.' );
		$this->assertSame( 0.5, $s['db_coverage'] );
		$this->assertSame( 8.0, $s['rpm'] );
	}

	public function test_http_failures_exclude_4xx(): void {
		$a = new MetricAccumulator();
		foreach ( array( '', 'http_4xx', 'http_5xx', 'timeout' ) as $class ) {
			$a->add_http( array( 'weight' => 1.0, 'duration_us' => 1000, 'error_class' => $class ), 500 );
		}
		$this->assertSame( 2.0, $a->errors );
		$this->assertSame( 4.0, $a->slow );
	}

	private function resolver(): ComponentResolver {
		return new ComponentResolver( '/srv/wp/', '/srv/wp/wp-content', '/srv/wp/wp-content/plugins', '/srv/wp/wp-content/mu-plugins', array( '/srv/wp/wp-content/themes' ), '/srv/wp/wp-content/plugins/latency-pilot', array( '/opt/src/woo' => '/srv/wp/wp-content/plugins/woocommerce' ) );
	}

	public function test_component_resolution(): void {
		$r = $this->resolver();
		$this->assertSame( 'plugin:woocommerce', $r->resolve( '/srv/wp/wp-content/plugins/woocommerce/includes/x.php' ) );
		$this->assertSame( 'plugin:woocommerce', $r->resolve( '/opt/src/woo/includes/x.php' ), 'Symlinked plugin' );
		$this->assertSame( 'plugin:hello', $r->resolve( '/srv/wp/wp-content/plugins/hello.php' ) );
		$this->assertSame( 'mu-plugin:loader', $r->resolve( '/srv/wp/wp-content/mu-plugins/loader.php' ) );
		$this->assertSame( 'theme:astra', $r->resolve( '/srv/wp/wp-content/themes/astra/functions.php' ) );
		$this->assertSame( 'dropin:db.php', $r->resolve( '/srv/wp/wp-content/db.php' ) );
		$this->assertSame( 'core', $r->resolve( '/srv/wp/wp-includes/http.php' ) );
		$this->assertSame( 'core', $r->resolve( '/srv/wp/wp-settings.php' ) );
		$this->assertSame( 'latency-pilot', $r->resolve( '/srv/wp/wp-content/plugins/latency-pilot/src/Plugin.php' ) );
		$this->assertSame( 'other', $r->resolve( '/usr/share/php/x.php' ) );
		$this->assertSame( 'wp-includes/http.php', $r->relative( '/srv/wp/wp-includes/http.php' ) );
		$this->assertSame( '…/x.php', $r->relative( '/usr/share/php/x.php' ) );
	}

	public function test_stack_trace_attribution_and_depth(): void {
		$raw = array(
			array( 'file' => '/srv/wp/wp-content/plugins/latency-pilot/src/X.php', 'line' => 1, 'function' => 'capture', 'class' => 'LatencyPilot\\X', 'type' => '->' ),
			array( 'file' => '/srv/wp/wp-includes/class-wp-hook.php', 'line' => 324, 'function' => 'on_request_args', 'class' => 'LatencyPilot\\Instrumentation\\HttpInstrumentation', 'type' => '->' ),
			array( 'file' => '/srv/wp/wp-includes/class-wp-http.php', 'line' => 252, 'function' => 'apply_filters' ),
			array( 'file' => '/srv/wp/wp-includes/http.php', 'line' => 179, 'function' => 'request', 'class' => 'WP_Http', 'type' => '->' ),
			array( 'file' => '/srv/wp/wp-content/plugins/woocommerce/src/Api.php', 'line' => 88, 'function' => 'wp_remote_get' ),
			array( 'file' => '/srv/wp/wp-content/plugins/woocommerce/src/Sync.php', 'line' => 12, 'function' => 'fetch', 'class' => 'Woo\\Api', 'type' => '->' ),
			array( 'function' => '{closure:/srv/wp/x.php:3}' ),
		);
		$st = StackTrace::from_raw( $raw, $this->resolver(), 3 );
		$this->assertSame( 'plugin:woocommerce', $st['component'] );
		$this->assertSame( 'Woo\\Api->fetch', $st['caller'] );
		$this->assertCount( 3, $st['frames'] );
		$this->assertTrue( $st['truncated'] );
		$this->assertStringStartsWith( 'wp-includes/', $st['frames'][0]['file'] );
		foreach ( $st['frames'] as $f ) {
			$this->assertStringNotContainsString( '/srv/wp', $f['file'] );
			$this->assertStringNotContainsString( 'LatencyPilot', $f['call'] );
		}
	}

	public function test_callback_owner(): void {
		$this->assertSame( 'plugin:a', CallbackInspector::owner( array( array( 'callback' => 'x', 'component' => 'core', 'priority' => 1 ), array( 'callback' => 'y', 'component' => 'plugin:a', 'priority' => 10 ) ) ) );
		$this->assertSame( 'multiple', CallbackInspector::owner( array( array( 'callback' => 'x', 'component' => 'plugin:b', 'priority' => 1 ), array( 'callback' => 'y', 'component' => 'plugin:a', 'priority' => 10 ) ) ) );
		$this->assertSame( 'core', CallbackInspector::owner( array( array( 'callback' => 'x', 'component' => 'core', 'priority' => 1 ) ) ) );
	}

	public function test_record_builder_payload_limit_and_redaction(): void {
		$t = new Transaction( new Clock( 1000.0, 1000.001 ), new RequestContext( 'GET', '/', 'index.php', array(), false ), 500, true );
		for ( $i = 0; $i < 200; $i++ ) {
			$id = $t->start_span( 'custom', "span {$i} token=supersecret", '', array( 'blob' => str_repeat( 'x', 400 ) ) );
			$t->end_span( $id );
		}
		$t->close();
		$builder = new RecordBuilder( new Redactor(), 16384 );
		$rec     = $builder->build(
			$t,
			array( 'type' => 'frontend', 'name' => 'GET front-page', 'status' => 200, 'duration_us' => 5000, 'memory_peak' => 1, 'db_queries' => 3, 'db_time_us' => null, 'http_time_us' => 0, 'is_error' => false, 'error_class' => '', 'logged_in' => true ),
			'sampled',
			1.0,
			1,
			1000
		);
		$size = 0;
		foreach ( $rec->spans as $s ) {
			$size += 96 + strlen( (string) $s['name'] ) + strlen( (string) $s['meta'] );
			$this->assertStringNotContainsString( 'supersecret', (string) $s['name'] );
		}
		$this->assertLessThanOrEqual( 16384 + 200, $size );
		$this->assertSame( 1, $rec->transaction['has_trace'] );
		$this->assertStringContainsString( 'payload_limited', (string) $rec->transaction['meta'] );
		$this->assertNull( $rec->transaction['db_time_us'] );
	}

	public function test_untraced_record_has_no_spans(): void {
		$t = new Transaction( new Clock(), new RequestContext( 'GET', '/', 'index.php', array(), false ), 50, false );
		$t->close();
		$rec = ( new RecordBuilder( new Redactor(), 65536 ) )->build( $t, array( 'type' => 'frontend', 'name' => 'n', 'status' => 500, 'duration_us' => 1, 'memory_peak' => 1, 'db_queries' => 0, 'db_time_us' => 10, 'http_time_us' => 0, 'is_error' => true, 'error_class' => 'fatal', 'logged_in' => false ), 'error', 4.0, 1, 1 );
		$this->assertSame( 0, $rec->transaction['in_sample'] );
		$this->assertSame( 0.0, $rec->transaction['weight'], 'Out-of-sample traces carry zero weight.' );
		$this->assertNotEmpty( $rec->spans );
	}

	public function test_config_sanitize_clamps(): void {
		$c = new Config( array( 'sample_rate' => 5, 'trace_sample_rate' => -1, 'max_spans' => 'abc', 'raw_retention_days' => 2, 'trace_retention_days' => 30, 'monitored_types' => array( 'rest', 'bogus' ), 'excluded_paths' => array( '/ok', 'no-slash', '/bad"q' ), 'unknown' => 1 ) );
		$this->assertSame( 1.0, $c->float( 'sample_rate' ) );
		$this->assertSame( 0.0, $c->float( 'trace_sample_rate' ) );
		$this->assertSame( 300, $c->int( 'max_spans' ) );
		$this->assertSame( 2, $c->int( 'trace_retention_days' ), 'Trace retention never exceeds raw retention.' );
		$this->assertSame( array( 'rest' ), $c->get( 'monitored_types' ) );
		$this->assertSame( array( '/ok' ), $c->get( 'excluded_paths' ) );
		$this->assertNull( $c->get( 'unknown' ) );
	}

	public function test_quota_state_machine_has_hysteresis(): void {
		$q = 1000;
		$this->assertSame( State::STORAGE_OK, Retention::quota_status( 'ok', 500, $q ) );
		$this->assertSame( State::STORAGE_TRACES_PAUSED, Retention::quota_status( 'ok', 950, $q ) );
		$this->assertSame( State::STORAGE_PAUSED, Retention::quota_status( 'traces_paused', 1000, $q ) );
		$this->assertSame( State::STORAGE_PAUSED, Retention::quota_status( 'paused', 920, $q ) );
		$this->assertSame( State::STORAGE_PAUSED, Retention::quota_status( 'paused', 850, $q ) );
		$this->assertSame( State::STORAGE_OK, Retention::quota_status( 'paused', 790, $q ) );
	}

	public function test_breaker_state(): void {
		$s = new State( array( 'db_version' => \LatencyPilot\Storage\Schema::latest(), 'breaker_open_until' => 200 ) );
		$this->assertTrue( $s->breaker_open( 100 ) );
		$this->assertFalse( $s->collecting_allowed( 100 ) );
		$this->assertTrue( $s->collecting_allowed( 300 ) );
		$this->assertFalse( ( new State( array( 'db_version' => 0 ) ) )->collecting_allowed( 300 ), 'No collection before migration.' );
	}

	public function test_time_range_resolution(): void {
		$cfg = new Config();
		$r   = TimeRange::create( '24h', null, null, 1700000000 );
		$this->assertSame( 86400, $r->seconds() );
		$this->assertSame( 60, $r->bucket_size( $cfg, 1700000000 ) );
		$this->assertSame( 900, $r->interval( 60 ) );
		$this->assertSame( 3600, TimeRange::create( '7d', null, null, 1700000000 )->bucket_size( $cfg, 1700000000 ) );
		$this->assertSame( $r->from - 86400, $r->previous()->from );
	}
}
