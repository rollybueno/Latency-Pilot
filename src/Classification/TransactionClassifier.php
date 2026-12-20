<?php
/**
 * Transaction type and name resolution.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Classification;

use LatencyPilot\Normalizer\RouteNormalizer;

/**
 * Produces a bounded-cardinality name for a request.
 *
 * Request-supplied values are only used when they match something the site
 * registered (an AJAX action with callbacks, a registered post type, …).
 */
final class TransactionClassifier {

	public const UNREGISTERED = '(unregistered)';
	public const OTHER        = '(other)';
	public const MAX_NAME     = 191;

	private const LOGIN_ACTIONS = array( 'login', 'logout', 'lostpassword', 'retrievepassword', 'resetpass', 'rp', 'register', 'postpass', 'confirmaction', 'confirm_admin_email', 'checkemail' );

	private const ADMIN_ACTIONS = array( 'edit', 'editpost', 'post', 'postajaxpost', 'trash', 'untrash', 'delete', 'preview', 'editattachment', 'add', 'update', 'activate', 'deactivate', 'activate-selected', 'deactivate-selected', 'delete-selected', 'update-selected', 'upgrade-plugin', 'install-plugin', 'upgrade-theme', 'install-theme', 'do-core-upgrade', 'do-core-reinstall', 'do-plugin-upgrade', 'do-theme-upgrade', 'upgrade-core', 'createuser', 'adduser', 'dodelete', 'resetpassword', 'lock', 'unlock', 'enable', 'disable', 'editedtag', 'addtag', 'bulk-delete', 'update-site', 'search' );

	/**
	 * Constructor.
	 *
	 * @param Registry $registry    Registered hooks/types.
	 * @param string   $rest_prefix REST URL prefix.
	 */
	public function __construct( private Registry $registry, private string $rest_prefix = 'wp-json' ) {
	}

	/**
	 * Resolve the transaction type early (before full signals are known).
	 *
	 * @param RequestContext $ctx     Request.
	 * @param Signals        $signals Signals.
	 */
	public function type( RequestContext $ctx, Signals $signals ): string {
		$script = $ctx->script;

		if ( $ctx->is_cli && ! $signals->cron ) {
			return TransactionType::CLI;
		}
		if ( $signals->cron || 'wp-cron.php' === $script ) {
			return TransactionType::CRON;
		}
		if ( $signals->xmlrpc || 'xmlrpc.php' === $script ) {
			return TransactionType::XMLRPC;
		}
		if ( $signals->ajax || 'wp-admin/admin-ajax.php' === $script ) {
			return TransactionType::AJAX;
		}
		if ( 'wp-admin/admin-post.php' === $script ) {
			return TransactionType::ADMIN_POST;
		}
		if ( $signals->rest || ( '' !== $signals->rest_route ) || ( ! $signals->admin && $ctx->looks_like_rest( $this->rest_prefix ) && ! str_starts_with( $script, 'wp-admin/' ) ) ) {
			return TransactionType::REST;
		}
		if ( 'wp-login.php' === $script ) {
			return TransactionType::LOGIN;
		}
		if ( $signals->admin || str_starts_with( $script, 'wp-admin/' ) ) {
			return TransactionType::ADMIN;
		}
		return TransactionType::FRONTEND;
	}

