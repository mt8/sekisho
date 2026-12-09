<?php
/**
 * Sends the compiled headers on front-end responses (§6.1).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

defined( 'ABSPATH' ) || exit;

/**
 * Header sender. Reads one autoloaded option and adds its lines to `wp_headers`.
 */
class Header_Sender {

	/**
	 * Registers the filter.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'wp_headers', array( self::class, 'filter_headers' ), 20 );
	}

	/**
	 * `wp_headers` callback. It only runs for main front-end requests (WP::send_headers), and
	 * also checks that this is not an admin, login, REST or Ajax request.
	 *
	 * @param array $headers Headers.
	 * @return array
	 */
	public static function filter_headers( $headers ) {
		if ( ! is_array( $headers ) || Plugin::disabled() || ! self::is_front_end() ) {
			return $headers;
		}
		foreach ( self::lines_for_request() as $name => $value ) {
			$headers[ $name ] = $value;
		}
		return $headers;
	}

	/**
	 * The header lines for the current request.
	 *
	 * @return array<string, string>
	 */
	public static function lines_for_request() {
		$data = Workflow::compiled();
		if ( ! empty( $data['until'] ) && (int) $data['until'] <= time() && Workflow::maybe_end_visitor_reports() ) {
			$data = Workflow::compiled();
		}
		if ( empty( $data['lines'] ) || ( isset( $data['mode'] ) && 'server' === $data['mode'] ) ) {
			return array();
		}

		$ctx = 'u';
		if ( ! empty( $data['admins'] ) ) {
			// Reports from administrators only: their pages carry the key; everyone else gets
			// the visitor lines (the enforced policy without reporting, or nothing).
			if ( current_user_can( 'manage_options' ) ) {
				$ctx = isset( $data['lines']['p'] ) ? 'p' : 'a';
			}
		} elseif ( is_user_logged_in() ) {
			$ctx = isset( $data['lines']['p'] ) && current_user_can( 'manage_options' ) ? 'p' : 'a';
		}

		/**
		 * Whether Sekisho sends its headers on this request.
		 *
		 * @param bool   $send Default true.
		 * @param string $ctx  u (visitor), a (logged-in user) or p (administrator preview).
		 */
		if ( ! apply_filters( 'sekisho_send_headers', true, $ctx ) ) {
			return array();
		}

		if ( has_filter( 'sekisho_policy' ) ) {
			return Workflow::build_lines( $ctx, true );
		}
		return isset( $data['lines'][ $ctx ] ) && is_array( $data['lines'][ $ctx ] ) ? $data['lines'][ $ctx ] : array();
	}

	/**
	 * Whether this is a front-end request that should carry the policy.
	 *
	 * @return bool
	 */
	public static function is_front_end() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return false;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) ) {
			return false;
		}
		if ( function_exists( 'is_login' ) && is_login() ) {
			return false;
		}
		// The Customizer shows the front end in a frame and builds its controls from templates
		// (new Function); an enforced policy without 'unsafe-eval' would break the preview.
		if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
			return false;
		}
		return true;
	}
}
