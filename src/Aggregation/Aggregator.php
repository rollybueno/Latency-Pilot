<?php
/**
 * Rolls raw rows up into minute and hour metrics.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Aggregation;

use LatencyPilot\Classification\TransactionClassifier;
use LatencyPilot\Config;
use LatencyPilot\Meta;
use LatencyPilot\Storage\Lock;
use LatencyPilot\Storage\Options;
use LatencyPilot\Storage\State;
use LatencyPilot\Storage\Tables;

/**
 * Processes raw rows by id watermark in bounded chunks and merges them into
 * existing rollups additively (late rows are safe). Runs under a named lock.
 */
final class Aggregator {

	public const BUCKETS = array( 60, 3600 );

	/**
	 * Raw rows must be at least this old before aggregation (guards against
	 * auto-increment ids committing out of order).
	 */
	private const SETTLE_MS = 10000;

	/**
	 * Known keys per dim (cardinality control).
	 *
	 * @var array<string, array<string, true>>
	 */
	private array $known = array();

	/**
	 * Constructor.
	 *
	 * @param Config $config Settings.
	 */
	public function __construct( private Config $config ) {
	}

	/**
	 * Run.
	 *
	 * @param int $budget_ms Time budget.
	 * @param int $chunk     Rows per chunk.
	 * @return array{skipped: bool, transactions: int, http_calls: int, chunks: int}
	 */
	public function run( int $budget_ms = 20000, int $chunk = 2000 ): array {
		$result = array(
			'skipped'      => false,
			'transactions' => 0,
			'http_calls'   => 0,
			'chunks'       => 0,
		);
		if ( ! Lock::acquire( 'latency_pilot_aggregate', 0 ) ) {
			$result['skipped'] = true;
			return $result;
		}
		try {
			$deadline = microtime( true ) + $budget_ms / 1000;
			$cutoff   = (int) floor( microtime( true ) * 1000 ) - self::SETTLE_MS;
			$this->load_known();
			do {
				$wm   = self::watermarks();
				$txn  = $this->chunk_transactions( $wm['txn'], $cutoff, $chunk );
				$http = $this->chunk_http( $wm['http'], $cutoff, $chunk );
				$this->flush( array_merge( $txn['acc'], $http['acc'] ) );
				$this->touch_services( $http['hosts'] );
				Options::update(
					Meta::OPTION_WATERMARK,
					array(
						'txn'  => $txn['last_id'],
						'http' => $http['last_id'],
					)
				);
				$result['transactions'] += $txn['rows'];
				$result['http_calls']   += $http['rows'];
				++$result['chunks'];
				$more = $txn['more'] || $http['more'];
			} while ( $more && microtime( true ) < $deadline );

			State::load()->update( array( 'last_aggregate_ms' => (int) floor( microtime( true ) * 1000 ) ) );
		} finally {
			Lock::release( 'latency_pilot_aggregate' );
		}
		return $result;
	}

	/**
	 * Current watermarks.
	 *
	 * @return array{txn: int, http: int}
	 */
	public static function watermarks(): array {
		$wm = Options::get( Meta::OPTION_WATERMARK, array() );
		$wm = is_array( $wm ) ? $wm : array();
		return array(
			'txn'  => (int) ( $wm['txn'] ?? 0 ),
			'http' => (int) ( $wm['http'] ?? 0 ),
		);
	}

