<?php
/**
 * Scheduled task (WP-Cron) diagnostic rules.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights\Rules;

use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Insights\Dataset;
use LatencyPilot\Insights\Observation;
use LatencyPilot\Insights\Rule;
use LatencyPilot\Insights\RuleKit;
use LatencyPilot\Insights\Scoring;
use LatencyPilot\Insights\Thresholds;

/**
 * Uses the per-event summary stored on each wp-cron.php transaction. Event
 * timing is boundary timing (from one event's start to the next), so it
 * includes rescheduling the following recurring event.
 */
final class CronRules {

	public const SAMPLE = 3000;

	/**
	 * Rule definitions.
	 *
	 * @return list<Rule>
	 */
	public static function rules(): array {
		return array(
			new Rule(
				'cron.slow_event',
				'scheduled_tasks',
				__( 'Slow scheduled events', 'latency-pilot' ),
				array(
					'p95_ms'   => array( 3000, 50, 3600000, __( 'P95 duration threshold (ms)', 'latency-pilot' ) ),
					'min_runs' => array( 3, 1, 100000, __( 'Minimum runs', 'latency-pilot' ) ),
				),
				array( self::class, 'slow' ),
				array( self::class, 'present_slow' )
			),
			new Rule(
				'cron.failures',
				'scheduled_tasks',
				__( 'Recurring scheduled task failures', 'latency-pilot' ),
				array( 'min_failures' => array( 2, 1, 100000, __( 'Minimum failed runs', 'latency-pilot' ) ) ),
				array( self::class, 'failures' ),
				array( self::class, 'present_failures' )
			),
			new Rule(
				'cron.frequency',
				'scheduled_tasks',
				__( 'Very frequent scheduled events', 'latency-pilot' ),
				array( 'per_hour' => array( 60, 1, 100000, __( 'Runs per hour threshold', 'latency-pilot' ) ) ),
				array( self::class, 'frequency' ),
				array( self::class, 'present_frequency' )
			),
			new Rule(
				'cron.cumulative',
				'scheduled_tasks',
				__( 'Expensive repeated background work', 'latency-pilot' ),
				array( 'minutes_per_day' => array( 10, 0.1, 100000, __( 'Cumulative time per day threshold (minutes)', 'latency-pilot' ) ) ),
				array( self::class, 'cumulative' ),
				array( self::class, 'present_cumulative' )
			),
		);
	}

	/**
	 * Per-hook statistics from recent cron runs.
	 *
	 * @param Dataset $data Data.
	 * @return array<string, array<string, mixed>>
	 */
	public static function events( Dataset $data ): array {
		return $data->memo( 'cron.events', static fn(): array => self::compute_events( $data ) );
	}

	/**
	 * Compute per-hook statistics.
	 *
	 * @param Dataset $data Data.
	 * @return array<string, array<string, mixed>>
	 */
	private static function compute_events( Dataset $data ): array {
		$out = array();
		foreach ( $data->recent_transactions( 'cron', self::SAMPLE ) as $row ) {
			foreach ( (array) ( $row['meta']['cron'] ?? array() ) as $ev ) {
				$hook = (string) ( $ev['hook'] ?? '' );
				if ( '' === $hook ) {
					continue;
				}
				$out[ $hook ]                      ??= array(
					'durations'  => array(),
					'weight'     => 0.0,
					'failures'   => 0,
					'components' => array(),
					'traces'     => array(),
					'fatal'      => array(),
				);
				$out[ $hook ]['durations'][]         = (int) ( $ev['us'] ?? 0 );
				$out[ $hook ]['weight']             += (float) $row['weight'];
				$comp                                = (string) ( $ev['component'] ?? '' );
				$out[ $hook ]['components'][ $comp ] = ( $out[ $hook ]['components'][ $comp ] ?? 0 ) + 1;
				if ( (int) $row['is_error'] && ! empty( $ev['last'] ) ) {
					++$out[ $hook ]['failures'];
					if ( isset( $row['meta']['fatal'] ) ) {
						$out[ $hook ]['fatal'] = $row['meta']['fatal'];
					}
				}
				if ( (int) $row['has_trace'] && count( $out[ $hook ]['traces'] ) < 5 ) {
					$out[ $hook ]['traces'][] = (string) $row['trace_id'];
				}
			}
		}
		return $out;
	}

	/**
	 * Percentile of a list.
	 *
	 * @param int[] $values Values.
	 * @param float $q      Quantile.
	 */
	public static function percentile( array $values, float $q ): float {
		if ( ! $values ) {
			return 0.0;
		}
		sort( $values );
		$idx = (int) ceil( $q * count( $values ) ) - 1;
		return (float) $values[ max( 0, min( count( $values ) - 1, $idx ) ) ];
	}

