<?php
/**
 * Parses raw policy text into a Policy.
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Parser for the raw text view and for WP-CLI.
 *
 * Directives are separated by `;` or line breaks, sources by spaces. `report-uri` and
 * `report-to` are dropped: Sekisho appends them itself when headers are compiled (§5.1).
 * Everything else is kept as written, so the validator can explain what is wrong.
 */
class Policy_Parser {

	/**
	 * Parses raw text.
	 *
	 * @param string $text Raw policy text.
	 * @return array{policy: Policy, errors: string[], dropped: string[]}
	 */
	public function parse( $text ) {
		$policy  = new Policy();
		$errors  = array();
		$dropped = array();
		$text    = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );

		// A leading header name ("Content-Security-Policy: ...") is accepted and ignored.
		$text = preg_replace( '/^\s*content-security-policy(-report-only)?\s*:\s*/i', '', $text );

		foreach ( preg_split( '/[;\n]/', $text ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			$tokens    = preg_split( '/[ \t]+/', $part );
			$directive = strtolower( array_shift( $tokens ) );
			if ( 'report-uri' === $directive || 'report-to' === $directive ) {
				$dropped[] = $directive;
				continue;
			}
			if ( $policy->has( $directive ) ) {
				/* translators: %s: directive name. */
				$errors[] = sprintf( __( 'The directive %s appears more than once. Browsers ignore all but the first; merge them into one.', 'sekisho' ), $directive );
				continue;
			}
			$policy->set_directive( $directive );
			foreach ( $tokens as $token ) {
				if ( '' !== $token ) {
					$policy->add_source( $directive, $token );
				}
			}
		}

		return array(
			'policy'  => $policy,
			'errors'  => $errors,
			'dropped' => array_values( array_unique( $dropped ) ),
		);
	}
}
