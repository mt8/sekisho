<?php
/**
 * Plugin Name: Sekisho e2e fixture
 * Description: Test fixture for Sekisho's e2e tests. Loads a script, a font and a frame from another origin (the same server under its other host name) and calls eval().
 * Version:     1.0.0
 * License:     GPL-2.0-or-later
 *
 * @package MT8\Sekisho
 */

defined( 'ABSPATH' ) || exit;

/**
 * Base URL of this plugin on the other origin: localhost <-> 127.0.0.1, same port.
 *
 * @return string
 */
function sekisho_e2e_fixture_other_base() {
	$base  = plugins_url( '/', __FILE__ );
	$host  = (string) wp_parse_url( $base, PHP_URL_HOST );
	$other = 'localhost' === $host ? '127.0.0.1' : 'localhost';
	return preg_replace( '~^(https?://)' . preg_quote( $host, '~' ) . '~', '${1}' . $other, $base, 1 );
}

add_action(
	'wp_enqueue_scripts',
	static function () {
		wp_enqueue_script( 'sekisho-e2e-remote', sekisho_e2e_fixture_other_base() . 'assets/remote.js', array(), '1', false );
		wp_enqueue_script( 'sekisho-e2e-eval', plugins_url( 'assets/eval.js', __FILE__ ), array(), '1', false );
	}
);

add_action(
	'wp_footer',
	static function () {
		$other = sekisho_e2e_fixture_other_base();
		printf(
			'<style>@font-face{font-family:SekishoFixture;src:url(%1$s) format("woff2");}#sekisho-e2e-font{font-family:SekishoFixture,serif;}</style><p id="sekisho-e2e-font">Font</p><iframe id="sekisho-e2e-frame" title="fixture" src="%2$s" width="100" height="40"></iframe>',
			esc_url( $other . 'assets/font.woff2' ),
			esc_url( $other . 'assets/frame.html' )
		);
	}
);

// Like many analytics plugins: a tag that is left out for logged-in administrators. No report
// from an administrator's browser shows it; the self-check's page scan does. The host does not
// exist (.invalid), so nothing is fetched.
add_action(
	'wp_footer',
	static function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			echo '<img src="https://tracker.invalid/px.gif" alt="" width="1" height="1" hidden />';
		}
	}
);

// The tests start from a clean slate, also on a database an earlier run has used: decisions
// survive "Stop sending", and a source with a decision is listed elsewhere.
add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'sekisho-e2e/v1',
			'/reset',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'callback'            => static function () {
					foreach ( array( 'sekisho_state', 'sekisho_revisions', 'sekisho_decisions', 'sekisho_check', 'sekisho_store_status' ) as $option ) {
						delete_option( $option );
					}
					delete_transient( 'sekisho_undecided' );
					\MT8\Sekisho\Reports\Report_Store::clear();
					\MT8\Sekisho\Workflow::compile();
					return rest_ensure_response( true );
				},
			)
		);
	}
);

