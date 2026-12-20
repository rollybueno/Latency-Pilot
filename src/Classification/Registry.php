<?php
/**
 * Read-only view of what WordPress has registered.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Classification;

/**
 * Lets the classifier decide whether request-supplied values correspond to
 * something the site actually registered (cardinality control).
 */
interface Registry {

	/**
	 * Whether a hook has callbacks other than Latency Pilot's own markers.
	 *
	 * @param string $hook Hook name.
	 */
	public function has_callbacks( string $hook ): bool;

	/**
	 * Whether a post type is registered.
	 *
	 * @param string $post_type Post type.
	 */
	public function post_type_exists( string $post_type ): bool;

	/**
	 * Whether a taxonomy is registered.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function taxonomy_exists( string $taxonomy ): bool;

	/**
	 * Whether an admin page slug is registered.
	 *
	 * @param string $page Page slug from admin.php?page=.
	 */
	public function admin_page_registered( string $page ): bool;
}
