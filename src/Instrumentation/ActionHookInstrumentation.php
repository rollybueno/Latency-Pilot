<?php
/**
 * Handler instrumentation for admin-ajax.php and admin-post.php.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Instrumentation;

use LatencyPilot\Attribution\CallbackInspector;
use LatencyPilot\Classification\WordPressRegistry;
use LatencyPilot\Collector\Collector;

/**
 * Adds marker callbacks at the first and last priority of the dispatched
 * action hook. The first marker confirms the hook was dispatched; the last
 * confirms every registered callback returned. Handlers that exit early
 * (wp_send_json, wp_die) leave the hook incomplete, which is reported
 * rather than guessed.
 *
 * Markers are added only when the hook already has callbacks, because
 * admin-ajax.php uses has_action() to decide between running the hook and
 * returning HTTP 400 — adding a marker to an empty hook would change the
 * response.
 */
final class ActionHookInstrumentation {

	/**
	 * Instrumented hook name.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Span id.
	 *
	 * @var int
	 */
	private int $span = 0;

	/**
	 * Hook dispatch observed.
	 *
	 * @var bool
	 */
	private bool $started = false;

	/**
	 * All callbacks returned.
	 *
	 * @var bool
	 */
	private bool $completed = false;

	/**
	 * Constructor.
	 *
	 * @param Collector         $collector Collector.
	 * @param CallbackInspector $inspector Inspector.
	 * @param WordPressRegistry $registry  Registry.
	 * @param string            $kind      "ajax" or "admin_post".
	 */
	public function __construct( private Collector $collector, private CallbackInspector $inspector, private WordPressRegistry $registry, private string $kind ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'attach' ), PHP_INT_MAX );
		$this->collector->on_finalize( array( $this, 'finalize' ) );
	}

	/**
	 * Attach markers once the user and the handlers are known.
	 */
	public function attach(): void {
		if ( ! $this->collector->active() ) {
			return;
		}
		try {
			$action = $this->collector->transaction()->request->param( 'action' );
			if ( '' === $action ) {
				return;
			}
			$prefix = 'ajax' === $this->kind ? 'wp_ajax_' : 'admin_post_';
			$hook   = $prefix . ( is_user_logged_in() ? '' : 'nopriv_' ) . $action;
			if ( ! $this->registry->has_callbacks( $hook ) ) {
				return;
			}
			$this->hook = $hook;
			add_action( $hook, array( $this, 'marker_start' ), PHP_INT_MIN, 0 );
			add_action( $hook, array( $this, 'marker_end' ), PHP_INT_MAX, 0 );
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
	}

	/**
	 * First marker.
	 */
	public function marker_start(): void {
		if ( ! $this->collector->active() || $this->started ) {
			return;
		}
		$this->started = true;
		$this->span    = $this->collector->transaction()->start_span( $this->kind, $this->hook );
	}

	/**
	 * Last marker.
	 */
	public function marker_end(): void {
		if ( ! $this->collector->active() || ! $this->started ) {
			return;
		}
		$this->completed = true;
		$this->collector->transaction()->end_span( $this->span );
	}

	/**
	 * Describe callbacks and the completion state.
	 */
	public function finalize(): void {
		if ( '' === $this->hook ) {
			return;
		}
		$txn            = $this->collector->transaction();
		$callbacks      = $this->inspector->for_hook( $this->hook, 10 );
		$owner          = CallbackInspector::owner( $callbacks );
		$txn->component = $owner;

		$info                 = array(
			'hook'           => $this->hook,
			'hook_started'   => $this->started,
			'hook_completed' => $this->completed,
			'callbacks'      => $callbacks,
			'note'           => $this->completed
				? 'All registered callbacks returned.'
				: ( $this->started ? 'Hook dispatched; the request ended before all callbacks returned (typically wp_send_json/wp_die). Callbacks are listed as registered, not confirmed.' : 'Hook was not dispatched.' ),
		);
		$txn->meta['handler'] = array(
			'hook'      => $this->hook,
			'started'   => $this->started,
			'completed' => $this->completed,
		);

		$span = $txn->spans->get( $this->span );
		if ( $span ) {
			$span->component = $owner;
			$span->meta      = array_merge( $span->meta, $info );
			if ( ! $this->completed ) {
				$span->meta['terminated_early'] = true;
			}
		}
	}
}
