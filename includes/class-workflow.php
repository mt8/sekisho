<?php
/**
 * Slots, revisions, promote / roll back, and header compilation (§3, §6.2, §9).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Policy\Policy_Serializer;
use MT8\Sekisho\Policy\Policy_Validator;
use MT8\Sekisho\Reports\Report_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Workflow.
 */
class Workflow {

	const OPTION_STATE     = 'sekisho_state';
	const OPTION_REVISIONS = 'sekisho_revisions';
	const OPTION_HEADERS   = 'sekisho_headers';

	/**
	 * Revisions kept (revisions in a slot are always kept).
	 */
	const KEEP = 20;

	const SLOT_ENFORCED  = 'enforced';
	const SLOT_CANDIDATE = 'candidate';

	const STAGE_OFF     = 'off';
	const STAGE_OBSERVE = 'observe';
	const STAGE_ENFORCE = 'enforce';
	const STAGE_TRIAL   = 'trial';

	const AUDIENCE_ADMINS   = 'admins';
	const AUDIENCE_EVERYONE = 'everyone';

	const RESUME_HOOK = 'sekisho_resume_reports';

	/**
	 * How long reports from visitors can stay on, in hours. They switch off by themselves:
	 * the time they are open to forged reports has an end nobody has to remember.
	 */
	const VISITOR_HOURS         = array( 24, 72, 168 );
	const DEFAULT_VISITOR_HOURS = 24;

	/**
	 * How long reporting stays off after a flood of reports.
	 */
	const FLOOD_PAUSE = HOUR_IN_SECONDS;

	const DEFAULT_STATE = array(
		'enforced'       => 0,
		'candidate'      => 0,
		'mode'           => 'plugin',
		'audience'       => self::AUDIENCE_ADMINS,
		'key'            => '',
		'flood_until'    => 0,
		'visitors_until' => 0,
		'visitors_ended' => 0,
		'paused'         => false,
		'observe_start'  => 0,
		'enforce_start'  => 0,
		'next_rev'       => 1,
		'last_digest'    => 0,
	);

	/**
	 * State with defaults.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPTION_STATE, array() );
		return array_merge( self::DEFAULT_STATE, is_array( $state ) ? $state : array() );
	}

	/**
	 * Saves state.
	 *
	 * @param array $state State.
	 * @return void
	 */
	public static function save_state( array $state ) {
		update_option( self::OPTION_STATE, array_merge( self::DEFAULT_STATE, $state ), false );
	}

	/**
	 * All stored revisions, newest last, keyed by id.
	 *
	 * @return array<int, array>
	 */
	public static function revisions() {
		$revisions = get_option( self::OPTION_REVISIONS, array() );
		if ( ! is_array( $revisions ) ) {
			return array();
		}
		ksort( $revisions );
		return $revisions;
	}

	/**
	 * One revision.
	 *
	 * @param int $id Revision id.
	 * @return array|null
	 */
	public static function revision( $id ) {
		$revisions = self::revisions();
		return isset( $revisions[ (int) $id ] ) ? $revisions[ (int) $id ] : null;
	}

	/**
	 * Policy of a revision.
	 *
	 * @param int $id Revision id.
	 * @return Policy|null
	 */
	public static function revision_policy( $id ) {
		$revision = self::revision( $id );
		return $revision ? Policy::from_array( $revision['policy'] ) : null;
	}

	/**
	 * Revision id in a slot (0 when empty).
	 *
	 * @param string $slot enforced|candidate.
	 * @return int
	 */
	public static function slot( $slot ) {
		$state = self::state();
		return self::SLOT_ENFORCED === $slot ? (int) $state['enforced'] : (int) $state['candidate'];
	}

	/**
	 * Policy in a slot.
	 *
	 * @param string $slot enforced|candidate.
	 * @return Policy|null
	 */
	public static function slot_policy( $slot ) {
		$id = self::slot( $slot );
		return $id ? self::revision_policy( $id ) : null;
	}

	/**
	 * Revision ids in a slot.
	 *
	 * @return int[]
	 */
	public static function slot_revisions() {
		return array_values( array_filter( array( self::slot( self::SLOT_ENFORCED ), self::slot( self::SLOT_CANDIDATE ) ) ) );
	}

