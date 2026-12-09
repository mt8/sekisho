<?php
/**
 * Hook registration, activation, schema.
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

use MT8\Sekisho\Reports\Report_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Wires everything together.
 */
class Plugin {

	/**
	 * Whether Sekisho is switched off with `define( 'SEKISHO_DISABLE', true );`.
	 *
	 * @return bool
	 */
	public static function disabled() {
		return defined( 'SEKISHO_DISABLE' ) && SEKISHO_DISABLE;
	}

	/**
	 * Capability check used everywhere.
	 *
	 * @return bool
	 */
	public static function current_user_can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		Header_Sender::register();

		add_action( 'rest_api_init', array( Rest_Controller::class, 'register' ) );
		add_action( 'wp_abilities_api_categories_init', array( Abilities::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( Abilities::class, 'register' ) );
		add_action( Notifier::CRON_HOOK, array( Notifier::class, 'run_daily' ) );
		add_action( Workflow::RESUME_HOOK, array( Workflow::class, 'maybe_resume' ) );
		add_action( 'admin_init', array( Workflow::class, 'maybe_resume' ) );
		add_action( 'admin_init', array( Workflow::class, 'maybe_end_visitor_reports' ) );
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'admin_init', array( self::class, 'privacy_policy_content' ) );
		add_action( 'update_option_home', array( Workflow::class, 'compile' ) );
		add_action( 'update_option_' . Settings::OPTION, array( Workflow::class, 'compile' ) );
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 200 );
		add_filter( 'site_status_tests', array( self::class, 'site_status_tests' ) );
		add_filter( 'debug_information', array( self::class, 'debug_information' ) );

		if ( is_admin() ) {
			Admin\Admin_Page::register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'sekisho', Cli::class );
		}
	}

	/**
	 * Activation. On a network activation, every site is set up.
	 *
	 * @param bool $network_wide Network activation.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install_site();
				restore_current_blog();
			}
			return;
		}
		self::install_site();
	}

	/**
	 * Sets up the current site: table, cron job, compiled headers.
	 *
	 * @return void
	 */
	public static function install_site() {
		Report_Store::install();
		if ( ! wp_next_scheduled( Notifier::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Notifier::CRON_HOOK );
		}
		if ( false === get_option( Workflow::OPTION_STATE ) ) {
			Workflow::save_state( Workflow::DEFAULT_STATE );
		}
		Workflow::compile();
	}

	/**
	 * A new site on a network where Sekisho is network-active.
	 *
	 * @param \WP_Site $site Site.
	 * @return void
	 */
	public static function initialize_site( $site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( PLUGIN_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install_site();
		restore_current_blog();
	}

	/**
	 * Deactivation: unschedules the cron jobs. Headers stop with the plugin.
	 *
	 * @param bool $network_wide Network deactivation.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				wp_clear_scheduled_hook( Notifier::CRON_HOOK );
				wp_clear_scheduled_hook( Workflow::RESUME_HOOK );
				restore_current_blog();
			}
			return;
		}
		wp_clear_scheduled_hook( Notifier::CRON_HOOK );
		wp_clear_scheduled_hook( Workflow::RESUME_HOOK );
	}

	/**
	 * Creates or updates the table when the schema version changed, or on a site of a network
	 * that was not set up yet.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( (int) get_option( Report_Store::OPTION_DB_VERSION, 0 ) < Report_Store::DB_VERSION ) {
			self::install_site();
		}
	}

	/**
	 * Suggested text for the privacy policy (§13.2).
	 *
	 * @return void
	 */
	public static function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p class="privacy-policy-tutorial">' . esc_html__( 'Sekisho stores no personal data. You can use the paragraph below as it is.', 'sekisho' ) . '</p>'
			. '<p>' . esc_html__( 'This site sends a Content Security Policy to your browser. When the browser blocks or would block something that the policy does not allow, it sends a report to this site. From that report we store the path of the page (without the query string or fragment), the address of the blocked origin, the path of the script that caused it, and the family of the browser (for example Chrome or Firefox). We may store the first 40 characters of a blocked inline script. We do not store your IP address, cookies, the User-Agent string, the referrer or any user id, and the reports are not sent to any other party.', 'sekisho' ) . '</p>';
		wp_add_privacy_policy_content( 'Sekisho', wp_kses_post( $content ) );
	}

	/**
	 * Adds the Site Health test.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function site_status_tests( $tests ) {
		if ( ! self::disabled() ) {
			$tests['direct']['sekisho_header'] = array(
				'label' => __( 'Content Security Policy header', 'sekisho' ),
				'test'  => array( Self_Check::class, 'site_health_test' ),
			);
		}
		return $tests;
	}

	/**
	 * Adds the stage to the Site Health Info tab.
	 *
	 * @param array $info Info.
	 * @return array
	 */
	public static function debug_information( $info ) {
		$state  = Workflow::state();
		$labels = Workflow::stage_labels();
		$stage  = Workflow::stage( $state );

		$info['sekisho'] = array(
			'label'  => __( 'Sekisho', 'sekisho' ),
			'fields' => array(
				'stage'     => array(
					'label' => __( 'Stage', 'sekisho' ),
					'value' => $labels[ $stage ],
				),
				'enforced'  => array(
					'label' => __( 'Enforced revision', 'sekisho' ),
					'value' => $state['enforced'] ? (string) $state['enforced'] : __( 'none', 'sekisho' ),
				),
				'candidate' => array(
					'label' => __( 'Candidate revision', 'sekisho' ),
					'value' => $state['candidate'] ? (string) $state['candidate'] : __( 'none', 'sekisho' ),
				),
				'mode'      => array(
					'label' => __( 'Delivery mode', 'sekisho' ),
					'value' => 'server' === $state['mode'] ? __( 'Server', 'sekisho' ) : __( 'Plugin', 'sekisho' ),
				),
				'paused'    => array(
					'label' => __( 'Report collection', 'sekisho' ),
					'value' => $state['paused'] ? __( 'Paused', 'sekisho' ) : __( 'On', 'sekisho' ),
				),
				'disabled'  => array(
					'label' => 'SEKISHO_DISABLE',
					'value' => self::disabled() ? __( 'Yes', 'sekisho' ) : __( 'No', 'sekisho' ),
				),
			),
		);
		return $info;
	}
}
