<?php
/**
 * Runtime signals gathered by instrumentation for classification.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Classification;

/**
 * Mutable bag filled during the request and read once at finalization.
 */
final class Signals {

	/**
	 * Request is an admin-ajax.php request.
	 *
	 * @var bool
	 */
	public bool $ajax = false;

	/**
	 * Request is a WP-Cron run.
	 *
	 * @var bool
	 */
	public bool $cron = false;

	/**
	 * Request is an XML-RPC request.
	 *
	 * @var bool
	 */
	public bool $xmlrpc = false;

	/**
	 * Request is a REST request (REST_REQUEST defined).
	 *
	 * @var bool
	 */
	public bool $rest = false;

	/**
	 * Request is inside wp-admin.
	 *
	 * @var bool
	 */
	public bool $admin = false;

	/**
	 * Matched REST route pattern, e.g. "/wp/v2/posts/(?P<id>[\d]+)".
	 *
	 * @var string
	 */
	public string $rest_route = '';

	/**
	 * Dispatched XML-RPC method.
	 *
	 * @var string
	 */
	public string $xmlrpc_method = '';

	/**
	 * Resolved WP-CLI command path.
	 *
	 * @var string
	 */
	public string $cli_command = '';

	/**
	 * Frontend view derived from the main query, e.g. "singular/product".
	 *
	 * @var string
	 */
	public string $frontend_view = '';

	/**
	 * Name set through the public API.
	 *
	 * @var string
	 */
	public string $custom_name = '';
}
