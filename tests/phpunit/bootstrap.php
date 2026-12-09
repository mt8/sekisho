<?php
/**
 * Integration test bootstrap (WordPress test suite; wp-env or bin/install-wp-tests.sh).
 *
 * @package MT8\Sekisho
 */

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$sekisho_tests_dir = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/tmp/wordpress-tests-lib';
require $sekisho_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__, 2 ) . '/sekisho.php';
	}
);

require $sekisho_tests_dir . '/includes/bootstrap.php';

// Create the real table once, before the test cases turn CREATE TABLE into temporary tables.
\MT8\Sekisho\Reports\Report_Store::install();

require_once __DIR__ . '/Integration/TestCase.php';
