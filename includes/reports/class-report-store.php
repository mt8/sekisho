<?php
/**
 * Aggregated report storage in {prefix}sekisho_reports (§7.4, §12).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Reports;

use MT8\Sekisho\Settings;
use MT8\Sekisho\Workflow;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A custom table, counted atomically; nothing to cache.

/**
 * Report store.
 */
class Report_Store {

	const DB_VERSION        = 1;
	const OPTION_DB_VERSION = 'sekisho_db_version';
	const OPTION_STATUS     = 'sekisho_store_status';

	/**
	 * How often the table is looked at while reports arrive. A flood is noticed after one
	 * or two of these, so this bounds how many reports a burst can write before reporting is
	 * switched off: what the server answers in 20 to 40 seconds.
	 */
	const CHECK_SECONDS = 20;

	// ctx flags, merged with a bitwise OR.
	const CTX_LOGGED_IN = 1;
	const CTX_VISITOR   = 2;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'sekisho_reports';
	}

	/**
	 * Creates or updates the table with dbDelta.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  fingerprint char(32) NOT NULL,
  rev int(10) unsigned NOT NULL DEFAULT 0,
  slot char(1) NOT NULL DEFAULT 'r',
  directive varchar(40) NOT NULL DEFAULT '',
  source varchar(255) NOT NULL DEFAULT '',
  source_file varchar(255) NOT NULL DEFAULT '',
  sample varchar(40) NOT NULL DEFAULT '',
  first_page varchar(255) NOT NULL DEFAULT '',
  last_page varchar(255) NOT NULL DEFAULT '',
  browsers smallint(5) unsigned NOT NULL DEFAULT 0,
  ctx tinyint(3) unsigned NOT NULL DEFAULT 0,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  first_seen datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  last_seen datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  PRIMARY KEY  (id),
  UNIQUE KEY fingerprint (fingerprint),
  KEY rev (rev),
  KEY last_seen (last_seen)
) {$charset};";
		dbDelta( $sql );
		update_option( self::OPTION_DB_VERSION, self::DB_VERSION, true );
	}

	/**
	 * Installs when the schema version is older than the code.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( (int) get_option( self::OPTION_DB_VERSION, 0 ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Drops the table.
	 *
	 * @return void
	 */
	public static function drop() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table name only.
		delete_option( self::OPTION_DB_VERSION );
		delete_option( self::OPTION_STATUS );
	}

	/**
	 * Fingerprint of a row.
	 *
	 * @param int    $rev    Revision.
	 * @param string $slot   e|r.
	 * @param array  $record Normalized record.
	 * @return string
	 */
	public static function fingerprint( $rev, $slot, array $record ) {
		return md5( (int) $rev . '|' . $slot . '|' . $record['directive'] . '|' . $record['source'] . '|' . $record['source_file'] );
	}

	/**
	 * Row limit (setting, filterable).
	 *
	 * @return int
	 */
	public static function row_limit() {
		/**
		 * Filters the maximum number of rows in the report table.
		 *
		 * @param int $limit Default from the settings (5,000).
		 */
		return max( 1, (int) apply_filters( 'sekisho_row_limit', (int) Settings::get( 'row_limit' ) ) );
	}

	/**
	 * New rows accepted in one minute while every visitor can send reports. Reports for rows
	 * that exist are always counted; this only slows down how fast the table can be filled
	 * with names nobody has seen.
	 *
	 * @return int
	 */
	public static function new_rows_per_minute() {
		/**
		 * Filters how many new rows the report table accepts in one minute.
		 *
		 * @param int $limit Default 30.
		 */
		return max( 1, (int) apply_filters( 'sekisho_new_rows_per_minute', 30 ) );
	}

	/**
	 * Reports in one minute above which reporting is switched off for a while (0: never).
	 *
	 * @return int
	 */
	public static function flood_limit() {
		/**
		 * Filters the pace of reports (per minute, measured every 20 seconds) above which
		 * Sekisho leaves the reporting directives out of the headers for an hour. 0 turns this
		 * off. The default suits a site of up to about 100,000 page views a day that has
		 * reviewed its sources as administrator first; a larger site can raise it.
		 *
		 * @param int $limit Default 300 (5 a second).
		 */
		return max( 0, (int) apply_filters( 'sekisho_report_flood_limit', 300 ) );
	}

	/**
	 * State of the table: rows, whether it is full, new rows in the current minute, the
	 * reports per minute last measured. Read from the database at most every CHECK_SECONDS;
	 * the result is kept in a small autoloaded option so the endpoint usually needs no extra query.
	 *
	 * @param bool $force Read now.
	 * @return array{checked: int, full: bool, rows: int, hits: int, new: int, new_start: int, rate: int, limited: int}
	 */
	public static function status( $force = false ) {
		$status = get_option( self::OPTION_STATUS, array() );
		$status = array_merge(
			array(
				'checked'   => 0,
				'full'      => false,
				'rows'      => 0,
				'hits'      => -1,
				'new'       => 0,
				'new_start' => 0,
				'rate'      => 0,
				'limited'   => 0,
			),
			is_array( $status ) ? $status : array()
		);
		$now    = time();
		if ( ! $force && $status['checked'] && $now - (int) $status['checked'] < self::CHECK_SECONDS ) {
			return $status;
		}

		global $wpdb;
		$totals  = $wpdb->get_row( 'SELECT COUNT(*) AS n, COALESCE(SUM(hits), 0) AS hits FROM ' . self::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name only.
		$rows    = is_array( $totals ) ? (int) $totals['n'] : 0;
		$hits    = is_array( $totals ) ? (int) $totals['hits'] : 0;
		$elapsed = $now - (int) $status['checked'];
		$rate    = (int) $status['rate'];
		if ( ! $force ) {
			// Reports since the last look, as a pace per minute. Pruning makes the sum smaller: no rate then.
			$rate = $status['checked'] && (int) $status['hits'] >= 0 && $hits > (int) $status['hits']
				? (int) round( ( $hits - (int) $status['hits'] ) * MINUTE_IN_SECONDS / max( self::CHECK_SECONDS, $elapsed ) )
				: 0;
		}
		// New rows are counted per minute, whatever the pace of these looks.
		$keep_new = ! $force && $now - (int) $status['new_start'] < MINUTE_IN_SECONDS;
		$status   = array(
			'checked'   => $now,
			'full'      => $rows >= self::row_limit(),
			'rows'      => $rows,
			'hits'      => $hits,
			'new'       => $keep_new ? (int) $status['new'] : 0,
			'new_start' => $keep_new ? (int) $status['new_start'] : $now,
			'rate'      => $rate,
			'limited'   => (int) $status['limited'],
		);
		update_option( self::OPTION_STATUS, $status, true );

		$limit = self::flood_limit();
		if ( ! $force && $limit && $rate > $limit ) {
			Workflow::flood_pause();
		}
		return $status;
	}

	/**
	 * Whether the table is full.
	 *
	 * @param bool $force Check now.
	 * @return bool
	 */
	public static function is_full( $force = false ) {
		return (bool) self::status( $force )['full'];
	}

	/**
	 * Adds to the status option without reading the table.
	 *
	 * @param array $changes Keys to set.
	 * @return void
	 */
	private static function touch_status( array $changes ) {
		$status = get_option( self::OPTION_STATUS, array() );
		if ( is_array( $status ) && isset( $status['checked'] ) ) {
			update_option( self::OPTION_STATUS, array_merge( $status, $changes ), true );
		}
	}

	/**
	 * Number of rows.
	 *
	 * @return int
	 */
	public static function count_rows() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name only.
	}

	/**
	 * Counts one or more reports. A row that exists is updated with one statement. A new row
	 * is added with an upsert, unless the table is full or (with `$limit_new`) too many new
	 * rows were added this minute. When the table is full, a new row replaces the oldest row
	 * that was reported only once and not for a day; when there is none, the report is dropped.
	 *
	 * @param array  $record    Normalized record.
	 * @param int    $rev       Revision.
	 * @param string $slot      e|r.
	 * @param string $ctx       a|u.
	 * @param int    $browsers  Browser flags.
	 * @param int    $hits      Number of reports.
	 * @param bool   $full      Table is full.
	 * @param bool   $limit_new Limit new rows per minute (reports anyone can send).
	 * @return bool Whether a row was written.
	 */
	public static function add( array $record, $rev, $slot, $ctx, $browsers, $hits = 1, $full = false, $limit_new = false ) {
		global $wpdb;
		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$fp    = self::fingerprint( $rev, $slot, $record );
		$ctxf  = 'a' === $ctx ? self::CTX_LOGGED_IN : self::CTX_VISITOR;

		$limited = false;
		if ( $limit_new ) {
			$status  = get_option( self::OPTION_STATUS, array() );
			$limited = is_array( $status ) && isset( $status['new'] ) && (int) $status['new'] >= self::new_rows_per_minute();
		}

		if ( $full || $limited ) {
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET hits = hits + %d, last_seen = %s, last_page = %s, browsers = browsers | %d, ctx = ctx | %d WHERE fingerprint = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
					(int) $hits,
					$now,
					$record['page'],
					(int) $browsers,
					$ctxf,
					$fp
				)
			);
			if ( $result ) {
				return true;
			}
			if ( $limited ) {
				if ( empty( $status['limited'] ) || time() - (int) $status['limited'] >= MINUTE_IN_SECONDS ) {
					self::touch_status( array( 'limited' => time() ) );
				}
				return false;
			}
			// Full: make room by dropping one old row that was reported once.
			$dropped = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE hits <= 1 AND last_seen < %s ORDER BY last_seen ASC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
					gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
				)
			);
			if ( ! $dropped ) {
				return false;
			}
		}

		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (fingerprint, rev, slot, directive, source, source_file, sample, first_page, last_page, browsers, ctx, hits, first_seen, last_seen) VALUES (%s, %d, %s, %s, %s, %s, %s, %s, %s, %d, %d, %d, %s, %s) ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits), last_seen = VALUES(last_seen), last_page = VALUES(last_page), browsers = browsers | VALUES(browsers), ctx = ctx | VALUES(ctx), sample = IF(sample = '', VALUES(sample), sample)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
				$fp,
				(int) $rev,
				'e' === $slot ? 'e' : 'r',
				$record['directive'],
				$record['source'],
				$record['source_file'],
				$record['sample'],
				$record['page'],
				$record['page'],
				(int) $browsers,
				$ctxf,
				(int) $hits,
				$now,
				$now
			)
		);
		// An upsert reports 1 affected row for an insert and 2 for an update.
		if ( $limit_new && 1 === (int) $result ) {
			$status = get_option( self::OPTION_STATUS, array() );
			self::touch_status( array( 'new' => ( is_array( $status ) && isset( $status['new'] ) ? (int) $status['new'] : 0 ) + 1 ) );
		}
		return (bool) $result;
	}

	/**
	 * Rows, optionally limited to revisions.
	 *
	 * @param int[]|null $revs    Revisions to include (null: all).
	 * @param bool       $exclude Exclude these revisions instead.
	 * @return array[]
	 */
	public static function rows( $revs = null, $exclude = false ) {
		global $wpdb;
		$table = self::table();
		if ( null === $revs ) {
			return (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY last_seen DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		}
		$revs = array_values( array_filter( array_map( 'intval', (array) $revs ) ) );
		if ( ! $revs ) {
			return $exclude ? self::rows() : array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $revs ), '%d' ) );
		$op           = $exclude ? 'NOT IN' : 'IN';
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE rev {$op} ({$placeholders}) ORDER BY last_seen DESC", $revs ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name, operator and placeholders only.
			ARRAY_A
		);
	}

	/**
	 * Directives with rows for revisions.
	 *
	 * @param int[] $revs Revisions.
	 * @return string[]
	 */
	public static function directives_for_revs( array $revs ) {
		$revs = array_values( array_filter( array_map( 'intval', $revs ) ) );
		if ( ! $revs || ! self::table_exists() ) {
			return array();
		}
		global $wpdb;
		$table        = self::table();
		$placeholders = implode( ', ', array_fill( 0, count( $revs ), '%d' ) );
		return array_map(
			'strval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT directive FROM {$table} WHERE rev IN ({$placeholders})", $revs ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name and placeholders only.
		);
	}

	/**
	 * First time each directive and source was seen, over all revisions.
	 *
	 * @return array<string, string> "directive|source" => first seen (UTC, MySQL format).
	 */
	public static function first_seen_index() {
		global $wpdb;
		$table = self::table();
		$out   = array();
		foreach ( (array) $wpdb->get_results( "SELECT directive, source, MIN(first_seen) AS first_seen FROM {$table} GROUP BY directive, source", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
			$out[ $row['directive'] . '|' . $row['source'] ] = $row['first_seen'];
		}
		return $out;
	}

	/**
	 * Deletes rows of revisions not in a slot that were last seen before a time.
	 *
	 * @param int   $before Unix time.
	 * @param int[] $keep   Revisions to keep.
	 * @return int Rows deleted.
	 */
	public static function delete_old( $before, array $keep ) {
		global $wpdb;
		$table = self::table();
		$keep  = array_values( array_filter( array_map( 'intval', $keep ) ) );
		$date  = gmdate( 'Y-m-d H:i:s', (int) $before );
		if ( $keep ) {
			$placeholders = implode( ', ', array_fill( 0, count( $keep ), '%d' ) );
			$args         = array_merge( array( $date ), $keep );
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE last_seen < %s AND rev NOT IN ({$placeholders})", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders only.
		}
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE last_seen < %s", $date ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
	}

	/**
	 * Deletes every row.
	 *
	 * @return void
	 */
	public static function clear() {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name only.
		delete_option( self::OPTION_STATUS );
	}

	/**
	 * Whether the table exists.
	 *
	 * @return bool
	 */
	public static function table_exists() {
		global $wpdb;
		$table = self::table();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
