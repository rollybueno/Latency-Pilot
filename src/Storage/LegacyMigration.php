<?php
/**
 * One-time migration from the pre-release working name ("wp-apm").
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Storage;

use LatencyPilot\Meta;

/**
 * Moves data written by development builds that used the working name.
 *
 * Tables are renamed in place (RENAME TABLE moves rows; nothing is copied or
 * duplicated). Options are copied, read back and compared before the legacy
 * option is deleted. Capabilities are granted before the legacy ones are
 * removed. When both a legacy and a new table contain rows, nothing is merged
 * or dropped: the conflict is recorded and reported on the Diagnostics screen.
 *
 * Idempotent: every step checks current state first, and completion is
 * recorded in the state option so later requests skip it.
 */
final class LegacyMigration {

	public const VERSION = 1;

	private const TABLE_PREFIX = 'apm_';

	private const OPTIONS = array(
		'wp_apm_settings'   => Meta::OPTION_SETTINGS,
		'wp_apm_state'      => Meta::OPTION_STATE,
		'wp_apm_watermarks' => Meta::OPTION_WATERMARK,
	);

	private const CAPS = array(
		'wp_apm_view'   => Meta::CAP_VIEW,
		'wp_apm_manage' => Meta::CAP_MANAGE,
	);

	private const CRON_HOOKS = array( 'wp_apm_aggregate', 'wp_apm_retention' );

	private const BASENAME = 'wp-apm/wp-apm.php';

	/**
	 * Whether the migration still has to run.
	 */
	public static function pending(): bool {
		return (int) State::load()->get( 'legacy_migrated' ) < self::VERSION;
	}

	/**
	 * Run (safe to call repeatedly).
	 *
	 * @return array<string, mixed> Report.
	 */
	public static function run(): array {
		if ( ! self::pending() ) {
			return array( 'status' => 'done' );
		}
		if ( ! Lock::acquire( 'latency_pilot_legacy', 5 ) ) {
			return array( 'status' => 'locked' );
		}
		try {
			$report    = array(
				'tables'  => self::tables(),
				'options' => self::options(),
				'caps'    => self::caps(),
				'cron'    => self::cron(),
				'plugin'  => self::basename(),
			);
			$conflicts = in_array( 'conflict', $report['tables'], true ) || in_array( 'conflict', $report['options'], true ) || in_array( 'failed', $report['tables'], true );

			$report['status'] = $conflicts ? 'needs_attention' : 'complete';
			$changes          = array( 'legacy_migration' => $report );
			if ( ! $conflicts ) {
				$changes['legacy_migrated'] = self::VERSION;
			}
			State::load()->update( $changes );
			return $report;
		} finally {
			Lock::release( 'latency_pilot_legacy' );
		}
	}

	/**
	 * Rename legacy tables.
	 *
	 * @return array<string, string> table => absent|moved|conflict|failed
	 */
	private static function tables(): array {
		global $wpdb;
		$out      = array();
		$suppress = $wpdb->suppress_errors( true );
		foreach ( Tables::all() as $table ) {
			$legacy = $wpdb->base_prefix . self::TABLE_PREFIX . $table;
			$new    = Tables::name( $table );
			if ( ! self::table_exists( $legacy ) ) {
				$out[ $table ] = 'absent';
				continue;
			}
			$legacy_rows = self::rows( $legacy );
			if ( self::table_exists( $new ) ) {
				if ( self::rows( $new ) > 0 ) {
					$out[ $table ] = 'conflict';
					continue;
				}
				// The new table is empty (e.g. created by an earlier activation): replace it.
				$wpdb->query( "DROP TABLE `{$new}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Verified empty; internal name.
			}
			$wpdb->query( "RENAME TABLE `{$legacy}` TO `{$new}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Internal names.
			$out[ $table ] = ( self::table_exists( $new ) && ! self::table_exists( $legacy ) && self::rows( $new ) === $legacy_rows ) ? 'moved' : 'failed';
		}
		$wpdb->suppress_errors( $suppress );
		return $out;
	}

	/**
	 * Copy, verify, then delete legacy options.
	 *
	 * @return array<string, string> option => absent|moved|conflict|failed
	 */
	private static function options(): array {
		$out = array();
		foreach ( self::OPTIONS as $legacy => $new ) {
			// Development builds stored these with the network-option API.
			$value = is_multisite() ? get_site_option( $legacy, null ) : get_option( $legacy, null );
			if ( null === $value ) {
				$out[ $legacy ] = 'absent';
				continue;
			}
			if ( null !== Options::get( $new, null ) ) {
				$out[ $legacy ] = 'conflict';
				continue;
			}
			Options::update( $new, $value );
			wp_cache_delete( $new, 'options' );
			if ( maybe_serialize( Options::get( $new, null ) ) === maybe_serialize( $value ) ) {
				is_multisite() ? delete_site_option( $legacy ) : delete_option( $legacy );
				$out[ $legacy ] = 'moved';
			} else {
				$out[ $legacy ] = 'failed';
			}
		}
		return $out;
	}

	/**
	 * Grant new capabilities wherever legacy ones exist, then remove legacy ones.
	 *
	 * @return array<string, int> Roles updated.
	 */
	private static function caps(): array {
		$updated = 0;
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( self::CAPS as $legacy => $new ) {
				if ( $role->has_cap( $legacy ) ) {
					$role->add_cap( $new );
					$role->remove_cap( $legacy );
					++$updated;
				}
			}
		}
		return array( 'role_caps_updated' => $updated );
	}

	/**
	 * Remove legacy cron events (their callbacks no longer exist).
	 *
	 * @return array<string, int> Events removed per hook.
	 */
	private static function cron(): array {
		$out = array();
		foreach ( self::CRON_HOOKS as $hook ) {
			$removed      = wp_clear_scheduled_hook( $hook );
			$out[ $hook ] = is_int( $removed ) ? $removed : 0;
		}
		return $out;
	}

	/**
	 * Drop the legacy plugin basename from the active lists; its file no longer exists.
	 *
	 * @return array<string, bool> Where it was removed.
	 */
	private static function basename(): array {
		$out    = array(
			'site'    => false,
			'network' => false,
		);
		$active = get_option( 'active_plugins', array() );
		if ( is_array( $active ) && in_array( self::BASENAME, $active, true ) && ! is_file( WP_PLUGIN_DIR . '/' . self::BASENAME ) ) {
			update_option( 'active_plugins', array_values( array_diff( $active, array( self::BASENAME ) ) ) );
			$out['site'] = true;
		}
		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $network ) && isset( $network[ self::BASENAME ] ) && ! is_file( WP_PLUGIN_DIR . '/' . self::BASENAME ) ) {
				unset( $network[ self::BASENAME ] );
				update_site_option( 'active_sitewide_plugins', $network );
				$out['network'] = true;
			}
		}
		return $out;
	}

	/**
	 * Whether a table exists (reads live database state).
	 *
	 * @phpstan-impure
	 * @param string $name Table.
	 */
	private static function table_exists( string $name ): bool {
		global $wpdb;
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Exact row count (reads live database state).
	 *
	 * @phpstan-impure
	 * @param string $name Table.
	 */
	private static function rows( string $name ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$name}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal name.
	}
}
