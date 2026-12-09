<?php
/**
 * WP-CLI: `wp sekisho status|reports|policy|allow|ignore|fix|observe|enforce|rollback|off|export|import|check|prune`.
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

use MT8\Sekisho\Policy\Policy_Parser;
use MT8\Sekisho\Reports\Pruner;
use MT8\Sekisho\Review\Reviewer;

defined( 'ABSPATH' ) || exit;

/**
 * Monitors, records and operates the Content Security Policy of this site.
 */
class Cli {

	/**
	 * Shows the stage, the slots and readiness.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		$data = Rest_Controller::status_data();
		if ( 'json' === \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$labels = Workflow::stage_labels();
		$items  = array(
			array(
				'key'   => 'stage',
				'value' => $labels[ $data['stage'] ],
			),
			array(
				'key'   => 'enforced',
				'value' => $data['enforced'] ? $data['enforced'] : '-',
			),
			array(
				'key'   => 'candidate',
				'value' => $data['candidate'] ? $data['candidate'] : '-',
			),
			array(
				'key'   => 'mode',
				'value' => $data['mode'],
			),
			array(
				'key'   => 'audience',
				'value' => $data['audience'] . ( $data['until'] ? ' until ' . gmdate( 'Y-m-d H:i', $data['until'] ) . ' UTC' : '' ),
			),
			array(
				'key'   => 'paused',
				'value' => $data['paused'] ? 'yes' : ( $data['flood'] ? 'until ' . gmdate( 'Y-m-d H:i', $data['flood'] ) . ' UTC (too many reports)' : 'no' ),
			),
			array(
				'key'   => 'rows',
				'value' => $data['rows'] . ' / ' . $data['row_limit'] . ( $data['full'] ? ' (full)' : '' ),
			),
		);
		if ( $data['readiness'] ) {
			foreach ( $data['readiness'] as $key => $value ) {
				$items[] = array(
					'key'   => $key,
					'value' => is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : $value,
				);
			}
		}
		\WP_CLI\Utils\format_items( 'table', $items, array( 'key', 'value' ) );
	}

	/**
	 * Lists the sources reported against the policies in use.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Include noise and ignored sources.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function reports( $args, $assoc_args ) {
		$reviewer = new Reviewer();
		$result   = $reviewer->sources( array( 'noise' => (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false ) ) );
		$format   = \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $result['items'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$rows = array();
		foreach ( $result['items'] as $item ) {
			$labels = array_merge( wp_list_pluck( $item['catalog'], 'label' ), wp_list_pluck( $item['attribution'], 'name' ) );
			if ( $item['noise'] ) {
				$labels[] = $item['noise']['label'];
			}
			if ( $item['unknown'] ) {
				$labels[] = 'unknown';
			}
			$rows[] = array(
				'directive' => $item['directive'],
				'source'    => $item['source'],
				'hits'      => $item['hits'],
				'status'    => $item['blocked'] ? 'blocked' : ( ! empty( $item['carried'] ) ? 'earlier' : 'reported' ),
				'decision'  => $item['decision'] ? $item['decision']['decision'] : '-',
				'labels'    => implode( ', ', $labels ),
				'last_seen' => $item['last_seen'],
				'last_page' => $item['last_page'],
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'directive', 'source', 'hits', 'status', 'decision', 'labels', 'last_seen', 'last_page' ) );
		if ( $result['hidden'] ) {
			\WP_CLI::log( sprintf( '%d noise or ignored sources hidden (use --all).', $result['hidden'] ) );
		}
	}

	/**
	 * Shows, sets or compares policies.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : get, set or diff.
	 * ---
	 * options:
	 *   - get
	 *   - set
	 *   - diff
	 * ---
	 *
	 * [<args>...]
	 * : get: [<rev>]. set: <file> (raw policy text; - for STDIN). diff: <from> <to>.
	 *
	 * [--note=<note>]
	 * : Note for the new revision (set).
	 *
	 * [--target=<target>]
	 * : Where the new revision goes (set).
	 * ---
	 * default: auto
	 * options:
	 *   - auto
	 *   - candidate
	 *   - enforced
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sekisho policy get
	 *     wp sekisho policy set policy.txt --note="Add the CDN"
	 *     wp sekisho policy diff 3 5
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function policy( $args, $assoc_args ) {
		$action = array_shift( $args );
		if ( 'get' === $action ) {
			$data = Rest_Controller::policy_data( isset( $args[0] ) ? (int) $args[0] : 0 );
			if ( null === $data ) {
				\WP_CLI::error( 'No such revision.' );
			}
			\WP_CLI::line( $data['raw'] );
			foreach ( $data['warnings'] as $warning ) {
				\WP_CLI::warning( $warning['message'] );
			}
			return;
		}
		if ( 'set' === $action ) {
			if ( empty( $args[0] ) ) {
				\WP_CLI::error( 'Give a file with the policy text, or - for STDIN.' );
			}
			$text = '-' === $args[0] ? stream_get_contents( STDIN ) : ( is_readable( $args[0] ) ? file_get_contents( $args[0] ) : false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $text ) {
				\WP_CLI::error( 'Cannot read the file.' );
			}
			$parser = new Policy_Parser();
			$parsed = $parser->parse( (string) $text );
			if ( $parsed['errors'] ) {
				\WP_CLI::error( implode( "\n", $parsed['errors'] ) );
			}
			$policy = $parsed['policy'];
			$policy->inherit_notes( Workflow::working_policy()['policy'] );
			$result = Workflow::save_policy( $policy, (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'note', '' ), (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'target', 'auto' ) );
			self::fail_on_error( $result );
			\WP_CLI::success( sprintf( 'Saved revision %d%s.', $result['rev'], $result['slot'] ? ' in the ' . $result['slot'] . ' slot' : '' ) );
			return;
		}
		if ( 'diff' === $action ) {
			$a = isset( $args[0] ) ? Workflow::revision_policy( (int) $args[0] ) : null;
			$b = isset( $args[1] ) ? Workflow::revision_policy( (int) $args[1] ) : null;
			if ( ! $a || ! $b ) {
				\WP_CLI::error( 'Give two revision ids.' );
			}
			foreach ( Workflow::diff( $a, $b ) as $directive => $change ) {
				\WP_CLI::line( $directive . ' (' . $change['status'] . ')' );
				foreach ( $change['removed'] as $source ) {
					\WP_CLI::line( '  - ' . $source );
				}
				foreach ( $change['added'] as $source ) {
					\WP_CLI::line( '  + ' . $source );
				}
			}
			\WP_CLI::line( 'Change: ' . Workflow::classify_change( $a, $b ) );
			return;
		}
		\WP_CLI::error( 'Unknown action. Use get, set or diff.' );
	}

	/**
	 * Allows a source for a directive (a new revision in every filled slot).
	 *
	 * ## OPTIONS
	 *
	 * <directive>
	 * : Directive, e.g. font-src.
	 *
	 * <source>
	 * : Reported source (https://fonts.gstatic.com, inline, eval, data, blob).
	 *
	 * [--note=<note>]
	 * : Why it is allowed. Required for sources with a warning.
	 *
	 * [--bundle=<id>]
	 * : Allow the whole catalog bundle (e.g. google-fonts).
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function allow( $args, $assoc_args ) {
		$this->decide( $args, $assoc_args, 'allow' );
	}

	/**
	 * Ignores a source (hidden from the review and notifications, still counted).
	 *
	 * ## OPTIONS
	 *
	 * <directive>
	 * : Directive.
	 *
	 * <source>
	 * : Reported source.
	 *
	 * [--note=<note>]
	 * : Note.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function ignore( $args, $assoc_args ) {
		$this->decide( $args, $assoc_args, 'ignore' );
	}

	/**
	 * Marks a source as something to fix on the site.
	 *
	 * ## OPTIONS
	 *
	 * <directive>
	 * : Directive.
	 *
	 * <source>
	 * : Reported source.
	 *
	 * [--note=<note>]
	 * : Note.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function fix( $args, $assoc_args ) {
		$this->decide( $args, $assoc_args, 'fix' );
	}

	/**
	 * Records a decision.
	 *
	 * @param array  $args       Positional args.
	 * @param array  $assoc_args Assoc args.
	 * @param string $decision   Decision.
	 * @return void
	 */
	private function decide( $args, $assoc_args, $decision ) {
		if ( count( $args ) < 2 ) {
			\WP_CLI::error( 'Give a directive and a source.' );
		}
		$reviewer = new Reviewer();
		$result   = $reviewer->decide( (string) $args[0], (string) $args[1], $decision, (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'note', '' ), (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'bundle', '' ) );
		self::fail_on_error( $result );
		$revs = isset( $result['revs'] ) ? $result['revs'] : array();
		\WP_CLI::success( $revs ? sprintf( 'Done. New revision(s): %s.', implode( ', ', $revs ) ) : 'Done.' );
	}

