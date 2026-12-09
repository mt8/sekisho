<?php
/**
 * Serializes a Policy to a header value.
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Serializer.
 */
class Policy_Serializer {

	/**
	 * Header value of a policy, without reporting directives.
	 *
	 * @param Policy $policy      Policy.
	 * @param bool   $with_sample Add `'report-sample'` to the script and style directives.
	 * @return string
	 */
	public function serialize( Policy $policy, $with_sample = false ) {
		$values = $policy->values();
		if ( $with_sample ) {
			$values = self::add_report_sample( $values );
		}
		$parts = array();
		foreach ( $values as $directive => $sources ) {
			$parts[] = trim( $directive . ' ' . implode( ' ', $sources ) );
		}
		return implode( '; ', $parts );
	}

	/**
	 * Raw text for the editor: one directive per line.
	 *
	 * @param Policy $policy Policy.
	 * @return string
	 */
	public function to_text( Policy $policy ) {
		$lines = array();
		foreach ( $policy->values() as $directive => $sources ) {
			$lines[] = trim( $directive . ' ' . implode( ' ', $sources ) ) . ';';
		}
		return implode( "\n", $lines );
	}

	/**
	 * Header value with the reporting directives appended.
	 *
	 * @param string      $value      Serialized policy.
	 * @param string      $report_uri URL for `report-uri`.
	 * @param string|null $group      Endpoint name for `report-to`, or null to leave it out.
	 * @return string
	 */
	public function with_reporting( $value, $report_uri, $group = null ) {
		$value .= '; report-uri ' . $report_uri;
		if ( null !== $group && '' !== $group ) {
			$value .= '; report-to ' . $group;
		}
		return $value;
	}

	/**
	 * Adds `'report-sample'` to `script-src` and `style-src` (or to `default-src` when one of
	 * them is absent), unless the directive is `'none'`.
	 *
	 * @param array $values Directive => sources.
	 * @return array
	 */
	public static function add_report_sample( array $values ) {
		$targets = array();
		foreach ( array( 'script-src', 'style-src' ) as $directive ) {
			if ( isset( $values[ $directive ] ) ) {
				$targets[] = $directive;
			} elseif ( isset( $values['default-src'] ) ) {
				$targets[] = 'default-src';
			}
		}
		foreach ( array_unique( $targets ) as $directive ) {
			$lower = array_map( 'strtolower', $values[ $directive ] );
			if ( in_array( "'none'", $lower, true ) || in_array( "'report-sample'", $lower, true ) ) {
				continue;
			}
			$values[ $directive ][] = "'report-sample'";
		}
		return $values;
	}
}
