<?php
/**
 * Environment and coverage diagnostics.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Diagnostics;

use LatencyPilot\Aggregation\Aggregator;
use LatencyPilot\Config;
use LatencyPilot\Meta;
use LatencyPilot\Storage\Retention;
use LatencyPilot\Storage\Schema;
use LatencyPilot\Storage\State;

/**
 * Reports what Latency Pilot can and cannot see on this site. Contains no
 * credentials, paths outside the site, or personal data.
 */
final class Environment {

	/**
	 * Report.
	 *
	 * @param Config $config Settings.
	 * @return array<string, mixed>
	 */
	public static function report( Config $config ): array {
		global $wpdb, $wp_version;
		$state = State::load();

		$dropins = array();
		foreach ( array( 'db.php', 'object-cache.php', 'advanced-cache.php', 'sunrise.php', 'fatal-error-handler.php' ) as $file ) {
			$path = WP_CONTENT_DIR . '/' . $file;
			if ( is_file( $path ) ) {
				$header           = get_file_data( $path, array( 'name' => 'Plugin Name' ) );
				$dropins[ $file ] = '' !== $header['name'] ? $header['name'] : __( 'Present (no header)', 'latency-pilot' );
			}
		}

		$extensions = array();
		foreach ( array(
			'xhprof'          => 'XHProf',
			'tideways_xhprof' => 'Tideways XHProf',
			'opentelemetry'   => 'OpenTelemetry',
			'xdebug'          => 'Xdebug',
			'apcu'            => 'APCu',
			'redis'           => 'PhpRedis',
		) as $ext => $label ) {
			$extensions[] = array(
				'id'     => $ext,
				'label'  => $label,
				'loaded' => extension_loaded( $ext ),
				'used'   => false,
				'note'   => 'xdebug' === $ext && extension_loaded( 'xdebug' ) ? __( 'Xdebug adds significant overhead; it should not be loaded in production.', 'latency-pilot' ) : '',
			);
		}

		$savequeries = defined( 'SAVEQUERIES' ) && SAVEQUERIES;
		$coverage    = array(
			array(
				'signal' => __( 'Requests served by a page cache or CDN', 'latency-pilot' ),
				'status' => 'not_covered',
				'note'   => isset( $dropins['advanced-cache.php'] ) ? __( 'A page cache drop-in is installed. Cached responses never reach Latency Pilot and are not counted.', 'latency-pilot' ) : __( 'Responses served before WordPress runs are not counted.', 'latency-pilot' ),
			),
			array(
				'signal' => __( 'Outbound HTTP via the WordPress HTTP API', 'latency-pilot' ),
				'status' => 'native',
				'note'   => __( 'Direct cURL, Guzzle or SDK clients are not covered.', 'latency-pilot' ),
			),
			array(
				'signal' => __( 'Database query count', 'latency-pilot' ),
				'status' => 'native',
				'note'   => '',
			),
			array(
				'signal' => __( 'Database query time', 'latency-pilot' ),
				'status' => $savequeries ? 'conditional_on' : 'conditional_off',
				'note'   => $savequeries ? __( 'SAVEQUERIES is enabled on this site; query time is read from $wpdb->queries. This has a measurable cost on every request.', 'latency-pilot' ) : __( 'SAVEQUERIES is off (recommended for production). Query time is not measured; query counts are.', 'latency-pilot' ),
			),
			array(
				'signal' => __( 'Time spent before Latency Pilot loads', 'latency-pilot' ),
				'status' => 'native',
				'note'   => __( 'Measured as one "bootstrap" span from REQUEST_TIME_FLOAT. It includes plugins that load before Latency Pilot.', 'latency-pilot' ),
			),
			array(
				'signal' => __( 'Function-level profiling', 'latency-pilot' ),
				'status' => 'not_covered',
				'note'   => __( 'Planned as optional providers (XHProf, OpenTelemetry). Lifecycle spans measure phases, not functions.', 'latency-pilot' ),
			),
		);

		$cron_next = wp_next_scheduled( Meta::CRON_AGGREGATE );

		return array(
			'plugin'     => array(
				'version'       => Meta::VERSION,
				'schema'        => (int) $state->get( 'db_version' ),
				'schema_latest' => Schema::latest(),
				'kill_switch'   => defined( Meta::KILL_SWITCH ) && constant( Meta::KILL_SWITCH ),
				'enabled'       => $config->bool( 'enabled' ),
			),
			'runtime'    => array(
				'php'             => PHP_VERSION,
				'sapi'            => PHP_SAPI,
				'wordpress'       => (string) $wp_version,
				'mysql'           => (string) $wpdb->db_server_info(),
				'multisite'       => is_multisite(),
				'memory_limit'    => (string) ini_get( 'memory_limit' ),
				'opcache'         => function_exists( 'opcache_get_status' ) && is_array( @opcache_get_status( false ) ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Restricted API may warn.
				'object_cache'    => wp_using_ext_object_cache(),
				'savequeries'     => $savequeries,
				'wp_debug'        => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'disable_wp_cron' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			),
			'dropins'    => $dropins,
			'extensions' => $extensions,
			'coverage'   => $coverage,
			'health'     => array(
				'breaker_open'       => $state->breaker_open( time() ),
				'breaker_open_until' => (int) $state->get( 'breaker_open_until' ),
				'breaker_last_error' => (string) $state->get( 'breaker_last_error' ),
				'storage_status'     => (string) $state->get( 'storage_status' ),
				'storage_bytes'      => (int) $state->get( 'storage_bytes' ),
				'storage_quota'      => $config->int( 'storage_quota_mb' ) * 1048576,
				'last_aggregate_ms'  => (int) $state->get( 'last_aggregate_ms' ),
				'last_retention_ms'  => (int) $state->get( 'last_retention_ms' ),
				'next_cron'          => $cron_next ? (int) $cron_next : null,
				'watermarks'         => Aggregator::watermarks(),
				'legacy_migration'   => $state->get( 'legacy_migration' ),
			),
			'tables'     => $state->schema_ready() ? Retention::table_sizes() : array(),
		);
	}
}
