<?php
/**
 * Lifecycle phase boundaries and request-level signals.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Instrumentation;

use LatencyPilot\Collector\Collector;

/**
 * Records contiguous phase spans between core action timestamps, the
 * frontend view of the main query, the XML-RPC method and the CLI command.
 */
final class LifecycleInstrumentation {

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
		$this->collector->transaction()->phase( 'plugins loading' );

		add_action( 'plugins_loaded', array( $this, 'phase_theme' ), PHP_INT_MIN );
		add_action( 'after_setup_theme', array( $this, 'phase_init' ), PHP_INT_MIN );
		add_action( 'wp_loaded', array( $this, 'phase_handling' ), PHP_INT_MIN );
		add_action( 'template_redirect', array( $this, 'on_template_redirect' ), PHP_INT_MIN );
		add_action( 'shutdown', array( $this, 'phase_shutdown' ), PHP_INT_MIN );
		add_action( 'xmlrpc_call', array( $this, 'on_xmlrpc_call' ), PHP_INT_MIN, 1 );

		$this->collector->on_finalize( array( $this, 'finalize' ) );
	}

	/**
	 * Phase: theme setup.
	 */
	public function phase_theme(): void {
		$this->phase( 'theme setup' );
	}

	/**
	 * Phase: init.
	 */
	public function phase_init(): void {
		$this->phase( 'init' );
	}

	/**
	 * Phase: request handling.
	 */
	public function phase_handling(): void {
		$this->phase( 'request handling' );
	}

	/**
	 * Phase: shutdown.
	 */
	public function phase_shutdown(): void {
		$this->phase( 'shutdown' );
	}

	/**
	 * Frontend view from the main query; starts the rendering phase.
	 */
	public function on_template_redirect(): void {
		if ( ! $this->collector->active() ) {
			return;
		}
		try {
			$this->collector->transaction()->signals->frontend_view = self::frontend_view();
			$this->collector->transaction()->phase( 'template rendering' );
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
	}

	/**
	 * XML-RPC method dispatched by the server.
	 *
	 * @param string $method Method name.
	 */
	public function on_xmlrpc_call( $method ): void {
		if ( ! $this->collector->active() || '' !== $this->collector->transaction()->signals->xmlrpc_method ) {
			return;
		}
		$this->collector->transaction()->signals->xmlrpc_method = substr( (string) preg_replace( '/[^A-Za-z0-9_.]/', '', (string) $method ), 0, 80 );
	}

	/**
	 * Resolve CLI command at finalization.
	 */
	public function finalize(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			$this->collector->transaction()->signals->cli_command = self::cli_command();
		}
	}

	/**
	 * Transition.
	 *
	 * @param string $name Phase.
	 */
	private function phase( string $name ): void {
		if ( ! $this->collector->active() ) {
			return;
		}
		try {
			$this->collector->transaction()->phase( $name );
		} catch ( \Throwable $e ) {
			$this->collector->abort( $e );
		}
	}

	/**
	 * Main-query view name (bounded: derived from registered types, not URLs).
	 */
	public static function frontend_view(): string {
		if ( is_404() ) {
			return '404';
		}
		if ( get_query_var( 'sitemap' ) ) {
			return 'sitemap';
		}
		if ( is_robots() ) {
			return 'robots';
		}
		if ( is_favicon() ) {
			return 'favicon';
		}
		if ( is_feed() ) {
			return 'feed';
		}
		if ( is_embed() ) {
			return 'embed';
		}
		if ( is_search() ) {
			return 'search';
		}
		if ( is_front_page() ) {
			return 'front-page';
		}
		if ( is_home() ) {
			return 'blog-home';
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			$type = $post instanceof \WP_Post ? $post->post_type : 'post';
			return 'singular/' . sanitize_key( $type );
		}
		if ( is_post_type_archive() ) {
			$type = get_query_var( 'post_type' );
			$type = is_array( $type ) ? (string) reset( $type ) : (string) $type;
			return 'archive/' . ( post_type_exists( $type ) ? sanitize_key( $type ) : 'unknown' );
		}
		if ( is_category() ) {
			return 'taxonomy/category';
		}
		if ( is_tag() ) {
			return 'taxonomy/post_tag';
		}
		if ( is_tax() ) {
			$term = get_queried_object();
			return 'taxonomy/' . ( $term instanceof \WP_Term ? sanitize_key( $term->taxonomy ) : 'unknown' );
		}
		if ( is_author() ) {
			return 'author';
		}
		if ( is_date() ) {
			return 'date';
		}
		if ( is_archive() ) {
			return 'archive';
		}
		return 'other';
	}

	/**
	 * WP-CLI command path, never positional values.
	 */
	public static function cli_command(): string {
		try {
			$runner = \WP_CLI::get_runner();
			$args   = $runner->arguments;
			if ( ! is_array( $args ) || ! $args ) {
				return '(none)';
			}
			$found = $runner->find_command_to_run( $args );
			if ( is_array( $found ) && isset( $found[2] ) && is_array( $found[2] ) ) {
				return substr( implode( ' ', array_map( 'strval', $found[2] ) ), 0, 120 );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return '(unknown)';
	}
}
