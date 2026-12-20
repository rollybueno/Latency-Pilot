<?php
/**
 * SQL fingerprinting.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Normalizer;

/**
 * Replaces every literal with "?" so that queries differing only in values
 * share a fingerprint and no values are persisted.
 */
final class SqlNormalizer {

	private const MAX_LENGTH = 1000;

	/**
	 * Normalized SQL with literals removed.
	 *
	 * @param string $sql Raw SQL.
	 */
	public static function normalize( string $sql ): string {
		$sql = substr( $sql, 0, 20000 );

		// Comments.
		$sql = (string) preg_replace( '#/\*.*?\*/#s', ' ', $sql );
		$sql = (string) preg_replace( '/(?:--|#)[^\r\n]*/', ' ', $sql );

		// Quoted strings (handles backslash and doubled-quote escapes).
		$sql = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'/s", '?', $sql );
		$sql = (string) preg_replace( '/"(?:[^"\\\\]|\\\\.|"")*"/s', '?', $sql );

		// Hex, binary and numeric literals not part of identifiers.
		$sql = (string) preg_replace( '/\b0x[0-9a-f]+\b/i', '?', $sql );
		$sql = (string) preg_replace( '/(?<![\w$`.])-?\d+(?:\.\d+)?(?:e[+-]?\d+)?(?![\w$`])/i', '?', $sql );

		// Collapse lists.
		$sql = (string) preg_replace( '/\bIN\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/i', 'IN (…)', $sql );
		$sql = (string) preg_replace( '/\bVALUES\s*(\(\s*[?,\s]*\))(?:\s*,\s*\(\s*[?,\s]*\))+/i', 'VALUES $1 …', $sql );

		$sql = trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
		return substr( $sql, 0, self::MAX_LENGTH );
	}

	/**
	 * Stable fingerprint hash.
	 *
	 * @param string $sql Raw SQL.
	 */
	public static function fingerprint( string $sql ): string {
		return md5( strtolower( self::normalize( $sql ) ) );
	}

	/**
	 * Statement verb (SELECT, INSERT, …).
	 *
	 * @param string $sql Raw SQL.
	 */
	public static function verb( string $sql ): string {
		return preg_match( '/^\s*(?:\(\s*)?([a-z]+)/i', $sql, $m ) ? strtoupper( $m[1] ) : 'OTHER';
	}
}
