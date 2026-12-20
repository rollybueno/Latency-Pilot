<?php
/**
 * Converts an in-memory transaction into persistence rows.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Collector;

use LatencyPilot\Privacy\Redactor;

/**
 * Applies redaction, column length limits and the per-request payload limit.
 */
final class RecordBuilder {

	/**
	 * Constructor.
	 *
	 * @param Redactor $redactor          Redactor.
	 * @param int      $max_payload_bytes Payload limit for spans.
	 */
	public function __construct( private Redactor $redactor, private int $max_payload_bytes ) {
	}

	/**
	 * Build the record.
	 *
	 * @param Transaction          $txn          Transaction (spans closed).
	 * @param array<string, mixed> $summary      Computed summary values (type, name, status, …).
	 * @param string               $trace_reason Retention reason ('' = no spans).
	 * @param float                $weight       Sample weight.
	 * @param int                  $blog_id      Blog id.
	 * @param int                  $now_ms       Unix ms.
	 */
	public function build( Transaction $txn, array $summary, string $trace_reason, float $weight, int $blog_id, int $now_ms ): TransactionRecord {
		$started_ms = $txn->clock->start_ms();
		$traced     = '' !== $trace_reason;

		$spans = $traced ? $this->span_rows( $txn, $started_ms ) : array();

		$meta = $txn->meta;
		if ( $txn->spans->dropped() > 0 ) {
			$meta['dropped_spans'] = $txn->spans->dropped();
		}
		if ( $txn->http_dropped > 0 ) {
			$meta['dropped_http_calls'] = $txn->http_dropped;
		}

		$row = array(
			'blog_id'      => $blog_id,
			'trace_id'     => $txn->trace_id,
			'started_ms'   => $started_ms,
			'recorded_ms'  => $now_ms,
			'type'         => self::cut( (string) $summary['type'], 16 ),
			'name'         => self::cut( (string) $summary['name'], 191 ),
			'method'       => self::cut( $txn->request->method, 10 ),
			'status'       => min( 65535, max( 0, (int) $summary['status'] ) ),
			'duration_us'  => self::u32( (int) $summary['duration_us'] ),
			'memory_peak'  => max( 0, (int) $summary['memory_peak'] ),
			'db_queries'   => self::u32( (int) $summary['db_queries'] ),
			'db_time_us'   => null === $summary['db_time_us'] ? null : self::u32( (int) $summary['db_time_us'] ),
			'http_count'   => min( 65535, count( $txn->http_calls ) + $txn->http_dropped ),
			'http_time_us' => self::u32( (int) $summary['http_time_us'] ),
			'is_error'     => $summary['is_error'] ? 1 : 0,
			'error_class'  => self::cut( (string) $summary['error_class'], 32 ),
			'logged_in'    => $summary['logged_in'] ? 1 : 0,
			'component'    => self::cut( $txn->component, 100 ),
			'in_sample'    => $txn->in_sample ? 1 : 0,
			'weight'       => $txn->in_sample ? $weight : 0.0,
			'has_trace'    => $traced && $spans ? 1 : 0,
			'trace_reason' => $traced ? $trace_reason : '',
			'meta'         => self::json( $this->redactor->internal( $meta ), 16000 ),
		);

		$http = array();
		foreach ( $txn->http_calls as $call ) {
			$http[] = array(
				'blog_id'         => $blog_id,
				'trace_id'        => $txn->trace_id,
				'started_ms'      => $started_ms + intdiv( (int) $call['start_us'], 1000 ),
				'recorded_ms'     => $now_ms,
				'host'            => self::cut( (string) $call['host'], 191 ),
				'endpoint'        => self::cut( (string) $call['endpoint'], 191 ),
				'method'          => self::cut( (string) $call['method'], 10 ),
				'status'          => min( 65535, max( 0, (int) $call['status'] ) ),
				'duration_us'     => self::u32( (int) $call['duration_us'] ),
				'error_class'     => self::cut( (string) $call['error_class'], 32 ),
				'blocking'        => $call['blocking'] ? 1 : 0,
				'short_circuited' => $call['short_circuited'] ? 1 : 0,
				'component'       => self::cut( (string) $call['component'], 100 ),
				'caller'          => self::cut( (string) $call['caller'], 191 ),
				'txn_type'        => $row['type'],
				'txn_name'        => $row['name'],
				'in_sample'       => $row['in_sample'],
				'weight'          => $row['weight'],
			);
		}

		return new TransactionRecord( $row, $http, $spans );
	}