	/**
	 * Stage, derived from the slots.
	 *
	 * @param array|null $state State (current when null).
	 * @return string
	 */
	public static function stage( $state = null ) {
		$state     = null === $state ? self::state() : $state;
		$enforced  = ! empty( $state['enforced'] );
		$candidate = ! empty( $state['candidate'] );
		if ( $enforced && $candidate ) {
			return self::STAGE_TRIAL;
		}
		if ( $enforced ) {
			return self::STAGE_ENFORCE;
		}
		if ( $candidate ) {
			return self::STAGE_OBSERVE;
		}
		return self::STAGE_OFF;
	}

	/**
	 * Whose browsers report: logged-in administrators only (the default), or every visitor.
	 *
	 * With administrators only, the report address carries a key that only their pages show,
	 * the candidate (Report-Only) policy goes to them alone, and visitors receive the enforced
	 * policy without the reporting directives. Nobody else can send reports then. With every
	 * visitor, reports are unauthenticated, as the browsers' reporting is.
	 *
	 * @param array|null $state State (current when null).
	 * @return string admins|everyone
	 */
	public static function audience( $state = null ) {
		$state = null === $state ? self::state() : $state;
		return self::AUDIENCE_EVERYONE === $state['audience'] ? self::AUDIENCE_EVERYONE : self::AUDIENCE_ADMINS;
	}

	/**
	 * Sets whose browsers report. Administrators only is refused in Server mode: the web
	 * server sends one header to everyone, so it cannot carry the key.
	 *
	 * @param string $audience admins|everyone.
	 * @param int    $hours    For everyone: hours until it switches off by itself (24, 72 or 168).
	 * @return true|\WP_Error
	 */
	public static function set_audience( $audience, $hours = self::DEFAULT_VISITOR_HOURS ) {
		$state    = self::state();
		$audience = self::AUDIENCE_EVERYONE === $audience ? self::AUDIENCE_EVERYONE : self::AUDIENCE_ADMINS;
		if ( self::AUDIENCE_ADMINS === $audience ) {
			if ( 'server' === $state['mode'] ) {
				return new \WP_Error( 'sekisho_server_mode', __( 'In Server mode the web server sends one header to everyone, so reports cannot be limited to administrators. Switch to Plugin mode first.', 'sekisho' ) );
			}
		}
		$hours                   = in_array( (int) $hours, self::VISITOR_HOURS, true ) ? (int) $hours : self::DEFAULT_VISITOR_HOURS;
		$state['audience']       = $audience;
		$state['visitors_ended'] = 0;
		// Server mode has no end: Sekisho cannot take the report address out of the web server's header.
		$state['visitors_until'] = self::AUDIENCE_EVERYONE === $audience && 'server' !== $state['mode'] ? time() + $hours * HOUR_IN_SECONDS : 0;
		self::save_state( $state );
		self::compile();
		return true;
	}

	/**
	 * Switches reports from visitors off when their time is over. Called where it matters
	 * (a front-end response, a report, an admin screen, the daily job) and decided there by
	 * the clock, so it does not depend on WP-Cron running.
	 *
	 * @return bool Whether they were switched off now.
	 */
	public static function maybe_end_visitor_reports() {
		$state = self::state();
		if ( self::AUDIENCE_EVERYONE !== $state['audience'] || ! (int) $state['visitors_until'] || (int) $state['visitors_until'] > time() || 'server' === $state['mode'] ) {
			return false;
		}
		$state['audience']       = self::AUDIENCE_ADMINS;
		$state['visitors_ended'] = (int) $state['visitors_until'];
		$state['visitors_until'] = 0;
		self::save_state( $state );
		self::compile();
		return true;
	}

	/**
	 * Replaces the key in the report address (after it was shown to someone, for example in a
	 * screenshot of the response headers). Reports that carry the old key are dropped.
	 *
	 * @return void
	 */
	public static function new_key() {
		$state        = self::state();
		$state['key'] = wp_generate_password( 20, false );
		self::save_state( $state );
		self::compile();
	}

	/**
	 * Whether reporting is off: paused by the user, or for a while after a flood of reports.
	 *
	 * @param array|null $state State (current when null).
	 * @return bool
	 */
	public static function reporting_paused( $state = null ) {
		$state = null === $state ? self::state() : $state;
		return ! empty( $state['paused'] ) || (int) $state['flood_until'] > time();
	}

	/**
	 * Leaves the reporting directives out of the headers for a while, because reports arrive
	 * faster than the site should have to answer. Pages already in a cache keep reporting.
	 *
	 * @return void
	 */
	public static function flood_pause() {
		$state = self::state();
		if ( (int) $state['flood_until'] > time() ) {
			return;
		}
		$state['flood_until'] = time() + self::FLOOD_PAUSE;
		self::save_state( $state );
		self::compile();
		if ( ! wp_next_scheduled( self::RESUME_HOOK ) ) {
			wp_schedule_single_event( $state['flood_until'] + 1, self::RESUME_HOOK );
		}
	}

