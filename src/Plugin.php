<?php
/**
 * Composition root.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot;

use LatencyPilot\Admin\AdminPage;
use LatencyPilot\Aggregation\Aggregator;
use LatencyPilot\Attribution\CallbackInspector;
use LatencyPilot\Attribution\ComponentResolver;
use LatencyPilot\Classification\RequestContext;
use LatencyPilot\Classification\TransactionClassifier;
use LatencyPilot\Classification\TransactionType;
use LatencyPilot\Classification\WordPressRegistry;
use LatencyPilot\Collector\Clock;
use LatencyPilot\Collector\Collector;
use LatencyPilot\Collector\Transaction;
use LatencyPilot\Deployment\Deployments;
use LatencyPilot\Instrumentation\ActionHookInstrumentation;
use LatencyPilot\Instrumentation\CronInstrumentation;
use LatencyPilot\Instrumentation\DatabaseInstrumentation;
use LatencyPilot\Instrumentation\HttpInstrumentation;
use LatencyPilot\Instrumentation\LifecycleInstrumentation;
use LatencyPilot\Instrumentation\RestInstrumentation;
use LatencyPilot\Privacy\Redactor;
use LatencyPilot\Sampling\Sampler;
use LatencyPilot\Storage\DatabaseWriter;
use LatencyPilot\Storage\Migrator;
use LatencyPilot\Storage\Retention;
use LatencyPilot\Storage\State;

/**
 * Wires services. Contains no monitoring logic itself.
 */
final class Plugin {

	/**
	 * Constructor.
	 *
	 * @param string $file Main plugin file.
	 */
	public function __construct( private string $file ) {
	}

	/**
	 * Bootstrap. Never throws.
	 *
	 * @param string $file Main plugin file.
	 * @param Clock  $clock Clock started as early as possible.
	 */
	public static function boot( string $file, Clock $clock ): void {
		try {
			( new self( $file ) )->register( $clock );
		} catch ( \Throwable $e ) {
			Api::set_collector( null );
		}
	}

