<?php
/**
 * Self-check analysis (§6.4).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Unit;

use MT8\Sekisho\Self_Check;
use PHPUnit\Framework\TestCase;

class SelfCheckTest extends TestCase {

	const POLICY = "default-src 'self'; img-src 'self' data:";

	private function expected() {
		return array(
			'policies' => array( 'content-security-policy-report-only' => self::POLICY ),
			'revs'     => array( 'content-security-policy-report-only' => 4 ),
		);
	}

	private function response( array $headers, $body = '<html></html>', $code = 200 ) {
		return array(
			'error'   => '',
			'code'    => $code,
			'headers' => $headers,
			'body'    => $body,
		);
	}

	private function ours( $rev = 4 ) {
		return array( 'content-security-policy-report-only' => array( "default-src 'self'; img-src 'self' data: 'report-sample'; report-uri https://example.com/?sekisho-report=1&rev={$rev}&slot=r&ctx=u; report-to sekisho-r" ) );
	}

	private function ids( array $result ) {
		return array_column( $result['items'], 'id' );
	}

	public function test_good() {
		$r      = $this->response( $this->ours() );
		$result = Self_Check::analyze( $this->expected(), array( $r, $r ), null, 'plugin' );
		$this->assertSame( 'good', $result['status'] );
	}

	public function test_missing_on_the_cached_response() {
		$result = Self_Check::analyze( $this->expected(), array( $this->response( $this->ours() ), $this->response( array() ) ), null, 'plugin' );
		$this->assertSame( 'critical', $result['status'] );
		$this->assertSame( array( 'missing_content-security-policy-report-only' ), $this->ids( $result ) );
	}

	public function test_old_revision_from_a_cache() {
		$r      = $this->response( $this->ours( 3 ) );
		$result = Self_Check::analyze( $this->expected(), array( $r, $r ), null, 'plugin' );
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertContains( 'stale_content-security-policy-report-only', $this->ids( $result ) );
	}

	public function test_drift_in_server_mode() {
		$r      = $this->response( array( 'content-security-policy-report-only' => array( "default-src 'self'" ) ) );
		$result = Self_Check::analyze( $this->expected(), array( $r, $r ), null, 'server' );
		$this->assertSame( 'critical', $result['status'] );
		$this->assertContains( 'drift_content-security-policy-report-only', $this->ids( $result ) );

		$exported = $this->response( array( 'content-security-policy-report-only' => array( self::POLICY ) ) );
		$this->assertSame( 'good', Self_Check::analyze( $this->expected(), array( $exported, $exported ), null, 'server' )['status'] );
	}

	public function test_second_policy_unexpected_header_meta_and_variant() {
		$headers                            = $this->ours();
		$headers['content-security-policy-report-only'][] = "default-src *";
		$headers['content-security-policy'] = array( "frame-ancestors 'none'" );
		$r      = $this->response( $headers, '<head><meta http-equiv="Content-Security-Policy" content="default-src *"></head>' );
		$result = Self_Check::analyze( $this->expected(), array( $r, $r ), $this->response( array() ), 'plugin', 'https://www.example.com/' );
		$ids    = $this->ids( $result );
		$this->assertContains( 'extra_content-security-policy-report-only', $ids );
		$this->assertContains( 'unexpected_content-security-policy', $ids );
		$this->assertContains( 'meta', $ids );
		$this->assertContains( 'variant', $ids );
	}

	public function test_redirecting_variant_is_fine() {
		$r      = $this->response( $this->ours() );
		$result = Self_Check::analyze( $this->expected(), array( $r, $r ), $this->response( array(), '', 301 ), 'plugin', 'https://www.example.com/' );
		$this->assertSame( 'good', $result['status'] );
	}

	public function test_loopback_failure() {
		$failed = array( 'error' => 'cURL error 7', 'code' => 0, 'headers' => array(), 'body' => '' );
		$result = Self_Check::analyze( $this->expected(), array( $failed, $failed ), null, 'plugin' );
		$this->assertSame( array( 'unreachable' ), $this->ids( $result ) );
		$this->assertSame( 'recommended', $result['status'], 'The check could not run: that is not a missing header.' );
	}

	public function test_items_name_their_page() {
		$r      = $this->response( $this->ours() );
		$result = Self_Check::analyze( $this->expected(), array( $r, $r ), null, 'plugin' );
		$this->assertSame( array( '/' ), array_column( $result['items'], 'page' ) );

		$result = Self_Check::analyze( $this->expected(), array( $r, $this->response( array() ) ), null, 'plugin', '', '/contact/' );
		$this->assertSame( array( 'missing_content-security-policy-report-only' ), $this->ids( $result ) );
		$this->assertSame( array( '/contact/' ), array_column( $result['items'], 'page' ) );
	}

	public function test_a_listed_page_that_redirects_is_not_checked() {
		$redirect = $this->response( array(), '', 301 );
		$result   = Self_Check::analyze( $this->expected(), array( $redirect, $redirect ), null, 'plugin', '', '/old/' );
		$this->assertSame( array( 'redirect' ), $this->ids( $result ) );
		$this->assertSame( 'recommended', $result['status'] );
	}

	public function test_a_listed_page_that_is_missing() {
		$missing = $this->response( array(), '', 404 );
		$result  = Self_Check::analyze( $this->expected(), array( $missing, $missing ), null, 'plugin', '', '/nope/' );
		$this->assertSame( array( 'loopback' ), $this->ids( $result ) );
		$this->assertSame( 'critical', $result['status'] );
	}

	public function test_variant_url() {
		$this->assertSame( 'https://www.example.com/', Self_Check::variant_url( 'https://example.com/' ) );
		$this->assertSame( 'https://example.com/blog/', Self_Check::variant_url( 'https://www.example.com/blog/' ) );
		$this->assertSame( '', Self_Check::variant_url( 'http://localhost:8889/' ) );
	}

	public function test_normalize_policy() {
		$this->assertSame( "default-src 'self'; img-src 'self' data:", Self_Check::normalize_policy( "default-src  'self' 'report-sample' ;img-src 'self' data:; report-uri /x; report-to g" ) );
	}
}
