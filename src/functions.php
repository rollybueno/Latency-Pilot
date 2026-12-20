<?php
/**
 * Procedural wrappers for the public developer API.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

use LatencyPilot\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'latency_pilot_start_span' ) ) {
	/**
	 * Start a custom span.
	 *
	 * @param string               $name Name.
	 * @param array<string, mixed> $meta Scalar metadata.
	 * @return int Span handle (0 when not recording).
	 */
	function latency_pilot_start_span( string $name, array $meta = array() ): int {
		return Api::start_span( $name, $meta );
	}

	/**
	 * End a custom span.
	 *
	 * @param int                  $span Handle.
	 * @param array<string, mixed> $meta Metadata.
	 */
	function latency_pilot_end_span( int $span, array $meta = array() ): void {
		Api::end_span( $span, $meta );
	}

	/**
	 * Measure a callable.
	 *
	 * @param string               $name Name.
	 * @param callable             $work Work.
	 * @param array<string, mixed> $meta Metadata.
	 * @return mixed
	 */
	function latency_pilot_measure( string $name, callable $work, array $meta = array() ) {
		return Api::measure( $name, $work, $meta );
	}

	/**
	 * Set the transaction name.
	 *
	 * @param string $name Name.
	 */
	function latency_pilot_set_transaction_name( string $name ): void {
		Api::set_transaction_name( $name );
	}

	/**
	 * Add transaction metadata.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	function latency_pilot_add_transaction_meta( string $key, $value ): void {
		Api::add_transaction_meta( $key, $value );
	}

	/**
	 * Do not record the current request.
	 */
	function latency_pilot_ignore_transaction(): void {
		Api::ignore_transaction();
	}

	/**
	 * Keep a detailed trace for the current request.
	 */
	function latency_pilot_force_trace(): void {
		Api::force_trace();
	}
}
