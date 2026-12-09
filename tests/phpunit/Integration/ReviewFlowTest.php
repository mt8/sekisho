<?php
/**
 * Review flow: reports → sources → allow / ignore / fix → revisions (§8, §9).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Integration;

use MT8\Sekisho\Notifier;
use MT8\Sekisho\Review\Reviewer;
use MT8\Sekisho\Workflow;

class ReviewFlowTest extends TestCase {

	public function test_allow_ignore_fix() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$rev = Workflow::start_observing();
		$this->report( array( 'effective-directive' => 'font-src', 'blocked-uri' => 'https://fonts.gstatic.com/x.woff2' ), $rev );
		$this->report( array( 'effective-directive' => 'script-src-elem', 'blocked-uri' => 'https://unknown.example.org/t.js' ), $rev );
		$this->report( array( 'effective-directive' => 'img-src', 'blocked-uri' => 'http://example.com/old.jpg' ), $rev );
		$this->report( array( 'effective-directive' => 'script-src-elem', 'blocked-uri' => 'chrome-extension://abc/x.js' ), $rev );

		$reviewer = new Reviewer();
		$sources  = $reviewer->sources();
		$this->assertCount( 3, $sources['items'], 'Noise is hidden by default.' );
		$this->assertSame( 1, $sources['hidden'] );
		$this->assertSame( 'https://unknown.example.org', $sources['items'][0]['source'], 'Unknown first.' );
		$this->assertSame( 3, $reviewer->undecided_count( true ) );

		// Allow the Google Fonts bundle.
		$result = $reviewer->decide( 'font-src', 'https://fonts.gstatic.com', 'allow', '', 'google-fonts' );
		$this->assertCount( 1, $result['revs'] );
		$policy = Workflow::slot_policy( 'candidate' );
		$this->assertTrue( $policy->has_source( 'font-src', 'https://fonts.gstatic.com' ) );
		$this->assertTrue( $policy->has_source( 'style-src', 'https://fonts.googleapis.com' ) );

		// The allow created a new revision. The two sources still waiting for a decision stay in
		// the review list, carried over from the earlier revision; noise and the allowed one do not.
		$carried = $reviewer->sources()['items'];
		$this->assertSame( array( 'https://unknown.example.org', 'http://example.com' ), array_column( $carried, 'source' ) );
		$this->assertSame( array( true, true ), array_column( $carried, 'carried' ) );
		$this->assertSame( array( false, false ), array_column( $carried, 'blocked' ) );
		$this->assertSame( 2, $reviewer->undecided_count( true ) );

		$reviewer->decide( 'script-src', 'https://unknown.example.org', 'ignore', 'Old tag, accepted as blocked' );
		$reviewer->decide( 'img-src', 'http://example.com', 'fix', 'Replace http:// image URLs' );
		$this->assertCount( 1, $reviewer->to_fix() );

		// Everything has a decision now: nothing is carried over. "Older policies" keeps the history.
		$this->assertSame( array(), $reviewer->sources()['items'] );
		$this->assertSame( 0, $reviewer->undecided_count( true ) );
		$this->assertCount( 4, $reviewer->older() );

		// A source reported again under the new revision is listed once, as a current report.
		$this->report( array( 'effective-directive' => 'connect-src', 'blocked-uri' => 'https://api.example.org/v1' ), $rev );
		$this->report( array( 'effective-directive' => 'connect-src', 'blocked-uri' => 'https://api.example.org/v1' ), Workflow::slot( 'candidate' ) );
		$again = $reviewer->sources()['items'];
		$this->assertSame( array( 'https://api.example.org' ), array_column( $again, 'source' ) );
		$this->assertFalse( $again[0]['carried'] );

		$decisions = Reviewer::decisions();
		$this->assertSame( 'ignore', $decisions['script-src|https://unknown.example.org']['decision'] );
	}

	public function test_blocked_means_blocked_now() {
		$rev = Workflow::start_observing();
		Workflow::enforce();
		$this->report( array( 'effective-directive' => 'img-src', 'blocked-uri' => 'https://cdn.example.org/a.png' ), $rev, 'e' );
		$reviewer = new Reviewer();
		$this->assertTrue( $reviewer->sources()['items'][0]['blocked'] );

		Workflow::back_to_observe();
		$item = $reviewer->sources()['items'][0];
		$this->assertFalse( $item['blocked'], 'Back in the candidate slot, the revision only reports.' );
		$this->assertTrue( $item['reported'] );
	}

	public function test_the_digest_lists_only_so_many_sources() {
		$item  = array(
			'source'      => 'https://cdn.example.org',
			'directive'   => 'img-src',
			'hits'        => 1,
			'catalog'     => array(),
			'attribution' => array(),
			'unknown'     => false,
			'last_page'   => '/',
		);
		$body  = \MT8\Sekisho\Notifier::body(
			array(
				'new'     => array_fill( 0, 25, $item ),
				'blocked' => array(),
			)
		);
		$this->assertSame( 20, substr_count( $body, 'https://cdn.example.org' ) );
		$this->assertStringContainsString( '5 more', $body );
	}

	public function test_nothing_is_allowed_automatically() {
		$rev = Workflow::start_observing();
		for ( $i = 0; $i < 50; $i++ ) {
			$this->report( array( 'blocked-uri' => 'https://many.example.org/' ), $rev );
		}
		$this->assertSame( $rev, Workflow::slot( 'candidate' ) );
		$this->assertFalse( Workflow::slot_policy( 'candidate' )->has_source( 'img-src', 'https://many.example.org' ) );
	}

	public function test_digest_lists_new_and_blocked_sources() {
		update_option( 'sekisho_settings', array( 'notify' => 'on' ) );
		$rev = Workflow::start_observing();
		Workflow::enforce();
		$this->report( array( 'blocked-uri' => 'https://new.example.org/' ), $rev, 'e' );
		$state                = Workflow::state();
		$state['last_digest'] = time() - HOUR_IN_SECONDS;
		Workflow::save_state( $state );

		reset_phpmailer_instance();
		// The multisite test network runs on "localhost", which PHPMailer rejects as a From domain.
		$from = static function () {
			return 'wordpress@example.com';
		};
		add_filter( 'wp_mail_from', $from );
		$this->assertTrue( Notifier::maybe_send() );
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertStringContainsString( 'https://new.example.org', $mailer->get_sent()->body );

		// Nothing new since: no email.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \MT8\Sekisho\Reports\Report_Store::table() . ' SET first_seen = %s, last_seen = %s', gmdate( 'Y-m-d H:i:s', time() - 60 ), gmdate( 'Y-m-d H:i:s', time() - 60 ) ) ); // phpcs:ignore
		reset_phpmailer_instance();
		$this->assertFalse( Notifier::maybe_send() );
	}
}
