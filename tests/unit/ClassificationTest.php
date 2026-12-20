<?php
/**
 * Transaction classification and naming.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\unit;

use PHPUnit\Framework\TestCase;
use LatencyPilot\Classification\Registry;
use LatencyPilot\Classification\RequestContext;
use LatencyPilot\Classification\Signals;
use LatencyPilot\Classification\TransactionClassifier;
use LatencyPilot\Normalizer\RouteNormalizer;

final class FakeRegistry implements Registry {
	/** @param list<string> $hooks */
	public function __construct( public array $hooks = array(), public array $types = array( 'post', 'page', 'product' ), public array $pages = array( 'wc-settings' ) ) {}
	public function has_callbacks( string $hook ): bool {
		return in_array( $hook, $this->hooks, true );
	}
	public function post_type_exists( string $post_type ): bool {
		return in_array( $post_type, $this->types, true );
	}
	public function taxonomy_exists( string $taxonomy ): bool {
		return 'product_cat' === $taxonomy;
	}
	public function admin_page_registered( string $page ): bool {
		return in_array( $page, $this->pages, true );
	}
}

final class ClassificationTest extends TestCase {

	private function ctx( string $method, string $script, array $params = array(), string $path = '/', bool $cli = false ): RequestContext {
		return new RequestContext( $method, $path, $script, $params, $cli );
	}

	private function classify( RequestContext $ctx, ?Signals $s = null, array $hooks = array() ): array {
		return ( new TransactionClassifier( new FakeRegistry( $hooks ) ) )->classify( $ctx, $s ?? new Signals() );
	}

	public function test_ajax_action_is_named_only_when_registered(): void {
		$r = $this->classify( $this->ctx( 'POST', 'wp-admin/admin-ajax.php', array( 'action' => 'heartbeat' ) ), null, array( 'wp_ajax_heartbeat' ) );
		$this->assertSame( array( 'type' => 'ajax', 'name' => 'POST admin-ajax.php → heartbeat' ), $r );

		$nopriv = $this->classify( $this->ctx( 'POST', 'wp-admin/admin-ajax.php', array( 'action' => 'alm_get_posts' ) ), null, array( 'wp_ajax_nopriv_alm_get_posts' ) );
		$this->assertSame( 'POST admin-ajax.php → alm_get_posts', $nopriv['name'] );

		$random = $this->classify( $this->ctx( 'POST', 'wp-admin/admin-ajax.php', array( 'action' => 'attacker_' . mt_rand() ) ) );
		$this->assertSame( 'POST admin-ajax.php → (unregistered)', $random['name'] );
	}

	public function test_admin_post_action(): void {
		$r = $this->classify( $this->ctx( 'POST', 'wp-admin/admin-post.php', array( 'action' => 'export_csv' ) ), null, array( 'admin_post_export_csv' ) );
		$this->assertSame( array( 'type' => 'admin_post', 'name' => 'POST admin-post.php → export_csv' ), $r );
	}

	public function test_admin_screens(): void {
		$this->assertSame( 'POST post.php → editpost', $this->classify( $this->ctx( 'POST', 'wp-admin/post.php', array( 'action' => 'editpost' ) ) )['name'] );
		$this->assertSame( 'GET edit.php (product)', $this->classify( $this->ctx( 'GET', 'wp-admin/edit.php', array( 'post_type' => 'product' ) ) )['name'] );
		$this->assertSame( 'GET edit.php', $this->classify( $this->ctx( 'GET', 'wp-admin/edit.php', array( 'post_type' => 'nope_' . mt_rand() ) ) )['name'] );
		$this->assertSame( 'GET admin.php → wc-settings', $this->classify( $this->ctx( 'GET', 'wp-admin/admin.php', array( 'page' => 'wc-settings' ) ) )['name'] );
		$this->assertSame( 'GET admin.php → (unregistered)', $this->classify( $this->ctx( 'GET', 'wp-admin/admin.php', array( 'page' => 'x' . mt_rand() ) ) )['name'] );
		$this->assertSame( 'GET post.php → (other)', $this->classify( $this->ctx( 'GET', 'wp-admin/post.php', array( 'action' => 'zzz' ) ) )['name'] );
		$this->assertSame( 'GET post.php → custom', $this->classify( $this->ctx( 'GET', 'wp-admin/post.php', array( 'action' => 'custom' ) ), null, array( 'admin_action_custom' ) )['name'] );
		$this->assertSame( 'GET network/sites.php', $this->classify( $this->ctx( 'GET', 'wp-admin/network/sites.php' ) )['name'] );
	}

