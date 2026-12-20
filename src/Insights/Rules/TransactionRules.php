<?php
/**
 * Transaction diagnostic rules.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights\Rules;

use LatencyPilot\Aggregation\MetricAccumulator;
use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Insights\Dataset;
use LatencyPilot\Insights\Observation;
use LatencyPilot\Insights\Rule;
use LatencyPilot\Insights\RuleKit;
use LatencyPilot\Insights\Scoring;
use LatencyPilot\Insights\Thresholds;

/**
 * Rules over transaction groups (rollups) and their retained traces.
 */
final class TransactionRules {

	private const SLOW_TYPES = array( 'frontend', 'admin', 'ajax', 'rest', 'admin_post', 'login', 'xmlrpc' );

	/**
	 * Rule definitions.
	 *
	 * @return list<Rule>
	 */
	public static function rules(): array {
		$slow = array();
		foreach ( array(
			'frontend'   => 1000,
			'admin'      => 2000,
			'ajax'       => 1000,
			'rest'       => 1000,
			'admin_post' => 2000,
			'login'      => 1000,
			'xmlrpc'     => 2000,
		) as $type => $ms ) {
			/* translators: %s: transaction type */
			$slow[ $type . '_ms' ] = array( $ms, 50, 600000, sprintf( __( 'P95 threshold for %s (ms)', 'latency-pilot' ), RuleKit::type_label( $type ) ) );
		}
		return array(
			new Rule( 'txn.slow', 'transactions', __( 'Slow transactions', 'latency-pilot' ), $slow, array( self::class, 'slow' ), array( self::class, 'present_slow' ) ),
			new Rule(
				'txn.failures',
				'transactions',
				__( 'Recurring transaction failures', 'latency-pilot' ),
				array(
					'rate'       => array( 0.02, 0.001, 1, __( 'Error rate threshold', 'latency-pilot' ) ),
					'min_errors' => array( 3, 1, 100000, __( 'Minimum errors', 'latency-pilot' ) ),
				),
				array( self::class, 'failures' ),
				array( self::class, 'present_failures' )
			),
			new Rule(
				'txn.cumulative',
				'transactions',
				__( 'High-frequency transaction dominates server time', 'latency-pilot' ),
				array(
					'share'   => array( 0.25, 0.05, 1, __( 'Share of total server time threshold', 'latency-pilot' ) ),
					'min_rpm' => array( 1, 0.01, 100000, __( 'Minimum requests per minute', 'latency-pilot' ) ),
				),
				array( self::class, 'cumulative' ),
				array( self::class, 'present_cumulative' )
			),
			new Rule(
				'txn.memory',
				'transactions',
				__( 'High memory consumption', 'latency-pilot' ),
				array( 'ratio' => array( 0.75, 0.1, 1, __( 'Peak memory as a share of the memory limit', 'latency-pilot' ) ) ),
				array( self::class, 'memory' ),
				array( self::class, 'present_memory' )
			),
			new Rule(
				'txn.latency_regression',
				'transactions',
				__( 'Response time regression', 'latency-pilot' ),
				array(
					'increase' => array( 0.5, 0.1, 100, __( 'Minimum relative P95 increase', 'latency-pilot' ) ),
					'min_ms'   => array( 100, 1, 60000, __( 'Minimum absolute P95 increase (ms)', 'latency-pilot' ) ),
				),
				array( self::class, 'latency_regression' ),
				array( self::class, 'present_regression' )
			),
			new Rule(
				'txn.error_regression',
				'transactions',
				__( 'Rising error rate', 'latency-pilot' ),
				array( 'min_increase' => array( 0.02, 0.001, 1, __( 'Minimum absolute error-rate increase', 'latency-pilot' ) ) ),
				array( self::class, 'error_regression' ),
				array( self::class, 'present_regression' )
			),
			new Rule(
				'txn.memory_regression',
				'transactions',
				__( 'Increasing memory consumption', 'latency-pilot' ),
				array(
					'increase' => array( 0.3, 0.05, 100, __( 'Minimum relative increase in average peak memory', 'latency-pilot' ) ),
					'min_mb'   => array( 8, 1, 4096, __( 'Minimum absolute increase (MB)', 'latency-pilot' ) ),
				),
				array( self::class, 'memory_regression' ),
				array( self::class, 'present_regression' )
			),
		);
	}

