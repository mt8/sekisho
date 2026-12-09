<?php
/**
 * Minimal WordPress function stubs for unit tests.
 *
 * @package MT8\Sekisho
 */

// phpcs:ignoreFile

class WP_Error {
	private $errors = array();
	private $data   = array();
	public function __construct( $code = '', $message = '', $data = '' ) {
		if ( '' !== $code ) {
			$this->add( $code, $message, $data );
		}
	}
	public function add( $code, $message, $data = '' ) {
		$this->errors[ $code ][] = $message;
		if ( '' !== $data ) {
			$this->data[ $code ] = $data;
		}
	}
	public function get_error_code() {
		$codes = array_keys( $this->errors );
		return $codes ? $codes[0] : '';
	}
	public function get_error_message() {
		$code = $this->get_error_code();
		return $code ? $this->errors[ $code ][0] : '';
	}
	public function get_error_messages() {
		$all = array();
		foreach ( $this->errors as $messages ) {
			$all = array_merge( $all, $messages );
		}
		return $all;
	}
	public function get_error_data() {
		$code = $this->get_error_code();
		return isset( $this->data[ $code ] ) ? $this->data[ $code ] : null;
	}
	public function has_errors() {
		return ! empty( $this->errors );
	}
}

$GLOBALS['sekisho_test_filters'] = array();
$GLOBALS['sekisho_test_actions'] = array();
$GLOBALS['sekisho_test_options'] = array();
$GLOBALS['sekisho_test_home']    = 'https://example.com';
$GLOBALS['sekisho_test_user']    = 1;

function add_filter( $hook, $callback ) {
	$GLOBALS['sekisho_test_filters'][ $hook ][] = $callback;
	return true;
}

function remove_all_filters( $hook ) {
	unset( $GLOBALS['sekisho_test_filters'][ $hook ] );
	return true;
}

function has_filter( $hook, $callback = false ) {
	return ! empty( $GLOBALS['sekisho_test_filters'][ $hook ] );
}

function apply_filters( $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['sekisho_test_filters'][ $hook ] ) ) {
		return $value;
	}
	foreach ( $GLOBALS['sekisho_test_filters'][ $hook ] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

function do_action( $hook, ...$args ) {
	$GLOBALS['sekisho_test_actions'][] = $hook;
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_list_pluck( $list, $field ) {
	$out = array();
	foreach ( $list as $key => $item ) {
		$out[ $key ] = is_object( $item ) ? $item->$field : $item[ $field ];
	}
	return $out;
}

function absint( $value ) {
	return abs( (int) $value );
}

function sanitize_text_field( $value ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
}

function sanitize_textarea_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_email( $value ) {
	return filter_var( trim( (string) $value ), FILTER_SANITIZE_EMAIL );
}

function is_email( $value ) {
	return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : false;
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['sekisho_test_options'] ) ? $GLOBALS['sekisho_test_options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['sekisho_test_options'][ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['sekisho_test_options'][ $name ] );
	return true;
}

function get_transient( $name ) {
	return false;
}

function set_transient( $name, $value, $expiration = 0 ) {
	return true;
}

function delete_transient( $name ) {
	return true;
}

function get_current_user_id() {
	return $GLOBALS['sekisho_test_user'];
}

function home_url( $path = '' ) {
	return rtrim( $GLOBALS['sekisho_test_home'], '/' ) . '/' . ltrim( $path, '/' );
}

function admin_url( $path = '' ) {
	return rtrim( $GLOBALS['sekisho_test_home'], '/' ) . '/wp-admin/' . ltrim( $path, '/' );
}

function get_userdata( $id ) {
	return false;
}

/**
 * Resets stubbed state between tests.
 */
function wp_generate_password( $length = 12, $special_chars = true ) {
	return str_repeat( 'k', $length );
}

function wp_next_scheduled( $hook ) {
	return false;
}

function wp_schedule_single_event( $timestamp, $hook ) {
	$GLOBALS['sekisho_test_actions'][] = array( 'scheduled', $hook, $timestamp );
	return true;
}

function sekisho_test_reset() {
	$GLOBALS['sekisho_test_filters'] = array();
	$GLOBALS['sekisho_test_actions'] = array();
	// Most tests are about visitors; the first stage (administrators only) is set where it is tested.
	$GLOBALS['sekisho_test_options'] = array( 'sekisho_state' => array( 'audience' => 'everyone' ) );
	$GLOBALS['sekisho_test_home']    = 'https://example.com';
	$GLOBALS['sekisho_test_user']    = 1;
}
