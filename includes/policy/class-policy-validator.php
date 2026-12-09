<?php
/**
 * Validates a Policy: hard errors and warnings (§5.4).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Validator.
 */
class Policy_Validator {

	/**
	 * Largest header value accepted, in bytes (reporting directives included).
	 */
	const MAX_HEADER_BYTES = 4096;

	/**
	 * Quoted keywords accepted in v1.
	 */
	const KEYWORDS = array( "'self'", "'none'", "'unsafe-inline'", "'unsafe-eval'", "'wasm-unsafe-eval'", "'report-sample'" );

	/**
	 * Hosts that serve scripts anyone can publish (npm, GitHub) or very large collections of
	 * libraries. In script-src they undo much of what an allowlist is for.
	 */
	const SHARED_SCRIPT_HOSTS = array( 'cdn.jsdelivr.net', 'unpkg.com', 'cdnjs.cloudflare.com', 'ajax.googleapis.com' );

	/**
	 * Validates a policy.
	 *
	 * Context keys:
	 * - `https` (bool): the site is served over HTTPS.
	 * - `reported_directives` (string[]): directives with reports against the policies in a slot.
	 * - `extra_length` (int): bytes the reporting directives add to the header.
	 * - `samples` (bool): `'report-sample'` is added when compiled.
	 * - `require_notes` (bool): a source with a warning must have a note (default true).
	 *
	 * @param Policy $policy  Policy.
	 * @param array  $context Context.
	 * @return array{errors: array, warnings: array}
	 */
	public function validate( Policy $policy, array $context = array() ) {
		$context  = array_merge(
			array(
				'https'               => false,
				'reported_directives' => array(),
				'extra_length'        => 0,
				'samples'             => false,
				'require_notes'       => true,
			),
			$context
		);
		$errors   = array();
		$warnings = array();

		if ( array() === $policy->directives() ) {
			$errors[] = self::issue( '', '', 'empty', __( 'The policy has no directives.', 'sekisho' ) );
		}

		foreach ( $policy->to_array() as $directive => $sources ) {
			$directive_error = $this->directive_error( $directive );
			if ( null !== $directive_error ) {
				$errors[] = self::issue( $directive, '', 'directive', $directive_error );
				continue;
			}

			if ( in_array( $directive, Policy::VALUELESS_DIRECTIVES, true ) ) {
				if ( array() !== $sources ) {
					/* translators: %s: directive name. */
					$errors[] = self::issue( $directive, '', 'valueless', sprintf( __( '%s takes no sources.', 'sekisho' ), $directive ) );
				}
				continue;
			}

			if ( array() === $sources ) {
				/* translators: %s: directive name. */
				$errors[] = self::issue( $directive, '', 'no_sources', sprintf( __( '%s has no sources. To block everything, use \'none\'.', 'sekisho' ), $directive ) );
				continue;
			}

			$values = array_map( 'strtolower', wp_list_pluck( $sources, 'value' ) );
			if ( in_array( "'none'", $values, true ) && count( $values ) > 1 ) {
				/* translators: %s: directive name. */
				$errors[] = self::issue( $directive, "'none'", 'none_combined', sprintf( __( '\'none\' cannot be combined with other sources in %s. Remove \'none\' to allow sources.', 'sekisho' ), $directive ) );
			}

			foreach ( $sources as $source ) {
				$error = $this->source_error( $source['value'] );
				if ( null !== $error ) {
					$errors[] = self::issue( $directive, $source['value'], 'source', $error );
					continue;
				}
				foreach ( $this->source_warnings( $directive, $source['value'], $context['https'] ) as $warning ) {
					$warnings[] = $warning;
					if ( $context['require_notes'] && '' === trim( $source['note'] ) ) {
						$errors[] = self::issue(
							$directive,
							$source['value'],
							'note_required',
							/* translators: 1: source, 2: directive name. */
							sprintf( __( '%1$s in %2$s carries a warning, so it needs a note that says why it is allowed.', 'sekisho' ), $source['value'], $directive )
						);
					}
				}
			}
		}

		foreach ( array_unique( array_map( array( Policy::class, 'fold' ), (array) $context['reported_directives'] ) ) as $reported ) {
			if ( in_array( $reported, Policy::FETCH_DIRECTIVES, true ) && 'default-src' !== $reported && ! $policy->has( $reported ) && $policy->has( 'default-src' ) ) {
				$warnings[] = self::issue(
					$reported,
					'',
					'fallback',
					/* translators: %s: directive name. */
					sprintf( __( 'There are reports for %1$s, which this policy does not set, so it falls back to default-src. Consider adding %1$s with its own sources.', 'sekisho' ), $reported )
				);
			}
		}

		if ( array() === $errors ) {
			$serializer = new Policy_Serializer();
			$length     = strlen( $serializer->serialize( $policy, (bool) $context['samples'] ) ) + (int) $context['extra_length'];
			if ( $length > self::MAX_HEADER_BYTES ) {
				$errors[] = self::issue(
					'',
					'',
					'too_long',
					/* translators: 1: length in bytes, 2: limit in bytes. */
					sprintf( __( 'The header would be %1$d bytes long. The limit is %2$d bytes.', 'sekisho' ), $length, self::MAX_HEADER_BYTES )
				);
			}
		}

		return array(
			'errors'   => $errors,
			'warnings' => $warnings,
		);
	}

