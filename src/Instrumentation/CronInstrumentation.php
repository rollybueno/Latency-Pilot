<?php
/**
 * WP-Cron event boundaries.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Instrumentation;

use LatencyPilot\Attribution\CallbackInspector;
use LatencyPilot\Collector\Collector;

/**
 * The wp-cron.php loop unschedules each due event immediately before running it, so
 * `pre_unschedule_event` for a due timestamp marks the boundary between
 * events. Each event span therefore also contains the (short) rescheduling of
 * the following recurring event; this is documented as boundary timing.
 */
final class CronInstrumentation {

	/**
	 * Currently open event span.
	 *
	 * @var int
	 */
	private int $span = 0;

	/**
	 * Event spans: id => hook.
	 *
	 * @var array<int, string>
	 */
	private array $events = array();

	/**
	 * Constructor.
	 *
	 * @param Collector         $collector Collector.
	 * @param CallbackInspector $inspector Inspector.
	 * @param string            $internal_prefix Hook prefix of Latency Pilot's own jobs.
	 */
	public function __construct( private Collector $collector, private CallbackInspector $inspector, private string $internal_prefix ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_filter( 'pre_unschedule_event', array( $this, 'boundary' ), PHP_INT_MAX, 3 );
		$this->collector->on_finalize( array( $this, 'finalize' ) );
	}

	/**
	 * Event boundary.
	 *
	 * @param mixed  $pre       Short-circuit value.
	 * @param int    $timestamp Event timestamp.
	 * @param string $hook      Hook.
	 * @return mixed
	 */
	public function boundary( $pre, $timestamp, $hook ) {
		if ( null !== $pre || ! $this->collector->active() || ! wp_doing_cron() || (int) $timestamp > time() + 1 ) {
			return $pre;
		}
		try {
			$txn = $this->collector->transaction();
			if ( 0 !== $this->span ) {
				$txn->end_span( $this->span );
			}
			$hook       = substr( (string) preg_replace( '/[^A-Za-z0-9_\-.:\/]/', '', (string) $hook ), 0, 150 );
			$this->span = $txn->start_span( 'cron', $hook );
			if ( 0 !== $this->span ) {
				$this->events[ $this->span ] = $hook;
			}
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
		return $pre;
	}

	/**
	 * Attribute event spans; drop cron runs that only executed Latency Pilot jobs.
	 */
	public function finalize(): void {
		if ( ! $this->events ) {
			return;
		}
		$txn      = $this->collector->transaction();
		$internal = 0;
		$summary  = array();
		foreach ( $this->events as $id => $hook ) {
			$span = $txn->spans->get( $id );
			if ( ! $span ) {
				continue;
			}
			$span->close( $txn->clock->now_us() );
			if ( str_starts_with( $hook, $this->internal_prefix ) ) {
				++$internal;
				$span->component        = 'latency-pilot';
				$span->meta['internal'] = true;
				continue;
			}
			$callbacks       = $this->inspector->for_hook( $hook, 5 );
			$span->component = CallbackInspector::owner( $callbacks );
			if ( count( $summary ) < 20 ) {
				// Compact per-event timing kept on the summary row so scheduled jobs can be analysed without full traces.
				$summary[] = array(
					'hook'      => $hook,
					'us'        => (int) $span->duration_us,
					'component' => $span->component,
					'last'      => $id === $this->span,
				);
			}
			$span->meta = array_merge(
				$span->meta,
				array(
					'callbacks' => $callbacks,
					'timing'    => 'boundary: from this event\'s unschedule to the next event\'s unschedule or shutdown',
				)
			);
		}
		$txn->meta['cron_events'] = count( $this->events );
		if ( $summary ) {
			$txn->meta['cron'] = $summary;
		}
		if ( count( $this->events ) === $internal ) {
			$txn->ignored = true;
		}
	}
}
