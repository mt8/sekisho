<?php
/**
 * Policy model: an ordered map of directive => sources (§5.1).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * A structured Content Security Policy. Each source carries a note, the user and the time.
 */
class Policy {

	/**
	 * Fetch directives offered in v1. They fall back to `default-src` when absent.
	 */
	const FETCH_DIRECTIVES = array(
		'default-src',
		'script-src',
		'style-src',
		'img-src',
		'font-src',
		'connect-src',
		'frame-src',
		'media-src',
		'worker-src',
		'manifest-src',
		'object-src',
	);

	/**
	 * Document and navigation directives offered in v1. They do not fall back.
	 */
	const DOCUMENT_DIRECTIVES = array( 'base-uri', 'form-action', 'frame-ancestors' );

	/**
	 * Directives without sources.
	 */
	const VALUELESS_DIRECTIVES = array( 'upgrade-insecure-requests' );

	/**
	 * Directives => sources. Each source: value, note, user, time.
	 *
	 * @var array<string, array<int, array{value: string, note: string, user: int, time: int}>>
	 */
	private $directives = array();

	/**
	 * All directives offered in v1, in the order they are shown.
	 *
	 * @return string[]
	 */
	public static function known_directives() {
		return array_merge( self::FETCH_DIRECTIVES, self::DOCUMENT_DIRECTIVES, self::VALUELESS_DIRECTIVES );
	}

	/**
	 * Whether a directive is offered in v1.
	 *
	 * @param string $directive Directive.
	 * @return bool
	 */
	public static function is_known( $directive ) {
		return in_array( $directive, self::known_directives(), true );
	}

	/**
	 * Folds `script-src-elem`, `script-src-attr`, `style-src-elem` and `style-src-attr`
	 * into their parent directive.
	 *
	 * @param string $directive Directive.
	 * @return string
	 */
	public static function fold( $directive ) {
		$directive = strtolower( trim( (string) $directive ) );
		if ( preg_match( '/^(script-src|style-src)-(elem|attr)$/', $directive, $m ) ) {
			return $m[1];
		}
		return $directive;
	}

	/**
	 * The starter policy (§5.2).
	 *
	 * @param string $note Note for every source.
	 * @param int    $user User id.
	 * @param int    $time Time.
	 * @return Policy
	 */
	public static function starter( $note = '', $user = 0, $time = 0 ) {
		$values = array(
			'default-src'     => array( "'self'" ),
			'script-src'      => array( "'self'", "'unsafe-inline'" ),
			'style-src'       => array( "'self'", "'unsafe-inline'" ),
			'img-src'         => array( "'self'", 'data:' ),
			'font-src'        => array( "'self'", 'data:' ),
			'connect-src'     => array( "'self'" ),
			'frame-src'       => array( "'self'" ),
			'worker-src'      => array( "'self'", 'blob:' ),
			'object-src'      => array( "'none'" ),
			'base-uri'        => array( "'self'" ),
			'form-action'     => array( "'self'" ),
			'frame-ancestors' => array( "'self'" ),
		);
		return self::from_values( $values, $note, $user, $time );
	}

	/**
	 * Builds a policy from directive => list of source strings.
	 *
	 * @param array  $values Directive => string[].
	 * @param string $note   Note for every source.
	 * @param int    $user   User id.
	 * @param int    $time   Time.
	 * @return Policy
	 */
	public static function from_values( array $values, $note = '', $user = 0, $time = 0 ) {
		$policy = new self();
		foreach ( $values as $directive => $sources ) {
			$policy->set_directive( (string) $directive );
			foreach ( (array) $sources as $source ) {
				$policy->add_source( (string) $directive, (string) $source, $note, $user, $time );
			}
		}
		return $policy;
	}

	/**
	 * Builds a policy from its stored array form.
	 *
	 * @param mixed $data Stored array: directive => list of source arrays (or strings).
	 * @return Policy
	 */
	public static function from_array( $data ) {
		$policy = new self();
		if ( ! is_array( $data ) ) {
			return $policy;
		}
		foreach ( $data as $directive => $sources ) {
			$directive = strtolower( trim( (string) $directive ) );
			if ( '' === $directive ) {
				continue;
			}
			$policy->set_directive( $directive );
			foreach ( (array) $sources as $source ) {
				if ( is_array( $source ) ) {
					$policy->add_source(
						$directive,
						isset( $source['value'] ) ? (string) $source['value'] : '',
						isset( $source['note'] ) ? (string) $source['note'] : '',
						isset( $source['user'] ) ? (int) $source['user'] : 0,
						isset( $source['time'] ) ? (int) $source['time'] : 0
					);
				} elseif ( is_scalar( $source ) ) {
					$policy->add_source( $directive, (string) $source );
				}
			}
		}
		return $policy;
	}

	/**
	 * Stored array form.
	 *
	 * @return array
	 */
	public function to_array() {
		return $this->directives;
	}

	/**
	 * Directive => list of source strings.
	 *
	 * @return array<string, string[]>
	 */
	public function values() {
		$out = array();
		foreach ( $this->directives as $directive => $sources ) {
			$out[ $directive ] = array_map(
				static function ( $s ) {
					return $s['value'];
				},
				$sources
			);
		}
		return $out;
	}

	/**
	 * Directive names in order.
	 *
	 * @return string[]
	 */
	public function directives() {
		return array_keys( $this->directives );
	}

	/**
	 * Whether the policy has a directive.
	 *
	 * @param string $directive Directive.
	 * @return bool
	 */
	public function has( $directive ) {
		return array_key_exists( $directive, $this->directives );
	}

