<?php
/**
 * Additive metric accumulator.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Aggregation;

/**
 * All fields are additive (or max), so accumulators for the same bucket and
 * key can be merged in any order — required for late-arriving rows.
 */
final class MetricAccumulator {

	/**
	 * Weighted count.
	 *
	 * @var float
	 */
	public float $count = 0.0;

	/**
	 * Raw rows.
	 *
	 * @var int
	 */
	public int $samples = 0;

	/**
	 * Weighted errors.
	 *
	 * @var float
	 */
	public float $errors = 0.0;

	/**
	 * Weighted slow.
	 *
	 * @var float
	 */
	public float $slow = 0.0;

	/**
	 * Weighted duration sum.
	 *
	 * @var float
	 */
	public float $sum_us = 0.0;

	/**
	 * Max duration.
	 *
	 * @var int
	 */
	public int $max_us = 0;

	/**
	 * Weighted memory sum.
	 *
	 * @var float
	 */
	public float $sum_mem = 0.0;

	/**
	 * Max memory.
	 *
	 * @var int
	 */
	public int $max_mem = 0;

	/**
	 * Weighted DB query count.
	 *
	 * @var float
	 */
	public float $db_queries = 0.0;

	/**
	 * Weighted DB time (only rows where measured).
	 *
	 * @var float
	 */
	public float $db_us = 0.0;

	/**
	 * Weight of rows with measured DB time.
	 *
	 * @var float
	 */
	public float $db_us_n = 0.0;

	/**
	 * Weighted outbound HTTP calls.
	 *
	 * @var float
	 */
	public float $http_n = 0.0;

	/**
	 * Weighted outbound HTTP time.
	 *
	 * @var float
	 */
	public float $http_us = 0.0;

	/**
	 * Histogram.
	 *
	 * @var array<int, float>
	 */
	public array $hist = array();

	/**
	 * Add a transaction summary row.
	 *
	 * @param array<string, mixed> $row     Row.
	 * @param int                  $slow_us Slow threshold.
	 */
	public function add_transaction( array $row, int $slow_us ): void {
		$w            = (float) $row['weight'];
		$us           = (int) $row['duration_us'];
		$this->count += $w;
		++$this->samples;
		$this->errors     += (int) $row['is_error'] ? $w : 0.0;
		$this->slow       += $us >= $slow_us ? $w : 0.0;
		$this->sum_us     += $us * $w;
		$this->max_us      = max( $this->max_us, $us );
		$this->sum_mem    += (int) $row['memory_peak'] * $w;
		$this->max_mem     = max( $this->max_mem, (int) $row['memory_peak'] );
		$this->db_queries += (int) $row['db_queries'] * $w;
		if ( null !== $row['db_time_us'] ) {
			$this->db_us   += (int) $row['db_time_us'] * $w;
			$this->db_us_n += $w;
		}
		$this->http_n  += (int) $row['http_count'] * $w;
		$this->http_us += (int) $row['http_time_us'] * $w;
		Histogram::add( $this->hist, $us, $w );
	}

	/**
	 * Add an outbound HTTP call row. Errors = transport failures and 5xx.
	 *
	 * @param array<string, mixed> $row     Row.
	 * @param int                  $slow_us Slow threshold.
	 */
	public function add_http( array $row, int $slow_us ): void {
		$w            = (float) $row['weight'];
		$us           = (int) $row['duration_us'];
		$class        = (string) $row['error_class'];
		$this->count += $w;
		++$this->samples;
		$this->errors += ( '' !== $class && 'http_4xx' !== $class ) ? $w : 0.0;
		$this->slow   += $us >= $slow_us ? $w : 0.0;
		$this->sum_us += $us * $w;
		$this->max_us  = max( $this->max_us, $us );
		Histogram::add( $this->hist, $us, $w );
	}

	/**
	 * Merge another accumulator into this one.
	 *
	 * @param MetricAccumulator $o Other.
	 */
	public function merge( MetricAccumulator $o ): void {
		$this->count      += $o->count;
		$this->samples    += $o->samples;
		$this->errors     += $o->errors;
		$this->slow       += $o->slow;
		$this->sum_us     += $o->sum_us;
		$this->max_us      = max( $this->max_us, $o->max_us );
		$this->sum_mem    += $o->sum_mem;
		$this->max_mem     = max( $this->max_mem, $o->max_mem );
		$this->db_queries += $o->db_queries;
		$this->db_us      += $o->db_us;
		$this->db_us_n    += $o->db_us_n;
		$this->http_n     += $o->http_n;
		$this->http_us    += $o->http_us;
		$this->hist        = Histogram::merge( $this->hist, $o->hist );
	}

