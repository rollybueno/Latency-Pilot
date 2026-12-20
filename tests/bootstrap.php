<?php
/**
 * Test bootstrap: the unit suite runs without WordPress; the integration
 * suite loads the WordPress test library against a dedicated database.
 *
 * @package LatencyPilot
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

$latency_pilot_integration = in_array( 'integration', $_SERVER['argv'] ?? array(), true ) || getenv( 'LATENCY_PILOT_INTEGRATION' );

if ( ! $latency_pilot_integration ) {
	return;
}

$latency_pilot_config = getenv( 'WP_PHPUNIT__TESTS_CONFIG' );
if ( ! $latency_pilot_config || ! is_readable( $latency_pilot_config ) ) {
	fwrite( STDERR, "Set WP_PHPUNIT__TESTS_CONFIG to a wp-tests-config.php that uses a dedicated, disposable database.\n" );
	exit( 1 );
}

$latency_pilot_tests_dir = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
require_once $latency_pilot_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		// The plugin's own request collector stays off; tests build collectors explicitly.
		is_multisite() ? update_site_option( 'latency_pilot_settings', array( 'enabled' => false ) ) : update_option( 'latency_pilot_settings', array( 'enabled' => false ), true );
		require dirname( __DIR__ ) . '/latency-pilot.php';
		LatencyPilot\Lifecycle::activate();
	}
);

require $latency_pilot_tests_dir . '/includes/bootstrap.php';
