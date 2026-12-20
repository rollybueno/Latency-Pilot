<?php
/**
 * External HTTP diagnostic rules.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights\Rules;

use LatencyPilot\Aggregation\MetricAccumulator;
use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Insights\Dataset;
use LatencyPilot\Insights\Observation;
use LatencyPilot\Insights\Rule;
use LatencyPilot\Insights\RuleKit;
use LatencyPilot\Insights\Scoring;
use LatencyPilot\Insights\Thresholds;

/**
 * Rules over outbound calls made through the WordPress HTTP API.
 */
final class HttpRules {

	public const SAMPLE = 2000;

	private const TRANSPORT = array( 'timeout', 'connect', 'dns', 'tls', 'transport', 'redirects', 'no_status', 'incomplete', 'invalid_response' );

	/**
	 * Rule definitions.
	 *
	 * @return list<Rule>
	 */
	public static function rules(): array {
		return array(
			new Rule(
				'http.slow_dependency',
				'external_http',
				__( 'Slow external endpoint', 'latency-pilot' ),
				array( 'p95_ms' => array( 1000, 50, 60000, __( 'P95 latency threshold (ms)', 'latency-pilot' ) ) ),
				array( self::class, 'slow_dependency' ),
				array( self::class, 'present_slow_dependency' )
			),
			new Rule(
				'http.transport_failures',
				'external_http',
				__( 'Timeouts and connection failures', 'latency-pilot' ),
				array(
					'rate'         => array( 0.05, 0.001, 1, __( 'Failure rate threshold', 'latency-pilot' ) ),
					'min_failures' => array( 5, 1, 10000, __( 'Minimum failures', 'latency-pilot' ) ),
				),
				array( self::class, 'transport_failures' ),
				array( self::class, 'present_transport_failures' )
			),
			new Rule(
				'http.error_responses',
				'external_http',
				__( 'Recurring 429 and 5xx responses', 'latency-pilot' ),
				array(
					'rate'         => array( 0.05, 0.001, 1, __( 'Error response rate threshold', 'latency-pilot' ) ),
					'min_failures' => array( 5, 1, 10000, __( 'Minimum error responses', 'latency-pilot' ) ),
				),
				array( self::class, 'error_responses' ),
				array( self::class, 'present_error_responses' )
			),
			new Rule(
				'http.repeated_in_transaction',
				'external_http',
				__( 'Repeated identical requests in one transaction', 'latency-pilot' ),
				array(
					'per_txn'  => array( 2, 1.5, 100, __( 'Calls per transaction threshold', 'latency-pilot' ) ),
					'min_txns' => array( 5, 1, 10000, __( 'Minimum affected transactions', 'latency-pilot' ) ),
					'sample'   => array( self::SAMPLE, 500, 20000, __( 'Recent calls analysed', 'latency-pilot' ) ),
				),
				array( self::class, 'repeated' ),
				array( self::class, 'present_repeated' )
			),
			new Rule(
				'http.excessive_calls',
				'external_http',
				__( 'Excessive outbound requests per transaction', 'latency-pilot' ),
				array( 'per_request' => array( 10, 2, 1000, __( 'Average calls per request threshold', 'latency-pilot' ) ) ),
				array( self::class, 'excessive' ),
				array( self::class, 'present_excessive' )
			),
			new Rule(
				'http.blocking_share',
				'external_http',
				__( 'Synchronous external waits dominate transaction time', 'latency-pilot' ),
				array(
					'share'  => array( 0.3, 0.05, 1, __( 'Share of transaction time threshold', 'latency-pilot' ) ),
					'min_ms' => array( 100, 1, 60000, __( 'Minimum average wait (ms)', 'latency-pilot' ) ),
				),
				array( self::class, 'blocking_share' ),
				array( self::class, 'present_blocking_share' )
			),
			new Rule(
				'http.cumulative_wait',
				'external_http',
				__( 'High cumulative waiting time on an external service', 'latency-pilot' ),
				array( 'minutes_per_day' => array( 10, 0.1, 100000, __( 'Waiting time per day threshold (minutes)', 'latency-pilot' ) ) ),
				array( self::class, 'cumulative_wait' ),
				array( self::class, 'present_cumulative_wait' )
			),
			new Rule(
				'http.latency_regression',
				'external_http',
				__( 'External service latency increased', 'latency-pilot' ),
				array(
					'increase' => array( 0.5, 0.1, 100, __( 'Minimum relative P95 increase', 'latency-pilot' ) ),
					'min_ms'   => array( 100, 1, 60000, __( 'Minimum absolute P95 increase (ms)', 'latency-pilot' ) ),
				),
				array( self::class, 'latency_regression' ),
				array( self::class, 'present_latency_regression' )
			),
			new Rule(
				'http.failure_regression',
				'external_http',
				__( 'External service failure rate increased', 'latency-pilot' ),
				array( 'min_increase' => array( 0.05, 0.005, 1, __( 'Minimum absolute failure-rate increase', 'latency-pilot' ) ) ),
				array( self::class, 'failure_regression' ),
				array( self::class, 'present_failure_regression' )
			),
		);
	}

