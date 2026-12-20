<?php
/**
 * Performance Insights analysis job.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

use LatencyPilot\Aggregation\Aggregator;
use LatencyPilot\Config;
use LatencyPilot\Privacy\Redactor;
use LatencyPilot\Storage\Lock;
use LatencyPilot\Storage\State;
use LatencyPilot\Storage\Tables;

/**
 * Runs only from WP-Cron, WP-CLI or an administrator's explicit request,
 * never on monitored front-end requests. One run at a time (named lock),
 * bounded by a time budget and a memory ceiling; rules that do not fit are
 * skipped and run next time.
 */
final class Engine {

	public const LOCK = 'latency_pilot_insights';

	/** Rules emit at most this many observations per run. */
	private const MAX_PER_RULE = 50;

	/** Example-trace lookups per run. */
	private const MAX_TRACE_LOOKUPS = 100;

	/**
	 * Constructor.
	 *
	 * @param Config         $config   Settings.
	 * @param InsightsConfig $insights Insights settings.
	 * @param RuleRegistry   $rules    Rules.
	 * @param FindingStore   $store    Store.
	 */
	public function __construct( private Config $config, private InsightsConfig $insights, private RuleRegistry $rules, private FindingStore $store ) {
	}

	/**
	 * Default wiring.
	 */
	public static function create(): self {
		return new self( Config::load(), InsightsConfig::load(), new RuleRegistry(), new FindingStore() );
	}

