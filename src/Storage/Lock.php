<?php
/**
 * MySQL named locks.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Storage;

/**
 * GET_LOCK/RELEASE_LOCK wrapper. Named locks are released automatically if
 * the connection dies, so a crashed job cannot leave a stale lock.
 */
final class Lock {

	/**
	 * Acquire.
	 *
	 * @param string $name    Lock name.
	 * @param int    $timeout Seconds to wait.
	 */
	public static function acquire( string $name, int $timeout = 0 ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::key( $name ), $timeout ) );
	}

	/**
	 * Release.
	 *
	 * @param string $name Lock name.
	 */
	public static function release( string $name ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::key( $name ) ) );
	}

	/**
	 * Lock key scoped to the database and table prefix.
	 *
	 * @param string $name Lock name.
	 */
	private static function key( string $name ): string {
		global $wpdb;
		return substr( $name . ':' . md5( DB_NAME . $wpdb->base_prefix ), 0, 64 );
	}
}
