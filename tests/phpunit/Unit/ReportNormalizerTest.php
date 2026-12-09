<?php
/**
 * Normalizer with report bodies from Chrome, Firefox and Safari in both formats (§7.3).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Unit;

use MT8\Sekisho\Reports\Report_Normalizer;
use PHPUnit\Framework\TestCase;

class ReportNormalizerTest extends TestCase {

	const HOSTS = array( 'example.com' );

	private function fixture( $name ) {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/reports/' . $name );
	}

	private function one( $name, $type = 'application/csp-report', $samples = false ) {
		$normalizer = new Report_Normalizer();
		$raw        = $normalizer->parse_body( $type, $this->fixture( $name ) );
		$this->assertCount( 1, $raw );
		return $normalizer->normalize( $raw[0], self::HOSTS, $samples );
	}

	public function test_chrome_report_uri_font() {
		$record = $this->one( 'chrome-csp-report-font.json', 'application/csp-report; charset=utf-8' );
		$this->assertSame( 'font-src', $record['directive'] );
		$this->assertSame( 'https://fonts.gstatic.com', $record['source'] );
		// Query string and fragment are removed.
		$this->assertSame( '/shop/item/', $record['page'] );
		$this->assertSame( '', $record['sample'] );
	}

	public function test_chrome_eval_with_same_origin_source_file_and_sample() {
		$record = $this->one( 'chrome-csp-report-eval.json', 'application/csp-report', true );
		$this->assertSame( 'script-src', $record['directive'] );
		$this->assertSame( 'eval', $record['source'] );
		$this->assertSame( '/wp-content/plugins/example-lightbox/js/lightbox.min.js', $record['source_file'] );
		$this->assertSame( 40, mb_strlen( $record['sample'] ) );

		$without = $this->one( 'chrome-csp-report-eval.json' );
		$this->assertSame( '', $without['sample'] );
	}

	public function test_reporting_api_batch() {
		$normalizer = new Report_Normalizer();
		$raw        = $normalizer->parse_body( 'application/reports+json', $this->fixture( 'chrome-reports-json.json' ) );
		$this->assertCount( 2, $raw, 'Only csp-violation reports are read.' );
		$first = $normalizer->normalize( $raw[0], self::HOSTS );
		$this->assertSame( 'script-src-elem', $first['directive'] );
		$this->assertSame( 'https://www.googletagmanager.com', $first['source'] );
		$this->assertSame( '/about/', $first['page'] );
		$this->assertSame( '/about/', $first['source_file'] );
		$second = $normalizer->normalize( $raw[1], self::HOSTS, true );
		$this->assertSame( 'style-src-attr', $second['directive'] );
		$this->assertSame( 'inline', $second['source'] );
		$this->assertSame( 'color: red', $second['sample'] );
	}

	public function test_application_json_is_accepted_in_both_shapes() {
		$normalizer = new Report_Normalizer();
		$this->assertCount( 1, $normalizer->parse_body( 'application/json', $this->fixture( 'chrome-csp-report-font.json' ) ) );
		$this->assertCount( 2, $normalizer->parse_body( 'application/json', $this->fixture( 'chrome-reports-json.json' ) ) );
	}

	public function test_firefox_without_effective_directive_or_disposition() {
		$record = $this->one( 'firefox-csp-report-frame.json' );
		$this->assertSame( 'frame-src', $record['directive'] );
		$this->assertSame( 'https://player.vimeo.com', $record['source'] );
		$this->assertSame( '/video/', $record['source_file'] );
	}

	public function test_firefox_extension_keyword() {
		$record = $this->one( 'firefox-csp-report-extension.json' );
		$this->assertSame( 'script-src-elem', $record['directive'] );
		$this->assertSame( 'moz-extension:', $record['source'] );
	}

	public function test_safari_inline_with_empty_blocked_uri() {
		$record = $this->one( 'safari-csp-report-inline.json' );
		$this->assertSame( 'script-src', $record['directive'] );
		$this->assertSame( 'inline', $record['source'] );
		$this->assertSame( '/contact/', $record['page'] );
	}

	public function test_safari_mixed_content_keeps_the_http_origin() {
		$record = $this->one( 'safari-csp-report-mixed.json' );
		$this->assertSame( 'img-src', $record['directive'] );
		$this->assertSame( 'http://example.com', $record['source'] );
	}

	public function test_foreign_document_is_dropped() {
		$this->assertNull( $this->one( 'foreign-host.json' ) );
	}

	public function test_additional_hosts_are_accepted() {
		$normalizer = new Report_Normalizer();
		$raw        = $normalizer->parse_body( 'application/csp-report', $this->fixture( 'foreign-host.json' ) );
		$this->assertNotNull( $normalizer->normalize( $raw[0], array( 'example.com', 'attacker.example.net' ) ) );
	}

	public function test_wrong_types_and_bodies_are_dropped() {
		$normalizer = new Report_Normalizer();
		$this->assertSame( array(), $normalizer->parse_body( 'text/plain', $this->fixture( 'chrome-csp-report-font.json' ) ) );
		$this->assertSame( array(), $normalizer->parse_body( 'application/csp-report', 'not json' ) );
		$this->assertSame( array(), $normalizer->parse_body( 'application/csp-report', '"string"' ) );
		$this->assertSame( array(), $normalizer->parse_body( 'application/reports+json', '[{"type":"csp-violation","body":"x"}]' ) );
	}

	public function test_at_most_20_reports_per_request() {
		$report = json_decode( $this->fixture( 'chrome-reports-json.json' ), true )[0];
		$batch  = array_fill( 0, 30, $report );
		$normalizer = new Report_Normalizer();
		$this->assertCount( 20, $normalizer->parse_body( 'application/reports+json', json_encode( $batch ) ) );
	}

	public function test_bad_directive_and_clamping() {
		$normalizer = new Report_Normalizer();
		$this->assertNull( $normalizer->normalize( array( 'document-uri' => 'https://example.com/', 'effective-directive' => '<script>', 'blocked-uri' => 'https://a.example.org' ), self::HOSTS ) );
		$long   = 'https://example.com/' . str_repeat( 'a', 600 );
		$record = $normalizer->normalize( array( 'document-uri' => $long, 'effective-directive' => 'img-src', 'blocked-uri' => 'data:image/png;base64,AAAA' ), self::HOSTS );
		$this->assertSame( 255, strlen( $record['page'] ) );
		$this->assertSame( 'data', $record['source'] );
	}

	public function test_default_ports_are_dropped_and_others_kept() {
		$normalizer = new Report_Normalizer();
		$this->assertSame( 'https://cdn.example.org', $normalizer->source( 'https://cdn.example.org:443/x.js', 'script-src', 'https://example.com' ) );
		$this->assertSame( 'https://cdn.example.org:8443', $normalizer->source( 'https://cdn.example.org:8443/x.js', 'script-src', 'https://example.com' ) );
		$this->assertSame( 'blob', $normalizer->source( 'blob:https://example.com/uuid', 'worker-src', 'https://example.com' ) );
		$this->assertSame( 'chrome-extension:', $normalizer->source( 'chrome-extension://abcdef/content.js', 'script-src', 'https://example.com' ) );
	}

	public function test_browser_flags() {
		$chrome  = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
		$edge    = $chrome . ' Edg/131.0.0.0';
		$firefox = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.0; rv:133.0) Gecko/20100101 Firefox/133.0';
		$safari  = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
		$inapp   = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Instagram 350.0';
		$this->assertSame( Report_Normalizer::BROWSER_CHROME | Report_Normalizer::BROWSER_REGULAR, Report_Normalizer::browser_flags( $chrome ) );
		$this->assertSame( Report_Normalizer::BROWSER_EDGE | Report_Normalizer::BROWSER_REGULAR, Report_Normalizer::browser_flags( $edge ) );
		$this->assertSame( Report_Normalizer::BROWSER_FIREFOX | Report_Normalizer::BROWSER_REGULAR, Report_Normalizer::browser_flags( $firefox ) );
		$this->assertSame( Report_Normalizer::BROWSER_SAFARI | Report_Normalizer::BROWSER_REGULAR, Report_Normalizer::browser_flags( $safari ) );
		$this->assertSame( Report_Normalizer::BROWSER_OTHER | Report_Normalizer::BROWSER_IN_APP, Report_Normalizer::browser_flags( $inapp ) );
		$this->assertSame( array( 'Chrome', 'in-app' ), Report_Normalizer::browser_labels( Report_Normalizer::BROWSER_CHROME | Report_Normalizer::BROWSER_IN_APP ) );
	}
}
