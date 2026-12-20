<?php
/**
 * Local database writer.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Storage;

use LatencyPilot\Collector\TransactionRecord;

/**
 * Writes one record with at most three multi-row INSERT statements.
 */
final class DatabaseWriter implements Writer {

	private const CHUNK = 100;

	/**
	 * Persist.
	 *
	 * @param TransactionRecord $record Record.
	 * @throws \RuntimeException When an insert fails.
	 */
	public function write( TransactionRecord $record ): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		try {
			$this->insert( Tables::name( Tables::TRANSACTIONS ), array( $record->transaction ) );
			if ( $record->http_calls ) {
				$this->insert( Tables::name( Tables::HTTP_CALLS ), $record->http_calls );
			}
			if ( $record->spans ) {
				$this->insert( Tables::name( Tables::SPANS ), $record->spans );
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * Traces stored since.
	 *
	 * @param int $since_ms Unix ms.
	 */
	public function traces_since( int $since_ms ): int {
		global $wpdb;
		$t = Tables::name( Tables::TRANSACTIONS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE has_trace = 1 AND started_ms >= %d", $since_ms ) );
	}

	/**
	 * Multi-row insert with prepared placeholders.
	 *
	 * @param string                           $table Table.
	 * @param list<array<string, scalar|null>> $rows  Rows with identical keys.
	 * @throws \InvalidArgumentException On an invalid column name.
	 * @throws \RuntimeException On failure.
	 */
	public static function insert( string $table, array $rows ): void {
		global $wpdb;
		if ( ! $rows ) {
			return;
		}
		$columns = array_keys( $rows[0] );
		foreach ( $columns as $col ) {
			if ( ! preg_match( '/^[a-z_]+$/', $col ) ) {
				throw new \InvalidArgumentException( 'Invalid column' );
			}
		}
		$col_sql = '`' . implode( '`,`', $columns ) . '`';

		foreach ( array_chunk( $rows, self::CHUNK ) as $chunk ) {
			$groups = array();
			$values = array();
			foreach ( $chunk as $row ) {
				$ph = array();
				foreach ( $columns as $col ) {
					$v = $row[ $col ] ?? null;
					if ( null === $v ) {
						$ph[] = 'NULL';
					} elseif ( is_int( $v ) || is_bool( $v ) ) {
						$ph[]     = '%d';
						$values[] = (int) $v;
					} elseif ( is_float( $v ) ) {
						$ph[]     = '%f';
						$values[] = $v;
					} else {
						$ph[]     = '%s';
						$values[] = (string) $v;
					}
				}
				$groups[] = '(' . implode( ',', $ph ) . ')';
			}
			$sql = "INSERT INTO `{$table}` ({$col_sql}) VALUES " . implode( ',', $groups );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Placeholders built above.
			$result = $values ? $wpdb->query( $wpdb->prepare( $sql, $values ) ) : $wpdb->query( $sql );
			if ( false === $result ) {
				throw new \RuntimeException( 'Insert failed: ' . substr( (string) $wpdb->last_error, 0, 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never rendered; redacted before storage.
			}
		}
	}
}
