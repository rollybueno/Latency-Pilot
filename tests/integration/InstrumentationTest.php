<?php
/**
 * HTTP, REST, AJAX and cron instrumentation through real WordPress hooks.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\integration;

require_once __DIR__ . '/TestCase.php';

use LatencyPilot\Attribution\CallbackInspector;
use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Classification\RequestContext;
use LatencyPilot\Classification\WordPressRegistry;
use LatencyPilot\Instrumentation\ActionHookInstrumentation;
use LatencyPilot\Instrumentation\HttpInstrumentation;
use LatencyPilot\Instrumentation\RestInstrumentation;
use LatencyPilot\Meta;
use LatencyPilot\Storage\Tables;

final class InstrumentationTest extends TestCase {

	public function test_http_calls_are_measured_classified_and_nested(): void {
		$c = $this->collector();
		( new HttpInstrumentation( $c ) )->register();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				if ( str_contains( $url, 'api.test' ) ) {
					usleep( 2000 );
					return array( 'response' => array( 'code' => str_contains( $url, 'fail' ) ? 503 : 200 ), 'headers' => array(), 'body' => '', 'cookies' => array() );
				}
				return $pre;
			},
			10,
			3
		);

		$outer = $c->transaction()->start_span( 'custom', 'batch' );
		wp_remote_get( 'https://api.test/v1/users/42?token=secret' );
		wp_remote_get( 'https://api.test/v1/users/43' );
		wp_remote_post( 'https://api.test/v1/fail', array( 'blocking' => false ) );
		wp_remote_get( 'not-a-url' ); // Invalid URL: completes through http_api_debug with WP_Error.
		wp_remote_get( 'https://api.test/internal', array( Meta::INTERNAL_HTTP_ARG => true ) );
		$c->transaction()->end_span( $outer );

		$calls = $c->transaction()->http_calls;
		$this->assertCount( 4, $calls, 'Internal calls are not recorded.' );
		$this->assertSame( 'api.test', $calls[0]['host'] );
		$this->assertSame( '/v1/users/{id}', $calls[0]['endpoint'] );
		$this->assertTrue( $calls[0]['short_circuited'] );
		$this->assertGreaterThanOrEqual( 2000, $calls[0]['duration_us'] );
		$this->assertSame( 200, $calls[0]['status'] );
		$this->assertSame( 'http_5xx', $calls[2]['error_class'] );
		$this->assertFalse( $calls[2]['blocking'] );
		$this->assertSame( 'invalid_url', $calls[3]['error_class'] );

		$http_spans = array_values( array_filter( $c->transaction()->spans->all(), static fn( $s ) => 'http' === $s->kind ) );
		$this->assertCount( 4, $http_spans );
		$this->assertSame( $outer, $http_spans[0]->parent_id, 'HTTP spans nest under the open span.' );
		$this->assertSame( 2, $http_spans[1]->meta['repeat'] );
		$this->assertStringNotContainsString( 'secret', wp_json_encode( $http_spans ) );
	}

	public function test_http_error_classes(): void {
		$this->assertSame( 'timeout', HttpInstrumentation::classify_error( 'http_request_failed', 'cURL error 28: Operation timed out after 1000 milliseconds' ) );
		$this->assertSame( 'dns', HttpInstrumentation::classify_error( 'http_request_failed', 'cURL error 6: Could not resolve host: x' ) );
		$this->assertSame( 'connect', HttpInstrumentation::classify_error( 'http_request_failed', 'cURL error 7: Failed to connect' ) );
		$this->assertSame( 'tls', HttpInstrumentation::classify_error( 'http_request_failed', 'cURL error 60: SSL certificate problem' ) );
		$this->assertSame( 'blocked', HttpInstrumentation::classify_error( 'http_request_not_executed', 'User has blocked requests' ) );
		$this->assertSame( array( 0, 'timeout', 'http_request_failed' ), HttpInstrumentation::outcome( new \WP_Error( 'http_request_failed', 'Operation timed out' ), true ) );
		$this->assertSame( array( 404, 'http_4xx', '' ), HttpInstrumentation::outcome( array( 'response' => array( 'code' => 404 ) ), true ) );
	}

	public function test_real_transport_timeout_is_recorded(): void {
		$c = $this->collector();
		( new HttpInstrumentation( $c ) )->register();
		// 192.0.2.0/24 (TEST-NET-1) is non-routable: the connect attempt times out.
		wp_remote_get( 'http://192.0.2.1/', array( 'timeout' => 1 ) );
		$call = $c->transaction()->http_calls[0];
		$this->assertContains( $call['error_class'], array( 'timeout', 'connect' ) );
		$this->assertGreaterThan( 0, $call['duration_us'] );
	}

	public function test_rest_handler_is_bracketed_and_names_route(): void {
		$c = $this->collector( array(), new RequestContext( 'GET', '/wp-json/latency-pilot-test/v1/items/7', 'index.php', array(), false ) );
		( new RestInstrumentation( $c, new CallbackInspector( ComponentResolver::from_wordpress() ) ) )->register();
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'latency-pilot-test/v1',
					'/items/(?P<id>\d+)',
					array(
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => static function () {
							usleep( 3000 );
							return array( 'ok' => true );
						},
					)
				);
			}
		);
		do_action( 'rest_api_init', rest_get_server() );
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/latency-pilot-test/v1/items/7' ) );
		$this->assertSame( 200, $response->get_status() );

		$c->transaction()->signals->rest = true;
		$record                          = $c->build();
		$this->assertSame( 'rest', $record->transaction['type'] );
		$this->assertSame( 'GET /wp-json/latency-pilot-test/v1/items/{id}', $record->transaction['name'] );

		$rest = array_values( array_filter( $c->transaction()->spans->all(), static fn( $s ) => 'rest' === $s->kind ) );
		$this->assertSame( 'GET /latency-pilot-test/v1/items/{id}', $rest[0]->name );
		$this->assertTrue( $rest[0]->meta['executed'] );
		$this->assertGreaterThanOrEqual( 3000, $rest[0]->duration_us );
	}

	public function test_denied_rest_request_still_resolves_route(): void {
		$c = $this->collector();
		( new RestInstrumentation( $c, new CallbackInspector( ComponentResolver::from_wordpress() ) ) )->register();
		wp_set_current_user( 0 );
		rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/settings' ) );
		$c->transaction()->signals->rest = true;
		$this->assertSame( 'GET /wp-json/wp/v2/settings', $c->build()->transaction['name'] );
	}

	public function test_ajax_markers_confirm_execution_and_preserve_unregistered_behaviour(): void {
		$_GET['action'] = 'lp_registered';
		$ctx            = RequestContext::from_globals( ABSPATH );
		unset( $_GET['action'] );
		$c   = $this->collector( array(), new RequestContext( 'POST', '/wp-admin/admin-ajax.php', 'wp-admin/admin-ajax.php', $ctx->params, false ) );
		$reg = new WordPressRegistry();
		add_action( 'wp_ajax_nopriv_lp_registered', static fn() => usleep( 1000 ) );
		$inst = new ActionHookInstrumentation( $c, new CallbackInspector( ComponentResolver::from_wordpress() ), $reg, 'ajax' );
		$inst->register();
		$inst->attach(); // What admin_init does at PHP_INT_MAX.
		do_action( 'wp_ajax_nopriv_lp_registered' );
		$record = $c->build();
		$this->assertSame( 'POST admin-ajax.php → lp_registered', $record->transaction['name'] );
		$meta = json_decode( (string) $record->transaction['meta'], true );
		$this->assertTrue( $meta['handler']['completed'] );

		// An unregistered action must not gain callbacks (admin-ajax.php would stop returning 400).
		$c2 = $this->collector( array(), new RequestContext( 'POST', '/wp-admin/admin-ajax.php', 'wp-admin/admin-ajax.php', array( 'action' => 'nobody_home' ), false ) );
		$inst2 = new ActionHookInstrumentation( $c2, new CallbackInspector( ComponentResolver::from_wordpress() ), $reg, 'ajax' );
		$inst2->register();
		$inst2->attach();
		$this->assertFalse( has_action( 'wp_ajax_nopriv_nobody_home' ) );
		$this->assertStringEndsWith( '(unregistered)', $c2->build()->transaction['name'] );
	}

	public function test_custom_spans_api_and_ignore(): void {
		$c = $this->collector();
		\LatencyPilot\Api::set_collector( $c );
		$result = latency_pilot_measure( 'Recalculate totals', static fn() => 42, array( 'items' => 3, 'api_key' => 'x' ) );
		$this->assertSame( 42, $result );
		latency_pilot_set_transaction_name( 'checkout/confirm' );
		$custom = array_values( array_filter( $c->transaction()->spans->all(), static fn( $s ) => 'custom' === $s->kind ) );
		$this->assertSame( '[redacted]', $custom[0]->meta['api_key'] );
		$this->assertSame( 'checkout/confirm', $c->build()->transaction['name'] );

		$c2 = $this->collector();
		\LatencyPilot\Api::set_collector( $c2 );
		latency_pilot_ignore_transaction();
		$this->assertNull( $c2->build() );
		\LatencyPilot\Api::set_collector( null );
		$this->assertSame( 0, latency_pilot_start_span( 'noop' ), 'API is a no-op without a collector.' );
	}

	public function test_out_of_sample_requests_are_only_stored_as_traces(): void {
		$fast = $this->collector( array(), null, false );
		$this->assertNull( $fast->build(), 'Fast, successful, out-of-sample requests are not stored.' );

		$slow = $this->collector( array( 'slow_threshold_ms' => 50 ), null, false );
		usleep( 60000 );
		$rec = $slow->build();
		$this->assertSame( 'slow', $rec->transaction['trace_reason'] );
		$this->assertSame( 0, $rec->transaction['in_sample'] );
	}

	public function test_trace_rate_limit(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$c = $this->collector( array( 'max_traces_per_minute' => 2, 'trace_sample_rate' => 1.0 ) );
			$c->finish();
		}
		$this->assertCount( 3, $this->rows( Tables::TRANSACTIONS ) );
		$this->assertCount( 2, $this->rows( Tables::TRANSACTIONS, 'has_trace = 1' ) );
	}
}
