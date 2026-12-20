<?php
/**
 * Plugin Name:       Latency Pilot
 * Description:       Application Performance Monitoring and Request Tracing. Self-hosted historical request metrics, transaction traces and external HTTP monitoring; no data leaves your site.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Latency Pilot contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       latency-pilot
 * Domain Path:       /languages
 * Network:           true
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Emergency kill switch: define( 'LATENCY_PILOT_DISABLED', true ); in wp-config.php.
if ( defined( 'LATENCY_PILOT_DISABLED' ) && LATENCY_PILOT_DISABLED ) {
	return;
}

if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	return;
}

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( 0 !== strncmp( $class_name, 'LatencyPilot\\', 13 ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, 13 ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

require_once __DIR__ . '/src/functions.php';

LatencyPilot\Plugin::boot( __FILE__, new LatencyPilot\Collector\Clock() );
