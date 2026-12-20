<?php
/**
 * Applies pending schema migrations.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Storage;

/**
 * Runs migrations in order under a MySQL named lock.
 */
final class Migrator {

	/**
	 * Apply pending migrations. Returns the resulting version.
	 *
	 * @throws \RuntimeException When a migration does not produce its tables.
	 */
	public static function migrate(): int {
		global $wpdb;
		$state   = State::load();
		$current = (int) $state->get( 'db_version' );
		$latest  = Schema::latest();
		if ( $current >= $latest ) {
			return $current;
		}

		$lock = Lock::acquire( 'latency_pilot_migrate', 5 );
		if ( ! $lock ) {
			return $current;
		}
		try {
			$state   = State::load();
			$current = (int) $state->get( 'db_version' );
			foreach ( Schema::migrations() as $version => $migration ) {
				if ( $version <= $current ) {
					continue;
				}
				$suppress = $wpdb->suppress_errors( true );
				call_user_func( $migration );
				$wpdb->suppress_errors( $suppress );
				foreach ( Schema::tables( $version ) as $table ) {
					$name = Tables::name( $table );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema check.
					if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) !== $name ) {
						throw new \RuntimeException( 'Migration ' . $version . ' left table missing: ' . $table ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal values.
					}
				}
				$state->update( array( 'db_version' => $version ) );
				$current = $version;
			}
		} finally {
			Lock::release( 'latency_pilot_migrate' );
		}
		return $current;
	}

	/**
	 * Drop all tables (uninstall / purge).
	 */
	public static function drop_all(): void {
		global $wpdb;
		foreach ( Tables::all() as $table ) {
			$name = Tables::name( $table );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared , WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall only (opt-in); table name is internal.
			$wpdb->query( "DROP TABLE IF EXISTS `{$name}`" );
		}
	}
}
