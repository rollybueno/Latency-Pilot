<?php
/**
 * Outbound URL normalization.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Normalizer;

/**
 * Reduces an outbound URL to host + templated path. Query strings, fragments
 * and credentials are always discarded.
 */
final class UrlNormalizer {

	private const MAX_SEGMENTS = 8;

	/**
	 * Normalize.
	 *
	 * @param string $url URL.
	 * @return array{host: string, endpoint: string, scheme: string}
	 */
	public static function normalize( string $url ): array {
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure function, also used outside WordPress in tests.
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return array(
				'host'     => '(invalid)',
				'endpoint' => '/',
				'scheme'   => '',
			);
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) preg_replace( '/[^A-Za-z0-9.\-\[\]:]/', '', (string) $parts['host'] ) );
		if ( isset( $parts['port'] ) ) {
			$default = ( 'https' === $scheme && 443 === $parts['port'] ) || ( 'http' === $scheme && 80 === $parts['port'] );
			if ( ! $default ) {
				$host .= ':' . (int) $parts['port'];
			}
		}

		return array(
			'host'     => substr( $host, 0, 191 ),
			'endpoint' => self::path( (string) ( $parts['path'] ?? '/' ) ),
			'scheme'   => $scheme,
		);
	}

	/**
	 * Template a path.
	 *
	 * @param string $path URL path.
	 */
	public static function path( string $path ): string {
		$segments = array();
		$all      = array_values( array_filter( explode( '/', $path ), static fn( string $s ): bool => '' !== $s ) );
		foreach ( array_slice( $all, 0, self::MAX_SEGMENTS ) as $segment ) {
			$segments[] = self::segment( rawurldecode( $segment ) );
		}
		$out = '/' . implode( '/', $segments );
		if ( count( $all ) > self::MAX_SEGMENTS ) {
			$out .= '/…';
		}
		return substr( $out, 0, 191 );
	}

	/**
	 * Template one path segment.
	 *
	 * @param string $s Decoded segment.
	 */
	public static function segment( string $s ): string {
		if ( preg_match( '/^\d+$/', $s ) ) {
			return '{id}';
		}
		if ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $s ) ) {
			return '{uuid}';
		}
		if ( str_contains( $s, '@' ) ) {
			return '{email}';
		}
		if ( preg_match( '/^[0-9a-f]{16,}$/i', $s ) ) {
			return '{hash}';
		}
		if ( strlen( $s ) >= 20 && preg_match( '/^[A-Za-z0-9_\-+=.]+$/', $s ) && preg_match( '/\d/', $s ) && preg_match( '/[A-Za-z]/', $s ) ) {
			return '{token}';
		}
		if ( ( strlen( $s ) >= 6 && preg_match( '/\d{3,}/', $s ) ) || ( strlen( $s ) >= 10 && preg_match_all( '/\d/', $s ) >= 3 ) ) {
			return '{id}';
		}
		$s = (string) preg_replace( '/[^A-Za-z0-9_\-.~:,]/', '', $s );
		return '' === $s ? '{x}' : substr( $s, 0, 64 );
	}
}
