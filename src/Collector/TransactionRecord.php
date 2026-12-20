<?php
/**
 * Persistence-ready transaction.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Collector;

/**
 * Rows keyed by column name. Everything has already been normalized and
 * redacted; writers must not need any further sanitization.
 */
final class TransactionRecord {

	/**
	 * Constructor.
	 *
	 * @param array<string, scalar|null>       $transaction Summary row.
	 * @param list<array<string, scalar|null>> $http_calls  HTTP call rows.
	 * @param list<array<string, scalar|null>> $spans       Span rows (empty unless traced).
	 */
	public function __construct(
		public readonly array $transaction,
		public readonly array $http_calls,
		public readonly array $spans
	) {
	}
}
