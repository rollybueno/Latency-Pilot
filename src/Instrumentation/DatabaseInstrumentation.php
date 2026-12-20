<?php
/**
 * Query fingerprint summary from SAVEQUERIES data.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Instrumentation;

use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Collector\Collector;
use LatencyPilot\Normalizer\SqlNormalizer;

/**
 * Adds no hooks and no per-query cost. When the site has already enabled
 * SAVEQUERIES, WordPress keeps every query with its time and caller summary;
 * at finalization this class groups them by fingerprint (literals removed)
 * and stores a bounded summary on the transaction row. Without SAVEQUERIES it
 * does nothing, and database insights that need per-query data report
 * insufficient telemetry instead of guessing.
 */
final class DatabaseInstrumentation {

	public const MAX_QUERIES = 2000;
	public const MAX_GROUPS  = 12;

	/**
	 * Reflection results by function name.
	 *
	 * @var array<string, string>
	 */
	private array $owners = array();

	/**
	 * Constructor.
	 *
	 * @param Collector $collector Collector.
	 */
	public function __construct( private Collector $collector ) {
	}

	/**
	 * Attach.
	 */
	public function register(): void {
		$this->collector->on_finalize( array( $this, 'finalize' ) );
	}

	/**
	 * Summarize saved queries.
	 */
	public function finalize(): void {
		global $wpdb;
		if ( ! defined( 'SAVEQUERIES' ) || ! SAVEQUERIES || ! isset( $wpdb->queries ) || ! is_array( $wpdb->queries ) || ! $wpdb->queries ) {
			return;
		}
		$summary = self::summarize( $wpdb->queries, $this->collector->resolver(), array( $this, 'owner' ) );
		foreach ( $summary['top'] as &$group ) {
			$group['sql'] = $this->collector->redactor()->string( (string) $group['sql'], 160 );
		}
		unset( $group );
		$this->collector->transaction()->meta['db'] = $summary;
	}

	/**
	 * Group queries by fingerprint (pure; unit tested).
	 *
	 * @param array<int, mixed>        $queries  $wpdb->queries entries: [sql, seconds, caller, …].
	 * @param ComponentResolver        $resolver Resolver.
	 * @param callable(string): string $owner    Maps a caller function name to a component.
	 * @return array{queries: int, distinct: int, exact_duplicates: int, truncated: bool, top: list<array<string, mixed>>}
	 */
	public static function summarize( array $queries, ComponentResolver $resolver, callable $owner ): array {
		/**
		 * Query groups keyed by fingerprint.
		 *
		 * @var array<string, array{fp: string, sql: string, n: int, us: int, max_us: int, raw: array<string, true>, callers: array<string, int>}> $groups
		 */
		$groups    = array();
		$seen      = 0;
		$truncated = false;
		$exact     = 0;
		foreach ( $queries as $q ) {
			if ( ! is_array( $q ) || ! isset( $q[0] ) ) {
				continue;
			}
			if ( ++$seen > self::MAX_QUERIES ) {
				$truncated = true;
				break;
			}
			$sql  = (string) $q[0];
			$norm = SqlNormalizer::normalize( $sql );
			$fp   = md5( strtolower( $norm ) );
			$us   = (int) round( (float) ( $q[1] ?? 0 ) * 1e6 );
			$g    = $groups[ $fp ] ?? array(
				'fp'      => substr( $fp, 0, 12 ),
				'sql'     => $norm,
				'n'       => 0,
				'us'      => 0,
				'max_us'  => 0,
				'raw'     => array(),
				'callers' => array(),
			);
			++$g['n'];
			$g['us']    += $us;
			$g['max_us'] = max( $g['max_us'], $us );
			$raw         = md5( $sql );
			if ( isset( $g['raw'][ $raw ] ) ) {
				++$exact;
			} elseif ( count( $g['raw'] ) < 200 ) {
				$g['raw'][ $raw ] = true;
			}
			$caller = (string) ( $q[2] ?? '' );
			if ( count( $g['callers'] ) < 5 || isset( $g['callers'][ $caller ] ) ) {
				$g['callers'][ $caller ] = ( $g['callers'][ $caller ] ?? 0 ) + 1;
			}
			$groups[ $fp ] = $g;
		}

		// Keep the most expensive groups plus any repeated ones.
		uasort( $groups, static fn( array $a, array $b ): int => $b['us'] <=> $a['us'] );
		$picked = array_slice( $groups, 0, self::MAX_GROUPS, true );
		foreach ( $groups as $fp => $g ) {
			if ( count( $picked ) >= self::MAX_GROUPS + 4 ) {
				break;
			}
			if ( $g['n'] >= 5 && ! isset( $picked[ $fp ] ) ) {
				$picked[ $fp ] = $g;
			}
		}

		$top = array();
		foreach ( $picked as $g ) {
			arsort( $g['callers'] );
			$caller             = (string) array_key_first( $g['callers'] );
			[ $component, $fn ] = self::attribute( $caller, $owner );
			$top[]              = array(
				'fp'        => $g['fp'],
				'sql'       => substr( $g['sql'], 0, 300 ),
				'n'         => $g['n'],
				'variants'  => count( $g['raw'] ),
				'us'        => $g['us'],
				'max_us'    => $g['max_us'],
				'caller'    => $fn,
				'component' => $component,
			);
		}
		unset( $resolver );

		return array(
			'queries'          => min( $seen, self::MAX_QUERIES ),
			'distinct'         => count( $groups ),
			'exact_duplicates' => $exact,
			'truncated'        => $truncated,
			'top'              => $top,
		);
	}

