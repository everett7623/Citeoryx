<?php
/**
 * HTTP client tests.
 *
 * @package Citeoryx\Tests\Unit
 */

namespace Citeoryx\Tests\Unit;

use Citeoryx\Infrastructure\Http\HttpClient;
use WP_UnitTestCase;

/**
 * Tests for safe external URL handling.
 */
class HttpClientTest extends WP_UnitTestCase {

	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		parent::tearDown();
	}

	public function test_public_domain_is_allowed_and_sets_redirection_limit(): void {
		$captured_args = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args ) use ( &$captured_args ) {
				unset( $preempt );
				$captured_args = $args;
				return array(
					'headers'  => array(),
					'body'     => 'ok',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			2
		);

		$response = ( new HttpClient() )->get( 'https://example.com/' );
		$this->assertTrue( $response['success'] );
		$this->assertSame( 3, $captured_args['redirection'] );
	}

	public function test_private_and_unsafe_targets_are_rejected(): void {
		$client  = new HttpClient();
		$blocked = array(
			'http://127.0.0.1/',
			'http://10.0.0.1/',
			'http://172.16.0.1/',
			'http://192.168.1.1/',
			'http://169.254.169.254/latest/meta-data/',
			'http://localhost/admin',
			'http://app.localhost/',
			'http://[::1]/',
			'https://[fc00::1]/',
			'https://[::ffff:127.0.0.1]/',
			'https://[::ffff:169.254.169.254]/',
			'file:///etc/passwd',
			'gopher://127.0.0.1:6379/',
		);

		foreach ( $blocked as $url ) {
			$response = $client->get( $url );
			$this->assertFalse( $response['success'], "Expected URL to be blocked: {$url}" );
			$this->assertSame( 0, $response['code'], "Expected code 0 for blocked URL: {$url}" );
			$this->assertFalse( HttpClient::is_safe_outbound_url( $url, false ), "Static validator failed to block: {$url}" );
		}

		$this->assertFalse( HttpClient::is_safe_outbound_url( 'http://example.com/v1', true ) );
		$this->assertFalse( HttpClient::is_safe_outbound_url( 'https://user:pass@example.com/v1', true ) );
		$this->assertTrue( HttpClient::is_safe_outbound_url( 'https://example.com/v1', true ) );
	}
}
