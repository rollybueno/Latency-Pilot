<?php
/**
 * Owns the monitored request from start to persistence.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Collector;

use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Classification\TransactionClassifier;
use LatencyPilot\Config;
use LatencyPilot\Privacy\Redactor;
use LatencyPilot\Sampling\Sampler;
use LatencyPilot\Storage\State;
use LatencyPilot\Storage\Writer;

/**
 * Fail-open coordinator. Any \Throwable from instrumentation aborts
 * collection for this request only; persistence errors feed the breaker.
 */
final class Collector {

	private const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	/**
	 * Aborted after an internal error.
	 *
	 * @var bool
	 */
	private bool $aborted = false;

	/**
	 * Finished (persisted or discarded).
	 *
	 * @var bool
	 */
	private bool $finished = false;

	/**
	 * Callbacks run at finalization, before classification (instrumentation
	 * uses this to resolve callbacks, CLI command, etc.).
	 *
	 * @var list<callable(Transaction): void>
	 */
	private array $finalizers = array();

	/**
	 * Last internal error (diagnostics/tests).
	 *
	 * @var string
	 */
	public string $last_error = '';

	/**
	 * Constructor.
	 *
	 * @param Config                $config     Settings.
	 * @param Transaction           $txn        Transaction.
	 * @param TransactionClassifier $classifier Classifier.
	 * @param ComponentResolver     $resolver   Resolver.
	 * @param Sampler               $sampler    Sampler.
	 * @param Writer                $writer     Writer.
	 * @param Redactor              $redactor   Redactor.
	 * @param State                 $state      Runtime state.
	 */
	public function __construct(
		private Config $config,
		private Transaction $txn,
		private TransactionClassifier $classifier,
		private ComponentResolver $resolver,
		private Sampler $sampler,
		private Writer $writer,
		private Redactor $redactor,
		private State $state
	) {
	}

	/**
	 * Transaction.
	 */
	public function transaction(): Transaction {
		return $this->txn;
	}

	/**
	 * Settings.
	 */
	public function config(): Config {
		return $this->config;
	}

	/**
	 * Component resolver.
	 */
	public function resolver(): ComponentResolver {
		return $this->resolver;
	}

	/**
	 * Redactor.
	 */
	public function redactor(): Redactor {
		return $this->redactor;
	}

	/**
	 * Whether instrumentation should keep recording.
	 */
	public function active(): bool {
		return ! $this->aborted && ! $this->finished && ! $this->txn->ignored;
	}

	/**
	 * Stop collecting for this request after an internal error.
	 *
	 * @param \Throwable $e Error.
	 */
	public function abort( \Throwable $e ): void {
		$this->aborted    = true;
		$this->last_error = get_class( $e ) . ': ' . $e->getMessage();
	}

	/**
	 * Register a finalizer.
	 *
	 * @param callable(Transaction): void $finalizer Finalizer.
	 */
	public function on_finalize( callable $finalizer ): void {
		$this->finalizers[] = $finalizer;
	}

	/**
	 * Shutdown entry point. Never throws, never outputs.
	 */
	public function finish(): void {
		if ( $this->finished ) {
			return;
		}
		if ( ! $this->active() ) {
			$this->finished = true;
			return;
		}
		$record = null;
		try {
			$record         = $this->build();
			$this->finished = true;
		} catch ( \Throwable $e ) {
			$this->finished = true;
			$this->abort( $e );
			return;
		}
		if ( null === $record ) {
			return;
		}
		try {
			$this->writer->write( $record );
			$this->state->record_success();
		} catch ( \Throwable $e ) {
			$this->last_error = $e->getMessage();
			try {
				$this->state->record_failure(
					$this->redactor->string( $e->getMessage(), 300 ),
					$this->config->int( 'breaker_threshold' ),
					$this->config->int( 'breaker_cooldown' ),
					time()
				);
			} catch ( \Throwable $ignored ) {
				unset( $ignored );
			}
		}
	}

