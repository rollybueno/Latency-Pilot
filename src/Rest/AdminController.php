<?php
/**
 * Deployments, settings, diagnostics and maintenance endpoints.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Rest;

use LatencyPilot\Aggregation\Aggregator;
use LatencyPilot\Config;
use LatencyPilot\Deployment\Deployments;
use LatencyPilot\Diagnostics\Environment;
use LatencyPilot\Meta;

/**
 * GET/POST /deployments, GET/POST /settings, GET /diagnostics, POST /maintenance/aggregate.
 */
final class AdminController extends RestController {

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/deployments',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'deployments' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => self::range_args(),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_deployment' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'label'       => array(
							'type'      => 'string',
							'required'  => true,
							'minLength' => 1,
							'maxLength' => 191,
						),
						'version'     => array(
							'type'      => 'string',
							'maxLength' => 64,
						),
						'commit_hash' => array(
							'type'    => 'string',
							'pattern' => '^[0-9a-fA-F]{0,64}$',
						),
						'source'      => array(
							'type'    => 'string',
							'enum'    => array( 'manual', 'pipeline' ),
							'default' => 'manual',
						),
					),
				),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'settings' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/diagnostics',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'diagnostics' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/maintenance/aggregate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'aggregate' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * List markers.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function deployments( \WP_REST_Request $request ): \WP_REST_Response {
		$range = $this->range( $request );
		return new \WP_REST_Response( array( 'items' => Deployments::in_range( $range->from, $range->to, $this->blogs( $request ), 500 ) ) );
	}

	/**
	 * Add a marker.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_deployment( \WP_REST_Request $request ) {
		try {
			$id = Deployments::record(
				array(
					'source'      => (string) $request->get_param( 'source' ),
					'label'       => (string) $request->get_param( 'label' ),
					'version_to'  => (string) $request->get_param( 'version' ),
					'commit_hash' => (string) $request->get_param( 'commit_hash' ),
				)
			);
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'latency_pilot_write_failed', __( 'Could not record the deployment.', 'latency-pilot' ), array( 'status' => 500 ) );
		}
		return new \WP_REST_Response( array( 'id' => $id ), 201 );
	}

	/**
	 * Settings with defaults.
	 */
	public function get_settings(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'settings'          => $this->config->all(),
				'defaults'          => Config::defaults(),
				'kill_switch'       => defined( Meta::KILL_SWITCH ) && constant( Meta::KILL_SWITCH ),
				'kill_switch_const' => Meta::KILL_SWITCH,
			)
		);
	}

	/**
	 * Save settings (validated and clamped by Config::sanitize()).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function update_settings( \WP_REST_Request $request ): \WP_REST_Response {
		$input        = (array) $request->get_param( 'settings' );
		$known        = array_intersect_key( $input, Config::defaults() );
		$this->config = $this->config->save( $known );
		return new \WP_REST_Response( array( 'settings' => $this->config->all() ) );
	}

	/**
	 * Diagnostics report.
	 */
	public function diagnostics(): \WP_REST_Response {
		return new \WP_REST_Response( Environment::report( $this->config ) );
	}

	/**
	 * Aggregate now.
	 */
	public function aggregate(): \WP_REST_Response {
		return new \WP_REST_Response( ( new Aggregator( $this->config ) )->run( 10000 ) );
	}
}