	/**
	 * Starts observing (the starter policy, or a revision) in Report-Only mode.
	 *
	 * ## OPTIONS
	 *
	 * [--rev=<rev>]
	 * : Observe this revision instead of the starter policy.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function observe( $args, $assoc_args ) {
		$rev = (int) \WP_CLI\Utils\get_flag_value( $assoc_args, 'rev', 0 );
		if ( Workflow::STAGE_OFF !== Workflow::stage() && ! $rev ) {
			self::fail_on_error( Workflow::back_to_observe() );
		} else {
			self::fail_on_error( Rest_Controller::slot_action( 'observe', $rev ) );
		}
		\WP_CLI::success( Workflow::AUDIENCE_ADMINS === Workflow::audience() ? 'Observing: the candidate policy is sent as Content-Security-Policy-Report-Only to logged-in administrators only. Browse the site while logged in, then review. To collect reports from visitors too: wp sekisho open' : 'Observing: the candidate policy is sent as Content-Security-Policy-Report-Only.' );
	}

	/**
	 * Collects reports from all visitors too, for a limited time. By default only logged-in
	 * administrators report.
	 *
	 * ## OPTIONS
	 *
	 * [--hours=<hours>]
	 * : Hours until it switches off by itself.
	 * ---
	 * default: 24
	 * options:
	 *   - 24
	 *   - 72
	 *   - 168
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function open( $args, $assoc_args ) {
		$hours = (int) \WP_CLI\Utils\get_flag_value( $assoc_args, 'hours', Workflow::DEFAULT_VISITOR_HOURS );
		self::fail_on_error( Workflow::set_audience( Workflow::AUDIENCE_EVERYONE, $hours ) );
		$until = (int) Workflow::state()['visitors_until'];
		\WP_CLI::success( 'Reports are collected from every visitor' . ( $until ? ' until ' . gmdate( 'Y-m-d H:i', $until ) . ' UTC' : '' ) . '. They are unauthenticated: anyone can send forged ones.' );
	}

	/**
	 * Collects reports from logged-in administrators only again.
	 *
	 * @return void
	 */
	public function restrict() {
		self::fail_on_error( Workflow::set_audience( Workflow::AUDIENCE_ADMINS ) );
		\WP_CLI::success( 'Reports are collected from logged-in administrators only.' );
	}

