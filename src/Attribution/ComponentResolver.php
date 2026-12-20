<?php
/**
 * Maps file paths to WordPress components.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Attribution;

/**
 * Resolves "core", "plugin:<slug>", "mu-plugin:<slug>", "theme:<slug>",
 * "dropin:<file>" or "other" from an absolute file path.
 */
final class ComponentResolver {

	public const CORE  = 'core';
	public const OTHER = 'other';
	public const SELF  = 'latency-pilot';

	/**
	 * Normalized directories with trailing slash.
	 *
	 * @var array<string, string>
	 */
	private array $dirs;

	/**
	 * Theme roots.
	 *
	 * @var list<string>
	 */
	private array $theme_roots;

	/**
	 * Real path → symlinked path for symlinked plugins.
	 *
	 * @var array<string, string>
	 */
	private array $symlinks;

	/**
	 * Memoized lookups.
	 *
	 * @var array<string, string>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @param string                $abspath       WordPress root.
	 * @param string                $content_dir   WP_CONTENT_DIR.
	 * @param string                $plugin_dir    WP_PLUGIN_DIR.
	 * @param string                $mu_plugin_dir WPMU_PLUGIN_DIR.
	 * @param string[]          $theme_roots   Theme root directories.
	 * @param string                $self_dir      Latency Pilot's own directory.
	 * @param array<string, string> $symlinks      Real plugin dir → symlink dir.
	 */
	public function __construct( string $abspath, string $content_dir, string $plugin_dir, string $mu_plugin_dir, array $theme_roots, string $self_dir, array $symlinks = array() ) {
		$this->dirs        = array(
			'abspath' => self::dir( $abspath ),
			'content' => self::dir( $content_dir ),
			'plugins' => self::dir( $plugin_dir ),
			'mu'      => self::dir( $mu_plugin_dir ),
			'self'    => self::dir( $self_dir ),
		);
		$this->theme_roots = array_map( array( self::class, 'dir' ), $theme_roots );
		$this->symlinks    = array();
		foreach ( $symlinks as $real => $link ) {
			$this->symlinks[ self::dir( $real ) ] = self::dir( $link );
		}
	}

	/**
	 * Build from WordPress constants.
	 */
	public static function from_wordpress(): self {
		global $wp_theme_directories, $wp_plugin_paths;
		$roots = is_array( $wp_theme_directories ) && $wp_theme_directories ? array_values( $wp_theme_directories ) : array( WP_CONTENT_DIR . '/themes' );
		return new self(
			ABSPATH,
			WP_CONTENT_DIR,
			WP_PLUGIN_DIR,
			defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins',
			$roots,
			dirname( __DIR__, 2 ),
			is_array( $wp_plugin_paths ) ? $wp_plugin_paths : array()
		);
	}

	/**
	 * Normalize a directory path with a trailing slash.
	 *
	 * @param string $path Path.
	 */
	public static function dir( string $path ): string {
		return rtrim( str_replace( '\\', '/', $path ), '/' ) . '/';
	}

	/**
	 * Resolve a component.
	 *
	 * @param string $file Absolute file path.
	 */
	public function resolve( string $file ): string {
		if ( '' === $file ) {
			return self::OTHER;
		}
		if ( isset( $this->cache[ $file ] ) ) {
			return $this->cache[ $file ];
		}
		$path = $this->unlink( str_replace( '\\', '/', $file ) );

		$component = self::OTHER;
		if ( str_starts_with( $path, $this->dirs['self'] ) ) {
			$component = self::SELF;
		} elseif ( str_starts_with( $path, $this->dirs['mu'] ) ) {
			$component = 'mu-plugin:' . self::first_segment( substr( $path, strlen( $this->dirs['mu'] ) ) );
		} elseif ( str_starts_with( $path, $this->dirs['plugins'] ) ) {
			$component = 'plugin:' . self::first_segment( substr( $path, strlen( $this->dirs['plugins'] ) ) );
		} else {
			foreach ( $this->theme_roots as $root ) {
				if ( str_starts_with( $path, $root ) ) {
					$component = 'theme:' . self::first_segment( substr( $path, strlen( $root ) ) );
					break;
				}
			}
			if ( self::OTHER === $component ) {
				if ( str_starts_with( $path, $this->dirs['content'] ) ) {
					$rest      = substr( $path, strlen( $this->dirs['content'] ) );
					$component = str_contains( $rest, '/' ) ? self::OTHER : 'dropin:' . $rest;
				} elseif ( str_starts_with( $path, $this->dirs['abspath'] . 'wp-includes/' ) || str_starts_with( $path, $this->dirs['abspath'] . 'wp-admin/' ) ) {
					$component = self::CORE;
				} elseif ( str_starts_with( $path, $this->dirs['abspath'] ) && ! str_contains( substr( $path, strlen( $this->dirs['abspath'] ) ), '/' ) ) {
					$component = self::CORE;
				}
			}
		}

		if ( count( $this->cache ) < 512 ) {
			$this->cache[ $file ] = $component;
		}
		return $component;
	}

	/**
	 * Whether a component is third-party code (not core, not Latency Pilot).
	 *
	 * @param string $component Component.
	 */
	public static function is_extension( string $component ): bool {
		return ! in_array( $component, array( self::CORE, self::SELF, self::OTHER, 'unknown', 'multiple', '' ), true );
	}

	/**
	 * Path relative to the WordPress root, for display. Never absolute.
	 *
	 * @param string $file Absolute file path.
	 */
	public function relative( string $file ): string {
		$path = $this->unlink( str_replace( '\\', '/', $file ) );
		if ( str_starts_with( $path, $this->dirs['abspath'] ) ) {
			return substr( $path, strlen( $this->dirs['abspath'] ) );
		}
		if ( str_starts_with( $path, $this->dirs['content'] ) ) {
			return 'wp-content/' . substr( $path, strlen( $this->dirs['content'] ) );
		}
		return '…/' . basename( $path );
	}

	/**
	 * Map a symlink-resolved path back to its plugin directory path.
	 *
	 * @param string $path Path.
	 */
	private function unlink( string $path ): string {
		foreach ( $this->symlinks as $real => $link ) {
			if ( str_starts_with( $path, $real ) ) {
				return $link . substr( $path, strlen( $real ) );
			}
		}
		return $path;
	}

	/**
	 * First path segment, without ".php" for single-file plugins.
	 *
	 * @param string $rest Relative path.
	 */
	private static function first_segment( string $rest ): string {
		$segment = explode( '/', $rest, 2 )[0];
		$segment = (string) preg_replace( '/\.php$/', '', $segment );
		return substr( (string) preg_replace( '/[^A-Za-z0-9_\-.]/', '', $segment ), 0, 80 );
	}
}
