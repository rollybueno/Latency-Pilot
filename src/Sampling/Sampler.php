<?php
/**
 * Sampling and trace retention decisions.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Sampling;

/**
 * Representative sampling (feeds aggregates) and trace retention (keeps
 * spans) are independent decisions; see docs/01-architecture.md §4.
 */
final class Sampler {

	public const REASON_NONE    = '';
	public const REASON_ERROR   = 'error';
	public const REASON_SLOW    = 'slow';
	public const REASON_SAMPLED = 'sampled';
	public const REASON_FORCED  = 'forced';

	/**
	 * Random source returning a float in [0, 1).
	 *
	 * @var callable(): float
	 */
	private $random;

	/**
	 * Constructor.
	 *
	 * @param float         $sample_rate       Representative sample rate.
	 * @param float         $trace_sample_rate Trace sampling rate among sampled requests.
	 * @param int           $slow_threshold_ms Slow threshold.
	 * @param callable|null $random            Random source (testing).
	 */
	public function __construct(
		private float $sample_rate,
		private float $trace_sample_rate,
		private int $slow_threshold_ms,
		?callable $random = null
	) {
		// mt_rand() is intentional: sampling needs speed, not unpredictability (wp_rand() hashes per call).
		$this->random = $random ?? static fn(): float => mt_rand() / ( mt_getrandmax() + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
	}

	/**
	 * Whether this request is in the representative sample.
	 */
	public function in_sample(): bool {
		return $this->sample_rate >= 1.0 || ( $this->random )() < $this->sample_rate;
	}

	/**
	 * Weight of a sampled row.
	 */
	public function weight(): float {
		return 1.0 / max( 0.001, $this->sample_rate );
	}

	/**
	 * Why a trace should be retained ('' = not retained).
	 *
	 * @param bool $in_sample   In representative sample.
	 * @param int  $duration_us Duration.
	 * @param bool $is_error    Failed.
	 * @param bool $forced      Forced via API.
	 */
	public function trace_reason( bool $in_sample, int $duration_us, bool $is_error, bool $forced ): string {
		if ( $forced ) {
			return self::REASON_FORCED;
		}
		if ( $is_error ) {
			return self::REASON_ERROR;
		}
		if ( $duration_us >= $this->slow_threshold_ms * 1000 ) {
			return self::REASON_SLOW;
		}
		if ( $in_sample && $this->trace_sample_rate > 0 && ( $this->trace_sample_rate >= 1.0 || ( $this->random )() < $this->trace_sample_rate ) ) {
			return self::REASON_SAMPLED;
		}
		return self::REASON_NONE;
	}
}
