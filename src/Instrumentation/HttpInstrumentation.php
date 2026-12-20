<?php
/**
 * WordPress HTTP API instrumentation.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Instrumentation;

use LatencyPilot\Attribution\StackTrace;
use LatencyPilot\Collector\Collector;
use LatencyPilot\Meta;
use LatencyPilot\Normalizer\UrlNormalizer;

/**
 * Measures calls made through WP_Http (wp_remote_*, download_url, …).
 *
 * Timing starts in `http_request_args` (last priority) and ends in
 * `http_api_debug` (first priority), or in `pre_http_request` when a filter
 * short-circuits the call. Direct cURL, Guzzle and SDK clients bypass WP_Http
 * and are not covered.
 */
final class HttpInstrumentation {

	/**
	 * In-flight calls (LIFO; nested calls are possible from filters).
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $pending = array();

	/**
	 * Calls per method+host+endpoint in this transaction.
	 *
	 * @var array<string, int>
	 */
	private array $seen = array();

	/**
	 * Constructor.
	 *
	 * @param Collector $collector Collector.
	 */
	public function __construct( private Collector $collector ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_filter( 'http_request_args', array( $this, 'on_request_args' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_http_request', array( $this, 'on_pre_http_request' ), PHP_INT_MAX, 3 );
		add_action( 'http_api_debug', array( $this, 'on_http_api_debug' ), PHP_INT_MIN, 5 );
		$this->collector->on_finalize( array( $this, 'finalize' ) );
	}

	/**
	 * Start timing.
	 *
	 * @param mixed  $args Request args.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function on_request_args( $args, $url ) {
		if ( ! $this->collector->active() || ! is_array( $args ) || ! empty( $args[ Meta::INTERNAL_HTTP_ARG ] ) ) {
			return $args;
		}
		try {
			$this->start( (string) $url, $args );
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
		return $args;
	}

	/**
	 * Detect short-circuited requests.
	 *
	 * @param mixed  $pre  Preempted response or false.
	 * @param mixed  $args Args.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function on_pre_http_request( $pre, $args, $url ) {
		if ( false === $pre || ! $this->collector->active() ) {
			return $pre;
		}
		try {
			$this->complete( (string) $url, $pre, true );
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
		return $pre;
	}

	/**
	 * Completion.
	 *
	 * @param mixed  $response Response or WP_Error.
	 * @param string $context  Context.
	 * @param string $transport Transport class.
	 * @param mixed  $args     Args.
	 * @param string $url      URL.
	 */
	public function on_http_api_debug( $response, $context, $transport, $args, $url ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( 'response' !== $context || ! $this->collector->active() ) {
			return;
		}
		try {
			$this->complete( (string) $url, $response, false );
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
	}

	/**
	 * Close calls that never reached a completion hook.
	 */
	public function finalize(): void {
		while ( $this->pending ) {
			$call = array_pop( $this->pending );
			$this->record( $call, null, false, 'incomplete' );
		}
	}

	/**
	 * Begin a call.
	 *
	 * @param string              $url  URL.
	 * @param array<mixed, mixed> $args Args.
	 */
	private function start( string $url, array $args ): void {
		$txn    = $this->collector->transaction();
		$config = $this->collector->config();
		$parts  = UrlNormalizer::normalize( $url );
		$method = strtoupper( substr( (string) preg_replace( '/[^A-Za-z]/', '', (string) ( $args['method'] ?? 'GET' ) ), 0, 10 ) );
		$method = '' === $method ? 'GET' : $method;

		$stack = array(
			'frames'    => array(),
			'component' => 'unknown',
			'caller'    => '',
			'truncated' => false,
		);
		if ( $config->bool( 'capture_stack_traces' ) ) {
			$stack = StackTrace::capture( $this->collector->resolver(), max( 1, $config->int( 'max_stack_depth' ) ) );
		}

		$key                = $method . ' ' . $parts['host'] . $parts['endpoint'];
		$this->seen[ $key ] = ( $this->seen[ $key ] ?? 0 ) + 1;

		$meta = array(
			'method'   => $method,
			'host'     => $parts['host'],
			'endpoint' => $parts['endpoint'],
			'blocking' => ! isset( $args['blocking'] ) || (bool) $args['blocking'],
			'timeout'  => isset( $args['timeout'] ) ? (float) $args['timeout'] : null,
			'repeat'   => $this->seen[ $key ],
			'caller'   => $stack['caller'],
		);
		if ( $stack['frames'] ) {
			$meta['stack'] = $stack['frames'];
		}

		$span_id = $txn->start_span( 'http', $method . ' ' . $parts['host'] . $parts['endpoint'], $stack['component'], $meta );

		$this->pending[] = array(
			'url'       => $url,
			'span_id'   => $span_id,
			'start_us'  => $txn->clock->now_us(),
			'method'    => $method,
			'host'      => $parts['host'],
			'endpoint'  => $parts['endpoint'],
			'blocking'  => $meta['blocking'],
			'component' => $stack['component'],
			'caller'    => $stack['caller'],
		);
	}

	/**
	 * Finish the most recent in-flight call for a URL.
	 *
	 * @param string $url             URL.
	 * @param mixed  $response        Response.
	 * @param bool   $short_circuited Returned by pre_http_request.
	 */
	private function complete( string $url, $response, bool $short_circuited ): void {
		for ( $i = count( $this->pending ) - 1; $i >= 0; $i-- ) {
			if ( $this->pending[ $i ]['url'] === $url ) {
				$call = $this->pending[ $i ];
				array_splice( $this->pending, $i, 1 );
				$this->record( $call, $response, $short_circuited, null );
				return;
			}
		}
	}

	/**
	 * Store a finished call.
	 *
	 * @param array<string, mixed> $call            Pending call.
	 * @param mixed                $response        Response.
	 * @param bool                 $short_circuited Short-circuited.
	 * @param string|null          $forced_error    Error class override.
	 */
	private function record( array $call, $response, bool $short_circuited, ?string $forced_error ): void {
		$txn      = $this->collector->transaction();
		$now      = $txn->clock->now_us();
		$duration = max( 0, $now - (int) $call['start_us'] );

		[ $status, $error_class, $error_code ] = self::outcome( $response, (bool) $call['blocking'] );
		if ( null !== $forced_error ) {
			$error_class = $forced_error;
		}

		$txn->end_span(
			(int) $call['span_id'],
			array_filter(
				array(
					'status'          => $status,
					'error_class'     => $error_class,
					'error_code'      => $error_code,
					'short_circuited' => $short_circuited,
				),
				static fn( $v ): bool => '' !== $v && false !== $v && 0 !== $v
			)
		);

		if ( count( $txn->http_calls ) >= $this->collector->config()->int( 'max_http_calls' ) ) {
			++$txn->http_dropped;
			return;
		}
		$txn->http_calls[] = array(
			'start_us'        => (int) $call['start_us'],
			'duration_us'     => $duration,
			'method'          => $call['method'],
			'host'            => $call['host'],
			'endpoint'        => $call['endpoint'],
			'status'          => $status,
			'error_class'     => $error_class,
			'blocking'        => $call['blocking'],
			'short_circuited' => $short_circuited,
			'component'       => $call['component'],
			'caller'          => $call['caller'],
		);
	}

	/**
	 * Status, error class and error code of a response.
	 *
	 * @param mixed $response Response, WP_Error or null.
	 * @param bool  $blocking Blocking request.
	 * @return array{0: int, 1: string, 2: string}
	 */
	public static function outcome( $response, bool $blocking ): array {
		if ( $response instanceof \WP_Error ) {
			$code = (string) $response->get_error_code();
			return array( 0, self::classify_error( $code, (string) $response->get_error_message() ), substr( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $code ), 0, 40 ) );
		}
		if ( is_array( $response ) ) {
			$status = (int) ( $response['response']['code'] ?? 0 );
			if ( $status >= 500 ) {
				return array( $status, 'http_5xx', '' );
			}
			if ( $status >= 400 ) {
				return array( $status, 'http_4xx', '' );
			}
			return array( $status, ( 0 === $status && $blocking ) ? 'no_status' : '', '' );
		}
		return array( 0, null === $response ? '' : 'invalid_response', '' );
	}

	/**
	 * Map a WP_Error to an error class.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 */
	public static function classify_error( string $code, string $message ): string {
		if ( 'http_request_not_executed' === $code ) {
			return 'blocked';
		}
		if ( preg_match( '/cURL error 28|timed out|timeout/i', $message ) ) {
			return 'timeout';
		}
		if ( preg_match( '/cURL error 6\b|resolve host|getaddrinfo|name or service not known/i', $message ) ) {
			return 'dns';
		}
		if ( preg_match( '/cURL error 7\b|failed to connect|connection refused/i', $message ) ) {
			return 'connect';
		}
		if ( preg_match( '/cURL error (35|51|58|60|77)\b|SSL|certificate|TLS/i', $message ) ) {
			return 'tls';
		}
		if ( str_contains( $message, 'valid URL' ) ) {
			return 'invalid_url';
		}
		if ( preg_match( '/too many redirects/i', $message ) ) {
			return 'redirects';
		}
		return 'transport';
	}
}
