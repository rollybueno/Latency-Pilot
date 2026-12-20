<?php
/**
 * Machine-maintained runtime state (schema version, breaker, storage status).
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Storage;

use LatencyPilot\Meta;

/**
 * Small autoloaded option read once per request. Written only on state
 * changes (failures, quota transitions, migrations) — never per request.
 */
final class State {

	public const STORAGE_OK            = 'ok';
	public const STORAGE_TRACES_PAUSED = 'traces_paused';
	public const STORAGE_PAUSED        = 'paused';

	/**
	 * Values.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $data Stored data.
	 */
	public function __construct( array $data = array() ) {
		$this->data = array_merge(
			array(
				'db_version'         => 0,
				'breaker_failures'   => 0,
				'breaker_open_until' => 0,
				'breaker_last_error' => '',
				'storage_status'     => self::STORAGE_OK,
				'storage_bytes'      => 0,
				'last_aggregate_ms'  => 0,
				'last_retention_ms'  => 0,
			),
			$data
		);
	}

	/**
	 * Load from the database.
	 */
	public static function load(): self {
		$stored = Options::get( Meta::OPTION_STATE, array() );
		return new self( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Get a value.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function get( string $key ) {
		return $this->data[ $key ] ?? null;
	}

	/**
	 * All values.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		return $this->data;
	}

	/**
	 * Merge and persist.
	 *
	 * @param array<string, mixed> $changes Changes.
	 */
	public function update( array $changes ): void {
		$fresh      = self::load()->all();
		$this->data = array_merge( $this->data, $fresh, $changes );
		Options::update( Meta::OPTION_STATE, $this->data );
	}

	/**
	 * Whether the schema matches the code.
	 */
	public function schema_ready(): bool {
		return Schema::latest() === (int) $this->data['db_version'];
	}

	/**
	 * Whether the circuit breaker is open.
	 *
	 * @param int $now Unix seconds.
	 */
	public function breaker_open( int $now ): bool {
		return (int) $this->data['breaker_open_until'] > $now;
	}

	/**
	 * Whether new requests may be collected.
	 *
	 * @param int $now Unix seconds.
	 */
	public function collecting_allowed( int $now ): bool {
		return $this->schema_ready() && ! $this->breaker_open( $now ) && self::STORAGE_PAUSED !== $this->data['storage_status'];
	}

	/**
	 * Whether detailed traces may be stored.
	 */
	public function traces_allowed(): bool {
		return self::STORAGE_OK === $this->data['storage_status'];
	}

	/**
	 * Record a persistence failure; opens the breaker after $threshold.
	 *
	 * @param string $message   Redacted error message.
	 * @param int    $threshold Consecutive failures before opening.
	 * @param int    $cooldown  Seconds the breaker stays open.
	 * @param int    $now       Unix seconds.
	 */
	public function record_failure( string $message, int $threshold, int $cooldown, int $now ): void {
		$failures = (int) $this->data['breaker_failures'] + 1;
		$changes  = array(
			'breaker_failures'   => $failures,
			'breaker_last_error' => substr( $message, 0, 300 ),
		);
		if ( $failures >= $threshold ) {
			$changes['breaker_open_until'] = $now + $cooldown;
			$changes['breaker_failures']   = 0;
		}
		$this->update( $changes );
	}

	/**
	 * Reset the failure counter after a success (writes only if non-zero).
	 */
	public function record_success(): void {
		if ( (int) $this->data['breaker_failures'] > 0 ) {
			$this->update( array( 'breaker_failures' => 0 ) );
		}
	}
}
