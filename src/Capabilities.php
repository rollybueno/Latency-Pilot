<?php
/**
 * Dedicated capabilities.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot;

/**
 * Two capabilities, latency_pilot_view and latency_pilot_manage. Granted to the administrator role on
 * activation (single site). On multisite, super admins have them implicitly;
 * site administrators receive view access only when "allow site dashboards"
 * is enabled, and only for their own site's data.
 */
final class Capabilities {

	/**
	 * Attach filters.
	 *
	 * @param Config $config Settings.
	 */
	public static function register( Config $config ): void {
		if ( is_multisite() && $config->bool( 'allow_site_dashboards' ) ) {
			add_filter(
				'user_has_cap',
				static function ( $allcaps ) {
					if ( is_array( $allcaps ) && ! empty( $allcaps['manage_options'] ) ) {
						$allcaps[ Meta::CAP_VIEW ] = true;
					}
					return $allcaps;
				}
			);
		}
	}

	/**
	 * Grant to administrators (activation).
	 */
	public static function grant(): void {
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->add_cap( Meta::CAP_VIEW );
			$role->add_cap( Meta::CAP_MANAGE );
		}
	}

	/**
	 * Remove from all roles (uninstall).
	 */
	public static function revoke(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( Meta::CAP_VIEW );
			$role->remove_cap( Meta::CAP_MANAGE );
		}
	}

	/**
	 * Blogs the current user may see: null = all (network scope).
	 *
	 * @return list<int>|null
	 */
	public static function visible_blogs(): ?array {
		if ( ! is_multisite() || is_super_admin() ) {
			return null;
		}
		return array( get_current_blog_id() );
	}
}