	/**
	 * Span rows, enforcing the payload limit.
	 *
	 * @param Transaction $txn        Transaction.
	 * @param int         $started_ms Start.
	 * @return list<array<string, scalar|null>>
	 */
	private function span_rows( Transaction $txn, int $started_ms ): array {
		$encoded = array();
		$size    = 0;
		foreach ( $txn->spans->all() as $id => $span ) {
			$meta           = $span->meta ? self::json( $this->redactor->internal( $span->meta ), 16000 ) : null;
			$encoded[ $id ] = $meta;
			$size          += 96 + strlen( $span->name ) + strlen( (string) $meta );
		}

		// 1. Drop the largest metadata first.
		if ( $size > $this->max_payload_bytes ) {
			$by_size = $encoded;
			uasort( $by_size, static fn( $a, $b ): int => strlen( (string) $b ) <=> strlen( (string) $a ) );
			foreach ( $by_size as $id => $meta ) {
				if ( $size <= $this->max_payload_bytes ) {
					break;
				}
				$size          -= strlen( (string) $meta );
				$encoded[ $id ] = '{"meta_dropped":true}';
				$size          += 21;
			}
			$txn->meta['payload_limited'] = true;
		}

		// 2. Drop the latest non-structural spans.
		if ( $size > $this->max_payload_bytes ) {
			$remove = array();
			foreach ( array_reverse( $txn->spans->all(), true ) as $id => $span ) {
				if ( $size <= $this->max_payload_bytes ) {
					break;
				}
				if ( 'request' !== $span->kind && 'phase' !== $span->kind ) {
					$remove[] = $id;
					$size    -= 96 + strlen( $span->name ) + strlen( (string) $encoded[ $id ] );
				}
			}
			$txn->spans->remove( $remove );
		}

		$rows = array();
		foreach ( $txn->spans->all() as $id => $span ) {
			$rows[] = array(
				'trace_id'    => $txn->trace_id,
				'started_ms'  => $started_ms,
				'span_id'     => min( 65535, $span->id ),
				'parent_id'   => min( 65535, $span->parent_id ),
				'kind'        => self::cut( $span->kind, 16 ),
				// HTTP, phase and root names are built from already-normalized parts.
				'name'        => self::cut( in_array( $span->kind, array( 'http', 'phase', 'request' ), true ) ? $span->name : $this->redactor->string( $span->name, 191 ), 191 ),
				'start_us'    => self::u32( $span->start_us ),
				'duration_us' => self::u32( (int) $span->duration_us ),
				'component'   => self::cut( $span->component, 100 ),
				'meta'        => $encoded[ $id ] ?? null,
			);
		}
		return $rows;
	}

	/**
	 * JSON-encode with a byte limit.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Maximum bytes.
	 */
	public static function json( $value, int $max ): ?string {
		if ( null === $value || array() === $value ) {
			return null;
		}
		$json = (string) json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Hot path, no WP formatting needed.
		return strlen( $json ) > $max ? '{"truncated":true}' : $json;
	}

	/**
	 * Truncate to a byte length on a UTF-8 boundary.
	 *
	 * @param string $s   String.
	 * @param int    $max Bytes.
	 */
	public static function cut( string $s, int $max ): string {
		if ( strlen( $s ) <= $max ) {
			return $s;
		}
		return function_exists( 'mb_strcut' ) ? mb_strcut( $s, 0, $max, 'UTF-8' ) : substr( $s, 0, $max );
	}

	/**
	 * Clamp to unsigned 32-bit.
	 *
	 * @param int $v Value.
	 */
	private static function u32( int $v ): int {
		return max( 0, min( 4294967295, $v ) );
	}
}
