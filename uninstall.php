<?php
/**
 * Uninstall: drops the report table and deletes every option, on every site of a network.
 *
 * A header that was exported to the server configuration is not removed: delete the lines
 * between "# BEGIN Sekisho" and "# END Sekisho" (Apache) or the add_header lines (nginx).
 *
 * @package MT8\Sekisho
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes Sekisho's data from the current site.
 *
 * @return void
 */
function sekisho_uninstall_site() {
	global $wpdb;
	$sekisho_table = $wpdb->prefix . 'sekisho_reports';
	$wpdb->query( "DROP TABLE IF EXISTS {$sekisho_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table name only.

	foreach ( array( 'sekisho_headers', 'sekisho_state', 'sekisho_revisions', 'sekisho_decisions', 'sekisho_settings', 'sekisho_db_version', 'sekisho_store_status', 'sekisho_check' ) as $sekisho_option ) {
		delete_option( $sekisho_option );
	}
	delete_transient( 'sekisho_undecided' );
	wp_clear_scheduled_hook( 'sekisho_daily' );
	wp_clear_scheduled_hook( 'sekisho_resume_reports' );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $sekisho_site_id ) {
		switch_to_blog( (int) $sekisho_site_id );
		sekisho_uninstall_site();
		restore_current_blog();
	}
} else {
	sekisho_uninstall_site();
}