	/**
	 * Handler component for a transaction from recent summaries.
	 *
	 * @param Dataset $data Data.
	 * @param string  $key  Transaction key.
	 * @return array{0: string, 1: string}
	 */
	public static function handler( Dataset $data, string $key ): array {
		[ $type, $name ] = RuleKit::txn( $key );
		if ( ! in_array( $type, array( 'ajax', 'rest', 'admin_post' ), true ) ) {
			return array( '', Observation::ATTR_UNKNOWN );
		}
		$counts = array();
		foreach ( $data->recent_transactions( $type, 2000, false, false ) as $row ) {
			if ( $row['name'] === $name && '' !== (string) $row['component'] ) {
				$counts[ (string) $row['component'] ] = ( $counts[ (string) $row['component'] ] ?? 0 ) + 1;
			}
		}
		if ( ! $counts ) {
			return array( '', Observation::ATTR_UNKNOWN );
		}
		arsort( $counts );
		$component = (string) array_key_first( $counts );
		// The handler's owner is verified, but the request time also includes everything else WordPress loads.
		return array( $component, ComponentResolver::is_extension( $component ) ? Observation::ATTR_INDIRECT : Observation::ATTR_UNKNOWN );
	}

	/**
	 * Slow transaction groups.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function slow( Dataset $data, Thresholds $t ): array {
		$out = array();
		foreach ( $data->groups( 'txn' ) as $key => $acc ) {
			[ $type ] = RuleKit::txn( (string) $key );
			if ( ! in_array( $type, self::SLOW_TYPES, true ) || $acc->samples < $t->min_samples ) {
				continue;
			}
			$threshold = $t->get( $type . '_ms' );
			$s         = $acc->stats( $data->window()->seconds() );
			if ( null === $s['p95_ms'] || $s['p95_ms'] < $threshold ) {
				continue;
			}
			[ $component, $attribution ] = self::handler( $data, (string) $key );
			$out[]                       = new Observation(
				'txn.slow',
				'transaction',
				(string) $key,
				Scoring::severity( $s['p95_ms'] / $threshold, RuleKit::per_day( $acc->sum_us / 1000, $data ) ),
				Scoring::confidence( $acc->samples, $t->min_samples, Observation::ATTR_DIRECT ),
				array(
					'p50_ms'         => $s['p50_ms'],
					'p95_ms'         => $s['p95_ms'],
					'p99_ms'         => $s['p99_ms'],
					'max_ms'         => $s['max_ms'],
					'avg_ms'         => $s['avg_ms'],
					'requests'       => $s['count'],
					'threshold_ms'   => $threshold,
					'avg_db_queries' => $s['avg_db_queries'],
					'avg_db_ms'      => $s['avg_db_ms'],
					'avg_http_ms'    => $s['avg_http_ms'],
					'http_share'     => $acc->sum_us > 0 ? round( $acc->http_us / $acc->sum_us, 4 ) : 0,
					'db_share'       => ( $acc->db_us_n > 0 && $acc->sum_us > 0 ) ? round( ( $acc->db_us / $acc->db_us_n ) / ( $acc->sum_us / $acc->count ), 4 ) : null,
				),
				$acc->count,
				$acc->samples,
				$acc->sum_us / 1000,
				$component,
				$attribution,
				$type,
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Human title for a transaction.
	 *
	 * @param string $key Transaction key.
	 */
	public static function subject_title( string $key ): string {
		[ $type, $name ] = RuleKit::txn( $key );
		$action          = str_contains( $name, '→' ) ? trim( (string) substr( $name, (int) strrpos( $name, '→' ) + 3 ) ) : '';
		if ( 'ajax' === $type && '' !== $action ) {
			/* translators: %s: AJAX action */
			return sprintf( __( 'AJAX action “%s”', 'latency-pilot' ), $action );
		}
		if ( 'admin_post' === $type && '' !== $action ) {
			/* translators: %s: admin-post action */
			return sprintf( __( 'admin-post action “%s”', 'latency-pilot' ), $action );
		}
		if ( 'admin' === $type && str_starts_with( $name, 'POST ' ) ) {
			/* translators: %s: admin screen */
			return sprintf( __( 'admin form submission %s', 'latency-pilot' ), substr( $name, 5 ) );
		}
		if ( 'rest' === $type ) {
			/* translators: %s: method and route */
			return sprintf( __( 'REST endpoint %s', 'latency-pilot' ), $name );
		}
		/* translators: 1: type label, 2: name */
		return sprintf( __( '%1$s %2$s', 'latency-pilot' ), RuleKit::type_label( $type ), $name );
	}

