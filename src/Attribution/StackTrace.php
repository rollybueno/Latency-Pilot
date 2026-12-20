<?php
/**
 * Sanitized stack traces and originating component detection.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Attribution;

/**
 * Turns a raw backtrace into bounded, path-relative frames without arguments,
 * and finds the first frame that belongs to a plugin, theme or mu-plugin.
 */
final class StackTrace {

	/**
	 * Capture the current stack.
	 *
	 * @param ComponentResolver $resolver Resolver.
	 * @param int               $depth    Maximum frames kept.
	 * @return array{frames: list<array{file: string, line: int, call: string, component: string}>, component: string, caller: string, truncated: bool}
	 */
	public static function capture( ComponentResolver $resolver, int $depth ): array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Arguments are ignored; frames are sanitized.
		$raw = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, $depth + 30 );
		return self::from_raw( $raw, $resolver, $depth );
	}

	/**
	 * Process a raw backtrace (innermost first).
	 *
	 * @param array<int, array<string, mixed>> $raw      Frames from debug_backtrace().
	 * @param ComponentResolver                $resolver Resolver.
	 * @param int                              $depth    Maximum frames kept.
	 * @return array{frames: list<array{file: string, line: int, call: string, component: string}>, component: string, caller: string, truncated: bool}
	 */
	public static function from_raw( array $raw, ComponentResolver $resolver, int $depth ): array {
		$frames    = array();
		$component = ComponentResolver::CORE;
		$caller    = '';
		$found     = false;
		$count     = count( $raw );

		for ( $i = 0; $i < $count; $i++ ) {
			$frame = $raw[ $i ];
			$file  = isset( $frame['file'] ) ? (string) $frame['file'] : '';
			$owner = '' === $file ? ComponentResolver::OTHER : $resolver->resolve( $file );
			if ( ComponentResolver::SELF === $owner || ( isset( $frame['class'] ) && str_starts_with( (string) $frame['class'], 'LatencyPilot\\' ) ) ) {
				continue;
			}

			if ( ! $found && ComponentResolver::is_extension( $owner ) ) {
				$found     = true;
				$component = $owner;
				// The code at $frame's file:line runs inside the function of the next frame.
				$caller = isset( $raw[ $i + 1 ] ) ? self::call_name( $raw[ $i + 1 ] ) : '{main}';
			}

			if ( count( $frames ) < $depth ) {
				$frames[] = array(
					'file'      => '' === $file ? '[internal]' : $resolver->relative( $file ),
					'line'      => isset( $frame['line'] ) ? (int) $frame['line'] : 0,
					'call'      => self::call_name( $frame ),
					'component' => $owner,
				);
			}
		}

		return array(
			'frames'    => $frames,
			'component' => $component,
			'caller'    => $caller,
			'truncated' => count( $frames ) >= $depth && $count > $depth,
		);
	}

	/**
	 * "Class::method" / "Class->method" / "function".
	 *
	 * @param array<string, mixed> $frame Frame.
	 */
	public static function call_name( array $frame ): string {
		$fn = isset( $frame['function'] ) ? (string) $frame['function'] : '';
		if ( str_contains( $fn, '{closure' ) ) {
			$fn = '{closure}';
		}
		$name = isset( $frame['class'] ) ? $frame['class'] . ( $frame['type'] ?? '::' ) . $fn : $fn;
		return substr( (string) $name, 0, 191 );
	}
}
