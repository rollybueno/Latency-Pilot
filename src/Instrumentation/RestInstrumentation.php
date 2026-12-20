<?php
/**
 * REST API handler instrumentation.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Instrumentation;

use LatencyPilot\Attribution\CallbackInspector;
use LatencyPilot\Collector\Collector;
use LatencyPilot\Normalizer\RouteNormalizer;

/**
 * Brackets the matched handler with rest_request_before_callbacks and
 * rest_request_after_callbacks, so its duration (including the permission
 * callback) is measured and its execution confirmed.
 */
final class RestInstrumentation {

	/**
	 * Open handler spans (nested internal requests are possible).
	 *
	 * @var list<array{span: int, handler: mixed, method: string}>
	 */
	private array $open = array();

	/**
	 * First handler seen (owns the transaction).
	 *
	 * @var mixed
	 */
	private $primary_handler = null;

	/**
	 * Path of the first request seen, for route matching when dispatch did not run.
	 *
	 * @var string
	 */
	private string $primary_path = '';

	/**
	 * Constructor.
	 *
	 * @param Collector         $collector Collector.
	 * @param CallbackInspector $inspector Inspector.
	 */
	public function __construct( private Collector $collector, private CallbackInspector $inspector ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_filter( 'rest_request_before_callbacks', array( $this, 'before' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_dispatch_request', array( $this, 'dispatch' ), PHP_INT_MAX, 4 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'after' ), PHP_INT_MIN, 3 );
		$this->collector->on_finalize( array( $this, 'finalize' ) );
	}

	/**
	 * Handler about to run.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function before( $response, $handler, $request ) {
		if ( ! $this->collector->active() ) {
			return $response;
		}
		try {
			$path   = $request instanceof \WP_REST_Request ? (string) $request->get_route() : '';
			$method = $request instanceof \WP_REST_Request ? (string) $request->get_method() : '';
			if ( null === $this->primary_handler ) {
				$this->primary_handler = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
				$this->primary_path    = $path;
			}
			$span         = $this->collector->transaction()->start_span( 'rest', $method . ' (route pending)', '', array( 'includes' => 'permission_callback + callback' ) );
			$this->open[] = array(
				'span'    => $span,
				'handler' => is_array( $handler ) ? ( $handler['callback'] ?? null ) : null,
				'method'  => $method,
			);
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
		return $response;
	}

	/**
	 * Matched route pattern becomes known.
	 *
	 * @param mixed  $result  Dispatch result.
	 * @param mixed  $request Request.
	 * @param string $route   Route pattern.
	 * @param mixed  $handler Handler.
	 * @return mixed
	 */
	public function dispatch( $result, $request, $route, $handler ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		if ( ! $this->collector->active() ) {
			return $result;
		}
		try {
			$signals = $this->collector->transaction()->signals;
			if ( '' === $signals->rest_route ) {
				$signals->rest_route = (string) $route;
			}
			if ( $this->open ) {
				$top  = $this->open[ count( $this->open ) - 1 ];
				$span = $this->collector->transaction()->spans->get( $top['span'] );
				if ( $span ) {
					$span->name = $top['method'] . ' ' . RouteNormalizer::normalize( (string) $route );
				}
			}
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
		return $result;
	}

	/**
	 * Handler finished.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function after( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		if ( ! $this->collector->active() || ! $this->open ) {
			return $response;
		}
		try {
			$top    = array_pop( $this->open );
			$status = 0;
			if ( $response instanceof \WP_HTTP_Response ) {
				$status = $response->get_status();
			} elseif ( $response instanceof \WP_Error ) {
				$data   = $response->get_error_data();
				$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
			}
			$callback = $this->inspector->describe( $top['handler'] );
			$span     = $this->collector->transaction()->spans->get( $top['span'] );
			if ( $span ) {
				$span->component = $callback['component'];
			}
			$this->collector->transaction()->end_span(
				$top['span'],
				array(
					'status'   => $status,
					'callback' => $callback['callback'],
					'executed' => true,
				)
			);
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
		return $response;
	}

	/**
	 * Resolve owning component and the route of denied requests.
	 */
	public function finalize(): void {
		$txn = $this->collector->transaction();
		if ( null !== $this->primary_handler ) {
			$txn->component = $this->inspector->describe( $this->primary_handler )['component'];
		}
		if ( '' === $txn->signals->rest_route && '' !== $this->primary_path ) {
			$txn->signals->rest_route = self::match_route( $this->primary_path );
		}
	}

	/**
	 * Find the registered route pattern for a path (only for requests whose
	 * dispatch never ran, e.g. permission denied).
	 *
	 * @param string $path Request route.
	 */
	public static function match_route( string $path ): string {
		if ( ! function_exists( 'rest_get_server' ) ) {
			return '';
		}
		foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
			if ( preg_match( '@^' . $route . '$@i', $path ) ) {
				return (string) $route;
			}
		}
		return '';
	}
}