	/**
	 * Why a directive is rejected, or null.
	 *
	 * @param string $directive Directive.
	 * @return string|null
	 */
	public function directive_error( $directive ) {
		if ( Policy::is_known( $directive ) ) {
			return null;
		}
		if ( preg_match( '/^(script|style)-src-(elem|attr)$/', $directive, $m ) ) {
			/* translators: 1: directive name, 2: parent directive name. */
			return sprintf( __( '%1$s is not offered as a separate directive. Sekisho folds it into %2$s.', 'sekisho' ), $directive, $m[1] . '-src' );
		}
		$later = array( 'sandbox', 'require-trusted-types-for', 'trusted-types' );
		if ( in_array( $directive, $later, true ) ) {
			/* translators: %s: directive name. */
			return sprintf( __( '%s is not supported in this version of Sekisho.', 'sekisho' ), $directive );
		}
		if ( 'report-uri' === $directive || 'report-to' === $directive ) {
			/* translators: %s: directive name. */
			return sprintf( __( '%s is added by Sekisho when the header is compiled; leave it out of the policy.', 'sekisho' ), $directive );
		}
		if ( preg_match( '/[^a-z\-]/', $directive ) ) {
			return __( 'A directive name can only contain lowercase letters and hyphens.', 'sekisho' );
		}
		/* translators: %s: directive name. */
		return sprintf( __( 'Unknown or unsupported directive: %s.', 'sekisho' ), $directive );
	}

	/**
	 * Why a source expression is rejected, or null.
	 *
	 * @param string $source Source.
	 * @return string|null
	 */
	public function source_error( $source ) {
		$source = (string) $source;
		if ( '' === $source ) {
			return __( 'Empty source.', 'sekisho' );
		}
		if ( preg_match( '/[^\x20-\x7E]/', $source ) ) {
			return __( 'Sources cannot contain control characters or non-ASCII characters. Write international domain names in their xn-- form.', 'sekisho' );
		}
		if ( preg_match( '/[;,"\\\\\s$]/', $source ) ) {
			return __( 'Sources cannot contain ; , " \\ $ or spaces: they would break the header or an exported server configuration.', 'sekisho' );
		}

		$lower = strtolower( $source );
		if ( "'" === $source[0] ) {
			if ( in_array( $lower, self::KEYWORDS, true ) ) {
				return null;
			}
			if ( preg_match( "/^'(nonce|sha256|sha384|sha512)-/", $lower ) ) {
				return __( 'Nonces and hashes are not supported in this version: page caches would serve stale nonces. Use host sources and \'unsafe-inline\'.', 'sekisho' );
			}
			if ( "'strict-dynamic'" === $lower || "'unsafe-hashes'" === $lower ) {
				/* translators: %s: keyword. */
				return sprintf( __( '%s is not supported in this version of Sekisho.', 'sekisho' ), $source );
			}
			/* translators: %s: keyword. */
			return sprintf( __( 'Unknown keyword: %s.', 'sekisho' ), $source );
		}
		if ( false !== strpos( $source, "'" ) ) {
			return __( 'Quotes are only allowed around keywords such as \'self\'.', 'sekisho' );
		}
		if ( self::is_scheme( $source ) || self::is_host( $source ) ) {
			return null;
		}
		/* translators: %s: source. */
		return sprintf( __( '%s is not a keyword, a scheme (https:) or a host (https://example.com).', 'sekisho' ), $source );
	}