	/**
	 * Run one analysis pass.
	 *
	 * @param int      $budget_ms Time budget.
	 * @param int|null $now       Now (testing).
	 * @return array<string, mixed> Report.
	 */
	public function run( int $budget_ms = 20000, ?int $now = null ): array {
		global $wpdb;
		if ( ! $this->insights->get( 'enabled' ) ) {
			return array( 'status' => 'disabled' );
		}
		if ( ! State::load()->schema_ready() ) {
			return array( 'status' => 'schema_pending' );
		}
		if ( ! Lock::acquire( self::LOCK, 0 ) ) {
			return array( 'status' => 'locked' );
		}
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage(); // Report the analysis peak, not the host process's.
		}
		$mem_base = memory_get_usage();
		$started  = microtime( true );
		$deadline = $started + $budget_ms / 1000;
		$queries  = (int) $wpdb->num_queries;
		$mem_cap  = self::memory_cap();
		$report   = array(
			'status'   => 'complete',
			'rules'    => 0,
			'skipped'  => array(),
			'errors'   => array(),
			'observed' => 0,
			'blogs'    => 0,
		);
		try {
			// Bring rollups up to date first (bounded share of the budget).
			try {
				( new Aggregator( $this->config ) )->run( (int) min( 5000, $budget_ms / 4 ) );
			} catch ( \Throwable $e ) {
				$report['errors']['aggregate'] = self::message( $e );
			}

			$now              = $now ?? time();
			$hours            = (int) $this->insights->get( 'window_hours' );
			$window           = TelemetryDataset::window_for( $hours, $now );
			$now_ms           = $now * 1000;
			$thresh           = $this->insights->thresholds();
			$enabled          = array_filter( $this->rules->all(), fn( Rule $r ): bool => $this->insights->rule_enabled( $r->id ) );
			$savequeries_rows = 0;

			foreach ( self::blogs( $window->from ) as $blog_id ) {
				++$report['blogs'];
				$data      = new TelemetryDataset( $this->config, $window, $blog_id );
				$observed  = array();
				$evaluated = array();
				foreach ( $enabled as $rule ) {
					if ( microtime( true ) > $deadline || memory_get_usage() > $mem_cap ) {
						$report['skipped'][] = $rule->id;
						$report['status']    = 'partial';
						continue;
					}
					try {
						$found = $rule->evaluate( $data, $thresh );
						usort( $found, static fn( Observation $a, Observation $b ): int => array( $b->severity, $b->impact_ms ) <=> array( $a->severity, $a->impact_ms ) );
						$observed    = array_merge( $observed, array_slice( $found, 0, self::MAX_PER_RULE ) );
						$evaluated[] = $rule->id;
						++$report['rules'];
					} catch ( \Throwable $e ) {
						$report['errors'][ $rule->id ] = self::message( $e );
					}
				}
				$savequeries_rows    = max( $savequeries_rows, Rules\DatabaseRules::fingerprints( $data )['rows'] );
				$observed            = $this->attach_traces( $data, $observed, $deadline );
				$sync                = $this->store->sync(
					$blog_id,
					$observed,
					$evaluated,
					$now_ms,
					(int) $this->insights->get( 'resolve_after_hours' ) * 3600000,
					10 * 60000,
					array( $window->from, $window->to )
				);
				$report['observed'] += $sync['observed'];
				foreach ( array( 'created', 'reopened', 'activated', 'auto_resolved' ) as $k ) {
					$report[ $k ] = ( $report[ $k ] ?? 0 ) + $sync[ $k ];
				}
			}
			$report['window']   = array( $window->from, $window->to );
			$report['coverage'] = array( 'query_details' => $savequeries_rows > 0 );
		} finally {
			Lock::release( self::LOCK );
			$report['duration_ms']  = (int) round( ( microtime( true ) - $started ) * 1000 );
			$report['queries']      = (int) $wpdb->num_queries - $queries;
			$report['peak_memory']  = memory_get_peak_usage();
			$report['memory_added'] = max( 0, memory_get_peak_usage() - $mem_base );
			$report['finished_ms']  = (int) floor( microtime( true ) * 1000 );
			try {
				State::load()->update( array( 'insights_last' => $report ) );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return $report;
	}

	/**
	 * Attach example traces to kept observations that have none (bounded:
	 * one indexed lookup per subject, at most MAX_TRACE_LOOKUPS per run).
	 *
	 * @param Dataset           $data     Data.
	 * @param Observation[]     $observed Observations.
	 * @param float             $deadline Deadline.
	 * @return list<Observation>
	 */
	private function attach_traces( Dataset $data, array $observed, float $deadline ): array {
		$cache   = array();
		$lookups = 0;
		foreach ( $observed as $i => $o ) {
			if ( $o->traces || ! in_array( $o->subject_type, array( 'transaction', 'http_endpoint', 'http_host' ), true ) ) {
				continue;
			}
			$key = $o->subject_type . '|' . $o->subject;
			if ( ! isset( $cache[ $key ] ) ) {
				if ( $lookups >= self::MAX_TRACE_LOOKUPS || microtime( true ) > $deadline ) {
					continue;
				}
				++$lookups;
				$cache[ $key ] = $data->traces_for( $o->subject_type, $o->subject, 5 );
			}
			$observed[ $i ] = $o->with_traces( $cache[ $key ] );
		}
		return $observed;
	}

	/**
	 * Blogs with rollups in the window (bounded).
	 *
	 * @param int $from Window start (s).
	 * @return int[]
	 */
	private static function blogs( int $from ): array {
		global $wpdb;
		$t   = Tables::name( Tables::METRICS );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT blog_id FROM {$t} WHERE bucket_size = 3600 AND dim = 'all' AND bucket_start >= %d LIMIT 100", $from ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Stop evaluating rules above 80 % of the memory limit.
	 */
	private static function memory_cap(): int {
		$limit = function_exists( 'wp_convert_hr_to_bytes' ) ? (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : -1;
		return $limit > 0 ? (int) ( $limit * 0.8 ) : PHP_INT_MAX;
	}

	/**
	 * Redacted error summary.
	 *
	 * @param \Throwable $e Error.
	 */
	private static function message( \Throwable $e ): string {
		return ( new Redactor( array( ABSPATH ) ) )->string( get_class( $e ) . ': ' . $e->getMessage(), 300 );
	}
}
