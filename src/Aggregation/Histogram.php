<?php
/**
 * Mergeable log-scale latency histogram.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Aggregation;

/**
 * Bins are powers of 1.1 in microseconds. Percentiles report the upper bound
 * of the bin that contains the quantile, capped at the observed maximum, so
 * an estimate never understates latency and overstates it by at most 10 %. Histograms add
 * bin-wise, which makes percentiles over arbitrary time ranges correct
 * (unlike averaging per-bucket percentiles).
 */
final class Histogram {

	public const BASE = 1.1;

	/**
	 * Bin index for a duration.
	 *
	 * @param int $us Microseconds.
	 */
	public static function bin( int $us ): int {
		if ( $us <= 1 ) {
			return 0;
		}
		return (int) floor( log( $us ) / log( self::BASE ) );
	}

	/**
	 * Upper bound of a bin, µs.
	 *
	 * @param int $bin Bin.
	 */
	public static function value( int $bin ): float {
		return 0 === $bin ? 1.0 : self::BASE ** ( $bin + 1 );
	}

	/**
	 * Add a weighted observation.
	 *
	 * @param array<int, float> $bins   Bins.
	 * @param int               $us     Duration.
	 * @param float             $weight Weight.
	 */
	public static function add( array &$bins, int $us, float $weight = 1.0 ): void {
		$b          = self::bin( $us );
		$bins[ $b ] = ( $bins[ $b ] ?? 0.0 ) + $weight;
	}

	/**
	 * Merge two histograms.
	 *
	 * @param array<int, float> $a Histogram.
	 * @param array<int, float> $b Histogram.
	 * @return array<int, float>
	 */
	public static function merge( array $a, array $b ): array {
		foreach ( $b as $bin => $w ) {
			$a[ $bin ] = ( $a[ $bin ] ?? 0.0 ) + $w;
		}
		return $a;
	}

	/**
	 * Percentile in µs, or null for an empty histogram.
	 *
	 * @param array<int, float> $bins Bins.
	 * @param float             $q    Quantile in (0, 1].
	 * @param int|null          $max  Observed maximum (caps the estimate).
	 */
	public static function percentile( array $bins, float $q, ?int $max = null ): ?float {
		$total = array_sum( $bins );
		if ( $total <= 0 ) {
			return null;
		}
		ksort( $bins );
		$target = $q * $total;
		$cum    = 0.0;
		foreach ( $bins as $bin => $w ) {
			$cum += $w;
			if ( $cum >= $target - 1e-9 ) {
				$v = self::value( (int) $bin );
				return null !== $max && $max > 0 ? min( $v, (float) $max ) : $v;
			}
		}
		$v = self::value( (int) array_key_last( $bins ) );
		return null !== $max && $max > 0 ? min( $v, (float) $max ) : $v;
	}

	/**
	 * Serialize (compact JSON object).
	 *
	 * @param array<int, float> $bins Bins.
	 */
	public static function encode( array $bins ): string {
		ksort( $bins );
		$out = array();
		foreach ( $bins as $bin => $w ) {
			$out[ (string) $bin ] = round( $w, 4 );
		}
		return (string) json_encode( (object) $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}

	/**
	 * Deserialize.
	 *
	 * @param string|null $json JSON.
	 * @return array<int, float>
	 */
	public static function decode( ?string $json ): array {
		if ( null === $json || '' === $json ) {
			return array();
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $bin => $w ) {
			$out[ (int) $bin ] = (float) $w;
		}
		return $out;
	}
}
