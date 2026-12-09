<?php
/**
 * Settings (option `sekisho_settings`).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

defined( 'ABSPATH' ) || exit;

/**
 * Settings access and sanitizing.
 */
class Settings {

	const OPTION = 'sekisho_settings';

	/**
	 * Pages the self-check requests besides the front page, at most.
	 */
	const MAX_CHECK_PATHS = 10;

	/**
	 * The admin screens read every row, so the table stays small.
	 */
	const MAX_ROW_LIMIT = 20000;

	const DEFAULTS = array(
		'hosts'          => array(),
		'check_paths'    => array(),
		'samples'        => true,
		'row_limit'      => 5000,
		'retention_days' => 30,
		'notify'         => 'auto',
		'notify_email'   => '',
		'preview'        => false,
	);

	/**
	 * All settings with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Saves settings (merged with the current ones, sanitized).
	 *
	 * @param array $input Raw input.
	 * @return array Saved settings.
	 */
	public static function save( array $input ) {
		$settings = self::sanitize( array_merge( self::all(), $input ) );
		update_option( self::OPTION, $settings, false );
		return $settings;
	}

	/**
	 * Sanitizes settings.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( array $input ) {
		$out = self::DEFAULTS;

		$hosts = isset( $input['hosts'] ) ? $input['hosts'] : array();
		if ( is_string( $hosts ) ) {
			$hosts = preg_split( '/[\s,]+/', $hosts );
		}
		$out['hosts'] = array();
		foreach ( (array) $hosts as $host ) {
			$host = self::sanitize_host( (string) $host );
			if ( '' !== $host && ! in_array( $host, $out['hosts'], true ) ) {
				$out['hosts'][] = $host;
			}
		}

		$paths = isset( $input['check_paths'] ) ? $input['check_paths'] : array();
		if ( is_string( $paths ) ) {
			$paths = preg_split( '/\s+/', $paths );
		}
		$out['check_paths'] = self::sanitize_paths( (array) $paths );

		$out['samples']        = ! empty( $input['samples'] );
		$out['preview']        = ! empty( $input['preview'] );
		$out['row_limit']      = isset( $input['row_limit'] ) ? max( 100, min( self::MAX_ROW_LIMIT, absint( $input['row_limit'] ) ) ) : self::DEFAULTS['row_limit'];
		$out['retention_days'] = isset( $input['retention_days'] ) ? max( 1, min( 365, absint( $input['retention_days'] ) ) ) : self::DEFAULTS['retention_days'];
		$out['notify']         = isset( $input['notify'] ) && in_array( $input['notify'], array( 'auto', 'on', 'off' ), true ) ? $input['notify'] : 'auto';
		$email                 = isset( $input['notify_email'] ) ? sanitize_email( (string) $input['notify_email'] ) : '';
		$out['notify_email']   = is_email( $email ) ? $email : '';
		return $out;
	}

	/**
	 * Sanitizes a list of pages for the self-check: unique paths, the front page left out
	 * (it is always checked), at most MAX_CHECK_PATHS.
	 *
	 * @param array $paths Raw paths or URLs.
	 * @return string[]
	 */
	public static function sanitize_paths( array $paths ) {
		$out = array();
		foreach ( $paths as $path ) {
			$path = self::sanitize_path( (string) $path );
			if ( '' !== $path && '/' !== $path && ! in_array( $path, $out, true ) ) {
				$out[] = $path;
			}
			if ( count( $out ) >= self::MAX_CHECK_PATHS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Reduces input to a path on this site, with its query string ("/contact/?step=2"), or ''.
	 * A full URL is accepted only when it is on the site's own host.
	 *
	 * @param string $path Input.
	 * @return string
	 */
	public static function sanitize_path( $path ) {
		$path = trim( $path );
		if ( preg_match( '~^https?://~i', $path ) ) {
			$host = strtolower( (string) wp_parse_url( $path, PHP_URL_HOST ) );
			if ( '' === $host || strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== $host ) {
				return '';
			}
			$query = (string) wp_parse_url( $path, PHP_URL_QUERY );
			$path  = (string) wp_parse_url( $path, PHP_URL_PATH );
			$path  = ( '' === $path ? '/' : $path ) . ( '' !== $query ? '?' . $query : '' );
		}
		$hash = strpos( $path, '#' );
		if ( false !== $hash ) {
			$path = substr( $path, 0, $hash );
		}
		// One leading slash only ("//host" would name another site), printable ASCII, no backslash.
		if ( ! preg_match( '~^/(?!/)[\x21-\x5B\x5D-\x7E]*$~', $path ) || strlen( $path ) > 200 ) {
			return '';
		}
		return $path;
	}

	/**
	 * Reduces input to a lowercase host name (a URL is accepted), or ''.
	 *
	 * @param string $host Input.
	 * @return string
	 */
	public static function sanitize_host( $host ) {
		$host = strtolower( trim( $host ) );
		if ( false !== strpos( $host, '://' ) ) {
			$parsed = wp_parse_url( $host, PHP_URL_HOST );
			$host   = is_string( $parsed ) ? $parsed : '';
		}
		$host = rtrim( $host, '/.' );
		return preg_match( '/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*$/', $host ) ? $host : '';
	}
}
