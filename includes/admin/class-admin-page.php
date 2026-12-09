<?php
/**
 * Tools > Sekisho: Overview, Reports, Policy, Export, Settings (§11).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Admin;

use MT8\Sekisho\Plugin;
use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Policy\Policy_Serializer;
use MT8\Sekisho\Reports\Report_Store;
use MT8\Sekisho\Rest_Controller;
use MT8\Sekisho\Review\Reviewer;
use MT8\Sekisho\Self_Check;
use MT8\Sekisho\Settings;
use MT8\Sekisho\Workflow;
use const MT8\Sekisho\PLUGIN_FILE;
use const MT8\Sekisho\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Admin page. Plain PHP rendering; assets/admin.js calls the REST API for actions.
 */
class Admin_Page {

	const SLUG = 'sekisho';

	const TABS = array( 'overview', 'reports', 'policy', 'export', 'settings' );

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_post_sekisho_settings', array( self::class, 'save_settings' ) );
	}

	/**
	 * Adds Tools > Sekisho, with the number of undecided sources.
	 *
	 * @return void
	 */
	public static function menu() {
		if ( ! Plugin::current_user_can_manage() ) {
			return;
		}
		$count = 0;
		if ( Workflow::slot_revisions() && ! Plugin::disabled() ) {
			$reviewer = new Reviewer();
			$count    = $reviewer->undecided_count();
		}
		$title = __( 'Sekisho', 'sekisho' );
		if ( $count ) {
			// `update-plugins`, as core uses for counts in a submenu (Dashboard > Updates). With
			// `awaiting-mod`, the admin color schemes paint the bubble in the menu's own
			// background on the current and hovered item, which is meant for top-level items:
			// in a submenu the bubble disappears and only the number is left.
			$title .= sprintf(
				' <span class="update-plugins count-%1$d"><span class="update-count" aria-hidden="true">%1$d</span><span class="screen-reader-text">%2$s</span></span>',
				$count,
				/* translators: %d: number of sources. */
				esc_html( sprintf( _n( '%d source to review', '%d sources to review', $count, 'sekisho' ), $count ) )
			);
		}
		add_management_page( __( 'Sekisho', 'sekisho' ), $title, 'manage_options', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra query args.
	 * @return string
	 */
	public static function url( $tab = 'overview', array $args = array() ) {
		return add_query_arg( array_merge( array( 'tab' => $tab ), $args ), admin_url( 'tools.php?page=' . self::SLUG ) );
	}

	/**
	 * Asset version: the file's modification time.
	 *
	 * @param string $relative Path relative to the plugin directory.
	 * @return string
	 */
	private static function asset_version( $relative ) {
		$time = filemtime( plugin_dir_path( PLUGIN_FILE ) . $relative );
		return $time ? (string) $time : VERSION;
	}

	/**
	 * Enqueues assets on the plugin's screen.
	 *
	 * @param string $hook_suffix Hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ) {
		if ( 'tools_page_' . self::SLUG !== $hook_suffix || ! Plugin::current_user_can_manage() ) {
			return;
		}
		$base = plugin_dir_url( PLUGIN_FILE );
		wp_enqueue_style( 'sekisho-admin', $base . 'assets/admin.css', array(), self::asset_version( 'assets/admin.css' ) );
		wp_enqueue_script( 'sekisho-admin', $base . 'assets/admin.js', array( 'wp-api-fetch', 'wp-i18n' ), self::asset_version( 'assets/admin.js' ), true );
		wp_set_script_translations( 'sekisho-admin', 'sekisho' );
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	private static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		return in_array( $tab, self::TABS, true ) ? $tab : 'overview';
	}

	/**
	 * Renders the page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! Plugin::current_user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'sekisho' ) );
		}
		$tab   = self::current_tab();
		$names = array(
			'overview' => __( 'Overview', 'sekisho' ),
			'reports'  => __( 'Reports', 'sekisho' ),
			'policy'   => __( 'Policy', 'sekisho' ),
			'export'   => __( 'Export', 'sekisho' ),
			'settings' => __( 'Settings', 'sekisho' ),
		);
		?>
		<div class="wrap sekisho-wrap">
			<h1><?php esc_html_e( 'Sekisho', 'sekisho' ); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Sekisho screens', 'sekisho' ); ?>">
				<?php foreach ( $names as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $key ) ); ?>" class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div class="sekisho-message" role="status" aria-live="polite"></div>
			<?php
			self::render_global_notices();
			call_user_func( array( self::class, 'render_' . $tab ) );
			?>
		</div>
		<?php
	}

	/**
	 * Notices shown on every tab.
	 *
	 * @return void
	 */
	private static function render_global_notices() {
		$state = Workflow::state();
		if ( Plugin::disabled() ) {
			self::notice( 'warning', __( 'SEKISHO_DISABLE is set in wp-config.php: no headers are sent and reports are not handled.', 'sekisho' ) );
		}
		if ( isset( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
			self::notice( 'success', __( 'Settings saved.', 'sekisho' ) );
		}
		if ( 'server' === $state['mode'] && Workflow::STAGE_OFF !== Workflow::stage( $state ) ) {
			self::notice( 'info', __( 'Server mode: Sekisho sends no header. The web server sends what you pasted from the Export screen; after every change, export again and run the self-check.', 'sekisho' ) );
		}
		if ( $state['paused'] ) {
			self::notice( 'warning', __( 'Report collection is paused: the reporting directives are left out of the headers and the endpoint drops every report.', 'sekisho' ) );
		} elseif ( (int) $state['flood_until'] > time() ) {
			self::notice(
				'warning',
				sprintf(
					/* translators: 1: number of reports, 2: time. */
					__( 'More than %1$s reports arrived in one minute, so report collection is off until %2$s to spare the server. The policy itself is still sent. Decide on the sources with the most reports first (allow, or fix the page), then resume collection on the Overview tab.', 'sekisho' ),
					number_format_i18n( Report_Store::flood_limit() ),
					self::date( (int) $state['flood_until'] )
				)
			);
		}
		if ( isset( $_GET['mode_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
			self::notice( 'error', __( 'The delivery mode was not changed: reports are collected from administrators only, and a web server sends one header to everyone, so it cannot carry their key. Turn on reports from visitors on the Overview tab first, or keep Plugin mode and export the policy without reporting.', 'sekisho' ) );
		}
	}

	/**
	 * Prints a notice (the type is also written as text through the colors).
	 *
	 * @param string $type    success|info|warning|error.
	 * @param string $message Message (plain text).
	 * @return void
	 */
	private static function notice( $type, $message ) {
		printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	/**
	 * Button that runs a slot action through REST.
	 *
	 * @param string $label   Label.
	 * @param string $action  Action.
	 * @param array  $data    Extra data (rev, slot, mode).
	 * @param string $confirm Confirmation text.
	 * @param string $classes Button classes.
	 * @return string
	 */
	private static function action_button( $label, $action, array $data = array(), $confirm = '', $classes = 'button' ) {
		$attrs = '';
		foreach ( $data as $key => $value ) {
			$attrs .= sprintf( ' data-%1$s="%2$s"', esc_attr( $key ), esc_attr( (string) $value ) );
		}
		return sprintf(
			'<button type="button" class="%1$s" data-sekisho-action="%2$s"%3$s%4$s>%5$s</button>',
			esc_attr( $classes ),
			esc_attr( $action ),
			$attrs,
			'' !== $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '',
			esc_html( $label )
		);
	}

	/**
	 * Local date and time from a Unix time or a UTC MySQL date.
	 *
	 * @param int|string $time Time.
	 * @return string
	 */
	private static function date( $time ) {
		if ( ! is_numeric( $time ) ) {
			$time = strtotime( $time . ' UTC' );
		}
		if ( ! $time ) {
			return '-';
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $time );
	}

	/**
	 * Overview tab.
	 *
	 * @return void
	 */
	private static function render_overview() {
		$state     = Workflow::state();
		$stage     = Workflow::stage( $state );
		$labels    = Workflow::stage_labels();
		$table     = Report_Store::table_exists();
		$reviewer  = new Reviewer();
		$readiness = $table && Workflow::slot_revisions() ? $reviewer->readiness() : null;
		$check     = Self_Check::last();
		$revisions = Workflow::revisions();
		$settings  = Settings::all();

		$admins_only  = Workflow::AUDIENCE_ADMINS === Workflow::audience( $state ) && 'plugin' === $state['mode'];
		$descriptions = array(
			Workflow::STAGE_OFF     => __( 'No policy is sent.', 'sekisho' ),
			Workflow::STAGE_OBSERVE => __( 'The candidate policy is sent as Content-Security-Policy-Report-Only. Nothing is blocked; browsers report what the policy would block.', 'sekisho' ),
			Workflow::STAGE_ENFORCE => __( 'The enforced policy is sent as Content-Security-Policy. Browsers block what it does not allow and report it.', 'sekisho' ),
			Workflow::STAGE_TRIAL   => __( 'The enforced policy blocks; the candidate is tried next to it in Report-Only mode before it is promoted or discarded.', 'sekisho' ),
		);
		?>
		<div class="sekisho-card">
			<h2><?php esc_html_e( 'Stage', 'sekisho' ); ?>: <span class="sekisho-stage sekisho-stage-<?php echo esc_attr( $stage ); ?>"><?php echo esc_html( $labels[ $stage ] ); ?></span></h2>
			<p>
				<?php
				echo esc_html( Workflow::STAGE_OBSERVE === $stage && $admins_only ? __( 'The candidate policy is sent as Content-Security-Policy-Report-Only to logged-in administrators only. Nothing is blocked; your browser reports what the policy would block on the pages you open. Visitors receive no header.', 'sekisho' ) : $descriptions[ $stage ] );
				if ( $admins_only && in_array( $stage, array( Workflow::STAGE_ENFORCE, Workflow::STAGE_TRIAL ), true ) ) {
					echo ' ' . esc_html__( 'Visitors receive the enforced policy without a report address: only administrators\' browsers report, so what is blocked for visitors is not reported.', 'sekisho' );
				}
				?>
			</p>
			<ol class="sekisho-steps">
				<?php
				$steps = array(
					Workflow::STAGE_OFF     => __( 'Off', 'sekisho' ),
					Workflow::STAGE_OBSERVE => __( 'Observe (Report-Only)', 'sekisho' ),
					Workflow::STAGE_ENFORCE => __( 'Enforce', 'sekisho' ),
				);
				$now   = Workflow::STAGE_TRIAL === $stage ? Workflow::STAGE_ENFORCE : $stage;
				foreach ( $steps as $key => $label ) {
					$current = $key === $now;
					printf(
						'<li class="%1$s">%2$s%3$s</li>',
						$current ? 'sekisho-step-current' : '',
						esc_html( $label ),
						$current ? ' <span class="sekisho-tag">' . esc_html__( 'current', 'sekisho' ) . '</span>' : ''
					);
				}
				?>
			</ol>
			<table class="widefat striped sekisho-kv">
				<tbody>
					<tr><th scope="row"><?php esc_html_e( 'Enforced slot (Content-Security-Policy)', 'sekisho' ); ?></th><td><?php echo $state['enforced'] ? esc_html( sprintf( /* translators: %d: revision id. */ __( 'Revision %d', 'sekisho' ), $state['enforced'] ) ) : esc_html__( 'Empty', 'sekisho' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Candidate slot (Report-Only)', 'sekisho' ); ?></th><td><?php echo $state['candidate'] ? esc_html( sprintf( /* translators: %d: revision id. */ __( 'Revision %d', 'sekisho' ), $state['candidate'] ) ) : esc_html__( 'Empty', 'sekisho' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Delivery mode', 'sekisho' ); ?></th><td><?php echo 'server' === $state['mode'] ? esc_html__( 'Server (the web server sends the header)', 'sekisho' ) : esc_html__( 'Plugin (Sekisho sends the header)', 'sekisho' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Reports from', 'sekisho' ); ?></th><td><?php echo $admins_only ? esc_html__( 'Logged-in administrators only', 'sekisho' ) : esc_html__( 'All visitors', 'sekisho' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Administrator preview', 'sekisho' ); ?></th><td><?php echo $settings['preview'] ? esc_html__( 'On: the candidate is enforced for you and other administrators only', 'sekisho' ) : esc_html__( 'Off', 'sekisho' ); ?></td></tr>
				</tbody>
			</table>
			<h3><?php esc_html_e( 'Next step', 'sekisho' ); ?></h3>
			<div class="sekisho-actions">
				<?php
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
				if ( Workflow::STAGE_OFF === $stage ) {
					echo '<p>' . esc_html__( 'Start by observing: the starter policy allows only this site, so every outside source shows up in the reports. Nothing is blocked, and only you and other logged-in administrators receive the policy and report.', 'sekisho' ) . '</p>';
					echo self::action_button( __( 'Start observing with the starter policy', 'sekisho' ), 'observe', array(), '', 'button button-primary' );
					if ( $revisions ) {
						$last = end( $revisions );
						echo ' ' . self::action_button( sprintf( /* translators: %d: revision id. */ __( 'Observe revision %d again', 'sekisho' ), $last['id'] ), 'observe', array( 'rev' => $last['id'] ) );
					}
				} elseif ( Workflow::STAGE_OBSERVE === $stage ) {
					if ( $admins_only ) {
						echo '<p>' . esc_html__( 'While logged in, use the site in this browser as a visitor would: open the front page, a post, a search; send the contact form; put something in the cart and go through the checkout. A form or a payment script is only reported when it is used. Then review the reported sources (allow, ignore or fix). Before enforcing, run the self-check below: it reads the pages as a visitor and lists what they load that the policy does not allow, such as analytics that is left out for logged-in administrators.', 'sekisho' ) . '</p>';
						echo '<a class="button" href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Visit the site', 'sekisho' ) . '</a> ';
					} else {
						echo '<p>' . esc_html__( 'Review the reported sources (allow, ignore or fix). When nothing new has appeared for a while, enforce the candidate.', 'sekisho' ) . '</p>';
					}
					echo '<a class="button" href="' . esc_url( self::url( 'reports' ) ) . '">' . esc_html__( 'Review sources', 'sekisho' ) . '</a> ';
					echo self::action_button( __( 'Enforce the candidate', 'sekisho' ), 'enforce', array(), $admins_only ? __( 'Enforce the candidate policy? Browsers will block what it does not allow, for every visitor. Reports come from administrators only: what a script loads after the page is there (for example through a tag manager) is not found by the self-check, and you will not see it blocked for visitors. Turn on reports from visitors for a while to see it.', 'sekisho' ) : __( 'Enforce the candidate policy? Browsers will block what it does not allow, for every visitor.', 'sekisho' ), 'button button-primary' );
				} elseif ( Workflow::STAGE_ENFORCE === $stage ) {
					echo '<p>' . esc_html__( 'Adding a source applies at once. Removing a source or adding a directive goes into the candidate slot for a trial first.', 'sekisho' ) . '</p>';
					echo self::action_button( __( 'Back to Observe', 'sekisho' ), 'back_to_observe', array(), __( 'Stop blocking and only report again?', 'sekisho' ) );
				} else {
					echo '<p>' . esc_html__( 'A tightened candidate is being tried in Report-Only mode. Check the reports, then promote or discard it.', 'sekisho' ) . '</p>';
					echo self::action_button( __( 'Promote the candidate', 'sekisho' ), 'promote', array(), __( 'Replace the enforced policy with the candidate?', 'sekisho' ), 'button button-primary' ) . ' ';
					echo self::action_button( __( 'Discard the candidate', 'sekisho' ), 'discard', array(), __( 'Discard the candidate? The enforced policy stays.', 'sekisho' ) ) . ' ';
					echo self::action_button( __( 'Back to Observe', 'sekisho' ), 'back_to_observe', array(), __( 'Stop blocking and only report again?', 'sekisho' ) );
				}
				// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			</div>
		</div>

		<?php if ( 'plugin' === $state['mode'] ) : ?>
			<div class="sekisho-card">
				<h2><?php esc_html_e( 'Reports from visitors', 'sekisho' ); ?>: <?php echo $admins_only ? esc_html__( 'Off', 'sekisho' ) : esc_html__( 'On', 'sekisho' ); ?></h2>
				<p><?php esc_html_e( 'By default only logged-in administrators\' browsers report, with a key in the report address, so nobody else can send reports and visitors cause no extra requests. You see what the pages you open load.', 'sekisho' ); ?></p>
				<p><?php esc_html_e( 'With reports from visitors you also see pages you did not open, sources that only load for logged-out visitors, what scripts load after the page is there, and what an enforced policy blocks for them. The price: browsers send these reports without authentication, so anyone can send forged ones. They cannot change the policy and the table stays limited, but they can fill the review list with names that do not exist, crowd out real new sources, and switch collection off for an hour at a time. On a busy site every report is also one more request to WordPress. So they are on for a limited time and then switch off by themselves.', 'sekisho' ); ?></p>
				<?php
				$until = (int) $state['visitors_until'];
				if ( ! $admins_only && $until ) {
					/* translators: 1: date and time, 2: time left, for example "5 hours". */
					echo '<p><strong>' . esc_html( sprintf( __( 'On until %1$s (%2$s left). Then only administrators\' browsers report again.', 'sekisho' ), self::date( $until ), human_time_diff( time(), $until ) ) ) . '</strong></p>';
				}
				?>
				<p>
					<label for="sekisho-visitor-hours" class="screen-reader-text"><?php esc_html_e( 'How long', 'sekisho' ); ?></label>
					<select id="sekisho-visitor-hours">
						<option value="24"><?php esc_html_e( '24 hours', 'sekisho' ); ?></option>
						<option value="72"><?php esc_html_e( '3 days', 'sekisho' ); ?></option>
						<option value="168"><?php esc_html_e( '7 days', 'sekisho' ); ?></option>
					</select>
					<?php
					// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
					if ( $admins_only ) {
						echo self::action_button( __( 'Also collect reports from visitors', 'sekisho' ), 'open', array( 'hours-from' => 'sekisho-visitor-hours' ), __( 'Collect reports from every visitor for this time? Anyone can then send reports, also forged ones.', 'sekisho' ) );
						echo ' ' . self::action_button( __( 'Make a new key', 'sekisho' ), 'new_key', array(), __( 'Replace the key in the report address? Do this when the response headers of a page were shown to someone else. Reports that carry the old key are dropped.', 'sekisho' ) );
					} else {
						echo self::action_button( __( 'Start the time again', 'sekisho' ), 'open', array( 'hours-from' => 'sekisho-visitor-hours' ) );
						echo ' ' . self::action_button( __( 'Administrators only again', 'sekisho' ), 'restrict', array(), __( 'Stop collecting reports from visitors? Only logged-in administrators\' browsers will report.', 'sekisho' ) );
					}
					// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
				</p>
			</div>
		<?php endif; ?>

		<?php if ( $readiness ) : ?>
			<div class="sekisho-card">
				<h2><?php esc_html_e( 'Readiness', 'sekisho' ); ?></h2>
				<p><?php esc_html_e( 'Suggested before enforcing: at least 7 days of observation, 3 days without a new source, and a decision for every source. This is advice, not a gate.', 'sekisho' ); ?></p>
				<table class="widefat striped sekisho-kv">
					<tbody>
						<tr><th scope="row"><?php esc_html_e( 'Days observed', 'sekisho' ); ?></th><td><?php echo esc_html( number_format_i18n( $readiness['days_observed'] ) ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Reports against the policies in use', 'sekisho' ); ?></th><td><?php echo esc_html( number_format_i18n( $readiness['total_reports'] ) ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Days since a new source appeared', 'sekisho' ); ?></th><td><?php echo esc_html( number_format_i18n( $readiness['quiet_days'] ) ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Sources without a decision', 'sekisho' ); ?></th><td><?php echo esc_html( number_format_i18n( $readiness['undecided'] ) ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Suggestion', 'sekisho' ); ?></th><td><?php echo $readiness['ready'] ? '<span class="sekisho-status sekisho-good">' . esc_html__( 'Looks ready', 'sekisho' ) . '</span>' : '<span class="sekisho-status sekisho-recommended">' . esc_html__( 'Keep observing', 'sekisho' ) . '</span>'; ?></td></tr>
					</tbody>
				</table>
			</div>
		<?php endif; ?>

		<div class="sekisho-card">
			<h2><?php esc_html_e( 'Self-check', 'sekisho' ); ?></h2>
			<p><?php esc_html_e( 'Requests the front page and the pages listed in Settings as a visitor, twice each (the second response is the one a page cache serves), and checks that the header is there, with the current revision, and that nothing else sends a policy. It also reads the HTML and lists what the page loads that the policy does not allow.', 'sekisho' ); ?></p>
			<?php if ( $admins_only && Workflow::STAGE_OFF !== $stage ) : ?>
				<p><?php esc_html_e( 'This check is not logged in, so it sees what a visitor receives: the enforced policy without a report address, and no Report-Only policy.', 'sekisho' ); ?></p>
			<?php endif; ?>
			<?php self::render_check( $check ); ?>
			<p><button type="button" class="button" data-sekisho-check><?php esc_html_e( 'Run the self-check', 'sekisho' ); ?></button></p>
		</div>

		<div class="sekisho-card">
			<h2><?php esc_html_e( 'Pause and stop', 'sekisho' ); ?></h2>
			<p>
				<?php
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
				echo $state['paused'] || (int) $state['flood_until'] > time()
					? self::action_button( __( 'Resume collection', 'sekisho' ), 'resume' )
					: self::action_button( __( 'Pause collection', 'sekisho' ), 'pause' );
				if ( Workflow::STAGE_OFF !== $stage ) {
					echo ' ' . self::action_button( __( 'Stop sending', 'sekisho' ), 'off', array(), __( 'Stop sending the policy? Both slots are emptied; revisions stay.', 'sekisho' ), 'button button-link-delete' );
				}
				// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			</p>
			<p class="description"><?php esc_html_e( 'If the site breaks and this screen cannot help: add define( \'SEKISHO_DISABLE\', true ); to wp-config.php, or run wp sekisho off. The policy is never sent on admin screens.', 'sekisho' ); ?></p>
			<?php if ( 'server' === $state['mode'] ) : ?>
				<p class="description"><?php esc_html_e( 'In Server mode Sekisho cannot remove the header: delete the lines between # BEGIN Sekisho and # END Sekisho (Apache), or the add_header lines (nginx), from the server configuration.', 'sekisho' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Self-check result.
	 *
	 * @param array|null $check Result.
	 * @return void
	 */
	private static function render_check( $check ) {
		if ( ! $check ) {
			echo '<p>' . esc_html__( 'Not run yet.', 'sekisho' ) . '</p>';
			return;
		}
		$status = array(
			'good'        => __( 'Good', 'sekisho' ),
			'recommended' => __( 'Needs attention', 'sekisho' ),
			'critical'    => __( 'Problem', 'sekisho' ),
		);
		/* translators: %s: date and time. */
		echo '<p>' . esc_html( sprintf( __( 'Last run: %s', 'sekisho' ), self::date( $check['time'] ) ) ) . '</p><ul class="sekisho-check">';
		foreach ( $check['items'] as $item ) {
			printf(
				'<li><span class="sekisho-status sekisho-%1$s">%2$s</span> %5$s<strong>%3$s</strong>: %4$s</li>',
				esc_attr( $item['status'] ),
				esc_html( $status[ $item['status'] ] ),
				esc_html( $item['label'] ),
				esc_html( $item['message'] ),
				isset( $item['page'] ) ? '<code>' . esc_html( $item['page'] ) . '</code> ' : ''
			);
		}
		echo '</ul>';
	}

	/**
	 * Reports tab.
	 *
	 * @return void
	 */
	private static function render_reports() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$filters = array(
			'directive' => isset( $_GET['directive'] ) ? sanitize_text_field( wp_unslash( $_GET['directive'] ) ) : '',
			'decision'  => isset( $_GET['decision'] ) ? sanitize_key( wp_unslash( $_GET['decision'] ) ) : 'any',
			'status'    => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'any',
			'unknown'   => ! empty( $_GET['unknown'] ),
			'noise'     => ! empty( $_GET['noise'] ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $filters['directive'], Policy::known_directives(), true ) ) {
			$filters['directive'] = '';
		}
		if ( ! in_array( $filters['decision'], array( 'any', 'none', 'allow', 'ignore', 'fix' ), true ) ) {
			$filters['decision'] = 'any';
		}
		if ( ! in_array( $filters['status'], array( 'any', 'blocked', 'reported' ), true ) ) {
			$filters['status'] = 'any';
		}

		if ( ! Report_Store::table_exists() ) {
			self::notice( 'error', __( 'The report table is missing. Deactivate and activate Sekisho to create it.', 'sekisho' ) );
			return;
		}
		$reviewer = new Reviewer();
		$result   = $reviewer->sources( $filters );
		if ( 'any' === $filters['decision'] ) {
			// Sources marked "fix" have their own list below.
			$result['items'] = array_values(
				array_filter(
					$result['items'],
					static function ( $item ) {
						return ! $item['decision'] || 'fix' !== $item['decision']['decision'];
					}
				)
			);
		}
		$store = Report_Store::status();
		if ( $store['full'] ) {
			/* translators: %d: row limit. */
			self::notice( 'warning', sprintf( __( 'The report table is full (%d rows). Sources already seen are still counted; a new source only replaces a row that was reported once and not for a day. Decide on sources, wait for old revisions to be pruned, or raise the limit in Settings.', 'sekisho' ), Report_Store::row_limit() ) );
		}
		if ( $store['limited'] && time() - (int) $store['limited'] < DAY_IN_SECONDS ) {
			/* translators: 1: number of rows, 2: time. */
			self::notice( 'warning', sprintf( __( 'New sources arrived faster than %1$s a minute (last at %2$s), so some were not recorded. A real source is reported again by the next visitor; many unknown names at once are usually forged reports.', 'sekisho' ), number_format_i18n( Report_Store::new_rows_per_minute() ), self::date( (int) $store['limited'] ) ) );
		}
		if ( Workflow::AUDIENCE_ADMINS === Workflow::audience() && 'plugin' === Workflow::state()['mode'] ) {
			self::notice( 'info', __( 'Reports are collected from logged-in administrators only, so these come from the pages you and other administrators opened. That says who sent the report, not that the source is wanted: a comment or a post by someone else can make a page load anything. Decide on the source and its label. Sekisho never allows anything by itself.', 'sekisho' ) );
		} else {
			self::notice( 'info', __( 'Reports are sent by browsers without authentication: anyone can send one that names any domain, and counts can be inflated. Decide on the source and its label, not on the count. Sekisho never allows anything by itself.', 'sekisho' ) );
		}
		?>
		<form method="get" class="sekisho-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
			<input type="hidden" name="tab" value="reports" />
			<label><?php esc_html_e( 'Directive', 'sekisho' ); ?>
				<select name="directive">
					<option value=""><?php esc_html_e( 'All', 'sekisho' ); ?></option>
					<?php foreach ( Policy::FETCH_DIRECTIVES as $directive ) : ?>
						<option value="<?php echo esc_attr( $directive ); ?>" <?php selected( $filters['directive'], $directive ); ?>><?php echo esc_html( $directive ); ?></option>
					<?php endforeach; ?>
					<?php foreach ( Policy::DOCUMENT_DIRECTIVES as $directive ) : ?>
						<option value="<?php echo esc_attr( $directive ); ?>" <?php selected( $filters['directive'], $directive ); ?>><?php echo esc_html( $directive ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Decision', 'sekisho' ); ?>
				<select name="decision">
					<?php
					$options = array(
						'any'    => __( 'Any', 'sekisho' ),
						'none'   => __( 'Undecided', 'sekisho' ),
						'allow'  => __( 'Allowed', 'sekisho' ),
						'ignore' => __( 'Ignored', 'sekisho' ),
						'fix'    => __( 'To fix', 'sekisho' ),
					);
					foreach ( $options as $value => $label ) {
						printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $value ), selected( $filters['decision'], $value, false ), esc_html( $label ) );
					}
					?>
				</select>
			</label>
			<label><?php esc_html_e( 'Status', 'sekisho' ); ?>
				<select name="status">
					<option value="any" <?php selected( $filters['status'], 'any' ); ?>><?php esc_html_e( 'Any', 'sekisho' ); ?></option>
					<option value="blocked" <?php selected( $filters['status'], 'blocked' ); ?>><?php esc_html_e( 'Blocked for visitors', 'sekisho' ); ?></option>
					<option value="reported" <?php selected( $filters['status'], 'reported' ); ?>><?php esc_html_e( 'Reported only', 'sekisho' ); ?></option>
				</select>
			</label>
			<label><input type="checkbox" name="unknown" value="1" <?php checked( $filters['unknown'] ); ?> /> <?php esc_html_e( 'Unknown only', 'sekisho' ); ?></label>
			<label><input type="checkbox" name="noise" value="1" <?php checked( $filters['noise'] ); ?> /> <?php esc_html_e( 'Show noise and ignored', 'sekisho' ); ?></label>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'sekisho' ); ?></button>
		</form>

		<h2><?php esc_html_e( 'Sources to review', 'sekisho' ); ?></h2>
		<?php
		if ( ! Workflow::slot_revisions() ) {
			echo '<p>' . esc_html__( 'No policy is in use, so nothing is reported. Start observing on the Overview tab.', 'sekisho' ) . '</p>';
		} elseif ( ! $result['items'] ) {
			echo '<p>' . esc_html__( 'No sources match. Reports appear here as visitors open pages.', 'sekisho' ) . '</p>';
		} else {
			self::render_sources_table( $result['items'], $reviewer, true, 'current' );
		}
		if ( $result['hidden'] ) {
			/* translators: %d: number of sources. */
			echo '<p class="description">' . esc_html( sprintf( _n( '%d source is hidden by the filters (noise and ignored sources are hidden by default; they are still counted).', '%d sources are hidden by the filters (noise and ignored sources are hidden by default; they are still counted).', $result['hidden'], 'sekisho' ), $result['hidden'] ) ) . '</p>';
		}

		$fix = $reviewer->to_fix();
		echo '<h2>' . esc_html__( 'To fix', 'sekisho' ) . '</h2>';
		if ( $fix ) {
			echo '<p class="description">' . esc_html__( 'Sources marked "fix" stay here until no report has arrived for 7 days.', 'sekisho' ) . '</p>';
			self::render_sources_table( $fix, $reviewer, false, 'fix' );
		} else {
			echo '<p>' . esc_html__( 'Nothing to fix.', 'sekisho' ) . '</p>';
		}

		$older = $reviewer->older();
		?>
		<details class="sekisho-older">
			<summary><?php echo esc_html( sprintf( /* translators: %d: number of sources. */ __( 'Older policies (%d sources)', 'sekisho' ), count( $older ) ) ); ?></summary>
			<p class="description"><?php esc_html_e( 'Reports against revisions that are no longer in a slot, mostly from pages kept by a cache or the browser. Decisions are per directive and source, so you can also decide here. Rows are deleted 30 days after they were last seen (see Settings).', 'sekisho' ); ?></p>
			<?php
			if ( $older ) {
				self::render_sources_table( $older, $reviewer, true, 'older' );
			}
			?>
		</details>
		<?php
	}

	/**
	 * Table of sources.
	 *
	 * @param array    $items    Items.
	 * @param Reviewer $reviewer Reviewer.
	 * @param bool     $actions  Show decision controls.
	 * @param string   $which    Which list: current, fix or older.
	 * @return void
	 */
	private static function render_sources_table( array $items, Reviewer $reviewer, $actions, $which ) {
		$decision_labels = array(
			'allow'  => __( 'Allowed', 'sekisho' ),
			'ignore' => __( 'Ignored', 'sekisho' ),
			'fix'    => __( 'To fix', 'sekisho' ),
		);
		?>
		<table class="widefat striped sekisho-sources" data-list="<?php echo esc_attr( $which ); ?>">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Source', 'sekisho' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Directive', 'sekisho' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Reports', 'sekisho' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Seen', 'sekisho' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Pages and source file', 'sekisho' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'sekisho' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Decision', 'sekisho' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $items as $item ) : ?>
				<tr>
					<td>
						<code class="sekisho-source"><?php echo esc_html( $item['source'] ); ?></code>
						<div class="sekisho-labels">
							<?php
							foreach ( $item['catalog'] as $service ) {
								echo '<span class="sekisho-label sekisho-label-catalog">' . esc_html( $service['label'] ) . '</span> ';
							}
							foreach ( $item['attribution'] as $component ) {
								$kinds = array(
									'plugin' => __( 'Plugin', 'sekisho' ),
									'theme'  => __( 'Theme', 'sekisho' ),
									'core'   => __( 'Core', 'sekisho' ),
								);
								echo '<span class="sekisho-label sekisho-label-attribution">' . esc_html( $kinds[ $component['type'] ] . ': ' . $component['name'] ) . '</span> ';
							}
							if ( $item['noise'] ) {
								echo '<span class="sekisho-label sekisho-label-noise">' . esc_html__( 'Noise', 'sekisho' ) . ': ' . esc_html( $item['noise']['label'] ) . '</span> ';
							}
							if ( $item['unknown'] ) {
								echo '<span class="sekisho-label sekisho-label-unknown">' . esc_html__( 'Unknown', 'sekisho' ) . '</span>';
							}
							?>
						</div>
						<?php if ( $item['hints'] ) : ?>
							<ul class="sekisho-hints">
								<?php foreach ( $item['hints'] as $hint ) : ?>
									<li><?php echo esc_html( $hint['message'] ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( '' !== $item['sample'] ) : ?>
							<div class="sekisho-sample"><?php esc_html_e( 'Sample:', 'sekisho' ); ?> <code><?php echo esc_html( $item['sample'] ); ?></code></div>
						<?php endif; ?>
					</td>
					<td><code><?php echo esc_html( $item['directive'] ); ?></code>
						<?php
						$raw = array_diff( $item['directives'], array( $item['directive'] ) );
						if ( $raw ) {
							echo '<br /><small>' . esc_html( implode( ', ', $raw ) ) . '</small>';
						}
						?>
					</td>
					<td><?php echo esc_html( number_format_i18n( $item['hits'] ) ); ?></td>
					<td>
						<?php
						/* translators: %s: date and time. */
						echo esc_html( sprintf( __( 'First: %s', 'sekisho' ), self::date( $item['first_seen'] ) ) ) . '<br />';
						/* translators: %s: date and time. */
						echo esc_html( sprintf( __( 'Last: %s', 'sekisho' ), self::date( $item['last_seen'] ) ) );
						?>
					</td>
					<td>
						<?php
						/* translators: %s: page path. */
						echo esc_html( sprintf( __( 'First page: %s', 'sekisho' ), $item['first_page'] ) ) . '<br />';
						/* translators: %s: page path. */
						echo esc_html( sprintf( __( 'Latest page: %s', 'sekisho' ), $item['last_page'] ) );
						foreach ( array_slice( $item['source_files'], 0, 3 ) as $file ) {
							echo '<br /><small>' . esc_html__( 'File:', 'sekisho' ) . ' <code>' . esc_html( $file ) . '</code></small>';
						}
						if ( $item['browsers'] ) {
							echo '<br /><small>' . esc_html__( 'Browsers:', 'sekisho' ) . ' ' . esc_html( implode( ', ', $item['browsers'] ) ) . '</small>';
						}
						?>
					</td>
					<td>
						<?php
						if ( $item['blocked'] ) {
							echo '<span class="sekisho-status sekisho-critical">' . esc_html__( 'Blocked for visitors', 'sekisho' ) . '</span><br />';
						}
						if ( $item['reported'] ) {
							echo '<span class="sekisho-status sekisho-info">' . esc_html__( 'Reported only', 'sekisho' ) . '</span><br />';
						}
						if ( ! empty( $item['carried'] ) ) {
							echo '<span class="sekisho-status">' . esc_html__( 'Earlier revision', 'sekisho' ) . '</span><br /><small>' . esc_html__( 'Not reported against the current policy yet.', 'sekisho' ) . '</small><br />';
						}
						if ( $item['logged_in'] && ! $item['visitors'] ) {
							echo '<small>' . esc_html__( 'Logged-in users only', 'sekisho' ) . '</small>';
						}
						?>
					</td>
					<td>
						<?php if ( $item['decision'] ) : ?>
							<span class="sekisho-decision sekisho-decision-<?php echo esc_attr( $item['decision']['decision'] ); ?>"><?php echo esc_html( $decision_labels[ $item['decision']['decision'] ] ); ?></span>
							<?php if ( '' !== $item['decision']['note'] ) : ?>
								<br /><small><?php echo esc_html( $item['decision']['note'] ); ?></small>
							<?php endif; ?>
						<?php endif; ?>
						<?php if ( $actions ) : ?>
							<div class="sekisho-decide" data-directive="<?php echo esc_attr( $item['directive'] ); ?>" data-source="<?php echo esc_attr( $item['source'] ); ?>">
								<label class="screen-reader-text" for="sekisho-note-<?php echo esc_attr( md5( $item['key'] ) ); ?>"><?php esc_html_e( 'Note', 'sekisho' ); ?></label>
								<input type="text" class="sekisho-note" id="sekisho-note-<?php echo esc_attr( md5( $item['key'] ) ); ?>" placeholder="<?php esc_attr_e( 'Note (why)', 'sekisho' ); ?>" />
								<?php if ( null !== $item['expression'] ) : ?>
									<button type="button" class="button button-small" data-decision="allow">
										<?php
										/* translators: %s: source expression. */
										echo esc_html( sprintf( __( 'Allow %s', 'sekisho' ), $item['expression'] ) );
										?>
									</button>
								<?php endif; ?>
								<?php
								foreach ( $item['catalog'] as $service ) {
									$missing = $reviewer->catalog()->missing( $service['id'] );
									$count   = 0;
									foreach ( $missing as $which ) {
										$count += count( $which );
									}
									printf(
										'<button type="button" class="button button-small" data-decision="allow" data-bundle="%1$s" title="%2$s">%3$s</button>',
										esc_attr( $service['id'] ),
										esc_attr( self::bundle_summary( $missing ) ),
										/* translators: 1: service name, 2: number of sources. */
										esc_html( sprintf( __( 'Allow %1$s (%2$d sources)', 'sekisho' ), $service['label'], $count ) )
									);
								}
								?>
								<button type="button" class="button button-small" data-decision="ignore"><?php esc_html_e( 'Ignore', 'sekisho' ); ?></button>
								<button type="button" class="button button-small" data-decision="fix"><?php esc_html_e( 'Fix', 'sekisho' ); ?></button>
								<?php if ( $item['decision'] ) : ?>
									<button type="button" class="button button-small button-link" data-decision="none"><?php esc_html_e( 'Clear decision', 'sekisho' ); ?></button>
								<?php endif; ?>
							</div>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Text listing the sources of a bundle.
	 *
	 * @param array $missing Directive => sources.
	 * @return string
	 */
	private static function bundle_summary( array $missing ) {
		$parts = array();
		foreach ( $missing as $directive => $sources ) {
			$parts[] = $directive . ' ' . implode( ' ', $sources );
		}
		return implode( '; ', $parts );
	}

	/**
	 * Policy tab.
	 *
	 * @return void
	 */
	private static function render_policy() {
		$working    = Workflow::working_policy();
		$policy     = $working['policy'];
		$validation = Workflow::validate( $policy );
		$serializer = new Policy_Serializer();
		$stage      = Workflow::stage();
		$state      = Workflow::state();
		$warn_by    = array();
		foreach ( $validation['warnings'] as $warning ) {
			$warn_by[ $warning['directive'] . '|' . $warning['source'] ][] = $warning['message'];
		}

		$where = array(
			Workflow::STAGE_OFF     => __( 'No policy is in use. Saving stores a new revision; start observing it from the Overview tab.', 'sekisho' ),
			Workflow::STAGE_OBSERVE => __( 'Saving creates a new candidate revision (Report-Only).', 'sekisho' ),
			Workflow::STAGE_ENFORCE => __( 'Saving a change that only adds sources creates a new enforced revision at once. A change that removes a source or adds a directive goes into the candidate slot for a trial.', 'sekisho' ),
			Workflow::STAGE_TRIAL   => __( 'You are editing the trial candidate. Saving creates a new candidate revision.', 'sekisho' ),
		);
		?>
		<div class="notice notice-info inline sekisho-limitation">
			<p><strong><?php esc_html_e( 'What this policy protects, and what it does not', 'sekisho' ); ?></strong></p>
			<p><?php esc_html_e( 'The policy keeps \'unsafe-inline\' in script-src and style-src, because WordPress, themes and plugins print inline scripts and styles everywhere. So it does not stop injected inline scripts. It does block and report scripts, frames, connections, fonts and images from origins nobody approved, restricts base-uri, form-action, frame-ancestors and object-src, and keeps a record of what the site loads.', 'sekisho' ); ?></p>
		</div>

		<div class="sekisho-card">
			<h2>
				<?php
				if ( $working['rev'] ) {
					/* translators: %d: revision id. */
					echo esc_html( sprintf( __( 'Editing revision %d', 'sekisho' ), $working['rev'] ) );
				} else {
					esc_html_e( 'Editing the starter policy', 'sekisho' );
				}
				if ( (int) $state['candidate'] === $working['rev'] && $working['rev'] ) {
					echo ' <span class="sekisho-tag">' . esc_html__( 'candidate', 'sekisho' ) . '</span>';
				} elseif ( (int) $state['enforced'] === $working['rev'] && $working['rev'] ) {
					echo ' <span class="sekisho-tag">' . esc_html__( 'enforced', 'sekisho' ) . '</span>';
				}
				?>
			</h2>
			<p><?php echo esc_html( $where[ $stage ] ); ?></p>

			<div class="sekisho-editor" data-rev="<?php echo esc_attr( (string) $working['rev'] ); ?>">
				<p class="sekisho-view-switch">
					<button type="button" class="button" data-sekisho-view="structured" aria-pressed="true"><?php esc_html_e( 'Directives', 'sekisho' ); ?></button>
					<button type="button" class="button" data-sekisho-view="raw" aria-pressed="false"><?php esc_html_e( 'Raw text', 'sekisho' ); ?></button>
				</p>

				<div class="sekisho-structured">
					<?php foreach ( $policy->to_array() as $directive => $sources ) : ?>
						<fieldset class="sekisho-directive" data-directive="<?php echo esc_attr( $directive ); ?>">
							<legend>
								<code><?php echo esc_html( $directive ); ?></code>
								<button type="button" class="button-link button-link-delete sekisho-remove-directive"><?php esc_html_e( 'Remove directive', 'sekisho' ); ?></button>
							</legend>
							<?php if ( in_array( $directive, Policy::VALUELESS_DIRECTIVES, true ) ) : ?>
								<p class="description"><?php esc_html_e( 'Takes no sources. Takes effect only in the enforced slot; browsers ignore it in Report-Only mode.', 'sekisho' ); ?></p>
							<?php else : ?>
								<table class="widefat sekisho-source-list">
									<thead><tr><th scope="col"><?php esc_html_e( 'Source', 'sekisho' ); ?></th><th scope="col"><?php esc_html_e( 'Note (why it is there)', 'sekisho' ); ?></th><th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'sekisho' ); ?></span></th></tr></thead>
									<tbody>
										<?php foreach ( $sources as $source ) : ?>
											<?php $key = $directive . '|' . $source['value']; ?>
											<tr class="sekisho-source-row">
												<td>
													<input type="text" class="sekisho-source-value code" value="<?php echo esc_attr( $source['value'] ); ?>" aria-label="<?php esc_attr_e( 'Source', 'sekisho' ); ?>" />
													<?php if ( "'unsafe-inline'" === strtolower( $source['value'] ) ) : ?>
														<br /><small><?php esc_html_e( 'Inline code is allowed: this policy does not stop injected inline scripts.', 'sekisho' ); ?></small>
													<?php endif; ?>
													<?php foreach ( isset( $warn_by[ $key ] ) ? $warn_by[ $key ] : array() as $message ) : ?>
														<br /><span class="sekisho-status sekisho-recommended"><?php esc_html_e( 'Warning', 'sekisho' ); ?></span> <small><?php echo esc_html( $message ); ?></small>
													<?php endforeach; ?>
													<?php if ( $source['time'] ) : ?>
														<br /><small class="sekisho-meta">
															<?php
															$user = $source['user'] ? get_userdata( $source['user'] ) : false;
															/* translators: 1: user name, 2: date. */
															echo esc_html( sprintf( __( 'Added by %1$s, %2$s', 'sekisho' ), $user ? $user->display_name : '-', self::date( $source['time'] ) ) );
															?>
														</small>
													<?php endif; ?>
												</td>
												<td><input type="text" class="sekisho-source-note regular-text" value="<?php echo esc_attr( $source['note'] ); ?>" aria-label="<?php esc_attr_e( 'Note', 'sekisho' ); ?>" /></td>
												<td><button type="button" class="button-link button-link-delete sekisho-remove-source"><?php esc_html_e( 'Remove', 'sekisho' ); ?></button></td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
								<p><button type="button" class="button button-small sekisho-add-source"><?php esc_html_e( 'Add source', 'sekisho' ); ?></button></p>
							<?php endif; ?>
						</fieldset>
					<?php endforeach; ?>
					<p>
						<label for="sekisho-add-directive"><?php esc_html_e( 'Add a directive', 'sekisho' ); ?></label>
						<select id="sekisho-add-directive">
							<?php foreach ( Policy::known_directives() as $directive ) : ?>
								<?php if ( ! $policy->has( $directive ) ) : ?>
									<option value="<?php echo esc_attr( $directive ); ?>"><?php echo esc_html( $directive ); ?></option>
								<?php endif; ?>
							<?php endforeach; ?>
						</select>
						<button type="button" class="button" id="sekisho-add-directive-button"><?php esc_html_e( 'Add', 'sekisho' ); ?></button>
					</p>
				</div>

				<div class="sekisho-raw" hidden>
					<label for="sekisho-raw-text"><?php esc_html_e( 'One directive per line. report-uri and report-to are added by Sekisho and dropped here. Notes of unchanged sources are kept; new sources get the revision note.', 'sekisho' ); ?></label>
					<textarea id="sekisho-raw-text" class="large-text code" rows="14"><?php echo esc_textarea( $serializer->to_text( $policy ) ); ?></textarea>
				</div>

				<p>
					<label for="sekisho-revision-note"><?php esc_html_e( 'Revision note (why this change)', 'sekisho' ); ?></label><br />
					<input type="text" id="sekisho-revision-note" class="large-text" />
				</p>
				<p>
					<button type="button" class="button button-primary" id="sekisho-save-policy"><?php esc_html_e( 'Save as a new revision', 'sekisho' ); ?></button>
					<?php if ( Workflow::STAGE_ENFORCE === $stage ) : ?>
						<label><input type="checkbox" id="sekisho-trial-first" /> <?php esc_html_e( 'Try it in the candidate slot first, even if it only adds sources', 'sekisho' ); ?></label>
					<?php endif; ?>
				</p>
				<div class="sekisho-errors" role="alert"></div>
			</div>

			<h3><?php esc_html_e( 'Header value', 'sekisho' ); ?></h3>
			<pre class="sekisho-code"><?php echo esc_html( $serializer->serialize( $policy ) ); ?></pre>
		</div>

		<?php self::render_revisions(); ?>
		<?php
	}

	/**
	 * Revisions list with diff and roll back.
	 *
	 * @return void
	 */
	private static function render_revisions() {
		$revisions = Rest_Controller::revisions_data();
		$kinds     = array(
			'start'    => __( 'Started', 'sekisho' ),
			'edit'     => __( 'Edited', 'sekisho' ),
			'allow'    => __( 'Allowed', 'sekisho' ),
			'import'   => __( 'Imported', 'sekisho' ),
			'rollback' => __( 'Rolled back', 'sekisho' ),
		);
		?>
		<div class="sekisho-card">
			<h2><?php esc_html_e( 'Revisions', 'sekisho' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Every change is a new revision. The last 20 are kept (revisions in a slot are always kept). Any of them can be put back into a slot.', 'sekisho' ); ?></p>
			<?php if ( ! $revisions ) : ?>
				<p><?php esc_html_e( 'No revisions yet.', 'sekisho' ); ?></p>
			<?php else : ?>
				<p class="sekisho-diff-controls">
					<label><?php esc_html_e( 'Compare', 'sekisho' ); ?>
						<select id="sekisho-diff-from">
							<?php foreach ( $revisions as $i => $revision ) : ?>
								<option value="<?php echo esc_attr( (string) $revision['id'] ); ?>" <?php selected( 1, $i ); ?>><?php echo esc_html( (string) $revision['id'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label><?php esc_html_e( 'with', 'sekisho' ); ?>
						<select id="sekisho-diff-to">
							<?php foreach ( $revisions as $i => $revision ) : ?>
								<option value="<?php echo esc_attr( (string) $revision['id'] ); ?>" <?php selected( 0, $i ); ?>><?php echo esc_html( (string) $revision['id'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<button type="button" class="button" id="sekisho-diff-button"><?php esc_html_e( 'Show diff', 'sekisho' ); ?></button>
				</p>
				<div id="sekisho-diff-output" aria-live="polite"></div>
				<table class="widefat striped sekisho-revisions">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Revision', 'sekisho' ); ?></th>
							<th scope="col"><?php esc_html_e( 'When and who', 'sekisho' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Note', 'sekisho' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Slot', 'sekisho' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Put back into a slot', 'sekisho' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $revisions as $revision ) : ?>
							<tr>
								<td><?php echo esc_html( (string) $revision['id'] ); ?> <small><?php echo esc_html( isset( $kinds[ $revision['kind'] ] ) ? $kinds[ $revision['kind'] ] : $revision['kind'] ); ?></small></td>
								<td><?php echo esc_html( self::date( $revision['time'] ) ); ?><br /><small><?php echo esc_html( $revision['user'] ); ?></small></td>
								<td>
									<?php echo esc_html( $revision['note'] ); ?>
									<?php if ( $revision['warnings'] ) : ?>
										<br /><span class="sekisho-status sekisho-recommended">
										<?php
										/* translators: %d: number of warnings. */
										echo esc_html( sprintf( _n( '%d warning', '%d warnings', count( $revision['warnings'] ), 'sekisho' ), count( $revision['warnings'] ) ) );
										?>
										</span>
									<?php endif; ?>
								</td>
								<td>
									<?php
									foreach ( $revision['slots'] as $slot ) {
										echo '<span class="sekisho-tag">' . esc_html( Workflow::SLOT_ENFORCED === $slot ? __( 'enforced', 'sekisho' ) : __( 'candidate', 'sekisho' ) ) . '</span> ';
									}
									?>
								</td>
								<td>
									<?php
									// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
									if ( ! in_array( Workflow::SLOT_ENFORCED, $revision['slots'], true ) ) {
										echo self::action_button(
											__( 'Enforce', 'sekisho' ),
											'rollback',
											array(
												'rev'  => $revision['id'],
												'slot' => 'enforced',
											),
											/* translators: %d: revision id. */
											sprintf( __( 'Put revision %d into the enforced slot? It blocks for every visitor at once.', 'sekisho' ), $revision['id'] ),
											'button button-small'
										) . ' ';
									}
									if ( ! in_array( Workflow::SLOT_CANDIDATE, $revision['slots'], true ) ) {
										echo self::action_button(
											__( 'Candidate', 'sekisho' ),
											'rollback',
											array(
												'rev'  => $revision['id'],
												'slot' => 'candidate',
											),
											'',
											'button button-small'
										);
									}
									// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Export tab.
	 *
	 * @return void
	 */
	private static function render_export() {
		$state = Workflow::state();
		$slots = array();
		if ( $state['enforced'] ) {
			/* translators: %d: revision id. */
			$slots['enforced'] = sprintf( __( 'Enforced (revision %d)', 'sekisho' ), $state['enforced'] );
		}
		if ( $state['candidate'] ) {
			/* translators: %d: revision id. */
			$slots['candidate'] = sprintf( __( 'Candidate, Report-Only (revision %d)', 'sekisho' ), $state['candidate'] );
		}
		?>
		<div class="sekisho-card">
			<h2><?php esc_html_e( 'Export', 'sekisho' ); ?></h2>
			<p><?php esc_html_e( 'Copy the policy into the web server configuration. With the reporting directives, Sekisho keeps receiving reports (Server mode). Without them, the header stays in the server configuration and Sekisho can be deactivated and removed.', 'sekisho' ); ?></p>
			<?php if ( $slots && Workflow::AUDIENCE_ADMINS === Workflow::audience( $state ) && 'plugin' === $state['mode'] ) : ?>
				<?php self::notice( 'warning', __( 'Reports are collected from administrators only. A web server sends one header to everyone, so an export with reporting would be refused by the endpoint: export without reporting, or turn on reports from visitors on the Overview tab first.', 'sekisho' ) ); ?>
			<?php endif; ?>
			<?php if ( ! $slots ) : ?>
				<p><?php esc_html_e( 'There is no policy in a slot to export.', 'sekisho' ); ?></p>
			<?php else : ?>
				<div class="sekisho-export-controls">
					<label><?php esc_html_e( 'Format', 'sekisho' ); ?>
						<select id="sekisho-export-format">
							<option value="apache">Apache (.htaccess)</option>
							<option value="nginx">nginx</option>
							<option value="header"><?php esc_html_e( 'Header', 'sekisho' ); ?></option>
							<option value="json">JSON</option>
						</select>
					</label>
					<label><?php esc_html_e( 'Slot', 'sekisho' ); ?>
						<select id="sekisho-export-slot">
							<?php foreach ( $slots as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label><input type="checkbox" id="sekisho-export-reporting" checked /> <?php esc_html_e( 'Include the reporting directives', 'sekisho' ); ?></label>
					<label class="sekisho-only-apache"><input type="checkbox" id="sekisho-export-admin" checked /> <?php esc_html_e( 'Leave out /wp-admin/', 'sekisho' ); ?></label>
				</div>
				<pre class="sekisho-code" id="sekisho-export-output" tabindex="0" aria-label="<?php esc_attr_e( 'Generated configuration', 'sekisho' ); ?>"></pre>
				<p>
					<button type="button" class="button button-primary" id="sekisho-export-copy"><?php esc_html_e( 'Copy', 'sekisho' ); ?></button>
					<button type="button" class="button" id="sekisho-export-download"><?php esc_html_e( 'Download', 'sekisho' ); ?></button>
				</p>
				<?php if ( 'plugin' === $state['mode'] ) : ?>
					<div class="notice notice-warning inline sekisho-switch-mode" hidden>
						<p><?php esc_html_e( 'Sekisho is in Plugin mode and also sends this header. After you paste the configuration, switch to Server mode so the header is not sent twice.', 'sekisho' ); ?></p>
						<p>
							<?php
							echo self::action_button( __( 'Switch to Server mode', 'sekisho' ), 'mode', array( 'mode' => 'server' ), '', 'button' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
							?>
						</p>
					</div>
				<?php endif; ?>
				<div class="sekisho-instructions" data-format="apache">
					<p><?php esc_html_e( 'Take a backup of .htaccess first. Paste the block at the top of .htaccess, outside the # BEGIN WordPress block. Needs mod_headers (and Apache 2.4 to leave out /wp-admin/). Then run the self-check on the Overview tab.', 'sekisho' ); ?></p>
				</div>
				<div class="sekisho-instructions" data-format="nginx" hidden>
					<p><?php esc_html_e( 'Take a backup of the configuration first. Paste the lines inside the server block, then test the configuration (nginx -t) and reload nginx. Then run the self-check on the Overview tab.', 'sekisho' ); ?></p>
					<p><?php esc_html_e( 'Note: add_header in a location block replaces the headers inherited from the server block. If the site has location blocks with their own add_header lines, repeat these lines there.', 'sekisho' ); ?></p>
				</div>
				<div class="sekisho-instructions" data-format="header" hidden>
					<p><?php esc_html_e( 'The plain header name and value, for a CDN, a load balancer or another server. Then run the self-check on the Overview tab.', 'sekisho' ); ?></p>
				</div>
				<div class="sekisho-instructions" data-format="json" hidden>
					<p><?php esc_html_e( 'The policy with its notes and your decisions, for moving a reviewed policy from staging to production. Import it on the other site below; it becomes a new candidate revision and is never enforced directly.', 'sekisho' ); ?></p>
				</div>
			<?php endif; ?>
		</div>

		<div class="sekisho-card">
			<h2><?php esc_html_e( 'Import a JSON export', 'sekisho' ); ?></h2>
			<p><?php esc_html_e( 'The policy becomes a new candidate revision (Report-Only). Decisions are added for sources that have none here.', 'sekisho' ); ?></p>
			<p><input type="file" id="sekisho-import-file" accept=".json,application/json" /></p>
			<p><label for="sekisho-import-text"><?php esc_html_e( 'Or paste the JSON', 'sekisho' ); ?></label><br /><textarea id="sekisho-import-text" class="large-text code" rows="6"></textarea></p>
			<p><button type="button" class="button" id="sekisho-import-button"><?php esc_html_e( 'Import as candidate', 'sekisho' ); ?></button></p>
		</div>
		<?php
	}

	/**
	 * Settings tab.
	 *
	 * @return void
	 */
	private static function render_settings() {
		$settings = Settings::all();
		$state    = Workflow::state();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sekisho-card">
			<input type="hidden" name="action" value="sekisho_settings" />
			<?php wp_nonce_field( 'sekisho_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Delivery mode', 'sekisho' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="mode" value="plugin" <?php checked( $state['mode'], 'plugin' ); ?> /> <?php esc_html_e( 'Plugin: Sekisho sends the header from PHP', 'sekisho' ); ?></label><br />
							<label><input type="radio" name="mode" value="server" <?php checked( $state['mode'], 'server' ); ?> /> <?php esc_html_e( 'Server: the web server sends the header you copied from the Export screen', 'sekisho' ); ?></label>
							<p class="description"><?php esc_html_e( 'PHP cannot put a header on pages that a cache serves without running WordPress. Server mode covers them; reports, review and revisions keep working.', 'sekisho' ); ?></p>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sekisho-check-paths"><?php esc_html_e( 'Pages for the self-check', 'sekisho' ); ?></label></th>
					<td>
						<textarea id="sekisho-check-paths" name="check_paths" rows="4" class="regular-text code" placeholder="/contact/"><?php echo esc_textarea( implode( "\n", $settings['check_paths'] ) ); ?></textarea>
						<p class="description">
							<?php
							/* translators: %d: maximum number of pages. */
							echo esc_html( sprintf( __( 'The self-check always requests the front page. To check other pages too, list their paths here, one per line (for example /contact/), up to %d. Use it for pages that are served differently: excluded from the page cache, a form, a landing page.', 'sekisho' ), Settings::MAX_CHECK_PATHS ) );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sekisho-hosts"><?php esc_html_e( 'Additional site hosts', 'sekisho' ); ?></label></th>
					<td>
						<textarea id="sekisho-hosts" name="hosts" rows="3" class="regular-text code"><?php echo esc_textarea( implode( "\n", $settings['hosts'] ) ); ?></textarea>
						<p class="description">
							<?php
							/* translators: %s: host name. */
							echo esc_html( sprintf( __( 'Reports are accepted only for pages on %s and the hosts listed here (one per line).', 'sekisho' ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Code samples', 'sekisho' ); ?></th>
					<td>
						<label><input type="checkbox" name="samples" value="1" <?php checked( $settings['samples'] ); ?> /> <?php esc_html_e( 'Collect code samples: adds \'report-sample\' so browsers send the first 40 characters of blocked inline code. Stored once per source.', 'sekisho' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sekisho-row-limit"><?php esc_html_e( 'Row limit', 'sekisho' ); ?></label></th>
					<td><input type="number" id="sekisho-row-limit" name="row_limit" min="100" max="<?php echo esc_attr( (string) Settings::MAX_ROW_LIMIT ); ?>" value="<?php echo esc_attr( (string) $settings['row_limit'] ); ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Reports are stored aggregated: one row per revision, slot, directive, source and source file. When full, existing rows keep counting, and a new row only replaces one that was reported once and not for a day.', 'sekisho' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="sekisho-retention"><?php esc_html_e( 'Retention (days)', 'sekisho' ); ?></label></th>
					<td><input type="number" id="sekisho-retention" name="retention_days" min="1" max="365" value="<?php echo esc_attr( (string) $settings['retention_days'] ); ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Rows of revisions no longer in a slot are deleted this many days after they were last seen. Rows of revisions in a slot are kept.', 'sekisho' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="sekisho-notify"><?php esc_html_e( 'Daily email digest', 'sekisho' ); ?></label></th>
					<td>
						<select id="sekisho-notify" name="notify">
							<option value="auto" <?php selected( $settings['notify'], 'auto' ); ?>><?php esc_html_e( 'On once a policy is enforced', 'sekisho' ); ?></option>
							<option value="on" <?php selected( $settings['notify'], 'on' ); ?>><?php esc_html_e( 'On', 'sekisho' ); ?></option>
							<option value="off" <?php selected( $settings['notify'], 'off' ); ?>><?php esc_html_e( 'Off', 'sekisho' ); ?></option>
						</select>
						<p><label for="sekisho-email"><?php esc_html_e( 'Recipient', 'sekisho' ); ?></label> <input type="email" id="sekisho-email" name="notify_email" value="<?php echo esc_attr( $settings['notify_email'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>" class="regular-text" /></p>
						<p class="description"><?php esc_html_e( 'Sent only when there is something new: sources seen for the first time, and anything blocked for visitors that has no decision.', 'sekisho' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Administrator preview', 'sekisho' ); ?></th>
					<td>
						<label><input type="checkbox" name="preview" value="1" <?php checked( $settings['preview'] ); ?> /> <?php esc_html_e( 'Enforce the candidate for logged-in administrators only, so you can click through the site with real blocking before visitors get it.', 'sekisho' ); ?></label>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Saves the settings form (admin-post.php, nonce and capability checked).
	 *
	 * @return void
	 */
	public static function save_settings() {
		if ( ! Plugin::current_user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'sekisho' ), 403 );
		}
		check_admin_referer( 'sekisho_settings' );
		$input = array(
			'hosts'          => isset( $_POST['hosts'] ) ? sanitize_textarea_field( wp_unslash( $_POST['hosts'] ) ) : '',
			'check_paths'    => isset( $_POST['check_paths'] ) ? sanitize_textarea_field( wp_unslash( $_POST['check_paths'] ) ) : '',
			'samples'        => ! empty( $_POST['samples'] ),
			'preview'        => ! empty( $_POST['preview'] ),
			'row_limit'      => isset( $_POST['row_limit'] ) ? absint( $_POST['row_limit'] ) : 5000,
			'retention_days' => isset( $_POST['retention_days'] ) ? absint( $_POST['retention_days'] ) : 30,
			'notify'         => isset( $_POST['notify'] ) ? sanitize_key( wp_unslash( $_POST['notify'] ) ) : 'auto',
			'notify_email'   => isset( $_POST['notify_email'] ) ? sanitize_email( wp_unslash( $_POST['notify_email'] ) ) : '',
		);
		Settings::save( $input );
		$mode   = isset( $_POST['mode'] ) && 'server' === $_POST['mode'] ? 'server' : 'plugin';
		$result = Workflow::set_mode( $mode );
		Report_Store::is_full( true );
		delete_transient( Reviewer::COUNT_TRANSIENT );
		wp_safe_redirect(
			self::url(
				'settings',
				is_wp_error( $result ) ? array(
					'updated'    => 1,
					'mode_error' => 1,
				) : array( 'updated' => 1 )
			)
		);
		exit;
	}
}
