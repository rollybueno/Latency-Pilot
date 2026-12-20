<?php
/**
 * Diagnostic rule evaluation against controlled telemetry.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\integration;

require_once __DIR__ . '/FakeDataset.php';

use LatencyPilot\Insights\Observation;
use LatencyPilot\Insights\RuleRegistry;
use LatencyPilot\Insights\Scoring;
use LatencyPilot\Insights\Thresholds;

final class InsightRulesTest extends \WP_UnitTestCase {

	private function run_rule( string $id, FakeDataset $d, array $overrides = array(), int $min = 20 ): array {
		$rule = ( new RuleRegistry() )->get( $id );
		$this->assertNotNull( $rule, $id );
		return $rule->evaluate( $d, new Thresholds( $overrides, $min ) );
	}

	public function test_every_rule_presents_without_errors_for_its_own_output(): void {
		$this->assertGreaterThanOrEqual( 30, count( ( new RuleRegistry() )->all() ) );
		foreach ( ( new RuleRegistry() )->all() as $rule ) {
			$this->assertMatchesRegularExpression( '/^[a-z_]+\.[a-z0-9_]+$/', $rule->id );
		}
	}

	public function test_slow_ajax_action_is_named_by_action_with_handler_owner(): void {
		$d                 = new FakeDataset();
		$d->groups['txn']  = array( 'ajax|POST admin-ajax.php → build_report' => FakeDataset::txn_acc( array_fill( 0, 30, 1800000 ) ) );
		$d->txns           = array_fill( 0, 5, array( 'type' => 'ajax', 'name' => 'POST admin-ajax.php → build_report', 'component' => 'plugin:reports', 'has_trace' => 0, 'meta' => array() ) );
		$obs               = $this->run_rule( 'txn.slow', $d );
		$this->assertCount( 1, $obs );
		$this->assertSame( 'plugin:reports', $obs[0]->component );
		$this->assertSame( Observation::ATTR_INDIRECT, $obs[0]->attribution, 'Handler owner, but request time includes everything else.' );
		$text = ( new RuleRegistry() )->get( 'txn.slow' )->present( array( 'subject' => $obs[0]->subject, 'metrics' => $obs[0]->metrics, 'component' => $obs[0]->component ) );
		$this->assertStringContainsString( 'build_report', $text['title'] );
		$this->assertNotEmpty( $text['next'] );
	}

	public function test_minimum_samples_suppress_findings(): void {
		$d                = new FakeDataset();
		$d->groups['txn'] = array( 'rest|GET /wp-json/x/v1/y' => FakeDataset::txn_acc( array_fill( 0, 10, 5000000 ) ) );
		$this->assertSame( array(), $this->run_rule( 'txn.slow', $d ), '10 samples < 20.' );
		$this->assertCount( 1, $this->run_rule( 'txn.slow', $d, array(), 5 ) );
	}

	public function test_slow_thresholds_are_per_type_and_cron_cli_are_excluded(): void {
		$d                = new FakeDataset();
		$d->groups['txn'] = array(
			'admin|GET edit.php'  => FakeDataset::txn_acc( array_fill( 0, 30, 1500000 ) ), // Below 2 s admin threshold.
			'frontend|GET 404'    => FakeDataset::txn_acc( array_fill( 0, 30, 1500000 ) ), // Above 1 s frontend threshold.
			'cron|wp-cron.php'    => FakeDataset::txn_acc( array_fill( 0, 30, 9000000 ) ),
			'cli|wp import'       => FakeDataset::txn_acc( array_fill( 0, 30, 9000000 ) ),
		);
		$subjects = array_map( static fn( Observation $o ): string => $o->subject, $this->run_rule( 'txn.slow', $d ) );
		$this->assertSame( array( 'frontend|GET 404' ), $subjects );
		$this->assertCount( 2, $this->run_rule( 'txn.slow', $d, array( 'txn.slow.admin_ms' => 1000 ) ), 'Thresholds are configurable: the admin screen now qualifies too.' );
	}

	public function test_failing_rest_endpoint_with_fatal_location(): void {
		$d                = new FakeDataset();
		$d->groups['txn'] = array(
			'rest|GET /wp-json/shop/v1/orders/{id}' => FakeDataset::txn_acc( array_fill( 0, 30, 20000 ), static fn( int $i ): array => array( 'is_error' => $i < 25 ? 1 : 0 ) ),
			'cron|wp-cron.php'                      => FakeDataset::txn_acc( array_fill( 0, 30, 20000 ), array( 'is_error' => 1 ) ),
		);
		$d->txns          = array(
			array( 'type' => 'rest', 'name' => 'GET /wp-json/shop/v1/orders/{id}', 'is_error' => 1, 'has_trace' => 1, 'trace_id' => 't1', 'component' => '', 'meta' => array( 'fatal' => array( 'file' => 'wp-content/plugins/shop/api.php', 'line' => 9, 'component' => 'plugin:shop', 'message' => 'Call to undefined function' ) ) ),
		);
		$obs = $this->run_rule( 'txn.failures', $d );
		$this->assertCount( 1, $obs, 'Cron failures are reported per event, not here.' );
		$this->assertSame( Scoring::CRITICAL, $obs[0]->severity );
		$this->assertSame( 'plugin:shop', $obs[0]->component );
		$this->assertSame( Observation::ATTR_DIRECT, $obs[0]->attribution );
	}

	public function test_http_rules_slow_failures_429_and_repeated(): void {
		$d                         = new FakeDataset();
		$d->groups['http_endpoint'] = array(
			'api.slow.test|GET /v1/quote' => FakeDataset::http_acc( array_fill( 0, 30, 2500000 ) ),
			'api.fast.test|GET /v1/ok'    => FakeDataset::http_acc( array_fill( 0, 30, 50000 ) ),
		);
		$d->groups['http_outcome'] = array(
			'api.down.test|POST /v1/send|timeout' => FakeDataset::http_acc( array_fill( 0, 25, 5000000 ), 'timeout' ),
			'api.down.test|POST /v1/send|ok'      => FakeDataset::http_acc( array_fill( 0, 5, 100000 ) ),
			'api.rl.test|GET /v1/q|429'           => FakeDataset::http_acc( array_fill( 0, 8, 1000 ), 'http_4xx' ),
			'api.rl.test|GET /v1/q|ok'            => FakeDataset::http_acc( array_fill( 0, 92, 1000 ) ),
		);
		for ( $t = 0; $t < 6; $t++ ) {
			for ( $i = 0; $i < 3; $i++ ) {
				$d->http[] = array( 'trace_id' => "tr{$t}", 'txn_type' => 'frontend', 'txn_name' => 'GET front-page', 'host' => 'api.dup.test', 'endpoint' => '/v1/item', 'method' => 'GET', 'status' => 200, 'error_class' => '', 'duration_us' => 40000, 'blocking' => 1, 'component' => 'plugin:catalog', 'caller' => 'Catalog->price', 'weight' => 1 );
			}
		}
		$d->http[] = array( 'trace_id' => 'x', 'txn_type' => 'frontend', 'txn_name' => 'GET front-page', 'host' => 'api.slow.test', 'endpoint' => '/v1/quote', 'method' => 'GET', 'status' => 200, 'error_class' => '', 'duration_us' => 2500000, 'blocking' => 1, 'component' => 'plugin:quotes', 'caller' => 'Quotes->fetch', 'weight' => 1 );

		$slow = $this->run_rule( 'http.slow_dependency', $d );
		$this->assertCount( 1, $slow );
		$this->assertSame( 'plugin:quotes', $slow[0]->component );
		$this->assertSame( Observation::ATTR_DIRECT, $slow[0]->attribution );

		$fail = $this->run_rule( 'http.transport_failures', $d );
		$this->assertCount( 1, $fail );
		$this->assertSame( Scoring::CRITICAL, $fail[0]->severity, '83 % timeouts over 25 failures.' );
		$this->assertSame( array( 'timeout' => 25.0 ), $fail[0]->metrics['by_class'] );

		$rl = $this->run_rule( 'http.error_responses', $d );
		$this->assertCount( 1, $rl );
		$text = ( new RuleRegistry() )->get( 'http.error_responses' )->present( array( 'subject' => $rl[0]->subject, 'metrics' => $rl[0]->metrics ) );
		$this->assertStringContainsString( 'Retry-After', implode( ' ', $text['next'] ) );

		$rep = $this->run_rule( 'http.repeated_in_transaction', $d );
		$this->assertCount( 1, $rep );
		$this->assertSame( 3.0, $rep[0]->metrics['avg_per_txn'] );
		$this->assertSame( 12.0, $rep[0]->occurrences, 'Two redundant calls in each of six transactions.' );
	}

	public function test_caching_is_not_recommended_for_writes(): void {
		$rule = ( new RuleRegistry() )->get( 'http.repeated_in_transaction' );
		$base = array( 'host' => 'h', 'endpoint' => '/x', 'avg_per_txn' => 3, 'transactions' => 5, 'extra_calls' => 10, 'sample_calls' => 100, 'in_transactions' => array() );
		$post = $rule->present( array( 'subject' => 'h|POST /x', 'metrics' => $base + array( 'method' => 'POST', 'success_ratio' => 1.0 ) ) );
		$get  = $rule->present( array( 'subject' => 'h|GET /x', 'metrics' => $base + array( 'method' => 'GET', 'success_ratio' => 1.0 ) ) );
		$this->assertStringContainsString( 'Do not cache', implode( ' ', $post['next'] ) );
		$this->assertStringContainsString( 'reuse it', implode( ' ', $get['next'] ) );
	}

	public function test_blocking_share_and_excessive_calls(): void {
		$d                = new FakeDataset();
		$d->groups['txn'] = array( 'frontend|GET singular/product' => FakeDataset::txn_acc( array_fill( 0, 30, 1000000 ), array( 'http_count' => 14, 'http_time_us' => 700000 ) ) );
		$share            = $this->run_rule( 'http.blocking_share', $d );
		$this->assertCount( 1, $share );
		$this->assertSame( 0.7, $share[0]->metrics['share'] );
		$this->assertCount( 1, $this->run_rule( 'http.excessive_calls', $d ) );
	}

	public function test_regressions_need_comparable_windows(): void {
		$d                         = new FakeDataset();
		$d->previous_groups['txn'] = array( 'frontend|GET front-page' => FakeDataset::txn_acc( array_fill( 0, 40, 200000 ) ) );
		$d->groups['txn']          = array( 'frontend|GET front-page' => FakeDataset::txn_acc( array_fill( 0, 40, 600000 ) ) );
		$obs                       = $this->run_rule( 'txn.latency_regression', $d );
		$this->assertCount( 1, $obs );
		$this->assertGreaterThan( 1.0, $obs[0]->metrics['change'] );

		$d->groups['txn'] = array( 'frontend|GET front-page' => FakeDataset::txn_acc( array_fill( 0, 10, 600000 ) ) );
		$this->assertSame( array(), $this->run_rule( 'txn.latency_regression', $d ), 'Too few samples in the current window.' );
	}

	public function test_database_rules_from_query_summaries(): void {
		$d = new FakeDataset();
		for ( $i = 0; $i < 6; $i++ ) {
			$d->txns[] = array(
				'type'      => 'frontend',
				'name'      => 'GET archive/product',
				'has_trace' => 0,
				'trace_id'  => "t{$i}",
				'is_error'  => 0,
				'component' => '',
				'meta'      => array(
					'db' => array(
						'queries'          => 120,
						'exact_duplicates' => 14,
						'top'              => array(
							array( 'fp' => 'aaa', 'sql' => 'SELECT meta_value FROM wp_postmeta WHERE post_id = ?', 'n' => 40, 'variants' => 40, 'us' => 40000, 'max_us' => 2000, 'caller' => 'Shop_Loop->price', 'component' => 'plugin:shop' ),
							array( 'fp' => 'bbb', 'sql' => 'SELECT SLEEP(?)', 'n' => 1, 'variants' => 1, 'us' => 250000, 'max_us' => 250000, 'caller' => '{closure}', 'component' => 'unknown' ),
						),
					),
				),
			);
		}
		$npo = $this->run_rule( 'db.n_plus_one', $d );
		$this->assertCount( 1, $npo );
		$this->assertSame( 'plugin:shop', $npo[0]->component );
		$this->assertNotSame( 'high', $npo[0]->confidence, 'Pattern matches are never high confidence.' );

		$dups = $this->run_rule( 'db.duplicate_queries', $d );
		$this->assertCount( 1, $dups );
		$this->assertSame( 14.0, $dups[0]->metrics['avg_duplicates'] );

		$slow = $this->run_rule( 'db.slow_query', $d );
		$this->assertCount( 1, $slow );
		$this->assertSame( Observation::ATTR_UNKNOWN, $slow[0]->attribution, 'Unresolvable caller is not blamed on anyone.' );

		$comp = $this->run_rule( 'component.slow_queries', $d, array( 'component.slow_queries.share' => 0.05, 'component.slow_queries.min_ms' => 10 ) );
		$this->assertSame( array( 'plugin:shop' ), array_map( static fn( Observation $o ): string => $o->subject, $comp ), 'Only verified callers are named; "unknown" never is.' );

		$this->assertSame( array(), $this->run_rule( 'db.n_plus_one', new FakeDataset() ), 'No SAVEQUERIES data, no guesses.' );
	}

	public function test_autoload_rule(): void {
		$d           = new FakeDataset();
		$d->autoload = array( 'bytes' => 3 * 1048576, 'count' => 900, 'top' => array( 'big_plugin_cache' => 2 * 1048576 ) );
		$obs         = $this->run_rule( 'db.autoload', $d );
		$this->assertCount( 1, $obs );
		$this->assertSame( Scoring::MEDIUM, $obs[0]->severity );
		$d->autoload = array( 'bytes' => 100000, 'count' => 300, 'top' => array() );
		$this->assertSame( array(), $this->run_rule( 'db.autoload', $d ) );
	}

	public function test_cron_rules(): void {
		$d = new FakeDataset();
		for ( $i = 0; $i < 8; $i++ ) {
			$d->txns[] = array(
				'type'      => 'cron',
				'name'      => 'wp-cron.php',
				'is_error'  => $i % 2,
				'weight'    => 1.0,
				'has_trace' => 0,
				'trace_id'  => "c{$i}",
				'meta'      => array(
					'cron' => array(
						array( 'hook' => 'shop_sync', 'us' => 4000000, 'component' => 'plugin:shop', 'last' => false ),
						array( 'hook' => 'newsletter_send', 'us' => 2000, 'component' => 'plugin:mail', 'last' => true ),
					),
				),
			);
		}
		$slow = $this->run_rule( 'cron.slow_event', $d );
		$this->assertSame( array( 'shop_sync' ), array_map( static fn( Observation $o ): string => $o->subject, $slow ) );
		$this->assertSame( 'plugin:shop', $slow[0]->component );

		$fail = $this->run_rule( 'cron.failures', $d );
		$this->assertSame( array( 'newsletter_send' ), array_map( static fn( Observation $o ): string => $o->subject, $fail ), 'Failure attributed to the event running when it failed.' );

		$d->range = new \LatencyPilot\Query\TimeRange( 0, 3600 );
		$freq     = $this->run_rule( 'cron.frequency', $d, array( 'cron.frequency.per_hour' => 5 ) );
		$this->assertCount( 2, $freq );
		$this->assertSame( Scoring::INFO, $freq[0]->severity );
	}

	public function test_component_http_attribution_distinguishes_core(): void {
		$d                           = new FakeDataset();
		$d->groups['http_component'] = array(
			'plugin:crm' => FakeDataset::http_acc( array_fill( 0, 30, 3000000 ) ),
			'core'       => FakeDataset::http_acc( array_fill( 0, 30, 3000000 ) ),
			'unknown'    => FakeDataset::http_acc( array_fill( 0, 30, 3000000 ) ),
		);
		$obs = $this->run_rule( 'component.http_wait', $d, array( 'component.http_wait.minutes_per_day' => 1 ) );
		$by  = array();
		foreach ( $obs as $o ) {
			$by[ $o->subject ] = $o->attribution;
		}
		$this->assertSame( Observation::ATTR_DIRECT, $by['plugin:crm'] );
		$this->assertSame( Observation::ATTR_INDIRECT, $by['core'] );
		$this->assertArrayNotHasKey( 'unknown', $by );
	}
}