	/**
	 * Build from a stored metrics row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$a             = new self();
		$a->count      = (float) $row['count'];
		$a->samples    = (int) $row['samples'];
		$a->errors     = (float) $row['errors'];
		$a->slow       = (float) $row['slow'];
		$a->sum_us     = (float) $row['sum_us'];
		$a->max_us     = (int) $row['max_us'];
		$a->sum_mem    = (float) $row['sum_mem'];
		$a->max_mem    = (int) $row['max_mem'];
		$a->db_queries = (float) $row['db_queries'];
		$a->db_us      = (float) $row['db_us'];
		$a->db_us_n    = (float) $row['db_us_n'];
		$a->http_n     = (float) $row['http_n'];
		$a->http_us    = (float) $row['http_us'];
		$a->hist       = Histogram::decode( isset( $row['hist'] ) ? (string) $row['hist'] : null );
		return $a;
	}

	/**
	 * Metric columns for storage.
	 *
	 * @return array<string, scalar>
	 */
	public function to_columns(): array {
		return array(
			'count'      => $this->count,
			'samples'    => $this->samples,
			'errors'     => $this->errors,
			'slow'       => $this->slow,
			'sum_us'     => $this->sum_us,
			'max_us'     => min( 4294967295, $this->max_us ),
			'sum_mem'    => $this->sum_mem,
			'max_mem'    => $this->max_mem,
			'db_queries' => $this->db_queries,
			'db_us'      => $this->db_us,
			'db_us_n'    => $this->db_us_n,
			'http_n'     => $this->http_n,
			'http_us'    => $this->http_us,
			'hist'       => Histogram::encode( $this->hist ),
		);
	}

	/**
	 * Derived statistics for API responses.
	 *
	 * @param int $range_seconds Range length (for per-minute rates).
	 * @return array<string, float|int|null>
	 */
	public function stats( int $range_seconds ): array {
		$n = $this->count;
		return array(
			'count'          => round( $n, 1 ),
			'samples'        => $this->samples,
			'rpm'            => $range_seconds > 0 ? round( $n / ( $range_seconds / 60 ), 3 ) : null,
			'avg_ms'         => $n > 0 ? round( $this->sum_us / $n / 1000, 2 ) : null,
			'p50_ms'         => self::ms( Histogram::percentile( $this->hist, 0.50, $this->max_us ) ),
			'p95_ms'         => self::ms( Histogram::percentile( $this->hist, 0.95, $this->max_us ) ),
			'p99_ms'         => self::ms( Histogram::percentile( $this->hist, 0.99, $this->max_us ) ),
			'max_ms'         => $this->samples > 0 ? round( $this->max_us / 1000, 2 ) : null,
			'error_rate'     => $n > 0 ? round( $this->errors / $n, 5 ) : null,
			'errors'         => round( $this->errors, 1 ),
			'slow'           => round( $this->slow, 1 ),
			'total_ms'       => round( $this->sum_us / 1000, 1 ),
			'avg_mem'        => $n > 0 ? (int) round( $this->sum_mem / $n ) : null,
			'max_mem'        => $this->max_mem,
			'avg_db_queries' => $n > 0 ? round( $this->db_queries / $n, 1 ) : null,
			'avg_db_ms'      => $this->db_us_n > 0 ? round( $this->db_us / $this->db_us_n / 1000, 2 ) : null,
			'db_coverage'    => $n > 0 ? round( $this->db_us_n / $n, 3 ) : null,
			'avg_http_calls' => $n > 0 ? round( $this->http_n / $n, 2 ) : null,
			'avg_http_ms'    => $n > 0 ? round( $this->http_us / $n / 1000, 2 ) : null,
		);
	}

	/**
	 * Microseconds to rounded milliseconds.
	 *
	 * @param float|null $us Value.
	 */
	private static function ms( ?float $us ): ?float {
		return null === $us ? null : round( $us / 1000, 2 );
	}
}
