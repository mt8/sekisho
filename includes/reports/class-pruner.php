<?php
/**
 * Deletes rows of old revisions (§7.4).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Reports;

use MT8\Sekisho\Settings;
use MT8\Sekisho\Workflow;

defined( 'ABSPATH' ) || exit;

/**
 * Pruner. Rows of revisions in a slot are kept; rows of other revisions are deleted once they
 * have not been seen for the retention period (30 days by default).
 */
class Pruner {

	/**
	 * Prunes.
	 *
	 * @param int|null $now Current time (tests).
	 * @return int Rows deleted.
	 */
	public static function run( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$days    = max( 1, (int) Settings::get( 'retention_days' ) );
		$deleted = Report_Store::delete_old( $now - $days * DAY_IN_SECONDS, Workflow::slot_revisions() );
		Report_Store::is_full( true );
		return $deleted;
	}
}
