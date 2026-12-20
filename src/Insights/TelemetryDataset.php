<?php
/**
 * Dataset backed by Latency Pilot's existing tables.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- Blog-scope placeholder lists are built dynamically; values go through prepare().

namespace LatencyPilot\Insights;

use LatencyPilot\Config;
use LatencyPilot\Query\MetricsQuery;
use LatencyPilot\Query\TimeRange;
use LatencyPilot\Storage\Tables;

/**
 * Reads hourly rollups and bounded, index-backed samples of raw rows. Results
 * are memoized for the duration of one analysis run.
 */
final class TelemetryDataset implements Dataset {

	/**
	 * Memo.
	 *
	 * @var array<string, mixed>
	 */
	private array $memo = array();

	/**
	 * Constructor.
	 *
	 * @param Config    $config  Settings.
	 * @param TimeRange $window  Analysis window.
	 * @param int       $blog_id Blog analysed.
	 */
	public function __construct( private Config $config, private TimeRange $window, private int $blog_id ) {
	}

	/**
	 * Window ending now, aligned to the hour boundary of rollups.
	 *
	 * @param int      $hours Window length.
	 * @param int|null $now   Now (testing).
	 */
	public static function window_for( int $hours, ?int $now = null ): TimeRange {
		$now = $now ?? time();
		$end = ( intdiv( $now, 3600 ) + 1 ) * 3600;
		return new TimeRange( $end - $hours * 3600, $end );
	}

	/**
	 * Window.
	 */
	public function window(): TimeRange {
		return $this->window;
	}

	/**
	 * Previous window.
	 */
	public function previous(): TimeRange {
		return $this->window->previous();
	}

	/**
	 * Sample rate.
	 */
	public function sample_rate(): float {
		return $this->config->float( 'sample_rate' );
	}

	/**
	 * Rollups per key.
	 *
	 * @param string $dim      Dimension.
	 * @param bool   $previous Previous window.
	 */
	public function groups( string $dim, bool $previous = false ): array {
		$k = "groups:{$dim}:" . (int) $previous;
		if ( ! isset( $this->memo[ $k ] ) ) {
			$q                = new MetricsQuery( $this->config, array( $this->blog_id ) );
			$this->memo[ $k ] = $q->by_key( $previous ? $this->previous() : $this->window, $dim );
		}
		return $this->memo[ $k ];
	}

