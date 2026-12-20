<?php
/**
 * Read model over raw (short-retention) tables.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- Placeholder lists (IN, blog scope) are built dynamically; every value is passed to prepare().

namespace LatencyPilot\Query;

use LatencyPilot\Storage\Tables;

/**
 * Traces, trace detail and outbound-call breakdowns. All queries are
 * restricted by time range (indexed) and LIMIT.
 */
final class RawQuery {

	private const TRACE_COLUMNS = 'trace_id, blog_id, started_ms, type, name, method, status, duration_us, memory_peak, db_queries, db_time_us, http_count, http_time_us, is_error, error_class, logged_in, component, in_sample, trace_reason, has_trace';

	/**
	 * Constructor.
	 *
	 * @param int[]|null $blog_ids Restrict to blogs.
	 */
	public function __construct( private ?array $blog_ids ) {
	}

	/**
	 * Paginated traces.
	 *
	 * @param TimeRange            $range    Range.
	 * @param array<string, mixed> $filters  type, name, reason.
	 * @param string               $orderby  started|duration.
	 * @param int                  $page     Page.
	 * @param int                  $per_page Page size.
	 * @return array{total: int, items: list<array<string, mixed>>}
	 */
	public function traces( TimeRange $range, array $filters, string $orderby, int $page, int $per_page ): array {
		global $wpdb;
		$t              = Tables::name( Tables::TRANSACTIONS );
		$sql            = 'has_trace = 1 AND started_ms >= %d AND started_ms < %d';
		$args           = array( $range->from * 1000, $range->to * 1000 );
		[ $sql, $args ] = $this->blog_clause( $sql, $args );
		foreach ( array( 'type', 'name' ) as $col ) {
			if ( ! empty( $filters[ $col ] ) ) {
				$sql   .= " AND {$col} = %s";
				$args[] = (string) $filters[ $col ];
			}
		}
		if ( ! empty( $filters['reason'] ) ) {
			$sql   .= ' AND trace_reason = %s';
			$args[] = (string) $filters['reason'];
		}
		$order    = 'duration' === $orderby ? 'duration_us DESC' : 'started_ms DESC';
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$sql}", $args ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::TRACE_COLUMNS . " FROM {$t} WHERE {$sql} ORDER BY {$order} LIMIT %d OFFSET %d", array_merge( $args, array( $per_page, $offset ) ) ), ARRAY_A );
		return array(
			'total' => $total,
			'items' => array_map( array( self::class, 'shape_transaction' ), (array) $rows ),
		);
	}

	/**
	 * One trace with spans and HTTP calls.
	 *
	 * @param string $trace_id Trace id.
	 * @return array<string, mixed>|null
	 */
	public function trace( string $trace_id ): ?array {
		global $wpdb;
		$t              = Tables::name( Tables::TRANSACTIONS );
		$sql            = 'trace_id = %s';
		[ $sql, $args ] = $this->blog_clause( $sql, array( $trace_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::TRACE_COLUMNS . ", meta FROM {$t} WHERE {$sql}", $args ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$txn         = self::shape_transaction( $row );
		$txn['meta'] = self::decode( $row['meta'] ?? null );

		$s = Tables::name( Tables::SPANS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$spans = (array) $wpdb->get_results( $wpdb->prepare( "SELECT span_id, parent_id, kind, name, start_us, duration_us, component, meta FROM {$s} WHERE trace_id = %s ORDER BY span_id ASC LIMIT 5000", $trace_id ), ARRAY_A );

		$h = Tables::name( Tables::HTTP_CALLS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$calls = (array) $wpdb->get_results( $wpdb->prepare( "SELECT started_ms, host, endpoint, method, status, duration_us, error_class, blocking, short_circuited, component, caller FROM {$h} WHERE trace_id = %s ORDER BY id ASC LIMIT 2000", $trace_id ), ARRAY_A );

		return array(
			'transaction' => $txn,
			'spans'       => array_map(
				static fn( array $sp ): array => array(
					'id'          => (int) $sp['span_id'],
					'parent_id'   => (int) $sp['parent_id'],
					'kind'        => (string) $sp['kind'],
					'name'        => (string) $sp['name'],
					'start_us'    => (int) $sp['start_us'],
					'duration_us' => (int) $sp['duration_us'],
					'component'   => (string) $sp['component'],
					'meta'        => self::decode( $sp['meta'] ),
				),
				$spans
			),
			'http_calls'  => array_map( array( self::class, 'shape_call' ), $calls ),
		);
	}

	/**
	 * Breakdown of calls to one host.
	 *
	 * @param TimeRange $range Range.
	 * @param string    $host  Host.
	 * @return array<string, mixed>
	 */
	public function host_breakdown( TimeRange $range, string $host ): array {
		global $wpdb;
		$h              = Tables::name( Tables::HTTP_CALLS );
		$sql            = 'host = %s AND started_ms >= %d AND started_ms < %d';
		$args           = array( $host, $range->from * 1000, $range->to * 1000 );
		[ $sql, $args ] = $this->blog_clause( $sql, $args );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$by_txn = $wpdb->get_results( $wpdb->prepare( "SELECT txn_type, txn_name, SUM(weight) AS calls, SUM(duration_us * weight) AS total_us, SUM(CASE WHEN error_class NOT IN ('', 'http_4xx') THEN weight ELSE 0 END) AS failures FROM {$h} WHERE {$sql} AND in_sample = 1 GROUP BY txn_type, txn_name ORDER BY total_us DESC LIMIT 20", $args ), ARRAY_A );

		$repeated = $wpdb->get_results( $wpdb->prepare( "SELECT method, endpoint, COUNT(*) AS calls, COUNT(DISTINCT trace_id) AS transactions, SUM(CASE WHEN status BETWEEN 200 AND 299 THEN 1 ELSE 0 END) AS ok, AVG(duration_us) AS avg_us FROM {$h} WHERE {$sql} AND in_sample = 1 GROUP BY method, endpoint HAVING calls > transactions ORDER BY (calls / transactions) DESC, calls DESC LIMIT 20", $args ), ARRAY_A );

		$statuses = $wpdb->get_results( $wpdb->prepare( "SELECT status, error_class, SUM(weight) AS calls FROM {$h} WHERE {$sql} AND in_sample = 1 GROUP BY status, error_class ORDER BY calls DESC LIMIT 30", $args ), ARRAY_A );

		$failures = $wpdb->get_results( $wpdb->prepare( "SELECT trace_id, started_ms, host, endpoint, method, status, duration_us, error_class, blocking, short_circuited, component, caller FROM {$h} WHERE {$sql} AND error_class NOT IN ('', 'http_4xx') ORDER BY started_ms DESC LIMIT 20", $args ), ARRAY_A );

		$components = $wpdb->get_results( $wpdb->prepare( "SELECT component, caller, SUM(weight) AS calls, SUM(duration_us * weight) AS total_us FROM {$h} WHERE {$sql} AND in_sample = 1 GROUP BY component, caller ORDER BY total_us DESC LIMIT 20", $args ), ARRAY_A );
		// phpcs:enable

		return array(
			'by_transaction'  => array_map(
				static fn( array $r ): array => array(
					'type'     => (string) $r['txn_type'],
					'name'     => (string) $r['txn_name'],
					'calls'    => round( (float) $r['calls'], 1 ),
					'total_ms' => round( (float) $r['total_us'] / 1000, 1 ),
					'failures' => round( (float) $r['failures'], 1 ),
				),
				(array) $by_txn
			),
			'repeated'        => array_map(
				static fn( array $r ): array => array(
					'method'          => (string) $r['method'],
					'endpoint'        => (string) $r['endpoint'],
					'calls'           => (int) $r['calls'],
					'transactions'    => (int) $r['transactions'],
					'per_transaction' => round( (int) $r['calls'] / max( 1, (int) $r['transactions'] ), 2 ),
					'success_ratio'   => round( (int) $r['ok'] / max( 1, (int) $r['calls'] ), 3 ),
					'avg_ms'          => round( (float) $r['avg_us'] / 1000, 2 ),
				),
				(array) $repeated
			),
			'statuses'        => array_map(
				static fn( array $r ): array => array(
					'status'      => (int) $r['status'],
					'error_class' => (string) $r['error_class'],
					'calls'       => round( (float) $r['calls'], 1 ),
				),
				(array) $statuses
			),
			'callers'         => array_map(
				static fn( array $r ): array => array(
					'component' => (string) $r['component'],
					'caller'    => (string) $r['caller'],
					'calls'     => round( (float) $r['calls'], 1 ),
					'total_ms'  => round( (float) $r['total_us'] / 1000, 1 ),
				),
				(array) $components
			),
			'recent_failures' => array_map( array( self::class, 'shape_call' ), (array) $failures ),
		);
	}

	/**
	 * Outbound calls made by one transaction group, per host and endpoint.
	 *
	 * @param TimeRange $range Range.
	 * @param string    $type  Transaction type.
	 * @param string    $name  Transaction name.
	 * @return list<array<string, mixed>>
	 */
	public function http_for_transaction( TimeRange $range, string $type, string $name ): array {
		global $wpdb;
		$h              = Tables::name( Tables::HTTP_CALLS );
		$sql            = 'started_ms >= %d AND started_ms < %d AND txn_type = %s AND txn_name = %s AND in_sample = 1';
		$args           = array( $range->from * 1000, $range->to * 1000, $type, $name );
		[ $sql, $args ] = $this->blog_clause( $sql, $args );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT host, method, endpoint, SUM(weight) AS calls, COUNT(DISTINCT trace_id) AS transactions, SUM(duration_us * weight) AS total_us, MAX(duration_us) AS max_us, SUM(CASE WHEN error_class NOT IN ('', 'http_4xx') THEN weight ELSE 0 END) AS failures FROM {$h} WHERE {$sql} GROUP BY host, method, endpoint ORDER BY total_us DESC LIMIT 25", $args ), ARRAY_A );
		return array_map(
			static fn( array $r ): array => array(
				'host'          => (string) $r['host'],
				'method'        => (string) $r['method'],
				'endpoint'      => (string) $r['endpoint'],
				'calls'         => round( (float) $r['calls'], 1 ),
				'calls_per_txn' => round( (float) $r['calls'] / max( 1, (int) $r['transactions'] ), 2 ),
				'avg_ms'        => (float) $r['calls'] > 0 ? round( (float) $r['total_us'] / (float) $r['calls'] / 1000, 2 ) : null,
				'max_ms'        => round( (int) $r['max_us'] / 1000, 2 ),
				'failures'      => round( (float) $r['failures'], 1 ),
			),
			(array) $rows
		);
	}

	/**
	 * Add blog restriction.
	 *
	 * @param string           $sql  SQL.
	 * @param list<int|string> $args Args.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private function blog_clause( string $sql, array $args ): array {
		if ( null === $this->blog_ids ) {
			return array( $sql, $args );
		}
		$ids = $this->blog_ids ? $this->blog_ids : array( -1 );
		return array( $sql . ' AND blog_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( $args, $ids ) );
	}

	/**
	 * Shape a transaction row.
	 *
	 * @param array<string, mixed> $r Row.
	 * @return array<string, mixed>
	 */
	public static function shape_transaction( array $r ): array {
		return array(
			'trace_id'     => (string) $r['trace_id'],
			'blog_id'      => (int) $r['blog_id'],
			'started_ms'   => (int) $r['started_ms'],
			'type'         => (string) $r['type'],
			'name'         => (string) $r['name'],
			'method'       => (string) $r['method'],
			'status'       => (int) $r['status'],
			'duration_ms'  => round( (int) $r['duration_us'] / 1000, 2 ),
			'memory_peak'  => (int) $r['memory_peak'],
			'db_queries'   => (int) $r['db_queries'],
			'db_time_ms'   => null === $r['db_time_us'] ? null : round( (int) $r['db_time_us'] / 1000, 2 ),
			'http_count'   => (int) $r['http_count'],
			'http_time_ms' => round( (int) $r['http_time_us'] / 1000, 2 ),
			'is_error'     => (bool) (int) $r['is_error'],
			'error_class'  => (string) $r['error_class'],
			'logged_in'    => (bool) (int) $r['logged_in'],
			'component'    => (string) $r['component'],
			'in_sample'    => (bool) (int) $r['in_sample'],
			'trace_reason' => (string) $r['trace_reason'],
			'has_trace'    => (bool) (int) $r['has_trace'],
		);
	}

	/**
	 * Shape an HTTP call row.
	 *
	 * @param array<string, mixed> $r Row.
	 * @return array<string, mixed>
	 */
	public static function shape_call( array $r ): array {
		return array(
			'trace_id'        => isset( $r['trace_id'] ) ? (string) $r['trace_id'] : null,
			'started_ms'      => (int) $r['started_ms'],
			'host'            => (string) $r['host'],
			'endpoint'        => (string) $r['endpoint'],
			'method'          => (string) $r['method'],
			'status'          => (int) $r['status'],
			'duration_ms'     => round( (int) $r['duration_us'] / 1000, 2 ),
			'error_class'     => (string) $r['error_class'],
			'blocking'        => (bool) (int) $r['blocking'],
			'short_circuited' => (bool) (int) $r['short_circuited'],
			'component'       => (string) $r['component'],
			'caller'          => (string) $r['caller'],
		);
	}

	/**
	 * Decode JSON metadata.
	 *
	 * @param mixed $json JSON.
	 * @return array<mixed>
	 */
	private static function decode( $json ): array {
		if ( ! is_string( $json ) || '' === $json ) {
			return array();
		}
		$d = json_decode( $json, true );
		return is_array( $d ) ? $d : array();
	}
}
