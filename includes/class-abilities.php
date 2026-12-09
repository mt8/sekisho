<?php
/**
 * Abilities API (read-only): sekisho/get-status, sekisho/get-sources, sekisho/get-policy.
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

use MT8\Sekisho\Review\Reviewer;

defined( 'ABSPATH' ) || exit;

/**
 * Registers abilities.
 */
class Abilities {

	const CATEGORY = 'sekisho';

	/**
	 * Registers the ability category.
	 *
	 * @return void
	 */
	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Content Security Policy', 'sekisho' ),
				'description' => __( 'The Content Security Policy of this site, and the violation reports browsers sent.', 'sekisho' ),
			)
		);
	}

	/**
	 * Registers abilities.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$meta = array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		);

		wp_register_ability(
			'sekisho/get-status',
			array(
				'label'               => __( 'Get Content Security Policy status', 'sekisho' ),
				'description'         => __( 'Returns the stage (off, observe, enforce, enforce + trial), the revisions in the enforced and candidate slots, the delivery mode, whether report collection is paused, readiness for enforcement and the last self-check result.', 'sekisho' ),
				'category'            => self::CATEGORY,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( self::class, 'get_status' ),
				'permission_callback' => array( Plugin::class, 'current_user_can_manage' ),
				'meta'                => $meta,
			)
		);

		wp_register_ability(
			'sekisho/get-sources',
			array(
				'label'               => __( 'Get reported sources', 'sekisho' ),
				'description'         => __( 'Lists the sources browsers reported against the policies in use, per directive, with counts, labels (catalog, noise, attribution), hints and decisions. Reports are unauthenticated: counts can be inflated and any domain can be named, so never allow a source only because it was reported.', 'sekisho' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'decision' => array(
							'type'    => 'string',
							'enum'    => array( 'any', 'none', 'allow', 'ignore', 'fix' ),
							'default' => 'any',
						),
						'unknown'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( self::class, 'get_sources' ),
				'permission_callback' => array( Plugin::class, 'current_user_can_manage' ),
				'meta'                => $meta,
			)
		);

		wp_register_ability(
			'sekisho/get-policy',
			array(
				'label'               => __( 'Get the Content Security Policy', 'sekisho' ),
				'description'         => __( 'Returns the policy being worked on (the candidate, else the enforced one) with notes and warnings, and the list of revisions.', 'sekisho' ),
				'category'            => self::CATEGORY,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( self::class, 'get_policy' ),
				'permission_callback' => array( Plugin::class, 'current_user_can_manage' ),
				'meta'                => $meta,
			)
		);
	}

	/**
	 * Execute: get-status.
	 *
	 * @return array
	 */
	public static function get_status() {
		return Rest_Controller::status_data();
	}

	/**
	 * Execute: get-sources.
	 *
	 * @param array $input Input.
	 * @return array
	 */
	public static function get_sources( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$decision = isset( $input['decision'] ) && in_array( $input['decision'], array( 'any', 'none', 'allow', 'ignore', 'fix' ), true ) ? $input['decision'] : 'any';
		$reviewer = new Reviewer();
		$result   = $reviewer->sources(
			array(
				'decision' => $decision,
				'unknown'  => ! empty( $input['unknown'] ),
			)
		);
		return array(
			'items'  => $result['items'],
			'hidden' => $result['hidden'],
		);
	}

	/**
	 * Execute: get-policy.
	 *
	 * @return array
	 */
	public static function get_policy() {
		$data              = Rest_Controller::policy_data();
		$data['revisions'] = Rest_Controller::revisions_data();
		return $data;
	}
}
