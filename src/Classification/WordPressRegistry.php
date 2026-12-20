<?php
/**
 * Registry backed by WordPress globals.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Classification;

/**
 * Queries WordPress's registered hooks, post types, taxonomies and admin pages.
 */
final class WordPressRegistry implements Registry {

	/**
	 * Has callbacks other than Latency Pilot markers.
	 *
	 * @param string $hook Hook name.
	 */
	public function has_callbacks( string $hook ): bool {
		global $wp_filter;
		if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
			return false;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( ! self::is_internal( $callback['function'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a callback belongs to Latency Pilot.
	 *
	 * @param mixed $callback Callback.
	 */
	public static function is_internal( $callback ): bool {
		if ( is_array( $callback ) && isset( $callback[0] ) && is_object( $callback[0] ) ) {
			return str_starts_with( get_class( $callback[0] ), 'LatencyPilot\\' );
		}
		return false;
	}

	/**
	 * Post type registered.
	 *
	 * @param string $post_type Post type.
	 */
	public function post_type_exists( string $post_type ): bool {
		return function_exists( 'post_type_exists' ) && post_type_exists( $post_type );
	}

	/**
	 * Taxonomy registered.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function taxonomy_exists( string $taxonomy ): bool {
		return function_exists( 'taxonomy_exists' ) && taxonomy_exists( $taxonomy );
	}

	/**
	 * Admin page registered via add_menu_page()/add_submenu_page().
	 *
	 * @param string $page Page slug.
	 */
	public function admin_page_registered( string $page ): bool {
		global $_registered_pages;
		if ( ! is_array( $_registered_pages ) ) {
			return false;
		}
		$needle = '_page_' . $page;
		foreach ( array_keys( $_registered_pages ) as $hookname ) {
			if ( str_ends_with( (string) $hookname, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}
