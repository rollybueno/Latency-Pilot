<?php
/**
 * Database diagnostic rules.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights\Rules;

use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Insights\Dataset;
use LatencyPilot\Insights\Observation;
use LatencyPilot\Insights\Rule;
use LatencyPilot\Insights\RuleKit;
use LatencyPilot\Insights\Scoring;
use LatencyPilot\Insights\Thresholds;

/**
 * Query counts are always measured. Per-query rules use the fingerprint
 * summaries recorded only when the site has SAVEQUERIES enabled; without them
 * those rules produce no findings and coverage reports the gap.
 */
final class DatabaseRules {

	public const SAMPLE = 500;

	/**
	 * Rule definitions.
	 *
	 * @return list<Rule>
	 */
	public static function rules(): array {
		$sq = 'savequeries';
		return array(
			new Rule(
				'db.excessive_queries',
				'database',
				__( 'Excessive database queries per request', 'latency-pilot' ),
				array( 'per_request' => array( 200, 10, 100000, __( 'Average queries per request threshold', 'latency-pilot' ) ) ),
				array( self::class, 'excessive' ),
				array( self::class, 'present_excessive' )
			),
			new Rule(
				'db.high_time',
				'database',
				__( 'High database time', 'latency-pilot' ),
				array(
					'avg_ms' => array( 300, 1, 600000, __( 'Average database time per request threshold (ms)', 'latency-pilot' ) ),
					'share'  => array( 0.5, 0.05, 1, __( 'Share of request time threshold', 'latency-pilot' ) ),
				),
				array( self::class, 'high_time' ),
				array( self::class, 'present_high_time' ),
				$sq
			),
			new Rule(
				'db.slow_query',
				'database',
				__( 'Slow queries', 'latency-pilot' ),
				array(
					'avg_ms'         => array( 100, 1, 600000, __( 'Average execution time threshold (ms)', 'latency-pilot' ) ),
					'min_executions' => array( 3, 1, 100000, __( 'Minimum executions', 'latency-pilot' ) ),
				),
				array( self::class, 'slow_query' ),
				array( self::class, 'present_slow_query' ),
				$sq
			),
			new Rule(
				'db.duplicate_queries',
				'database',
				__( 'Duplicate queries within requests', 'latency-pilot' ),
				array(
					'per_request' => array( 10, 1, 100000, __( 'Average identical repeats per request threshold', 'latency-pilot' ) ),
					'min_samples' => array( 5, 1, 100000, __( 'Minimum requests', 'latency-pilot' ) ),
				),
				array( self::class, 'duplicates' ),
				array( self::class, 'present_duplicates' ),
				$sq
			),
			new Rule(
				'db.n_plus_one',
				'database',
				__( 'Potential N+1 query patterns', 'latency-pilot' ),
				array(
					'per_request' => array( 20, 3, 100000, __( 'Executions of one query shape per request', 'latency-pilot' ) ),
					'min_samples' => array( 3, 1, 100000, __( 'Minimum requests showing the pattern', 'latency-pilot' ) ),
				),
				array( self::class, 'n_plus_one' ),
				array( self::class, 'present_n_plus_one' ),
				$sq
			),
			new Rule(
				'db.repeated_pattern',
				'database',
				__( 'Same query repeated across many transactions', 'latency-pilot' ),
				array(
					'min_transactions' => array( 5, 2, 10000, __( 'Minimum distinct transactions', 'latency-pilot' ) ),
					'min_total_ms'     => array( 1000, 1, 1.0E9, __( 'Minimum cumulative time in the sample (ms)', 'latency-pilot' ) ),
				),
				array( self::class, 'repeated_pattern' ),
				array( self::class, 'present_repeated_pattern' ),
				$sq
			),
			new Rule(
				'db.autoload',
				'database',
				__( 'Large autoloaded options', 'latency-pilot' ),
				array( 'kb' => array( 800, 50, 1.0E6, __( 'Autoloaded data threshold (KB)', 'latency-pilot' ) ) ),
				array( self::class, 'autoload' ),
				array( self::class, 'present_autoload' )
			),
			new Rule(
				'db.query_regression',
				'database',
				__( 'Increasing database queries', 'latency-pilot' ),
				array(
					'increase' => array( 0.5, 0.1, 100, __( 'Minimum relative increase', 'latency-pilot' ) ),
					'min_abs'  => array( 20, 1, 100000, __( 'Minimum absolute increase (queries)', 'latency-pilot' ) ),
				),
				array( self::class, 'query_regression' ),
				array( TransactionRules::class, 'present_regression' )
			),
			new Rule(
				'db.time_regression',
				'database',
				__( 'Increasing database execution time', 'latency-pilot' ),
				array(
					'increase' => array( 0.5, 0.1, 100, __( 'Minimum relative increase', 'latency-pilot' ) ),
					'min_ms'   => array( 50, 1, 60000, __( 'Minimum absolute increase (ms)', 'latency-pilot' ) ),
				),
				array( self::class, 'time_regression' ),
				array( TransactionRules::class, 'present_regression' ),
				$sq
			),
		);
	}