	/**
	 * Turns reporting on again when the pause after a flood is over.
	 *
	 * @return void
	 */
	public static function maybe_resume() {
		$state = self::state();
		if ( (int) $state['flood_until'] && (int) $state['flood_until'] <= time() ) {
			$state['flood_until'] = 0;
			self::save_state( $state );
			self::compile();
		}
	}

	/**
	 * Labels of the stages.
	 *
	 * @return array
	 */
	public static function stage_labels() {
		return array(
			self::STAGE_OFF     => __( 'Off', 'sekisho' ),
			self::STAGE_OBSERVE => __( 'Observe', 'sekisho' ),
			self::STAGE_ENFORCE => __( 'Enforce', 'sekisho' ),
			self::STAGE_TRIAL   => __( 'Enforce + trial', 'sekisho' ),
		);
	}

	/**
	 * The policy the editor works on: the candidate, else the enforced one, else the newest revision.
	 *
	 * @return array{policy: Policy, rev: int}
	 */
	public static function working_policy() {
		foreach ( array( self::SLOT_CANDIDATE, self::SLOT_ENFORCED ) as $slot ) {
			$id = self::slot( $slot );
			if ( $id && self::revision( $id ) ) {
				return array(
					'policy' => self::revision_policy( $id ),
					'rev'    => $id,
				);
			}
		}
		$revisions = self::revisions();
		if ( $revisions ) {
			$last = end( $revisions );
			return array(
				'policy' => Policy::from_array( $last['policy'] ),
				'rev'    => (int) $last['id'],
			);
		}
		return array(
			'policy' => Policy::starter(),
			'rev'    => 0,
		);
	}

	/**
	 * Validation context for this site.
	 *
	 * @return array
	 */
	public static function validation_context() {
		$settings   = Settings::all();
		$serializer = new Policy_Serializer();
		$extra      = strlen( $serializer->with_reporting( '', self::report_url( 9999999, 'r', 'u' ), 'sekisho-r' ) );
		$reported   = array();
		if ( isset( $GLOBALS['wpdb'] ) ) {
			$reported = Report_Store::directives_for_revs( self::slot_revisions() );
		}
		return array(
			'https'               => self::is_https(),
			'reported_directives' => $reported,
			'extra_length'        => $extra,
			'samples'             => (bool) $settings['samples'],
			'require_notes'       => true,
		);
	}

	/**
	 * Validates a policy for this site.
	 *
	 * @param Policy $policy Policy.
	 * @return array{errors: array, warnings: array}
	 */
	public static function validate( Policy $policy ) {
		$validator = new Policy_Validator();
		return $validator->validate( $policy, self::validation_context() );
	}

	/**
	 * Creates a revision (the policy must be valid). Older revisions beyond KEEP are removed,
	 * except the ones in a slot.
	 *
	 * @param Policy $policy   Policy.
	 * @param string $note     Note.
	 * @param string $kind     start|edit|allow|import|rollback.
	 * @param int    $from     Revision it was made from.
	 * @param array  $warnings Warnings.
	 * @return int Revision id.
	 */
	public static function create_revision( Policy $policy, $note, $kind, $from = 0, array $warnings = array() ) {
		$state = self::state();
		$id    = max( 1, (int) $state['next_rev'] );
		$user  = get_current_user_id();
		$now   = time();
		$policy->fill_missing( $note, $user, $now );

		$revisions        = self::revisions();
		$revisions[ $id ] = array(
			'id'       => $id,
			'time'     => $now,
			'user'     => $user,
			'note'     => (string) $note,
			'kind'     => (string) $kind,
			'parent'   => (int) $from,
			'policy'   => $policy->to_array(),
			'warnings' => $warnings,
		);

		$state['next_rev'] = $id + 1;
		$keep              = array_filter( array( (int) $state['enforced'], (int) $state['candidate'], $id ) );
		$total             = count( $revisions );
		while ( $total > self::KEEP ) {
			$removed = false;
			foreach ( array_keys( $revisions ) as $old ) {
				if ( ! in_array( (int) $old, $keep, true ) ) {
					unset( $revisions[ $old ] );
					--$total;
					$removed = true;
					break;
				}
			}
			if ( ! $removed ) {
				break;
			}
		}

		update_option( self::OPTION_REVISIONS, $revisions, false );
		self::save_state( $state );
		return $id;
	}

