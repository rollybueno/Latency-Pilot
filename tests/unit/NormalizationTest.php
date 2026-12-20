<?php
/**
 * URL, SQL normalization and redaction.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Tests\unit;

use PHPUnit\Framework\TestCase;
use LatencyPilot\Normalizer\SqlNormalizer;
use LatencyPilot\Normalizer\UrlNormalizer;
use LatencyPilot\Privacy\Redactor;

final class NormalizationTest extends TestCase {

	public function test_url_drops_query_credentials_and_templates_ids(): void {
		$r = UrlNormalizer::normalize( 'https://user:pass@API.Stripe.com/v1/customers/cus_9s6XKzkNRiz8i3/charges/12345?api_key=sk_live_x&email=a@b.c#frag' );
		$this->assertSame( 'api.stripe.com', $r['host'] );
		$this->assertSame( '/v1/customers/{id}/charges/{id}', $r['endpoint'] );
		$this->assertStringNotContainsString( 'sk_live', implode( '', $r ) );
		$this->assertStringNotContainsString( 'pass', implode( '', $r ) );
	}

	public function test_url_segment_templates(): void {
		$this->assertSame( '/u/{uuid}/f/{hash}/e/{email}/t/{token}|/o/{id}/v2/update-check', UrlNormalizer::path( '/u/550e8400-e29b-41d4-a716-446655440000/f/a3f5c9e1b2d4f6a8c0e2/e/jane%40example.com/t/AbC123xYz789AbC123xYz789' ) . '|' . UrlNormalizer::path( '/o/ord_123456/v2/update-check' ) );
		$this->assertSame( '/a/b/c/d/e/f/g/h/…', UrlNormalizer::path( '/a/b/c/d/e/f/g/h/i/j' ) );
	}

	public function test_url_ports_and_invalid(): void {
		$this->assertSame( 'example.com:8443', UrlNormalizer::normalize( 'https://example.com:8443/x' )['host'] );
		$this->assertSame( 'example.com', UrlNormalizer::normalize( 'https://example.com:443/x' )['host'] );
		$this->assertSame( '(invalid)', UrlNormalizer::normalize( 'not a url' )['host'] );
	}

	public function test_sql_literals_removed(): void {
		$sql = "SELECT * FROM wp_2_posts WHERE post_author = 42 AND post_title = 'O\\'Reilly secret' AND ID IN (1, 2, 3) AND x = -1.5e3 /* comment */ -- tail";
		$n   = SqlNormalizer::normalize( $sql );
		$this->assertSame( 'SELECT * FROM wp_2_posts WHERE post_author = ? AND post_title = ? AND ID IN (…) AND x = ?', $n );
		$this->assertStringNotContainsString( 'secret', $n );
	}

	public function test_sql_fingerprint_groups_by_shape(): void {
		$a = SqlNormalizer::fingerprint( "SELECT option_value FROM wp_options WHERE option_name = 'a' LIMIT 1" );
		$b = SqlNormalizer::fingerprint( "select option_value from wp_options where option_name = 'zzz' limit 1" );
		$this->assertSame( $a, $b );
		$this->assertSame( 'INSERT INTO t (a, b) VALUES (?, ?) …', SqlNormalizer::normalize( "INSERT INTO t (a, b) VALUES (1, 'x'), (2, 'y'), (3, 'z')" ) );
		$this->assertSame( 'SELECT', SqlNormalizer::verb( '  select 1' ) );
	}

	public function test_redactor_removes_sensitive_values(): void {
		$r   = new Redactor( array( '/var/www/site' ) );
		$out = $r->string( 'Failed: password=hunter2&token=abc123 Authorization: Bearer eyJhbGciOi.eyJzdWIi.sig user jane.doe@example.com from 203.0.113.9 in /var/www/site/wp-content/plugins/x/y.php and /home/alice/app.php url https://api.x.com/v1?key=sk_123' );
		foreach ( array( 'hunter2', 'abc123', 'eyJ', 'jane.doe', '203.0.113.9', '/var/www/site', 'alice', 'sk_123' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $out, "Leaked: {$secret}" );
		}
		$this->assertStringContainsString( 'wp-content/plugins/x/y.php', $out );
		$this->assertStringContainsString( 'https://api.x.com/v1?[query]', $out );
	}

	public function test_redactor_json_and_long_tokens(): void {
		$r   = new Redactor();
		$out = $r->string( '{"api_key":"AKIA1234567890ABCDEF","name":"ok"} ghp_1a2b3c4d5e6f7g8h9i0j1k2l3m4n5o6p7q8r' );
		$this->assertStringNotContainsString( 'AKIA', $out );
		$this->assertStringNotContainsString( 'ghp_1a2b', $out );
		$this->assertStringContainsString( '"name":"ok"', $out );
	}

	public function test_redactor_bounds_user_meta(): void {
		$r    = new Redactor();
		$meta = array( 'secret_token' => 'x', 'Rows Count' => 5, 'obj' => new \stdClass(), 'arr' => array( 1 ), 'msg' => str_repeat( 'a', 500 ) );
		for ( $i = 0; $i < 30; $i++ ) {
			$meta[ "k{$i}" ] = $i;
		}
		$out = $r->user_meta( $meta );
		$this->assertSame( '[redacted]', $out['secret_token'] );
		$this->assertSame( 5, $out['rows_count'] );
		$this->assertArrayNotHasKey( 'obj', $out );
		$this->assertArrayNotHasKey( 'arr', $out );
		$this->assertLessThanOrEqual( 204, strlen( (string) $out['msg'] ) );
		$this->assertLessThanOrEqual( 20, count( $out ) );
	}
}
