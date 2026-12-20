<?php
/**
 * Option storage scoped to the install.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Storage;

/**
 * Network options on multisite (one configuration per network), regular
 * autoloaded options on single site.
 *
 * WordPress's *_site_option() functions fall back to *_option() with
 * autoload disabled on single-site installs, which would cost one extra query
 * per request for each option read on the monitored request path.
 */
final class Options {

	/**
	 * Read.
	 *
	 * @param string $key      Option name.
	 * @param mixed  $fallback Value when missing.
	 * @return mixed
	 */
	public static function get( string $key, $fallback = false ) {
		return is_multisite() ? get_site_option( $key, $fallback ) : get_option( $key, $fallback );
	}

	/**
	 * Create or update (autoloaded on single site).
	 *
	 * @param string $key   Option name.
	 * @param mixed  $value Value.
	 */
	public static function update( string $key, $value ): bool {
		return is_multisite() ? update_site_option( $key, $value ) : update_option( $key, $value, true );
	}

	/**
	 * Delete.
	 *
	 * @param string $key Option name.
	 */
	public static function delete( string $key ): bool {
		return is_multisite() ? delete_site_option( $key ) : delete_option( $key );
	}
}
