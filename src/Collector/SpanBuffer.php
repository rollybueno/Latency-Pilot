<?php
/**
 * Bounded span storage with a parent stack.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Collector;

/**
 * Keeps at most $max_spans spans. Further spans are counted, not stored.
 *
 * Open spans form a stack. Ending a span that is not on top first closes the
 * spans above it (flagged `auto_closed`) so the tree stays well-formed when a
 * callback exits early.
 */
final class SpanBuffer {

	/**
	 * Spans by id.
	 *
	 * @var array<int, Span>
	 */
	private array $spans = array();

	/**
	 * Open span ids, bottom → top.
	 *
	 * @var list<int>
	 */
	private array $stack = array();

	/**
	 * Next id.
	 *
	 * @var int
	 */
	private int $next_id = 1;

	/**
	 * Spans not stored because of the limit.
	 *
	 * @var int
	 */
	private int $dropped = 0;

	/**
	 * Constructor.
	 *
	 * @param int $max_spans Maximum stored spans.
	 */
	public function __construct( private int $max_spans ) {
	}

	/**
	 * Open a span as a child of the current top (or an explicit parent).
	 *
	 * @param string               $kind      Kind.
	 * @param string               $name      Name.
	 * @param int                  $now_us    Start offset.
	 * @param string               $component Component.
	 * @param array<string, mixed> $meta      Metadata.
	 * @param int|null             $parent_id Explicit parent.
	 * @return int Span id, or 0 when dropped.
	 */
	public function start( string $kind, string $name, int $now_us, string $component = '', array $meta = array(), ?int $parent_id = null ): int {
		if ( count( $this->spans ) >= $this->max_spans ) {
			++$this->dropped;
			return 0;
		}
		$id                 = $this->next_id++;
		$parent             = $parent_id ?? $this->current();
		$this->spans[ $id ] = new Span( $id, $parent, $kind, $name, $now_us, $component, $meta );
		$this->stack[]      = $id;
		return $id;
	}

	/**
	 * Record an already finished span without touching the stack.
	 *
	 * @param string               $kind        Kind.
	 * @param string               $name        Name.
	 * @param int                  $start_us    Start offset.
	 * @param int                  $duration_us Duration.
	 * @param int                  $parent_id   Parent.
	 * @param string               $component   Component.
	 * @param array<string, mixed> $meta        Metadata.
	 */
	public function add_closed( string $kind, string $name, int $start_us, int $duration_us, int $parent_id, string $component = '', array $meta = array() ): int {
		if ( count( $this->spans ) >= $this->max_spans ) {
			++$this->dropped;
			return 0;
		}
		$id                 = $this->next_id++;
		$this->spans[ $id ] = new Span( $id, $parent_id, $kind, $name, $start_us, $component, $meta, max( 0, $duration_us ) );
		return $id;
	}

	/**
	 * Close a span (and any spans opened after it that are still open).
	 *
	 * @param int                  $id     Span id.
	 * @param int                  $now_us End offset.
	 * @param array<string, mixed> $meta   Extra metadata.
	 */
	public function end( int $id, int $now_us, array $meta = array() ): void {
		if ( 0 === $id || ! isset( $this->spans[ $id ] ) || ! in_array( $id, $this->stack, true ) ) {
			return;
		}
		while ( $this->stack ) {
			$top = array_pop( $this->stack );
			$this->spans[ $top ]->close( $now_us );
			if ( $top === $id ) {
				if ( $meta ) {
					$this->spans[ $top ]->meta = array_merge( $this->spans[ $top ]->meta, $meta );
				}
				return;
			}
			$this->spans[ $top ]->meta['auto_closed'] = true;
		}
	}

	/**
	 * Close everything still open.
	 *
	 * @param int $now_us End offset.
	 */
	public function close_all( int $now_us ): void {
		while ( $this->stack ) {
			$top = array_pop( $this->stack );
			$this->spans[ $top ]->close( $now_us );
			if ( 1 !== $top && 'phase' !== $this->spans[ $top ]->kind ) {
				$this->spans[ $top ]->meta['auto_closed'] = true;
			}
		}
	}

	/**
	 * Id of the innermost open span, 0 if none.
	 */
	public function current(): int {
		return $this->stack ? $this->stack[ count( $this->stack ) - 1 ] : 0;
	}

	/**
	 * Whether a span is still open.
	 *
	 * @param int $id Span id.
	 */
	public function is_open( int $id ): bool {
		return in_array( $id, $this->stack, true );
	}

	/**
	 * Get a span.
	 *
	 * @param int $id Span id.
	 */
	public function get( int $id ): ?Span {
		return $this->spans[ $id ] ?? null;
	}

	/**
	 * All spans ordered by id.
	 *
	 * @return array<int, Span>
	 */
	public function all(): array {
		return $this->spans;
	}

	/**
	 * Remove spans (payload limiting). Children are re-parented to the root.
	 *
	 * @param int[] $ids Ids to remove.
	 */
	public function remove( array $ids ): void {
		foreach ( $ids as $id ) {
			if ( 1 !== $id && isset( $this->spans[ $id ] ) ) {
				unset( $this->spans[ $id ] );
				++$this->dropped;
			}
		}
		foreach ( $this->spans as $span ) {
			if ( 0 !== $span->parent_id && ! isset( $this->spans[ $span->parent_id ] ) ) {
				$span->parent_id = 1;
			}
		}
	}

	/**
	 * Number of spans not stored.
	 */
	public function dropped(): int {
		return $this->dropped;
	}
}
