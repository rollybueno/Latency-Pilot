<?php
/**
 * Shared REST helpers.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Rest;

use LatencyPilot\Aggregation\Aggregator;
use LatencyPilot\Capabilities;
use LatencyPilot\Config;
use LatencyPilot\Meta;
use LatencyPilot\Query\MetricsQuery;
use LatencyPilot\Query\RawQuery;
use LatencyPilot\Query\TimeRange;
use LatencyPilot\Storage\State;

/**
 * Base controller: permission callbacks, common arguments, scoping.
 */
abstract class RestController {

	/**
	 * Constructor.
	 *
	 * @param Config $config Settings.
	 */
	public function __construct( protected Config $config ) {
	}

	/**
	 * Register routes.
	 */
	abstract public function register_routes(): void;

	/**
	 * View permission.
	 */
	public function can_view(): bool {
		if ( is_multisite() && ! is_super_admin() && ! $this->config->bool( 'allow_site_dashboards' ) ) {
			return false;
		}
		return current_user_can( Meta::CAP_VIEW );
	}

	/**
	 * Manage permission.
	 */
	public function can_manage(): bool {
		if ( is_multisite() && ! is_super_admin() ) {
			return false;
		}
		return current_user_can( Meta::CAP_MANAGE );
	}

	/**
	 * Range arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected static function range_args(): array {
		return array(
			'range'   => array(
				'type'    => 'string',
				'enum'    => array_keys( TimeRange::PRESETS ),
				'default' => '24h',
			),
			'from'    => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'to'      => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'blog_id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
	}

	/**
	 * Paging arguments.
	 *
	 * @param string[] $orderby Allowed order keys.
	 * @return array<string, array<string, mixed>>
	 */
	protected static function paging_args( array $orderby ): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 25,
			),
			'orderby'  => array(
				'type'    => 'string',
				'enum'    => $orderby,
				'default' => $orderby[0],
			),
			'order'    => array(
				'type'    => 'string',
				'enum'    => array( 'asc', 'desc' ),
				'default' => 'desc',
			),
		);
	}

	/**
	 * Time range from a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	protected function range( \WP_REST_Request $request ): TimeRange {
		$from = $request->get_param( 'from' );
		$to   = $request->get_param( 'to' );
		return TimeRange::create( (string) $request->get_param( 'range' ), null === $from ? null : (int) $from, null === $to ? null : (int) $to );
	}

	/**
	 * Blog scope: the user's visible blogs, optionally narrowed by blog_id.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return list<int>|null
	 */
	protected function blogs( \WP_REST_Request $request ): ?array {
		$visible = Capabilities::visible_blogs();
		$blog    = $request->get_param( 'blog_id' );
		if ( null !== $blog ) {
			$blog = (int) $blog;
			return null === $visible || in_array( $blog, $visible, true ) ? array( $blog ) : array();
		}
		return $visible;
	}

	/**
	 * Metrics read model.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	protected function metrics( \WP_REST_Request $request ): MetricsQuery {
		return new MetricsQuery( $this->config, $this->blogs( $request ) );
	}

	/**
	 * Raw read model.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	protected function raw( \WP_REST_Request $request ): RawQuery {
		return new RawQuery( $this->blogs( $request ) );
	}

	/**
	 * Run a short aggregation pass when rollups are stale (admin requests
	 * only; complements WP-Cron and `wp latency-pilot aggregate`).
	 */
	protected function refresh(): void {
		$last = (int) State::load()->get( 'last_aggregate_ms' );
		if ( (int) floor( microtime( true ) * 1000 ) - $last > 60000 ) {
			try {
				( new Aggregator( $this->config ) )->run( 3000 );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
	}

	/**
	 * Freshness metadata for responses.
	 *
	 * @return array<string, int>
	 */
	protected static function freshness(): array {
		return array( 'aggregated_through_ms' => (int) State::load()->get( 'last_aggregate_ms' ) );
	}
}
