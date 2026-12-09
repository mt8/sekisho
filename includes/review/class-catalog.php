<?php
/**
 * Bundled catalog of known services (§8.2).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Review;

defined( 'ABSPATH' ) || exit;

/**
 * Catalog. Nothing is looked up online.
 */
class Catalog {

	/**
	 * Services.
	 *
	 * @var array|null
	 */
	private $services = null;

	/**
	 * Constructor.
	 *
	 * @param array|null $services Services (tests); the bundled catalog when null.
	 */
	public function __construct( $services = null ) {
		$this->services = $services;
	}

	/**
	 * All services, after the `sekisho_catalog` filter.
	 *
	 * @return array
	 */
	public function services() {
		if ( null === $this->services ) {
			$bundled = require dirname( __DIR__ ) . '/data/catalog.php';
			/**
			 * Filters the catalog of known services.
			 *
			 * @param array $services id => {label, note?, sources: directive => string[]}.
			 */
			$services       = apply_filters( 'sekisho_catalog', $bundled );
			$this->services = is_array( $services ) ? $services : array();
		}
		return $this->services;
	}

	/**
	 * One service.
	 *
	 * @param string $id Service id.
	 * @return array|null
	 */
	public function service( $id ) {
		$services = $this->services();
		return isset( $services[ $id ]['sources'] ) && is_array( $services[ $id ]['sources'] ) ? $services[ $id ] : null;
	}

	/**
	 * Services that a reported source belongs to. A match in the same directive comes first.
	 *
	 * @param string $source    Reported source (origin).
	 * @param string $directive Directive (folded).
	 * @return string[] Service ids.
	 */
	public function match( $source, $directive = '' ) {
		$first = array();
		$other = array();
		foreach ( $this->services() as $id => $service ) {
			if ( empty( $service['sources'] ) || ! is_array( $service['sources'] ) ) {
				continue;
			}
			foreach ( $service['sources'] as $dir => $patterns ) {
				foreach ( (array) $patterns as $pattern ) {
					if ( self::source_matches( (string) $pattern, $source ) ) {
						if ( $dir === $directive ) {
							$first[ $id ] = true;
						} else {
							$other[ $id ] = true;
						}
					}
				}
			}
		}
		return array_keys( $first + $other );
	}

	/**
	 * Whether a source expression matches a reported origin.
	 *
	 * `https://*.example.com` matches `https://a.example.com` but not `https://example.com`,
	 * as in CSP. Paths in the expression are ignored.
	 *
	 * @param string $pattern Source expression.
	 * @param string $origin  Origin.
	 * @return bool
	 */
	public static function source_matches( $pattern, $origin ) {
		$pattern = strtolower( $pattern );
		$origin  = strtolower( $origin );
		if ( ! preg_match( '~^([a-z][a-z0-9+.\-]*)://([^/:]+)(?::(\d+|\*))?~', $pattern, $p ) ) {
			return false;
		}
		if ( ! preg_match( '~^([a-z][a-z0-9+.\-]*)://([^/:]+)(?::(\d+))?$~', $origin, $o ) ) {
			return false;
		}
		if ( $p[1] !== $o[1] ) {
			return false;
		}
		$p_port = isset( $p[3] ) ? $p[3] : '';
		$o_port = isset( $o[3] ) ? $o[3] : '';
		if ( '*' !== $p_port && $p_port !== $o_port ) {
			return false;
		}
		$host = $p[2];
		if ( 0 === strpos( $host, '*.' ) ) {
			$suffix = substr( $host, 1 );
			return strlen( $o[2] ) > strlen( $suffix ) && substr( $o[2], -strlen( $suffix ) ) === $suffix;
		}
		return $host === $o[2];
	}

	/**
	 * Sources of a service that a policy still lacks, by directive.
	 *
	 * @param string                          $id     Service id.
	 * @param \MT8\Sekisho\Policy\Policy|null $policy Policy (null: all sources).
	 * @return array Directive => sources.
	 */
	public function missing( $id, $policy = null ) {
		$service = $this->service( $id );
		if ( ! $service ) {
			return array();
		}
		$out = array();
		foreach ( $service['sources'] as $directive => $sources ) {
			foreach ( (array) $sources as $source ) {
				if ( $policy && $policy->has_source( (string) $directive, (string) $source ) ) {
					continue;
				}
				$out[ $directive ][] = (string) $source;
			}
		}
		return $out;
	}
}
