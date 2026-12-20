<?php
/**
 * Trace endpoints.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Rest;

use LatencyPilot\Classification\TransactionType;
use LatencyPilot\Meta;

/**
 * GET /traces, /traces/{trace_id}.
 */
final class TracesController extends RestController {

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/traces',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array_merge(
					self::range_args(),
					self::paging_args( array( 'started', 'duration' ) ),
					array(
						'type'   => array(
							'type' => 'string',
							'enum' => TransactionType::all(),
						),
						'name'   => array(
							'type'      => 'string',
							'maxLength' => 191,
						),
						'reason' => array(
							'type' => 'string',
							'enum' => array( 'slow', 'error', 'sampled', 'forced' ),
						),
					)
				),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/traces/(?P<trace_id>[0-9a-f]{32})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'show' ),
				'permission_callback' => array( $this, 'can_view' ),
			)
		);
	}

	/**
	 * List.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->raw( $request )->traces(
				$this->range( $request ),
				array(
					'type'   => $request->get_param( 'type' ),
					'name'   => $request->get_param( 'name' ),
					'reason' => $request->get_param( 'reason' ),
				),
				(string) $request->get_param( 'orderby' ),
				(int) $request->get_param( 'page' ),
				(int) $request->get_param( 'per_page' )
			)
		);
	}

	/**
	 * Detail.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ) {
		$trace = $this->raw( $request )->trace( (string) $request->get_param( 'trace_id' ) );
		if ( null === $trace ) {
			return new \WP_Error( 'latency_pilot_not_found', __( 'Trace not found or expired.', 'latency-pilot' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( $trace );
	}
}
