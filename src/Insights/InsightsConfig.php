<?php
/**
 * Insights settings.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

use LatencyPilot\Storage\Options;

/**
 * Stored in its own non-autoloaded option: only the background job and the
 * admin screens read it, never the monitored request path.
 */
final class InsightsConfig {

	public const OPTION = 'latency_pilot_insights';

	/**
	 * Values.
	 *
	 * @var array<string, mixed>
	 */
	private array $values;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $raw Raw values.
	 */
	public function __construct( array $raw = array() ) {
		$this->values = self::sanitize( $raw );
	}

	/**
	 * Load.
	 */
	public static function load(): self {
		$raw = Options::get( self::OPTION, array() );
		return new self( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'             => true,
			'window_hours'        => 24,
			'resolve_after_hours' => 48,
			'min_samples'         => 20,
			'disabled_rules'      => array(),
			'thresholds'          => array(),
		);
	}

	/**
	 * Validate.
	 *
	 * @param array<string, mixed> $raw Raw.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $raw ): array {
		$d   = self::defaults();
		$int = static function ( string $k, int $min, int $max ) use ( $raw, $d ): int {
			$v = isset( $raw[ $k ] ) && is_numeric( $raw[ $k ] ) ? (int) $raw[ $k ] : (int) $d[ $k ];
			return max( $min, min( $max, $v ) );
		};
		$out = array(
			'enabled'             => array_key_exists( 'enabled', $raw ) ? (bool) filter_var( $raw['enabled'], FILTER_VALIDATE_BOOLEAN ) : true,
			'window_hours'        => $int( 'window_hours', 1, 168 ),
			'resolve_after_hours' => $int( 'resolve_after_hours', 1, 720 ),
			'min_samples'         => $int( 'min_samples', 3, 100000 ),
			'disabled_rules'      => array(),
			'thresholds'          => array(),
		);
		foreach ( (array) ( $raw['disabled_rules'] ?? array() ) as $id ) {
			$id = (string) $id;
			if ( preg_match( '/^[a-z_]+\.[a-z0-9_]+$/', $id ) ) {
				$out['disabled_rules'][] = $id;
			}
		}
		$out['disabled_rules'] = array_values( array_unique( array_slice( $out['disabled_rules'], 0, 200 ) ) );
		foreach ( (array) ( $raw['thresholds'] ?? array() ) as $key => $value ) {
			if ( preg_match( '/^[a-z_]+\.[a-z0-9_]+\.[a-z0-9_]+$/', (string) $key ) && is_numeric( $value ) && count( $out['thresholds'] ) < 500 ) {
				$out['thresholds'][ (string) $key ] = (float) $value; // Clamped per rule by Thresholds.
			}
		}
		return $out;
	}

	/**
	 * Value.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function get( string $key ) {
		return $this->values[ $key ] ?? null;
	}

	/**
	 * All values.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		return $this->values;
	}

	/**
	 * Whether a rule is enabled.
	 *
	 * @param string $id Rule id.
	 */
	public function rule_enabled( string $id ): bool {
		return ! in_array( $id, (array) $this->values['disabled_rules'], true );
	}

	/**
	 * Threshold resolver.
	 */
	public function thresholds(): Thresholds {
		return new Thresholds( (array) $this->values['thresholds'], (int) $this->values['min_samples'] );
	}

	/**
	 * Save merged values.
	 *
	 * @param array<string, mixed> $changes Changes.
	 */
	public function save( array $changes ): self {
		$next = new self( array_merge( $this->values, $changes ) );
		is_multisite() ? update_site_option( self::OPTION, $next->all() ) : update_option( self::OPTION, $next->all(), false );
		return $next;
	}
}