	/**
	 * Puts revisions into the slots and recompiles the headers.
	 *
	 * @param int|null $enforced  Revision id, 0 to empty, null to keep.
	 * @param int|null $candidate Revision id, 0 to empty, null to keep.
	 * @return void
	 */
	public static function set_slots( $enforced, $candidate ) {
		$state  = self::state();
		$before = self::stage( $state );
		if ( null !== $enforced ) {
			$state['enforced'] = (int) $enforced;
		}
		if ( null !== $candidate ) {
			$state['candidate'] = (int) $candidate;
		}
		$after = self::stage( $state );
		if ( self::STAGE_OFF === $before && self::STAGE_OFF !== $after ) {
			$state['observe_start'] = time();
		}
		if ( in_array( $after, array( self::STAGE_ENFORCE, self::STAGE_TRIAL ), true ) && ! in_array( $before, array( self::STAGE_ENFORCE, self::STAGE_TRIAL ), true ) ) {
			$state['enforce_start'] = time();
		}
		if ( self::STAGE_OFF === $after ) {
			$state['observe_start']  = 0;
			$state['enforce_start']  = 0;
			$state['flood_until']    = 0;
			$state['visitors_until'] = 0;
			$state['visitors_ended'] = 0;
			$state['key']            = '';
			// The next policy starts with reports from administrators only again.
			if ( 'server' !== $state['mode'] ) {
				$state['audience'] = self::AUDIENCE_ADMINS;
			}
		}
		self::save_state( $state );
		self::compile();

		/**
		 * Fires after the slots changed (for cache purging and logging).
		 *
		 * @param array $state New state.
		 */
		do_action( 'sekisho_slots_changed', self::state() );
	}

	/**
	 * Start observing: a policy (the starter policy by default) goes into the candidate slot.
	 *
	 * @param Policy|null $policy Policy, or null for the starter policy.
	 * @param string      $note   Note.
	 * @param string      $kind   Revision kind.
	 * @return int|\WP_Error Revision id.
	 */
	public static function start_observing( $policy = null, $note = '', $kind = 'start' ) {
		if ( self::STAGE_OFF !== self::stage() ) {
			return new \WP_Error( 'sekisho_not_off', __( 'A policy is already in use. Stop sending first, or edit the current policy.', 'sekisho' ) );
		}
		if ( null === $policy ) {
			$policy = Policy::starter();
			$note   = '' === $note ? __( 'Starter policy', 'sekisho' ) : $note;
		}
		$result = self::validate( $policy );
		if ( $result['errors'] ) {
			return self::errors_to_wp_error( $result['errors'] );
		}
		$id = self::create_revision( $policy, $note, $kind, 0, $result['warnings'] );
		self::set_slots( 0, $id );
		return $id;
	}

	/**
	 * Observe a revision that already exists (Off → Observe with an earlier policy).
	 *
	 * @param int $id Revision id.
	 * @return true|\WP_Error
	 */
	public static function observe_revision( $id ) {
		if ( ! self::revision( $id ) ) {
			return new \WP_Error( 'sekisho_no_revision', __( 'No such revision.', 'sekisho' ) );
		}
		self::set_slots( 0, (int) $id );
		return true;
	}

	/**
	 * Enforce: the candidate moves to the enforced slot (also "promote" after a trial).
	 *
	 * @return true|\WP_Error
	 */
	public static function enforce() {
		$candidate = self::slot( self::SLOT_CANDIDATE );
		if ( ! $candidate ) {
			return new \WP_Error( 'sekisho_no_candidate', __( 'There is no candidate policy to enforce.', 'sekisho' ) );
		}
		self::set_slots( $candidate, 0 );
		return true;
	}

	/**
	 * Discards the candidate (ends a trial without applying it).
	 *
	 * @return true|\WP_Error
	 */
	public static function discard() {
		if ( ! self::slot( self::SLOT_CANDIDATE ) ) {
			return new \WP_Error( 'sekisho_no_candidate', __( 'There is no candidate policy.', 'sekisho' ) );
		}
		self::set_slots( null, 0 );
		return true;
	}

	/**
	 * Back to Observe: nothing is blocked any more. The enforced policy becomes the candidate
	 * (a trial candidate, if there is one, stays the candidate).
	 *
	 * @return true|\WP_Error
	 */
	public static function back_to_observe() {
		$enforced  = self::slot( self::SLOT_ENFORCED );
		$candidate = self::slot( self::SLOT_CANDIDATE );
		if ( ! $enforced ) {
			return new \WP_Error( 'sekisho_not_enforcing', __( 'No policy is enforced.', 'sekisho' ) );
		}
		self::set_slots( 0, $candidate ? $candidate : $enforced );
		return true;
	}