	/**
	 * Register everything.
	 *
	 * @param Clock $clock Clock.
	 */
	public function register( Clock $clock ): void {
		$config = Config::load();
		$state  = State::load();

		register_activation_hook( $this->file, array( Lifecycle::class, 'activate' ) );
		register_deactivation_hook( $this->file, array( Lifecycle::class, 'deactivate' ) );

		add_filter( 'cron_schedules', array( self::class, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval -- 60 s aggregation is intentional and bounded.
		add_action( Meta::CRON_AGGREGATE, array( self::class, 'run_aggregation' ) );
		add_action( Meta::CRON_RETENTION, array( self::class, 'run_retention' ) );
		add_action( Meta::CRON_INSIGHTS, array( self::class, 'run_insights' ) );

		Capabilities::register( $config );
		( new Deployments() )->register();

		if ( is_admin() ) {
			add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
			( new AdminPage( $config, $this->file ) )->register();
		}
		add_action( 'rest_api_init', array( self::class, 'register_rest' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'latency-pilot', Cli\Command::class );
		}

		$this->start_collector( $config, $state, $clock );
	}

	/**
	 * Start monitoring the current request if allowed.
	 *
	 * @param Config $config Settings.
	 * @param State  $state  Runtime state.
	 * @param Clock  $clock  Clock.
	 */
	private function start_collector( Config $config, State $state, Clock $clock ): void {
		if ( ! $config->bool( 'enabled' ) || ! $state->collecting_allowed( time() ) || wp_installing() ) {
			return;
		}
		$ctx = RequestContext::from_globals( ABSPATH );
		if ( self::excluded( $ctx, $config ) ) {
			return;
		}

		$registry   = new WordPressRegistry();
		$classifier = new TransactionClassifier( $registry, function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json' );
		$early_type = $classifier->type( $ctx, new Classification\Signals() );
		if ( ! in_array( $early_type, (array) $config->get( 'monitored_types' ), true ) && TransactionType::FRONTEND !== $early_type ) {
			return;
		}

		$sampler   = new Sampler( $config->float( 'sample_rate' ), $config->float( 'trace_sample_rate' ), $config->int( 'slow_threshold_ms' ) );
		$resolver  = ComponentResolver::from_wordpress();
		$inspector = new CallbackInspector( $resolver );
		$redactor  = new Redactor( array( ABSPATH, WP_CONTENT_DIR ) );
		$txn       = new Transaction( $clock, $ctx, $config->int( 'max_spans' ), $sampler->in_sample() );
		$collector = new Collector( $config, $txn, $classifier, $resolver, $sampler, new DatabaseWriter(), $redactor, $state );

		( new LifecycleInstrumentation( $collector ) )->register();
		( new HttpInstrumentation( $collector ) )->register();
		( new DatabaseInstrumentation( $collector ) )->register();
		( new RestInstrumentation( $collector, $inspector ) )->register();
		if ( 'wp-admin/admin-ajax.php' === $ctx->script ) {
			( new ActionHookInstrumentation( $collector, $inspector, $registry, 'ajax' ) )->register();
		} elseif ( 'wp-admin/admin-post.php' === $ctx->script ) {
			( new ActionHookInstrumentation( $collector, $inspector, $registry, 'admin_post' ) )->register();
		}
		if ( wp_doing_cron() ) {
			( new CronInstrumentation( $collector, $inspector, 'latency_pilot_' ) )->register();
		}

		Api::set_collector( $collector );
		register_shutdown_function( array( $collector, 'finish' ) );
	}

	/**
	 * Requests never monitored: Latency Pilot's own screens, API and CLI commands,
	 * and administrator-configured path prefixes.
	 *
	 * @param RequestContext $ctx    Request.
	 * @param Config         $config Settings.
	 */
	public static function excluded( RequestContext $ctx, Config $config ): bool {
		if ( $ctx->is_cli && defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			$args = \WP_CLI::get_runner()->arguments;
			if ( is_array( $args ) && isset( $args[0] ) && 'latency-pilot' === $args[0] ) {
				return true;
			}
		}
		$ns = '/' . Meta::REST_NAMESPACE;
		if ( str_starts_with( $ctx->param( 'rest_route' ), $ns ) || str_contains( $ctx->path, '/wp-json' . $ns ) ) {
			return true;
		}
		if ( Meta::SLUG === $ctx->param( 'page' ) && str_starts_with( $ctx->script, 'wp-admin/' ) ) {
			return true;
		}
		foreach ( (array) $config->get( 'excluded_paths' ) as $prefix ) {
			if ( '' !== $prefix && str_starts_with( $ctx->path, (string) $prefix ) ) {
				return true;
			}
		}
		return false;
	}


	/**
	 * Add the one-minute schedule.
	 *
	 * @param mixed $schedules Schedules.
	 * @return mixed
	 */
	public static function cron_schedules( $schedules ) {
		if ( is_array( $schedules ) ) {
			// One minute keeps dashboards fresh; the job is bounded and skips under lock contention.
			$schedules[ Meta::CRON_SCHEDULE ]          = array(
				'interval' => 60, // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
				'display'  => __( 'Every minute (Latency Pilot)', 'latency-pilot' ),
			);
			$schedules[ Meta::CRON_INSIGHTS_SCHEDULE ] = array(
				'interval' => 900,
				'display'  => __( 'Every 15 minutes (Latency Pilot insights)', 'latency-pilot' ),
			);
		}
		return $schedules;
	}

	/**
	 * Cron: aggregation.
	 */
	public static function run_aggregation(): void {
		try {
			if ( ! State::load()->schema_ready() ) {
				Migrator::migrate();
			}
			( new Aggregator( Config::load() ) )->run( 20000 );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Cron: Performance Insights analysis.
	 */
	public static function run_insights(): void {
		try {
			Insights\Engine::create()->run( 20000 );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Cron: retention.
	 */
	public static function run_retention(): void {
		try {
			( new Retention( Config::load() ) )->run( 20000 );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Run migrations after a plugin update.
	 */
	public static function maybe_upgrade(): void {
		$state = State::load();
		if ( ( ! $state->schema_ready() || Storage\LegacyMigration::pending() ) && current_user_can( 'activate_plugins' ) ) {
			try {
				Storage\LegacyMigration::run();
				Migrator::migrate();
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		Lifecycle::ensure_schedules();
	}

	/**
	 * REST routes.
	 */
	public static function register_rest(): void {
		$config = Config::load();
		( new Rest\MetricsController( $config ) )->register_routes();
		( new Rest\TracesController( $config ) )->register_routes();
		( new Rest\HttpController( $config ) )->register_routes();
		( new Rest\AdminController( $config ) )->register_routes();
		( new Rest\InsightsController( $config ) )->register_routes();
	}
}
