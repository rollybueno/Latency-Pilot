<?php
/**
 * Retention pruning and storage quota enforcement.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- Placeholder lists (IN, blog scope) are built dynamically; every value is passed to prepare().

namespace LatencyPilot\Storage;

use LatencyPilot\Config;

/**
 * Deletes in bounded batches to avoid long locks. Quota policy: traces pause
 * at 90 % of the quota, all collection pauses at 100 %, and collection resumes
 * below 80 % (hysteresis). Retention keeps running, so storage recovers
 * without manual action.
 */
final class Retention {

	private const BATCH = 5000;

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
	 * @return array<string, int|string>
	 */
	public function run( int $budget_ms = 20000 ): array {
		if ( ! Lock::acquire( 'latency_pilot_retention', 0 ) ) {
			return array( 'skipped' => 1 );
		}
		try {
			$deadline = microtime( true ) + $budget_ms / 1000;
			$now_ms   = (int) floor( microtime( true ) * 1000 );
			$day_ms   = 86400000;
			$raw      = $now_ms - $this->config->int( 'raw_retention_days' ) * $day_ms;
			$trace    = $now_ms - $this->config->int( 'trace_retention_days' ) * $day_ms;
			$minute   = intdiv( $now_ms, 1000 ) - $this->config->int( 'minute_retention_days' ) * 86400;
			$hour     = intdiv( $now_ms, 1000 ) - $this->config->int( 'hour_retention_days' ) * 86400;

			$out                   = array(
				'spans'        => $this->delete( Tables::SPANS, 'started_ms < %d', array( $trace ), $deadline ),
				'transactions' => $this->delete( Tables::TRANSACTIONS, 'started_ms < %d', array( $raw ), $deadline ),
				'http_calls'   => $this->delete( Tables::HTTP_CALLS, 'started_ms < %d', array( $raw ), $deadline ),
				'metrics_min'  => $this->delete( Tables::METRICS, 'bucket_size = 60 AND bucket_start < %d', array( $minute ), $deadline ),
				'metrics_hour' => $this->delete( Tables::METRICS, 'bucket_size = 3600 AND bucket_start < %d', array( $hour ), $deadline ),
			);
			$out['traces_expired'] = $this->expire_traces( $trace );
			$out['findings']       = ( new \LatencyPilot\Insights\FindingStore() )->prune( $now_ms - $this->config->int( 'hour_retention_days' ) * $day_ms );

			$bytes                 = self::storage_bytes();
			$out['storage_bytes']  = $bytes;
			$out['storage_status'] = $this->apply_quota( $bytes );
			State::load()->update( array( 'last_retention_ms' => $now_ms ) );
			return $out;
		} finally {
			Lock::release( 'latency_pilot_retention' );
		}
	}

	/**
	 * Batched delete.
	 *
	 * @param string    $table    Table short name.
	 * @param string    $where    WHERE clause with placeholders.
	 * @param int[] $args     Arguments.
	 * @param float     $deadline Deadline.
	 */
	private function delete( string $table, string $where, array $args, float $deadline ): int {
		global $wpdb;
		$t     = Tables::name( $table );
		$total = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$n      = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE {$where} LIMIT " . self::BATCH, $args ) );
			$total += max( 0, $n );
		} while ( self::BATCH === $n && microtime( true ) < $deadline );
		return $total;
	}

	/**
	 * Clear the trace flag on summaries whose spans have been pruned.
	 *
	 * @param int $before_ms Cutoff.
	 */
	private function expire_traces( int $before_ms ): int {
		global $wpdb;
		$t = Tables::name( Tables::TRANSACTIONS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET has_trace = 0 WHERE has_trace = 1 AND started_ms < %d", $before_ms ) );
	}

	/**
	 * Approximate bytes used by Latency Pilot tables (data + indexes − free).
	 */
	public static function storage_bytes(): int {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// Bypass MySQL 8's cached table statistics for this session.
		$wpdb->query( 'SET SESSION information_schema_stats_expiry = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppress );
		$like = $wpdb->esc_like( $wpdb->base_prefix . \LatencyPilot\Meta::TABLE_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS name, DATA_LENGTH AS d, INDEX_LENGTH AS i, DATA_FREE AS f FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $like ), ARRAY_A );
		$sum  = 0;
		foreach ( (array) $rows as $row ) {
			$sum += max( 0, (int) $row['d'] + (int) $row['i'] - (int) $row['f'] );
		}
		return $sum;
	}

	/**
	 * Per-table sizes (diagnostics).
	 *
	 * @return array<string, array{rows: int, bytes: int}>
	 */
	public static function table_sizes(): array {
		global $wpdb;
		$like = $wpdb->esc_like( $wpdb->base_prefix . \LatencyPilot\Meta::TABLE_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS name, TABLE_ROWS AS r, DATA_LENGTH AS d, INDEX_LENGTH AS i FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $like ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['name'] ] = array(
				'rows'  => (int) $row['r'],
				'bytes' => (int) $row['d'] + (int) $row['i'],
			);
		}
		return $out;
	}

	/**
	 * Update storage status from usage.
	 *
	 * @param int $bytes Used bytes.
	 */
	public function apply_quota( int $bytes ): string {
		$state  = State::load();
		$quota  = $this->config->int( 'storage_quota_mb' ) * 1048576;
		$status = self::quota_status( (string) $state->get( 'storage_status' ), $bytes, $quota );
		if ( $status !== $state->get( 'storage_status' ) || abs( (int) $state->get( 'storage_bytes' ) - $bytes ) > 1048576 ) {
			$state->update(
				array(
					'storage_status' => $status,
					'storage_bytes'  => $bytes,
				)
			);
		}
		return $status;
	}

	/**
	 * Quota state machine with hysteresis.
	 *
	 * @param string $current Current status.
	 * @param int    $bytes   Used.
	 * @param int    $quota   Quota.
	 */
	public static function quota_status( string $current, int $bytes, int $quota ): string {
		if ( $quota <= 0 ) {
			return State::STORAGE_OK;
		}
		$ratio = $bytes / $quota;
		if ( $ratio >= 1.0 ) {
			return State::STORAGE_PAUSED;
		}
		if ( $ratio >= 0.9 ) {
			return State::STORAGE_PAUSED === $current ? State::STORAGE_PAUSED : State::STORAGE_TRACES_PAUSED;
		}
		if ( $ratio >= 0.8 && State::STORAGE_OK !== $current ) {
			return $current;
		}
		return State::STORAGE_OK;
	}
}
