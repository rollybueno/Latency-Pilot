<?php
/**
 * Uninstall: removes data only when the administrator opted in.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( 0 === strncmp( $class_name, 'LatencyPilot\\', 13 ) ) {
			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, 13 ) ) . '.php';
			if ( is_readable( $file ) ) {
				require $file;
			}
		}
	}
);

$latency_pilot_config = LatencyPilot\Config::load();

wp_clear_scheduled_hook( LatencyPilot\Meta::CRON_AGGREGATE );
wp_clear_scheduled_hook( LatencyPilot\Meta::CRON_RETENTION );
wp_clear_scheduled_hook( LatencyPilot\Meta::CRON_INSIGHTS );

if ( $latency_pilot_config->bool( 'delete_data_on_uninstall' ) ) {
	LatencyPilot\Storage\Migrator::drop_all();
	LatencyPilot\Storage\Options::delete( LatencyPilot\Meta::OPTION_SETTINGS );
	LatencyPilot\Storage\Options::delete( LatencyPilot\Meta::OPTION_STATE );
	LatencyPilot\Storage\Options::delete( LatencyPilot\Meta::OPTION_WATERMARK );
	LatencyPilot\Storage\Options::delete( LatencyPilot\Insights\InsightsConfig::OPTION );
	LatencyPilot\Capabilities::revoke();
}
