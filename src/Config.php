<?php
/**
 * Typed plugin settings.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot;

use LatencyPilot\Classification\TransactionType;

/**
 * Immutable view of the settings option with defaults and validation.
 *
 * Settings are stored in a single small option. It never contains telemetry.
 */
final class Config {

	/**
	 * Validated settings.
	 *
	 * @var array<string, mixed>
	 */
	private array $values;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $values Raw values; unknown keys are discarded.
	 */
	public function __construct( array $values = array() ) {
		$this->values = self::sanitize( $values );
	}

	/**
	 * Load from the database.
	 */
	public static function load(): self {
		$stored = function_exists( 'get_option' ) ? Storage\Options::get( Meta::OPTION_SETTINGS, array() ) : array();
		return new self( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Default settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'                  => true,
			'sample_rate'              => 1.0,
			'trace_sample_rate'        => 0.01,
			'slow_threshold_ms'        => 1000,
			'slow_http_ms'             => 1000,
			'max_traces_per_minute'    => 30,
			'max_spans'                => 300,
			'max_http_calls'           => 100,
			'max_stack_depth'          => 12,
			'max_payload_bytes'        => 262144,
			'monitored_types'          => TransactionType::all(),
			'excluded_paths'           => array(),
			'capture_stack_traces'     => true,
			'raw_retention_days'       => 7,
			'trace_retention_days'     => 3,
			'minute_retention_days'    => 2,
			'hour_retention_days'      => 90,
			'storage_quota_mb'         => 512,
			'max_names_per_type'       => 1000,
			'breaker_threshold'        => 5,
			'breaker_cooldown'         => 300,
			'allow_site_dashboards'    => false,
			'delete_data_on_uninstall' => false,
		);
	}

	/**
	 * Validate and clamp raw values.
	 *
	 * @param array<string, mixed> $raw Raw values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $raw ): array {
		$d   = self::defaults();
		$out = array();

		$bool  = static fn( string $k ): bool => array_key_exists( $k, $raw ) ? (bool) filter_var( $raw[ $k ], FILTER_VALIDATE_BOOLEAN ) : (bool) $d[ $k ];
		$float = static function ( string $k, float $min, float $max ) use ( $raw, $d ): float {
			$v = isset( $raw[ $k ] ) && is_numeric( $raw[ $k ] ) ? (float) $raw[ $k ] : (float) $d[ $k ];
			return max( $min, min( $max, $v ) );
		};
		$int   = static function ( string $k, int $min, int $max ) use ( $raw, $d ): int {
			$v = isset( $raw[ $k ] ) && is_numeric( $raw[ $k ] ) ? (int) $raw[ $k ] : (int) $d[ $k ];
			return max( $min, min( $max, $v ) );
		};

		$out['enabled']                  = $bool( 'enabled' );
		$out['sample_rate']              = $float( 'sample_rate', 0.001, 1.0 );
		$out['trace_sample_rate']        = $float( 'trace_sample_rate', 0.0, 1.0 );
		$out['slow_threshold_ms']        = $int( 'slow_threshold_ms', 50, 600000 );
		$out['slow_http_ms']             = $int( 'slow_http_ms', 10, 600000 );
		$out['max_traces_per_minute']    = $int( 'max_traces_per_minute', 0, 10000 );
		$out['max_spans']                = $int( 'max_spans', 20, 5000 );
		$out['max_http_calls']           = $int( 'max_http_calls', 1, 2000 );
		$out['max_stack_depth']          = $int( 'max_stack_depth', 0, 50 );
		$out['max_payload_bytes']        = $int( 'max_payload_bytes', 16384, 4194304 );
		$out['capture_stack_traces']     = $bool( 'capture_stack_traces' );
		$out['raw_retention_days']       = $int( 'raw_retention_days', 1, 90 );
		$out['trace_retention_days']     = min( $int( 'trace_retention_days', 1, 90 ), $out['raw_retention_days'] );
		$out['minute_retention_days']    = $int( 'minute_retention_days', 1, 14 );
		$out['hour_retention_days']      = $int( 'hour_retention_days', 7, 730 );
		$out['storage_quota_mb']         = $int( 'storage_quota_mb', 16, 1048576 );
		$out['max_names_per_type']       = $int( 'max_names_per_type', 50, 100000 );
		$out['breaker_threshold']        = $int( 'breaker_threshold', 1, 1000 );
		$out['breaker_cooldown']         = $int( 'breaker_cooldown', 10, 86400 );
		$out['allow_site_dashboards']    = $bool( 'allow_site_dashboards' );
		$out['delete_data_on_uninstall'] = $bool( 'delete_data_on_uninstall' );

		$types                  = isset( $raw['monitored_types'] ) && is_array( $raw['monitored_types'] ) ? $raw['monitored_types'] : $d['monitored_types'];
		$out['monitored_types'] = array_values( array_intersect( TransactionType::all(), array_map( 'strval', $types ) ) );

		$paths = isset( $raw['excluded_paths'] ) && is_array( $raw['excluded_paths'] ) ? $raw['excluded_paths'] : array();
		$clean = array();
		foreach ( array_slice( $paths, 0, 50 ) as $path ) {
			$path = trim( (string) $path );
			if ( '' !== $path && '/' === $path[0] && strlen( $path ) <= 200 && ! preg_match( '/[\s<>"\']/', $path ) ) {
				$clean[] = $path;
			}
		}
		$out['excluded_paths'] = array_values( array_unique( $clean ) );

		return $out;
	}

	/**
	 * Get a value.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( string $key ) {
		return $this->values[ $key ] ?? null;
	}

	/**
	 * Integer setting.
	 *
	 * @param string $key Setting key.
	 */
	public function int( string $key ): int {
		return (int) ( $this->values[ $key ] ?? 0 );
	}

	/**
	 * Float setting.
	 *
	 * @param string $key Setting key.
	 */
	public function float( string $key ): float {
		return (float) ( $this->values[ $key ] ?? 0.0 );
	}

	/**
	 * Boolean setting.
	 *
	 * @param string $key Setting key.
	 */
	public function bool( string $key ): bool {
		return (bool) ( $this->values[ $key ] ?? false );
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
	 * Persist a new set of values (merged over current).
	 *
	 * @param array<string, mixed> $changes Changed values.
	 */
	public function save( array $changes ): self {
		$next = new self( array_merge( $this->values, $changes ) );
		Storage\Options::update( Meta::OPTION_SETTINGS, $next->all() );
		return $next;
	}
}