	/**
	 * Source entries of a directive.
	 *
	 * @param string $directive Directive.
	 * @return array
	 */
	public function sources( $directive ) {
		return $this->has( $directive ) ? $this->directives[ $directive ] : array();
	}

	/**
	 * Source strings of a directive.
	 *
	 * @param string $directive Directive.
	 * @return string[]
	 */
	public function source_values( $directive ) {
		$values = $this->values();
		return isset( $values[ $directive ] ) ? $values[ $directive ] : array();
	}

	/**
	 * Whether a directive contains a source (exact, case-insensitive for keywords and schemes).
	 *
	 * @param string $directive Directive.
	 * @param string $value     Source.
	 * @return bool
	 */
	public function has_source( $directive, $value ) {
		foreach ( $this->sources( $directive ) as $source ) {
			if ( strtolower( $source['value'] ) === strtolower( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The directive that applies to a fetch: the directive itself, or `default-src` when absent.
	 *
	 * @param string $directive Directive (folded).
	 * @return string|null Null when nothing applies.
	 */
	public function effective_directive( $directive ) {
		$directive = self::fold( $directive );
		if ( $this->has( $directive ) ) {
			return $directive;
		}
		if ( in_array( $directive, self::FETCH_DIRECTIVES, true ) && $this->has( 'default-src' ) ) {
			return 'default-src';
		}
		return null;
	}

	/**
	 * Adds a directive (no-op when present).
	 *
	 * @param string $directive Directive.
	 * @return void
	 */
	public function set_directive( $directive ) {
		if ( ! $this->has( $directive ) ) {
			$this->directives[ $directive ] = array();
		}
	}

	/**
	 * Removes a directive.
	 *
	 * @param string $directive Directive.
	 * @return void
	 */
	public function remove_directive( $directive ) {
		unset( $this->directives[ $directive ] );
	}

	/**
	 * Adds a source to a directive (creates the directive). Duplicates are ignored.
	 *
	 * @param string $directive Directive.
	 * @param string $value     Source expression.
	 * @param string $note      Why it is there.
	 * @param int    $user      User id.
	 * @param int    $time      Time.
	 * @return bool Whether it was added.
	 */
	public function add_source( $directive, $value, $note = '', $user = 0, $time = 0 ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return false;
		}
		$this->set_directive( $directive );
		if ( $this->has_source( $directive, $value ) ) {
			return false;
		}
		$this->directives[ $directive ][] = array(
			'value' => $value,
			'note'  => (string) $note,
			'user'  => (int) $user,
			'time'  => (int) $time,
		);
		return true;
	}

	/**
	 * Removes a source from a directive.
	 *
	 * @param string $directive Directive.
	 * @param string $value     Source.
	 * @return void
	 */
	public function remove_source( $directive, $value ) {
		if ( ! $this->has( $directive ) ) {
			return;
		}
		$this->directives[ $directive ] = array_values(
			array_filter(
				$this->directives[ $directive ],
				static function ( $s ) use ( $value ) {
					return strtolower( $s['value'] ) !== strtolower( $value );
				}
			)
		);
	}

	/**
	 * Sets the note of a source.
	 *
	 * @param string $directive Directive.
	 * @param string $value     Source.
	 * @param string $note      Note.
	 * @return void
	 */
	public function set_note( $directive, $value, $note ) {
		foreach ( $this->sources( $directive ) as $i => $source ) {
			if ( strtolower( $source['value'] ) === strtolower( $value ) ) {
				$this->directives[ $directive ][ $i ]['note'] = (string) $note;
			}
		}
	}

	/**
	 * Copies notes, users and times of sources that are also in another policy
	 * (used after parsing raw text, so unchanged sources keep their history).
	 *
	 * @param Policy $previous Previous policy.
	 * @return void
	 */
	public function inherit_notes( Policy $previous ) {
		foreach ( $this->directives as $directive => $sources ) {
			foreach ( $sources as $i => $source ) {
				foreach ( $previous->sources( $directive ) as $old ) {
					if ( strtolower( $old['value'] ) === strtolower( $source['value'] ) ) {
						$this->directives[ $directive ][ $i ]['note'] = $old['note'];
						$this->directives[ $directive ][ $i ]['user'] = $old['user'];
						$this->directives[ $directive ][ $i ]['time'] = $old['time'];
					}
				}
			}
		}
	}

	/**
	 * Fills empty notes, users and times of sources (new sources get the revision note).
	 *
	 * @param string $note Note.
	 * @param int    $user User.
	 * @param int    $time Time.
	 * @return void
	 */
	public function fill_missing( $note, $user, $time ) {
		foreach ( $this->directives as $directive => $sources ) {
			foreach ( $sources as $i => $source ) {
				if ( '' === $source['note'] && '' !== (string) $note ) {
					$this->directives[ $directive ][ $i ]['note'] = (string) $note;
				}
				if ( 0 === $source['time'] ) {
					$this->directives[ $directive ][ $i ]['user'] = (int) $user;
					$this->directives[ $directive ][ $i ]['time'] = (int) $time;
				}
			}
		}
	}

	/**
	 * Whether two policies have the same directives and sources (notes ignored).
	 *
	 * @param Policy $other Other policy.
	 * @return bool
	 */
	public function same_as( Policy $other ) {
		$a = $this->values();
		$b = $other->values();
		if ( array_keys( $a ) !== array_keys( $b ) ) {
			return false;
		}
		foreach ( $a as $directive => $sources ) {
			if ( array_map( 'strtolower', $sources ) !== array_map( 'strtolower', $b[ $directive ] ) ) {
				return false;
			}
		}
		return true;
	}
}
