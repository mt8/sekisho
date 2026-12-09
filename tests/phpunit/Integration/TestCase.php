<?php
/**
 * Base class for integration tests.
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Integration;

use MT8\Sekisho\Reports\Report_Endpoint;
use MT8\Sekisho\Reports\Report_Store;
use MT8\Sekisho\Workflow;

abstract class TestCase extends \WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// wp-env defines WP_HOME; pin the site address for predictable report URLs and hosts.
		add_filter( 'option_home', array( $this, 'example_home' ), 99 );
		add_filter( 'option_siteurl', array( $this, 'example_home' ), 99 );
		delete_option( Workflow::OPTION_STATE );
		delete_option( Workflow::OPTION_REVISIONS );
		delete_option( Workflow::OPTION_HEADERS );
		delete_option( 'sekisho_settings' );
		delete_option( 'sekisho_decisions' );
		delete_option( Report_Store::OPTION_STATUS );
		delete_transient( 'sekisho_undecided' );
		Report_Store::clear();
		// Most tests are about visitors; the ones about the first stage set this back.
		Workflow::set_audience( Workflow::AUDIENCE_EVERYONE );
		Report_Endpoint::$terminate = false;
	}

	/**
	 * Site address used in the tests.
	 *
	 * @return string
	 */
	public function example_home() {
		return 'https://example.com';
	}

	/**
	 * Sends a report through the endpoint's processing.
	 *
	 * @param array  $report Raw csp-report body (fields).
	 * @param int    $rev    Revision.
	 * @param string $slot   e|r.
	 * @param string $ctx    a|u.
	 * @param string $ua     User-Agent.
	 * @param string $key    Key (administrators only).
	 * @return int Stored.
	 */
	protected function report( array $report, $rev, $slot = 'r', $ctx = 'u', $ua = 'Mozilla/5.0 Chrome/131.0 Safari/537.36', $key = '' ) {
		$report = array_merge(
			array(
				'document-uri'        => 'https://example.com/page/?q=1',
				'effective-directive' => 'img-src',
				'blocked-uri'         => 'https://cdn.example.org/a.png',
			),
			$report
		);
		return Report_Endpoint::process(
			'POST',
			'application/csp-report',
			(string) wp_json_encode( array( 'csp-report' => $report ) ),
			array(
				'rev'  => (string) $rev,
				'slot' => $slot,
				'ctx'  => $ctx,
				'key'  => $key,
			),
			$ua
		);
	}

	/**
	 * Rows of the table.
	 *
	 * @return array
	 */
	protected function rows() {
		return Report_Store::rows();
	}
}
