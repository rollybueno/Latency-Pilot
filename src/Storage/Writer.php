<?php
/**
 * Persistence adapter contract.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Storage;

use LatencyPilot\Collector\TransactionRecord;

/**
 * Implementations: DatabaseWriter (default). A spool-file or remote collector
 * adapter can implement the same contract (Phase 5).
 */
interface Writer {

	/**
	 * Persist one finished transaction. Throws on failure; callers fail open.
	 *
	 * @param TransactionRecord $record Normalized, redacted record.
	 */
	public function write( TransactionRecord $record ): void;

	/**
	 * Number of traces stored since a time (rate limiting).
	 *
	 * @param int $since_ms Unix ms.
	 */
	public function traces_since( int $since_ms ): int;
}