	/**
	 * Present slow.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_slow( array $e ): array {
		$m         = $e['metrics'];
		$verified  = array(
			/* translators: 1: median, 2: P99, 3: max */
			sprintf( __( 'Median %1$s, P99 %2$s, slowest %3$s.', 'latency-pilot' ), RuleKit::ms( (float) $m['p50_ms'] ), RuleKit::ms( (float) $m['p99_ms'] ), RuleKit::ms( (float) $m['max_ms'] ) ),
			/* translators: 1: queries, 2: HTTP time */
			sprintf( __( 'Per request on average: %1$s database queries and %2$s waiting for external HTTP calls.', 'latency-pilot' ), number_format_i18n( (float) $m['avg_db_queries'] ), RuleKit::ms( (float) $m['avg_http_ms'] ) ),
		);
		$next      = array();
		$suspected = array();
		if ( (float) $m['http_share'] >= 0.3 ) {
			/* translators: %s: share */
			$suspected[] = sprintf( __( 'External HTTP calls account for %s of the time; they are the most likely contributor.', 'latency-pilot' ), RuleKit::pct( (float) $m['http_share'] ) );
			$next[]      = __( 'Review the external calls made by this transaction (transaction detail view) and the related External HTTP findings.', 'latency-pilot' );
		}
		if ( null !== $m['db_share'] && (float) $m['db_share'] >= 0.3 ) {
			/* translators: %s: share */
			$suspected[] = sprintf( __( 'Database queries account for about %s of the time.', 'latency-pilot' ), RuleKit::pct( (float) $m['db_share'] ) );
			$next[]      = __( 'Review the Database findings for this transaction; consider object caching for repeated reads.', 'latency-pilot' );
		} elseif ( null === $m['db_share'] && (float) $m['avg_db_queries'] >= 100 ) {
			$suspected[] = __( 'The query count is high, but database time is not measured on this site (SAVEQUERIES is off), so its contribution cannot be confirmed.', 'latency-pilot' );
		}
		if ( ! $suspected ) {
			$suspected[] = __( 'Neither database queries nor external calls explain most of the time. The remaining time is PHP execution in code that Latency Pilot does not profile at function level.', 'latency-pilot' );
		}
		if ( ! empty( $e['component'] ) ) {
			/* translators: %s: component */
			$next[] = sprintf( __( 'The request handler belongs to %s; profile its callback with a development profiler to locate the slow code.', 'latency-pilot' ), $e['component'] );
		}
		$next[] = __( 'Open the slowest retained traces: the waterfall shows which lifecycle phase and which spans take the time, and how much is uninstrumented.', 'latency-pilot' );
		return array(
			/* translators: %s: transaction */
			'title'     => sprintf( __( 'Slow %s', 'latency-pilot' ), self::subject_title( (string) $e['subject'] ) ),
			/* translators: 1: P95, 2: threshold */
			'what'      => sprintf( __( 'P95 response time is %1$s, above the %2$s threshold for this request type.', 'latency-pilot' ), RuleKit::ms( (float) $m['p95_ms'] ), RuleKit::ms( (float) $m['threshold_ms'] ) ),
			'verified'  => $verified,
			'suspected' => $suspected,
			'next'      => $next,
		);
	}

	/**
	 * Recurring failures.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function failures( Dataset $data, Thresholds $t ): array {
		$out    = array();
		$fatals = array();
		foreach ( $data->recent_transactions( '', 500, true ) as $row ) {
			if ( (int) $row['is_error'] && isset( $row['meta']['fatal'] ) ) {
				$key                      = $row['type'] . '|' . $row['name'];
				$f                        = $row['meta']['fatal'];
				$loc                      = ( $f['file'] ?? '' ) . ':' . ( $f['line'] ?? '' );
				$fatals[ $key ][ $loc ] ??= array(
					'location'  => $loc,
					'component' => (string) ( $f['component'] ?? '' ),
					'message'   => (string) ( $f['message'] ?? '' ),
					'count'     => 0,
				);
				++$fatals[ $key ][ $loc ]['count'];
			}
		}
		foreach ( $data->groups( 'txn' ) as $key => $acc ) {
			$rate     = $acc->count > 0 ? $acc->errors / $acc->count : 0.0;
			[ $type ] = RuleKit::txn( (string) $key );
			// WP-Cron failures are reported per scheduled event by cron.failures.
			if ( 'cron' === $type || $acc->errors < $t->get( 'min_errors' ) || $rate < $t->get( 'rate' ) ) {
				continue;
			}
			$locations = array_values( $fatals[ $key ] ?? array() );
			usort( $locations, static fn( array $a, array $b ): int => $b['count'] <=> $a['count'] );
			$component   = $locations[0]['component'] ?? '';
			$attribution = ComponentResolver::is_extension( $component ) ? Observation::ATTR_DIRECT : Observation::ATTR_UNKNOWN;
			$out[]       = new Observation(
				'txn.failures',
				'transaction',
				(string) $key,
				Scoring::failure_severity( $rate, $acc->errors ),
				Scoring::confidence( $acc->samples, $t->min_samples, $attribution ),
				array(
					'requests'   => round( $acc->count, 1 ),
					'errors'     => round( $acc->errors, 1 ),
					'error_rate' => round( $rate, 4 ),
					'fatals'     => array_slice( $locations, 0, 3 ),
				),
				$acc->errors,
				$acc->samples,
				$acc->count > 0 ? $acc->sum_us / 1000 * $rate : 0.0,
				$component,
				$attribution,
				$type,
				array(),
				RuleKit::estimated( $data )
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
		$verified = array();
		foreach ( (array) $m['fatals'] as $f ) {
			/* translators: 1: count, 2: file:line, 3: component, 4: message */
			$verified[] = sprintf( __( '%1$s× fatal error at %2$s (%3$s): %4$s', 'latency-pilot' ), number_format_i18n( (float) $f['count'] ), $f['location'], '' !== $f['component'] ? $f['component'] : __( 'unknown component', 'latency-pilot' ), $f['message'] );
		}
		if ( ! $verified ) {
			$verified[] = __( 'Failures are HTTP 5xx responses without a recorded PHP fatal error; the code returning the error status is not identified.', 'latency-pilot' );
		}
		return array(
			/* translators: %s: transaction */
			'title'     => sprintf( __( 'Recurring failures: %s', 'latency-pilot' ), self::subject_title( (string) $e['subject'] ) ),
			/* translators: 1: rate, 2: errors, 3: requests */
			'what'      => sprintf( __( '%1$s of requests failed (%2$s of %3$s) with a 5xx status or a fatal error.', 'latency-pilot' ), RuleKit::pct( (float) $m['error_rate'] ), number_format_i18n( (float) $m['errors'] ), number_format_i18n( (float) $m['requests'] ) ),
			'verified'  => $verified,
			'suspected' => array(),
			'next'      => array(
				__( 'Open a failed trace to see where in the request lifecycle the failure happened.', 'latency-pilot' ),
				__( 'Check the PHP error log around the listed times for the full error and stack trace (Latency Pilot stores only a redacted summary).', 'latency-pilot' ),
				__( 'If a deployment happened shortly before failures started, review that change first.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Share of total server time.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function cumulative( Dataset $data, Thresholds $t ): array {
		$out   = array();
		$all   = $data->groups( 'all' )['*'] ?? null;
		$total = $all ? $all->sum_us : 0.0;
		if ( $total <= 0 ) {
			return $out;
		}
		$minutes = max( 1, $data->window()->seconds() / 60 );
		foreach ( $data->groups( 'txn' ) as $key => $acc ) {
			$share = $acc->sum_us / $total;
			$rpm   = $acc->count / $minutes;
			if ( $acc->samples < $t->min_samples || $share < $t->get( 'share' ) || $rpm < $t->get( 'min_rpm' ) ) {
				continue;
			}
			[ $type ] = RuleKit::txn( (string) $key );
			$s        = $acc->stats( $data->window()->seconds() );
			$out[]    = new Observation(
				'txn.cumulative',
				'transaction',
				(string) $key,
				max( Scoring::INFO, Scoring::severity( $share / $t->get( 'share' ), RuleKit::per_day( $acc->sum_us / 1000, $data ) ) - 1 ),
				Scoring::confidence( $acc->samples, $t->min_samples, Observation::ATTR_DIRECT ),
				array(
					'share'    => round( $share, 4 ),
					'rpm'      => round( $rpm, 3 ),
					'avg_ms'   => $s['avg_ms'],
					'requests' => $s['count'],
					'total_ms' => $s['total_ms'],
				),
				$acc->count,
				$acc->samples,
				$acc->sum_us / 1000,
				'',
				Observation::ATTR_DIRECT,
				$type,
				array(),
				RuleKit::estimated( $data )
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
			/* translators: %s: transaction */
			'title'     => sprintf( __( 'Dominates server time: %s', 'latency-pilot' ), self::subject_title( (string) $e['subject'] ) ),
			/* translators: 1: share, 2: requests per minute, 3: average */
			'what'      => sprintf( __( 'This transaction accounts for %1$s of all measured PHP request time, at %2$s requests per minute averaging %3$s each.', 'latency-pilot' ), RuleKit::pct( (float) $m['share'] ), number_format_i18n( (float) $m['rpm'], 2 ), RuleKit::ms( (float) $m['avg_ms'] ) ),
			'verified'  => array( __( 'Individually fast requests can still dominate total server load when they are frequent.', 'latency-pilot' ) ),
			'suspected' => array(),
			'next'      => array(
				__( 'Check whether the request frequency is expected (for example heartbeat intervals, polling scripts, bots or uncached pages).', 'latency-pilot' ),
				__( 'Small per-request savings here have the largest total effect; consider page or fragment caching where the response is not personalised.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Memory close to the limit.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function memory( Dataset $data, Thresholds $t ): array {
		$out   = array();
		$limit = $data->memory_limit();
		if ( $limit <= 0 ) {
			return $out;
		}
		foreach ( $data->groups( 'txn' ) as $key => $acc ) {
			[ $type ] = RuleKit::txn( (string) $key );
			if ( 'cli' === $type || $acc->samples < $t->min_samples ) {
				continue;
			}
			$ratio = $acc->max_mem / $limit;
			if ( $ratio < $t->get( 'ratio' ) ) {
				continue;
			}
			$s     = $acc->stats( $data->window()->seconds() );
			$out[] = new Observation(
				'txn.memory',
				'transaction',
				(string) $key,
				$ratio >= 0.95 ? Scoring::HIGH : ( $ratio >= 0.85 ? Scoring::MEDIUM : Scoring::LOW ),
				Scoring::confidence( $acc->samples, $t->min_samples, Observation::ATTR_DIRECT ),
				array(
					'max_mem'  => $acc->max_mem,
					'avg_mem'  => $s['avg_mem'],
					'limit'    => $limit,
					'ratio'    => round( $ratio, 4 ),
					'requests' => $s['count'],
				),
				$acc->count,
				$acc->samples,
				0.0,
				'',
				Observation::ATTR_DIRECT,
				$type,
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Present memory.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_memory( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: transaction */
			'title'     => sprintf( __( 'High memory use: %s', 'latency-pilot' ), self::subject_title( (string) $e['subject'] ) ),
			/* translators: 1: peak, 2: share, 3: limit, 4: average */
			'what'      => sprintf( __( 'Peak memory reached %1$s (%2$s of the %3$s limit); the average peak is %4$s.', 'latency-pilot' ), RuleKit::bytes( (float) $m['max_mem'] ), RuleKit::pct( (float) $m['ratio'] ), RuleKit::bytes( (float) $m['limit'] ), RuleKit::bytes( (float) $m['avg_mem'] ) ),
			'verified'  => array( __( 'Measured with memory_get_peak_usage() at the end of each request.', 'latency-pilot' ) ),
			'suspected' => array( __( 'Typical causes are loading large result sets or files into memory at once; requests near the limit risk fatal “allowed memory size exhausted” errors.', 'latency-pilot' ) ),
			'next'      => array(
				__( 'Look for queries without limits (e.g. posts_per_page = -1), large option values or large files read into memory, and process them in batches.', 'latency-pilot' ),
				__( 'Raising the memory limit hides the symptom; confirm the memory use is expected first.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Generic transaction regression.
	 *
	 * @param string     $rule   Rule.
	 * @param Dataset    $data   Data.
	 * @param Thresholds $t      Thresholds.
	 * @param string     $metric Metric.
	 * @param float      $ratio  Min ratio.
	 * @param float      $abs    Min absolute.
	 * @return list<Observation>
	 */
	public static function regression( string $rule, Dataset $data, Thresholds $t, string $metric, float $ratio, float $abs ): array {
		$out  = array();
		$prev = $data->groups( 'txn', true );
		foreach ( $data->groups( 'txn' ) as $key => $acc ) {
			[ $type ] = RuleKit::txn( (string) $key );
			if ( 'cli' === $type ) {
				continue;
			}
			$reg = Scoring::regression( $acc, $prev[ $key ] ?? new MetricAccumulator(), $metric, $ratio, $abs, $t->min_samples );
			if ( null === $reg ) {
				continue;
			}
			$severity = 'error_rate' === $metric
				? Scoring::failure_severity( $reg['after'], $acc->errors )
				: Scoring::severity( 1 + $reg['change'], RuleKit::per_day( $acc->sum_us / 1000, $data ) );
			$out[]    = new Observation(
				$rule,
				'transaction',
				(string) $key,
				$severity,
				Scoring::confidence( min( $reg['samples_before'], $reg['samples_after'] ), $t->min_samples, Observation::ATTR_DIRECT ),
				array_merge( array( 'metric' => $metric ), $reg ),
				$acc->count,
				$acc->samples,
				$acc->sum_us / 1000,
				'',
				Observation::ATTR_UNKNOWN,
				$type,
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * P95 regression.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function latency_regression( Dataset $data, Thresholds $t ): array {
		return self::regression( 'txn.latency_regression', $data, $t, 'p95_ms', $t->get( 'increase' ), $t->get( 'min_ms' ) );
	}

	/**
	 * Error-rate regression.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function error_regression( Dataset $data, Thresholds $t ): array {
		return self::regression( 'txn.error_regression', $data, $t, 'error_rate', 0.5, $t->get( 'min_increase' ) );
	}

	/**
	 * Memory regression.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function memory_regression( Dataset $data, Thresholds $t ): array {
		return self::regression( 'txn.memory_regression', $data, $t, 'avg_mem', $t->get( 'increase' ), $t->get( 'min_mb' ) * 1048576 );
	}

	/**
	 * Present any transaction or database regression.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_regression( array $e ): array {
		$m      = $e['metrics'];
		$metric = (string) $m['metric'];
		$fmt    = static function ( float $v ) use ( $metric ): string {
			switch ( $metric ) {
				case 'error_rate':
					return RuleKit::pct( $v );
				case 'avg_mem':
					return RuleKit::bytes( $v );
				case 'avg_db_queries':
					return number_format_i18n( $v, 1 );
				default:
					return RuleKit::ms( $v );
			}
		};
		$labels = array(
			'p95_ms'         => __( 'P95 response time', 'latency-pilot' ),
			'error_rate'     => __( 'Error rate', 'latency-pilot' ),
			'avg_mem'        => __( 'Average peak memory', 'latency-pilot' ),
			'avg_db_ms'      => __( 'Average database time', 'latency-pilot' ),
			'avg_db_queries' => __( 'Average database queries', 'latency-pilot' ),
		);
		$label  = $labels[ $metric ] ?? $metric;
		return array(
			/* translators: 1: metric, 2: transaction */
			'title'     => sprintf( __( '%1$s increased: %2$s', 'latency-pilot' ), $label, self::subject_title( (string) $e['subject'] ) ),
			/* translators: 1: metric, 2: before, 3: after, 4: change */
			'what'      => sprintf( __( '%1$s rose from %2$s to %3$s (+%4$s) compared with the previous period of equal length.', 'latency-pilot' ), $label, $fmt( (float) $m['before'] ), $fmt( (float) $m['after'] ), RuleKit::pct( (float) $m['change'] ) ),
			'verified'  => array(
				/* translators: 1: samples before, 2: samples after, 3: volume ratio */
				sprintf( __( 'Compared %1$s and %2$s sampled requests; request volume ratio %3$s, within the comparable range.', 'latency-pilot' ), number_format_i18n( (float) $m['samples_before'] ), number_format_i18n( (float) $m['samples_after'] ), number_format_i18n( (float) $m['volume_ratio'], 2 ) ),
			),
			'suspected' => array( __( 'This establishes when the change happened, not why. Deployments, content changes, traffic mix and external services are all possible causes.', 'latency-pilot' ) ),
			'next'      => array(
				__( 'Check the Deployments view for plugin, theme or core updates near the start of the change.', 'latency-pilot' ),
				__( 'Compare a recent slow trace with an older one in the transaction detail view.', 'latency-pilot' ),
			),
		);
	}
}
