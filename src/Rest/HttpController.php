<?php
/**
 * External services endpoints.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Rest;

use LatencyPilot\Meta;

/**
 * GET /http/services, /http/services/detail, /http/components.
 */
final class HttpController extends RestController {

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		$order = array( 'total_time', 'count', 'avg', 'error_rate', 'errors', 'max', 'name' );
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/http/services',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'services' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array_merge( self::range_args(), self::paging_args( $order ) ),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/http/services/detail',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'detail' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array_merge(
					self::range_args(),
					array(
						'host' => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 191,
							'pattern'   => '^[A-Za-z0-9.\-\[\]:()]+$',
						),
					)
				),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/http/components',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'components' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array_merge( self::range_args(), self::paging_args( $order ) ),
			)
		);
	}

	/**
	 * Hosts ranked.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function services( \WP_REST_Request $request ): \WP_REST_Response {
		$this->refresh();
		$range   = $this->range( $request );
		$metrics = $this->metrics( $request );
		$list    = $metrics->ranked( $range, 'http_host', null, (string) $request->get_param( 'orderby' ), (string) $request->get_param( 'order' ), (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ) );
		foreach ( $list['items'] as &$item ) {
			$item['host'] = $item['key'];
			unset( $item['key'] );
		}
		unset( $item );
		return new \WP_REST_Response(
			array(
				'total'     => $list['total'],
				'items'     => $list['items'],
				'totals'    => $metrics->summary( $range, 'http_all', '*' )->stats( $range->seconds() ),
				'series'    => $metrics->series( $range, 'http_all', '*' ),
				'freshness' => self::freshness(),
			)
		);
	}

	/**
	 * One host.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function detail( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$this->refresh();
		$range     = $this->range( $request );
		$host      = (string) $request->get_param( 'host' );
		$metrics   = $this->metrics( $request );
		$endpoints = $metrics->ranked( $range, 'http_endpoint', $wpdb->esc_like( $host . '|' ) . '%', 'total_time', 'desc', 1, 50 );
		foreach ( $endpoints['items'] as &$item ) {
			$item['endpoint'] = substr( (string) $item['key'], strlen( $host ) + 1 );
			unset( $item['key'] );
		}
		unset( $item );

		return new \WP_REST_Response(
			array_merge(
				array(
					'host'      => $host,
					'totals'    => $metrics->summary( $range, 'http_host', $host )->stats( $range->seconds() ),
					'previous'  => $metrics->summary( $range->previous(), 'http_host', $host, null, $range->bucket_size( $this->config ) )->stats( $range->seconds() ),
					'series'    => $metrics->series( $range, 'http_host', $host ),
					'endpoints' => $endpoints['items'],
				),
				$this->raw( $request )->host_breakdown( $range, $host ),
				array( 'freshness' => self::freshness() )
			)
		);
	}

	/**
	 * Initiating components ranked.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function components( \WP_REST_Request $request ): \WP_REST_Response {
		$this->refresh();
		$range = $this->range( $request );
		$list  = $this->metrics( $request )->ranked( $range, 'http_component', null, (string) $request->get_param( 'orderby' ), (string) $request->get_param( 'order' ), (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ) );
		foreach ( $list['items'] as &$item ) {
			$item['component'] = $item['key'];
			unset( $item['key'] );
		}
		unset( $item );
		return new \WP_REST_Response( $list );
	}
}
