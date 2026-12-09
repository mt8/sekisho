<?php
/**
 * Activation (single site and multisite) and uninstall (§12, §16).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Integration;

use MT8\Sekisho\Notifier;
use MT8\Sekisho\Plugin;
use MT8\Sekisho\Reports\Report_Store;

class ActivationTest extends TestCase {

	/**
	 * DDL runs on real tables in this test (the suite turns CREATE/DROP into temporary tables).
	 */
	private function real_ddl() {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function test_activation_creates_table_cron_and_schema_version() {
		$this->real_ddl();
		Plugin::activate( false );
		$this->assertTrue( Report_Store::table_exists() );
		$this->assertSame( Report_Store::DB_VERSION, (int) get_option( Report_Store::OPTION_DB_VERSION ) );
		$this->assertNotFalse( wp_next_scheduled( Notifier::CRON_HOOK ) );
		Plugin::deactivate( false );
		$this->assertFalse( wp_next_scheduled( Notifier::CRON_HOOK ) );
	}

	public function test_network_activation_sets_up_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (run with WP_TESTS_MULTISITE=1).' );
		}
		$this->real_ddl();
		$site = self::factory()->blog->create();
		Plugin::activate( true );
		switch_to_blog( $site );
		$this->assertTrue( Report_Store::table_exists() );
		$this->assertStringContainsString( '_' . $site . '_sekisho_reports', Report_Store::table() );
		restore_current_blog();
		$this->assertTrue( Report_Store::table_exists() );

		switch_to_blog( $site );
		Report_Store::drop();
		restore_current_blog();
	}

	public function test_uninstall_leaves_nothing() {
		$this->real_ddl();
		\MT8\Sekisho\Workflow::start_observing();
		update_option( 'sekisho_settings', array( 'samples' => false ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'sekisho/sekisho.php' );
		}
		include dirname( __DIR__, 3 ) . '/uninstall.php';

		$this->assertFalse( Report_Store::table_exists() );
		global $wpdb;
		$left = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'sekisho' ) . '%' ) );
		$this->assertSame( array(), $left );
		$this->assertFalse( wp_next_scheduled( Notifier::CRON_HOOK ) );

		// Put the table back for the other tests.
		Report_Store::install();
	}
}
