<?php
/**
 * REST API: sekisho/v1/status, /sources, /decisions, /policy, /revisions, /slots, /export, /check.
 * All routes need `manage_options` (cookie authentication also needs the REST nonce). The
 * report endpoint is not a REST route (§7.1).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Policy\Policy_Parser;
use MT8\Sekisho\Policy\Policy_Serializer;
use MT8\Sekisho\Reports\Report_Store;
use MT8\Sekisho\Review\Reviewer;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes.
 */
class Rest_Controller {

	const NAMESPACE_V1 = 'sekisho/v1';

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public static function register() {
		$permission = array( self::class, 'permission' );

		register_rest_route(
			self::NAMESPACE_V1,
			'/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_status' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/sources',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_sources' ),
				'permission_callback' => $permission,
				'args'                => array(
					'directive' => array(
						'type'    => 'string',
						'default' => '',
						'enum'    => array_merge( array( '' ), Policy::known_directives() ),
					),
					'decision'  => array(
						'type'    => 'string',
						'default' => 'any',
						'enum'    => array( 'any', 'none', 'allow', 'ignore', 'fix' ),
					),
					'status'    => array(
						'type'    => 'string',
						'default' => 'any',
						'enum'    => array( 'any', 'blocked', 'reported' ),
					),
					'unknown'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'noise'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/decisions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_decisions' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'post_decision' ),
					'permission_callback' => $permission,
					'args'                => array(
						'directive' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'source'    => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'decision'  => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'allow', 'ignore', 'fix', 'none' ),
						),
						'note'      => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'bundle'    => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/policy',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_policy' ),
					'permission_callback' => $permission,
					'args'                => array(
						'rev' => array(
							'type'    => 'integer',
							'default' => 0,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'post_policy' ),
					'permission_callback' => $permission,
					'args'                => array(
						'raw'      => array(
							'type'    => 'string',
							'default' => '',
						),
						'policy'   => array(
							'type'    => 'object',
							'default' => array(),
						),
						'import'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'note'     => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'target'   => array(
							'type'    => 'string',
							'default' => 'auto',
							'enum'    => array( 'auto', 'candidate', 'enforced' ),
						),
						'validate' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'Only validate; save nothing.',
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/revisions',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_revisions' ),
				'permission_callback' => $permission,
				'args'                => array(
					'from' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'to'   => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/slots',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'post_slots' ),
				'permission_callback' => $permission,
				'args'                => array(
					'action' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'observe', 'open', 'restrict', 'enforce', 'promote', 'discard', 'back_to_observe', 'rollback', 'off', 'pause', 'resume', 'mode', 'new_key' ),
					),
					'rev'    => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'slot'   => array(
						'type'    => 'string',
						'default' => 'candidate',
						'enum'    => array( 'enforced', 'candidate' ),
					),
					'mode'   => array(
						'type'    => 'string',
						'default' => 'plugin',
						'enum'    => array( 'plugin', 'server' ),
					),
					'hours'  => array(
						'type'    => 'integer',
						'default' => Workflow::DEFAULT_VISITOR_HOURS,
						'enum'    => Workflow::VISITOR_HOURS,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/export',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_export' ),
				'permission_callback' => $permission,
				'args'                => array(
					'format'        => array(
						'type'    => 'string',
						'default' => 'apache',
						'enum'    => Exporter::FORMATS,
					),
					'slot'          => array(
						'type'    => 'string',
						'default' => 'enforced',
						'enum'    => array( 'enforced', 'candidate' ),
					),
					'reporting'     => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'exclude_admin' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/check',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_check' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'post_check' ),
					'permission_callback' => $permission,
				),
			)
		);
	}

	/**
	 * Permission.
	 *
	 * @return bool
	 */
	public static function permission() {
		return Plugin::current_user_can_manage();
	}

	/**
	 * Status data (shared with the Abilities API and WP-CLI).
	 *
	 * @return array
	 */
	public static function status_data() {
		$state    = Workflow::state();
		$reviewer = new Reviewer();
		$table    = Report_Store::table_exists();
		return array(
			'stage'     => Workflow::stage( $state ),
			'enforced'  => (int) $state['enforced'],
			'candidate' => (int) $state['candidate'],
			'mode'      => $state['mode'],
			'audience'  => Workflow::audience( $state ),
			'until'     => (int) $state['visitors_until'],
			'paused'    => (bool) $state['paused'],
			'flood'     => (int) $state['flood_until'] > time() ? (int) $state['flood_until'] : 0,
			'disabled'  => Plugin::disabled(),
			'readiness' => $table ? $reviewer->readiness() : null,
			'rows'      => $table ? Report_Store::count_rows() : 0,
			'row_limit' => Report_Store::row_limit(),
			'full'      => $table ? Report_Store::is_full() : false,
			'check'     => Self_Check::last(),
		);
	}

	/**
	 * GET /status.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_status() {
		return rest_ensure_response( self::status_data() );
	}

	/**
	 * GET /sources.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function get_sources( $request ) {
		$reviewer = new Reviewer();
		$current  = $reviewer->sources(
			array(
				'directive' => (string) $request['directive'],
				'decision'  => (string) $request['decision'],
				'status'    => (string) $request['status'],
				'unknown'   => (bool) $request['unknown'],
				'noise'     => (bool) $request['noise'],
			)
		);
		return rest_ensure_response(
			array(
				'current' => $current['items'],
				'hidden'  => $current['hidden'],
				'to_fix'  => $reviewer->to_fix(),
				'older'   => $reviewer->older(),
				'full'    => Report_Store::is_full(),
			)
		);
	}

	/**
	 * GET /decisions.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_decisions() {
		return rest_ensure_response( array_values( Reviewer::decisions() ) );
	}

	/**
	 * POST /decisions.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function post_decision( $request ) {
		$reviewer = new Reviewer();
		$result   = $reviewer->decide( (string) $request['directive'], (string) $request['source'], (string) $request['decision'], (string) $request['note'], (string) $request['bundle'] );
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		return rest_ensure_response( $result );
	}

	/**
	 * Policy data for a revision (or the working policy).
	 *
	 * @param int $rev Revision (0: working policy).
	 * @return array|null
	 */
	public static function policy_data( $rev = 0 ) {
		if ( $rev ) {
			$revision = Workflow::revision( $rev );
			if ( ! $revision ) {
				return null;
			}
			$policy = Policy::from_array( $revision['policy'] );
		} else {
			$working = Workflow::working_policy();
			$policy  = $working['policy'];
			$rev     = $working['rev'];
		}
		$serializer = new Policy_Serializer();
		$validation = Workflow::validate( $policy );
		return array(
			'rev'      => (int) $rev,
			'stage'    => Workflow::stage(),
			'policy'   => $policy->to_array(),
			'header'   => $serializer->serialize( $policy ),
			'raw'      => $serializer->to_text( $policy ),
			'warnings' => $validation['warnings'],
		);
	}

	/**
	 * GET /policy.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_policy( $request ) {
		$data = self::policy_data( (int) $request['rev'] );
		if ( null === $data ) {
			return new \WP_Error( 'sekisho_no_revision', __( 'No such revision.', 'sekisho' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $data );
	}

	/**
	 * POST /policy: save raw text, a structured policy, or import a JSON export.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function post_policy( $request ) {
		$note = (string) $request['note'];
		if ( '' !== (string) $request['import'] ) {
			$result = Exporter::import( (string) $request['import'], $note );
			return is_wp_error( $result ) ? self::error( $result ) : rest_ensure_response( $result );
		}

		$working = Workflow::working_policy();
		if ( '' !== trim( (string) $request['raw'] ) ) {
			$parser = new Policy_Parser();
			$parsed = $parser->parse( (string) $request['raw'] );
			if ( $parsed['errors'] ) {
				return new \WP_Error( 'sekisho_invalid_policy', implode( ' ', $parsed['errors'] ), array( 'status' => 400 ) );
			}
			$policy = $parsed['policy'];
			$policy->inherit_notes( $working['policy'] );
		} elseif ( $request['policy'] ) {
			$policy = self::policy_from_request( (array) $request['policy'], $working['policy'] );
		} else {
			return new \WP_Error( 'sekisho_no_policy', __( 'No policy given.', 'sekisho' ), array( 'status' => 400 ) );
		}

		if ( $request['validate'] ) {
			$result   = Workflow::validate( $policy );
			$enforced = Workflow::slot_policy( Workflow::SLOT_ENFORCED );
			return rest_ensure_response(
				array(
					'errors'   => $result['errors'],
					'warnings' => $result['warnings'],
					'change'   => $enforced ? Workflow::classify_change( $enforced, $policy ) : 'n/a',
				)
			);
		}

		if ( $policy->same_as( $working['policy'] ) && $policy->to_array() === $working['policy']->to_array() ) {
			return new \WP_Error( 'sekisho_unchanged', __( 'Nothing changed.', 'sekisho' ), array( 'status' => 400 ) );
		}

		$result = Workflow::save_policy( $policy, $note, (string) $request['target'] );
		return is_wp_error( $result ) ? self::error( $result ) : rest_ensure_response( $result );
	}

	/**
	 * Builds a policy from the structured editor: directive => list of {value, note}.
	 * Notes, users and times of unchanged sources are kept.
	 *
	 * @param array  $input    Input.
	 * @param Policy $previous Policy being edited.
	 * @return Policy
	 */
	public static function policy_from_request( array $input, Policy $previous ) {
		$policy = new Policy();
		foreach ( $input as $directive => $sources ) {
			$directive = strtolower( sanitize_text_field( (string) $directive ) );
			if ( '' === $directive ) {
				continue;
			}
			$policy->set_directive( $directive );
			foreach ( (array) $sources as $source ) {
				$value = is_array( $source ) && isset( $source['value'] ) ? (string) $source['value'] : ( is_scalar( $source ) ? (string) $source : '' );
				$note  = is_array( $source ) && isset( $source['note'] ) ? sanitize_textarea_field( (string) $source['note'] ) : '';
				// Values are validated as they are (not sanitized), so a bad character is reported, not silently removed.
				$policy->add_source( $directive, trim( $value ), $note );
			}
		}
		$edited = $policy->to_array();
		$policy->inherit_notes( $previous );
		// A note typed in the editor wins over the inherited one.
		foreach ( $edited as $directive => $sources ) {
			foreach ( $sources as $source ) {
				if ( '' !== $source['note'] ) {
					$policy->set_note( $directive, $source['value'], $source['note'] );
				}
			}
		}
		return $policy;
	}

	/**
	 * GET /revisions (with a diff when from and to are given).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_revisions( $request ) {
		$from = (int) $request['from'];
		$to   = (int) $request['to'];
		if ( $from && $to ) {
			$a = Workflow::revision_policy( $from );
			$b = Workflow::revision_policy( $to );
			if ( ! $a || ! $b ) {
				return new \WP_Error( 'sekisho_no_revision', __( 'No such revision.', 'sekisho' ), array( 'status' => 404 ) );
			}
			return rest_ensure_response(
				array(
					'from'   => $from,
					'to'     => $to,
					'diff'   => Workflow::diff( $a, $b ),
					'change' => Workflow::classify_change( $a, $b ),
				)
			);
		}
		return rest_ensure_response( self::revisions_data() );
	}

	/**
	 * Revisions, newest first, with the user name and the slot.
	 *
	 * @return array
	 */
	public static function revisions_data() {
		$state = Workflow::state();
		$out   = array();
		foreach ( array_reverse( Workflow::revisions(), true ) as $id => $revision ) {
			$user  = $revision['user'] ? get_userdata( (int) $revision['user'] ) : false;
			$slots = array();
			if ( (int) $state['enforced'] === (int) $id ) {
				$slots[] = Workflow::SLOT_ENFORCED;
			}
			if ( (int) $state['candidate'] === (int) $id ) {
				$slots[] = Workflow::SLOT_CANDIDATE;
			}
			$out[] = array(
				'id'       => (int) $id,
				'time'     => (int) $revision['time'],
				'user'     => $user ? $user->display_name : '',
				'note'     => (string) $revision['note'],
				'kind'     => (string) $revision['kind'],
				'parent'   => (int) $revision['parent'],
				'slots'    => $slots,
				'warnings' => isset( $revision['warnings'] ) ? $revision['warnings'] : array(),
			);
		}
		return $out;
	}

	/**
	 * POST /slots.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function post_slots( $request ) {
		$result = self::slot_action( (string) $request['action'], (int) $request['rev'], (string) $request['slot'], (string) $request['mode'], (int) $request['hours'] );
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		return rest_ensure_response( self::status_data() );
	}

	/**
	 * Runs a slot action (shared with WP-CLI).
	 *
	 * @param string $action Action.
	 * @param int    $rev    Revision.
	 * @param string $slot   Slot.
	 * @param string $mode   Mode.
	 * @param int    $hours  Hours of reports from visitors.
	 * @return mixed|\WP_Error
	 */
	public static function slot_action( $action, $rev = 0, $slot = 'candidate', $mode = 'plugin', $hours = Workflow::DEFAULT_VISITOR_HOURS ) {
		switch ( $action ) {
			case 'observe':
				return $rev ? Workflow::observe_revision( $rev ) : Workflow::start_observing();
			case 'enforce':
			case 'promote':
				return Workflow::enforce();
			case 'discard':
				return Workflow::discard();
			case 'back_to_observe':
				return Workflow::back_to_observe();
			case 'rollback':
				return Workflow::rollback( $rev, $slot );
			case 'off':
				Workflow::off();
				return true;
			case 'pause':
				Workflow::set_paused( true );
				return true;
			case 'resume':
				Workflow::set_paused( false );
				return true;
			case 'mode':
				return Workflow::set_mode( $mode );
			case 'new_key':
				Workflow::new_key();
				return true;
			case 'open':
				return Workflow::set_audience( Workflow::AUDIENCE_EVERYONE, $hours );
			case 'restrict':
				return Workflow::set_audience( Workflow::AUDIENCE_ADMINS );
		}
		return new \WP_Error( 'sekisho_bad_action', __( 'Unknown action.', 'sekisho' ) );
	}

	/**
	 * GET /export.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_export( $request ) {
		$result = Exporter::export( (string) $request['format'], (string) $request['slot'], (bool) $request['reporting'], (bool) $request['exclude_admin'] );
		return is_wp_error( $result ) ? self::error( $result ) : rest_ensure_response( $result );
	}

	/**
	 * GET /check: the last result.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_check() {
		return rest_ensure_response( Self_Check::last() );
	}

	/**
	 * POST /check: runs the self-check.
	 *
	 * @return \WP_REST_Response
	 */
	public static function post_check() {
		return rest_ensure_response( Self_Check::run() );
	}

	/**
	 * Adds a 400 status to an error.
	 *
	 * @param \WP_Error $error Error.
	 * @return \WP_Error
	 */
	private static function error( \WP_Error $error ) {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
			$error->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'status' => 400 ) ) );
		}
		$messages = $error->get_error_messages();
		if ( count( $messages ) > 1 ) {
			return new \WP_Error( $error->get_error_code(), implode( ' ', $messages ), array( 'status' => 400 ) );
		}
		return $error;
	}
}
