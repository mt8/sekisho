<?php
/**
 * Daily digest of new sources, and the daily cron job (§9.1).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

use MT8\Sekisho\Reports\Pruner;
use MT8\Sekisho\Reports\Report_Store;
use MT8\Sekisho\Review\Reviewer;

defined( 'ABSPATH' ) || exit;

/**
 * Notifier.
 */
class Notifier {

	/**
	 * Sources listed per group in one email.
	 */
	const MAX_LINES = 20;

	const CRON_HOOK = 'sekisho_daily';

	/**
	 * Daily cron job: prune, then send the digest.
	 *
	 * @return void
	 */
	public static function run_daily() {
		if ( Plugin::disabled() || ! Report_Store::table_exists() ) {
			return;
		}
		Pruner::run();
		Workflow::maybe_end_visitor_reports();
		self::maybe_send();
	}

	/**
	 * Whether notifications are on now. "auto" (the default) means on once a policy is enforced.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$setting = Settings::get( 'notify' );
		if ( 'off' === $setting ) {
			return false;
		}
		if ( 'on' === $setting ) {
			return true;
		}
		return (bool) Workflow::slot( Workflow::SLOT_ENFORCED );
	}

	/**
	 * Recipient.
	 *
	 * @return string
	 */
	public static function recipient() {
		$email = (string) Settings::get( 'notify_email' );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * What is new since a time: sources seen for the first time, and sources blocked in the
	 * enforced slot without a decision. Ignored and noise sources are left out.
	 *
	 * @param int $since Unix time.
	 * @return array{new: array, blocked: array}
	 */
	public static function collect( $since ) {
		$reviewer = new Reviewer();
		$items    = $reviewer->sources( array( 'noise' => true ) )['items'];
		$index    = Report_Store::first_seen_index();
		$cut      = gmdate( 'Y-m-d H:i:s', (int) $since );
		$new      = array();
		$blocked  = array();
		foreach ( $items as $item ) {
			if ( $item['noise'] || ( $item['decision'] && 'ignore' === $item['decision']['decision'] ) ) {
				continue;
			}
			$first = $item['first_seen'];
			foreach ( $item['directives'] as $raw ) {
				$k = $raw . '|' . $item['source'];
				if ( isset( $index[ $k ] ) && $index[ $k ] < $first ) {
					$first = $index[ $k ];
				}
			}
			if ( $first >= $cut ) {
				$new[] = $item;
			} elseif ( $item['blocked'] && ! $item['decision'] && $item['last_seen'] >= $cut ) {
				$blocked[] = $item;
			}
		}
		return array(
			'new'     => $new,
			'blocked' => $blocked,
		);
	}

	/**
	 * Sends the digest when it is on and there is something new.
	 *
	 * @param bool $force Send even when notifications are off (WP-CLI).
	 * @return bool Whether an email was sent.
	 */
	public static function maybe_send( $force = false ) {
		$state = Workflow::state();
		$since = (int) $state['last_digest'];
		if ( ! $since ) {
			$since = $state['observe_start'] ? (int) $state['observe_start'] : time() - DAY_IN_SECONDS;
		}
		$now = time();
		if ( ! $force && ! self::enabled() ) {
			return false;
		}
		$found = self::collect( $since );

		$state                   = Workflow::state();
		$ended                   = (int) $state['visitors_ended'];
		$state['last_digest']    = $now;
		$state['visitors_ended'] = 0;
		Workflow::save_state( $state );

		if ( ! $found['new'] && ! $found['blocked'] && ! $ended ) {
			return false;
		}
		return wp_mail( self::recipient(), self::subject(), self::body( $found, (bool) $ended ) );
	}

	/**
	 * Subject.
	 *
	 * @return string
	 */
	private static function subject() {
		/* translators: %s: site name. */
		return sprintf( __( '[%s] Content Security Policy: new sources', 'sekisho' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
	}

	/**
	 * Plain-text body.
	 *
	 * @param array $found From collect().
	 * @param bool  $ended Reports from visitors ended since the last digest.
	 * @return string
	 */
	public static function body( array $found, $ended = false ) {
		$lines = array();
		if ( $ended ) {
			$lines[] = __( 'Reports from visitors reached their time limit and are off again. Only logged-in administrators\' browsers report now. They can be turned on again in Tools > Sekisho.', 'sekisho' );
			$lines[] = '';
		}
		$groups = array(
			'new'     => __( 'Sources seen for the first time:', 'sekisho' ),
			'blocked' => __( 'Blocked for visitors, with no decision yet:', 'sekisho' ),
		);
		foreach ( $groups as $key => $heading ) {
			if ( ! $found[ $key ] ) {
				continue;
			}
			$lines[] = $heading;
			// Anyone can send reports, so the email lists only so many of them.
			foreach ( array_slice( $found[ $key ], 0, self::MAX_LINES ) as $item ) {
				$lines[] = self::line( $item );
			}
			$more = count( $found[ $key ] ) - self::MAX_LINES;
			if ( $more > 0 ) {
				/* translators: %d: number of sources. */
				$lines[] = sprintf( _n( '… and %d more.', '… and %d more.', $more, 'sekisho' ), $more );
			}
			$lines[] = '';
		}
		if ( $found['new'] || $found['blocked'] ) {
			$lines[] = __( 'Reports are sent by visitors\' browsers and can be forged: decide on the source and its label, not on the count.', 'sekisho' );
		}
		$lines[] = __( 'Review them in Tools > Sekisho:', 'sekisho' ) . ' ' . admin_url( 'tools.php?page=sekisho&tab=reports' );
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * One line of the digest.
	 *
	 * @param array $item Source.
	 * @return string
	 */
	private static function line( array $item ) {
		$label = '';
		if ( $item['catalog'] ) {
			$label = ' [' . $item['catalog'][0]['label'] . ']';
		} elseif ( $item['attribution'] ) {
			$label = ' [' . $item['attribution'][0]['name'] . ']';
		} elseif ( $item['unknown'] ) {
			$label = ' [' . __( 'unknown', 'sekisho' ) . ']';
		}
		/* translators: 1: directive, 2: source, 3: label, 4: count, 5: page path. */
		return sprintf( __( '- %1$s %2$s%3$s: %4$d reports, latest on %5$s', 'sekisho' ), $item['directive'], $item['source'], $label, $item['hits'], $item['last_page'] );
	}
}
