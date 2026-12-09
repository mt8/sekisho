<?php
/**
 * Headers on front-end responses and not on admin; each stage; administrator preview (§6).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Integration;

use MT8\Sekisho\Header_Sender;
use MT8\Sekisho\Settings;
use MT8\Sekisho\Workflow;

class HeadersTest extends TestCase {

	private function front_headers() {
		$this->go_to( home_url( '/' ) );
		return apply_filters( 'wp_headers', array( 'Content-Type' => 'text/html' ), $GLOBALS['wp'] );
	}

	public function test_off_sends_nothing() {
		$headers = $this->front_headers();
		$this->assertArrayNotHasKey( 'Content-Security-Policy', $headers );
		$this->assertArrayNotHasKey( 'Content-Security-Policy-Report-Only', $headers );
	}

	public function test_observe_sends_report_only() {
		$rev     = Workflow::start_observing();
		$headers = $this->front_headers();
		$this->assertArrayNotHasKey( 'Content-Security-Policy', $headers );
		$this->assertStringStartsWith( "default-src 'self';", $headers['Content-Security-Policy-Report-Only'] );
		$this->assertStringContainsString( "rev={$rev}&slot=r&ctx=u", $headers['Content-Security-Policy-Report-Only'] );
		$this->assertStringContainsString( 'sekisho-r="https://example.com/?sekisho-report=1', $headers['Reporting-Endpoints'] );
	}

	public function test_enforce_and_trial() {
		Workflow::start_observing();
		Workflow::enforce();
		$headers = $this->front_headers();
		$this->assertArrayHasKey( 'Content-Security-Policy', $headers );
		$this->assertArrayNotHasKey( 'Content-Security-Policy-Report-Only', $headers );

		$policy = Workflow::slot_policy( 'enforced' );
		$policy->remove_source( 'img-src', 'data:' );
		Workflow::save_policy( $policy, 'trial' );
		$headers = $this->front_headers();
		$this->assertStringContainsString( 'slot=e', $headers['Content-Security-Policy'] );
		$this->assertStringContainsString( 'slot=r', $headers['Content-Security-Policy-Report-Only'] );
	}

	public function test_logged_in_users_are_marked() {
		Workflow::start_observing();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$headers = $this->front_headers();
		$this->assertStringContainsString( 'ctx=a', $headers['Content-Security-Policy-Report-Only'] );
	}

	public function test_administrator_preview() {
		Settings::save( array( 'preview' => true ) );
		Workflow::start_observing();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$headers = $this->front_headers();
		$this->assertArrayHasKey( 'Content-Security-Policy', $headers );
		$this->assertArrayNotHasKey( 'Content-Security-Policy-Report-Only', $headers );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$headers = $this->front_headers();
		$this->assertArrayNotHasKey( 'Content-Security-Policy', $headers );
		$this->assertArrayHasKey( 'Content-Security-Policy-Report-Only', $headers );
	}

	public function test_not_on_admin_screens() {
		Workflow::start_observing();
		set_current_screen( 'dashboard' );
		$this->assertFalse( Header_Sender::is_front_end() );
		$this->assertSame( array(), Header_Sender::filter_headers( array() ) );
		set_current_screen( 'front' );
	}

	public function test_not_on_ajax() {
		Workflow::start_observing();
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertFalse( Header_Sender::is_front_end() );
		remove_filter( 'wp_doing_ajax', '__return_true' );
	}

	public function test_send_headers_filter() {
		Workflow::start_observing();
		add_filter( 'sekisho_send_headers', '__return_false' );
		$headers = $this->front_headers();
		$this->assertArrayNotHasKey( 'Content-Security-Policy-Report-Only', $headers );
		remove_filter( 'sekisho_send_headers', '__return_false' );
	}

	public function test_server_mode_sends_nothing() {
		Workflow::start_observing();
		Workflow::set_mode( 'server' );
		$headers = $this->front_headers();
		$this->assertArrayNotHasKey( 'Content-Security-Policy-Report-Only', $headers );
	}

	public function test_compiled_option_is_autoloaded() {
		Workflow::start_observing();
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Workflow::OPTION_HEADERS ) );
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on' ) );
	}
}
