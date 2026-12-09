<?php
/**
 * Catalog and noise matching, attribution, grouping and hints (§8).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Unit;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Reports\Report_Normalizer;
use MT8\Sekisho\Reports\Report_Store;
use MT8\Sekisho\Review\Attributor;
use MT8\Sekisho\Review\Catalog;
use MT8\Sekisho\Review\Noise_Rules;
use MT8\Sekisho\Review\Reviewer;
use PHPUnit\Framework\TestCase;

class ReviewLabelsTest extends TestCase {

	protected function setUp(): void {
		sekisho_test_reset();
	}

	private function attributor() {
		return new Attributor(
			'/wp-content/plugins',
			'/wp-content/themes',
			'/wp-includes',
			function ( $type, $slug ) {
				return ucfirst( $type ) . ' ' . $slug;
			}
		);
	}

	public function test_bundled_catalog_is_well_formed_and_valid() {
		$catalog   = new Catalog();
		$validator = new \MT8\Sekisho\Policy\Policy_Validator();
		$this->assertGreaterThanOrEqual( 15, count( $catalog->services() ) );
		foreach ( $catalog->services() as $id => $service ) {
			$this->assertNotEmpty( $service['label'], $id );
			$this->assertNotEmpty( $service['sources'], $id );
			foreach ( $service['sources'] as $directive => $sources ) {
				$this->assertTrue( Policy::is_known( $directive ), $id . ' ' . $directive );
				foreach ( $sources as $source ) {
					$this->assertNull( $validator->source_error( $source ), $id . ' ' . $source );
				}
			}
		}
	}

	public function test_catalog_matching() {
		$catalog = new Catalog();
		$this->assertSame( array( 'google-fonts', 'google-maps-api' ), $catalog->match( 'https://fonts.gstatic.com', 'font-src' ) );
		$this->assertContains( 'google-analytics', $catalog->match( 'https://region1.google-analytics.com', 'connect-src' ) );
		$this->assertContains( 'google-analytics', $catalog->match( 'https://www.googletagmanager.com', 'script-src' ) );
		$this->assertSame( array( 'gravatar' ), $catalog->match( 'https://secure.gravatar.com', 'img-src' ) );
		$this->assertSame( array(), $catalog->match( 'https://unknown.example.org', 'script-src' ) );
		$this->assertSame( array(), $catalog->match( 'http://fonts.gstatic.com', 'font-src' ), 'The scheme must match.' );
		$this->assertSame( array(), $catalog->match( 'inline', 'script-src' ) );
	}

	public function test_wildcard_matches_subdomains_only() {
		$this->assertTrue( Catalog::source_matches( 'https://*.example.com', 'https://a.example.com' ) );
		$this->assertTrue( Catalog::source_matches( 'https://*.example.com', 'https://a.b.example.com' ) );
		$this->assertFalse( Catalog::source_matches( 'https://*.example.com', 'https://example.com' ) );
		$this->assertFalse( Catalog::source_matches( 'https://*.example.com', 'https://badexample.com' ) );
		$this->assertFalse( Catalog::source_matches( 'https://example.com', 'https://example.com:8443' ) );
		$this->assertTrue( Catalog::source_matches( 'https://example.com:*', 'https://example.com:8443' ) );
	}

	public function test_catalog_filter() {
		add_filter(
			'sekisho_catalog',
			function ( $services ) {
				$services['example-widget'] = array(
					'label'   => 'Example widget',
					'sources' => array( 'script-src' => array( 'https://widget.example.org' ) ),
				);
				return $services;
			}
		);
		$catalog = new Catalog();
		$this->assertSame( array( 'example-widget' ), $catalog->match( 'https://widget.example.org', 'script-src' ) );
	}

	public function test_noise_rules() {
		$this->assertSame( 'extension', Noise_Rules::match( 'chrome-extension:' )['code'] );
		$this->assertSame( 'extension', Noise_Rules::match( 'moz-extension:' )['code'] );
		$this->assertSame( 'extension', Noise_Rules::match( 'inline', 'safari-web-extension:' )['code'] );
		$this->assertSame( 'proxy', Noise_Rules::match( 'https://translate.googleapis.com' )['code'] );
		$this->assertSame( 'proxy', Noise_Rules::match( 'https://example-com.translate.goog' )['code'] );
		$in_app = Report_Normalizer::BROWSER_SAFARI | Report_Normalizer::BROWSER_IN_APP;
		$this->assertSame( 'in_app', Noise_Rules::match( 'https://tracker.example.org', '', $in_app )['code'] );
		$this->assertNull( Noise_Rules::match( 'https://tracker.example.org', '', $in_app | Report_Normalizer::BROWSER_REGULAR ) );
		$this->assertNull( Noise_Rules::match( 'https://tracker.example.org', '', $in_app, true ), 'Known sources are not noise.' );
		$this->assertNull( Noise_Rules::match( 'https://fonts.gstatic.com' ) );
	}

	public function test_attribution() {
		$attributor = $this->attributor();
		$this->assertSame(
			array(
				'type' => 'plugin',
				'slug' => 'example-lightbox',
				'name' => 'Plugin example-lightbox',
			),
			$attributor->attribute( '/wp-content/plugins/example-lightbox/js/lightbox.min.js' )
		);
		$this->assertSame( 'theme', $attributor->attribute( '/wp-content/themes/example-theme/assets/app.js' )['type'] );
		$this->assertSame( 'core', $attributor->attribute( '/wp-includes/js/wp-emoji-release.min.js' )['type'] );
		$this->assertNull( $attributor->attribute( '/about/' ) );
		$this->assertNull( $attributor->attribute( 'https://cdn.example.org' ) );
		$this->assertNull( $attributor->attribute( '/wp-content/plugins/readme.txt' ) );
	}

	private function row( array $data ) {
		return array_merge(
			array(
				'rev'         => 2,
				'slot'        => 'r',
				'directive'   => 'img-src',
				'source'      => 'https://unknown.example.org',
				'source_file' => '',
				'sample'      => '',
				'first_page'  => '/',
				'last_page'   => '/',
				'browsers'    => Report_Normalizer::BROWSER_CHROME | Report_Normalizer::BROWSER_REGULAR,
				'ctx'         => Report_Store::CTX_VISITOR,
				'hits'        => 1,
				'first_seen'  => '2026-12-01 00:00:00',
				'last_seen'   => '2026-12-01 00:00:00',
			),
			$data
		);
	}

	public function test_grouping_labels_and_hints() {
		// "Blocked" means blocked now: revision 2 is the enforced one.
		update_option( 'sekisho_state', array( 'enforced' => 2, 'audience' => 'everyone' ) );
		$reviewer = new Reviewer( new Catalog(), $this->attributor() );
		$rows     = array(
			$this->row( array( 'directive' => 'script-src-elem', 'source' => 'https://www.googletagmanager.com', 'hits' => 3, 'first_page' => '/a/', 'last_seen' => '2026-12-03 00:00:00', 'last_page' => '/c/' ) ),
			$this->row( array( 'directive' => 'script-src', 'source' => 'https://www.googletagmanager.com', 'hits' => 2, 'slot' => 'e', 'first_seen' => '2026-11-30 00:00:00', 'first_page' => '/first/' ) ),
			$this->row( array( 'directive' => 'script-src', 'source' => 'eval', 'source_file' => '/wp-content/plugins/example-lightbox/js/lightbox.min.js' ) ),
			$this->row( array( 'source' => 'http://example.com' ) ),
			$this->row( array( 'source' => 'https://secure.gravatar.com', 'ctx' => Report_Store::CTX_LOGGED_IN ) ),
			$this->row( array( 'directive' => 'script-src', 'source' => 'chrome-extension:' ) ),
			$this->row( array( 'source' => 'https://unknown.example.org', 'hits' => 1 ) ),
		);
		$decisions = array(
			'img-src|https://secure.gravatar.com' => array( 'decision' => 'allow', 'note' => '' ),
		);
		$items = $reviewer->group_rows( $rows, $decisions, array( 'https' => true, 'hosts' => array( 'example.com' ) ) );
		$by    = array();
		foreach ( $items as $item ) {
			$by[ $item['key'] ] = $item;
		}

		$this->assertCount( 6, $items );
		$gtm = $by['script-src|https://www.googletagmanager.com'];
		$this->assertSame( 5, $gtm['hits'] );
		$this->assertSame( array( 'script-src-elem', 'script-src' ), $gtm['directives'] );
		$this->assertTrue( $gtm['blocked'] );
		$this->assertTrue( $gtm['reported'] );
		$this->assertSame( '/first/', $gtm['first_page'] );
		$this->assertSame( '/c/', $gtm['last_page'] );
		$this->assertSame( 'google-analytics', $gtm['catalog'][0]['id'] );
		$this->assertFalse( $gtm['unknown'] );

		$eval = $by['script-src|eval'];
		$this->assertSame( 'Plugin example-lightbox', $eval['attribution'][0]['name'] );
		$this->assertSame( array( 'eval' ), array_column( $eval['hints'], 'code' ) );
		$this->assertStringContainsString( 'Plugin example-lightbox', $eval['hints'][0]['message'] );
		$this->assertSame( "'unsafe-eval'", $eval['expression'] );

		$this->assertContains( 'mixed', array_column( $by['img-src|http://example.com']['hints'], 'code' ) );
		$this->assertContains( 'logged_in', array_column( $by['img-src|https://secure.gravatar.com']['hints'], 'code' ) );
		$this->assertSame( 'allow', $by['img-src|https://secure.gravatar.com']['decision']['decision'] );
		$this->assertSame( 'extension', $by['script-src|chrome-extension:']['noise']['code'] );
		$this->assertNull( $by['script-src|chrome-extension:']['expression'] );
		$this->assertTrue( $by['img-src|https://unknown.example.org']['unknown'] );

		// Unknown sources come first.
		$this->assertTrue( $items[0]['unknown'] );
	}

	public function test_filters_hide_noise_and_ignored_by_default() {
		$items = array(
			array( 'directive' => 'img-src', 'decision' => null, 'noise' => array( 'code' => 'extension' ), 'blocked' => false, 'unknown' => false ),
			array( 'directive' => 'img-src', 'decision' => array( 'decision' => 'ignore' ), 'noise' => null, 'blocked' => false, 'unknown' => false ),
			array( 'directive' => 'img-src', 'decision' => null, 'noise' => null, 'blocked' => true, 'unknown' => true ),
			array( 'directive' => 'font-src', 'decision' => array( 'decision' => 'fix' ), 'noise' => null, 'blocked' => false, 'unknown' => false ),
		);
		$this->assertCount( 2, Reviewer::filter( $items, array() ) );
		$this->assertCount( 4, Reviewer::filter( $items, array( 'noise' => true ) ) );
		$this->assertCount( 1, Reviewer::filter( $items, array( 'decision' => 'ignore' ) ) );
		$this->assertCount( 1, Reviewer::filter( $items, array( 'status' => 'blocked' ) ) );
		$this->assertCount( 1, Reviewer::filter( $items, array( 'unknown' => true ) ) );
		$this->assertCount( 1, Reviewer::filter( $items, array( 'directive' => 'font-src' ) ) );
	}

	public function test_expressions() {
		$this->assertSame( "'unsafe-inline'", Reviewer::expression( 'inline' ) );
		$this->assertSame( "'wasm-unsafe-eval'", Reviewer::expression( 'wasm-eval' ) );
		$this->assertSame( 'data:', Reviewer::expression( 'data' ) );
		$this->assertSame( 'blob:', Reviewer::expression( 'blob' ) );
		$this->assertSame( 'https://cdn.example.org:8443', Reviewer::expression( 'https://cdn.example.org:8443' ) );
		$this->assertNull( Reviewer::expression( 'moz-extension:' ) );
	}
}
