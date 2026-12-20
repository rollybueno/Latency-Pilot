<?php
/**
 * Activation and deactivation.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot;

use LatencyPilot\Storage\Migrator;
use LatencyPilot\Storage\LegacyMigration;
use LatencyPilot\Storage\Options;

/**
 * Activation creates tables, grants capabilities and schedules jobs.
 * Deactivation unschedules jobs and keeps data. Uninstall is in uninstall.php.
 */
final class Lifecycle {

	/**
	 * Activate.
	 */
	public static function activate(): void {
		// Before defaults and schema, so legacy settings and tables are adopted rather than recreated.
		LegacyMigration::run();
		if ( false === Options::get( Meta::OPTION_SETTINGS, false ) ) {
			Options::update( Meta::OPTION_SETTINGS, Config::defaults() );
		}
		Migrator::migrate();
		Capabilities::grant();
		self::ensure_schedules();
	}

	/**
	 * Deactivate.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Meta::CRON_AGGREGATE );
		wp_clear_scheduled_hook( Meta::CRON_RETENTION );
		wp_clear_scheduled_hook( Meta::CRON_INSIGHTS );
	}

	/**
	 * Make sure jobs are scheduled.
	 */
	public static function ensure_schedules(): void {
		if ( ! wp_next_scheduled( Meta::CRON_AGGREGATE ) ) {
			wp_schedule_event( time() + 60, Meta::CRON_SCHEDULE, Meta::CRON_AGGREGATE );
		}
		if ( ! wp_next_scheduled( Meta::CRON_RETENTION ) ) {
			wp_schedule_event( time() + 300, 'hourly', Meta::CRON_RETENTION );
		}
		if ( ! wp_next_scheduled( Meta::CRON_INSIGHTS ) ) {
			wp_schedule_event( time() + 600, Meta::CRON_INSIGHTS_SCHEDULE, Meta::CRON_INSIGHTS );
		}
	}
}