	/**
	 * Replaces the key in the report address that administrators' pages carry.
	 *
	 * @subcommand new-key
	 * @return void
	 */
	public function new_key() {
		Workflow::new_key();
		\WP_CLI::success( 'A new key is in use. Reports that carry the old key are dropped.' );
	}

	/**
	 * Enforces the candidate policy (or promotes a trial).
	 *
	 * @return void
	 */
	public function enforce() {
		self::fail_on_error( Workflow::enforce() );
		\WP_CLI::success( 'The candidate policy is now enforced.' );
	}

	/**
	 * Puts an earlier revision back into a slot.
	 *
	 * ## OPTIONS
	 *
	 * <rev>
	 * : Revision id.
	 *
	 * [--slot=<slot>]
	 * : Slot.
	 * ---
	 * default: enforced
	 * options:
	 *   - enforced
	 *   - candidate
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function rollback( $args, $assoc_args ) {
		self::fail_on_error( Workflow::rollback( (int) $args[0], (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'slot', 'enforced' ) ) );
		\WP_CLI::success( 'Rolled back.' );
	}

	/**
	 * Stops sending the policy (empties both slots; revisions stay).
	 *
	 * @return void
	 */
	public function off() {
		Workflow::off();
		if ( 'server' === Workflow::state()['mode'] ) {
			\WP_CLI::warning( 'Server mode: the web server still sends the header. Remove the Sekisho lines from the server configuration.' );
		}
		\WP_CLI::success( 'Sekisho no longer sends a policy.' );
	}

