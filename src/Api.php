<?php
/**
 * Public developer API.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot;

use LatencyPilot\Classification\TransactionClassifier;
use LatencyPilot\Collector\Collector;

/**
 * Every method is a no-op when monitoring is disabled, excluded or aborted,
 * and none of them throws.
 */
final class Api {

	/**
	 * Active collector.
	 *
	 * @var Collector|null
	 */
	private static ?Collector $collector = null;

	/**
	 * Set by the bootstrap.
	 *
	 * @param Collector|null $collector Collector.
	 */
	public static function set_collector( ?Collector $collector ): void {
		self::$collector = $collector;
	}

	/**
	 * Active collector, if any.
	 */
	public static function collector(): ?Collector {
		return self::$collector && self::$collector->active() ? self::$collector : null;
	}

	/**
	 * Start a custom span. Returns a handle for end_span(), 0 when not recording.
	 *
	 * @param string               $name Name (do not include IDs or user data).
	 * @param array<string, mixed> $meta Scalar metadata (redacted, bounded).
	 */
	public static function start_span( string $name, array $meta = array() ): int {
		$c = self::collector();
		if ( ! $c ) {
			return 0;
		}
		try {
			$name = $c->redactor()->string( $name, 150 );
			$file = '';
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Two frames, no arguments.
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 3 ) as $frame ) {
				if ( isset( $frame['file'] ) && ! str_starts_with( (string) $frame['file'], dirname( __DIR__ ) ) ) {
					$file = (string) $frame['file'];
					break;
				}
			}
			return $c->transaction()->start_span( 'custom', $name, $c->resolver()->resolve( $file ), $c->redactor()->user_meta( $meta ) );
		} catch ( \Throwable $e ) {
			$c->abort( $e );
			return 0;
		}
	}

	/**
	 * End a custom span.
	 *
	 * @param int                  $span Handle from start_span().
	 * @param array<string, mixed> $meta Additional metadata.
	 */
	public static function end_span( int $span, array $meta = array() ): void {
		$c = self::collector();
		if ( ! $c || 0 === $span ) {
			return;
		}
		try {
			$c->transaction()->end_span( $span, $c->redactor()->user_meta( $meta ) );
		} catch ( \Throwable $e ) {
			$c->abort( $e );
		}
	}

	/**
	 * Measure a callable as a custom span and return its result.
	 * Exceptions thrown by the callable propagate unchanged.
	 *
	 * @param string               $name Name.
	 * @param callable             $work Work.
	 * @param array<string, mixed> $meta Metadata.
	 * @return mixed
	 */
	public static function measure( string $name, callable $work, array $meta = array() ) {
		$span = self::start_span( $name, $meta );
		try {
			return $work();
		} finally {
			self::end_span( $span );
		}
	}

	/**
	 * Override the transaction name (business transaction). Keep it low-cardinality.
	 *
	 * @param string $name Name.
	 */
	public static function set_transaction_name( string $name ): void {
		$c = self::collector();
		if ( ! $c ) {
			return;
		}
		$name = trim( (string) preg_replace( '/[^\p{L}\p{N} _\-.:\/→()]/u', '', $name ) );
		if ( '' !== $name ) {
			$c->transaction()->signals->custom_name = TransactionClassifier::truncate( $c->redactor()->string( $name, 150 ) );
		}
	}

	/**
	 * Add a metadata value to the transaction summary.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Scalar value.
	 */
	public static function add_transaction_meta( string $key, $value ): void {
		$c = self::collector();
		if ( ! $c ) {
			return;
		}
		$txn                 = $c->transaction();
		$custom              = isset( $txn->meta['custom'] ) && is_array( $txn->meta['custom'] ) ? $txn->meta['custom'] : array();
		$custom              = array_merge( $custom, $c->redactor()->user_meta( array( $key => $value ) ) );
		$txn->meta['custom'] = array_slice( $custom, 0, 20, true );
	}

	/**
	 * Do not record the current request.
	 */
	public static function ignore_transaction(): void {
		$c = self::collector();
		if ( $c ) {
			$c->transaction()->ignored = true;
		}
	}

	/**
	 * Keep a detailed trace for this request regardless of sampling
	 * (still subject to storage quota).
	 */
	public static function force_trace(): void {
		$c = self::collector();
		if ( $c ) {
			$c->transaction()->force_trace = true;
		}
	}
}