	/**
	 * Fingerprint statistics from recent summaries.
	 *
	 * @param Dataset $data Data.
	 * @return array{fps: array<string, array<string, mixed>>, txns: array<string, array{rows: int, dups: int, queries: int}>, rows: int}
	 */
	public static function fingerprints( Dataset $data ): array {
		return $data->memo( 'db.fingerprints', static fn(): array => self::compute_fingerprints( $data ) );
	}

	/**
	 * Compute fingerprint statistics.
	 *
	 * @param Dataset $data Data.
	 * @return array{fps: array<string, array<string, mixed>>, txns: array<string, array<string, mixed>>, rows: int}
	 */
	private static function compute_fingerprints( Dataset $data ): array {
		$fps  = array();
		$txns = array();
		$rows = 0;
		foreach ( $data->recent_transactions( '', self::SAMPLE ) as $row ) {
			$db = $row['meta']['db'] ?? null;
			if ( ! is_array( $db ) || ! isset( $db['top'] ) ) {
				continue;
			}
			++$rows;
			$txn                     = $row['type'] . '|' . $row['name'];
			$txns[ $txn ]['rows']    = ( $txns[ $txn ]['rows'] ?? 0 ) + 1;
			$txns[ $txn ]['dups']    = ( $txns[ $txn ]['dups'] ?? 0 ) + (int) ( $db['exact_duplicates'] ?? 0 );
			$txns[ $txn ]['queries'] = ( $txns[ $txn ]['queries'] ?? 0 ) + (int) ( $db['queries'] ?? 0 );
			$txns[ $txn ]['trace']   = $txns[ $txn ]['trace'] ?? ( (int) $row['has_trace'] ? (string) $row['trace_id'] : null );
			foreach ( (array) $db['top'] as $q ) {
				$fp          = (string) $q['fp'];
				$f           = $fps[ $fp ] ?? array(
					'sql'        => (string) $q['sql'],
					'n'          => 0,
					'us'         => 0,
					'max_us'     => 0,
					'requests'   => 0,
					'txns'       => array(),
					'components' => array(),
					'callers'    => array(),
					'npo'        => 0,
					'npo_max'    => 0,
					'traces'     => array(),
				);
				$f['n']     += (int) $q['n'];
				$f['us']    += (int) $q['us'];
				$f['max_us'] = max( $f['max_us'], (int) $q['max_us'] );
				++$f['requests'];
				$f['txns'][ $txn ]                     = true;
				$comp                                  = (string) $q['component'];
				$f['components'][ $comp ]              = ( $f['components'][ $comp ] ?? 0 ) + 1;
				$f['callers'][ (string) $q['caller'] ] = true;
				// Same shape many times with mostly different literals in one request.
				if ( (int) $q['n'] > 1 && (int) $q['variants'] >= 0.8 * (int) $q['n'] ) {
					++$f['npo'];
					$f['npo_max'] = max( $f['npo_max'], (int) $q['n'] );
				}
				if ( (int) $row['has_trace'] && count( $f['traces'] ) < 5 ) {
					$f['traces'][ (string) $row['trace_id'] ] = true;
				}
				$fps[ $fp ] = $f;
			}
		}
		return array(
			'fps'  => $fps,
			'txns' => $txns,
			'rows' => $rows,
		);
	}

	/**
	 * Most common component of a fingerprint and how sure we are.
	 *
	 * @param array<string, int> $components Component => requests.
	 * @return array{0: string, 1: string}
	 */
	private static function owner( array $components ): array {
		arsort( $components );
		$top = (string) array_key_first( $components );
		if ( ComponentResolver::is_extension( $top ) ) {
			return array( $top, Observation::ATTR_DIRECT );
		}
		return array( $top, 'core' === $top ? Observation::ATTR_INDIRECT : Observation::ATTR_UNKNOWN );
	}

