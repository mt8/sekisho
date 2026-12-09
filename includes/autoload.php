<?php
/**
 * Class autoloader for the MT8\Sekisho namespace.
 *
 * Maps `MT8\Sekisho\Reports\Report_Endpoint` to `includes/reports/class-report-endpoint.php`
 * (or `interface-*.php` for interfaces).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$parts = explode( '\\', substr( $class_name, strlen( $prefix ) ) );
		$name  = array_pop( $parts );
		$dir   = '';
		foreach ( $parts as $part ) {
			$dir .= strtolower( str_replace( '_', '-', $part ) ) . '/';
		}
		$base = strtolower( str_replace( '_', '-', $name ) ) . '.php';
		foreach ( array( 'class-', 'interface-' ) as $kind ) {
			$file = __DIR__ . '/' . $dir . $kind . $base;
			if ( is_readable( $file ) ) {
				require_once $file;
				return;
			}
		}
	}
);