	/**
	 * Warnings for one valid source.
	 *
	 * @param string $directive Directive.
	 * @param string $source    Source.
	 * @param bool   $https     Site uses HTTPS.
	 * @return array
	 */
	public function source_warnings( $directive, $source, $https ) {
		$lower    = strtolower( $source );
		$warnings = array();
		if ( "'unsafe-eval'" === $lower ) {
			$warnings[] = self::issue( $directive, $source, 'unsafe_eval', __( '\'unsafe-eval\' lets scripts turn text into code (eval, new Function). Record which component needs it.', 'sekisho' ) );
		}
		if ( '*' === $lower ) {
			$warnings[] = self::issue( $directive, $source, 'wildcard', __( '* allows any host.', 'sekisho' ) );
		}
		if ( 'https:' === $lower || 'http:' === $lower ) {
			/* translators: %s: scheme source. */
			$warnings[] = self::issue( $directive, $source, 'whole_scheme', sprintf( __( '%s allows any host on that scheme.', 'sekisho' ), $source ) );
		}
		if ( 'data:' === $lower && 'script-src' === $directive ) {
			$warnings[] = self::issue( $directive, $source, 'data_script', __( 'data: in script-src allows scripts written into a URL.', 'sekisho' ) );
		}
		if ( 'script-src' === $directive && preg_match( '~^(?:https?://)?(' . implode( '|', array_map( 'preg_quote', self::SHARED_SCRIPT_HOSTS ) ) . ')(?::\d+)?/?$~', $lower ) ) {
			/* translators: %s: host name. */
			$warnings[] = self::issue( $directive, $source, 'shared_host', sprintf( __( '%s serves scripts that other people publish, so allowing the whole host lets a page load scripts nobody on this site chose. Hosting the file on this site is safer. Record what needs it.', 'sekisho' ), $source ) );
		}
		if ( $https && 0 === strpos( $lower, 'http://' ) ) {
			$warnings[] = self::issue( $directive, $source, 'insecure', __( 'An http:// source on an HTTPS site: the browser blocks it as mixed content anyway. Load it over https://.', 'sekisho' ) );
		}
		return $warnings;
	}

	/**
	 * Whether a source is a scheme source (`https:`, `data:`).
	 *
	 * @param string $source Source.
	 * @return bool
	 */
	public static function is_scheme( $source ) {
		return (bool) preg_match( '/^[a-z][a-z0-9+.\-]*:$/i', $source );
	}

	/**
	 * Whether a source is a host source.
	 *
	 * @param string $source Source.
	 * @return bool
	 */
	public static function is_host( $source ) {
		return (bool) preg_match(
			'#^(?:[a-z][a-z0-9+.\-]*://)?(?:\*|(?:\*\.)?[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*)(?::(?:[0-9]{1,5}|\*))?(?:/[A-Za-z0-9\-._~/%!&()*+=:@]*)?$#i',
			$source
		);
	}

	/**
	 * Builds an issue.
	 *
	 * @param string $directive Directive.
	 * @param string $source    Source.
	 * @param string $code      Code.
	 * @param string $message   Message.
	 * @return array
	 */
	private static function issue( $directive, $source, $code, $message ) {
		return array(
			'directive' => $directive,
			'source'    => $source,
			'code'      => $code,
			'message'   => $message,
		);
	}
}
