<?php
/**
 * Centralized identifiers. Rename the product here.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot;

/**
 * Names, slugs, keys and limits that must stay consistent across the plugin.
 */
final class Meta {

	public const NAME           = 'Latency Pilot';
	public const TAGLINE        = 'Application Performance Monitoring and Request Tracing';
	public const SLUG           = 'latency-pilot';
	public const VERSION        = '0.1.0';
	public const DB_VERSION     = 2;
	public const TABLE_PREFIX   = 'latency_pilot_';
	public const REST_NAMESPACE = 'latency-pilot/v1';
	public const KILL_SWITCH    = 'LATENCY_PILOT_DISABLED';

	public const OPTION_SETTINGS  = 'latency_pilot_settings';
	public const OPTION_STATE     = 'latency_pilot_state';
	public const OPTION_WATERMARK = 'latency_pilot_watermarks';

	public const CAP_VIEW   = 'latency_pilot_view';
	public const CAP_MANAGE = 'latency_pilot_manage';

	public const CRON_AGGREGATE         = 'latency_pilot_aggregate';
	public const CRON_RETENTION         = 'latency_pilot_retention';
	public const CRON_SCHEDULE          = 'latency_pilot_minute';
	public const CRON_INSIGHTS          = 'latency_pilot_insights';
	public const CRON_INSIGHTS_SCHEDULE = 'latency_pilot_quarter_hour';

	/**
	 * Request argument used to mark the plugin's own outbound HTTP calls.
	 */
	public const INTERNAL_HTTP_ARG = '_latency_pilot_internal';
}
