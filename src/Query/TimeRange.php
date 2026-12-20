<?php
/**
 * Query time range and resolution.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Query;

use LatencyPilot\Config;

/**
 * Half-open range [from, to) in Unix seconds.
 */
final class TimeRange {

	public const PRESETS = array(
		'1h'  => 3600,
		'6h'  => 21600,
		'24h' => 86400,
		'7d'  => 604800,
		'30d' => 2592000,
		'90d' => 7776000,
	);

	private const INTERVALS = array( 60, 300, 900, 1800, 3600, 10800, 21600, 43200, 86400 );

	/**
	 * Constructor.
	 *
	 * @param int $from Start (inclusive).
	 * @param int $to   End (exclusive).
	 */
	public function __construct( public readonly int $from, public readonly int $to ) {
	}

	/**
	 * From request parameters.
	 *
	 * @param string   $preset Preset key.
	 * @param int|null $from   Explicit start.
	 * @param int|null $to     Explicit end.
	 * @param int|null $now    Now (testing).
	 */
	public static function create( string $preset, ?int $from = null, ?int $to = null, ?int $now = null ): self {
		$now = $now ?? time();
		if ( null !== $from && null !== $to && $from < $to ) {
			$to   = min( $to, $now + 60 );
			$from = max( $from, $to - 400 * 86400 );
			return new self( $from, $to );
		}
		$len = self::PRESETS[ $preset ] ?? self::PRESETS['24h'];
		$end = ( intdiv( $now, 60 ) + 1 ) * 60;
		return new self( $end - $len, $end );
	}

	/**
	 * Length in seconds.
	 */
	public function seconds(): int {
		return $this->to - $this->from;
	}

	/**
	 * The immediately preceding range of equal length.
	 */
	public function previous(): self {
		return new self( $this->from - $this->seconds(), $this->from );
	}

	/**
	 * Rollup bucket size to read.
	 *
	 * @param Config   $config Settings.
	 * @param int|null $now    Now.
	 */
	public function bucket_size( Config $config, ?int $now = null ): int {
		$now           = $now ?? time();
		$minute_cutoff = $now - $config->int( 'minute_retention_days' ) * 86400;
		return ( $this->seconds() <= 2 * 86400 && $this->from >= $minute_cutoff ) ? 60 : 3600;
	}

	/**
	 * Chart interval (~120 points, never finer than the bucket size).
	 *
	 * @param int $bucket_size Bucket size.
	 */
	public function interval( int $bucket_size ): int {
		$target = (int) ceil( $this->seconds() / 120 );
		foreach ( self::INTERVALS as $i ) {
			if ( $i >= $target && $i >= $bucket_size ) {
				return $i;
			}
		}
		return 86400;
	}
}