	/**
	 * Owner of a hook.
	 *
	 * @param array<string, int> $components Components.
	 * @return array{0: string, 1: string}
	 */
	private static function owner( array $components ): array {
		arsort( $components );
		$top = (string) array_key_first( $components );
		if ( ComponentResolver::is_extension( $top ) ) {
			return array( $top, Observation::ATTR_DIRECT );
		}
		return array( $top, 'multiple' === $top ? Observation::ATTR_INDIRECT : Observation::ATTR_UNKNOWN );
	}

	/**
	 * Build an observation.
	 *
	 * @param string               $rule     Rule.
	 * @param string               $hook     Hook.
	 * @param array<string, mixed> $ev       Event stats.
	 * @param int                  $severity Severity.
	 * @param array<string, mixed> $metrics  Metrics.
	 * @param float                $impact   Impact ms.
	 * @param Dataset              $data     Data.
	 * @param int                  $min      Minimum samples.
	 */
	private static function observe( string $rule, string $hook, array $ev, int $severity, array $metrics, float $impact, Dataset $data, int $min ): Observation {
		[ $component, $attr ] = self::owner( $ev['components'] );
		$runs                 = count( $ev['durations'] );
		return new Observation(
			$rule,
			'cron_hook',
			$hook,
			$severity,
			Scoring::confidence( $runs, $min, $attr ),
			array_merge(
				array(
					'hook' => $hook,
					'runs' => $runs,
				),
				$metrics
			),
			$ev['weight'] > 0 ? $ev['weight'] : (float) $runs,
			$runs,
			$impact,
			$component,
			$attr,
			'cron',
			$ev['traces'],
			RuleKit::estimated( $data )
		);
	}

	/**
	 * Slow events.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function slow( Dataset $data, Thresholds $t ): array {
		$out = array();
		foreach ( self::events( $data ) as $hook => $ev ) {
			$p95 = self::percentile( $ev['durations'], 0.95 ) / 1000;
			if ( count( $ev['durations'] ) < $t->get( 'min_runs' ) || $p95 < $t->get( 'p95_ms' ) ) {
				continue;
			}
			$total = array_sum( $ev['durations'] ) / 1000;
			$out[] = self::observe(
				'cron.slow_event',
				(string) $hook,
				$ev,
				Scoring::severity( $p95 / $t->get( 'p95_ms' ), RuleKit::per_day( $total, $data ) ),
				array(
					'p95_ms'       => round( $p95, 1 ),
					'max_ms'       => round( max( $ev['durations'] ) / 1000, 1 ),
					'avg_ms'       => round( $total / count( $ev['durations'] ), 1 ),
					'threshold_ms' => $t->get( 'p95_ms' ),
				),
				$total,
				$data,
				(int) $t->get( 'min_runs' )
			);
		}
		return $out;
	}

	/**
	 * Present slow event.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_slow( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: hook */
			'title'     => sprintf( __( 'Slow scheduled event: %s', 'latency-pilot' ), $m['hook'] ),
			/* translators: 1: P95, 2: max, 3: runs */
			'what'      => sprintf( __( 'Runs take %1$s at P95 (slowest %2$s) over %3$s observed runs.', 'latency-pilot' ), RuleKit::ms( (float) $m['p95_ms'] ), RuleKit::ms( (float) $m['max_ms'] ), number_format_i18n( (float) $m['runs'] ) ),
			'verified'  => array( __( 'Measured between WP-Cron event boundaries; the time includes rescheduling the next recurring event.', 'latency-pilot' ) ),
			'suspected' => array(),
			'next'      => array(
				__( 'Check the callbacks registered on this hook (trace detail) and whether the job processes too many items per run; process in smaller batches.', 'latency-pilot' ),
				__( 'Long jobs triggered by visitor page loads delay those visitors; disable the WP-Cron page-load trigger and run wp-cron.php or WP-CLI from a system cron.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Failing events.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function failures( Dataset $data, Thresholds $t ): array {
		$out = array();
		foreach ( self::events( $data ) as $hook => $ev ) {
			if ( $ev['failures'] < $t->get( 'min_failures' ) ) {
				continue;
			}
			$runs  = count( $ev['durations'] );
			$rate  = $runs > 0 ? $ev['failures'] / $runs : 0;
			$out[] = self::observe(
				'cron.failures',
				(string) $hook,
				$ev,
				Scoring::failure_severity( $rate, (float) $ev['failures'] ),
				array(
					'failures' => $ev['failures'],
					'rate'     => round( $rate, 4 ),
					'fatal'    => $ev['fatal'],
				),
				0.0,
				$data,
				(int) $t->get( 'min_failures' )
			);
		}
		return $out;
	}

	/**
	 * Present failures.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_failures( array $e ): array {
		$m        = $e['metrics'];
		$verified = array( __( 'The cron request ended with a fatal error or 5xx status while this event was the one running.', 'latency-pilot' ) );
		if ( ! empty( $m['fatal'] ) ) {
			/* translators: 1: file:line, 2: component, 3: message */
			$verified[] = sprintf( __( 'Fatal error at %1$s (%2$s): %3$s', 'latency-pilot' ), ( $m['fatal']['file'] ?? '' ) . ':' . ( $m['fatal']['line'] ?? '' ), $m['fatal']['component'] ?? '', $m['fatal']['message'] ?? '' );
		}
		return array(
			/* translators: %s: hook */
			'title'     => sprintf( __( 'Scheduled event failing: %s', 'latency-pilot' ), $m['hook'] ),
			/* translators: 1: failures, 2: runs */
			'what'      => sprintf( __( '%1$s of %2$s observed runs failed.', 'latency-pilot' ), number_format_i18n( (float) $m['failures'] ), number_format_i18n( (float) $m['runs'] ) ),
			'verified'  => $verified,
			'suspected' => array( __( 'Because events run one after another in one request, a failure is attributed to the event that was running when it happened.', 'latency-pilot' ) ),
			'next'      => array(
				__( 'Check the PHP error log for the full error at the times of the failed runs.', 'latency-pilot' ),
				__( 'A failed run is usually retried at the next schedule; make sure the job is safe to re-run.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Frequent events.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function frequency( Dataset $data, Thresholds $t ): array {
		$out   = array();
		$hours = max( 1, $data->window()->seconds() / 3600 );
		foreach ( self::events( $data ) as $hook => $ev ) {
			$per_hour = $ev['weight'] / $hours;
			if ( $per_hour < $t->get( 'per_hour' ) ) {
				continue;
			}
			$out[] = self::observe(
				'cron.frequency',
				(string) $hook,
				$ev,
				Scoring::INFO,
				array(
					'per_hour' => round( $per_hour, 1 ),
					'avg_ms'   => round( array_sum( $ev['durations'] ) / max( 1, count( $ev['durations'] ) ) / 1000, 1 ),
				),
				array_sum( $ev['durations'] ) / 1000,
				$data,
				3
			);
		}
		return $out;
	}

	/**
	 * Present frequency.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_frequency( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: hook */
			'title'     => sprintf( __( 'Very frequent scheduled event: %s', 'latency-pilot' ), $m['hook'] ),
			/* translators: 1: runs per hour, 2: average */
			'what'      => sprintf( __( 'The event runs about %1$s times per hour, averaging %2$s per run.', 'latency-pilot' ), number_format_i18n( (float) $m['per_hour'], 1 ), RuleKit::ms( (float) $m['avg_ms'] ) ),
			'verified'  => array( __( 'Counted from monitored wp-cron.php requests (estimated if sampling is enabled).', 'latency-pilot' ) ),
			'suspected' => array( __( 'Very frequent runs may be intended, or may come from a missed lock or an event rescheduled repeatedly.', 'latency-pilot' ) ),
			'next'      => array( __( 'Check the event’s schedule (e.g. with WP Crontrol or “wp cron event list”) and whether a longer interval would do.', 'latency-pilot' ) ),
		);
	}

