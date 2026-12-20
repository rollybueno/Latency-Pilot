<?php
/**
 * Plugin and theme attribution rules.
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
use LatencyPilot\Insights\SpanMath;
use LatencyPilot\Insights\Thresholds;

/**
 * A component is only named when telemetry ties it to the measured work:
 * the call site of an outbound request, the owner of a request handler, the
 * calling code of a query, or the component of a measured span. Being active
 * or merely present on a stack is never enough.
 */
final class ComponentRules {

	/**
	 * Rule definitions.
	 *
	 * @return list<Rule>
	 */
	public static function rules(): array {
		return array(
			new Rule(
				'component.http_wait',
				'components',
				__( 'Component initiating expensive external requests', 'latency-pilot' ),
				array(
					'share'           => array( 0.25, 0.05, 1, __( 'Share of all outbound waiting time', 'latency-pilot' ) ),
					'minutes_per_day' => array( 5, 0.1, 100000, __( 'Waiting time per day threshold (minutes)', 'latency-pilot' ) ),
				),
				array( self::class, 'http_wait' ),
				array( self::class, 'present_http_wait' )
			),
			new Rule(
				'component.handler_time',
				'components',
				__( 'Component owning expensive request handlers', 'latency-pilot' ),
				array(
					'share'           => array( 0.2, 0.05, 1, __( 'Share of sampled handler request time', 'latency-pilot' ) ),
					'minutes_per_day' => array( 5, 0.1, 100000, __( 'Estimated time per day threshold (minutes)', 'latency-pilot' ) ),
				),
				array( self::class, 'handler_time' ),
				array( self::class, 'present_handler_time' )
			),
			new Rule(
				'component.slow_queries',
				'components',
				__( 'Component responsible for slow database queries', 'latency-pilot' ),
				array(
					'share'  => array( 0.25, 0.05, 1, __( 'Share of sampled query time', 'latency-pilot' ) ),
					'min_ms' => array( 1000, 1, 1.0E9, __( 'Minimum query time in the sample (ms)', 'latency-pilot' ) ),
				),
				array( self::class, 'slow_queries' ),
				array( self::class, 'present_slow_queries' ),
				'savequeries'
			),
		);
	}

