<?php
/**
 * Controlled dataset for rule tests.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\integration;

use LatencyPilot\Aggregation\MetricAccumulator;
use LatencyPilot\Insights\Dataset;
use LatencyPilot\Query\TimeRange;

final class FakeDataset implements Dataset {

	/** @var array<string, array<string, MetricAccumulator>> */
	public array $groups = array();
	/** @var array<string, array<string, MetricAccumulator>> */
	public array $previous_groups = array();
	/** @var list<array<string, mixed>> */
	public array $http = array();
	/** @var list<array<string, mixed>> */
	public array $txns = array();
	/** @var array<string, list<array<string, mixed>>> */
	public array $spans = array();
	public ?array $autoload = null;
	public int $memory_limit = 268435456;
	public float $rate = 1.0;
	private array $memo = array();

	public function __construct( public TimeRange $range = new TimeRange( 0, 86400 ) ) {}

	public function window(): TimeRange {
		return $this->range;
	}
	public function previous(): TimeRange {
		return $this->range->previous();
	}
	public function sample_rate(): float {
		return $this->rate;
	}
	public function groups( string $dim, bool $previous = false ): array {
		return ( $previous ? $this->previous_groups : $this->groups )[ $dim ] ?? array();
	}
	public function recent_http_calls( int $limit ): array {
		return array_slice( $this->http, 0, $limit );
	}
	public function recent_transactions( string $type, int $limit, bool $traced = false, bool $meta = true ): array {
		$rows = array_filter( $this->txns, static fn( array $r ): bool => ( '' === $type || $r['type'] === $type ) && ( ! $traced || $r['has_trace'] ) );
		return array_slice( array_values( $rows ), 0, $limit );
	}
	public function traced_spans( int $limit ): array {
		return array_slice( $this->spans, 0, $limit, true );
	}
	public function traces_for( string $subject_type, string $subject, int $limit = 5 ): array {
		return array( 'trace-' . md5( $subject ) );
	}
	public function autoload(): ?array {
		return $this->autoload;
	}
	public function memory_limit(): int {
		return $this->memory_limit;
	}
	public function memo( string $key, callable $compute ) {
		if ( ! array_key_exists( $key, $this->memo ) ) {
			$this->memo[ $key ] = $compute();
		}
		return $this->memo[ $key ];
	}

	/**
	 * Transaction accumulator from durations (µs).
	 *
	 * @param int[] $durations Durations.
	 * @param array $extra     Per-row overrides.
	 */
	public static function txn_acc( array $durations, array|callable $extra = array() ): MetricAccumulator {
		$a = new MetricAccumulator();
		foreach ( $durations as $i => $us ) {
			$a->add_transaction(
				array_merge(
					array(
						'weight'       => 1.0,
						'duration_us'  => $us,
						'is_error'     => 0,
						'memory_peak'  => 10485760,
						'db_queries'   => 20,
						'db_time_us'   => null,
						'http_count'   => 0,
						'http_time_us' => 0,
					),
					is_callable( $extra ) ? $extra( $i ) : $extra
				),
				1000000
			);
		}
		return $a;
	}

	/**
	 * HTTP accumulator.
	 *
	 * @param int[]  $durations Durations.
	 * @param string $class     Error class.
	 */
	public static function http_acc( array $durations, string $class = '' ): MetricAccumulator {
		$a = new MetricAccumulator();
		foreach ( $durations as $us ) {
			$a->add_http(
				array(
					'weight'      => 1.0,
					'duration_us' => $us,
					'error_class' => $class,
				),
				1000000
			);
		}
		return $a;
	}
}
