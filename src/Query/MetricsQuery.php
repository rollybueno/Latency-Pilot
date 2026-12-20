<?php
/**
 * Read model over rollups.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- Placeholder lists (IN, blog scope) are built dynamically; every value is passed to prepare().

namespace LatencyPilot\Query;

use LatencyPilot\Aggregation\Histogram;
use LatencyPilot\Aggregation\MetricAccumulator;
use LatencyPilot\Config;
use LatencyPilot\Storage\Tables;

/**
 * All reads are bounded by time range, dimension and row caps.
 */
final class MetricsQuery {

	private const MAX_ROWS = 50000;

	private const ORDER = array(
		'total_time' => 'su',
		'count'      => 'c',
		'avg'        => 'su / NULLIF(c, 0)',
		'error_rate' => 'e / NULLIF(c, 0)',
		'errors'     => 'e',
		'max'        => 'mx',
		'name'       => 'dim_key',
	);

	/**
	 * Constructor.
	 *
	 * @param Config         $config   Settings.
	 * @param int[]|null $blog_ids Restrict to blogs (null = all).
	 */
	public function __construct( private Config $config, private ?array $blog_ids ) {
	}

	/**
	 * Merged accumulator over a range.
	 *
	 * @param TimeRange   $range  Range.
	 * @param string      $dim    Dimension.
	 * @param string|null $key    Exact key.
	 * @param string|null $like   LIKE pattern on dim_key (already escaped).
	 * @param int|null    $bucket Bucket size override.
	 */
	public function summary( TimeRange $range, string $dim, ?string $key = null, ?string $like = null, ?int $bucket = null ): MetricAccumulator {
		$acc = new MetricAccumulator();
		foreach ( $this->rows( $range, $dim, $key, $like, $bucket ) as $row ) {
			$acc->merge( MetricAccumulator::from_row( $row ) );
		}
		return $acc;
	}