	/**
	 * Innermost non-core function in a wp_debug_backtrace_summary() string.
	 *
	 * @param string                   $caller Comma-separated call summary, outermost first.
	 * @param callable(string): string $owner  Function name → component.
	 * @return array{0: string, 1: string} Component ('unknown' when not resolvable) and function name.
	 */
	public static function attribute( string $caller, callable $owner ): array {
		$frames     = array_values( array_reverse( array_filter( array_map( 'trim', explode( ',', $caller ) ) ) ) );
		$unresolved = '';
		$first      = '';
		foreach ( $frames as $frame ) {
			if ( preg_match( '/^(wpdb|WP_Hook|do_action|apply_filters|require|include)/i', $frame ) ) {
				continue;
			}
			$first     = '' === $first ? $frame : $first;
			$component = $owner( $frame );
			if ( ComponentResolver::is_extension( $component ) ) {
				return array( $component, substr( $frame, 0, 191 ) );
			}
			if ( 'unknown' === $component && '' === $unresolved ) {
				$unresolved = $frame; // E.g. a closure on PHP < 8.4, whose name carries no file.
			}
		}
		if ( '' !== $unresolved || ! $frames ) {
			return array( 'unknown', substr( '' !== $unresolved ? $unresolved : $first, 0, 191 ) );
		}
		return array( 'core', substr( $first, 0, 191 ) );
	}

	/**
	 * Component that defines a function or method named in a call summary.
	 *
	 * @param string $frame "Class->method", "Class::method" or "function".
	 */
	public function owner( string $frame ): string {
		if ( isset( $this->owners[ $frame ] ) ) {
			return $this->owners[ $frame ];
		}
		$file = '';
		try {
			if ( preg_match( '/^\{closure:(.+):\d+\}$/', $frame, $m ) ) {
				$file = $m[1]; // PHP 8.4+ names closures after their defining file and line.
			} elseif ( preg_match( '/^([\\\\\w]+)(?:->|::)(\w+)/', $frame, $m ) && class_exists( $m[1], false ) && method_exists( $m[1], $m[2] ) ) {
				$file = (string) ( new \ReflectionMethod( $m[1], $m[2] ) )->getFileName();
			} elseif ( preg_match( '/^(\w+)$/', $frame, $m ) && function_exists( $m[1] ) ) {
				$file = (string) ( new \ReflectionFunction( $m[1] ) )->getFileName();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$component = '' === $file ? 'unknown' : $this->collector->resolver()->resolve( $file );
		if ( count( $this->owners ) < 256 ) {
			$this->owners[ $frame ] = $component;
		}
		return $component;
	}
}
