<?php
/**
 * Immutable snapshot of the inbound request.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Classification;

/**
 * Only the request properties needed for classification are captured. Values
 * are restricted to a safe character set and length at capture time; query
 * string values other than the few routing parameters are never read.
 */
final class RequestContext {

	/**
	 * Constructor.
	 *
	 * @param string                $method HTTP method or "CLI".
	 * @param string                $path   URL path without query string.
	 * @param string                $script Executed script relative to the WordPress root, e.g. "wp-admin/post.php".
	 * @param array<string, string> $params Allow-listed routing parameters (action, page, post_type, taxonomy, rest_route).
	 * @param bool                  $is_cli Running under the CLI SAPI.
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $path,
		public readonly string $script,
		public readonly array $params,
		public readonly bool $is_cli
	) {
	}

	/**
	 * Build from PHP superglobals.
	 *
	 * @param string $abspath WordPress root directory.
	 */
	public static function from_globals( string $abspath ): self {
		$is_cli = 'cli' === PHP_SAPI;
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification -- Read-only routing values, sanitized by self::clean().
		$method = $is_cli ? 'CLI' : strtoupper( self::clean( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ), 10, '/[^A-Za-z]/' ) );
		$uri    = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$script = (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' );

		$params = array();
		foreach ( array( 'action', 'page', 'post_type', 'taxonomy', 'rest_route' ) as $key ) {
			$value = $_GET[ $key ] ?? ( $_POST[ $key ] ?? null );
			if ( is_string( $value ) ) {
				$clean = 'rest_route' === $key ? self::clean( $value, 200, '#[^A-Za-z0-9_\-./]#' ) : self::clean( $value, 100, '/[^A-Za-z0-9_\-.:]/' );
				if ( '' !== $clean ) {
					$params[ $key ] = $clean;
				}
			}
		}
		// phpcs:enable

		$path = (string) parse_url( $uri, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- wp_parse_url() is not loaded yet.
		$path = self::clean( $path, 500, '#[^A-Za-z0-9_\-./~%@+]#' );

		return new self( $method ? $method : 'GET', $path, self::relative_script( $script, $abspath ), $params, $is_cli );
	}

	/**
	 * Script path relative to the WordPress root.
	 *
	 * @param string $script  Absolute script path.
	 * @param string $abspath WordPress root.
	 */
	public static function relative_script( string $script, string $abspath ): string {
		$script = str_replace( '\\', '/', $script );
		$root   = rtrim( str_replace( '\\', '/', $abspath ), '/' );
		$prefix = $root . '/';
		if ( '' !== $root && str_starts_with( $script, $prefix ) ) {
			$script = substr( $script, strlen( $prefix ) );
		} else {
			$script = basename( $script );
		}
		return self::clean( $script, 200, '#[^A-Za-z0-9_\-./]#' );
	}

	/**
	 * Strip disallowed characters and truncate.
	 *
	 * @param string $value   Raw value.
	 * @param int    $max     Maximum length.
	 * @param string $pattern Pattern of characters to remove.
	 */
	public static function clean( string $value, int $max, string $pattern ): string {
		return substr( (string) preg_replace( $pattern, '', $value ), 0, $max );
	}

	/**
	 * Allow-listed parameter.
	 *
	 * @param string $key Parameter name.
	 */
	public function param( string $key ): string {
		return $this->params[ $key ] ?? '';
	}

	/**
	 * Whether the request targets the REST API, judged from the URL only.
	 *
	 * @param string $rest_prefix URL prefix, normally "wp-json".
	 */
	public function looks_like_rest( string $rest_prefix = 'wp-json' ): bool {
		return '' !== $this->param( 'rest_route' ) || str_contains( $this->path, '/' . trim( $rest_prefix, '/' ) . '/' ) || str_ends_with( $this->path, '/' . trim( $rest_prefix, '/' ) );
	}
}
