<?php
/**
 * Redaction of sensitive values before persistence.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Privacy;

/**
 * Applied to every free-form string that reaches storage.
 */
final class Redactor {

	public const REDACTED = '[redacted]';

	private const SENSITIVE_KEYS = 'password|passwd|pwd|pass|secret|token|access[_-]?token|refresh[_-]?token|api[_-]?key|apikey|access[_-]?key|private[_-]?key|client[_-]?secret|auth|authorization|nonce|_wpnonce|session|sessid|cookie|signature|sig|key|credential|otp|pin';

	/**
	 * Path prefixes replaced with nothing (WordPress root etc.).
	 *
	 * @var list<string>
	 */
	private array $path_prefixes;

	/**
	 * Constructor.
	 *
	 * @param string[] $path_prefixes Absolute prefixes to strip from file paths.
	 */
	public function __construct( array $path_prefixes = array() ) {
		$prefixes = array();
		foreach ( $path_prefixes as $p ) {
			$p = rtrim( str_replace( '\\', '/', $p ), '/' ) . '/';
			if ( strlen( $p ) > 1 ) {
				$prefixes[] = $p;
			}
		}
		usort( $prefixes, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$this->path_prefixes = $prefixes;
	}

	/**
	 * Redact a free-form string.
	 *
	 * @param string $s   Input.
	 * @param int    $max Maximum length after redaction.
	 */
	public function string( string $s, int $max = 500 ): string {
		if ( '' === $s ) {
			return $s;
		}
		$s = substr( $s, 0, 8192 );

		foreach ( $this->path_prefixes as $prefix ) {
			$s = str_replace( $prefix, '', $s );
		}
		$s = (string) preg_replace( '#/(home|Users|var/www/vhosts)/[^/\s]+/#', '/$1/[user]/', $s );

		// URLs: keep scheme/host/path, drop query and credentials.
		$s = (string) preg_replace( '#\b([a-z][a-z0-9+.\-]*://)[^\s/@:]+(?::[^\s/@]*)?@#i', '$1[redacted]@', $s );
		$s = (string) preg_replace( '#(\b[a-z][a-z0-9+.\-]*://[^\s?\#"\']+)\?[^\s\#"\']*#i', '$1?[query]', $s );

		// Authorization schemes.
		$s = (string) preg_replace( '/\b(bearer|basic|digest|token)\s+[A-Za-z0-9\-._~+\/]+=*/i', '$1 ' . self::REDACTED, $s );

		// key=value / key: value / "key":"value".
		$s = (string) preg_replace(
			'/(["\']?\b[\w\-]*(?:' . self::SENSITIVE_KEYS . ')[\w\-]*["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s&,;"\'}]+)/i',
			'$1' . self::REDACTED,
			$s
		);

		// JWTs, e-mail addresses, IP addresses, long opaque tokens.
		$s = (string) preg_replace( '/\beyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]*/', '[token]', $s );
		$s = (string) preg_replace( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $s );
		$s = (string) preg_replace( '/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', $s );
		$s = (string) preg_replace( '/\b(?:[0-9a-f]{1,4}:){4,7}[0-9a-f]{1,4}\b/i', '[ip]', $s );
		$s = (string) preg_replace( '/\b(?=[A-Za-z0-9_\-]*\d)(?=[A-Za-z0-9_\-]*[A-Za-z])[A-Za-z0-9_\-]{32,}\b/', '[token]', $s );

		if ( strlen( $s ) > $max ) {
			$s = ( function_exists( 'mb_strcut' ) ? mb_strcut( $s, 0, $max, 'UTF-8' ) : substr( $s, 0, $max ) ) . '…';
		}
		return $s;
	}

	/**
	 * Redact untrusted metadata (public API input): scalars only, bounded.
	 *
	 * @param array<mixed> $meta Metadata.
	 * @return array<string, scalar|null>
	 */
	public function user_meta( array $meta ): array {
		$out = array();
		foreach ( $meta as $key => $value ) {
			if ( count( $out ) >= 20 ) {
				break;
			}
			$key = substr( (string) preg_replace( '/[^a-z0-9_]/', '_', strtolower( (string) $key ) ), 0, 40 );
			if ( '' === $key ) {
				continue;
			}
			if ( preg_match( '/' . self::SENSITIVE_KEYS . '/i', $key ) ) {
				$out[ $key ] = self::REDACTED;
			} elseif ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
				$out[ $key ] = $value;
			} elseif ( is_string( $value ) || ( is_object( $value ) && method_exists( $value, '__toString' ) ) ) {
				$out[ $key ] = $this->string( (string) $value, 200 );
			}
		}
		return $out;
	}

	/**
	 * Redact internally produced metadata recursively (strings only).
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Remaining depth.
	 * @return mixed
	 */
	public function internal( $value, int $depth = 4 ) {
		if ( is_string( $value ) ) {
			return $this->string( $value, 500 );
		}
		if ( is_array( $value ) ) {
			if ( $depth <= 0 ) {
				return '[…]';
			}
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ $k ] = $this->internal( $v, $depth - 1 );
			}
			return $out;
		}
		return is_scalar( $value ) || null === $value ? $value : null;
	}
}