	/**
	 * Exports the policy for the server configuration.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Format.
	 * ---
	 * default: header
	 * options:
	 *   - apache
	 *   - nginx
	 *   - header
	 *   - json
	 * ---
	 *
	 * [--slot=<slot>]
	 * : Slot.
	 * ---
	 * default: enforced
	 * options:
	 *   - enforced
	 *   - candidate
	 * ---
	 *
	 * [--no-reporting]
	 * : Leave out the reporting directives (the "graduation" export).
	 *
	 * [--include-admin]
	 * : Apache: do not leave out the admin directory.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function export( $args, $assoc_args ) {
		$result = Exporter::export(
			(string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'header' ),
			(string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'slot', 'enforced' ),
			(bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'reporting', true ),
			! \WP_CLI\Utils\get_flag_value( $assoc_args, 'include-admin', false )
		);
		self::fail_on_error( $result );
		\WP_CLI::out( $result['text'] );
	}

	/**
	 * Imports a JSON export as a new candidate revision.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : JSON file.
	 *
	 * [--note=<note>]
	 * : Note.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function import( $args, $assoc_args ) {
		if ( ! is_readable( $args[0] ) ) {
			\WP_CLI::error( 'Cannot read the file.' );
		}
		$result = Exporter::import( (string) file_get_contents( $args[0] ), (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'note', '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		self::fail_on_error( $result );
		\WP_CLI::success( sprintf( 'Imported as candidate revision %d (%d decisions added).', $result['rev'], $result['decisions'] ) );
	}

	/**
	 * Runs the self-check: loopback requests to the front page and to the pages listed in the
	 * settings.
	 *
	 * ## OPTIONS
	 *
	 * [<path>...]
	 * : Pages to check besides the front page, as paths (for example /contact/). Given paths are
	 * used instead of the ones in the settings, for this run only.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sekisho check
	 *     wp sekisho check /contact/ /shop/
	 *
	 * @param array $args Positional arguments.
	 * @return void
	 */
	public function check( $args ) {
		$result = Self_Check::run( $args ? $args : null );
		foreach ( $result['items'] as $item ) {
			$line = ( isset( $item['page'] ) ? $item['page'] . ' ' : '' ) . $item['label'] . ': ' . $item['message'];
			if ( 'good' === $item['status'] ) {
				\WP_CLI::log( $line );
			} else {
				\WP_CLI::warning( $line );
			}
		}
		if ( 'critical' === $result['status'] ) {
			\WP_CLI::halt( 1 );
		}
	}

	/**
	 * Deletes rows of old revisions now.
	 *
	 * @return void
	 */
	public function prune() {
		\WP_CLI::success( sprintf( '%d rows deleted.', Pruner::run() ) );
	}

	/**
	 * Exits with the messages of a WP_Error.
	 *
	 * @param mixed $result Result.
	 * @return void
	 */
	private static function fail_on_error( $result ) {
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( implode( "\n", $result->get_error_messages() ) );
		}
	}
}