	/**
	 * Accumulator per key of a dimension, with bounded memory.
	 *
	 * Scalar columns (counts, sums, maxima) are aggregated in SQL for every
	 * key. Histograms, which are large, are merged only for the top
	 * $hist_limit keys by total time, by slowest single request and by errors,
	 * read in small batches. Keys outside that set have an empty histogram
	 * (percentiles null) but correct totals and averages.
	 *
	 * @param TimeRange   $range      Range.
	 * @param string      $dim        Dimension.
	 * @param string|null $like       LIKE pattern on dim_key.
	 * @param int         $bucket     Bucket size.
	 * @param int         $hist_limit Keys per ranking that receive histograms.
	 * @param int         $max_keys   Maximum keys returned.
	 * @return array<string, MetricAccumulator>
	 */
	public function by_key( TimeRange $range, string $dim, ?string $like = null, int $bucket = 3600, int $hist_limit = 200, int $max_keys = 5000 ): array {
		global $wpdb;
		$t                = Tables::name( Tables::METRICS );
		[ $where, $args ] = $this->where( $range, $dim, null, $like, $bucket );
		$sql              = "SELECT key_hash, MAX(dim_key) AS dim_key, SUM(count) AS count, SUM(samples) AS samples, SUM(errors) AS errors, SUM(slow) AS slow, SUM(sum_us) AS sum_us, MAX(max_us) AS max_us,
				SUM(sum_mem) AS sum_mem, MAX(max_mem) AS max_mem, SUM(db_queries) AS db_queries, SUM(db_us) AS db_us, SUM(db_us_n) AS db_us_n, SUM(http_n) AS http_n, SUM(http_us) AS http_us
			FROM {$t} WHERE {$where} GROUP BY key_hash ORDER BY sum_us DESC LIMIT %d";
		$rows             = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $max_keys ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		$out    = array();
		$hashes = array();
		foreach ( (array) $rows as $row ) {
			$row['hist']                         = null;
			$out[ (string) $row['dim_key'] ]     = MetricAccumulator::from_row( $row );
			$hashes[ (string) $row['key_hash'] ] = (string) $row['dim_key'];
		}
		if ( ! $out ) {
			return $out;
		}

		// Histogram candidates: union of the top keys by three criteria.
		$candidates = array();
		foreach ( array( 'sum_us', 'max_us', 'errors' ) as $field ) {
			$ranked = $out;
			uasort( $ranked, static fn( MetricAccumulator $a, MetricAccumulator $b ): int => $b->{$field} <=> $a->{$field} );
			foreach ( array_slice( array_keys( $ranked ), 0, $hist_limit ) as $key ) {
				$candidates[ (string) $key ] = true;
			}
		}
		$wanted = array_keys( array_intersect( $hashes, array_keys( $candidates ) ) );
		foreach ( array_chunk( $wanted, 50 ) as $batch ) {
			$hsql = "SELECT key_hash, hist FROM {$t} WHERE {$where} AND key_hash IN (" . implode( ',', array_fill( 0, count( $batch ), '%s' ) ) . ')';
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( $hsql, array_merge( $args, $batch ) ), ARRAY_A ) as $h ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$key               = $hashes[ (string) $h['key_hash'] ];
				$out[ $key ]->hist = Histogram::merge( $out[ $key ]->hist, Histogram::decode( $h['hist'] ) );
			}
		}
		return $out;
	}

	/**
	 * Time series.
	 *
	 * @param TimeRange   $range Range.
	 * @param string      $dim   Dimension.
	 * @param string|null $key   Exact key.
	 * @param string|null $like  LIKE pattern.
	 * @return array{interval: int, bucket_size: int, points: list<array<string, mixed>>}
	 */
	public function series( TimeRange $range, string $dim, ?string $key = null, ?string $like = null ): array {
		$bucket   = $range->bucket_size( $this->config );
		$interval = $range->interval( $bucket );
		$points   = array();
		$start    = intdiv( $range->from, $interval ) * $interval;
		for ( $t = $start; $t < $range->to; $t += $interval ) {
			$points[ $t ] = new MetricAccumulator();
		}
		foreach ( $this->rows( $range, $dim, $key, $like, $bucket ) as $row ) {
			$t = intdiv( (int) $row['bucket_start'], $interval ) * $interval;
			if ( isset( $points[ $t ] ) ) {
				$points[ $t ]->merge( MetricAccumulator::from_row( $row ) );
			}
		}
		$out = array();
		foreach ( $points as $t => $acc ) {
			$s     = $acc->stats( $interval );
			$out[] = array(
				't'              => $t,
				'count'          => $s['count'],
				'rpm'            => $s['rpm'],
				'avg_ms'         => $s['avg_ms'],
				'p50_ms'         => $s['p50_ms'],
				'p95_ms'         => $s['p95_ms'],
				'p99_ms'         => $s['p99_ms'],
				'error_rate'     => $s['error_rate'],
				'errors'         => $s['errors'],
				'avg_mem'        => $s['avg_mem'],
				'avg_db_queries' => $s['avg_db_queries'],
				'avg_http_ms'    => $s['avg_http_ms'],
			);
		}
		return array(
			'interval'    => $interval,
			'bucket_size' => $bucket,
			'points'      => $out,
		);
	}

	/**
	 * Ranked list of keys within a dimension.
	 *
	 * @param TimeRange   $range    Range.
	 * @param string      $dim      Dimension.
	 * @param string|null $like     LIKE pattern on dim_key.
	 * @param string      $orderby  Order key.
	 * @param string      $order    asc|desc.
	 * @param int         $page     Page (1-based).
	 * @param int         $per_page Page size.
	 * @return array{total: int, items: list<array<string, mixed>>}
	 */
	public function ranked( TimeRange $range, string $dim, ?string $like, string $orderby, string $order, int $page, int $per_page ): array {
		global $wpdb;
		$t                = Tables::name( Tables::METRICS );
		$bucket           = $range->bucket_size( $this->config );
		[ $where, $args ] = $this->where( $range, $dim, null, $like, $bucket );
		$order_sql        = self::ORDER[ $orderby ] ?? self::ORDER['total_time'];
		$dir              = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';
		$per_page         = max( 1, min( 100, $per_page ) );
		$offset           = ( max( 1, $page ) - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT key_hash) FROM {$t} WHERE {$where}", $args ) );

		$sql = "SELECT key_hash, MAX(dim_key) AS dim_key, SUM(count) AS c, SUM(samples) AS s, SUM(errors) AS e, SUM(slow) AS sl, SUM(sum_us) AS su, MAX(max_us) AS mx,
				SUM(sum_mem) AS sm, MAX(max_mem) AS mm, SUM(db_queries) AS dq, SUM(db_us) AS du, SUM(db_us_n) AS dn, SUM(http_n) AS hn, SUM(http_us) AS hu
			FROM {$t} WHERE {$where} GROUP BY key_hash ORDER BY {$order_sql} {$dir}, key_hash ASC LIMIT %d OFFSET %d";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $per_page, $offset ) ) ), ARRAY_A );
		if ( ! $rows ) {
			return array(
				'total' => $total,
				'items' => array(),
			);
		}

		// Histograms only for the keys on this page.
		$hashes             = array_map( static fn( array $r ): string => (string) $r['key_hash'], $rows );
		$hists              = array();
		[ $hwhere, $hargs ] = $this->where( $range, $dim, null, null, $bucket );
		$hsql               = "SELECT key_hash, hist FROM {$t} WHERE {$hwhere} AND key_hash IN (" . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ') LIMIT ' . self::MAX_ROWS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $hsql, array_merge( $hargs, $hashes ) ), ARRAY_A ) as $h ) {
			$hists[ $h['key_hash'] ] = \LatencyPilot\Aggregation\Histogram::merge( $hists[ $h['key_hash'] ] ?? array(), \LatencyPilot\Aggregation\Histogram::decode( $h['hist'] ) );
		}

		$items = array();
		foreach ( $rows as $r ) {
			$acc       = MetricAccumulator::from_row(
				array(
					'count'      => $r['c'],
					'samples'    => $r['s'],
					'errors'     => $r['e'],
					'slow'       => $r['sl'],
					'sum_us'     => $r['su'],
					'max_us'     => $r['mx'],
					'sum_mem'    => $r['sm'],
					'max_mem'    => $r['mm'],
					'db_queries' => $r['dq'],
					'db_us'      => $r['du'],
					'db_us_n'    => $r['dn'],
					'http_n'     => $r['hn'],
					'http_us'    => $r['hu'],
					'hist'       => null,
				)
			);
			$acc->hist = $hists[ $r['key_hash'] ] ?? array();
			$items[]   = array_merge( array( 'key' => (string) $r['dim_key'] ), $acc->stats( $range->seconds() ) );
		}
		return array(
			'total' => $total,
			'items' => $items,
		);
	}

	/**
	 * Raw rollup rows.
	 *
	 * @param TimeRange   $range  Range.
	 * @param string      $dim    Dimension.
	 * @param string|null $key    Exact key.
	 * @param string|null $like   LIKE.
	 * @param int|null    $bucket Bucket size.
	 * @return list<array<string, mixed>>
	 */
	private function rows( TimeRange $range, string $dim, ?string $key, ?string $like, ?int $bucket ): array {
		global $wpdb;
		$t                = Tables::name( Tables::METRICS );
		$bucket           = $bucket ?? $range->bucket_size( $this->config );
		[ $where, $args ] = $this->where( $range, $dim, $key, $like, $bucket );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$where} LIMIT " . self::MAX_ROWS, $args ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * WHERE clause.
	 *
	 * @param TimeRange   $range  Range.
	 * @param string      $dim    Dimension.
	 * @param string|null $key    Exact key.
	 * @param string|null $like   LIKE.
	 * @param int         $bucket Bucket size.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private function where( TimeRange $range, string $dim, ?string $key, ?string $like, int $bucket ): array {
		$sql  = 'bucket_size = %d AND dim = %s AND bucket_start >= %d AND bucket_start < %d';
		$args = array( $bucket, $dim, intdiv( $range->from, $bucket ) * $bucket, $range->to );
		if ( null !== $this->blog_ids ) {
			$ids  = $this->blog_ids ? $this->blog_ids : array( -1 );
			$sql .= ' AND blog_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$args = array_merge( $args, $ids );
		}
		if ( null !== $key ) {
			$sql   .= ' AND key_hash = %s';
			$args[] = md5( $key );
		}
		if ( null !== $like ) {
			$sql   .= ' AND dim_key LIKE %s';
			$args[] = $like;
		}
		return array( $sql, $args );
	}
}
