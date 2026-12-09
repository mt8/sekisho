<?php
/**
 * Workflow: stages, loosening / tightening, slots and compiled headers (§3, §6.2, §9).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Unit;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Settings;
use MT8\Sekisho\Workflow;
use PHPUnit\Framework\TestCase;

class WorkflowTest extends TestCase {

	protected function setUp(): void {
		sekisho_test_reset();
	}

	private function p( array $values ) {
		return Policy::from_values( $values, 'test' );
	}

	public function test_stage_derivation() {
		$this->assertSame( 'off', Workflow::stage( array( 'enforced' => 0, 'candidate' => 0 ) ) );
		$this->assertSame( 'observe', Workflow::stage( array( 'enforced' => 0, 'candidate' => 3 ) ) );
		$this->assertSame( 'enforce', Workflow::stage( array( 'enforced' => 3, 'candidate' => 0 ) ) );
		$this->assertSame( 'trial', Workflow::stage( array( 'enforced' => 3, 'candidate' => 4 ) ) );
	}

	/**
	 * @dataProvider changes
	 */
	public function test_classify_change( $from, $to, $expected ) {
		$this->assertSame( $expected, Workflow::classify_change( $this->p( $from ), $this->p( $to ) ) );
	}

	public static function changes() {
		$base = array(
			'default-src' => array( "'self'" ),
			'img-src'     => array( "'self'", 'data:' ),
			'object-src'  => array( "'none'" ),
		);
		return array(
			'same'                           => array( $base, $base, 'same' ),
			'add a source'                   => array( $base, array_merge( $base, array( 'img-src' => array( "'self'", 'data:', 'https://cdn.example.com' ) ) ), 'loosen' ),
			'remove a source'                => array( $base, array_merge( $base, array( 'img-src' => array( "'self'" ) ) ), 'tighten' ),
			'replace none with a source'     => array( $base, array_merge( $base, array( 'object-src' => array( "'self'" ) ) ), 'loosen' ),
			'add a fallback directive wider' => array( $base, array_merge( $base, array( 'font-src' => array( "'self'", 'https://fonts.gstatic.com' ) ) ), 'loosen' ),
			'add a narrower directive'       => array( $base, array_merge( $base, array( 'font-src' => array( 'https://fonts.gstatic.com' ) ) ), 'tighten' ),
			'add base-uri'                   => array( $base, array_merge( $base, array( 'base-uri' => array( "'self'" ) ) ), 'tighten' ),
			'add upgrade-insecure-requests'  => array( $base, array_merge( $base, array( 'upgrade-insecure-requests' => array() ) ), 'tighten' ),
			'remove img-src (wider default)' => array(
				array( 'default-src' => array( "'self'", 'data:' ), 'img-src' => array( "'self'" ) ),
				array( 'default-src' => array( "'self'", 'data:' ) ),
				'loosen',
			),
			'remove img-src (narrower)'      => array( $base, array( 'default-src' => array( "'self'" ), 'object-src' => array( "'none'" ) ), 'tighten' ),
			'add one, remove another'        => array( $base, array_merge( $base, array( 'img-src' => array( "'self'", 'https://cdn.example.com' ) ) ), 'tighten' ),
		);
	}

	public function test_diff() {
		$diff = Workflow::diff(
			$this->p( array( 'default-src' => array( "'self'" ), 'img-src' => array( "'self'" ), 'base-uri' => array( "'self'" ) ) ),
			$this->p( array( 'default-src' => array( "'self'" ), 'img-src' => array( "'self'", 'data:' ), 'font-src' => array( "'self'" ) ) )
		);
		$this->assertSame( array( 'img-src', 'base-uri', 'font-src' ), array_keys( $diff ) );
		$this->assertSame( array( 'data:' ), $diff['img-src']['added'] );
		$this->assertSame( 'removed', $diff['base-uri']['status'] );
		$this->assertSame( 'added', $diff['font-src']['status'] );
	}

	public function test_full_workflow_through_the_slots() {
		$id = Workflow::start_observing();
		$this->assertSame( 1, $id );
		$this->assertSame( 'observe', Workflow::stage() );
		$this->assertContains( 'sekisho_slots_changed', $GLOBALS['sekisho_test_actions'] );

		// Allowing in Observe creates a new candidate revision.
		$result = Workflow::allow( array( 'font-src' => array( 'https://fonts.gstatic.com' ) ), 'Google Fonts' );
		$this->assertSame( array( 2 ), $result['revs'] );
		$this->assertSame( 2, Workflow::slot( 'candidate' ) );
		$this->assertTrue( Workflow::slot_policy( 'candidate' )->has_source( 'font-src', 'https://fonts.gstatic.com' ) );

		$this->assertTrue( Workflow::enforce() );
		$this->assertSame( 'enforce', Workflow::stage() );
		$this->assertSame( 2, Workflow::slot( 'enforced' ) );

		// Loosening while enforcing applies at once.
		$loose = Workflow::slot_policy( 'enforced' );
		$loose->add_source( 'img-src', 'https://cdn.example.com' );
		$saved = Workflow::save_policy( $loose, 'CDN' );
		$this->assertSame( 'enforced', $saved['slot'] );
		$this->assertSame( 'loosen', $saved['change'] );
		$this->assertSame( 'enforce', Workflow::stage() );

		// Tightening goes into the candidate slot for a trial.
		$tight = Workflow::slot_policy( 'enforced' );
		$tight->remove_source( 'img-src', 'data:' );
		$saved = Workflow::save_policy( $tight, 'No data images' );
		$this->assertSame( 'candidate', $saved['slot'] );
		$this->assertSame( 'trial', Workflow::stage() );

		// Allowing during a trial updates both slots.
		$result = Workflow::allow( array( 'frame-src' => array( 'https://www.youtube.com' ) ), 'Videos' );
		$this->assertCount( 2, $result['revs'] );
		$this->assertTrue( Workflow::slot_policy( 'enforced' )->has_source( 'frame-src', 'https://www.youtube.com' ) );
		$this->assertTrue( Workflow::slot_policy( 'candidate' )->has_source( 'frame-src', 'https://www.youtube.com' ) );
		$this->assertFalse( Workflow::slot_policy( 'candidate' )->has_source( 'img-src', 'data:' ) );

		$this->assertTrue( Workflow::discard() );
		$this->assertSame( 'enforce', Workflow::stage() );

		// Explicitly asking for the enforced slot with a tightening change is refused.
		$error = Workflow::save_policy( $tight, 'x', 'enforced' );
		$this->assertInstanceOf( \WP_Error::class, $error );

		$this->assertTrue( Workflow::rollback( 1, 'enforced' ) );
		$this->assertSame( 1, Workflow::slot( 'enforced' ) );

		$this->assertTrue( Workflow::back_to_observe() );
		$this->assertSame( 'observe', Workflow::stage() );
		$this->assertSame( 1, Workflow::slot( 'candidate' ) );

		Workflow::off();
		$this->assertSame( 'off', Workflow::stage() );
		$this->assertNotEmpty( Workflow::revisions() );
	}

	public function test_allow_adds_a_fallback_directive_with_default_sources() {
		Workflow::start_observing( $this->p( array( 'default-src' => array( "'self'", 'data:' ), 'object-src' => array( "'none'" ) ) ), 'start' );
		Workflow::allow( array( 'media-src' => array( 'https://media.example.com' ), 'object-src' => array( 'https://embed.example.com' ) ), 'media' );
		$policy = Workflow::slot_policy( 'candidate' );
		$this->assertSame( array( "'self'", 'data:', 'https://media.example.com' ), $policy->source_values( 'media-src' ) );
		$this->assertSame( array( 'https://embed.example.com' ), $policy->source_values( 'object-src' ) );
	}

	public function test_allow_with_a_warning_needs_a_note() {
		Workflow::start_observing();
		$error = Workflow::allow( array( 'script-src' => array( "'unsafe-eval'" ) ), '' );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 1, Workflow::slot( 'candidate' ), 'Nothing changed.' );
		$ok = Workflow::allow( array( 'script-src' => array( "'unsafe-eval'" ) ), 'The lightbox plugin calls Function()' );
		$this->assertSame( array( 2 ), $ok['revs'] );
	}

	public function test_allow_needs_a_policy_in_use() {
		$this->assertInstanceOf( \WP_Error::class, Workflow::allow( array( 'img-src' => array( 'https://a.example.com' ) ), 'x' ) );
	}

	public function test_only_20_revisions_are_kept_but_slot_revisions_survive() {
		Workflow::start_observing();
		Workflow::enforce(); // Revision 1 enforced.
		for ( $i = 0; $i < 25; $i++ ) {
			$policy = Workflow::slot_policy( 'enforced' );
			$policy->add_source( 'img-src', 'https://h' . $i . '.example.com' );
			Workflow::save_policy( $policy, 'step ' . $i, 'candidate' );
		}
		$revisions = Workflow::revisions();
		$this->assertCount( 20, $revisions );
		$this->assertArrayHasKey( 1, $revisions );
		$this->assertArrayHasKey( 26, $revisions );
	}

	public function test_compiled_headers_for_https() {
		Workflow::start_observing();
		Workflow::enforce();
		$policy = Workflow::slot_policy( 'enforced' );
		$policy->remove_source( 'img-src', 'data:' );
		Workflow::save_policy( $policy, 'trial' ); // Revision 2 in the candidate slot.

		$data = Workflow::compiled();
		$this->assertSame( array( 1, 2 ), $data['revs'] );
		$this->assertSame( array( 'example.com' ), $data['hosts'] );
		$u = $data['lines']['u'];
		$this->assertSame( 'sekisho-e="https://example.com/?sekisho-report=1&rev=1&slot=e&ctx=u", sekisho-r="https://example.com/?sekisho-report=1&rev=2&slot=r&ctx=u"', $u['Reporting-Endpoints'] );
		$this->assertStringEndsWith( '; report-uri https://example.com/?sekisho-report=1&rev=1&slot=e&ctx=u; report-to sekisho-e', $u['Content-Security-Policy'] );
		$this->assertStringContainsString( "script-src 'self' 'unsafe-inline' 'report-sample'", $u['Content-Security-Policy'] );
		$this->assertStringEndsWith( 'rev=2&slot=r&ctx=u; report-to sekisho-r', $u['Content-Security-Policy-Report-Only'] );
		$this->assertStringContainsString( 'ctx=a', $data['lines']['a']['Content-Security-Policy'] );
		$this->assertArrayNotHasKey( 'p', $data['lines'] );
	}

	public function test_http_sites_rely_on_report_uri_only() {
		$GLOBALS['sekisho_test_home'] = 'http://example.com';
		Workflow::start_observing();
		$lines = Workflow::compiled()['lines']['u'];
		$this->assertArrayNotHasKey( 'Reporting-Endpoints', $lines );
		$this->assertStringNotContainsString( 'report-to', $lines['Content-Security-Policy-Report-Only'] );
		$this->assertStringContainsString( 'report-uri http://example.com/?sekisho-report=1&rev=1&slot=r&ctx=u', $lines['Content-Security-Policy-Report-Only'] );
	}

	public function test_paused_and_server_mode() {
		Workflow::start_observing();
		Workflow::set_paused( true );
		$lines = Workflow::compiled()['lines']['u'];
		$this->assertSame( array( 'Content-Security-Policy-Report-Only' ), array_keys( $lines ) );
		$this->assertStringNotContainsString( 'report-', $lines['Content-Security-Policy-Report-Only'] );
		$this->assertStringNotContainsString( "'report-sample'", $lines['Content-Security-Policy-Report-Only'] );

		Workflow::set_mode( 'server' );
		$data = Workflow::compiled();
		$this->assertSame( array(), $data['lines']['u'] );
		$this->assertSame( array( 1 ), $data['revs'], 'Server mode still accepts reports.' );
	}

	public function test_administrator_preview_enforces_the_candidate() {
		Settings::save( array( 'preview' => true ) );
		Workflow::start_observing();
		$lines = Workflow::compiled()['lines'];
		$this->assertArrayHasKey( 'p', $lines );
		$this->assertArrayHasKey( 'Content-Security-Policy', $lines['p'] );
		$this->assertArrayNotHasKey( 'Content-Security-Policy-Report-Only', $lines['p'] );
		$this->assertStringContainsString( 'rev=1&slot=r&ctx=a', $lines['p']['Content-Security-Policy'] );
		$this->assertArrayHasKey( 'Content-Security-Policy-Report-Only', $lines['u'] );
	}

	public function test_policy_filter_per_request() {
		Workflow::start_observing();
		add_filter(
			'sekisho_policy',
			function ( $policy, $slot, $ctx ) {
				$policy->add_source( 'frame-src', 'https://maps.example.com' );
				return $policy;
			}
		);
		$lines = Workflow::build_lines( 'u', true );
		$this->assertStringContainsString( "frame-src 'self' https://maps.example.com", $lines['Content-Security-Policy-Report-Only'] );
	}
}