	/**
	 * Most frequent initiating component of an endpoint in the recent sample.
	 *
	 * @param Dataset $data    Data.
	 * @param string  $host    Host.
	 * @param string  $method  Method ('' = any).
	 * @param string  $path    Endpoint ('' = any).
	 * @return array{0: string, 1: string, 2: string} component, attribution, caller
	 */
	private static function initiator( Dataset $data, string $host, string $method = '', string $path = '' ): array {
		$counts  = array();
		$callers = array();
		foreach ( $data->recent_http_calls( self::SAMPLE ) as $c ) {
			if ( $c['host'] !== $host || ( '' !== $method && $c['method'] !== $method ) || ( '' !== $path && $c['endpoint'] !== $path ) ) {
				continue;
			}
			$comp             = '' !== (string) $c['component'] ? (string) $c['component'] : 'unknown';
			$counts[ $comp ]  = ( $counts[ $comp ] ?? 0 ) + 1;
			$callers[ $comp ] = $callers[ $comp ] ?? (string) $c['caller'];
		}
		if ( ! $counts ) {
			return array( '', Observation::ATTR_UNKNOWN, '' );
		}
		arsort( $counts );
		$top   = (string) array_key_first( $counts );
		$share = $counts[ $top ] / array_sum( $counts );
		if ( ComponentResolver::is_extension( $top ) ) {
			return array( $top, $share >= 0.8 ? Observation::ATTR_DIRECT : Observation::ATTR_INDIRECT, $callers[ $top ] );
		}
		return array( $top, 'core' === $top ? Observation::ATTR_INDIRECT : Observation::ATTR_UNKNOWN, $callers[ $top ] );
	}

	/**
	 * Split "host|METHOD path".
	 *
	 * @param string $key Key.
	 * @return array{0: string, 1: string, 2: string}
	 */
	private static function endpoint( string $key ): array {
		$parts             = explode( '|', $key, 2 );
		[ $method, $path ] = array_pad( explode( ' ', $parts[1] ?? '', 2 ), 2, '' );
		return array( $parts[0], $method, $path );
	}

