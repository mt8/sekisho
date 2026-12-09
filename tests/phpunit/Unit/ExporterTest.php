<?php
/**
 * Exporter output for each format, and JSON import (§10).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Unit;

use MT8\Sekisho\Exporter;
use MT8\Sekisho\Review\Reviewer;
use MT8\Sekisho\Workflow;
use PHPUnit\Framework\TestCase;

class ExporterTest extends TestCase {

	protected function setUp(): void {
		sekisho_test_reset();
		Workflow::start_observing();
		Workflow::enforce();
	}

	public function test_apache_with_reporting_and_admin_excluded() {
		$result = Exporter::export( 'apache', 'enforced', true, true );
		$text   = $result['text'];
		$this->assertSame( 'sekisho-apache.txt', $result['filename'] );
		$this->assertStringStartsWith( "# BEGIN Sekisho\n# Sekisho revision 1 (enforced slot), exported ", $text );
		$this->assertStringContainsString( "<IfModule mod_headers.c>\n\t<If \"%{REQUEST_URI} !~ m#^/wp-admin/#\">\n", $text );
		$this->assertStringContainsString( "\t\tHeader always set Reporting-Endpoints \"sekisho-e=\\\"https://example.com/?sekisho-report=1&rev=1&slot=e&ctx=u\\\"\"\n", $text );
		$this->assertStringContainsString( "\t\tHeader always set Content-Security-Policy \"default-src 'self';", $text );
		$this->assertStringContainsString( 'report-uri https://example.com/?sekisho-report=1&rev=1&slot=e&ctx=u; report-to sekisho-e"', $text );
		$this->assertStringEndsWith( "\t</If>\n</IfModule>\n# END Sekisho\n", $text );
	}

	public function test_apache_graduation_export_without_reporting() {
		$text = Exporter::export( 'apache', 'enforced', false, false )['text'];
		$this->assertStringNotContainsString( 'report-', $text );
		$this->assertStringNotContainsString( 'Reporting-Endpoints', $text );
		$this->assertStringNotContainsString( '<If ', $text );
		$this->assertStringContainsString( 'without reporting', $text );
		$this->assertStringContainsString( "\tHeader always set Content-Security-Policy \"default-src 'self'; script-src 'self' 'unsafe-inline'; ", $text );
	}

	public function test_nginx() {
		$text = Exporter::export( 'nginx', 'enforced', true )['text'];
		$this->assertStringContainsString( "add_header Reporting-Endpoints 'sekisho-e=\"https://example.com/?sekisho-report=1&rev=1&slot=e&ctx=u\"' always;", $text );
		$this->assertMatchesRegularExpression( '/^add_header Content-Security-Policy "default-src \'self\';.*report-to sekisho-e" always;$/m', $text );
	}

	public function test_header_and_candidate_slot() {
		$policy = Workflow::slot_policy( 'enforced' );
		$policy->remove_source( 'img-src', 'data:' );
		Workflow::save_policy( $policy, 'trial' );
		$text = Exporter::export( 'header', 'candidate', false )['text'];
		$this->assertMatchesRegularExpression( '/^Content-Security-Policy-Report-Only: default-src \'self\';.*img-src \'self\';/m', $text );
		$this->assertStringContainsString( '# Sekisho revision 2 (candidate slot)', $text );
	}

	public function test_apache_escapes_percent() {
		$lines = array( 'Content-Security-Policy' => "img-src https://example.com/a%20b" );
		$this->assertStringContainsString( 'a%%20b', Exporter::render( 'apache', $lines, 'c' ) );
	}

	public function test_empty_slot_and_bad_format() {
		$this->assertInstanceOf( \WP_Error::class, Exporter::export( 'header', 'candidate' ) );
		$this->assertInstanceOf( \WP_Error::class, Exporter::export( 'yaml', 'enforced' ) );
	}

	public function test_json_round_trip_imports_as_candidate_never_enforced() {
		Reviewer::set_decision( 'img-src', 'https://cdn.example.com', 'ignore', 'Old CDN' );
		$json = Exporter::export( 'json', 'enforced' )['text'];
		$data = json_decode( $json, true );
		$this->assertSame( 'sekisho-policy', $data['format'] );
		$this->assertSame( 'Starter policy', $data['policy']['default-src'][0]['note'] );
		$this->assertCount( 1, $data['decisions'] );

		// Import on a fresh site: observe.
		sekisho_test_reset();
		$result = Exporter::import( $json );
		$this->assertSame( 1, $result['rev'] );
		$this->assertSame( 1, $result['decisions'] );
		$this->assertSame( 'observe', Workflow::stage() );

		// Import while enforcing: the candidate slot.
		Workflow::enforce();
		$result = Exporter::import( $json );
		$this->assertSame( 'trial', Workflow::stage() );
		$this->assertSame( 1, Workflow::slot( 'enforced' ) );
		$this->assertSame( $result['rev'], Workflow::slot( 'candidate' ) );
		$this->assertSame( 0, $result['decisions'], 'Existing decisions are kept.' );

		$this->assertInstanceOf( \WP_Error::class, Exporter::import( '{"format":"other"}' ) );
		$bad = $data;
		$bad['policy']['script-src'][] = array( 'value' => "'nonce-abc'" );
		$this->assertInstanceOf( \WP_Error::class, Exporter::import( json_encode( $bad ) ) );
	}
}