	/**
	 * Resolve type and name.
	 *
	 * @param RequestContext $ctx     Request.
	 * @param Signals        $signals Signals.
	 * @return array{type: string, name: string}
	 */
	public function classify( RequestContext $ctx, Signals $signals ): array {
		$type = $this->type( $ctx, $signals );
		$m    = $ctx->method;

		switch ( $type ) {
			case TransactionType::CLI:
				$name = 'wp ' . ( '' !== $signals->cli_command ? $signals->cli_command : '(unknown)' );
				break;
			case TransactionType::CRON:
				$name = 'wp-cron.php';
				break;
			case TransactionType::XMLRPC:
				$name = 'xmlrpc.php' . ( '' !== $signals->xmlrpc_method ? ' → ' . $signals->xmlrpc_method : '' );
				break;
			case TransactionType::AJAX:
				$name = $m . ' admin-ajax.php → ' . $this->hooked_action( $ctx->param( 'action' ), array( 'wp_ajax_', 'wp_ajax_nopriv_' ) );
				break;
			case TransactionType::ADMIN_POST:
				$name = $m . ' admin-post.php → ' . $this->hooked_action( $ctx->param( 'action' ), array( 'admin_post_', 'admin_post_nopriv_' ) );
				break;
			case TransactionType::REST:
				$route = '' !== $signals->rest_route ? RouteNormalizer::normalize( $signals->rest_route ) : '';
				$name  = $m . ' /' . trim( $this->rest_prefix, '/' ) . ( '' !== $route ? $route : ' (unmatched)' );
				break;
			case TransactionType::LOGIN:
				$action = $ctx->param( 'action' );
				$action = '' === $action ? 'login' : $action;
				$name   = $m . ' wp-login.php → ' . ( in_array( $action, self::LOGIN_ACTIONS, true ) ? $action : self::OTHER );
				break;
			case TransactionType::ADMIN:
				$name = $this->admin_name( $ctx );
				break;
			default:
				$name = $m . ' ' . ( '' !== $signals->frontend_view ? $signals->frontend_view : '(unresolved)' );
		}

		if ( '' !== $signals->custom_name ) {
			$name = $signals->custom_name;
		}

		return array(
			'type' => $type,
			'name' => self::truncate( $name ),
		);
	}

	/**
	 * Action name if any variant of the hook has callbacks.
	 *
	 * @param string       $action   Raw action.
	 * @param string[] $prefixes Hook prefixes.
	 */
	private function hooked_action( string $action, array $prefixes ): string {
		if ( '' === $action ) {
			return '(none)';
		}
		foreach ( $prefixes as $prefix ) {
			if ( $this->registry->has_callbacks( $prefix . $action ) ) {
				return $action;
			}
		}
		return self::UNREGISTERED;
	}

	/**
	 * Admin screen name.
	 *
	 * @param RequestContext $ctx Request.
	 */
	private function admin_name( RequestContext $ctx ): string {
		$script = $ctx->script;
		$screen = str_starts_with( $script, 'wp-admin/' ) ? substr( $script, 9 ) : $script;
		$name   = $ctx->method . ' ' . ( '' !== $screen ? $screen : 'index.php' );

		$page = $ctx->param( 'page' );
		if ( '' !== $page ) {
			$name .= ' → ' . ( $this->registry->admin_page_registered( $page ) ? $page : self::UNREGISTERED );
		} else {
			$action = $ctx->param( 'action' );
			if ( '' !== $action && '-1' !== $action ) {
				$known = in_array( $action, self::ADMIN_ACTIONS, true ) || $this->registry->has_callbacks( 'admin_action_' . $action );
				$name .= ' → ' . ( $known ? $action : self::OTHER );
			}
		}

		$post_type = $ctx->param( 'post_type' );
		if ( '' !== $post_type && $this->registry->post_type_exists( $post_type ) ) {
			$name .= ' (' . $post_type . ')';
		} else {
			$taxonomy = $ctx->param( 'taxonomy' );
			if ( '' !== $taxonomy && $this->registry->taxonomy_exists( $taxonomy ) ) {
				$name .= ' (' . $taxonomy . ')';
			}
		}
		return $name;
	}

	/**
	 * Truncate to column length on a character boundary.
	 *
	 * @param string $name Name.
	 */
	public static function truncate( string $name ): string {
		if ( strlen( $name ) <= self::MAX_NAME ) {
			return $name;
		}
		return function_exists( 'mb_strcut' ) ? mb_strcut( $name, 0, self::MAX_NAME, 'UTF-8' ) : substr( $name, 0, self::MAX_NAME );
	}
}