	/**
	 * Slow endpoints.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function slow_dependency( Dataset $data, Thresholds $t ): array {
		$out = array();
		foreach ( $data->groups( 'http_endpoint' ) as $key => $acc ) {
			$s = $acc->stats( $data->window()->seconds() );
			if ( $acc->samples < $t->min_samples || null === $s['p95_ms'] || $s['p95_ms'] < $t->get( 'p95_ms' ) ) {
				continue;
			}
			[ $host, $method, $path ]             = self::endpoint( (string) $key );
			[ $component, $attribution, $caller ] = self::initiator( $data, $host, $method, $path );
			$impact                               = $acc->sum_us / 1000;
			$out[]                                = new Observation(
				'http.slow_dependency',
				'http_endpoint',
				(string) $key,
				Scoring::severity( $s['p95_ms'] / $t->get( 'p95_ms' ), RuleKit::per_day( $impact, $data ) ),
				Scoring::confidence( $acc->samples, $t->min_samples, $attribution ),
				array(
					'host'         => $host,
					'method'       => $method,
					'endpoint'     => $path,
					'p50_ms'       => $s['p50_ms'],
					'p95_ms'       => $s['p95_ms'],
					'max_ms'       => $s['max_ms'],
					'avg_ms'       => $s['avg_ms'],
					'calls'        => $s['count'],
					'threshold_ms' => $t->get( 'p95_ms' ),
					'caller'       => $caller,
				),
				$acc->count,
				$acc->samples,
				$impact,
				$component,
				$attribution,
				'',
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Present slow endpoint.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_slow_dependency( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: 1: method, 2: host, 3: path */
			'title'     => sprintf( __( 'Slow external endpoint: %1$s %2$s%3$s', 'latency-pilot' ), $m['method'], $m['host'], $m['endpoint'] ),
			/* translators: 1: P95, 2: threshold, 3: median */
			'what'      => sprintf( __( 'Outbound calls to this endpoint have a P95 latency of %1$s (threshold %2$s; median %3$s). Each blocking call makes the PHP request wait for the full duration.', 'latency-pilot' ), RuleKit::ms( (float) $m['p95_ms'] ), RuleKit::ms( (float) $m['threshold_ms'] ), RuleKit::ms( (float) $m['p50_ms'] ) ),
			'verified'  => array(
				/* translators: %s: max duration */
				sprintf( __( 'Measured from the WordPress HTTP API timing of each call; slowest observed call took %s.', 'latency-pilot' ), RuleKit::ms( (float) $m['max_ms'] ) ),
			),
			'suspected' => array( __( 'The latency originates at the remote service or the network path to it; Latency Pilot cannot see inside the remote service.', 'latency-pilot' ) ),
			'next'      => array(
				__( 'Check whether the call must happen during the page request. If not, move it to a background job (WP-Cron or Action Scheduler).', 'latency-pilot' ),
				__( 'If the response is identical for all visitors and safe to reuse, consider caching it with an expiry that matches how often the data changes. Do not cache user-specific, authenticated or write (POST/PUT/DELETE) responses.', 'latency-pilot' ),
				__( 'Review the request timeout: a shorter, explicit timeout limits how long a slow provider can block your pages.', 'latency-pilot' ),
				__( 'Check the provider’s status page or support for known performance issues.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Outcome counts per endpoint from the http_outcome rollup.
	 *
	 * @param Dataset $data Data.
	 * @return array<string, array{total: float, samples: int, outcomes: array<string, float>, sum_us: float}>
	 */
	private static function outcomes( Dataset $data ): array {
		$out = array();
		foreach ( $data->groups( 'http_outcome' ) as $key => $acc ) {
			$pos                                      = strrpos( (string) $key, '|' );
			$endpoint                                 = substr( (string) $key, 0, (int) $pos );
			$outcome                                  = substr( (string) $key, (int) $pos + 1 );
			$out[ $endpoint ]['total']                = ( $out[ $endpoint ]['total'] ?? 0 ) + $acc->count;
			$out[ $endpoint ]['samples']              = ( $out[ $endpoint ]['samples'] ?? 0 ) + $acc->samples;
			$out[ $endpoint ]['sum_us']               = ( $out[ $endpoint ]['sum_us'] ?? 0 ) + $acc->sum_us;
			$out[ $endpoint ]['outcomes'][ $outcome ] = ( $out[ $endpoint ]['outcomes'][ $outcome ] ?? 0 ) + $acc->count;
		}
		return $out;
	}

	/**
	 * Failure observation helper.
	 *
	 * @param string     $rule     Rule id.
	 * @param Dataset    $data     Data.
	 * @param Thresholds $t        Thresholds.
	 * @param string[]   $classes  Outcome classes counted.
	 * @return list<Observation>
	 */
	private static function failures( string $rule, Dataset $data, Thresholds $t, array $classes ): array {
		$out = array();
		foreach ( self::outcomes( $data ) as $key => $o ) {
			$failed   = 0.0;
			$by_class = array();
			foreach ( $o['outcomes'] as $class => $n ) {
				if ( in_array( (string) $class, $classes, true ) ) {
					$failed            += $n;
					$by_class[ $class ] = round( $n, 1 );
				}
			}
			$rate = $o['total'] > 0 ? $failed / $o['total'] : 0.0;
			if ( $failed < $t->get( 'min_failures' ) || $rate < $t->get( 'rate' ) ) {
				continue;
			}
			[ $host, $method, $path ]             = self::endpoint( (string) $key );
			[ $component, $attribution, $caller ] = self::initiator( $data, $host, $method, $path );
			$out[]                                = new Observation(
				$rule,
				'http_endpoint',
				(string) $key,
				Scoring::failure_severity( $rate, $failed ),
				Scoring::confidence( $o['samples'], $t->min_samples, $attribution ),
				array(
					'host'     => $host,
					'method'   => $method,
					'endpoint' => $path,
					'calls'    => round( $o['total'], 1 ),
					'failures' => round( $failed, 1 ),
					'rate'     => round( $rate, 4 ),
					'by_class' => $by_class,
					'caller'   => $caller,
				),
				$failed,
				$o['samples'],
				$o['total'] > 0 ? $o['sum_us'] / 1000 * ( $failed / $o['total'] ) : 0.0,
				$component,
				$attribution,
				'',
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Timeouts and transport failures.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function transport_failures( Dataset $data, Thresholds $t ): array {
		return self::failures( 'http.transport_failures', $data, $t, self::TRANSPORT );
	}

	/**
	 * Present transport failures.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_transport_failures( array $e ): array {
		$m        = $e['metrics'];
		$classes  = (array) $m['by_class'];
		$timeouts = (float) ( $classes['timeout'] ?? 0 );
		$next     = array(
			__( 'Confirm the service is reachable from this server (DNS, firewall, outbound proxy, TLS certificates).', 'latency-pilot' ),
			__( 'Set an explicit timeout so failures return quickly, and make the calling code handle the failure gracefully.', 'latency-pilot' ),
		);
		if ( $timeouts > 0 ) {
			$next[] = __( 'Timeouts: if the call is idempotent (e.g. GET), a limited retry with backoff may help; avoid retrying writes unless the API guarantees idempotency.', 'latency-pilot' );
		}
		$next[] = __( 'If failures persist, consider deferring the call to a background job so visitors are not affected.', 'latency-pilot' );
		return array(
			/* translators: 1: method, 2: host, 3: path */
			'title'     => sprintf( __( 'Recurring connection failures: %1$s %2$s%3$s', 'latency-pilot' ), $m['method'], $m['host'], $m['endpoint'] ),
			/* translators: 1: failure rate, 2: failures, 3: calls */
			'what'      => sprintf( __( '%1$s of calls failed before receiving a response (%2$s of %3$s).', 'latency-pilot' ), RuleKit::pct( (float) $m['rate'] ), number_format_i18n( (float) $m['failures'] ), number_format_i18n( (float) $m['calls'] ) ),
			'verified'  => array(
				/* translators: %s: list of error classes and counts */
				sprintf( __( 'Error classes reported by the HTTP API: %s.', 'latency-pilot' ), self::list_classes( $classes ) ),
			),
			'suspected' => array( __( 'Possible causes include an unavailable service, network or DNS problems, or timeouts set lower than the service’s normal response time.', 'latency-pilot' ) ),
			'next'      => $next,
		);
	}

	/**
	 * 429 and 5xx responses.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function error_responses( Dataset $data, Thresholds $t ): array {
		return self::failures( 'http.error_responses', $data, $t, array( '429', '5xx' ) );
	}

	/**
	 * Present 429/5xx.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_error_responses( array $e ): array {
		$m       = $e['metrics'];
		$classes = (array) $m['by_class'];
		$next    = array();
		if ( ! empty( $classes['429'] ) ) {
			$next[] = __( 'HTTP 429 means the provider is rate limiting this site: reduce call volume (deduplicate, cache safe GET responses, batch) and honour the Retry-After header.', 'latency-pilot' );
		}
		if ( ! empty( $classes['5xx'] ) ) {
			$next[] = __( 'HTTP 5xx indicates server-side errors at the provider: check its status page and error responses; retry only idempotent requests, with backoff.', 'latency-pilot' );
		}
		$next[] = __( 'Make sure the calling code handles error responses without breaking the page or repeating the call in a loop.', 'latency-pilot' );
		return array(
			/* translators: 1: method, 2: host, 3: path */
			'title'     => sprintf( __( 'Recurring 429/5xx responses: %1$s %2$s%3$s', 'latency-pilot' ), $m['method'], $m['host'], $m['endpoint'] ),
			/* translators: 1: rate, 2: count */
			'what'      => sprintf( __( '%1$s of calls returned HTTP 429 or 5xx (%2$s responses).', 'latency-pilot' ), RuleKit::pct( (float) $m['rate'] ), number_format_i18n( (float) $m['failures'] ) ),
			/* translators: %s: status classes and counts */
			'verified'  => array( sprintf( __( 'Response status classes: %s.', 'latency-pilot' ), self::list_classes( $classes ) ) ),
			'suspected' => array(),
			'next'      => $next,
		);
	}

	/**
	 * Repeated identical calls within a transaction (recent sample).
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function repeated( Dataset $data, Thresholds $t ): array {
		$per_trace = array();
		$meta      = array();
		foreach ( $data->recent_http_calls( (int) $t->get( 'sample' ) ) as $c ) {
			$key = $c['host'] . '|' . $c['method'] . ' ' . $c['endpoint'];
			$per_trace[ $key ][ (string) $c['trace_id'] ] = ( $per_trace[ $key ][ (string) $c['trace_id'] ] ?? 0 ) + 1;
			$meta[ $key ]                               ??= array(
				'ok'    => 0,
				'n'     => 0,
				'us'    => 0,
				'txns'  => array(),
				'comps' => array(),
				'calls' => $c,
			);
			++$meta[ $key ]['n'];
			$meta[ $key ]['us'] += (int) $c['duration_us'];
			$meta[ $key ]['ok'] += ( (int) $c['status'] >= 200 && (int) $c['status'] < 300 ) ? 1 : 0;
			$meta[ $key ]['txns'][ $c['txn_type'] . '|' . $c['txn_name'] ] = true;
			$comp                           = '' !== (string) $c['component'] ? (string) $c['component'] : 'unknown';
			$meta[ $key ]['comps'][ $comp ] = ( $meta[ $key ]['comps'][ $comp ] ?? 0 ) + 1;
		}
		$out = array();
		foreach ( $per_trace as $key => $traces ) {
			$repeating = array_filter( $traces, static fn( int $n ): bool => $n > 1 );
			if ( count( $repeating ) < $t->get( 'min_txns' ) ) {
				continue;
			}
			$avg = array_sum( $repeating ) / count( $repeating );
			if ( $avg < $t->get( 'per_txn' ) ) {
				continue;
			}
			$m      = $meta[ $key ];
			$extra  = array_sum( $repeating ) - count( $repeating );
			$avg_us = $m['us'] / $m['n'];
			arsort( $m['comps'] );
			$comp                     = (string) array_key_first( $m['comps'] );
			$attr                     = ComponentResolver::is_extension( $comp ) ? Observation::ATTR_DIRECT : Observation::ATTR_UNKNOWN;
			[ $host, $method, $path ] = self::endpoint( (string) $key );
			$out[]                    = new Observation(
				'http.repeated_in_transaction',
				'http_endpoint',
				(string) $key,
				Scoring::severity( $avg / $t->get( 'per_txn' ), RuleKit::per_day( $extra * $avg_us / 1000, $data ) ),
				Scoring::confidence( count( $repeating ), (int) $t->get( 'min_txns' ), $attr ),
				array(
					'host'            => $host,
					'method'          => $method,
					'endpoint'        => $path,
					'transactions'    => count( $repeating ),
					'avg_per_txn'     => round( $avg, 2 ),
					'max_per_txn'     => max( $repeating ),
					'extra_calls'     => $extra,
					'avg_ms'          => round( $avg_us / 1000, 2 ),
					'success_ratio'   => round( $m['ok'] / $m['n'], 3 ),
					'sample_calls'    => count( $data->recent_http_calls( (int) $t->get( 'sample' ) ) ),
					'in_transactions' => array_slice( array_keys( $m['txns'] ), 0, 5 ),
				),
				(float) $extra,
				count( $repeating ),
				$extra * $avg_us / 1000,
				$comp,
				$attr,
				'',
				array_slice( array_keys( $repeating ), 0, 5 ),
				true
			);
		}
		return $out;
	}

	/**
	 * Present repeated calls.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_repeated( array $e ): array {
		$m      = $e['metrics'];
		$safe   = 'GET' === $m['method'] && (float) $m['success_ratio'] >= 0.95;
		$next   = array(
			__( 'Find where the call is made (see the call site and traces) and check whether the same request is issued from several hooks or a loop.', 'latency-pilot' ),
		);
		$next[] = $safe
			? __( 'The request is a successful GET: if the response is identical within a request and not user-specific, reuse it (static variable or non-persistent object cache) instead of calling again.', 'latency-pilot' )
			: __( 'This is not a consistently successful GET request. Do not cache it without confirming it is idempotent and contains no user-specific or sensitive data; instead check whether the repeated calls are intended.', 'latency-pilot' );
		$next[] = __( 'If the API supports it, batch several lookups into one request.', 'latency-pilot' );
		return array(
			/* translators: 1: method, 2: host, 3: path */
			'title'     => sprintf( __( 'Repeated identical requests: %1$s %2$s%3$s', 'latency-pilot' ), $m['method'], $m['host'], $m['endpoint'] ),
			/* translators: 1: average per transaction, 2: transactions */
			'what'      => sprintf( __( 'The same request is made %1$s times per transaction on average in %2$s transactions where it repeats.', 'latency-pilot' ), number_format_i18n( (float) $m['avg_per_txn'], 1 ), number_format_i18n( (float) $m['transactions'] ) ),
			'verified'  => array(
				/* translators: 1: extra calls, 2: sample size */
				sprintf( __( '%1$s redundant calls counted per request in the %2$s most recent sampled calls.', 'latency-pilot' ), number_format_i18n( (float) $m['extra_calls'] ), number_format_i18n( (float) $m['sample_calls'] ) ),
				/* translators: %s: transaction names */
				sprintf( __( 'Seen in: %s.', 'latency-pilot' ), implode( ', ', (array) $m['in_transactions'] ) ),
			),
			'suspected' => array(),
			'next'      => $next,
		);
	}

	/**
	 * Too many calls per transaction.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function excessive( Dataset $data, Thresholds $t ): array {
		$out = array();
		foreach ( $data->groups( 'txn' ) as $key => $acc ) {
			$s = $acc->stats( $data->window()->seconds() );
			if ( $acc->samples < $t->min_samples || (float) $s['avg_http_calls'] < $t->get( 'per_request' ) ) {
				continue;
			}
			[ $type ] = RuleKit::txn( (string) $key );
			$out[]    = new Observation(
				'http.excessive_calls',
				'transaction',
				(string) $key,
				Scoring::severity( (float) $s['avg_http_calls'] / $t->get( 'per_request' ), RuleKit::per_day( $acc->http_us / 1000, $data ) ),
				Scoring::confidence( $acc->samples, $t->min_samples, Observation::ATTR_DIRECT ),
				array(
					'avg_calls'   => $s['avg_http_calls'],
					'avg_http_ms' => $s['avg_http_ms'],
					'avg_ms'      => $s['avg_ms'],
					'requests'    => $s['count'],
					'threshold'   => $t->get( 'per_request' ),
				),
				$acc->count,
				$acc->samples,
				$acc->http_us / 1000,
				'',
				Observation::ATTR_DIRECT,
				$type,
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Present excessive calls.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_excessive( array $e ): array {
		$m          = $e['metrics'];
		[ , $name ] = RuleKit::txn( (string) $e['subject'] );
		return array(
			/* translators: %s: transaction name */
			'title'     => sprintf( __( 'Many outbound requests per request: %s', 'latency-pilot' ), $name ),
			/* translators: 1: average calls, 2: average HTTP time */
			'what'      => sprintf( __( 'Each request makes %1$s outbound calls on average, waiting %2$s for them.', 'latency-pilot' ), number_format_i18n( (float) $m['avg_calls'], 1 ), RuleKit::ms( (float) $m['avg_http_ms'] ) ),
			'verified'  => array( __( 'Counted from every call made through the WordPress HTTP API during sampled requests.', 'latency-pilot' ) ),
			'suspected' => array(),
			'next'      => array(
				__( 'Open the External Services view for this transaction to see which hosts and endpoints are called and by which component.', 'latency-pilot' ),
				__( 'Look for calls that could be batched, deduplicated, cached (safe GET responses only) or moved to a background job.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * External waiting as a share of transaction time.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function blocking_share( Dataset $data, Thresholds $t ): array {
		$out = array();
		foreach ( $data->groups( 'txn' ) as $key => $acc ) {
			if ( $acc->samples < $t->min_samples || $acc->sum_us <= 0 || $acc->count <= 0 ) {
				continue;
			}
			// Blocking calls run sequentially inside the request, so the share cannot exceed 1; clamp defensively.
			$share  = min( 1.0, $acc->http_us / $acc->sum_us );
			$avg_ms = $acc->http_us / $acc->count / 1000;
			if ( $share < $t->get( 'share' ) || $avg_ms < $t->get( 'min_ms' ) ) {
				continue;
			}
			[ $type ] = RuleKit::txn( (string) $key );
			$out[]    = new Observation(
				'http.blocking_share',
				'transaction',
				(string) $key,
				Scoring::severity( $share / $t->get( 'share' ) * 1.5, RuleKit::per_day( $acc->http_us / 1000, $data ) ),
				Scoring::confidence( $acc->samples, $t->min_samples, Observation::ATTR_DIRECT ),
				array(
					'share'       => round( $share, 4 ),
					'avg_http_ms' => round( $avg_ms, 2 ),
					'avg_ms'      => round( $acc->sum_us / $acc->count / 1000, 2 ),
					'requests'    => round( $acc->count, 1 ),
				),
				$acc->count,
				$acc->samples,
				$acc->http_us / 1000,
				'',
				Observation::ATTR_DIRECT,
				$type,
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Present blocking share.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_blocking_share( array $e ): array {
		$m          = $e['metrics'];
		[ , $name ] = RuleKit::txn( (string) $e['subject'] );
		return array(
			/* translators: %s: transaction */
			'title'     => sprintf( __( 'External calls dominate response time: %s', 'latency-pilot' ), $name ),
			/* translators: 1: share, 2: average wait, 3: average duration */
			'what'      => sprintf( __( '%1$s of this transaction’s time is spent waiting for blocking external calls (%2$s of %3$s on average).', 'latency-pilot' ), RuleKit::pct( (float) $m['share'] ), RuleKit::ms( (float) $m['avg_http_ms'] ), RuleKit::ms( (float) $m['avg_ms'] ) ),
			'verified'  => array( __( 'Only blocking calls are counted; non-blocking dispatches are excluded.', 'latency-pilot' ) ),
			'suspected' => array(),
			'next'      => array(
				__( 'Move calls that do not affect the response to a background job.', 'latency-pilot' ),
				__( 'For data needed in the response, consider caching safe, non-personalised GET responses, or fetching them ahead of time on a schedule.', 'latency-pilot' ),
				__( 'Review timeouts so a slow provider cannot hold the request for long.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Cumulative waiting per host.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function cumulative_wait( Dataset $data, Thresholds $t ): array {
		$out   = array();
		$total = 0.0;
		foreach ( $data->groups( 'http_host' ) as $acc ) {
			$total += $acc->sum_us;
		}
		foreach ( $data->groups( 'http_host' ) as $host => $acc ) {
			$per_day = RuleKit::per_day( $acc->sum_us / 1000, $data );
			if ( $acc->samples < $t->min_samples || $per_day < $t->get( 'minutes_per_day' ) * 60000 ) {
				continue;
			}
			[ $component, $attribution ] = self::initiator( $data, (string) $host );
			$s                           = $acc->stats( $data->window()->seconds() );
			$out[]                       = new Observation(
				'http.cumulative_wait',
				'http_host',
				(string) $host,
				Scoring::severity( $per_day / ( $t->get( 'minutes_per_day' ) * 60000 ), $per_day ),
				Scoring::confidence( $acc->samples, $t->min_samples, $attribution ),
				array(
					'host'            => (string) $host,
					'wait_ms'         => round( $acc->sum_us / 1000, 1 ),
					'wait_ms_per_day' => round( $per_day, 1 ),
					'calls'           => $s['count'],
					'avg_ms'          => $s['avg_ms'],
					'share_of_all'    => $total > 0 ? round( $acc->sum_us / $total, 4 ) : null,
				),
				$acc->count,
				$acc->samples,
				$acc->sum_us / 1000,
				$component,
				$attribution,
				'',
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Present cumulative wait.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_cumulative_wait( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: host */
			'title'     => sprintf( __( 'High cumulative waiting time on %s', 'latency-pilot' ), $m['host'] ),
			/* translators: 1: waiting per day, 2: calls, 3: average */
			'what'      => sprintf( __( 'Requests spend about %1$s per day waiting for this service (%2$s calls in the window, %3$s on average).', 'latency-pilot' ), RuleKit::ms( (float) $m['wait_ms_per_day'] ), number_format_i18n( (float) $m['calls'] ), RuleKit::ms( (float) $m['avg_ms'] ) ),
			'verified'  => null !== $m['share_of_all']
				/* translators: %s: share */
				? array( sprintf( __( '%s of all measured outbound waiting time.', 'latency-pilot' ), RuleKit::pct( (float) $m['share_of_all'] ) ) )
				: array(),
			'suspected' => array(),
			'next'      => array(
				__( 'Open the service in External Services to see which endpoints, transactions and components account for the time.', 'latency-pilot' ),
				__( 'Reduce call volume (deduplicate, batch, cache safe GET responses) or move calls off the request path.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Host-level regression helper.
	 *
	 * @param string     $rule   Rule.
	 * @param Dataset    $data   Data.
	 * @param Thresholds $t      Thresholds.
	 * @param string     $metric Metric.
	 * @param float      $ratio  Min ratio.
	 * @param float      $abs    Min absolute.
	 * @return list<Observation>
	 */
	private static function host_regression( string $rule, Dataset $data, Thresholds $t, string $metric, float $ratio, float $abs ): array {
		$out  = array();
		$prev = $data->groups( 'http_host', true );
		foreach ( $data->groups( 'http_host' ) as $host => $acc ) {
			$before = $prev[ $host ] ?? new MetricAccumulator();
			$reg    = Scoring::regression( $acc, $before, $metric, $ratio, $abs, $t->min_samples );
			if ( null === $reg ) {
				continue;
			}
			$sev   = 'error_rate' === $metric ? Scoring::failure_severity( $reg['after'], $acc->errors ) : Scoring::severity( 1 + $reg['change'], RuleKit::per_day( $acc->sum_us / 1000, $data ) );
			$out[] = new Observation(
				$rule,
				'http_host',
				(string) $host,
				max( Scoring::LOW, $sev - 1 + ( $reg['change'] >= 1 ? 1 : 0 ) ),
				Scoring::confidence( min( $reg['samples_before'], $reg['samples_after'] ), $t->min_samples, Observation::ATTR_DIRECT ),
				array_merge(
					array(
						'host'   => (string) $host,
						'metric' => $metric,
					),
					$reg
				),
				$acc->count,
				$acc->samples,
				$acc->sum_us / 1000,
				'',
				Observation::ATTR_UNKNOWN,
				'',
				array(),
				RuleKit::estimated( $data )
			);
		}
		return $out;
	}

	/**
	 * Latency regression.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function latency_regression( Dataset $data, Thresholds $t ): array {
		return self::host_regression( 'http.latency_regression', $data, $t, 'p95_ms', $t->get( 'increase' ), $t->get( 'min_ms' ) );
	}

	/**
	 * Present latency regression.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_latency_regression( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: host */
			'title'     => sprintf( __( 'Latency increased: %s', 'latency-pilot' ), $m['host'] ),
			/* translators: 1: before, 2: after, 3: change */
			'what'      => sprintf( __( 'P95 latency rose from %1$s to %2$s (+%3$s) compared with the previous period of equal length.', 'latency-pilot' ), RuleKit::ms( (float) $m['before'] ), RuleKit::ms( (float) $m['after'] ), RuleKit::pct( (float) $m['change'] ) ),
			'verified'  => array(
				/* translators: 1: samples before, 2: samples after, 3: volume ratio */
				sprintf( __( 'Compared %1$s and %2$s sampled calls; call volume ratio %3$s (within the comparable range).', 'latency-pilot' ), number_format_i18n( (float) $m['samples_before'] ), number_format_i18n( (float) $m['samples_after'] ), number_format_i18n( (float) $m['volume_ratio'], 2 ) ),
			),
			'suspected' => array( __( 'The change is a correlation in time. Possible causes include provider-side changes, network changes or different request parameters; check deployments in the same period.', 'latency-pilot' ) ),
			'next'      => array(
				__( 'Check the Deployments view and the provider’s status page for changes around when latency rose.', 'latency-pilot' ),
				__( 'Compare endpoints of this host in External Services to see whether one endpoint drives the increase.', 'latency-pilot' ),
			),
		);
	}

	/**
	 * Failure-rate regression.
	 *
	 * @param Dataset    $data Data.
	 * @param Thresholds $t    Thresholds.
	 * @return list<Observation>
	 */
	public static function failure_regression( Dataset $data, Thresholds $t ): array {
		return self::host_regression( 'http.failure_regression', $data, $t, 'error_rate', 0.5, $t->get( 'min_increase' ) );
	}

	/**
	 * Present failure regression.
	 *
	 * @param array<string, mixed> $e Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public static function present_failure_regression( array $e ): array {
		$m = $e['metrics'];
		return array(
			/* translators: %s: host */
			'title'     => sprintf( __( 'Failure rate increased: %s', 'latency-pilot' ), $m['host'] ),
			/* translators: 1: before, 2: after */
			'what'      => sprintf( __( 'The share of failed calls (transport errors and 5xx) rose from %1$s to %2$s compared with the previous period.', 'latency-pilot' ), RuleKit::pct( (float) $m['before'] ), RuleKit::pct( (float) $m['after'] ) ),
			'verified'  => array(
				/* translators: 1: samples before, 2: samples after */
				sprintf( __( 'Based on %1$s and %2$s sampled calls.', 'latency-pilot' ), number_format_i18n( (float) $m['samples_before'] ), number_format_i18n( (float) $m['samples_after'] ) ),
			),
			'suspected' => array( __( 'Correlation only: confirm with the provider’s status page and the error classes of recent failures.', 'latency-pilot' ) ),
			'next'      => array( __( 'Open the service in External Services and review recent failures and their error classes.', 'latency-pilot' ) ),
		);
	}

	/**
	 * "timeout: 3, connect: 1".
	 *
	 * @param array<string, mixed> $classes Classes.
	 */
	private static function list_classes( array $classes ): string {
		$parts = array();
		foreach ( $classes as $class => $n ) {
			$parts[] = $class . ': ' . number_format_i18n( (float) $n );
		}
		return implode( ', ', $parts );
	}
}
