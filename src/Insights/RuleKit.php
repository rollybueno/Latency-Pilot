<?php
/**
 * Small helpers shared by rule definitions.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

/**
 * Formatting and subject helpers. Kept deliberately tiny.
 */
final class RuleKit {

	/**
	 * Daily rate of a window total.
	 *
	 * @param float     $value Window total.
	 * @param Dataset   $data  Dataset.
	 */
	public static function per_day( float $value, Dataset $data ): float {
		$hours = max( 1, $data->window()->seconds() / 3600 );
		return $value * 24 / $hours;
	}

	/**
	 * Whether a sampled value is an extrapolation.
	 *
	 * @param Dataset $data Dataset.
	 */
	public static function estimated( Dataset $data ): bool {
		return $data->sample_rate() < 1.0;
	}

	/**
	 * Split "type|name".
	 *
	 * @param string $key Key.
	 * @return array{0: string, 1: string}
	 */
	public static function txn( string $key ): array {
		$parts = explode( '|', $key, 2 );
		return array( $parts[0], $parts[1] ?? '' );
	}

	/**
	 * Human label for a transaction type.
	 *
	 * @param string $type Type.
	 */
	public static function type_label( string $type ): string {
		$labels = array(
			'frontend'   => __( 'Frontend request', 'latency-pilot' ),
			'admin'      => __( 'Admin screen', 'latency-pilot' ),
			'ajax'       => __( 'AJAX action', 'latency-pilot' ),
			'rest'       => __( 'REST endpoint', 'latency-pilot' ),
			'cron'       => __( 'WP-Cron run', 'latency-pilot' ),
			'admin_post' => __( 'Admin-post action', 'latency-pilot' ),
			'cli'        => __( 'WP-CLI command', 'latency-pilot' ),
			'login'      => __( 'Login request', 'latency-pilot' ),
			'xmlrpc'     => __( 'XML-RPC call', 'latency-pilot' ),
		);
		return $labels[ $type ] ?? $type;
	}

	/**
	 * Format milliseconds.
	 *
	 * @param float $ms Milliseconds.
	 */
	public static function ms( float $ms ): string {
		if ( $ms >= 60000 ) {
			/* translators: %s: minutes */
			return sprintf( __( '%s min', 'latency-pilot' ), number_format_i18n( $ms / 60000, 1 ) );
		}
		if ( $ms >= 1000 ) {
			/* translators: %s: seconds */
			return sprintf( __( '%s s', 'latency-pilot' ), number_format_i18n( $ms / 1000, 2 ) );
		}
		/* translators: %s: milliseconds */
		return sprintf( __( '%s ms', 'latency-pilot' ), number_format_i18n( $ms, $ms < 10 ? 1 : 0 ) );
	}

	/**
	 * Format a ratio as a percentage.
	 *
	 * @param float $ratio Ratio.
	 */
	public static function pct( float $ratio ): string {
		return number_format_i18n( $ratio * 100, $ratio < 0.1 ? 1 : 0 ) . '%';
	}

	/**
	 * Format bytes.
	 *
	 * @param float $bytes Bytes.
	 */
	public static function bytes( float $bytes ): string {
		return (string) size_format( (int) $bytes, 1 );
	}

	/**
	 * Evidence value with a default.
	 *
	 * @param array<string, mixed> $e   Evidence.
	 * @param string               $key Key.
	 * @return mixed
	 */
	public static function e( array $e, string $key ) {
		return $e['metrics'][ $key ] ?? ( $e[ $key ] ?? null );
	}

	/**
	 * Standard sampling caveat.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return string[]
	 */
	public static function caveats( array $e ): array {
		$out = array();
		if ( ! empty( $e['estimated'] ) ) {
			$out[] = __( 'Counts and cumulative times are estimates extrapolated from the representative sample, not complete traffic statistics.', 'latency-pilot' );
		}
		return $out;
	}
}
