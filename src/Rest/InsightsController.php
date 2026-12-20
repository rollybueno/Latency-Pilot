<?php
/**
 * Performance Insights endpoints.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Rest;

use LatencyPilot\Classification\TransactionType;
use LatencyPilot\Insights\Engine;
use LatencyPilot\Insights\FindingStore;
use LatencyPilot\Insights\InsightsConfig;
use LatencyPilot\Insights\Presenter;
use LatencyPilot\Insights\RuleRegistry;
use LatencyPilot\Insights\Scoring;
use LatencyPilot\Meta;
use LatencyPilot\Storage\State;

/**
 * GET /insights, GET /insights/{id}, POST /insights/{id} (status),
 * POST /insights/run, GET|POST /insights/settings.
 *
 * Reading requires the view capability; changing status, running analysis
 * and settings require the manage capability. Cookie-authenticated requests
 * carry the REST nonce (verified by WordPress before these callbacks run).
 */
final class InsightsController extends RestController {

	private const CATEGORIES = array( 'external_http', 'database', 'transactions', 'components', 'scheduled_tasks' );

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/insights',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array_merge(
					self::range_args(),
					array(
						'status'    => array(
							'type'    => 'string',
							'enum'    => array_merge( array( 'open', 'all' ), FindingStore::STATUSES ),
							'default' => 'open',
						),
						'severity'  => array(
							'type' => 'string',
							'enum' => array_values( Scoring::LABELS ),
						),
						'category'  => array(
							'type' => 'string',
							'enum' => self::CATEGORIES,
						),
						'txn_type'  => array(
							'type' => 'string',
							'enum' => TransactionType::all(),
						),
						'component' => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'search'    => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'focus'     => array(
							'type' => 'string',
							'enum' => array( 'regressions', 'failures' ),
						),
						'page'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 25,
						),
					)
				),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/insights/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_view' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update_status' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'status' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( FindingStore::RESOLVED, FindingStore::DISMISSED, FindingStore::ACTIVE ),
						),
					),
				),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/insights/run',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'run' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			Meta::REST_NAMESPACE,
			'/insights/settings',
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
	}

	/**
	 * List findings.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		$store     = new FindingStore();
		$presenter = new Presenter( new RuleRegistry() );
		$severity  = array_search( (string) $request->get_param( 'severity' ), Scoring::LABELS, true );
		$range     = $this->range( $request );
		$result    = $store->query(
			array(
				'status'    => (string) $request->get_param( 'status' ),
				'severity'  => false === $severity ? null : (int) $severity,
				'category'  => $request->get_param( 'category' ),
				'txn_type'  => $request->get_param( 'txn_type' ),
				'component' => $request->get_param( 'component' ),
				'search'    => $request->get_param( 'search' ),
				'focus'     => $request->get_param( 'focus' ),
				'since_ms'  => $range->from * 1000,
			),
			$this->blogs( $request ),
			(int) $request->get_param( 'page' ),
			(int) $request->get_param( 'per_page' )
		);
		$last      = (array) State::load()->get( 'insights_last' );
		return new \WP_REST_Response(
			array(
				'enabled'  => (bool) InsightsConfig::load()->get( 'enabled' ),
				'counts'   => $store->counts( $this->blogs( $request ) ),
				'total'    => $result['total'],
				'items'    => array_map( static fn( array $row ): array => $presenter->present( $row ), $result['items'] ),
				'last_run' => array(
					'finished_ms' => (int) ( $last['finished_ms'] ?? 0 ),
					'status'      => (string) ( $last['status'] ?? '' ),
					'duration_ms' => (int) ( $last['duration_ms'] ?? 0 ),
					'rules'       => (int) ( $last['rules'] ?? 0 ),
					'skipped'     => count( (array) ( $last['skipped'] ?? array() ) ),
					'errors'      => count( (array) ( $last['errors'] ?? array() ) ),
					'coverage'    => (array) ( $last['coverage'] ?? array() ),
				),
				'next_run' => wp_next_scheduled( Meta::CRON_INSIGHTS ) ? (int) wp_next_scheduled( Meta::CRON_INSIGHTS ) : null,
			)
		);
	}

	/**
	 * One finding with evidence.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ) {
		$row = ( new FindingStore() )->get( (int) $request->get_param( 'id' ), $this->blogs( $request ) );
		if ( null === $row ) {
			return new \WP_Error( 'latency_pilot_not_found', __( 'Finding not found.', 'latency-pilot' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( ( new Presenter( new RuleRegistry() ) )->present( $row, true ) );
	}

	/**
	 * Resolve, dismiss or reopen.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_status( \WP_REST_Request $request ) {
		$store = new FindingStore();
		$id    = (int) $request->get_param( 'id' );
		if ( ! $store->set_status( $id, (string) $request->get_param( 'status' ), $this->blogs( $request ) ) ) {
			return new \WP_Error( 'latency_pilot_not_found', __( 'Finding not found.', 'latency-pilot' ), array( 'status' => 404 ) );
		}
		$row = $store->get( $id, $this->blogs( $request ) );
		return new \WP_REST_Response( ( new Presenter( new RuleRegistry() ) )->present( (array) $row, true ) );
	}

	/**
	 * Run analysis now.
	 */
	public function run(): \WP_REST_Response {
		return new \WP_REST_Response( Engine::create()->run( 20000 ) );
	}

	/**
	 * Settings and rule catalogue.
	 */
	public function get_settings(): \WP_REST_Response {
		$config = InsightsConfig::load();
		$values = (array) $config->get( 'thresholds' );
		$rules  = array();
		foreach ( ( new RuleRegistry() )->all() as $rule ) {
			$params = array();
			foreach ( $rule->params as $name => [ $default, $min, $max, $label ] ) {
				$key      = $rule->id . '.' . $name;
				$params[] = array(
					'key'     => $key,
					'label'   => $label,
					'default' => $default,
					'min'     => $min,
					'max'     => $max,
					'value'   => isset( $values[ $key ] ) ? max( $min, min( $max, (float) $values[ $key ] ) ) : $default,
				);
			}
			$rules[] = array(
				'id'       => $rule->id,
				'category' => $rule->category,
				'label'    => $rule->label,
				'enabled'  => $config->rule_enabled( $rule->id ),
				'requires' => $rule->requires,
				'params'   => $params,
			);
		}
		return new \WP_REST_Response(
			array(
				'settings' => $config->all(),
				'defaults' => InsightsConfig::defaults(),
				'rules'    => $rules,
			)
		);
	}

	/**
	 * Save settings (validated by InsightsConfig::sanitize()).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function update_settings( \WP_REST_Request $request ): \WP_REST_Response {
		$input = array_intersect_key( (array) $request->get_param( 'settings' ), InsightsConfig::defaults() );
		$saved = InsightsConfig::load()->save( $input );
		return new \WP_REST_Response( array( 'settings' => $saved->all() ) );
	}
}
