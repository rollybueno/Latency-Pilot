<?php
/**
 * Table names.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Storage;

use LatencyPilot\Meta;

/**
 * Network-wide table names (base prefix + latency_pilot_).
 */
final class Tables {

	public const TRANSACTIONS = 'transactions';
	public const SPANS        = 'spans';
	public const HTTP_CALLS   = 'http_calls';
	public const METRICS      = 'metrics';
	public const SERVICES     = 'external_services';
	public const DEPLOYMENTS  = 'deployments';
	public const FINDINGS     = 'findings';

	/**
	 * Fully qualified table name.
	 *
	 * @param string $table One of the constants.
	 */
	public static function name( string $table ): string {
		global $wpdb;
		return $wpdb->base_prefix . Meta::TABLE_PREFIX . $table;
	}

	/**
	 * All table short names.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::TRANSACTIONS, self::SPANS, self::HTTP_CALLS, self::METRICS, self::SERVICES, self::DEPLOYMENTS, self::FINDINGS );
	}
}