	/**
	 * Aggregate a chunk of transaction rows.
	 *
	 * @param int $after  Watermark.
	 * @param int $cutoff Settle cutoff (ms).
	 * @param int $limit  Chunk size.
	 * @return array{acc: array<string, array{0: array<string, mixed>, 1: MetricAccumulator}>, last_id: int, rows: int, more: bool}
	 */
	private function chunk_transactions( int $after, int $cutoff, int $limit ): array {
		global $wpdb;
		$t = Tables::name( Tables::TRANSACTIONS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, blog_id, started_ms, recorded_ms, type, name, duration_us, memory_peak, db_queries, db_time_us, http_count, http_time_us, is_error, in_sample, weight FROM {$t} WHERE id > %d ORDER BY id ASC LIMIT %d", $after, $limit ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		$acc     = array();
		$last    = $after;
		$count   = 0;
		$slow_us = $this->config->int( 'slow_threshold_ms' ) * 1000;
		$settled = true;
		foreach ( $rows as $row ) {
			if ( (int) $row['recorded_ms'] >= $cutoff ) {
				$settled = false;
				break;
			}
			$last = (int) $row['id'];
			if ( ! (int) $row['in_sample'] ) {
				continue;
			}
			++$count;
			$blog = (int) $row['blog_id'];
			$name = $this->bounded( 'txn', $row['type'], (string) $row['name'] );
			$dims = array(
				array( 'all', '*' ),
				array( 'type', (string) $row['type'] ),
				array( 'txn', $row['type'] . '|' . $name ),
			);
			foreach ( self::BUCKETS as $size ) {
				$start = intdiv( intdiv( (int) $row['started_ms'], 1000 ), $size ) * $size;
				foreach ( $dims as [ $dim, $key ] ) {
					$key = TransactionClassifier::truncate( $key );
					$id  = $blog . '|' . $size . '|' . $start . '|' . $dim . '|' . $key;
					if ( ! isset( $acc[ $id ] ) ) {
						$acc[ $id ] = array( self::ident( $blog, $size, $start, $dim, $key ), new MetricAccumulator() );
					}
					$acc[ $id ][1]->add_transaction( $row, $slow_us );
				}
			}
		}
		return array(
			'acc'     => $acc,
			'last_id' => $last,
			'rows'    => $count,
			'more'    => $settled && count( $rows ) === $limit,
		);
	}

	/**
	 * Aggregate a chunk of HTTP call rows.
	 *
	 * @param int $after  Watermark.
	 * @param int $cutoff Settle cutoff.
	 * @param int $limit  Chunk size.
	 * @return array{acc: array<string, array{0: array<string, mixed>, 1: MetricAccumulator}>, last_id: int, rows: int, more: bool, hosts: array<string, array{0: int, 1: int}>}
	 */
	private function chunk_http( int $after, int $cutoff, int $limit ): array {
		global $wpdb;
		$t = Tables::name( Tables::HTTP_CALLS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, blog_id, started_ms, recorded_ms, host, endpoint, method, status, duration_us, error_class, component, in_sample, weight FROM {$t} WHERE id > %d ORDER BY id ASC LIMIT %d", $after, $limit ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		$acc     = array();
		$hosts   = array();
		$last    = $after;
		$count   = 0;
		$slow_us = $this->config->int( 'slow_http_ms' ) * 1000;
		$settled = true;
		foreach ( $rows as $row ) {
			if ( (int) $row['recorded_ms'] >= $cutoff ) {
				$settled = false;
				break;
			}
			$last           = (int) $row['id'];
			$host           = (string) $row['host'];
			$ms             = (int) $row['started_ms'];
			$hosts[ $host ] = isset( $hosts[ $host ] ) ? array( min( $hosts[ $host ][0], $ms ), max( $hosts[ $host ][1], $ms ) ) : array( $ms, $ms );
			if ( ! (int) $row['in_sample'] ) {
				continue;
			}
			++$count;
			$blog     = (int) $row['blog_id'];
			$endpoint = $this->bounded( 'http_endpoint', $host, $row['method'] . ' ' . $row['endpoint'] );
			$dims     = array(
				array( 'http_all', '*' ),
				array( 'http_host', $host ),
				array( 'http_endpoint', $host . '|' . $endpoint ),
				array( 'http_component', '' !== (string) $row['component'] ? (string) $row['component'] : 'unknown' ),
				array( 'http_outcome', $host . '|' . $endpoint . '|' . self::outcome( (string) $row['error_class'], (int) $row['status'] ) ),
			);
			foreach ( self::BUCKETS as $size ) {
				$start = intdiv( intdiv( $ms, 1000 ), $size ) * $size;
				foreach ( $dims as [ $dim, $key ] ) {
					$key = TransactionClassifier::truncate( $key );
					$id  = $blog . '|' . $size . '|' . $start . '|' . $dim . '|' . $key;
					if ( ! isset( $acc[ $id ] ) ) {
						$acc[ $id ] = array( self::ident( $blog, $size, $start, $dim, $key ), new MetricAccumulator() );
					}
					$acc[ $id ][1]->add_http( $row, $slow_us );
				}
			}
		}
		return array(
			'acc'     => $acc,
			'last_id' => $last,
			'rows'    => $count,
			'more'    => $settled && count( $rows ) === $limit,
			'hosts'   => $hosts,
		);
	}

	/**
	 * Outcome class of an outbound call: ok, 4xx, 429, 5xx or the transport error class.
	 *
	 * @param string $error_class Error class.
	 * @param int    $status      HTTP status.
	 */
	public static function outcome( string $error_class, int $status ): string {
		if ( '' === $error_class ) {
			return 'ok';
		}
		if ( 'http_4xx' === $error_class ) {
			return 429 === $status ? '429' : '4xx';
		}
		if ( 'http_5xx' === $error_class ) {
			return '5xx';
		}
		return $error_class;
	}

	/**
	 * Rollup identity.
	 *
	 * @param int    $blog  Blog.
	 * @param int    $size  Bucket size.
	 * @param int    $start Bucket start.
	 * @param string $dim   Dimension.
	 * @param string $key   Key.
	 * @return array<string, mixed>
	 */
	private static function ident( int $blog, int $size, int $start, string $dim, string $key ): array {
		$key = TransactionClassifier::truncate( $key );
		return array(
			'blog_id'      => $blog,
			'bucket_size'  => $size,
			'bucket_start' => $start,
			'dim'          => $dim,
			'dim_key'      => $key,
			'key_hash'     => md5( $key ),
		);
	}

	/**
	 * Fold names beyond the per-type limit into "(other)".
	 *
	 * @param string $dim   Dimension.
	 * @param string $scope Type or host.
	 * @param string $name  Name.
	 */
	private function bounded( string $dim, string $scope, string $name ): string {
		$key = $scope . '|' . $name;
		if ( isset( $this->known[ $dim ][ $key ] ) ) {
			return $name;
		}
		$prefix = $scope . '|';
		$count  = 0;
		foreach ( array_keys( $this->known[ $dim ] ?? array() ) as $k ) {
			if ( str_starts_with( $k, $prefix ) ) {
				++$count;
			}
		}
		if ( $count >= $this->config->int( 'max_names_per_type' ) ) {
			return TransactionClassifier::OTHER;
		}
		$this->known[ $dim ][ $key ] = true;
		return $name;
	}

	/**
	 * Load known keys from hourly rollups.
	 */
	private function load_known(): void {
		global $wpdb;
		$t     = Tables::name( Tables::METRICS );
		$since = time() - $this->config->int( 'hour_retention_days' ) * 86400;
		foreach ( array( 'txn', 'http_endpoint' ) as $dim ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$keys                = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT dim_key FROM {$t} WHERE bucket_size = 3600 AND dim = %s AND bucket_start >= %d LIMIT 200000", $dim, $since ) );
			$this->known[ $dim ] = array();
			foreach ( (array) $keys as $k ) {
				$this->known[ $dim ][ (string) $k ] = true;
			}
		}
	}

	/**
	 * Merge accumulators into stored rollups.
	 *
	 * @param array<string, array{0: array<string, mixed>, 1: MetricAccumulator}> $acc Accumulators.
	 * @throws \RuntimeException On write failure.
	 */
	private function flush( array $acc ): void {
		global $wpdb;
		if ( ! $acc ) {
			return;
		}
		$t = Tables::name( Tables::METRICS );

		// Group lookups by (blog, size, dim) to fetch existing rows in few queries.
		$groups = array();
		foreach ( $acc as $id => [ $ident ] ) {
			$g                     = $ident['blog_id'] . '|' . $ident['bucket_size'] . '|' . $ident['dim'];
			$groups[ $g ]['ident'] = $ident;
			$groups[ $g ]['starts'][ $ident['bucket_start'] ] = true;
			$groups[ $g ]['hashes'][ $ident['key_hash'] ]     = true;
		}
		foreach ( $groups as $group ) {
			$ident  = $group['ident'];
			$starts = array_map( 'intval', array_keys( $group['starts'] ) );
			$hashes = array_map( 'strval', array_keys( $group['hashes'] ) );
			$sql    = "SELECT * FROM {$t} WHERE blog_id = %d AND bucket_size = %d AND dim = %s AND bucket_start IN (" . implode( ',', array_fill( 0, count( $starts ), '%d' ) ) . ') AND key_hash IN (' . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ')';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$existing = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $ident['blog_id'], $ident['bucket_size'], $ident['dim'] ), $starts, $hashes ) ), ARRAY_A );
			foreach ( (array) $existing as $row ) {
				$id = $row['blog_id'] . '|' . $row['bucket_size'] . '|' . $row['bucket_start'] . '|' . $row['dim'] . '|' . $row['dim_key'];
				if ( isset( $acc[ $id ] ) ) {
					$acc[ $id ][1]->merge( MetricAccumulator::from_row( $row ) );
				}
			}
		}

		$rows = array();
		foreach ( $acc as [ $ident, $a ] ) {
			$rows[] = array_merge( $ident, $a->to_columns() );
		}
		$update_cols = array( 'count', 'samples', 'errors', 'slow', 'sum_us', 'max_us', 'sum_mem', 'max_mem', 'db_queries', 'db_us', 'db_us_n', 'http_n', 'http_us', 'hist' );
		$update      = implode( ',', array_map( static fn( string $c ): string => "`{$c}` = VALUES(`{$c}`)", $update_cols ) );

		foreach ( array_chunk( $rows, 200 ) as $chunk ) {
			$columns = array_keys( $chunk[0] );
			$groups  = array();
			$values  = array();
			foreach ( $chunk as $row ) {
				$ph = array();
				foreach ( $columns as $col ) {
					$v = $row[ $col ];
					if ( is_int( $v ) ) {
						$ph[]     = '%d';
						$values[] = $v;
					} elseif ( is_float( $v ) ) {
						$ph[]     = '%s';
						$values[] = sprintf( '%.6F', $v );
					} else {
						$ph[]     = '%s';
						$values[] = (string) $v;
					}
				}
				$groups[] = '(' . implode( ',', $ph ) . ')';
			}
			$sql = "INSERT INTO {$t} (`" . implode( '`,`', $columns ) . '`) VALUES ' . implode( ',', $groups ) . ' ON DUPLICATE KEY UPDATE ' . $update;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $wpdb->query( $wpdb->prepare( $sql, $values ) ) ) {
				throw new \RuntimeException( 'Rollup write failed: ' . substr( (string) $wpdb->last_error, 0, 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never rendered.
			}
		}
	}

	/**
	 * Maintain the external services table.
	 *
	 * @param array<string, array{0: int, 1: int}> $hosts Host → [first, last] ms.
	 */
	private function touch_services( array $hosts ): void {
		global $wpdb;
		if ( ! $hosts ) {
			return;
		}
		$t = Tables::name( Tables::SERVICES );
		foreach ( array_chunk( $hosts, 200, true ) as $chunk ) {
			$groups = array();
			$values = array();
			foreach ( $chunk as $host => [ $first, $last ] ) {
				$groups[] = '(%s,%d,%d)';
				array_push( $values, (string) $host, $first, $last );
			}
			$sql = "INSERT INTO {$t} (host, first_seen_ms, last_seen_ms) VALUES " . implode( ',', $groups ) . ' ON DUPLICATE KEY UPDATE first_seen_ms = LEAST(first_seen_ms, VALUES(first_seen_ms)), last_seen_ms = GREATEST(last_seen_ms, VALUES(last_seen_ms))';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( $sql, $values ) );
		}
	}
}