	/**
	 * Stop sending: empties both slots. Revisions stay.
	 *
	 * @return void
	 */
	public static function off() {
		self::set_slots( 0, 0 );
	}

	/**
	 * Puts an earlier revision back into a slot.
	 *
	 * @param int    $id   Revision id.
	 * @param string $slot enforced|candidate.
	 * @return true|\WP_Error
	 */
	public static function rollback( $id, $slot ) {
		if ( ! self::revision( $id ) ) {
			return new \WP_Error( 'sekisho_no_revision', __( 'No such revision.', 'sekisho' ) );
		}
		if ( self::SLOT_ENFORCED === $slot ) {
			self::set_slots( (int) $id, null );
		} elseif ( self::SLOT_CANDIDATE === $slot ) {
			self::set_slots( null, (int) $id );
		} else {
			return new \WP_Error( 'sekisho_bad_slot', __( 'Unknown slot.', 'sekisho' ) );
		}
		return true;
	}

	/**
	 * Saves an edited policy as a new revision and puts it where it belongs (§9):
	 * Off → stored only; Observe → candidate; Enforce → enforced when it only loosens,
	 * candidate (a trial) when it tightens; Enforce + trial → candidate.
	 *
	 * @param Policy $policy Edited policy.
	 * @param string $note   Note.
	 * @param string $target auto|candidate|enforced.
	 * @param string $kind   Revision kind.
	 * @return array{rev: int, slot: string, change: string}|\WP_Error
	 */
	public static function save_policy( Policy $policy, $note, $target = 'auto', $kind = 'edit' ) {
		$result = self::validate( $policy );
		if ( $result['errors'] ) {
			return self::errors_to_wp_error( $result['errors'] );
		}
		$stage    = self::stage();
		$enforced = self::slot_policy( self::SLOT_ENFORCED );
		$base     = self::working_policy();
		$change   = $enforced ? self::classify_change( $enforced, $policy ) : 'n/a';

		if ( 'enforced' === $target && ( ! $enforced || 'tighten' === $change ) ) {
			return new \WP_Error( 'sekisho_tightening', __( 'This change removes or restricts sources. It has to be tried in the candidate slot first.', 'sekisho' ) );
		}

		$id   = self::create_revision( $policy, $note, $kind, (int) $base['rev'], $result['warnings'] );
		$slot = '';
		if ( 'candidate' === $target ) {
			$slot = self::SLOT_CANDIDATE;
		} elseif ( 'enforced' === $target ) {
			$slot = self::SLOT_ENFORCED;
		} elseif ( self::STAGE_OBSERVE === $stage || self::STAGE_TRIAL === $stage ) {
			$slot = self::SLOT_CANDIDATE;
		} elseif ( self::STAGE_ENFORCE === $stage ) {
			$slot = 'tighten' === $change ? self::SLOT_CANDIDATE : self::SLOT_ENFORCED;
		}

		if ( self::SLOT_CANDIDATE === $slot ) {
			self::set_slots( null, $id );
		} elseif ( self::SLOT_ENFORCED === $slot ) {
			self::set_slots( $id, null );
		}

		return array(
			'rev'    => $id,
			'slot'   => $slot,
			'change' => $change,
		);
	}

	/**
	 * Allows sources: adds them to every filled slot as new revisions. Adding a source only
	 * loosens a policy, so it applies to the enforced slot at once (§9).
	 *
	 * A directive the policy does not set falls back to `default-src`; it is added with the
	 * sources of `default-src` plus the new ones, so nothing that was allowed gets blocked.
	 *
	 * @param array  $sources Directive => list of sources.
	 * @param string $note    Note.
	 * @return array{revs: int[]}|\WP_Error
	 */
	public static function allow( array $sources, $note ) {
		if ( self::STAGE_OFF === self::stage() ) {
			return new \WP_Error( 'sekisho_off', __( 'No policy is in use. Start observing first.', 'sekisho' ) );
		}
		$updates = array();
		foreach ( array( self::SLOT_ENFORCED, self::SLOT_CANDIDATE ) as $slot ) {
			$id = self::slot( $slot );
			if ( ! $id ) {
				continue;
			}
			$policy = self::revision_policy( $id );
			$added  = self::add_sources( $policy, $sources, $note );
			if ( ! $added ) {
				continue;
			}
			$result = self::validate( $policy );
			if ( $result['errors'] ) {
				return self::errors_to_wp_error( $result['errors'] );
			}
			$updates[ $slot ] = array( $policy, $id, $result['warnings'] );
		}

		$revs = array();
		$new  = array(
			self::SLOT_ENFORCED  => null,
			self::SLOT_CANDIDATE => null,
		);
		foreach ( $updates as $slot => $update ) {
			$new[ $slot ] = self::create_revision( $update[0], $note, 'allow', $update[1], $update[2] );
			$revs[]       = $new[ $slot ];
		}
		if ( $revs ) {
			self::set_slots( $new[ self::SLOT_ENFORCED ], $new[ self::SLOT_CANDIDATE ] );
		}
		return array( 'revs' => $revs );
	}