	public function test_rest_uses_route_pattern(): void {
		$s             = new Signals();
		$s->rest       = true;
		$s->rest_route = '/wp/v2/posts/(?P<id>[\d]+)';
		$r             = $this->classify( $this->ctx( 'GET', 'index.php', array(), '/wp-json/wp/v2/posts/123' ), $s );
		$this->assertSame( array( 'type' => 'rest', 'name' => 'GET /wp-json/wp/v2/posts/{id}' ), $r );

		$unmatched       = new Signals();
		$unmatched->rest = true;
		$this->assertSame( 'GET /wp-json (unmatched)', $this->classify( $this->ctx( 'GET', 'index.php', array(), '/wp-json/x/' . mt_rand() ), $unmatched )['name'] );
	}

	public function test_rest_detected_from_url_before_signals(): void {
		$r = $this->classify( $this->ctx( 'GET', 'index.php', array( 'rest_route' => '/wp/v2/posts' ) ) );
		$this->assertSame( 'rest', $r['type'] );
	}

	public function test_frontend_uses_view_not_url(): void {
		$s                = new Signals();
		$s->frontend_view = 'singular/product';
		$r                = $this->classify( $this->ctx( 'GET', 'index.php', array(), '/shop/blue-shirt-998877/' ), $s );
		$this->assertSame( array( 'type' => 'frontend', 'name' => 'GET singular/product' ), $r );
		$this->assertSame( 'GET (unresolved)', $this->classify( $this->ctx( 'GET', 'index.php' ) )['name'] );
	}

	public function test_cron_cli_login_xmlrpc(): void {
		$s       = new Signals();
		$s->cron = true;
		$this->assertSame( 'cron', $this->classify( $this->ctx( 'GET', 'wp-cron.php' ), $s )['type'] );

		$cli              = new Signals();
		$cli->cli_command = 'post list';
		$this->assertSame( array( 'type' => 'cli', 'name' => 'wp post list' ), $this->classify( $this->ctx( 'CLI', 'wp', array(), '', true ), $cli ) );

		$this->assertSame( 'POST wp-login.php → lostpassword', $this->classify( $this->ctx( 'POST', 'wp-login.php', array( 'action' => 'lostpassword' ) ) )['name'] );
		$this->assertSame( 'GET wp-login.php → login', $this->classify( $this->ctx( 'GET', 'wp-login.php' ) )['name'] );
		$this->assertSame( 'GET wp-login.php → (other)', $this->classify( $this->ctx( 'GET', 'wp-login.php', array( 'action' => 'evil' ) ) )['name'] );

		$x                = new Signals();
		$x->xmlrpc_method = 'wp.getPosts';
		$this->assertSame( array( 'type' => 'xmlrpc', 'name' => 'xmlrpc.php → wp.getPosts' ), $this->classify( $this->ctx( 'POST', 'xmlrpc.php' ), $x ) );
	}

	public function test_custom_name_and_truncation(): void {
		$s              = new Signals();
		$s->custom_name = 'checkout/confirm';
		$this->assertSame( 'checkout/confirm', $this->classify( $this->ctx( 'POST', 'index.php' ), $s )['name'] );
		$this->assertSame( 191, strlen( TransactionClassifier::truncate( str_repeat( 'a', 500 ) ) ) );
		$this->assertLessThanOrEqual( 191, strlen( TransactionClassifier::truncate( str_repeat( '→', 200 ) ) ) );
		$this->assertTrue( mb_check_encoding( TransactionClassifier::truncate( str_repeat( '→', 200 ) ), 'UTF-8' ) );
	}

	public function test_request_context_sanitizes_input(): void {
		$this->assertSame( 'wp-admin/post.php', RequestContext::relative_script( '/var/www/site/wp-admin/post.php', '/var/www/site/' ) );
		$this->assertSame( 'scriptalertx', RequestContext::clean( '<script>alert(x)', 100, '/[^A-Za-z0-9_\-.:]/' ) );
	}

	/**
	 * @dataProvider routes
	 */
	public function test_route_normalizer( string $pattern, string $expected ): void {
		$this->assertSame( $expected, RouteNormalizer::normalize( $pattern ) );
	}

	public static function routes(): array {
		return array(
			array( '/wp/v2/posts/(?P<id>[\d]+)', '/wp/v2/posts/{id}' ),
			array( '/wp/v2/posts/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)', '/wp/v2/posts/{parent}/revisions/{id}' ),
			array( '/wp/v2/plugins/(?P<plugin>[^.\/]+(?:\/[^.\/]+)?)', '/wp/v2/plugins/{plugin}' ),
			array( '/wc/v3/orders/(\d+)', '/wc/v3/orders/{param}' ),
			array( '/', '/' ),
			array( '/oembed/1.0/embed', '/oembed/1.0/embed' ),
		);
	}
}