	/**
	 * Build the persistence record, or null when nothing should be stored.
	 */
	public function build(): ?TransactionRecord {
		foreach ( $this->finalizers as $fn ) {
			$fn( $this->txn );
		}
		if ( $this->txn->ignored ) {
			return null;
		}
		$duration = $this->txn->close();
		$this->fill_signals();

		$class = $this->classifier->classify( $this->txn->request, $this->txn->signals );
		if ( ! in_array( $class['type'], (array) $this->config->get( 'monitored_types' ), true ) ) {
			return null;
		}
		$root = $this->txn->spans->get( Transaction::ROOT_SPAN );
		if ( $root ) {
			$root->name = $class['name'];
		}

		$status      = 'cli' === PHP_SAPI ? 0 : (int) http_response_code();
		$status      = ( 'cli' !== PHP_SAPI && $status <= 0 ) ? 200 : $status;
		$is_error    = false;
		$error_class = '';
		$last        = error_get_last();
		if ( is_array( $last ) && ( $last['type'] & self::FATAL_TYPES ) ) {
			$is_error                 = true;
			$error_class              = 'fatal';
			$this->txn->meta['fatal'] = array(
				'message'   => $this->redactor->string( (string) $last['message'], 300 ),
				'file'      => $this->resolver->relative( (string) $last['file'] ),
				'line'      => (int) $last['line'],
				'component' => $this->resolver->resolve( (string) $last['file'] ),
			);
		} elseif ( $status >= 500 ) {
			$is_error    = true;
			$error_class = 'http_5xx';
		}

		$http_time = 0;
		foreach ( $this->txn->http_calls as $call ) {
			if ( $call['blocking'] ) {
				$http_time += (int) $call['duration_us'];
			}
		}

		global $wpdb;
		$db_queries = isset( $wpdb ) && is_object( $wpdb ) ? (int) $wpdb->num_queries : 0;
		$db_time    = null;
		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES && isset( $wpdb->queries ) && is_array( $wpdb->queries ) ) {
			$sum = 0.0;
			foreach ( $wpdb->queries as $q ) {
				$sum += isset( $q[1] ) ? (float) $q[1] : 0.0;
			}
			$db_time                           = (int) round( $sum * 1e6 );
			$this->txn->meta['db_time_source'] = 'savequeries';
		}

		$reason = $this->sampler->trace_reason( $this->txn->in_sample, $duration, $is_error, $this->txn->force_trace );
		if ( '' !== $reason && ! $this->state->traces_allowed() ) {
			$reason = '';
		}
		if ( '' !== $reason && Sampler::REASON_FORCED !== $reason ) {
			$limit = $this->config->int( 'max_traces_per_minute' );
			if ( $limit <= 0 || $this->writer->traces_since( (int) floor( microtime( true ) * 1000 ) - 60000 ) >= $limit ) {
				$reason                                = '';
				$this->txn->meta['trace_rate_limited'] = true;
			}
		}
		if ( ! $this->txn->in_sample && '' === $reason ) {
			return null;
		}

		$builder = new RecordBuilder( $this->redactor, $this->config->int( 'max_payload_bytes' ) );
		return $builder->build(
			$this->txn,
			array(
				'type'         => $class['type'],
				'name'         => $class['name'],
				'status'       => $status,
				'duration_us'  => $duration,
				'memory_peak'  => memory_get_peak_usage(),
				'db_queries'   => $db_queries,
				'db_time_us'   => $db_time,
				'http_time_us' => $http_time,
				'is_error'     => $is_error,
				'error_class'  => $error_class,
				'logged_in'    => self::logged_in(),
			),
			$reason,
			$this->sampler->weight(),
			function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1,
			(int) floor( microtime( true ) * 1000 )
		);
	}

	/**
	 * Read WordPress request-type signals.
	 */
	private function fill_signals(): void {
		$s         = $this->txn->signals;
		$s->ajax   = $s->ajax || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
		$s->cron   = $s->cron || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() );
		$s->xmlrpc = $s->xmlrpc || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
		$s->rest   = $s->rest || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		$s->admin  = $s->admin || ( function_exists( 'is_admin' ) && is_admin() && ! $s->ajax );
	}

	/**
	 * Logged-in state without triggering user resolution side effects.
	 */
	private static function logged_in(): bool {
		$user = $GLOBALS['current_user'] ?? null;
		return $user instanceof \WP_User && $user->exists();
	}
}