	/**
	 * Recent sampled calls.
	 *
	 * @param int $limit Limit.
	 */
	public function recent_http_calls( int $limit ): array {
		global $wpdb;
		$k = "http:{$limit}";
		if ( ! isset( $this->memo[ $k ] ) ) {
			$t                = Tables::name( Tables::HTTP_CALLS );
			$rows             = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT trace_id, txn_type, txn_name, host, endpoint, method, status, error_class, duration_us, blocking, component, caller, weight FROM {$t} WHERE started_ms >= %d AND started_ms < %d AND blog_id = %d AND in_sample = 1 ORDER BY started_ms DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$this->window->from * 1000,
					$this->window->to * 1000,
					$this->blog_id,
					max( 1, min( 20000, $limit ) )
				),
				ARRAY_A
			);
			$this->memo[ $k ] = is_array( $rows ) ? $rows : array();
		}
		return $this->memo[ $k ];
	}

	/**
	 * Recent summaries.
	 *
	 * @param string $type   Type.
	 * @param int    $limit  Limit.
	 * @param bool   $traced Traced only.
	 * @param bool   $meta   Load meta.
	 */
	public function recent_transactions( string $type, int $limit, bool $traced = false, bool $meta = true ): array {
		global $wpdb;
		$k = "txn:{$type}:{$limit}:" . (int) $traced . ':' . (int) $meta;
		if ( isset( $this->memo[ $k ] ) ) {
			return $this->memo[ $k ];
		}
		$t    = Tables::name( Tables::TRANSACTIONS );
		$sql  = 'started_ms >= %d AND started_ms < %d AND blog_id = %d';
		$args = array( $this->window->from * 1000, $this->window->to * 1000, $this->blog_id );
		if ( $traced ) {
			$sql = 'has_trace = 1 AND ' . $sql;
		}
		if ( 'cron' === $type ) {
			// Uses the (type, name, started_ms) index.
			$sql = "type = 'cron' AND name = 'wp-cron.php' AND " . $sql;
		} elseif ( '' !== $type ) {
			$sql   .= ' AND type = %s';
			$args[] = $type;
		}
		$args[] = max( 1, min( 20000, $limit ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT trace_id, type, name, method, status, duration_us, memory_peak, db_queries, db_time_us, http_count, http_time_us, is_error, error_class, component, in_sample, weight, has_trace' . ( $meta ? ', meta' : '' ) . " FROM {$t} WHERE {$sql} ORDER BY started_ms DESC LIMIT %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows   = is_array( $rows ) ? $rows : array();
		foreach ( $rows as &$row ) {
			$decoded     = $meta && is_string( $row['meta'] ?? null ) ? json_decode( $row['meta'], true ) : null;
			$row['meta'] = is_array( $decoded ) ? $decoded : array();
		}
		unset( $row );
		$this->memo[ $k ] = $rows;
		return $rows;
	}

	/**
	 * Spans of recent traces.
	 *
	 * @param int $limit Traces.
	 */
	public function traced_spans( int $limit ): array {
		global $wpdb;
		$k = "spans:{$limit}";
		if ( isset( $this->memo[ $k ] ) ) {
			return $this->memo[ $k ];
		}
		$ids = array_values( array_filter( array_column( $this->recent_transactions( '', $limit, true, false ), 'trace_id' ) ) );
		$out = array();
		if ( $ids ) {
			$t    = Tables::name( Tables::SPANS );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT trace_id, span_id AS id, parent_id, kind, start_us, duration_us, component FROM {$t} WHERE trace_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ') LIMIT 100000', $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $rows as $r ) {
				$out[ (string) $r['trace_id'] ][] = array(
					'id'          => (int) $r['id'],
					'parent_id'   => (int) $r['parent_id'],
					'kind'        => (string) $r['kind'],
					'start_us'    => (int) $r['start_us'],
					'duration_us' => (int) $r['duration_us'],
					'component'   => (string) $r['component'],
				);
			}
		}
		$this->memo[ $k ] = $out;
		return $out;
	}

	/**
	 * Traces for a subject.
	 *
	 * @param string $subject_type Type.
	 * @param string $subject      Subject.
	 * @param int    $limit        Limit.
	 */
	public function traces_for( string $subject_type, string $subject, int $limit = 5 ): array {
		global $wpdb;
		// Retained traces are few: load them once per run, then match in memory.
		$traced = $this->recent_transactions( '', 2000, true, false );
		$hits   = array();
		if ( 'transaction' === $subject_type ) {
			[ $type, $name ] = array_pad( explode( '|', $subject, 2 ), 2, '' );
			foreach ( $traced as $row ) {
				if ( $row['type'] === $type && $row['name'] === $name ) {
					$hits[ (string) $row['trace_id'] ] = (int) $row['duration_us'];
				}
			}
		} elseif ( 'http_endpoint' === $subject_type || 'http_host' === $subject_type ) {
			if ( ! isset( $this->memo['traced_http'] ) ) {
				$ids  = array_values( array_filter( array_column( $traced, 'trace_id' ) ) );
				$rows = array();
				foreach ( array_chunk( $ids, 500 ) as $batch ) {
					$h    = Tables::name( Tables::HTTP_CALLS );
					$rows = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare( "SELECT trace_id, host, method, endpoint, duration_us FROM {$h} WHERE trace_id IN (" . implode( ',', array_fill( 0, count( $batch ), '%s' ) ) . ') LIMIT 20000', $batch ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				}
				$this->memo['traced_http'] = $rows;
			}
			$parts = explode( '|', $subject, 2 );
			foreach ( (array) $this->memo['traced_http'] as $c ) {
				if ( $c['host'] !== $parts[0] || ( isset( $parts[1] ) && $c['method'] . ' ' . $c['endpoint'] !== $parts[1] ) ) {
					continue;
				}
				$id          = (string) $c['trace_id'];
				$hits[ $id ] = max( $hits[ $id ] ?? 0, (int) $c['duration_us'] );
			}
		}
		arsort( $hits );
		return array_slice( array_map( 'strval', array_keys( $hits ) ), 0, $limit );
	}

	/**
	 * Autoloaded options for the analysed blog.
	 */
	public function autoload(): ?array {
		global $wpdb;
		if ( isset( $this->memo['autoload'] ) ) {
			return $this->memo['autoload'];
		}
		$table = $wpdb->get_blog_prefix( $this->blog_id ) . 'options';
		$in    = "autoload IN ('yes','on','auto-on','auto')";
		$row   = $wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM `{$table}` WHERE {$in}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $row ) ) {
			return null;
		}
		$top = array();
		foreach ( (array) $wpdb->get_results( "SELECT option_name, LENGTH(option_value) AS bytes FROM `{$table}` WHERE {$in} ORDER BY bytes DESC LIMIT 10", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$top[ substr( (string) $r['option_name'], 0, 191 ) ] = (int) $r['bytes'];
		}
		$this->memo['autoload'] = array(
			'bytes' => (int) $row['bytes'],
			'count' => (int) $row['n'],
			'top'   => $top,
		);
		return $this->memo['autoload'];
	}

	/**
	 * Memoize derived data.
	 *
	 * @param string   $key     Key.
	 * @param callable $compute Producer.
	 * @return mixed
	 */
	public function memo( string $key, callable $compute ) {
		$k = 'derived:' . $key;
		if ( ! array_key_exists( $k, $this->memo ) ) {
			$this->memo[ $k ] = $compute();
		}
		return $this->memo[ $k ];
	}

	/**
	 * Front-end memory limit.
	 */
	public function memory_limit(): int {
		$limit = defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : (string) ini_get( 'memory_limit' );
		$bytes = function_exists( 'wp_convert_hr_to_bytes' ) ? (int) wp_convert_hr_to_bytes( $limit ) : 0;
		return $bytes > 0 ? $bytes : 0;
	}
}
