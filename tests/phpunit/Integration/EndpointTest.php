<?php
/**
 * The report endpoint: limits, unknown revision, foreign host, batches, counting (§7).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Integration;

use MT8\Sekisho\Reports\Report_Endpoint;
use MT8\Sekisho\Reports\Report_Store;
use MT8\Sekisho\Reports\Pruner;
use MT8\Sekisho\Workflow;

class EndpointTest extends TestCase {

	public function test_a_report_is_stored_aggregated() {
		$rev = Workflow::start_observing();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 1, $this->report( array( 'document-uri' => 'https://example.com/p' . $i . '/?secret=1' ), $rev ) );
		}
		$this->report( array(), $rev, 'r', 'a', 'Mozilla/5.0 Firefox/133.0' );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$row = $rows[0];
		$this->assertSame( '6', (string) $row['hits'] );
		$this->assertSame( 'https://cdn.example.org', $row['source'] );
		$this->assertSame( '/p0/', $row['first_page'] );
		$this->assertSame( '/page/', $row['last_page'] );
		$this->assertSame( (string) ( Report_Store::CTX_LOGGED_IN | Report_Store::CTX_VISITOR ), (string) $row['ctx'] );
		$this->assertSame( 3, (int) $row['browsers'] & 3, 'Chrome and Firefox flags are merged.' );
	}

	public function test_separate_rows_per_slot_and_revision() {
		$rev = Workflow::start_observing();
		Workflow::enforce();
		$this->report( array(), $rev, 'r' );
		$this->report( array(), $rev, 'e' );
		$this->assertCount( 2, $this->rows() );
	}

	public function test_dropped_input() {
		$rev  = Workflow::start_observing();
		$body = (string) wp_json_encode( array( 'csp-report' => array( 'document-uri' => 'https://example.com/', 'effective-directive' => 'img-src', 'blocked-uri' => 'https://a.example.org/x' ) ) );
		$q    = array(
			'rev'  => (string) $rev,
			'slot' => 'r',
			'ctx'  => 'u',
		);
		$this->assertSame( 0, Report_Endpoint::process( 'GET', 'application/csp-report', $body, $q ) );
		$this->assertSame( 0, Report_Endpoint::process( 'POST', 'text/plain', $body, $q ) );
		$this->assertSame( 0, Report_Endpoint::process( 'POST', 'application/csp-report', str_pad( $body, 70000 ), $q ) );
		$this->assertSame( 0, Report_Endpoint::process( 'POST', 'application/csp-report', $body, array_merge( $q, array( 'rev' => '999' ) ) ) );
		$this->assertSame( 0, Report_Endpoint::process( 'POST', 'application/csp-report', $body, array_merge( $q, array( 'rev' => '1 OR 1=1' ) ) ) );
		$this->assertSame( 0, Report_Endpoint::process( 'POST', 'application/csp-report', $body, array_merge( $q, array( 'slot' => 'x' ) ) ) );
		$this->assertSame( 0, $this->report( array( 'document-uri' => 'https://other.example.net/' ), $rev ) );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_additional_hosts() {
		update_option( 'sekisho_settings', array( 'hosts' => array( 'www.example.com' ) ) );
		$rev = Workflow::start_observing();
		$this->assertSame( 1, $this->report( array( 'document-uri' => 'https://www.example.com/' ), $rev ) );
	}

	public function test_paused_drops_everything() {
		$rev = Workflow::start_observing();
		Workflow::set_paused( true );
		$this->assertSame( 0, $this->report( array(), $rev ) );
	}

	public function test_batch_of_reports() {
		$rev     = Workflow::start_observing();
		$reports = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$reports[] = array(
				'type' => 'csp-violation',
				'url'  => 'https://example.com/',
				'body' => array(
					'documentURL'        => 'https://example.com/',
					'effectiveDirective' => 'font-src',
					'blockedURL'         => 'https://fonts.gstatic.com/f' . ( $i % 2 ) . '.woff2',
				),
			);
		}
		$stored = Report_Endpoint::process(
			'POST',
			'application/reports+json',
			(string) wp_json_encode( $reports ),
			array(
				'rev'  => (string) $rev,
				'slot' => 'r',
				'ctx'  => 'u',
			)
		);
		$this->assertSame( 20, $stored );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 20, (int) $rows[0]['hits'] );
	}

	public function test_row_limit() {
		$rev = Workflow::start_observing();
		$cap = static function () {
			return 2;
		};
		add_filter( 'sekisho_row_limit', $cap );
		$this->report( array( 'blocked-uri' => 'https://a.example.org/' ), $rev );
		$this->report( array( 'blocked-uri' => 'https://b.example.org/' ), $rev );
		$this->assertTrue( Report_Store::is_full( true ) );
		$this->assertSame( 0, $this->report( array( 'blocked-uri' => 'https://c.example.org/' ), $rev ), 'New rows are not added when full.' );
		$this->assertSame( 1, $this->report( array( 'blocked-uri' => 'https://a.example.org/' ), $rev ), 'Existing rows still count.' );
		$this->assertCount( 2, $this->rows() );
		remove_filter( 'sekisho_row_limit', $cap );
	}

	public function test_pruning() {
		$old = Workflow::start_observing();
		$this->report( array(), $old );
		Workflow::allow( array( 'img-src' => array( 'https://cdn.example.org' ) ), 'CDN' );
		$current = Workflow::slot( 'candidate' );
		$this->report( array( 'blocked-uri' => 'https://other.example.org/' ), $current );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Report_Store::table() . ' SET last_seen = %s', gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ) ); // phpcs:ignore

		$this->assertSame( 1, Pruner::run() );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( $current, (int) $rows[0]['rev'], 'Rows of revisions in a slot are kept.' );
	}

	public function test_maybe_handle_answers_without_output() {
		$rev                        = Workflow::start_observing();
		$_GET['sekisho-report']     = '1';
		$_GET['rev']                = (string) $rev;
		$_GET['slot']               = 'r';
		$_SERVER['REQUEST_METHOD']  = 'GET';
		ob_start();
		Report_Endpoint::maybe_handle();
		$this->assertSame( '', ob_get_clean() );
		unset( $_GET['sekisho-report'], $_GET['rev'], $_GET['slot'] );
	}
}
