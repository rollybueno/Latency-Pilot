<?php
/**
 * Integration test helpers.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\integration;

use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Classification\RequestContext;
use LatencyPilot\Classification\TransactionClassifier;
use LatencyPilot\Classification\WordPressRegistry;
use LatencyPilot\Collector\Clock;
use LatencyPilot\Collector\Collector;
use LatencyPilot\Collector\Transaction;
use LatencyPilot\Config;
use LatencyPilot\Privacy\Redactor;
use LatencyPilot\Sampling\Sampler;
use LatencyPilot\Storage\DatabaseWriter;
use LatencyPilot\Storage\State;
use LatencyPilot\Storage\Tables;

abstract class TestCase extends \WP_UnitTestCase {

	/**
	 * Truncate telemetry tables (DDL in tests is not rolled back, so use DELETE).
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( Tables::all() as $t ) {
			$wpdb->query( 'DELETE FROM ' . Tables::name( $t ) ); // phpcs:ignore
		}
		\LatencyPilot\Storage\Options::delete( \LatencyPilot\Meta::OPTION_WATERMARK );
	}

	/**
	 * A collector for a synthetic request.
	 *
	 * @param array<string, mixed> $settings Settings overrides.
	 * @param RequestContext|null  $ctx      Request.
	 * @param bool                 $in_sample Sample decision.
	 */
	protected function collector( array $settings = array(), ?RequestContext $ctx = null, bool $in_sample = true ): Collector {
		$config   = new Config( array_merge( array( 'trace_sample_rate' => 0.0 ), $settings ) );
		$ctx      = $ctx ?? new RequestContext( 'GET', '/', 'index.php', array(), false );
		$resolver = ComponentResolver::from_wordpress();
		$txn      = new Transaction( new Clock( microtime( true ) ), $ctx, $config->int( 'max_spans' ), $in_sample );
		$sampler  = new Sampler( $config->float( 'sample_rate' ), $config->float( 'trace_sample_rate' ), $config->int( 'slow_threshold_ms' ) );
		return new Collector( $config, $txn, new TransactionClassifier( new WordPressRegistry() ), $resolver, $sampler, new DatabaseWriter(), new Redactor( array( ABSPATH ) ), State::load() );
	}

	/**
	 * Rows of a table.
	 *
	 * @param string $table Short name.
	 * @param string $where SQL condition.
	 * @return list<array<string, mixed>>
	 */
	protected function rows( string $table, string $where = '1=1' ): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Tables::name( $table ) . " WHERE {$where} ORDER BY id", ARRAY_A ); // phpcs:ignore
	}

	/**
	 * Age raw rows so the aggregator's settle window passes.
	 */
	protected function settle(): void {
		global $wpdb;
		foreach ( array( Tables::TRANSACTIONS, Tables::HTTP_CALLS ) as $t ) {
			$wpdb->query( 'UPDATE ' . Tables::name( $t ) . ' SET recorded_ms = recorded_ms - 60000' ); // phpcs:ignore
		}
	}
}
