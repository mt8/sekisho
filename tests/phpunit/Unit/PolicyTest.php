<?php
/**
 * Policy model, parser and serializer.
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Unit;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Policy\Policy_Parser;
use MT8\Sekisho\Policy\Policy_Serializer;
use PHPUnit\Framework\TestCase;

class PolicyTest extends TestCase {

	const STARTER = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";

	public function test_starter_policy_serializes_as_in_the_design() {
		$serializer = new Policy_Serializer();
		$this->assertSame( self::STARTER, $serializer->serialize( Policy::starter() ) );
	}

	public function test_round_trip_through_raw_text() {
		$serializer = new Policy_Serializer();
		$parser     = new Policy_Parser();
		$policy     = Policy::starter();
		$policy->add_source( 'font-src', 'https://fonts.gstatic.com' );
		$policy->set_directive( 'upgrade-insecure-requests' );

		$parsed = $parser->parse( $serializer->to_text( $policy ) );
		$this->assertSame( array(), $parsed['errors'] );
		$this->assertTrue( $parsed['policy']->same_as( $policy ) );
		$this->assertSame( $serializer->serialize( $policy ), $serializer->serialize( $parsed['policy'] ) );

		// And through the header form.
		$again = $parser->parse( $serializer->serialize( $policy ) );
		$this->assertSame( $serializer->serialize( $policy ), $serializer->serialize( $again['policy'] ) );
	}

	public function test_parser_drops_reporting_directives_and_header_name() {
		$parser = new Policy_Parser();
		$parsed = $parser->parse( "Content-Security-Policy: default-src 'self'; report-uri https://example.com/r; report-to g" );
		$this->assertSame( array( 'default-src' ), $parsed['policy']->directives() );
		$this->assertSame( array( 'report-uri', 'report-to' ), $parsed['dropped'] );
	}

	public function test_parser_rejects_duplicate_directives() {
		$parser = new Policy_Parser();
		$parsed = $parser->parse( "img-src 'self'\nimg-src data:" );
		$this->assertCount( 1, $parsed['errors'] );
	}

	public function test_parser_keeps_order_and_lowercases_directives() {
		$parser = new Policy_Parser();
		$parsed = $parser->parse( "IMG-SRC 'self'; default-src 'none'" );
		$this->assertSame( array( 'img-src', 'default-src' ), $parsed['policy']->directives() );
	}

	public function test_report_sample_is_added_to_script_and_style() {
		$serializer = new Policy_Serializer();
		$policy     = Policy::from_values(
			array(
				'default-src' => array( "'self'" ),
				'script-src'  => array( "'self'" ),
			)
		);
		$this->assertSame( "default-src 'self' 'report-sample'; script-src 'self' 'report-sample'", $serializer->serialize( $policy, true ) );
	}

	public function test_reporting_directives_are_appended() {
		$serializer = new Policy_Serializer();
		$this->assertSame( "default-src 'self'; report-uri https://example.com/r; report-to sekisho-e", $serializer->with_reporting( "default-src 'self'", 'https://example.com/r', 'sekisho-e' ) );
		$this->assertSame( "default-src 'self'; report-uri https://example.com/r", $serializer->with_reporting( "default-src 'self'", 'https://example.com/r', null ) );
	}

	public function test_fold_and_effective_directive() {
		$this->assertSame( 'script-src', Policy::fold( 'script-src-elem' ) );
		$this->assertSame( 'style-src', Policy::fold( 'style-src-attr' ) );
		$this->assertSame( 'img-src', Policy::fold( 'img-src' ) );
		$policy = Policy::from_values( array( 'default-src' => array( "'self'" ) ) );
		$this->assertSame( 'default-src', $policy->effective_directive( 'media-src' ) );
		$this->assertNull( $policy->effective_directive( 'form-action' ) );
	}

	public function test_notes_are_inherited_by_value() {
		$old = new Policy();
		$old->add_source( 'img-src', 'https://cdn.example.com', 'CDN for images', 2, 100 );
		$new = Policy::from_values( array( 'img-src' => array( 'https://cdn.example.com', 'data:' ) ) );
		$new->inherit_notes( $old );
		$new->fill_missing( 'Revision note', 1, 200 );
		$sources = $new->sources( 'img-src' );
		$this->assertSame( 'CDN for images', $sources[0]['note'] );
		$this->assertSame( 2, $sources[0]['user'] );
		$this->assertSame( 'Revision note', $sources[1]['note'] );
		$this->assertSame( 200, $sources[1]['time'] );
	}
}
