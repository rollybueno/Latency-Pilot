<?php
/**
 * Scoring, span math, query summaries and outcome classes.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\unit;

use PHPUnit\Framework\TestCase;
use LatencyPilot\Aggregation\Aggregator;
use LatencyPilot\Aggregation\MetricAccumulator;
use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Insights\Observation;
use LatencyPilot\Insights\Scoring;
use LatencyPilot\Insights\SpanMath;
use LatencyPilot\Instrumentation\DatabaseInstrumentation;

final class InsightsCoreTest extends TestCase {

	public function test_severity_scales_with_ratio_and_impact_and_never_hides_breaches(): void {
		$this->assertSame( Scoring::LOW, Scoring::severity( 1.2, 0 ), 'A breach with negligible impact stays visible.' );
		$this->assertSame( Scoring::MEDIUM, Scoring::severity( 2.5, 600000 ) );
		$this->assertSame( Scoring::LOW, Scoring::severity( 2.5, 1000 ), 'Low daily impact lowers severity.' );
		$this->assertSame( Scoring::HIGH, Scoring::severity( 2.5, Scoring::IMPACT_HIGH_MS_PER_DAY ), 'Large cumulative impact raises severity.' );
		$this->assertSame( Scoring::HIGH, Scoring::severity( 50, 1.0E12 ), 'Critical is reserved for failures.' );
	}

	public function test_failure_severity(): void {
		$this->assertSame( Scoring::CRITICAL, Scoring::failure_severity( 0.6, 25 ) );
		$this->assertSame( Scoring::HIGH, Scoring::failure_severity( 0.6, 5 ), 'A rare failure is severe but not critical.' );
		$this->assertSame( Scoring::MEDIUM, Scoring::failure_severity( 0.06, 100 ) );
		$this->assertSame( Scoring::LOW, Scoring::failure_severity( 0.01, 100 ) );
	}

	public function test_confidence_from_samples_and_attribution(): void {
		$this->assertSame( 'low', Scoring::confidence( 25, 20 ) );
		$this->assertSame( 'medium', Scoring::confidence( 60, 20 ) );
		$this->assertSame( 'high', Scoring::confidence( 200, 20 ) );
		$this->assertSame( 'medium', Scoring::confidence( 200, 20, Observation::ATTR_UNKNOWN ), 'Unknown attribution caps confidence.' );
	}

	public function test_priority_orders_by_severity_first(): void {
		$huge_info = Scoring::priority( Scoring::INFO, 1.0E9, 'high' );
		$tiny_low  = Scoring::priority( Scoring::LOW, 0, 'low' );
		$this->assertGreaterThan( $huge_info, $tiny_low );
		$this->assertGreaterThan( Scoring::priority( Scoring::HIGH, 1000, 'high' ), Scoring::priority( Scoring::HIGH, 1.0E7, 'high' ), 'Impact orders within a level.' );
		$this->assertGreaterThan( Scoring::priority( Scoring::HIGH, 1.0E7, 'low' ), Scoring::priority( Scoring::HIGH, 1.0E7, 'high' ), 'Confidence orders within a level.' );
	}

	private function acc( int $n, int $us, int $errors = 0, float $weight = 1.0 ): MetricAccumulator {
		$a = new MetricAccumulator();
		for ( $i = 0; $i < $n; $i++ ) {
			$a->add_transaction(
				array(
					'weight'       => $weight,
					'duration_us'  => $us,
					'is_error'     => $i < $errors ? 1 : 0,
					'memory_peak'  => 1,
					'db_queries'   => 1,
					'db_time_us'   => null,
					'http_count'   => 0,
					'http_time_us' => 0,
				),
				10000000
			);
		}
		return $a;
	}

	public function test_regression_requires_samples_comparable_volume_and_magnitude(): void {
		$before = $this->acc( 50, 100000 );
		$after  = $this->acc( 50, 300000 );
		$r      = Scoring::regression( $after, $before, 'p95_ms', 0.5, 100, 20 );
		$this->assertNotNull( $r );
		$this->assertGreaterThan( 1.5, $r['change'] );

		$this->assertNull( Scoring::regression( $this->acc( 10, 300000 ), $before, 'p95_ms', 0.5, 100, 20 ), 'Insufficient samples.' );
		$this->assertNull( Scoring::regression( $this->acc( 50, 300000, 0, 10.0 ), $before, 'p95_ms', 0.5, 100, 20 ), 'Request volume changed 10x: not comparable.' );
		$this->assertNull( Scoring::regression( $this->acc( 50, 120000 ), $before, 'p95_ms', 0.5, 100, 20 ), 'Below thresholds.' );
		$this->assertNull( Scoring::regression( $before, $after, 'p95_ms', 0.5, 100, 20 ), 'Improvement is not a regression.' );
		$this->assertNotNull( Scoring::regression( $this->acc( 50, 100000, 10 ), $before, 'error_rate', 0.5, 0.05, 20 ) );
	}

	public function test_exclusive_time_handles_nesting_overlap_and_clipping(): void {
		$parent = array(
			'start_us'    => 0,
			'duration_us' => 100,
		);
		$this->assertSame( 100, SpanMath::exclusive( $parent, array() ) );
		$this->assertSame(
			50,
			SpanMath::exclusive(
				$parent,
				array(
					array( 'start_us' => 10, 'duration_us' => 30 ),
					array( 'start_us' => 20, 'duration_us' => 30 ), // Overlaps the first.
					array( 'start_us' => 90, 'duration_us' => 50 ), // Extends past the parent.
				)
			)
		);
		$this->assertSame( 0, SpanMath::exclusive( $parent, array( array( 'start_us' => -5, 'duration_us' => 200 ) ) ) );
	}

	public function test_component_time_is_not_double_counted(): void {
		$spans = array(
			array( 'id' => 1, 'parent_id' => 0, 'kind' => 'request', 'start_us' => 0, 'duration_us' => 1000, 'component' => '' ),
			array( 'id' => 2, 'parent_id' => 1, 'kind' => 'phase', 'start_us' => 0, 'duration_us' => 1000, 'component' => '' ),
			array( 'id' => 3, 'parent_id' => 2, 'kind' => 'ajax', 'start_us' => 100, 'duration_us' => 600, 'component' => 'plugin:shop' ),
			array( 'id' => 4, 'parent_id' => 3, 'kind' => 'http', 'start_us' => 200, 'duration_us' => 300, 'component' => 'plugin:crm' ),
			array( 'id' => 5, 'parent_id' => 3, 'kind' => 'custom', 'start_us' => 400, 'duration_us' => 100, 'component' => 'unknown' ),
		);
		$by = SpanMath::by_component( $spans );
		$this->assertSame( 300, $by['plugin:crm'] );
		$this->assertSame( 300, $by['plugin:shop'], 'Handler time excludes the union of its child spans (the custom span lies inside the HTTP span).' );
		$this->assertArrayNotHasKey( 'unknown', $by );
		$this->assertSame( 600, array_sum( $by ), 'Attributed time equals the handler span: nothing counted twice.' );
	}

	public function test_query_summary_counts_duplicates_variants_and_bounds_output(): void {
		$queries = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$queries[] = array( "SELECT option_value FROM wp_options WHERE option_name = 'blogname'", 0.001, 'Theme_X->header' );
		}
		for ( $i = 1; $i <= 30; $i++ ) {
			$queries[] = array( "SELECT post_title FROM wp_posts WHERE ID = {$i}", 0.0005, 'Loop_Y->render' );
		}
		for ( $i = 0; $i < 40; $i++ ) {
			$queries[] = array( "SELECT {$i} AS c{$i}x FROM t{$i}", 0.002, 'misc' );
		}
		$resolver = new ComponentResolver( '/srv/', '/srv/wp-content', '/srv/wp-content/plugins', '/srv/wp-content/mu-plugins', array(), '/srv/wp-content/plugins/latency-pilot' );
		$owner    = static fn( string $f ): string => str_starts_with( $f, 'Theme_X' ) ? 'theme:x' : ( str_starts_with( $f, 'Loop_Y' ) ? 'plugin:y' : 'unknown' );
		$s        = DatabaseInstrumentation::summarize( $queries, $resolver, $owner );

		$this->assertSame( 75, $s['queries'] );
		$this->assertSame( 4, $s['exact_duplicates'], 'Five identical queries = four duplicates.' );
		$this->assertLessThanOrEqual( DatabaseInstrumentation::MAX_GROUPS + 4, count( $s['top'] ) );
		$by_sql = array_column( $s['top'], null, 'sql' );
		$loop   = $by_sql['SELECT post_title FROM wp_posts WHERE ID = ?'];
		$this->assertSame( 30, $loop['n'] );
		$this->assertSame( 30, $loop['variants'], 'Different literals: an N+1 candidate.' );
		$this->assertSame( 'plugin:y', $loop['component'] );
		$this->assertStringNotContainsString( 'blogname', implode( ' ', array_column( $s['top'], 'sql' ) ), 'Literals are never stored.' );
	}

	public function test_caller_attribution_is_conservative(): void {
		$owner = static function ( string $f ): string {
			$map = array(
				'Shop_Cart->totals' => 'plugin:shop',
				'get_option'        => 'core',
				'WP_Query->get_posts' => 'core',
			);
			if ( str_starts_with( $f, '{closure:' ) ) {
				return str_contains( $f, 'mu-plugins' ) ? 'mu-plugin:custom' : 'unknown';
			}
			return $map[ $f ] ?? 'unknown';
		};
		$this->assertSame( array( 'plugin:shop', 'Shop_Cart->totals' ), DatabaseInstrumentation::attribute( "require('index.php'), do_action('init'), WP_Hook->do_action, Shop_Cart->totals, get_option, wpdb->get_var", $owner ) );
		$this->assertSame( array( 'core', 'WP_Query->get_posts' ), DatabaseInstrumentation::attribute( "require('index.php'), WP_Query->get_posts, wpdb->get_results", $owner ) );
		$this->assertSame( 'unknown', DatabaseInstrumentation::attribute( "do_action('init'), {closure}, get_option, wpdb->get_var", $owner )[0], 'An unresolvable frame is unknown, never core.' );
		$this->assertSame( 'mu-plugin:custom', DatabaseInstrumentation::attribute( '{closure:/srv/wp-content/mu-plugins/a.php:3}, wpdb->get_var', $owner )[0] );
		$this->assertSame( 'unknown', DatabaseInstrumentation::attribute( '', $owner )[0] );
	}

	public function test_http_outcome_classes(): void {
		$this->assertSame( 'ok', Aggregator::outcome( '', 200 ) );
		$this->assertSame( '429', Aggregator::outcome( 'http_4xx', 429 ) );
		$this->assertSame( '4xx', Aggregator::outcome( 'http_4xx', 404 ) );
		$this->assertSame( '5xx', Aggregator::outcome( 'http_5xx', 503 ) );
		$this->assertSame( 'timeout', Aggregator::outcome( 'timeout', 0 ) );
	}

	public function test_unknown_and_multiple_are_not_extensions(): void {
		foreach ( array( 'unknown', 'multiple', 'core', 'other', 'latency-pilot', '' ) as $c ) {
			$this->assertFalse( ComponentResolver::is_extension( $c ), $c );
		}
		$this->assertTrue( ComponentResolver::is_extension( 'plugin:x' ) );
	}
}
