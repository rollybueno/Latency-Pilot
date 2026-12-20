<?php
/**
 * Request-relative monotonic clock.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Collector;

/**
 * Converts monotonic hrtime readings to microsecond offsets from the request
 * start (`REQUEST_TIME_FLOAT`).
 *
 * The offset of "now" at construction is measured with the wall clock once;
 * all later readings use hrtime so they are immune to wall-clock adjustments.
 */
final class Clock {

	/**
	 * Wall-clock request start, seconds.
	 *
	 * @var float
	 */
	private float $request_start;

	/**
	 * Offset of the construction instant from the request start, µs.
	 *
	 * @var int
	 */
	private int $base_offset_us;

	/**
	 * Hrtime at construction, ns.
	 *
	 * @var int
	 */
	private int $base_hr;

	/**
	 * Constructor.
	 *
	 * @param float|null $request_start Request start (defaults to REQUEST_TIME_FLOAT).
	 * @param float|null $now           Current wall time (testing).
	 */
	public function __construct( ?float $request_start = null, ?float $now = null ) {
		$now                  = $now ?? microtime( true );
		$start                = $request_start ?? (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? $now ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Cast to float; set by the SAPI.
		$start                = ( $start > $now || $start < $now - 86400 ) ? $now : $start;
		$this->request_start  = $start;
		$this->base_offset_us = (int) round( ( $now - $start ) * 1e6 );
		$this->base_hr        = hrtime( true );
	}

	/**
	 * Microseconds since the request started.
	 */
	public function now_us(): int {
		return $this->base_offset_us + intdiv( hrtime( true ) - $this->base_hr, 1000 );
	}

	/**
	 * Request start as Unix milliseconds.
	 */
	public function start_ms(): int {
		return (int) floor( $this->request_start * 1000 );
	}

	/**
	 * Offset of the clock's construction (Latency Pilot load), µs.
	 */
	public function load_offset_us(): int {
		return $this->base_offset_us;
	}
}
