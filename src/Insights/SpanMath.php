<?php
/**
 * Exclusive (self) time from span trees.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

/**
 * Attributes time without double counting: a span's exclusive time is its
 * duration minus the union of its children's intervals (clipped to the
 * parent), so nested and overlapping spans are counted once.
 */
final class SpanMath {

	/**
	 * Exclusive time of a span.
	 *
	 * @param array{start_us: int, duration_us: int}       $span     Span.
	 * @param list<array{start_us: int, duration_us: int}> $children Direct children.
	 */
	public static function exclusive( array $span, array $children ): int {
		$start = (int) $span['start_us'];
		$end   = $start + (int) $span['duration_us'];
		$iv    = array();
		foreach ( $children as $c ) {
			$a = max( $start, (int) $c['start_us'] );
			$b = min( $end, (int) $c['start_us'] + (int) $c['duration_us'] );
			if ( $b > $a ) {
				$iv[] = array( $a, $b );
			}
		}
		usort( $iv, static fn( array $x, array $y ): int => $x[0] <=> $y[0] );
		$covered = 0;
		$cur_a   = null;
		$cur_b   = null;
		foreach ( $iv as [ $a, $b ] ) {
			if ( null === $cur_b || $a > $cur_b ) {
				$covered += null === $cur_b ? 0 : $cur_b - $cur_a;
				$cur_a    = $a;
				$cur_b    = $b;
			} else {
				$cur_b = max( $cur_b, $b );
			}
		}
		$covered += null === $cur_b ? 0 : $cur_b - $cur_a;
		return max( 0, (int) $span['duration_us'] - $covered );
	}

	/**
	 * Exclusive time per component over one trace. Spans without a known
	 * component (phases, the root) are not attributed.
	 *
	 * @param list<array{id: int, parent_id: int, start_us: int, duration_us: int, component: string, kind: string}> $spans Spans.
	 * @return array<string, int> component => µs
	 */
	public static function by_component( array $spans ): array {
		$children = array();
		foreach ( $spans as $s ) {
			$children[ (int) $s['parent_id'] ][] = $s;
		}
		$out = array();
		foreach ( $spans as $s ) {
			$component = (string) $s['component'];
			if ( '' === $component || in_array( $component, array( 'core', 'other', 'unknown', 'multiple', 'latency-pilot' ), true ) || in_array( $s['kind'], array( 'request', 'phase' ), true ) ) {
				continue;
			}
			$out[ $component ] = ( $out[ $component ] ?? 0 ) + self::exclusive( $s, $children[ (int) $s['id'] ] ?? array() );
		}
		return $out;
	}
}
