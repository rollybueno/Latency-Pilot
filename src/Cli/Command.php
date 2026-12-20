<?php
/**
 * WP-CLI commands.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Cli;

use LatencyPilot\Aggregation\Aggregator;
use LatencyPilot\Config;
use LatencyPilot\Deployment\Deployments;
use LatencyPilot\Diagnostics\Environment;
use LatencyPilot\Storage\Migrator;
use LatencyPilot\Storage\Retention;
use LatencyPilot\Storage\State;
use LatencyPilot\Storage\Tables;

/**
 * Manage Latency Pilot performance monitoring.
 *
 * Commands under `wp latency-pilot` are excluded from monitoring.
 */
final class Command {

	/**
	 * Show collection status and health.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]          $args  Positional.
	 * @param array<string, string> $assoc Associative.
	 */
	public function status( array $args, array $assoc ): void {
		$report = Environment::report( Config::load() );
		if ( 'json' === ( $assoc['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT ) );
			return;
		}
		$h    = $report['health'];
		$rows = array(
			array(
				'key'   => 'version',
				'value' => $report['plugin']['version'],
			),
			array(
				'key'   => 'schema',
				'value' => $report['plugin']['schema'] . ' / ' . $report['plugin']['schema_latest'],
			),
			array(
				'key'   => 'enabled',
				'value' => $report['plugin']['enabled'] ? 'yes' : 'no',
			),
			array(
				'key'   => 'kill switch',
				'value' => $report['plugin']['kill_switch'] ? 'ON' : 'off',
			),
			array(
				'key'   => 'breaker',
				'value' => $h['breaker_open'] ? 'OPEN until ' . gmdate( 'c', $h['breaker_open_until'] ) : 'closed',
			),
			array(
				'key'   => 'storage',
				'value' => $h['storage_status'] . ' (' . size_format( $h['storage_bytes'] ) . ' of ' . size_format( $h['storage_quota'] ) . ')',
			),
			array(
				'key'   => 'last aggregation',
				'value' => $h['last_aggregate_ms'] ? gmdate( 'c', intdiv( $h['last_aggregate_ms'], 1000 ) ) : 'never',
			),
			array(
				'key'   => 'last retention',
				'value' => $h['last_retention_ms'] ? gmdate( 'c', intdiv( $h['last_retention_ms'], 1000 ) ) : 'never',
			),
		);
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Roll raw data up into metrics. Run every minute from system cron for reliable aggregation.
	 *
	 * ## OPTIONS
	 *
	 * [--budget=<seconds>]
	 * : Maximum run time.
	 * ---
	 * default: 50
	 * ---
	 *
	 * @param string[]          $args  Positional.
	 * @param array<string, string> $assoc Associative.
	 */
	public function aggregate( array $args, array $assoc ): void {
		$result = ( new Aggregator( Config::load() ) )->run( max( 1, (int) ( $assoc['budget'] ?? 50 ) ) * 1000 );
		if ( $result['skipped'] ) {
			\WP_CLI::warning( 'Another aggregation run holds the lock; skipped.' );
			return;
		}
		\WP_CLI::success( sprintf( 'Aggregated %d transactions and %d HTTP calls in %d chunk(s).', $result['transactions'], $result['http_calls'], $result['chunks'] ) );
	}

	/**
	 * Apply retention and quota policy.
	 *
	 * @param string[]          $args  Positional.
	 * @param array<string, string> $assoc Associative.
	 */
	public function prune( array $args, array $assoc ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI signature.
		$result = ( new Retention( Config::load() ) )->run( 120000 );
		foreach ( $result as $key => $value ) {
			\WP_CLI::line( sprintf( '%-16s %s', $key, (string) $value ) );
		}
		\WP_CLI::success( 'Retention applied.' );
	}

	/**
	 * Apply pending database migrations.
	 *
	 * @param string[]          $args  Positional.
	 * @param array<string, string> $assoc Associative.
	 */
	public function migrate( array $args, array $assoc ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI signature.
		$version = Migrator::migrate();
		\WP_CLI::success( sprintf( 'Schema version %d.', $version ) );
	}

	/**
	 * Record a deployment marker.
	 *
	 * ## OPTIONS
	 *
	 * --label=<label>
	 * : Human-readable label, e.g. "Release 2.3.0".
	 *
	 * [--version=<version>]
	 * : Version string.
	 *
	 * [--commit=<hash>]
	 * : Git commit hash.
	 *
	 * [--source=<source>]
	 * : cli or pipeline.
	 * ---
	 * default: cli
	 * options:
	 *   - cli
	 *   - pipeline
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp latency-pilot deploy --label="Release 2.3.0" --commit=$(git rev-parse HEAD) --source=pipeline
	 *
	 * @param string[]          $args  Positional.
	 * @param array<string, string> $assoc Associative.
	 */
	public function deploy( array $args, array $assoc ): void {
		$id = Deployments::record(
			array(
				'source'      => $assoc['source'] ?? 'cli',
				'label'       => $assoc['label'] ?? '',
				'version_to'  => $assoc['version'] ?? '',
				'commit_hash' => $assoc['commit'] ?? '',
			)
		);
		\WP_CLI::success( sprintf( 'Recorded deployment marker #%d.', $id ) );
	}

	/**
	 * Delete all collected telemetry (keeps settings).
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip confirmation.
	 *
	 * @param string[]          $args  Positional.
	 * @param array<string, string> $assoc Associative.
	 */
	public function purge( array $args, array $assoc ): void {
		global $wpdb;
		\WP_CLI::confirm( 'Delete all Latency Pilot telemetry? This cannot be undone.', $assoc );
		foreach ( Tables::all() as $table ) {
			$name = Tables::name( $table );
			$wpdb->query( "TRUNCATE TABLE `{$name}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		\LatencyPilot\Storage\Options::delete( \LatencyPilot\Meta::OPTION_WATERMARK );
		State::load()->update( array( 'last_aggregate_ms' => 0 ) );
		\WP_CLI::success( 'Telemetry deleted.' );
	}

	/**
	 * Run Performance Insights analysis or list findings.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : run or list.
	 * ---
	 * options:
	 *   - run
	 *   - list
	 * ---
	 *
	 * [--status=<status>]
	 * : For list: open, new, active, resolved, dismissed or all.
	 * ---
	 * default: open
	 * ---
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp latency-pilot insights run
	 *     wp latency-pilot insights list --status=all --format=json
	 *
	 * @param string[]              $args  Positional.
	 * @param array<string, string> $assoc Associative.
	 */
	public function insights( array $args, array $assoc ): void {
		if ( 'run' === ( $args[0] ?? '' ) ) {
			$report = \LatencyPilot\Insights\Engine::create()->run( 50000 );
			if ( 'json' === ( $assoc['format'] ?? 'table' ) ) {
				\WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT ) );
				return;
			}
			\WP_CLI::success(
				sprintf(
					'Insights %s: %d rules, %d observations, %d new, %d reopened, %d auto-resolved in %d ms (%d queries, peak %s).',
					$report['status'],
					(int) ( $report['rules'] ?? 0 ),
					(int) ( $report['observed'] ?? 0 ),
					(int) ( $report['created'] ?? 0 ),
					(int) ( $report['reopened'] ?? 0 ),
					(int) ( $report['auto_resolved'] ?? 0 ),
					(int) ( $report['duration_ms'] ?? 0 ),
					(int) ( $report['queries'] ?? 0 ),
					size_format( (int) ( $report['peak_memory'] ?? 0 ) )
				)
			);
			return;
		}
		$presenter = new \LatencyPilot\Insights\Presenter( new \LatencyPilot\Insights\RuleRegistry() );
		$result    = ( new \LatencyPilot\Insights\FindingStore() )->query( array( 'status' => $assoc['status'] ?? 'open' ), null, 1, 100 );
		$items     = array_map(
			static function ( array $row ) use ( $presenter ): array {
				$p = $presenter->present( $row );
				return array(
					'id'         => $p['id'],
					'severity'   => $p['severity'],
					'confidence' => $p['confidence'],
					'status'     => $p['status'],
					'title'      => $p['title'],
					'impact_ms'  => $p['impact_ms'],
				);
			},
			$result['items']
		);
		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $items, array( 'id', 'severity', 'confidence', 'status', 'title', 'impact_ms' ) );
	}
}