	/**
	 * Excessive query counts (always measured).
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function excessive( Dataset $data, Thresholds $t ): array {
		$out = array();
		foreach ( $data->groups( 'txn' ) as $key => $acc ) {
			$s = $acc->stats( $data->window()->seconds() );
			if ( $acc->samples < $t->min_samples || (float) $s['avg_db_queries'] < $t->get( 'per_request' ) ) {
				continue;
			}
			[ $type ] = RuleKit::txn( (string) $key );
			$out[]    = new Observation(
				'db.excessive_queries',
				'transaction',
				(string) $key,
				Scoring::severity( (float) $s['avg_db_queries'] / $t->get( 'per_request' ), RuleKit::per_day( $acc->sum_us / 1000, $data ) ),
				Scoring::confidence( $acc->samples, $t->min_samples, Observation::ATTR_DIRECT ),
				array(
					'avg_queries' => $s['avg_db_queries'],
					'avg_db_ms'   => $s['avg_db_ms'],
					'avg_ms'      => $s['avg_ms'],
					'requests'    => $s['count'],
					'threshold'   => $t->get( 'per_request' ),
				),
				$acc->count,
				$acc->samples,
				$acc->db_us_n > 0 ? $acc->db_us / 1000 : 0.0,
				'',
				Observation::ATTR_DIRECT,
				$type,
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Present excessive queries.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_excessive( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: transaction */
			'title'     => sprintf( __( 'Many database queries: %s', 'latency-pilot' ), TransactionRules::subject_title( (string) $e['subject'] ) ),
			/* translators: 1: queries, 2: threshold */
			'what'      => sprintf( __( 'Requests run %1$s queries on average (threshold %2$s).', 'latency-pilot' ), number_format_i18n( (float) $m['avg_queries'], 0 ), number_format_i18n( (float) $m['threshold'] ) ),
			'verified'  => null !== $m['avg_db_ms']
				/* translators: %s: average database time */
				? array( sprintf( __( 'Average database time per request: %s.', 'latency-pilot' ), RuleKit::ms( (float) $m['avg_db_ms'] ) ) )
				: array( __( 'Query count is measured on every request; query time is not measured on this site.', 'latency-pilot' ) ),
			'suspected' => array( __( 'High counts usually come from queries inside loops, uncached option or meta reads, or widgets/blocks that each query separately.', 'latency-pilot' ) ),
			'next'      => array(
				__( 'With SAVEQUERIES enabled temporarily on a staging copy, Latency Pilot reports duplicate queries and N+1 patterns with their calling code.', 'latency-pilot' ),
				__( 'A persistent object cache (e.g. Redis or Memcached) avoids repeated reads of the same data across requests.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * High DB time.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function high_time( Dataset $data, Thresholds $t ): array {
		$out = array();
		foreach ( $data->groups( 'txn' ) as $key => $acc ) {
			if ( $acc->db_us_n < $t->min_samples || $acc->count <= 0 || $acc->sum_us <= 0 ) {
				continue;
			}
			$avg   = $acc->db_us / $acc->db_us_n / 1000;
			$share = $avg / ( $acc->sum_us / $acc->count / 1000 );
			if ( $avg < $t->get( 'avg_ms' ) && $share < $t->get( 'share' ) ) {
				continue;
			}
			[ $type ] = RuleKit::txn( (string) $key );
			$out[]    = new Observation(
				'db.high_time',
				'transaction',
				(string) $key,
				Scoring::severity( max( $avg / $t->get( 'avg_ms' ), $share / $t->get( 'share' ) ), RuleKit::per_day( $acc->db_us / 1000, $data ) ),
				Scoring::confidence( (int) $acc->db_us_n, $t->min_samples, Observation::ATTR_DIRECT ),
				array(
					'avg_db_ms' => round( $avg, 2 ),
					'share'     => round( min( 1, $share ), 4 ),
					'coverage'  => round( $acc->db_us_n / $acc->count, 3 ),
				),
				$acc->count,
				$acc->samples,
				$acc->db_us / 1000,
				'',
				Observation::ATTR_DIRECT,
				$type,
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Present high DB time.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_high_time( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: transaction */
			'title'     => sprintf( __( 'High database time: %s', 'latency-pilot' ), TransactionRules::subject_title( (string) $e['subject'] ) ),
			/* translators: 1: average, 2: share */
			'what'      => sprintf( __( 'Requests spend %1$s in database queries on average (%2$s of their time).', 'latency-pilot' ), RuleKit::ms( (float) $m['avg_db_ms'] ), RuleKit::pct( (float) $m['share'] ) ),
			'verified'  => array( __( 'Query time comes from WordPress’s own SAVEQUERIES timing.', 'latency-pilot' ) ),
			'suspected' => array(),
			'next'      => array(
				__( 'Review the Slow queries, Duplicate queries and N+1 findings for this transaction to see which query shapes take the time.', 'latency-pilot' ),
				__( 'Consider object caching for repeated reads and pagination for large result sets. Index changes should only follow an EXPLAIN of the specific query on a copy of the database.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Slow query shapes.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function slow_query( Dataset $data, Thresholds $t ): array {
		$out = array();
		$fp  = self::fingerprints( $data );
		foreach ( $fp['fps'] as $hash => $f ) {
			$avg = $f['n'] > 0 ? $f['us'] / $f['n'] / 1000 : 0;
			if ( $f['n'] < $t->get( 'min_executions' ) || $avg < $t->get( 'avg_ms' ) ) {
				continue;
			}
			[ $component, $attr ] = self::owner( $f['components'] );
			$out[]                = new Observation(
				'db.slow_query',
				'query',
				(string) $hash,
				Scoring::severity( $avg / $t->get( 'avg_ms' ), RuleKit::per_day( $f['us'] / 1000, $data ) ),
				Scoring::confidence( (int) $f['requests'], 3, $attr ),
				array(
					'sql'          => $f['sql'],
					'executions'   => $f['n'],
					'avg_ms'       => round( $avg, 2 ),
					'max_ms'       => round( $f['max_us'] / 1000, 2 ),
					'requests'     => $f['requests'],
					'transactions' => array_slice( array_keys( $f['txns'] ), 0, 5 ),
					'callers'      => array_slice( array_keys( $f['callers'] ), 0, 3 ),
					'sample_rows'  => $fp['rows'],
				),
				(float) $f['n'],
				(int) $f['requests'],
				$f['us'] / 1000,
				$component,
				$attr,
				'',
				array_keys( $f['traces'] ),
				true
			);
		}
		return $out;
	}

	/**
	 * Present slow query.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_slow_query( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: average time */
			'title'     => sprintf( __( 'Slow query (%s average)', 'latency-pilot' ), RuleKit::ms( (float) $m['avg_ms'] ) ),
			/* translators: 1: SQL, 2: executions, 3: requests */
			'what'      => sprintf( __( 'Query shape “%1$s” averaged above the threshold across %2$s executions in %3$s requests.', 'latency-pilot' ), $m['sql'], number_format_i18n( (float) $m['executions'] ), number_format_i18n( (float) $m['requests'] ) ),
			'verified'  => array(
				/* translators: %s: calling functions */
				sprintf( __( 'Called from: %s.', 'latency-pilot' ), implode( ', ', (array) $m['callers'] ) ),
				/* translators: %s: transactions */
				sprintf( __( 'Seen in: %s.', 'latency-pilot' ), implode( ', ', (array) $m['transactions'] ) ),
			),
			'suspected' => array( __( 'Literal values are removed, so different executions may have had different selectivity.', 'latency-pilot' ) ),
			'next'      => array(
				__( 'Run EXPLAIN for a representative instance of this query on a copy of the database before changing indexes or the query.', 'latency-pilot' ),
				__( 'If the result changes rarely, cache it (transient or object cache) and invalidate it when the underlying data changes.', 'latency-pilot' ),
				__( 'For large result sets, add pagination or limits.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Exact duplicates per request.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function duplicates( Dataset $data, Thresholds $t ): array {
		$out = array();
		$fp  = self::fingerprints( $data );
		foreach ( $fp['txns'] as $txn => $s ) {
			$avg = $s['rows'] > 0 ? $s['dups'] / $s['rows'] : 0;
			if ( $s['rows'] < $t->get( 'min_samples' ) || $avg < $t->get( 'per_request' ) ) {
				continue;
			}
			[ $type ] = RuleKit::txn( (string) $txn );
			$out[]    = new Observation(
				'db.duplicate_queries',
				'transaction',
				(string) $txn,
				Scoring::severity( $avg / $t->get( 'per_request' ), Scoring::IMPACT_LOW_MS_PER_DAY ),
				Scoring::confidence( (int) $s['rows'], (int) $t->get( 'min_samples' ), Observation::ATTR_DIRECT ),
				array(
					'avg_duplicates' => round( $avg, 1 ),
					'avg_queries'    => round( $s['queries'] / $s['rows'], 1 ),
					'requests'       => $s['rows'],
				),
				(float) $s['dups'],
				(int) $s['rows'],
				0.0,
				'',
				Observation::ATTR_DIRECT,
				$type,
				isset( $s['trace'] ) ? array( (string) $s['trace'] ) : array(),
				true
			);
		}
		return $out;
	}

	/**
	 * Present duplicates.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_duplicates( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: transaction */
			'title'     => sprintf( __( 'Duplicate queries: %s', 'latency-pilot' ), TransactionRules::subject_title( (string) $e['subject'] ) ),
			/* translators: 1: duplicates, 2: queries */
			'what'      => sprintf( __( 'Each request repeats identical queries %1$s times on average (out of %2$s queries).', 'latency-pilot' ), number_format_i18n( (float) $m['avg_duplicates'], 1 ), number_format_i18n( (float) $m['avg_queries'], 0 ) ),
			'verified'  => array( __( 'Identical SQL text (including values) executed more than once in the same request.', 'latency-pilot' ) ),
			'suspected' => array(),
			'next'      => array(
				__( 'Store the first result for the rest of the request (static variable or wp_cache_get/set) instead of re-querying.', 'latency-pilot' ),
				__( 'See the Slow query and N+1 findings for the calling code of the most frequent shapes.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * N+1 patterns.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function n_plus_one( Dataset $data, Thresholds $t ): array {
		$out = array();
		$fp  = self::fingerprints( $data );
		foreach ( $fp['fps'] as $hash => $f ) {
			if ( $f['npo'] < $t->get( 'min_samples' ) || $f['npo_max'] < $t->get( 'per_request' ) ) {
				continue;
			}
			[ $component, $attr ] = self::owner( $f['components'] );
			$out[]                = new Observation(
				'db.n_plus_one',
				'query',
				(string) $hash,
				Scoring::severity( $f['npo_max'] / $t->get( 'per_request' ), RuleKit::per_day( $f['us'] / 1000, $data ) ),
				// A pattern match, never more than medium confidence.
				'high' === Scoring::confidence( (int) $f['npo'], (int) $t->get( 'min_samples' ), $attr ) ? 'medium' : 'low',
				array(
					'sql'          => $f['sql'],
					'max_per_req'  => $f['npo_max'],
					'requests'     => $f['npo'],
					'avg_ms'       => $f['n'] > 0 ? round( $f['us'] / $f['n'] / 1000, 2 ) : 0,
					'callers'      => array_slice( array_keys( $f['callers'] ), 0, 3 ),
					'transactions' => array_slice( array_keys( $f['txns'] ), 0, 5 ),
				),
				(float) $f['n'],
				(int) $f['npo'],
				$f['us'] / 1000,
				$component,
				$attr,
				'',
				array_keys( $f['traces'] ),
				true
			);
		}
		return $out;
	}

	/**
	 * Present N+1.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_n_plus_one( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: max executions */
			'title'     => sprintf( __( 'Potential N+1 query pattern (up to %s executions per request)', 'latency-pilot' ), number_format_i18n( (float) $m['max_per_req'] ) ),
			/* translators: 1: SQL, 2: requests */
			'what'      => sprintf( __( 'The query shape “%1$s” runs many times per request with different values, in %2$s requests.', 'latency-pilot' ), $m['sql'], number_format_i18n( (float) $m['requests'] ) ),
			'verified'  => array(
				/* translators: %s: callers */
				sprintf( __( 'Called from: %s.', 'latency-pilot' ), implode( ', ', (array) $m['callers'] ) ),
			),
			'suspected' => array( __( 'This matches the N+1 pattern (one query per item in a loop), but it may be intentional; confirm in the calling code.', 'latency-pilot' ) ),
			'next'      => array(
				__( 'Load the items in one query (e.g. WP_Query with post__in, update_meta_cache() / update_post_caches() priming) before the loop.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Same query shape across many transactions.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function repeated_pattern( Dataset $data, Thresholds $t ): array {
		$out = array();
		$fp  = self::fingerprints( $data );
		foreach ( $fp['fps'] as $hash => $f ) {
			if ( count( $f['txns'] ) < $t->get( 'min_transactions' ) || $f['us'] / 1000 < $t->get( 'min_total_ms' ) || ! preg_match( '/^\s*SELECT/i', (string) $f['sql'] ) ) {
				continue;
			}
			[ $component, $attr ] = self::owner( $f['components'] );
			$out[]                = new Observation(
				'db.repeated_pattern',
				'query',
				(string) $hash,
				Scoring::LOW,
				Scoring::confidence( (int) $f['requests'], 5, $attr ),
				array(
					'sql'          => $f['sql'],
					'transactions' => count( $f['txns'] ),
					'executions'   => $f['n'],
					'total_ms'     => round( $f['us'] / 1000, 1 ),
					'names'        => array_slice( array_keys( $f['txns'] ), 0, 5 ),
					'callers'      => array_slice( array_keys( $f['callers'] ), 0, 3 ),
				),
				(float) $f['n'],
				(int) $f['requests'],
				$f['us'] / 1000,
				$component,
				$attr,
				'',
				array_keys( $f['traces'] ),
				true
			);
		}
		return $out;
	}

	/**
	 * Present repeated pattern.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_repeated_pattern( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: transactions */
			'title'     => sprintf( __( 'Query repeated across %s transactions', 'latency-pilot' ), number_format_i18n( (float) $m['transactions'] ) ),
			/* translators: 1: SQL, 2: total time */
			'what'      => sprintf( __( 'The read query “%1$s” runs in many different transactions, totalling %2$s in the analysed sample.', 'latency-pilot' ), $m['sql'], RuleKit::ms( (float) $m['total_ms'] ) ),
			/* translators: %s: callers */
			'verified'  => array( sprintf( __( 'Called from: %s.', 'latency-pilot' ), implode( ', ', (array) $m['callers'] ) ) ),
			'suspected' => array(),
			'next'      => array( __( 'If the data is shared between requests and changes rarely, a persistent object cache or transient avoids running it on every request.', 'latency-pilot' ) ),
		);
	}

	/**
	 * Autoloaded options size.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function autoload( Dataset $data, Thresholds $t ): array {
		$a = $data->autoload();
		if ( null === $a || $a['bytes'] < $t->get( 'kb' ) * 1024 ) {
			return array();
		}
		$ratio = $a['bytes'] / ( $t->get( 'kb' ) * 1024 );
		return array(
			new Observation(
				'db.autoload',
				'option',
				'autoload',
				$ratio >= 4 ? Scoring::HIGH : ( $ratio >= 2 ? Scoring::MEDIUM : Scoring::LOW ),
				'high',
				array(
					'bytes'     => $a['bytes'],
					'count'     => $a['count'],
					'top'       => $a['top'],
					'threshold' => $t->get( 'kb' ) * 1024,
				),
				1.0,
				1,
				0.0,
				'',
				Observation::ATTR_UNKNOWN
			),
		);
	}

	/**
	 * Present autoload.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_autoload( array $e ): array {
		$m   = $e['metrics'];
		$top = array();
		foreach ( (array) $m['top'] as $name => $bytes ) {
			$top[] = $name . ' (' . RuleKit::bytes( (float) $bytes ) . ')';
		}
		return array(
			/* translators: %s: size */
			'title'     => sprintf( __( 'Autoloaded options total %s', 'latency-pilot' ), RuleKit::bytes( (float) $m['bytes'] ) ),
			/* translators: 1: count, 2: threshold */
			'what'      => sprintf( __( '%1$s options are loaded on every request, above the %2$s threshold.', 'latency-pilot' ), number_format_i18n( (float) $m['count'] ), RuleKit::bytes( (float) $m['threshold'] ) ),
			/* translators: %s: option names and sizes */
			'verified'  => array( sprintf( __( 'Largest autoloaded options (names only): %s.', 'latency-pilot' ), implode( ', ', $top ) ) ),
			'suspected' => array( __( 'Option names usually reveal the owning plugin, but ownership is not verified.', 'latency-pilot' ) ),
			'next'      => array(
				__( 'For large options that are not needed on every page, the owning plugin should store them with autoload disabled. Check for leftovers from uninstalled plugins before removing anything, and back up first.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Query-count regression.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function query_regression( Dataset $data, Thresholds $t ): array {
		return TransactionRules::regression( 'db.query_regression', $data, $t, 'avg_db_queries', $t->get( 'increase' ), $t->get( 'min_abs' ) );
	}

	/**
	 * DB time regression.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function time_regression( Dataset $data, Thresholds $t ): array {
		return TransactionRules::regression( 'db.time_regression', $data, $t, 'avg_db_ms', $t->get( 'increase' ), $t->get( 'min_ms' ) );
	}
}
