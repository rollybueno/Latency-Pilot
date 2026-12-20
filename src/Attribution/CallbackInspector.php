<?php
/**
 * Describe hook callbacks and their owning components.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Attribution;

use LatencyPilot\Classification\WordPressRegistry;

/**
 * Uses Reflection (only at finalization, only for a handful of callbacks) to
 * locate the file that defines a callback.
 */
final class CallbackInspector {

	/**
	 * Constructor.
	 *
	 * @param ComponentResolver $resolver Resolver.
	 */
	public function __construct( private ComponentResolver $resolver ) {
	}

	/**
	 * Registered callbacks for a hook, excluding Latency Pilot markers.
	 *
	 * @param string $hook  Hook name.
	 * @param int    $limit Maximum callbacks described.
	 * @return list<array{callback: string, component: string, priority: int}>
	 */
	public function for_hook( string $hook, int $limit = 10 ): array {
		global $wp_filter;
		$out = array();
		if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
			return $out;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( WordPressRegistry::is_internal( $callback['function'] ) ) {
					continue;
				}
				if ( count( $out ) >= $limit ) {
					return $out;
				}
				$described             = $this->describe( $callback['function'] );
				$described['priority'] = (int) $priority;
				$out[]                 = $described;
			}
		}
		return $out;
	}

	/**
	 * Describe one callable.
	 *
	 * @param mixed $callback Callable.
	 * @return array{callback: string, component: string, priority: int}
	 */
	public function describe( $callback ): array {
		$name = 'unknown';
		$file = '';
		try {
			if ( $callback instanceof \Closure ) {
				$ref  = new \ReflectionFunction( $callback );
				$name = '{closure}';
				$file = (string) $ref->getFileName();
			} elseif ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$ref  = new \ReflectionMethod( $callback );
				$name = $callback;
				$file = (string) $ref->getFileName();
			} elseif ( is_string( $callback ) && function_exists( $callback ) ) {
				$ref  = new \ReflectionFunction( $callback );
				$name = $callback;
				$file = (string) $ref->getFileName();
			} elseif ( is_array( $callback ) && 2 === count( $callback ) ) {
				$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
				$ref   = new \ReflectionMethod( $class, (string) $callback[1] );
				$name  = $class . ( is_object( $callback[0] ) ? '->' : '::' ) . $callback[1];
				$file  = (string) $ref->getFileName();
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$ref  = new \ReflectionMethod( $callback, '__invoke' );
				$name = get_class( $callback ) . '->__invoke';
				$file = (string) $ref->getFileName();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return array(
			'callback'  => substr( $name, 0, 191 ),
			'component' => '' === $file ? ComponentResolver::OTHER : $this->resolver->resolve( $file ),
			'priority'  => 10,
		);
	}

	/**
	 * Single owning component for a set of callbacks: the extension if exactly
	 * one extension is involved, "multiple" for several, otherwise core/other.
	 *
	 * @param list<array{callback: string, component: string, priority: int}> $callbacks Callbacks.
	 */
	public static function owner( array $callbacks ): string {
		$extensions = array();
		$other      = '';
		foreach ( $callbacks as $cb ) {
			if ( ComponentResolver::is_extension( $cb['component'] ) ) {
				$extensions[ $cb['component'] ] = true;
			} elseif ( '' === $other ) {
				$other = $cb['component'];
			}
		}
		if ( 1 === count( $extensions ) ) {
			return (string) array_key_first( $extensions );
		}
		if ( count( $extensions ) > 1 ) {
			return 'multiple';
		}
		return $other;
	}
}
