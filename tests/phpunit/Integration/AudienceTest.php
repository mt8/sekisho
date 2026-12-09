<?php
/**
 * Whose browsers report: logged-in administrators only (the default), or every visitor.
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Integration;

use MT8\Sekisho\Reports\Report_Store;
use MT8\Sekisho\Self_Check;
use MT8\Sekisho\Workflow;

class AudienceTest extends TestCase {

	public function set_up() {
		parent::set_up();
		Workflow::set_audience( Workflow::AUDIENCE_ADMINS );
	}

	private function front_headers() {
		$this->go_to( home_url( '/' ) );
		return apply_filters( 'wp_headers', array(), $GLOBALS['wp'] );
	}

	private function key() {
		return Workflow::state()['key'];
	}

	public function test_reports_come_from_administrators_only_by_default() {
		delete_option( Workflow::OPTION_STATE );
		Workflow::start_observing();
		$this->assertSame( 'admins', Workflow::audience() );
		$this->assertNotSame( '', $this->key() );
	}

	public function test_only_administrators_receive_the_report_only_policy() {
		$rev = Workflow::start_observing();
		$this->assertSame( array(), $this->front_headers(), 'Visitors receive nothing.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array(), $this->front_headers(), 'Other logged-in users receive nothing.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$headers = $this->front_headers();
		$this->assertArrayNotHasKey( 'Content-Security-Policy', $headers );
		$this->assertStringContainsString( "rev={$rev}&slot=r&ctx=a&key=" . $this->key(), $headers['Content-Security-Policy-Report-Only'] );
	}

	public function test_enforcing_without_reports_from_visitors() {
		$rev = Workflow::start_observing();
		$this->assertTrue( Workflow::enforce() );
		$this->assertSame( 'admins', Workflow::audience() );

		$visitor = $this->front_headers();
		$this->assertStringStartsWith( "default-src 'self';", $visitor['Content-Security-Policy'] );
		$this->assertStringNotContainsString( 'report', $visitor['Content-Security-Policy'], 'No report address for visitors.' );
		$this->assertArrayNotHasKey( 'Reporting-Endpoints', $visitor );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( $visitor, $this->front_headers(), 'Other logged-in users are visitors here.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin = $this->front_headers();
		$this->assertStringContainsString( "rev={$rev}&slot=e&ctx=a&key=" . $this->key(), $admin['Content-Security-Policy'] );
		$this->assertSame( 0, $this->report( array(), $rev, 'e' ), 'A visitor cannot report.' );
		$this->assertSame( 1, $this->report( array(), $rev, 'e', 'a', 'Mozilla/5.0', $this->key() ) );

		// A trial: only administrators receive the candidate.
		wp_set_current_user( 0 );
		$policy = Workflow::slot_policy( 'enforced' );
		$policy->remove_source( 'img-src', 'data:' );
		Workflow::save_policy( $policy, 'trial' );
		$this->assertSame( 'trial', Workflow::stage() );
		$this->assertArrayNotHasKey( 'Content-Security-Policy-Report-Only', $this->front_headers() );
		$this->assertSame( array( 'content-security-policy' ), array_keys( Self_Check::expected()['policies'] ) );
		$this->assertSame( array(), Self_Check::expected()['revs'] );
	}

	public function test_reports_need_the_key() {
		$rev = Workflow::start_observing();
		$this->assertSame( 0, $this->report( array(), $rev, 'r', 'a' ) );
		$this->assertSame( 0, $this->report( array(), $rev, 'r', 'a', 'Mozilla/5.0', 'wrong' ) );
		$this->assertSame( 1, $this->report( array(), $rev, 'r', 'a', 'Mozilla/5.0', $this->key() ) );
		$this->assertCount( 1, $this->rows() );
	}

	public function test_reports_from_visitors_are_an_option() {
		$rev = Workflow::start_observing();
		$this->assertWPError( Workflow::set_mode( 'server' ), 'A web server cannot carry the key.' );

		$this->assertTrue( Workflow::set_audience( Workflow::AUDIENCE_EVERYONE ) );
		$headers = $this->front_headers();
		$this->assertStringContainsString( "rev={$rev}&slot=r&ctx=u", $headers['Content-Security-Policy-Report-Only'] );
		$this->assertStringNotContainsString( 'key=', $headers['Content-Security-Policy-Report-Only'] );
		$this->assertSame( 1, $this->report( array(), $rev ) );
		$this->assertTrue( Workflow::enforce() );
		$this->assertStringContainsString( 'slot=e&ctx=u', $this->front_headers()['Content-Security-Policy'] );

		$this->assertTrue( Workflow::set_audience( Workflow::AUDIENCE_ADMINS ), 'Also while enforcing: the policy stays.' );
		$this->assertStringNotContainsString( 'report', $this->front_headers()['Content-Security-Policy'] );
		$this->assertSame( 0, $this->report( array(), $rev, 'e' ) );

		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		Workflow::off();
		$this->assertSame( 'admins', Workflow::audience(), 'The next policy starts with administrators only.' );
	}

	public function test_self_check_sees_what_a_visitor_receives() {
		Workflow::start_observing();
		$this->assertSame( array(), Self_Check::expected()['policies'] );
		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		$this->assertArrayHasKey( 'content-security-policy-report-only', Self_Check::expected()['policies'] );
	}

	public function test_new_rows_are_limited_for_visitors_only() {
		add_filter( 'sekisho_new_rows_per_minute', array( $this, 'three' ) );
		$rev = Workflow::start_observing();
		Report_Store::status( true );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->report( array( 'blocked-uri' => "https://a{$i}.example.org/x.png" ), $rev, 'r', 'a', 'Mozilla/5.0', $this->key() );
		}
		$this->assertCount( 5, $this->rows(), 'Administrators are not limited.' );

		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		Report_Store::status( true );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->report( array( 'blocked-uri' => "https://v{$i}.example.org/x.png" ), $rev );
		}
		$this->assertCount( 8, $this->rows(), 'Three new rows in this minute.' );
		$this->assertGreaterThan( 0, Report_Store::status()['limited'] );
		$this->assertSame( 1, $this->report( array( 'blocked-uri' => 'https://v0.example.org/x.png' ), $rev ), 'A row that exists still counts.' );

		Report_Store::status( true );
		$this->assertSame( 1, $this->report( array( 'blocked-uri' => 'https://v4.example.org/x.png' ), $rev ), 'The next minute accepts new rows again.' );
		remove_filter( 'sekisho_new_rows_per_minute', array( $this, 'three' ) );
	}

	public function test_full_table_replaces_an_old_single_report() {
		global $wpdb;
		add_filter( 'sekisho_row_limit', array( $this, 'three' ) );
		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		$rev = Workflow::start_observing();
		foreach ( array( 'a', 'b', 'c' ) as $name ) {
			$this->report( array( 'blocked-uri' => "https://{$name}.example.org/x.png" ), $rev );
		}
		$this->report( array( 'blocked-uri' => 'https://b.example.org/x.png' ), $rev );
		$this->assertTrue( Report_Store::is_full( true ) );

		$this->assertSame( 0, $this->report( array( 'blocked-uri' => 'https://new.example.org/x.png' ), $rev ), 'Nothing old enough to replace.' );

		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Report_Store::table() . ' SET last_seen = %s', gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 1, $this->report( array( 'blocked-uri' => 'https://new.example.org/x.png' ), $rev ) );
		$sources = wp_list_pluck( $this->rows(), 'source' );
		$this->assertCount( 3, $sources );
		$this->assertContains( 'https://new.example.org', $sources );
		$this->assertContains( 'https://b.example.org', $sources, 'A source reported twice stays.' );
		remove_filter( 'sekisho_row_limit', array( $this, 'three' ) );
	}

	public function test_a_flood_switches_reporting_off_for_a_while() {
		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		$rev = Workflow::start_observing();
		$this->report( array(), $rev );
		Report_Store::status( true );

		// 200 reports within the next 20 seconds: a pace of 600 a minute.
		Report_Store::add(
			array(
				'directive'   => 'img-src',
				'source'      => 'https://cdn.example.org',
				'source_file' => '',
				'page'        => '/page/',
				'sample'      => '',
			),
			$rev,
			'r',
			'u',
			1,
			200
		);
		$status            = get_option( Report_Store::OPTION_STATUS );
		$status['checked'] = time() - Report_Store::CHECK_SECONDS;
		update_option( Report_Store::OPTION_STATUS, $status );
		$this->assertGreaterThan( Report_Store::flood_limit(), Report_Store::status()['rate'] );

		$this->assertTrue( Workflow::reporting_paused() );
		$headers = $this->front_headers();
		$this->assertStringNotContainsString( 'report-uri', $headers['Content-Security-Policy-Report-Only'] );
		$this->assertSame( 0, $this->report( array(), $rev ), 'Reports from cached pages are dropped.' );
		$this->assertNotFalse( wp_next_scheduled( Workflow::RESUME_HOOK ) );

		$state                = Workflow::state();
		$state['flood_until'] = time() - 1;
		Workflow::save_state( $state );
		Workflow::maybe_resume();
		$this->assertFalse( Workflow::reporting_paused() );
		$this->assertStringContainsString( 'report-uri', $this->front_headers()['Content-Security-Policy-Report-Only'] );
		wp_clear_scheduled_hook( Workflow::RESUME_HOOK );
	}

	public function test_a_new_key_replaces_the_old_one() {
		$rev = Workflow::start_observing();
		$old = $this->key();
		Workflow::new_key();
		$this->assertNotSame( $old, $this->key() );
		$this->assertSame( 0, $this->report( array(), $rev, 'r', 'a', 'Mozilla/5.0', $old ) );
		$this->assertSame( 1, $this->report( array(), $rev, 'r', 'a', 'Mozilla/5.0', $this->key() ) );

		$key = $this->key();
		Workflow::off();
		Workflow::start_observing();
		$this->assertNotSame( $key, $this->key(), 'Stopping makes a new key.' );
	}

	public function test_no_header_in_the_customizer_preview() {
		global $wp_customize;
		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		Workflow::start_observing();
		$this->assertArrayHasKey( 'Content-Security-Policy-Report-Only', $this->front_headers() );
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
		$wp_customize = new \WP_Customize_Manager();
		$wp_customize->start_previewing_theme();
		$this->assertSame( array(), $this->front_headers() );
		$wp_customize->stop_previewing_theme();
		$wp_customize = null;
	}

	public function test_reports_from_visitors_end_by_themselves() {
		$rev = Workflow::start_observing();
		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE, 72 );
		$this->assertEqualsWithDelta( time() + 72 * HOUR_IN_SECONDS, Workflow::state()['visitors_until'], 5 );
		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE, 9999 );
		$this->assertEqualsWithDelta( time() + 24 * HOUR_IN_SECONDS, Workflow::state()['visitors_until'], 5, 'Only the offered times.' );
		$this->assertSame( 1, $this->report( array(), $rev ) );

		// The time is over: the next page view or report switches them off, without WP-Cron.
		$state                   = Workflow::state();
		$state['visitors_until'] = time() - 1;
		Workflow::save_state( $state );
		Workflow::compile();
		$this->assertSame( 0, $this->report( array( 'blocked-uri' => 'https://late.example.org/x.png' ), $rev ), 'A late report without the key is dropped.' );
		$this->assertSame( 'admins', Workflow::audience() );
		$this->assertSame( array(), $this->front_headers() );

		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		$state                   = Workflow::state();
		$state['visitors_until'] = time() - 1;
		Workflow::save_state( $state );
		Workflow::compile();
		$this->assertSame( array(), $this->front_headers(), 'A page view ends them too.' );
		$this->assertSame( 'admins', Workflow::audience() );

		// The digest says so once.
		$this->assertGreaterThan( 0, Workflow::state()['visitors_ended'] );
		$this->assertStringContainsString( 'reached their time limit', \MT8\Sekisho\Notifier::body( array( 'new' => array(), 'blocked' => array() ), true ) );
		add_filter( 'pre_wp_mail', '__return_true' );
		$this->assertTrue( \MT8\Sekisho\Notifier::maybe_send( true ) );
		$this->assertSame( 0, Workflow::state()['visitors_ended'] );
		remove_filter( 'pre_wp_mail', '__return_true' );
	}

	public function test_server_mode_has_no_time_limit() {
		Workflow::start_observing();
		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		Workflow::set_mode( 'server' );
		$this->assertSame( 0, Workflow::state()['visitors_until'] );
		$this->assertFalse( Workflow::maybe_end_visitor_reports() );
		Workflow::set_mode( 'plugin' );
		$this->assertGreaterThan( time(), Workflow::state()['visitors_until'], 'Back in Plugin mode the limit applies again.' );
	}

	public function test_a_steady_pace_below_the_limit_does_not_pause() {
		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		$rev = Workflow::start_observing();
		$this->report( array(), $rev );
		Report_Store::status( true );
		// 80 reports in 20 seconds: 240 a minute.
		Report_Store::add(
			array(
				'directive'   => 'img-src',
				'source'      => 'https://cdn.example.org',
				'source_file' => '',
				'page'        => '/page/',
				'sample'      => '',
			),
			$rev,
			'r',
			'u',
			1,
			80
		);
		$status            = get_option( Report_Store::OPTION_STATUS );
		$status['checked'] = time() - Report_Store::CHECK_SECONDS;
		update_option( Report_Store::OPTION_STATUS, $status );
		$this->assertSame( 240, Report_Store::status()['rate'] );
		$this->assertFalse( Workflow::reporting_paused() );
	}

	public function three() {
		return 3;
	}
}
