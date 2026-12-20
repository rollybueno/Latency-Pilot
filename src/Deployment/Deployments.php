<?php
/**
 * Deployment markers: capture and storage.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Deployment;

use LatencyPilot\Storage\DatabaseWriter;
use LatencyPilot\Storage\Tables;

/**
 * Records markers from plugin/theme/core upgrades, manual entries, WP-CLI and
 * deployment pipelines. Markers only establish *when* something changed;
 * comparisons around them show correlation, not causation.
 */
final class Deployments {

	public const SOURCES = array( 'plugin_install', 'plugin_update', 'theme_install', 'theme_update', 'core_update', 'manual', 'cli', 'pipeline' );

	/**
	 * Versions captured before an upgrade.
	 *
	 * @var array<string, string>
	 */
	private array $before = array();

	/**
	 * Attach upgrader hooks.
	 */
	public function register(): void {
		add_filter( 'upgrader_pre_install', array( $this, 'capture_before' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'on_upgrade' ), 10, 2 );
		add_action( '_core_updated_successfully', array( $this, 'on_core_update' ), 10, 1 );
	}

	/**
	 * Remember the installed version before an update.
	 *
	 * @param mixed $result     Pass-through.
	 * @param mixed $hook_extra Upgrader context.
	 * @return mixed
	 */
	public function capture_before( $result, $hook_extra ) {
		try {
			if ( is_array( $hook_extra ) && ! empty( $hook_extra['plugin'] ) ) {
				$this->before[ 'plugin:' . $hook_extra['plugin'] ] = self::plugin_version( (string) $hook_extra['plugin'] );
			} elseif ( is_array( $hook_extra ) && ! empty( $hook_extra['theme'] ) ) {
				$theme = wp_get_theme( (string) $hook_extra['theme'] );
				$this->before[ 'theme:' . $hook_extra['theme'] ] = $theme->exists() ? (string) $theme->get( 'Version' ) : '';
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $result;
	}

	/**
	 * Record plugin/theme installs and updates.
	 *
	 * @param mixed $upgrader   Upgrader.
	 * @param mixed $hook_extra Context.
	 */
	public function on_upgrade( $upgrader, $hook_extra ): void {
		try {
			if ( ! is_array( $hook_extra ) || empty( $hook_extra['type'] ) || empty( $hook_extra['action'] ) ) {
				return;
			}
			$type   = (string) $hook_extra['type'];
			$action = (string) $hook_extra['action'];
			if ( 'plugin' === $type ) {
				$plugins = (array) ( $hook_extra['plugins'] ?? ( isset( $hook_extra['plugin'] ) ? array( $hook_extra['plugin'] ) : array() ) );
				if ( 'install' === $action && ! $plugins && is_object( $upgrader ) && method_exists( $upgrader, 'plugin_info' ) ) {
					$plugins = array_filter( array( (string) $upgrader->plugin_info() ) );
				}
				foreach ( $plugins as $plugin ) {
					$plugin = (string) $plugin;
					$data   = self::plugin_data( $plugin );
					self::record(
						array(
							'source'       => 'install' === $action ? 'plugin_install' : 'plugin_update',
							'label'        => '' !== $data['name'] ? $data['name'] : $plugin,
							'component'    => 'plugin:' . preg_replace( '/\.php$/', '', explode( '/', $plugin )[0] ),
							'version_from' => $this->before[ 'plugin:' . $plugin ] ?? '',
							'version_to'   => $data['version'],
						)
					);
				}
			} elseif ( 'theme' === $type ) {
				$themes = (array) ( $hook_extra['themes'] ?? ( isset( $hook_extra['theme'] ) ? array( $hook_extra['theme'] ) : array() ) );
				foreach ( $themes as $slug ) {
					$theme = wp_get_theme( (string) $slug );
					self::record(
						array(
							'source'       => 'install' === $action ? 'theme_install' : 'theme_update',
							'label'        => $theme->exists() ? (string) $theme->get( 'Name' ) : (string) $slug,
							'component'    => 'theme:' . $slug,
							'version_from' => $this->before[ 'theme:' . $slug ] ?? '',
							'version_to'   => $theme->exists() ? (string) $theme->get( 'Version' ) : '',
						)
					);
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Record a core update.
	 *
	 * @param string $version New version.
	 */
	public function on_core_update( $version ): void {
		try {
			self::record(
				array(
					'source'     => 'core_update',
					'label'      => 'WordPress',
					'component'  => 'core',
					'version_to' => (string) $version,
				)
			);
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Insert a marker.
	 *
	 * @param array<string, mixed> $data Marker fields.
	 * @return int Inserted id.
	 */
	public static function record( array $data ): int {
		global $wpdb;
		$source   = in_array( $data['source'] ?? '', self::SOURCES, true ) ? (string) $data['source'] : 'manual';
		$clean    = static fn( $v, int $max ): string => substr( sanitize_text_field( (string) $v ), 0, $max );
		$commit   = strtolower( (string) preg_replace( '/[^0-9a-f]/i', '', (string) ( $data['commit_hash'] ?? '' ) ) );
		$row      = array(
			'blog_id'      => function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1,
			'created_ms'   => isset( $data['created_ms'] ) ? (int) $data['created_ms'] : (int) floor( microtime( true ) * 1000 ),
			'source'       => $source,
			'label'        => $clean( $data['label'] ?? '', 191 ),
			'component'    => $clean( $data['component'] ?? '', 100 ),
			'version_from' => $clean( $data['version_from'] ?? '', 64 ),
			'version_to'   => $clean( $data['version_to'] ?? '', 64 ),
			'commit_hash'  => substr( $commit, 0, 64 ),
			'meta'         => null,
		);
		$suppress = $wpdb->suppress_errors( true );
		try {
			DatabaseWriter::insert( Tables::name( Tables::DEPLOYMENTS ), array( $row ) );
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Markers in a range.
	 *
	 * @param int            $from_s   Start (s).
	 * @param int            $to_s     End (s).
	 * @param int[]|null $blog_ids Blogs.
	 * @param int            $limit    Limit.
	 * @return list<array<string, mixed>>
	 */
	public static function in_range( int $from_s, int $to_s, ?array $blog_ids, int $limit = 200 ): array {
		global $wpdb;
		$t    = Tables::name( Tables::DEPLOYMENTS );
		$sql  = 'created_ms >= %d AND created_ms < %d';
		$args = array( $from_s * 1000, $to_s * 1000 );
		if ( null !== $blog_ids ) {
			$ids  = $blog_ids ? $blog_ids : array( -1 );
			$sql .= ' AND blog_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$args = array_merge( $args, $ids );
		}
		$args[] = max( 1, min( 1000, $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, blog_id, created_ms, source, label, component, version_from, version_to, commit_hash FROM {$t} WHERE {$sql} ORDER BY created_ms DESC LIMIT %d", $args ), ARRAY_A );
		return array_map(
			static fn( array $r ): array => array(
				'id'           => (int) $r['id'],
				'blog_id'      => (int) $r['blog_id'],
				'created_ms'   => (int) $r['created_ms'],
				'source'       => (string) $r['source'],
				'label'        => (string) $r['label'],
				'component'    => (string) $r['component'],
				'version_from' => (string) $r['version_from'],
				'version_to'   => (string) $r['version_to'],
				'commit_hash'  => (string) $r['commit_hash'],
			),
			$rows
		);
	}

	/**
	 * Plugin version.
	 *
	 * @param string $plugin Plugin basename.
	 */
	private static function plugin_version( string $plugin ): string {
		return self::plugin_data( $plugin )['version'];
	}

	/**
	 * Plugin name and version.
	 *
	 * @param string $plugin Plugin basename.
	 * @return array{name: string, version: string}
	 */
	private static function plugin_data( string $plugin ): array {
		$file = WP_PLUGIN_DIR . '/' . $plugin;
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_readable( $file ) ) {
			return array(
				'name'    => '',
				'version' => '',
			);
		}
		$data = get_plugin_data( $file, false, false );
		return array(
			'name'    => (string) ( $data['Name'] ?? '' ),
			'version' => (string) ( $data['Version'] ?? '' ),
		);
	}
}
