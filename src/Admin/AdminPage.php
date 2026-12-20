<?php
/**
 * Admin menu and asset loading.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Admin;

use LatencyPilot\Config;
use LatencyPilot\Meta;
use LatencyPilot\Storage\State;

/**
 * Registers the dashboard page (network admin on multisite) and loads the
 * React app only on that page.
 */
final class AdminPage {

	/**
	 * Hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Constructor.
	 *
	 * @param Config $config Settings.
	 * @param string $file   Main plugin file.
	 */
	public function __construct( private Config $config, private string $file ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( $this, 'menu' ) );
		if ( is_multisite() && $this->config->bool( 'allow_site_dashboards' ) ) {
			add_action( 'admin_menu', array( $this, 'menu' ) );
		}
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( is_multisite() ? 'network_admin_notices' : 'admin_notices', array( $this, 'notices' ) );
	}

	/**
	 * Add menu.
	 */
	public function menu(): void {
		$this->hook = (string) add_menu_page(
			__( 'Latency Pilot', 'latency-pilot' ),
			__( 'Latency Pilot', 'latency-pilot' ),
			Meta::CAP_VIEW,
			Meta::SLUG,
			array( $this, 'render' ),
			'dashicons-performance',
			81
		);
	}

	/**
	 * Mount point.
	 */
	public function render(): void {
		echo '<div class="wrap"><h1 class="screen-reader-text">' . esc_html__( 'Performance monitoring', 'latency-pilot' ) . '</h1><div id="latency-pilot-root"></div><noscript>' . esc_html__( 'The Latency Pilot dashboard requires JavaScript.', 'latency-pilot' ) . '</noscript></div>';
	}

	/**
	 * Load assets on our page only.
	 *
	 * @param string $hook Current hook suffix.
	 */
	public function enqueue( $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}
		$dir   = plugin_dir_path( $this->file ) . 'build/';
		$asset = is_readable( $dir . 'index.asset.php' ) ? require $dir . 'index.asset.php' : array(
			'dependencies' => array(),
			'version'      => Meta::VERSION,
		);
		wp_enqueue_script( 'latency-pilot-admin', plugins_url( 'build/index.js', $this->file ), $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( 'latency-pilot-admin', 'latency-pilot', plugin_dir_path( $this->file ) . 'languages' );
		if ( is_readable( $dir . 'style-index.css' ) ) {
			wp_enqueue_style( 'latency-pilot-admin', plugins_url( 'build/style-index.css', $this->file ), array( 'wp-components' ), $asset['version'] );
		}
		wp_add_inline_script(
			'latency-pilot-admin',
			'window.latencyPilotBoot = ' . wp_json_encode(
				array(
					'namespace' => Meta::REST_NAMESPACE,
					'canManage' => current_user_can( Meta::CAP_MANAGE ) && ( ! is_multisite() || is_super_admin() ),
					'version'   => Meta::VERSION,
					'multisite' => is_multisite(),
					'gmtOffset' => (float) get_option( 'gmt_offset', 0 ),
					'timezone'  => wp_timezone_string(),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Health notices (breaker open, storage paused, schema mismatch).
	 */
	public function notices(): void {
		if ( ! current_user_can( Meta::CAP_VIEW ) ) {
			return;
		}
		$state = State::load();
		$link  = esc_url( is_multisite() ? network_admin_url( 'admin.php?page=' . Meta::SLUG . '#/diagnostics' ) : admin_url( 'admin.php?page=' . Meta::SLUG . '#/diagnostics' ) );
		if ( $state->breaker_open( time() ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Latency Pilot paused collection after repeated storage errors. Your site is unaffected.', 'latency-pilot' ) . ' <a href="' . $link . '">' . esc_html__( 'View diagnostics', 'latency-pilot' ) . '</a></p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link escaped above.
		}
		if ( State::STORAGE_PAUSED === $state->get( 'storage_status' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Latency Pilot reached its storage quota and paused collection. It resumes automatically as old data expires.', 'latency-pilot' ) . ' <a href="' . $link . '">' . esc_html__( 'View diagnostics', 'latency-pilot' ) . '</a></p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link escaped above.
		}
		if ( (int) $state->get( 'db_version' ) > \LatencyPilot\Storage\Schema::latest() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Latency Pilot database schema is newer than the installed plugin. Collection is disabled until the plugin is updated.', 'latency-pilot' ) . '</p></div>';
		}
	}
}
