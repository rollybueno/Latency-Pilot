<?php
/**
 * Finding persistence and lifecycle.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- IN() placeholder lists are built dynamically; values go through prepare().

namespace LatencyPilot\Insights;

use LatencyPilot\Storage\Tables;

/**
 * One row per (blog, rule, subject). Recurrences update the row; status
 * changes are conditional UPDATEs so an administrator's decision is never
 * overwritten by a concurrent analysis run.
 *
 * Lifecycle: new → active (detected again) → resolved (by an administrator,
 * or automatically when no longer detected) → active again (reopened when
 * detected after resolution). Dismissed findings keep updating their
 * evidence but stay dismissed until reopened by an administrator.
 */
final class FindingStore {

	public const NEW       = 'new';
	public const ACTIVE    = 'active';
	public const RESOLVED  = 'resolved';
	public const DISMISSED = 'dismissed';
	public const STATUSES  = array( self::NEW, self::ACTIVE, self::RESOLVED, self::DISMISSED );

	private const MAX_EVIDENCE = 32000;

	/**
	 * Table.
	 */
	private static function table(): string {
		return Tables::name( Tables::FINDINGS );
	}

	/**
	 * Store one run's observations and apply lifecycle transitions.
	 *
	 * @param int               $blog_id      Blog.
	 * @param Observation[]     $observations Observations.
	 * @param string[]          $rules        Rules evaluated in this run.
	 * @param int               $now_ms       Run time.
	 * @param int               $resolve_ms   Auto-resolve after this long undetected.
	 * @param int               $grace_ms     Minimum time between resolution and reopening.
	 * @param array{0: int, 1: int} $window   Analysis window (seconds).
	 * @return array<string, int>
	 */
	public function sync( int $blog_id, array $observations, array $rules, int $now_ms, int $resolve_ms, int $grace_ms, array $window ): array {
		global $wpdb;
		$t     = self::table();
		$day   = intdiv( $now_ms, 86400000 );
		$fps   = array();
		$stats = array(
			'observed'      => 0,
			'created'       => 0,
			'reopened'      => 0,
			'activated'     => 0,
			'auto_resolved' => 0,
		);
		$hours = max( 1, ( $window[1] - $window[0] ) / 3600 );
		foreach ( $observations as $o ) {
			$fp              = $o->fingerprint();
			$fps[]           = $fp;
			$evidence        = self::evidence( $o, $window );
			$row             = array(
				'blog_id'           => $blog_id,
				'fingerprint'       => $fp,
				'rule'              => substr( $o->rule, 0, 64 ),
				'category'          => '',
				'severity'          => $o->severity,
				'confidence'        => $o->confidence,
				'priority'          => Scoring::priority( $o->severity, $o->impact_ms * 24 / $hours, $o->confidence ),
				'status'            => self::NEW,
				'subject_type'      => substr( $o->subject_type, 0, 32 ),
				'subject'           => mb_substr( $o->subject, 0, 191 ),
				'group_key'         => mb_substr( $o->group_key(), 0, 191 ),
				'component'         => substr( $o->component, 0, 100 ),
				'txn_type'          => substr( $o->txn_type, 0, 16 ),
				'occurrences'       => round( $o->occurrences, 2 ),
				'samples'           => max( 0, $o->samples ),
				'impact_ms'         => round( $o->impact_ms, 2 ),
				'evidence'          => $evidence,
				'first_seen_ms'     => $now_ms,
				'last_seen_ms'      => $now_ms,
				'detections'        => 1,
				'days_seen'         => 1,
				'last_day'          => $day,
				'reopened'          => 0,
				'status_changed_ms' => $now_ms,
				'status_by'         => 'auto',
			);
			$row['category'] = self::category_of( $o->rule );
			$cols            = array_keys( $row );
			$ph              = array();
			$vals            = array();
			foreach ( $row as $v ) {
				if ( is_int( $v ) ) {
					$ph[] = '%d';
				} elseif ( is_float( $v ) ) {
					$ph[] = '%f';
				} else {
					$ph[] = '%s';
				}
				$vals[] = $v;
			}
			$update = 'severity = VALUES(severity), confidence = VALUES(confidence), priority = VALUES(priority), component = VALUES(component), txn_type = VALUES(txn_type), occurrences = VALUES(occurrences), samples = VALUES(samples), impact_ms = VALUES(impact_ms), evidence = VALUES(evidence), detections = detections + 1, days_seen = days_seen + IF(last_day = VALUES(last_day), 0, 1), last_day = VALUES(last_day), last_seen_ms = VALUES(last_seen_ms)';
			$sql    = "INSERT INTO {$t} (`" . implode( '`,`', $cols ) . '`) VALUES (' . implode( ',', $ph ) . ") ON DUPLICATE KEY UPDATE {$update}";
			$result = $wpdb->query( $wpdb->prepare( $sql, $vals ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( 1 === $result ) {
				++$stats['created'];
			}
			++$stats['observed'];
		}

		if ( $fps ) {
			$in = implode( ',', array_fill( 0, count( $fps ), '%s' ) );
			// Detected again after first sighting.
			$stats['activated'] = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = %s, status_changed_ms = %d, status_by = 'auto' WHERE blog_id = %d AND status = %s AND detections >= 2 AND fingerprint IN ({$in})", array_merge( array( self::ACTIVE, $now_ms, $blog_id, self::NEW ), $fps ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			// Recurrence after resolution reopens (dismissed findings stay dismissed).
			$stats['reopened'] = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = %s, reopened = reopened + 1, status_changed_ms = %d, status_by = 'auto' WHERE blog_id = %d AND status = %s AND status_changed_ms <= %d AND fingerprint IN ({$in})", array_merge( array( self::ACTIVE, $now_ms, $blog_id, self::RESOLVED, $now_ms - $grace_ms ), $fps ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}

		if ( $rules ) {
			$in = implode( ',', array_fill( 0, count( $rules ), '%s' ) );
			// No longer detected for a while: resolve automatically.
			$stats['auto_resolved'] = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = %s, status_changed_ms = %d, status_by = 'auto' WHERE blog_id = %d AND status IN (%s, %s) AND last_seen_ms < %d AND rule IN ({$in})", array_merge( array( self::RESOLVED, $now_ms, $blog_id, self::NEW, self::ACTIVE, $now_ms - $resolve_ms ), $rules ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		return $stats;
	}

	/**
	 * Category from the rule id prefix.
	 *
	 * @param string $rule Rule id.
	 */
	public static function category_of( string $rule ): string {
		$map = array(
			'http'      => 'external_http',
			'db'        => 'database',
			'txn'       => 'transactions',
			'component' => 'components',
			'cron'      => 'scheduled_tasks',
		);
		$p   = explode( '.', $rule, 2 )[0];
		return $map[ $p ] ?? 'other';
	}

	/**
	 * Evidence JSON (bounded).
	 *
	 * @param Observation           $o      Observation.
	 * @param array{0: int, 1: int} $window Window.
	 */
	private static function evidence( Observation $o, array $window ): string {
		$e    = array(
			'subject'     => $o->subject,
			'metrics'     => $o->metrics,
			'attribution' => $o->attribution,
			'component'   => $o->component,
			'traces'      => array_slice( array_values( array_unique( $o->traces ) ), 0, 5 ),
			'estimated'   => $o->estimated,
			'window'      => $window,
		);
		$json = (string) wp_json_encode( $e );
		if ( strlen( $json ) > self::MAX_EVIDENCE ) {
			$e['metrics'] = array_filter( $o->metrics, 'is_scalar' );
			$json         = (string) wp_json_encode( $e );
		}
		return $json;
	}

	/**
	 * Change status on behalf of an administrator.
	 *
	 * @param int            $id      Finding id.
	 * @param string         $status  resolved|dismissed|active.
	 * @param list<int>|null $blogs   Visible blogs (null = all).
	 */
	public function set_status( int $id, string $status, ?array $blogs ): bool {
		global $wpdb;
		if ( ! in_array( $status, array( self::RESOLVED, self::DISMISSED, self::ACTIVE ), true ) ) {
			return false;
		}
		$t              = self::table();
		$sql            = "UPDATE {$t} SET status = %s, status_changed_ms = %d, status_by = 'user' WHERE id = %d";
		$args           = array( $status, (int) floor( microtime( true ) * 1000 ), $id );
		[ $sql, $args ] = self::scope( $sql, $args, $blogs );
		return (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Find by id.
	 *
	 * @param int            $id    Id.
	 * @param list<int>|null $blogs Visible blogs.
	 * @return array<string, mixed>|null
	 */
	public function get( int $id, ?array $blogs ): ?array {
		global $wpdb;
		$t              = self::table();
		[ $sql, $args ] = self::scope( "SELECT * FROM {$t} WHERE id = %d", array( $id ), $blogs );
		$row            = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Filtered, paginated list.
	 *
	 * @param array<string, mixed> $f        Filters: status, severity, category, component, txn_type, search, rule_prefix, focus, since_ms.
	 * @param list<int>|null       $blogs    Visible blogs.
	 * @param int                  $page     Page.
	 * @param int                  $per_page Page size.
	 * @return array{total: int, items: list<array<string, mixed>>}
	 */
	public function query( array $f, ?array $blogs, int $page, int $per_page ): array {
		global $wpdb;
		$t      = self::table();
		$sql    = '1 = 1';
		$args   = array();
		$status = (string) ( $f['status'] ?? 'open' );
		if ( 'open' === $status ) {
			$sql .= " AND status IN ('new', 'active')";
		} elseif ( in_array( $status, self::STATUSES, true ) ) {
			$sql   .= ' AND status = %s';
			$args[] = $status;
		}
		if ( ! empty( $f['severity'] ) ) {
			$sql   .= ' AND severity = %d';
			$args[] = (int) $f['severity'];
		}
		foreach ( array( 'category', 'txn_type' ) as $col ) {
			if ( ! empty( $f[ $col ] ) ) {
				$sql   .= " AND {$col} = %s";
				$args[] = (string) $f[ $col ];
			}
		}
		if ( ! empty( $f['component'] ) ) {
			$sql   .= ' AND component LIKE %s';
			$args[] = '%' . $wpdb->esc_like( (string) $f['component'] ) . '%';
		}
		if ( ! empty( $f['search'] ) ) {
			$like = '%' . $wpdb->esc_like( (string) $f['search'] ) . '%';
			$sql .= ' AND (subject LIKE %s OR rule LIKE %s OR component LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		if ( 'regressions' === ( $f['focus'] ?? '' ) ) {
			$sql .= " AND rule LIKE '%\\_regression'";
		} elseif ( 'failures' === ( $f['focus'] ?? '' ) ) {
			$sql .= " AND rule IN ('http.transport_failures', 'http.error_responses', 'txn.failures', 'cron.failures', 'http.failure_regression', 'txn.error_regression')";
		}
		if ( ! empty( $f['since_ms'] ) ) {
			$sql   .= ' AND last_seen_ms >= %d';
			$args[] = (int) $f['since_ms'];
		}
		[ $sql, $args ] = self::scope( $sql, $args, $blogs );
		$per_page       = max( 1, min( 100, $per_page ) );
		$offset         = ( max( 1, $page ) - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$sql}", $args ) : "SELECT COUNT(*) FROM {$t} WHERE {$sql}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$sql} ORDER BY priority DESC, last_seen_ms DESC, id ASC LIMIT %d OFFSET %d", array_merge( $args, array( $per_page, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return array(
			'total' => $total,
			'items' => is_array( $rows ) ? $rows : array(),
		);
	}

	/**
	 * Open findings per severity.
	 *
	 * @param list<int>|null $blogs Visible blogs.
	 * @return array<string, int>
	 */
	public function counts( ?array $blogs ): array {
		global $wpdb;
		$t              = self::table();
		[ $sql, $args ] = self::scope( "SELECT severity, COUNT(*) AS n FROM {$t} WHERE status IN ('new', 'active')", array(), $blogs );
		$sql           .= ' GROUP BY severity';
		$rows           = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$out            = array_fill_keys( array_values( Scoring::LABELS ), 0 );
		foreach ( (array) $rows as $r ) {
			$label = Scoring::LABELS[ (int) $r['severity'] ] ?? null;
			if ( $label ) {
				$out[ $label ] = (int) $r['n'];
			}
		}
		return $out;
	}

	/**
	 * Delete closed findings not seen since a cutoff, and any finding far older.
	 *
	 * @param int $closed_before_ms Closed findings older than this are removed.
	 * @return int Rows deleted.
	 */
	public function prune( int $closed_before_ms ): int {
		global $wpdb;
		$t = self::table();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE status IN ('resolved', 'dismissed') AND last_seen_ms < %d LIMIT 5000", $closed_before_ms ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Add blog scope.
	 *
	 * @param string           $sql   SQL.
	 * @param list<int|string> $args  Args.
	 * @param list<int>|null   $blogs Blogs.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private static function scope( string $sql, array $args, ?array $blogs ): array {
		if ( null === $blogs ) {
			return array( $sql, $args );
		}
		$ids = $blogs ? $blogs : array( -1 );
		return array( $sql . ' AND blog_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( $args, $ids ) );
	}
}
