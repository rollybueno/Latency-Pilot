<?php
/**
 * In-memory state of the monitored request.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Collector;

use LatencyPilot\Classification\RequestContext;
use LatencyPilot\Classification\Signals;

/**
 * Holds spans, HTTP calls and signals for one request.
 */
final class Transaction {

	public const ROOT_SPAN = 1;

	/**
	 * Random 32-hex trace id.
	 *
	 * @var string
	 */
	public readonly string $trace_id;

	/**
	 * Spans.
	 *
	 * @var SpanBuffer
	 */
	public readonly SpanBuffer $spans;

	/**
	 * Classification signals.
	 *
	 * @var Signals
	 */
	public readonly Signals $signals;

	/**
	 * Outbound HTTP calls.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $http_calls = array();

	/**
	 * HTTP calls not stored because of the limit.
	 *
	 * @var int
	 */
	public int $http_dropped = 0;

	/**
	 * Small bounded metadata stored with the summary row.
	 *
	 * @var array<string, mixed>
	 */
	public array $meta = array();

	/**
	 * Component owning the request handler (AJAX/REST/admin-post callback).
	 *
	 * @var string
	 */
	public string $component = '';

	/**
	 * Selected for the representative sample.
	 *
	 * @var bool
	 */
	public bool $in_sample;

	/**
	 * Trace retention forced through the API.
	 *
	 * @var bool
	 */
	public bool $force_trace = false;

	/**
	 * Recording cancelled through the API or exclusion.
	 *
	 * @var bool
	 */
	public bool $ignored = false;

	/**
	 * Currently open lifecycle phase span.
	 *
	 * @var int
	 */
	private int $phase_span = 0;

	/**
	 * Constructor.
	 *
	 * @param Clock          $clock     Clock.
	 * @param RequestContext $request   Request snapshot.
	 * @param int            $max_spans Span limit.
	 * @param bool           $in_sample Representative sample decision.
	 * @param string|null    $trace_id  Trace id (testing).
	 */
	public function __construct(
		public readonly Clock $clock,
		public readonly RequestContext $request,
		int $max_spans,
		bool $in_sample,
		?string $trace_id = null
	) {
		$this->trace_id  = $trace_id ?? bin2hex( random_bytes( 16 ) );
		$this->spans     = new SpanBuffer( $max_spans );
		$this->signals   = new Signals();
		$this->in_sample = $in_sample;

		$this->spans->start( 'request', 'request', 0, '', array(), 0 );
		$load = $clock->load_offset_us();
		if ( $load > 0 ) {
			$this->spans->add_closed( 'phase', 'bootstrap (before Latency Pilot)', 0, $load, self::ROOT_SPAN );
		}
	}

	/**
	 * Transition to a new lifecycle phase.
	 *
	 * @param string $name Phase name.
	 */
	public function phase( string $name ): void {
		$now = $this->clock->now_us();
		if ( 0 !== $this->phase_span ) {
			$this->spans->end( $this->phase_span, $now );
		}
		$this->phase_span = $this->spans->start( 'phase', $name, $now, '', array(), self::ROOT_SPAN );
	}

	/**
	 * Open a span under the innermost open span.
	 *
	 * @param string               $kind      Kind.
	 * @param string               $name      Name.
	 * @param string               $component Component.
	 * @param array<string, mixed> $meta      Metadata.
	 */
	public function start_span( string $kind, string $name, string $component = '', array $meta = array() ): int {
		return $this->spans->start( $kind, $name, $this->clock->now_us(), $component, $meta );
	}

	/**
	 * Close a span.
	 *
	 * @param int                  $id   Span id.
	 * @param array<string, mixed> $meta Metadata to merge.
	 */
	public function end_span( int $id, array $meta = array() ): void {
		$this->spans->end( $id, $this->clock->now_us(), $meta );
	}

	/**
	 * Close all spans; returns total duration in µs.
	 */
	public function close(): int {
		$now = $this->clock->now_us();
		$this->spans->close_all( $now );
		return $now;
	}
}
