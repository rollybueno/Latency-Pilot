<?php
/**
 * Read-only telemetry view used by rules.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

use LatencyPilot\Aggregation\MetricAccumulator;
use LatencyPilot\Query\TimeRange;

/**
 * Every method is bounded (time window, row limits) and backed by existing
 * storage. Rules never query the database directly.
 */
interface Dataset {

	/**
	 * Analysis window.
	 */
	public function window(): TimeRange;

	/**
	 * Preceding window of equal length (regressions).
	 */
	public function previous(): TimeRange;

	/**
	 * Representative sample rate in effect.
	 */
	public function sample_rate(): float;

	/**
	 * Hourly rollups merged per key.
	 *
	 * @param string $dim      Dimension (txn, http_host, http_endpoint, http_component, http_outcome, all).
	 * @param bool   $previous Use the previous window.
	 * @return array<string, MetricAccumulator>
	 */
	public function groups( string $dim, bool $previous = false ): array;

	/**
	 * Most recent sampled outbound calls in the window.
	 *
	 * @param int $limit Maximum rows.
	 * @return list<array<string, mixed>>
	 */
	public function recent_http_calls( int $limit ): array;

	/**
	 * Most recent transaction summaries in the window, meta decoded.
	 *
	 * @param string $type   Transaction type ('' = any).
	 * @param int    $limit  Maximum rows.
	 * @param bool   $traced Only rows with retained traces.
	 * @param bool   $meta   Load and decode the meta column.
	 * @return list<array<string, mixed>>
	 */
	public function recent_transactions( string $type, int $limit, bool $traced = false, bool $meta = true ): array;

	/**
	 * Spans of recent retained traces in the window.
	 *
	 * @param int $limit Maximum traces.
	 * @return array<string, list<array<string, mixed>>> trace id => spans
	 */
	public function traced_spans( int $limit ): array;

	/**
	 * Retained traces that illustrate a subject.
	 *
	 * @param string $subject_type transaction|http_endpoint|http_host.
	 * @param string $subject      Subject key.
	 * @param int    $limit        Maximum ids.
	 * @return string[]
	 */
	public function traces_for( string $subject_type, string $subject, int $limit = 5 ): array;

	/**
	 * Autoloaded options: total bytes, count and largest names (no values).
	 *
	 * @return array{bytes: int, count: int, top: array<string, int>}|null
	 */
	public function autoload(): ?array;

	/**
	 * PHP memory_limit in bytes (0 = unlimited/unknown).
	 */
	public function memory_limit(): int;

	/**
	 * Compute once per dataset (shared derived data between rules).
	 *
	 * @param string   $key     Key.
	 * @param callable $compute Producer.
	 * @return mixed
	 */
	public function memo( string $key, callable $compute );
}
