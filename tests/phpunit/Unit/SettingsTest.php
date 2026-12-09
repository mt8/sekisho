<?php
/**
 * Settings: pages for the self-check (§6.4).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Unit;

use MT8\Sekisho\Settings;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase {

	protected function setUp(): void {
		sekisho_test_reset();
	}

	public function test_paths_are_kept() {
		$this->assertSame( '/contact/', Settings::sanitize_path( ' /contact/ ' ) );
		$this->assertSame( '/shop/?page=2&sort=new', Settings::sanitize_path( '/shop/?page=2&sort=new' ) );
		$this->assertSame( '/a', Settings::sanitize_path( '/a#top' ) );
	}

	public function test_a_url_on_this_site_becomes_a_path() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertSame( '/contact/?a=1', Settings::sanitize_path( 'https://' . $host . '/contact/?a=1#form' ) );
		$this->assertSame( '/', Settings::sanitize_path( 'https://' . $host ) );
	}

	public function test_other_sites_and_broken_input_are_dropped() {
		$this->assertSame( '', Settings::sanitize_path( 'https://other.example.net/contact/' ) );
		$this->assertSame( '', Settings::sanitize_path( '//other.example.net/contact/' ) );
		$this->assertSame( '', Settings::sanitize_path( 'contact' ) );
		$this->assertSame( '', Settings::sanitize_path( '/a b' ) );
		$this->assertSame( '', Settings::sanitize_path( '/a\\b' ) );
		$this->assertSame( '', Settings::sanitize_path( "/a\nb" ) );
		$this->assertSame( '', Settings::sanitize_path( '/' . str_repeat( 'a', 200 ) ) );
	}

	public function test_list_is_unique_without_the_front_page_and_capped() {
		$this->assertSame( array( '/a/', '/b/' ), Settings::sanitize_paths( array( '/a/', '/', '/b/', '/a/', 'nope' ) ) );

		$many = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$many[] = '/p' . $i . '/';
		}
		$this->assertCount( Settings::MAX_CHECK_PATHS, Settings::sanitize_paths( $many ) );
	}

	public function test_sanitize_reads_one_path_per_line() {
		$settings = Settings::sanitize( array( 'check_paths' => "/contact/\n/shop/\r\n\n/contact/" ) );
		$this->assertSame( array( '/contact/', '/shop/' ), $settings['check_paths'] );
		$this->assertSame( array(), Settings::sanitize( array() )['check_paths'] );
	}
}
