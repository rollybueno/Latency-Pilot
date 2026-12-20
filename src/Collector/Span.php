<?php
/**
 * A timed operation within a transaction.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Collector;

/**
 * Plain data object. Durations are null while the span is open.
 */
final class Span {

	/**
	 * Constructor.
	 *
	 * @param int                  $id          1-based id within the transaction.
	 * @param int                  $parent_id   Parent span id, 0 for root.
	 * @param string               $kind        Span kind.
	 * @param string               $name        Name.
	 * @param int                  $start_us    Offset from request start.
	 * @param string               $component   Owning component.
	 * @param array<string, mixed> $meta        Metadata (redacted before persistence).
	 * @param int|null             $duration_us Duration once closed.
	 */
	public function __construct(
		public int $id,
		public int $parent_id,
		public string $kind,
		public string $name,
		public int $start_us,
		public string $component = '',
		public array $meta = array(),
		public ?int $duration_us = null
	) {
	}

	/**
	 * Close the span.
	 *
	 * @param int $now_us Current offset.
	 */
	public function close( int $now_us ): void {
		if ( null === $this->duration_us ) {
			$this->duration_us = max( 0, $now_us - $this->start_us );
		}
	}

	/**
	 * Whether closed.
	 */
	public function is_closed(): bool {
		return null !== $this->duration_us;
	}
}
