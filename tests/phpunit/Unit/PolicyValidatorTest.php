<?php
/**
 * Validator: each hard error and warning (§5.4).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Unit;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Policy\Policy_Validator;
use PHPUnit\Framework\TestCase;

class PolicyValidatorTest extends TestCase {

	private function codes( array $issues ) {
		return array_values( array_unique( array_column( $issues, 'code' ) ) );
	}

	private function validate( array $values, array $context = array(), $note = 'reason' ) {
		$validator = new Policy_Validator();
		return $validator->validate( Policy::from_values( $values, $note ), $context );
	}

	public function test_starter_policy_is_valid_without_warnings() {
		$validator = new Policy_Validator();
		$result    = $validator->validate( Policy::starter(), array( 'https' => true ) );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	/**
	 * @dataProvider header_breaking_sources
	 */
	public function test_header_breaking_characters_are_hard_errors( $source ) {
		$result = $this->validate( array( 'img-src' => array( $source ) ) );
		$this->assertSame( array( 'source' ), $this->codes( $result['errors'] ), $source );
	}

	public static function header_breaking_sources() {
		return array(
			'semicolon'     => array( 'https://example.com;script-src' ),
			'comma'         => array( 'https://example.com,https://example.org' ),
			'double quote'  => array( 'https://example.com/"' ),
			'backslash'     => array( 'https://example.com\\x' ),
			'space'         => array( 'https://exa mple.com' ),
			'tab'           => array( "https://example.com\tx" ),
			'newline'       => array( "https://example.com\nX-Injected: 1" ),
			'control'       => array( "https://exa\x01mple.com" ),
			'non-ascii'     => array( 'https://bücher.example' ),
			'dollar'        => array( 'https://example.com/$host' ),
			'stray quote'   => array( "https://example.com/'" ),
			'not a source'  => array( 'not_a_host!' ),
			'nonce'         => array( "'nonce-abc123'" ),
			'hash'          => array( "'sha256-abcdef='" ),
			'strict-dyn'    => array( "'strict-dynamic'" ),
			'unknown kw'    => array( "'self-ish'" ),
		);
	}

	public function test_shared_script_hosts_need_a_note() {
		$values = array(
			'default-src' => array( "'self'" ),
			'script-src'  => array( "'self'", 'https://cdn.jsdelivr.net' ),
			'style-src'   => array( "'self'", 'https://cdn.jsdelivr.net' ),
		);
		$result = $this->validate( $values, array(), '' );
		$this->assertSame( array( 'shared_host' ), $this->codes( $result['warnings'] ), 'Only in script-src.' );
		$this->assertContains( 'note_required', $this->codes( $result['errors'] ) );
		$this->assertSame( array(), $this->validate( $values )['errors'] );

		$values['script-src'] = array( "'self'", 'https://cdn.example.com' );
		$this->assertSame( array(), $this->validate( $values, array(), '' )['warnings'] );
	}

	public function test_valid_source_forms() {
		$validator = new Policy_Validator();
		foreach ( array( "'self'", "'none'", 'https:', 'data:', 'blob:', '*', 'https://example.com', 'example.com', '*.example.com', 'https://*.example.com', 'https://example.com:8443', 'https://example.com:*', 'https://example.com/path/to/file.js', 'wss://example.com', 'http://localhost:8889' ) as $source ) {
			$this->assertNull( $validator->source_error( $source ), $source );
		}
	}

	public function test_unknown_and_unsupported_directives() {
		$result = $this->validate(
			array(
				'script-src-elem' => array( "'self'" ),
				'sandbox'         => array( 'allow-forms' ),
				'made-up-src'     => array( "'self'" ),
			)
		);
		$this->assertCount( 3, $result['errors'] );
		$this->assertSame( array( 'directive' ), $this->codes( $result['errors'] ) );
	}

	public function test_structural_errors() {
		$this->assertSame( array( 'valueless' ), $this->codes( $this->validate( array( 'upgrade-insecure-requests' => array( "'self'" ) ) )['errors'] ) );
		$this->assertSame( array( 'none_combined' ), $this->codes( $this->validate( array( 'object-src' => array( "'none'", "'self'" ) ) )['errors'] ) );
		$validator = new Policy_Validator();
		$empty     = new Policy();
		$empty->set_directive( 'img-src' );
		$this->assertSame( array( 'no_sources' ), $this->codes( $validator->validate( $empty )['errors'] ) );
		$this->assertSame( array( 'empty' ), $this->codes( $validator->validate( new Policy() )['errors'] ) );
	}

	public function test_header_longer_than_4096_bytes_is_an_error() {
		$sources = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$sources[] = 'https://host' . $i . '.example.com';
		}
		$result = $this->validate( array( 'img-src' => $sources ) );
		$this->assertSame( array( 'too_long' ), $this->codes( $result['errors'] ) );

		// The reporting directives count too.
		$short = $this->validate( array( 'img-src' => array_slice( $sources, 0, 140 ) ) );
		$this->assertSame( array(), $short['errors'] );
		$long = $this->validate( array( 'img-src' => array_slice( $sources, 0, 140 ) ), array( 'extra_length' => 1000 ) );
		$this->assertSame( array( 'too_long' ), $this->codes( $long['errors'] ) );
	}

	public function test_warnings() {
		$result = $this->validate(
			array(
				'default-src' => array( "'self'" ),
				'script-src'  => array( "'self'", "'unsafe-eval'", 'data:' ),
				'img-src'     => array( '*', 'https:', 'http://cdn.example.com' ),
				'connect-src' => array( 'http:' ),
			),
			array(
				'https'               => true,
				'reported_directives' => array( 'font-src', 'style-src-elem', 'form-action' ),
			)
		);
		$this->assertSame( array(), $result['errors'] );
		$codes = $this->codes( $result['warnings'] );
		sort( $codes );
		$this->assertSame( array( 'data_script', 'fallback', 'insecure', 'unsafe_eval', 'whole_scheme', 'wildcard' ), $codes );
		$fallback = array_values( array_filter( $result['warnings'], function ( $w ) {
			return 'fallback' === $w['code'];
		} ) );
		$this->assertSame( array( 'font-src', 'style-src' ), array_column( $fallback, 'directive' ) );
	}

	public function test_http_source_is_fine_on_an_http_site() {
		$result = $this->validate( array( 'img-src' => array( 'http://cdn.example.com' ) ), array( 'https' => false ) );
		$this->assertSame( array(), $result['warnings'] );
	}

	public function test_a_source_with_a_warning_needs_a_note() {
		$result = $this->validate( array( 'script-src' => array( "'self'", "'unsafe-eval'" ) ), array(), '' );
		$this->assertSame( array( 'note_required' ), $this->codes( $result['errors'] ) );
		$this->assertSame( "'unsafe-eval'", $result['errors'][0]['source'] );

		$ok = $this->validate( array( 'script-src' => array( "'self'", "'unsafe-eval'" ) ), array(), 'The lightbox plugin calls Function()' );
		$this->assertSame( array(), $ok['errors'] );
	}
}