	/**
	 * Outbound wait by initiating component.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function http_wait( Dataset $data, Thresholds $t ): array {
		$groups = $data->groups( 'http_component' );
		$total  = 0.0;
		foreach ( $groups as $acc ) {
			$total += $acc->sum_us;
		}
		$out = array();
		foreach ( $groups as $component => $acc ) {
			if ( 'unknown' === $component || $total <= 0 ) {
				continue;
			}
			$share   = $acc->sum_us / $total;
			$per_day = RuleKit::per_day( $acc->sum_us / 1000, $data );
			if ( $acc->samples < $t->min_samples || $share < $t->get( 'share' ) || $per_day < $t->get( 'minutes_per_day' ) * 60000 ) {
				continue;
			}
			$attr  = ComponentResolver::is_extension( (string) $component ) ? Observation::ATTR_DIRECT : Observation::ATTR_INDIRECT;
			$s     = $acc->stats( $data->window()->seconds() );
			$out[] = new Observation(
				'component.http_wait',
				'component',
				(string) $component,
				Scoring::severity( $per_day / ( $t->get( 'minutes_per_day' ) * 60000 ), $per_day ),
				Scoring::confidence( $acc->samples, $t->min_samples, $attr ),
				array(
					'share'      => round( $share, 4 ),
					'ms_per_day' => round( $per_day, 1 ),
					'calls'      => $s['count'],
					'avg_ms'     => $s['avg_ms'],
					'p95_ms'     => $s['p95_ms'],
				),
				$acc->count,
				$acc->samples,
				$acc->sum_us / 1000,
				(string) $component,
				$attr,
				'',
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Present.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_http_wait( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: component */
			'title'     => sprintf( __( '%s initiates most external waiting time', 'latency-pilot' ), $e['subject'] ),
			/* translators: 1: share, 2: per day, 3: calls */
			'what'      => sprintf( __( 'Calls started by this component account for %1$s of outbound waiting time (about %2$s per day, %3$s calls in the window).', 'latency-pilot' ), RuleKit::pct( (float) $m['share'] ), RuleKit::ms( (float) $m['ms_per_day'] ), number_format_i18n( (float) $m['calls'] ) ),
			'verified'  => array( __( 'Attribution comes from the first plugin, theme or mu-plugin frame on the stack of each call (its call site).', 'latency-pilot' ) ),
			'suspected' => 'direct' === ( $e['attribution'] ?? '' ) ? array() : array( __( 'Only WordPress core frames were found for these calls; core may be acting on behalf of another component (for example update checks or oEmbed).', 'latency-pilot' ) ),
			'next'      => array( __( 'Open External Services → Initiating components to see the hosts and call sites involved, then review the related External HTTP findings.', 'latency-pilot' ) ),
		);
	}

	/**
	 * Handler owners.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function handler_time( Dataset $data, Thresholds $t ): array {
		$by_comp = array();
		$total   = 0.0;
		$rows    = 0;
		foreach ( array( 'ajax', 'rest', 'admin_post' ) as $type ) {
			foreach ( $data->recent_transactions( $type, 2000, false, false ) as $row ) {
				if ( ! (int) $row['in_sample'] ) {
					continue;
				}
				++$rows;
				$us     = (int) $row['duration_us'] * (float) $row['weight'];
				$total += $us;
				$comp   = (string) $row['component'];
				if ( ComponentResolver::is_extension( $comp ) ) {
					$by_comp[ $comp ]['us']                                  = ( $by_comp[ $comp ]['us'] ?? 0 ) + $us;
					$by_comp[ $comp ]['n']                                   = ( $by_comp[ $comp ]['n'] ?? 0 ) + 1;
					$by_comp[ $comp ]['names'][ $type . '|' . $row['name'] ] = true;
				}
			}
		}
		if ( $total <= 0 ) {
			return array();
		}
		// Direct measurement: exclusive span time per component in retained traces (no double counting of nested spans).
		$direct = array();
		foreach ( $data->traced_spans( 100 ) as $spans ) {
			foreach ( SpanMath::by_component( $spans ) as $comp => $us ) {
				$direct[ $comp ] = ( $direct[ $comp ] ?? 0 ) + $us;
			}
		}
		$out = array();
		foreach ( $by_comp as $comp => $c ) {
			$share   = $c['us'] / $total;
			$per_day = RuleKit::per_day( $c['us'] / 1000, $data );
			if ( $c['n'] < $t->min_samples || $share < $t->get( 'share' ) || $per_day < $t->get( 'minutes_per_day' ) * 60000 ) {
				continue;
			}
			$out[] = new Observation(
				'component.handler_time',
				'component',
				(string) $comp,
				Scoring::severity( $share / $t->get( 'share' ), $per_day ),
				Scoring::confidence( (int) $c['n'], $t->min_samples, Observation::ATTR_INDIRECT ),
				array(
					'share'             => round( $share, 4 ),
					'ms_per_day'        => round( $per_day, 1 ),
					'requests'          => $c['n'],
					'handlers'          => array_slice( array_keys( $c['names'] ), 0, 8 ),
					'span_exclusive_ms' => isset( $direct[ $comp ] ) ? round( $direct[ $comp ] / 1000, 1 ) : null,
					'sample_rows'       => $rows,
				),
				(float) $c['n'],
				(int) $c['n'],
				$c['us'] / 1000,
				(string) $comp,
				Observation::ATTR_INDIRECT,
				'',
				array(),
				true
			);
		}
		return $out;
	}

	/**
	 * Present.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_handler_time( array $e ): array {
		$m        = $e['metrics'];
		$verified = array(
			/* translators: %s: handlers */
			sprintf( __( 'Handlers owned by this component: %s.', 'latency-pilot' ), implode( ', ', (array) $m['handlers'] ) ),
		);
		if ( null !== $m['span_exclusive_ms'] ) {
			/* translators: %s: time */
			$verified[] = sprintf( __( 'Measured exclusive time of this component’s spans in retained traces: %s (traces favour slow and failed requests).', 'latency-pilot' ), RuleKit::ms( (float) $m['span_exclusive_ms'] ) );
		}
		return array(
			/* translators: %s: component */
			'title'     => sprintf( __( '%s owns expensive request handlers', 'latency-pilot' ), $e['subject'] ),
			/* translators: 1: share, 2: per day */
			'what'      => sprintf( __( 'AJAX, REST and admin-post requests handled by this component account for %1$s of handler request time (about %2$s per day).', 'latency-pilot' ), RuleKit::pct( (float) $m['share'] ), RuleKit::ms( (float) $m['ms_per_day'] ) ),
			'verified'  => $verified,
			'suspected' => array( __( 'Indirect attribution: the full request time also includes WordPress and other plugins loading; the handler itself may be only part of it.', 'latency-pilot' ) ),
			'next'      => array( __( 'Open the slow transaction findings for the listed handlers; the waterfall shows how much time the handler span itself takes.', 'latency-pilot' ) ),
		);
	}

	/**
	 * Query time by calling component.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function slow_queries( Dataset $data, Thresholds $t ): array {
		$fp      = DatabaseRules::fingerprints( $data );
		$by_comp = array();
		$total   = 0.0;
		foreach ( $fp['fps'] as $hash => $f ) {
			$total += $f['us'];
			foreach ( $f['components'] as $comp => $n ) {
				if ( ComponentResolver::is_extension( (string) $comp ) ) {
					// Split a shape's time by how often each component called it.
					$by_comp[ $comp ]['us']           = ( $by_comp[ $comp ]['us'] ?? 0 ) + $f['us'] * $n / max( 1, $f['requests'] );
					$by_comp[ $comp ]['fps'][ $hash ] = $f['sql'];
				}
			}
		}
		$out = array();
		foreach ( $by_comp as $comp => $c ) {
			$share = $total > 0 ? $c['us'] / $total : 0;
			if ( $c['us'] / 1000 < $t->get( 'min_ms' ) || $share < $t->get( 'share' ) ) {
				continue;
			}
			$out[] = new Observation(
				'component.slow_queries',
				'component',
				(string) $comp,
				Scoring::severity( $share / $t->get( 'share' ), RuleKit::per_day( $c['us'] / 1000, $data ) ),
				Scoring::confidence( $fp['rows'], 20, Observation::ATTR_DIRECT ),
				array(
					'share'    => round( $share, 4 ),
					'query_ms' => round( $c['us'] / 1000, 1 ),
					'queries'  => array_slice( array_values( $c['fps'] ), 0, 5 ),
					'requests' => $fp['rows'],
				),
				(float) count( $c['fps'] ),
				(int) $fp['rows'],
				$c['us'] / 1000,
				(string) $comp,
				Observation::ATTR_DIRECT,
				'',
				array(),
				true
			);
		}
		return $out;
	}

	/**
	 * Present.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_slow_queries( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: component */
			'title'     => sprintf( __( '%s accounts for much of the database time', 'latency-pilot' ), $e['subject'] ),
			/* translators: 1: share, 2: time, 3: requests */
			'what'      => sprintf( __( 'Queries called from this component take %1$s of measured query time (%2$s across %3$s sampled requests).', 'latency-pilot' ), RuleKit::pct( (float) $m['share'] ), RuleKit::ms( (float) $m['query_ms'] ), number_format_i18n( (float) $m['requests'] ) ),
			/* translators: %s: query shapes */
			'verified'  => array( sprintf( __( 'Query shapes: %s', 'latency-pilot' ), implode( ' | ', (array) $m['queries'] ) ) ),
			'suspected' => array(),
			'next'      => array( __( 'See the Slow query and N+1 findings for these shapes; check the component’s settings and updates for known performance fixes.', 'latency-pilot' ) ),
		);
	}
}