	/**
	 * Adds sources to a policy (see allow()).
	 *
	 * @param Policy $policy  Policy (changed).
	 * @param array  $sources Directive => sources.
	 * @param string $note    Note.
	 * @return bool Whether anything was added.
	 */
	public static function add_sources( Policy $policy, array $sources, $note ) {
		$user  = get_current_user_id();
		$now   = time();
		$added = false;
		foreach ( $sources as $directive => $list ) {
			$directive = Policy::fold( $directive );
			if ( ! $policy->has( $directive ) ) {
				if ( ! in_array( $directive, Policy::FETCH_DIRECTIVES, true ) || ! $policy->has( 'default-src' ) ) {
					continue; // Not restricted: nothing to allow.
				}
				foreach ( $policy->sources( 'default-src' ) as $inherited ) {
					$policy->add_source( $directive, $inherited['value'], $inherited['note'], $inherited['user'], $inherited['time'] );
				}
			}
			foreach ( (array) $list as $value ) {
				if ( $policy->has_source( $directive, "'none'" ) ) {
					$policy->remove_source( $directive, "'none'" );
				}
				if ( $policy->add_source( $directive, (string) $value, $note, $user, $now ) ) {
					$added = true;
				}
			}
		}
		return $added;
	}

	/**
	 * Whether a change only loosens a policy (§9).
	 *
	 * Adding a source, or removing `'none'` while adding sources, loosens. Removing a source,
	 * adding a directive (including `upgrade-insecure-requests`) tightens. Removing a fetch
	 * directive loosens only when `default-src` allows at least as much.
	 *
	 * @param Policy $from Current policy.
	 * @param Policy $to   New policy.
	 * @return string same|loosen|tighten
	 */
	public static function classify_change( Policy $from, Policy $to ) {
		$a       = self::lower_values( $from );
		$b       = self::lower_values( $to );
		$loosen  = false;
		$tighten = false;

		foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $directive ) {
			$old = isset( $a[ $directive ] ) ? $a[ $directive ] : null;
			$new = isset( $b[ $directive ] ) ? $b[ $directive ] : null;

			if ( null === $old ) {
				if ( in_array( $directive, Policy::FETCH_DIRECTIVES, true ) && 'default-src' !== $directive && isset( $a['default-src'] ) && ! array_diff( $a['default-src'], $new ) ) {
					// It used to fall back to default-src and allows at least as much.
					if ( array_diff( $new, $a['default-src'] ) ) {
						$loosen = true;
					}
					continue;
				}
				$tighten = true;
				continue;
			}

			if ( null === $new ) {
				if ( in_array( $directive, Policy::FETCH_DIRECTIVES, true ) && 'default-src' !== $directive ) {
					$fallback = isset( $b['default-src'] ) ? $b['default-src'] : null;
					if ( null !== $fallback && array_diff( $old, $fallback ) ) {
						$tighten = true;
					} else {
						$loosen = true;
					}
				} else {
					$loosen = true;
				}
				continue;
			}

			$removed = array_diff( $old, $new );
			$added   = array_diff( $new, $old );
			if ( $removed && ( array( "'none'" ) !== array_values( $removed ) || ! $added ) ) {
				$tighten = true;
			}
			if ( $added ) {
				$loosen = true;
			}
		}