	/**
	 * Cumulative background time.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function cumulative( Dataset $data, Thresholds $t ): array {
		$out = array();
		foreach ( self::events( $data ) as $hook => $ev ) {
			$runs    = max( 1, count( $ev['durations'] ) );
			$scale   = $ev['weight'] > 0 ? $ev['weight'] / $runs : 1.0;
			$total   = array_sum( $ev['durations'] ) / 1000 * $scale;
			$per_day = RuleKit::per_day( $total, $data );
			if ( $per_day < $t->get( 'minutes_per_day' ) * 60000 ) {
				continue;
			}
			$out[] = self::observe(
				'cron.cumulative',
				(string) $hook,
				$ev,
				Scoring::severity( $per_day / ( $t->get( 'minutes_per_day' ) * 60000 ), $per_day ),
				array(
					'ms_per_day' => round( $per_day, 1 ),
					'avg_ms'     => round( array_sum( $ev['durations'] ) / $runs / 1000, 1 ),
				),
				$total,
				$data,
				3
			);
		}
		return $out;
	}

	/**
	 * Present cumulative.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_cumulative( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: hook */
			'title'     => sprintf( __( 'Expensive background job: %s', 'latency-pilot' ), $m['hook'] ),
			/* translators: 1: per day, 2: runs */
			'what'      => sprintf( __( 'This event uses about %1$s of PHP time per day across %2$s observed runs.', 'latency-pilot' ), RuleKit::ms( (float) $m['ms_per_day'] ), number_format_i18n( (float) $m['runs'] ) ),
			'verified'  => array(),
			'suspected' => array(),
			'next'      => array( __( 'Check whether each run re-processes the same data; incremental processing or a longer interval reduces total work.', 'latency-pilot' ) ),
		);
	}
}
