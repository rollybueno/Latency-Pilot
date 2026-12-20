<?php
/**
 * Overview and transaction metrics endpoints.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Rest;

use LatencyPilot\Classification\TransactionType;
use LatencyPilot\Deployment\Deployments;
use LatencyPilot\Meta;

/**
 * GET /overview, /transactions, /transactions/detail.
 */
final class MetricsController extends RestController {

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		$filters = array(
			'type'   => array(
				'type' => 'string',
				'enum' => TransactionType::all(),
			),
			'name'   => array(
				'type'      => 'string',
				'maxLength' => 191,
			),
			'method' => array(
				'type'    => 'string',
				'pattern' => '^[A-Z]{1,10}$',
			),
		);

		register_rest_route(
			Meta::REST_NAMESPACE,
			'/overview',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'overview' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array_merge( self::range_args(), $filters ),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/transactions',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'transactions' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array_merge(
					self::range_args(),
					self::paging_args( array( 'total_time', 'count', 'avg', 'error_rate', 'errors', 'max', 'name' ) ),
					$filters,
					array(
						'search' => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
					)
				),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/transactions/detail',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'detail' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array_merge(
					self::range_args(),
					array(
						'type' => array_merge( $filters['type'], array( 'required' => true ) ),
						'name' => array_merge( $filters['name'], array( 'required' => true ) ),
					)
				),
			)
		);
	}

	/**
	 * Resolve the dimension for filters.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{0: string, 1: string|null, 2: string|null}
	 */
	private function dimension( \WP_REST_Request $request ): array {
		global $wpdb;
		$type   = (string) $request->get_param( 'type' );
		$name   = (string) $request->get_param( 'name' );
		$method = (string) $request->get_param( 'method' );
		if ( '' !== $type && '' !== $name ) {
			return array( 'txn', $type . '|' . $name, null );
		}
		if ( '' !== $method ) {
			$like = ( '' !== $type ? $wpdb->esc_like( $type . '|' . $method . ' ' ) : '%' . $wpdb->esc_like( '|' . $method . ' ' ) ) . '%';
			return array( 'txn', null, $like );
		}
		if ( '' !== $type ) {
			return array( 'type', $type, null );
		}
		return array( 'all', '*', null );
	}

	/**
	 * Overview.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function overview( \WP_REST_Request $request ): \WP_REST_Response {
		$this->refresh();
		$range                = $this->range( $request );
		$metrics              = $this->metrics( $request );
		[ $dim, $key, $like ] = $this->dimension( $request );

		$current  = $metrics->summary( $range, $dim, $key, $like );
		$previous = $metrics->summary( $range->previous(), $dim, $key, $like, $range->bucket_size( $this->config ) );
		$http     = $metrics->summary( $range, 'http_all', '*' );

		return new \WP_REST_Response(
			array(
				'range'       => array(
					'from' => $range->from,
					'to'   => $range->to,
				),
				'totals'      => $current->stats( $range->seconds() ),
				'previous'    => $previous->stats( $range->seconds() ),
				'series'      => $metrics->series( $range, $dim, $key, $like ),
				'http'        => $http->stats( $range->seconds() ),
				'deployments' => Deployments::in_range( $range->from, $range->to, $this->blogs( $request ), 50 ),
				'settings'    => array(
					'sample_rate'       => $this->config->float( 'sample_rate' ),
					'slow_threshold_ms' => $this->config->int( 'slow_threshold_ms' ),
				),
				'freshness'   => self::freshness(),
			)
		);
	}

	/**
	 * Transactions list.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function transactions( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$this->refresh();
		$range  = $this->range( $request );
		$type   = (string) $request->get_param( 'type' );
		$method = (string) $request->get_param( 'method' );
		$search = trim( (string) $request->get_param( 'search' ) );

		$like  = ( '' !== $type ? $wpdb->esc_like( $type . '|' ) : '%|' );
		$like .= '' !== $method ? $wpdb->esc_like( $method . ' ' ) : '';
		$like .= '%';
		if ( '' !== $search ) {
			$like .= $wpdb->esc_like( $search ) . '%';
		}
		$result     = $this->metrics( $request )->ranked(
			$range,
			'txn',
			'%|%' === $like ? null : $like,
			(string) $request->get_param( 'orderby' ),
			(string) $request->get_param( 'order' ),
			(int) $request->get_param( 'page' ),
			(int) $request->get_param( 'per_page' )
		);
		$total_time = $this->metrics( $request )->summary( $range, 'all', '*' )->sum_us;
		foreach ( $result['items'] as &$item ) {
			[ $item['type'], $item['name'] ] = array_pad( explode( '|', (string) $item['key'], 2 ), 2, '' );
			$item['time_share']              = $total_time > 0 ? round( ( (float) $item['total_ms'] * 1000 ) / $total_time, 4 ) : null;
			unset( $item['key'] );
		}
		unset( $item );

		return new \WP_REST_Response(
			array(
				'total'     => $result['total'],
				'items'     => $result['items'],
				'freshness' => self::freshness(),
			)
		);
	}

	/**
	 * One transaction group.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function detail( \WP_REST_Request $request ): \WP_REST_Response {
		$this->refresh();
		$range   = $this->range( $request );
		$type    = (string) $request->get_param( 'type' );
		$name    = (string) $request->get_param( 'name' );
		$key     = $type . '|' . $name;
		$metrics = $this->metrics( $request );
		$raw     = $this->raw( $request );

		return new \WP_REST_Response(
			array(
				'type'        => $type,
				'name'        => $name,
				'totals'      => $metrics->summary( $range, 'txn', $key )->stats( $range->seconds() ),
				'previous'    => $metrics->summary( $range->previous(), 'txn', $key, null, $range->bucket_size( $this->config ) )->stats( $range->seconds() ),
				'series'      => $metrics->series( $range, 'txn', $key ),
				'traces'      => $raw->traces(
					$range,
					array(
						'type' => $type,
						'name' => $name,
					),
					'started',
					1,
					20
				),
				'slowest'     => $raw->traces(
					$range,
					array(
						'type' => $type,
						'name' => $name,
					),
					'duration',
					1,
					5
				),
				'http'        => $raw->http_for_transaction( $range, $type, $name ),
				'deployments' => Deployments::in_range( $range->from, $range->to, $this->blogs( $request ), 50 ),
				'freshness'   => self::freshness(),
			)
		);
	}
}
