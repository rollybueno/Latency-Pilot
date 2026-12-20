<?php
/**
 * Deterministic severity, confidence, priority and regression helpers.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

use LatencyPilot\Aggregation\MetricAccumulator;

/**
 * Severity starts from how far a measurement exceeds its threshold and is
 * then adjusted by cumulative impact, so recurring issues with large total
 * cost outrank rare ones, while severe failure rates stay visible.
 */
final class Scoring {

	public const CRITICAL = 5;
	public const HIGH     = 4;
	public const MEDIUM   = 3;
	public const LOW      = 2;
	public const INFO     = 1;

	public const LABELS = array(
		5 => 'critical',
		4 => 'high',
		3 => 'medium',
		2 => 'low',
		1 => 'info',
	);

	/** One hour per day of cumulative time. */
	public const IMPACT_HIGH_MS_PER_DAY = 3600000.0;

	/** One minute per day of cumulative time. */
	public const IMPACT_LOW_MS_PER_DAY = 60000.0;

	/**
	 * Severity from measured value / threshold, adjusted for daily impact.
	 * Critical is reserved for failure rates (see failure_severity()); a
	 * triggered threshold is never below low.
	 *
	 * @param float $ratio            Measured / threshold (>= 1 when triggered).
	 * @param float $impact_ms_per_day Estimated cumulative ms per day.
	 */
	public static function severity( float $ratio, float $impact_ms_per_day ): int {
		if ( $ratio >= 4 ) {
			$level = self::HIGH;
		} elseif ( $ratio >= 2 ) {
			$level = self::MEDIUM;
		} else {
			$level = self::LOW;
		}
		if ( $impact_ms_per_day >= self::IMPACT_HIGH_MS_PER_DAY ) {
			++$level;
		} elseif ( $impact_ms_per_day < self::IMPACT_LOW_MS_PER_DAY ) {
			--$level;
		}
		// A measured threshold breach stays visible (>= low); informational is for advisories.
		return max( self::LOW, min( self::HIGH, $level ) );
	}

	/**
	 * Severity for failure rates.
	 *
	 * @param float $rate     Failure rate (0..1).
	 * @param float $failures Estimated failures in the window.
	 */
	public static function failure_severity( float $rate, float $failures ): int {
		if ( $rate >= 0.5 && $failures >= 20 ) {
			return self::CRITICAL;
		}
		if ( $rate >= 0.2 ) {
			return self::HIGH;
		}
		if ( $rate >= 0.05 ) {
			return self::MEDIUM;
		}
		return self::LOW;
	}

	/**
	 * Confidence from sample size and attribution quality.
	 *
	 * @param int    $samples     Samples.
	 * @param int    $min         Minimum required.
	 * @param string $attribution Attribution kind.
	 */
	public static function confidence( int $samples, int $min, string $attribution = Observation::ATTR_DIRECT ): string {
		$min = max( 1, $min );
		if ( $samples >= 10 * $min ) {
			$c = 'high';
		} elseif ( $samples >= 3 * $min ) {
			$c = 'medium';
		} else {
			$c = 'low';
		}
		if ( Observation::ATTR_UNKNOWN === $attribution && 'high' === $c ) {
			$c = 'medium';
		}
		return $c;
	}

	/**
	 * Sort key: severity strictly dominates; daily impact and confidence order
	 * findings within a severity level.
	 *
	 * @param int    $severity          Severity.
	 * @param float  $impact_ms_per_day Daily impact.
	 * @param string $confidence        Confidence.
	 */
	public static function priority( int $severity, float $impact_ms_per_day, string $confidence ): float {
		$conf = array(
			'high'   => 1.0,
			'medium' => 0.8,
			'low'    => 0.6,
		);
		// 0..~99: log-scaled daily impact (1 s .. ~1 day) weighted by confidence.
		$within = min( 99.0, 10 * log10( 1 + max( 0.0, $impact_ms_per_day ) / 1000 ) * 2 * ( $conf[ $confidence ] ?? 0.6 ) );
		return round( $severity * 100 + $within, 4 );
	}

	/**
	 * Compare a metric between two equal-length windows.
	 *
	 * Returns null when either window lacks samples, when request volume
	 * changed so much that the windows are not comparable, or when the change
	 * is below both the relative and absolute thresholds.
	 *
	 * @param MetricAccumulator $current     Current window.
	 * @param MetricAccumulator $previous    Previous window.
	 * @param string            $metric      p95_ms|error_rate|avg_mem|avg_db_ms|avg_db_queries.
	 * @param float             $min_ratio   Minimum relative increase (0.5 = +50 %).
	 * @param float             $min_abs     Minimum absolute increase in the metric's unit.
	 * @param int               $min_samples Minimum samples in each window.
	 * @param float             $max_volume_change Allowed volume ratio either way.
	 * @return array{before: float, after: float, change: float, samples_before: int, samples_after: int, volume_ratio: float}|null
	 */
	public static function regression( MetricAccumulator $current, MetricAccumulator $previous, string $metric, float $min_ratio, float $min_abs, int $min_samples, float $max_volume_change = 4.0 ): ?array {
		if ( $current->samples < $min_samples || $previous->samples < $min_samples || $previous->count <= 0 ) {
			return null;
		}
		$volume = $current->count / $previous->count;
		if ( $volume > $max_volume_change || $volume < 1 / $max_volume_change ) {
			return null;
		}
		$after  = $current->stats( 3600 )[ $metric ] ?? null;
		$before = $previous->stats( 3600 )[ $metric ] ?? null;
		if ( null === $after || null === $before ) {
			return null;
		}
		$after  = (float) $after;
		$before = (float) $before;
		$delta  = $after - $before;
		if ( $delta < $min_abs || ( $before > 0 && $after / $before < 1 + $min_ratio ) ) {
			return null;
		}
		return array(
			'before'         => $before,
			'after'          => $after,
			'change'         => $before > 0 ? round( $delta / $before, 4 ) : 1.0,
			'samples_before' => $previous->samples,
			'samples_after'  => $current->samples,
			'volume_ratio'   => round( $volume, 3 ),
		);
	}
}