		if ( $tighten ) {
			return 'tighten';
		}
		return $loosen ? 'loosen' : 'same';
	}

	/**
	 * Diff between two policies.
	 *
	 * @param Policy $a Older.
	 * @param Policy $b Newer.
	 * @return array Directive => {status: added|removed|changed, added: string[], removed: string[]}.
	 */
	public static function diff( Policy $a, Policy $b ) {
		$va  = $a->values();
		$vb  = $b->values();
		$out = array();
		foreach ( array_unique( array_merge( array_keys( $va ), array_keys( $vb ) ) ) as $directive ) {
			$old = isset( $va[ $directive ] ) ? $va[ $directive ] : null;
			$new = isset( $vb[ $directive ] ) ? $vb[ $directive ] : null;
			if ( null === $old ) {
				$out[ $directive ] = array(
					'status'  => 'added',
					'added'   => $new,
					'removed' => array(),
				);
			} elseif ( null === $new ) {
				$out[ $directive ] = array(
					'status'  => 'removed',
					'added'   => array(),
					'removed' => $old,
				);
			} else {
				$added   = array_values( array_diff( $new, $old ) );
				$removed = array_values( array_diff( $old, $new ) );
				if ( $added || $removed ) {
					$out[ $directive ] = array(
						'status'  => 'changed',
						'added'   => $added,
						'removed' => $removed,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Pauses or resumes report collection.
	 *
	 * @param bool $paused Paused.
	 * @return void
	 */
	public static function set_paused( $paused ) {
		$state           = self::state();
		$state['paused'] = (bool) $paused;
		if ( ! $paused ) {
			$state['flood_until'] = 0;
		}
		self::save_state( $state );
		self::compile();
	}

	/**
	 * Sets the delivery mode.
	 *
	 * @param string $mode plugin|server.
	 * @return true|\WP_Error
	 */
	public static function set_mode( $mode ) {
		$state = self::state();
		$mode  = 'server' === $mode ? 'server' : 'plugin';
		if ( 'server' === $mode && self::AUDIENCE_ADMINS === self::audience( $state ) && self::STAGE_OFF !== self::stage( $state ) ) {
			return new \WP_Error( 'sekisho_admins_only', __( 'Reports are collected from administrators only, and a web server sends one header to everyone, so it cannot carry their key. Turn on reports from visitors first, or keep Plugin mode and export the policy without reporting.', 'sekisho' ) );
		}
		$was           = $state['mode'];
		$state['mode'] = $mode;
		if ( 'server' === $mode ) {
			$state['audience']       = self::AUDIENCE_EVERYONE;
			$state['visitors_until'] = 0;
		} elseif ( 'server' === $was && self::AUDIENCE_EVERYONE === $state['audience'] ) {
			// Back in Plugin mode the time limit applies again.
			$state['visitors_until'] = time() + self::DEFAULT_VISITOR_HOURS * HOUR_IN_SECONDS;
		}
		self::save_state( $state );
		self::compile();
		return true;
	}

	/**
	 * Whether the home URL uses HTTPS.
	 *
	 * @return bool
	 */
	public static function is_https() {
		return 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
	}

	/**
	 * Report URL for a revision, slot and context.
	 *
	 * @param int    $rev  Revision id.
	 * @param string $slot e|r.
	 * @param string $ctx  a|u.
	 * @param string $key  Key the endpoint asks for while only administrators receive the policy.
	 * @return string
	 */
	public static function report_url( $rev, $slot, $ctx, $key = '' ) {
		return home_url( '/' ) . '?sekisho-report=1&rev=' . (int) $rev . '&slot=' . ( 'e' === $slot ? 'e' : 'r' ) . '&ctx=' . ( 'a' === $ctx ? 'a' : 'u' ) . ( '' !== $key ? '&key=' . rawurlencode( $key ) : '' );
	}

	/**
	 * Hosts that count as this site for reports: the home URL host and the settings.
	 *
	 * @return string[]
	 */
	public static function site_hosts() {
		$hosts = array();
		$home  = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( is_string( $home ) && '' !== $home ) {
			$hosts[] = strtolower( $home );
		}
		foreach ( (array) Settings::get( 'hosts' ) as $host ) {
			$hosts[] = strtolower( (string) $host );
		}
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Header lines for a request.
	 *
	 * @param string $ctx           u (visitor), a (logged-in user) or p (administrator preview).
	 * @param bool   $apply_filters Apply the `sekisho_policy` filter.
	 * @param array  $state         State (current when empty).
	 * @return array<string, string> Header name => value.
	 */
	public static function build_lines( $ctx, $apply_filters = false, array $state = array() ) {
		$state = $state ? $state : self::state();
		if ( 'server' === $state['mode'] ) {
			return array();
		}
		$admins = self::AUDIENCE_ADMINS === self::audience( $state );
		// Reports from administrators only: everyone else receives the enforced policy without
		// the reporting directives, and no Report-Only policy (it would do nothing for them).
		$silent     = $admins && 'u' === $ctx;
		$key        = $admins ? (string) $state['key'] : '';
		$settings   = Settings::all();
		$serializer = new Policy_Serializer();
		$reporting  = ! $silent && ! self::reporting_paused( $state );
		$https      = self::is_https();
		$preview    = 'p' === $ctx;
		$url_ctx    = 'u' === $ctx ? 'u' : 'a';

		$csp       = array();
		$report    = array();
		$endpoints = array();
		$slots     = array(
			'e' => (int) $state['enforced'],
			'r' => (int) $state['candidate'],
		);
		foreach ( $slots as $slot => $id ) {
			if ( ! $id || ( $silent && 'r' === $slot ) ) {
				continue;
			}
			$policy = self::revision_policy( $id );
			if ( ! $policy ) {
				continue;
			}
			if ( $apply_filters ) {
				/**
				 * Filters the policy sent on this request, per slot.
				 *
				 * @param Policy $policy Policy.
				 * @param string $slot   enforced|candidate.
				 * @param string $ctx    u, a or p.
				 */
				$filtered = apply_filters( 'sekisho_policy', $policy, 'e' === $slot ? self::SLOT_ENFORCED : self::SLOT_CANDIDATE, $ctx );
				if ( ! $filtered instanceof Policy || array() === $filtered->directives() ) {
					continue;
				}
				$policy = $filtered;
			}
			$value = $serializer->serialize( $policy, $reporting && ! empty( $settings['samples'] ) );
			if ( $reporting ) {
				$url   = self::report_url( $id, $slot, $url_ctx, $key );
				$value = $serializer->with_reporting( $value, $url, $https ? 'sekisho-' . $slot : null );
				if ( $https ) {
					$endpoints[] = 'sekisho-' . $slot . '="' . $url . '"';
				}
			}
			if ( 'e' === $slot || $preview ) {
				$csp[] = $value;
			} else {
				$report[] = $value;
			}
		}

		$lines = array();
		if ( $endpoints ) {
			$lines['Reporting-Endpoints'] = implode( ', ', $endpoints );
		}
		if ( $csp ) {
			$lines['Content-Security-Policy'] = implode( ', ', $csp );
		}
		if ( $report ) {
			$lines['Content-Security-Policy-Report-Only'] = implode( ', ', $report );
		}
		return $lines;
	}

	/**
	 * Compiles the header lines and the data the report endpoint needs into one autoloaded
	 * option (§6.2). The front end only reads that option.
	 *
	 * @return array Compiled data.
	 */
	public static function compile() {
		$state = self::state();
		if ( self::AUDIENCE_ADMINS === self::audience( $state ) && '' === (string) $state['key'] ) {
			$state['key'] = wp_generate_password( 20, false );
			self::save_state( $state );
		}
		$settings = Settings::all();
		$lines    = array(
			'u' => self::build_lines( 'u', false, $state ),
			'a' => self::build_lines( 'a', false, $state ),
		);
		if ( ! empty( $settings['preview'] ) && ! empty( $state['candidate'] ) ) {
			$lines['p'] = self::build_lines( 'p', false, $state );
		}
		$data = array(
			'v'       => 1,
			'mode'    => $state['mode'],
			'paused'  => (bool) $state['paused'],
			'flood'   => (int) $state['flood_until'],
			'admins'  => self::AUDIENCE_ADMINS === self::audience( $state ),
			'until'   => (int) $state['visitors_until'],
			'key'     => (string) $state['key'],
			'revs'    => array_map( 'intval', array_keys( self::revisions() ) ),
			'hosts'   => self::site_hosts(),
			'samples' => (bool) $settings['samples'],
			'lines'   => $lines,
		);
		update_option( self::OPTION_HEADERS, $data, true );
		return $data;
	}

	/**
	 * Compiled data (empty array when nothing is compiled).
	 *
	 * @return array
	 */
	public static function compiled() {
		$data = get_option( self::OPTION_HEADERS, array() );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Directive => lowercase sources.
	 *
	 * @param Policy $policy Policy.
	 * @return array
	 */
	private static function lower_values( Policy $policy ) {
		$out = array();
		foreach ( $policy->values() as $directive => $sources ) {
			$out[ $directive ] = array_map( 'strtolower', $sources );
		}
		return $out;
	}

	/**
	 * Turns validation errors into a WP_Error.
	 *
	 * @param array $errors Errors.
	 * @return \WP_Error
	 */
	public static function errors_to_wp_error( array $errors ) {
		$error = new \WP_Error();
		foreach ( $errors as $issue ) {
			$error->add( 'sekisho_invalid_policy', $issue['message'], $issue );
		}
		return $error;
	}
}
