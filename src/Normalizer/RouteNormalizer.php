<?php
/**
 * REST route pattern normalization.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Normalizer;

/**
 * Turns a registered REST route regex into a readable template:
 * "/wp/v2/posts/(?P<id>[\d]+)" → "/wp/v2/posts/{id}".
 */
final class RouteNormalizer {

	/**
	 * Normalize a route pattern.
	 *
	 * @param string $pattern Registered route regex.
	 */
	public static function normalize( string $pattern ): string {
		$out    = '';
		$len    = strlen( $pattern );
		$i      = 0;
		$plain  = ltrim( $pattern, '^' );
		$plain  = rtrim( $plain, '$' );
		$len    = strlen( $plain );
		$escape = false;

		while ( $i < $len ) {
			$ch = $plain[ $i ];
			if ( $escape ) {
				$out   .= $ch;
				$escape = false;
				++$i;
				continue;
			}
			if ( '\\' === $ch ) {
				$escape = true;
				++$i;
				continue;
			}
			if ( '(' === $ch ) {
				$end   = self::matching_paren( $plain, $i );
				$group = substr( $plain, $i + 1, $end - $i - 1 );
				if ( preg_match( '/^\?P?<([A-Za-z_][A-Za-z0-9_]*)>/', $group, $m ) ) {
					$out .= '{' . $m[1] . '}';
				} elseif ( str_starts_with( $group, '?:' ) ) {
					$out .= self::normalize( substr( $group, 2 ) );
				} else {
					$out .= '{param}';
				}
				$i = $end + 1;
				// Drop quantifiers applied to the group.
				while ( $i < $len && str_contains( '?*+', $plain[ $i ] ) ) {
					++$i;
				}
				continue;
			}
			if ( str_contains( '?*+[]{}|', $ch ) ) {
				++$i;
				continue;
			}
			$out .= $ch;
			++$i;
		}

		$out = (string) preg_replace( '#/{2,}#', '/', $out );
		return substr( '' === $out ? '/' : $out, 0, 160 );
	}

	/**
	 * Index of the parenthesis closing the one at $start.
	 *
	 * @param string $s     Pattern.
	 * @param int    $start Index of "(".
	 */
	private static function matching_paren( string $s, int $start ): int {
		$depth    = 0;
		$in_class = false;
		$len      = strlen( $s );
		for ( $i = $start; $i < $len; $i++ ) {
			$ch = $s[ $i ];
			if ( '\\' === $ch ) {
				++$i;
				continue;
			}
			if ( $in_class ) {
				if ( ']' === $ch ) {
					$in_class = false;
				}
				continue;
			}
			if ( '[' === $ch ) {
				$in_class = true;
			} elseif ( '(' === $ch ) {
				++$depth;
			} elseif ( ')' === $ch ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}
		return $len - 1;
	}
}
