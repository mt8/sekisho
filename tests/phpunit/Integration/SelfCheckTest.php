<?php
/**
 * Self-check: which pages are requested (§6.4).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Integration;

use MT8\Sekisho\Self_Check;
use MT8\Sekisho\Settings;
use MT8\Sekisho\Workflow;

class SelfCheckTest extends TestCase {

	/**
	 * URLs requested through the HTTP API.
	 *
	 * @var string[]
	 */
	private $requested = array();

	/**
	 * Status code to answer with, by URL. Default 200.
	 *
	 * @var array
	 */
	private $codes = array();

	/**
	 * HTML every request is answered with.
	 *
	 * @var string
	 */
	private $body = '<html></html>';

	public function set_up() {
		parent::set_up();
		$this->requested = array();
		$this->codes     = array();
		$this->body      = '<html></html>';
		delete_option( Self_Check::OPTION );
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
	}

	/**
	 * Answers every request locally and records its URL.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request arguments.
	 * @param string $url  URL.
	 * @return array|\WP_Error
	 */
	public function answer( $pre, $args, $url ) {
		$this->requested[] = $url;
		$code              = isset( $this->codes[ $url ] ) ? $this->codes[ $url ] : 200;
		if ( 0 === $code ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 7' );
		}
		return array(
			'headers'  => array(),
			'body'     => $this->body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	public function test_only_the_front_page_by_default() {
		$this->codes['https://www.example.com/'] = 301;
		$result                                  = Self_Check::run();
		$this->assertSame( array( 'https://example.com/', 'https://example.com/', 'https://www.example.com/' ), $this->requested );
		$this->assertSame( array( '/' ), $result['pages'] );
		$this->assertSame( 'good', $result['status'] );
	}

	public function test_listed_pages_are_requested_twice_each_on_this_site_only() {
		$this->codes['https://www.example.com/'] = 301;
		Settings::save( array( 'check_paths' => "/contact/\nhttps://other.example.net/x/\n/shop/?page=2\n//other.example.net/" ) );
		$result = Self_Check::run();

		$this->assertSame(
			array(
				'https://example.com/',
				'https://example.com/',
				'https://www.example.com/',
				'https://example.com/contact/',
				'https://example.com/contact/',
				'https://example.com/shop/?page=2',
				'https://example.com/shop/?page=2',
			),
			$this->requested
		);
		$this->assertSame( array( '/', '/contact/', '/shop/?page=2' ), $result['pages'] );
		$this->assertSame( array( '/', '/contact/', '/shop/?page=2' ), array_column( $result['items'], 'page' ) );
		$this->assertSame( $result, Self_Check::last() );
	}

	public function test_a_problem_on_a_listed_page_sets_the_overall_status() {
		$this->codes['https://www.example.com/']     = 301;
		$this->codes['https://example.com/gone/']    = 404;
		$this->codes['https://example.com/old-url/'] = 302;
		Settings::save( array( 'check_paths' => "/gone/\n/old-url/" ) );
		$result = Self_Check::run();

		$by_page = array_column( $result['items'], 'id', 'page' );
		$this->assertSame( 'ok', $by_page['/'] );
		$this->assertSame( 'loopback', $by_page['/gone/'] );
		$this->assertSame( 'redirect', $by_page['/old-url/'] );
		$this->assertSame( 'critical', $result['status'] );
	}

	public function test_given_paths_replace_the_settings_for_one_run() {
		$this->codes['https://www.example.com/'] = 301;
		Settings::save( array( 'check_paths' => '/contact/' ) );
		$result = Self_Check::run( array( '/landing/' ) );
		$this->assertSame( array( '/', '/landing/' ), $result['pages'] );
		$this->assertSame( array( '/contact/' ), Settings::get( 'check_paths' ) );
	}

	public function test_other_pages_are_skipped_when_the_site_does_not_answer() {
		$this->codes['https://example.com/'] = 0;
		Settings::save( array( 'check_paths' => '/contact/' ) );
		$result = Self_Check::run();
		$this->assertNotContains( 'https://example.com/contact/', $this->requested );
		$this->assertSame( array( '/' ), $result['pages'] );
		$this->assertSame( array( 'unreachable' ), array_column( $result['items'], 'id' ) );
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( 'The Content Security Policy header could not be checked', Self_Check::site_health_test()['label'] );
	}

	public function test_the_html_a_visitor_receives_is_scanned() {
		$this->body = '<html><head>'
			. '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>'
			. '<script src="/wp-includes/js/jquery/jquery.min.js"></script>'
			. '<link rel="stylesheet" href="//fonts.googleapis.com/css2?family=Inter">'
			. '<link rel="preload" as="font" href="https://fonts.gstatic.com/s/inter.woff2">'
			. '</head><body>'
			. '<img src="data:image/gif;base64,R0lGOD" data-src="https://images.example.net/a.jpg" srcset="https://cdn.example.net/a.jpg 1x, /b.jpg 2x">'
			. '<iframe src="https://www.youtube.com/embed/x"></iframe>'
			. '<form action="https://pay.example.com/checkout"></form>'
			. '<form action="/search"></form><a href="https://elsewhere.example/">link</a>'
			. '</body></html>';
		Workflow::start_observing();
		$result = Self_Check::run();
		$found  = array();
		foreach ( $result['scan'] as $finding ) {
			$found[] = $finding['directive'] . ' ' . $finding['source'];
		}
		sort( $found );
		$this->assertSame(
			array(
				'font-src https://fonts.gstatic.com',
				'form-action https://pay.example.com',
				'frame-src https://www.youtube.com',
				'img-src https://cdn.example.net',
				'img-src https://images.example.net',
				'script-src https://www.googletagmanager.com',
				'style-src https://fonts.googleapis.com',
			),
			$found,
			'Not the site itself, not data: (the starter policy allows it in img-src), not a link.'
		);
		$items = wp_list_filter( $result['items'], array( 'id' => 'scan' ) );
		$this->assertCount( 1, $items );
		$this->assertSame( 'recommended', current( $items )['status'] );
		$this->assertStringContainsString( 'script-src https://www.googletagmanager.com', current( $items )['message'] );

		// Allowed, also through a wildcard: not listed any more.
		$policy = Workflow::working_policy()['policy'];
		$policy->add_source( 'script-src', 'https://*.googletagmanager.com', 'Analytics' );
		$policy->add_source( 'form-action', 'https://pay.example.com', 'Payment' );
		Workflow::save_policy( $policy, 'allow' );
		$found = wp_list_pluck( Self_Check::run()['scan'], 'directive' );
		$this->assertNotContains( 'script-src', $found );
		$this->assertNotContains( 'form-action', $found );
	}

	public function test_nothing_is_scanned_while_off() {
		$this->body = '<script src="https://www.googletagmanager.com/gtag/js"></script>';
		$this->assertSame( array(), Self_Check::run()['scan'] );
	}
}
