<?php
/**
 * Migration from the pre-release working name.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\integration;

require_once __DIR__ . '/TestCase.php';

use LatencyPilot\Meta;
use LatencyPilot\Storage\LegacyMigration;
use LatencyPilot\Storage\Options;
use LatencyPilot\Storage\State;
use LatencyPilot\Storage\Tables;

final class LegacyMigrationTest extends TestCase {

	/**
	 * Real DDL is required (SHOW TABLES does not list temporary tables), so the
	 * test framework's temporary-table rewriting is disabled and state restored by hand.
	 */
	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down(): void {
		global $wpdb;
		foreach ( Tables::all() as $t ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->base_prefix . 'apm_' . $t . '`' ); // phpcs:ignore
		}
		\LatencyPilot\Storage\Migrator::migrate();
		foreach ( Tables::all() as $t ) {
			$wpdb->query( 'DELETE FROM ' . Tables::name( $t ) ); // phpcs:ignore
		}
		Options::update( Meta::OPTION_SETTINGS, array( 'enabled' => false ) );
		State::load()->update( array( 'legacy_migrated' => LegacyMigration::VERSION ) );
		parent::tear_down();
	}

	private function legacy_option( string $key, $value ): void {
		is_multisite() ? update_site_option( $key, $value ) : update_option( $key, $value, false );
	}

	private function legacy_tables( int $rows ): void {
		global $wpdb;
		foreach ( Tables::all() as $t ) {
			$legacy = $wpdb->base_prefix . 'apm_' . $t;
			$wpdb->query( "CREATE TABLE `{$legacy}` LIKE " . Tables::name( $t ) ); // phpcs:ignore
		}
		for ( $i = 0; $i < $rows; $i++ ) {
			$wpdb->insert( $wpdb->base_prefix . 'apm_transactions', array( 'trace_id' => bin2hex( random_bytes( 16 ) ), 'started_ms' => 1, 'recorded_ms' => 1, 'type' => 'frontend', 'name' => 'GET legacy' ) ); // phpcs:ignore
		}
	}

	public function test_moves_tables_options_caps_and_cron_once(): void {
		global $wpdb;
		$this->legacy_tables( 3 );
		$this->legacy_option( 'wp_apm_settings', array( 'sample_rate' => 0.25 ) );
		$this->legacy_option( 'wp_apm_watermarks', array( 'txn' => 3, 'http' => 0 ) );
		Options::delete( Meta::OPTION_SETTINGS );
		Options::delete( Meta::OPTION_WATERMARK );
		get_role( 'administrator' )->add_cap( 'wp_apm_view' );
		get_role( 'administrator' )->remove_cap( Meta::CAP_VIEW );
		wp_schedule_event( time() + 60, 'hourly', 'wp_apm_retention' );
		State::load()->update( array( 'legacy_migrated' => 0 ) );

		$report = LegacyMigration::run();

		$this->assertSame( 'complete', $report['status'] );
		$this->assertSame( 'moved', $report['tables']['transactions'] );
		$this->assertSame( 3, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( Tables::TRANSACTIONS ) ) ); // phpcs:ignore
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->base_prefix . 'apm_transactions' ) ) );
		$this->assertSame( 0.25, (float) Options::get( Meta::OPTION_SETTINGS )['sample_rate'] );
		$this->assertFalse( is_multisite() ? get_site_option( 'wp_apm_settings' ) : get_option( 'wp_apm_settings' ), 'Legacy option removed after verified copy.' );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Meta::CAP_VIEW ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'wp_apm_view' ) );
		$this->assertFalse( wp_next_scheduled( 'wp_apm_retention' ) );
		$this->assertFalse( LegacyMigration::pending() );
		$this->assertSame( array( 'status' => 'done' ), LegacyMigration::run(), 'Idempotent.' );
	}

	public function test_conflicting_data_is_never_merged_or_dropped(): void {
		global $wpdb;
		$this->legacy_tables( 2 );
		$wpdb->insert( Tables::name( Tables::TRANSACTIONS ), array( 'trace_id' => bin2hex( random_bytes( 16 ) ), 'started_ms' => 1, 'recorded_ms' => 1, 'type' => 'frontend', 'name' => 'GET new' ) ); // phpcs:ignore
		State::load()->update( array( 'legacy_migrated' => 0 ) );

		$report = LegacyMigration::run();

		$this->assertSame( 'needs_attention', $report['status'] );
		$this->assertSame( 'conflict', $report['tables']['transactions'] );
		$this->assertSame( 2, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $wpdb->base_prefix . 'apm_transactions`' ) ); // phpcs:ignore
		$this->assertSame( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( Tables::TRANSACTIONS ) ) ); // phpcs:ignore
		$this->assertTrue( LegacyMigration::pending(), 'Stays pending until resolved.' );
	}

	public function test_fresh_install_completes_without_changes(): void {
		State::load()->update( array( 'legacy_migrated' => 0 ) );
		$report = LegacyMigration::run();
		$this->assertSame( 'complete', $report['status'] );
		$this->assertSame( array( 'absent' ), array_values( array_unique( $report['tables'] ) ) );
	}
}
