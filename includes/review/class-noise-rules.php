<?php
/**
 * Noise rules: sources that come from the visitor's browser, not from the site (§8.2).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Review;

use MT8\Sekisho\Reports\Report_Normalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Noise rules. Noise is labeled, hidden by default and still counted.
 */
class Noise_Rules {

	/**
	 * Browser extension schemes.
	 */
	const EXTENSION_SCHEMES = array( 'chrome-extension', 'moz-extension', 'safari-extension', 'safari-web-extension', 'ms-browser-extension', 'edge-extension' );

	/**
	 * Translation, reader and cache proxies.
	 */
	const PROXY_HOSTS = array(
		'translate.googleapis.com',
		'translate.google.com',
		'translate-pa.googleapis.com',
		'*.translate.goog',
		'webcache.googleusercontent.com',
		'*.bing.net',
		'*.microsofttranslator.com',
	);

	/**
	 * Why a source is noise, or null.
	 *
	 * @param string $source      Source (origin or keyword).
	 * @param string $source_file Source file (path or origin).
	 * @param int    $browsers    Browser flags.
	 * @param bool   $known       The source is in the catalog or attributed to a component.
	 * @return array|null {code, label}.
	 */
	public static function match( $source, $source_file = '', $browsers = 0, $known = false ) {
		foreach ( array( $source, $source_file ) as $value ) {
			$scheme = self::scheme( (string) $value );
			if ( '' !== $scheme && in_array( $scheme, self::EXTENSION_SCHEMES, true ) ) {
				return array(
					'code'  => 'extension',
					'label' => __( 'Browser extension', 'sekisho' ),
				);
			}
		}

		$host = (string) wp_parse_url( (string) $source, PHP_URL_HOST );
		if ( '' !== $host ) {
			foreach ( self::PROXY_HOSTS as $pattern ) {
				if ( self::host_matches( $pattern, strtolower( $host ) ) ) {
					return array(
						'code'  => 'proxy',
						'label' => __( 'Translation or reader proxy', 'sekisho' ),
					);
				}
			}
		}

		if ( ! $known && self::in_app_only( $browsers ) && '' !== $host ) {
			return array(
				'code'  => 'in_app',
				'label' => __( 'Injected by an in-app browser', 'sekisho' ),
			);
		}
		return null;
	}

	/**
	 * Whether a source was only reported by in-app browsers.
	 *
	 * @param int $browsers Browser flags.
	 * @return bool
	 */
	public static function in_app_only( $browsers ) {
		$browsers = (int) $browsers;
		return ( $browsers & Report_Normalizer::BROWSER_IN_APP ) && ! ( $browsers & Report_Normalizer::BROWSER_REGULAR );
	}

	/**
	 * Scheme of a value (`chrome-extension:` or `chrome-extension://…`).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function scheme( $value ) {
		return preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $value, $m ) ? strtolower( $m[1] ) : '';
	}

	/**
	 * Host matching with a leading `*.`.
	 *
	 * @param string $pattern Pattern.
	 * @param string $host    Host.
	 * @return bool
	 */
	private static function host_matches( $pattern, $host ) {
		if ( 0 === strpos( $pattern, '*.' ) ) {
			$suffix = substr( $pattern, 1 );
			return strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix;
		}
		return $pattern === $host;
	}
}
