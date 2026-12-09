<?php
/**
 * Reads the HTML a visitor receives and lists what it loads that a policy does not allow (§6.4).
 *
 * Reports only come from browsers that received the policy. With reports from administrators
 * only, nothing tells what visitors' pages load: analytics and advertising tags are often
 * left out for logged-in administrators. This looks at the page itself. It finds what is
 * written in the HTML, not what scripts load afterwards.
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Review\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Page scan.
 */
class Page_Scan {

	const MAX_BYTES    = 1048576;
	const MAX_FINDINGS = 50;

	/**
	 * What the HTML refers to, as directive and origin.
	 *
	 * @param string $html     HTML.
	 * @param string $page_url URL of the page (relative addresses resolve against it).
	 * @return array[] Each: directive, origin (`https://host[:port]`, `data:` or `blob:`), tag.
	 */
	public static function references( $html, $page_url ) {
		$page_origin = self::origin( $page_url, '' );
		if ( '' === $page_origin || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return array();
		}
		$scheme = (string) strtok( $page_origin, ':' );
		$tags   = new \WP_HTML_Tag_Processor( substr( (string) $html, 0, self::MAX_BYTES ) );
		$out    = array();
		$add    = static function ( $directive, $url, $tag ) use ( &$out, $page_origin, $scheme ) {
			$origin = self::origin( $url, $page_origin, $scheme );
			if ( '' !== $origin ) {
				$out[ $directive . '|' . $origin ] = array(
					'directive' => $directive,
					'origin'    => $origin,
					'tag'       => $tag,
				);
			}
		};

		while ( $tags->next_tag() ) {
			$tag  = strtolower( (string) $tags->get_tag() );
			$attr = static function ( $name ) use ( $tags ) {
				$value = $tags->get_attribute( $name );
				return is_string( $value ) ? trim( $value ) : '';
			};
			switch ( $tag ) {
				case 'script':
					$add( 'script-src', $attr( 'src' ), $tag );
					break;
				case 'link':
					$rel = ' ' . strtolower( $attr( 'rel' ) ) . ' ';
					$as  = strtolower( $attr( 'as' ) );
					$map = array(
						'script' => 'script-src',
						'style'  => 'style-src',
						'font'   => 'font-src',
						'image'  => 'img-src',
					);
					if ( false !== strpos( $rel, ' stylesheet ' ) ) {
						$add( 'style-src', $attr( 'href' ), $tag );
					} elseif ( false !== strpos( $rel, ' modulepreload ' ) ) {
						$add( 'script-src', $attr( 'href' ), $tag );
					} elseif ( false !== strpos( $rel, ' preload ' ) && isset( $map[ $as ] ) ) {
						$add( $map[ $as ], $attr( 'href' ), $tag );
					} elseif ( false !== strpos( $rel, ' icon ' ) || false !== strpos( $rel, ' apple-touch-icon ' ) ) {
						$add( 'img-src', $attr( 'href' ), $tag );
					} elseif ( false !== strpos( $rel, ' manifest ' ) ) {
						$add( 'manifest-src', $attr( 'href' ), $tag );
					}
					break;
				case 'img':
					// Lazy loading scripts keep the real address in a data attribute.
					foreach ( array( 'src', 'data-src', 'data-lazy-src' ) as $name ) {
						$add( 'img-src', $attr( $name ), $tag );
					}
					foreach ( self::srcset( $attr( 'srcset' ) ) as $url ) {
						$add( 'img-src', $url, $tag );
					}
					break;
				case 'source':
					foreach ( self::srcset( $attr( 'srcset' ) ) as $url ) {
						$add( 'img-src', $url, $tag );
					}
					$add( 'media-src', $attr( 'src' ), $tag );
					break;
				case 'video':
					$add( 'img-src', $attr( 'poster' ), $tag );
					$add( 'media-src', $attr( 'src' ), $tag );
					break;
				case 'audio':
				case 'track':
					$add( 'media-src', $attr( 'src' ), $tag );
					break;
				case 'iframe':
					foreach ( array( 'src', 'data-src', 'data-lazy-src' ) as $name ) {
						$add( 'frame-src', $attr( $name ), $tag );
					}
					break;
				case 'form':
					$add( 'form-action', $attr( 'action' ), $tag );
					break;
				case 'object':
					$add( 'object-src', $attr( 'data' ), $tag );
					break;
				case 'embed':
					$add( 'object-src', $attr( 'src' ), $tag );
					break;
				case 'base':
					$add( 'base-uri', $attr( 'href' ), $tag );
					break;
			}
		}
		return array_values( $out );
	}

	/**
	 * References in the HTML that a policy does not allow.
	 *
	 * @param string $html     HTML.
	 * @param string $page_url URL of the page.
	 * @param Policy $policy   Policy.
	 * @return array[] Each: directive, source, tag. At most MAX_FINDINGS.
	 */
	public static function scan( $html, $page_url, Policy $policy ) {
		$page_origin = self::origin( $page_url, '' );
		$out         = array();
		foreach ( self::references( $html, $page_url ) as $ref ) {
			if ( self::allowed( $policy, $ref['directive'], $ref['origin'], $page_origin ) ) {
				continue;
			}
			$out[] = array(
				'directive' => $ref['directive'],
				'source'    => $ref['origin'],
				'tag'       => $ref['tag'],
			);
			if ( count( $out ) >= self::MAX_FINDINGS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether a policy allows an origin for a directive.
	 *
	 * @param Policy $policy    Policy.
	 * @param string $directive Directive.
	 * @param string $origin    Origin, `data:` or `blob:`.
	 * @param string $page_origin Origin of the page.
	 * @return bool
	 */
	public static function allowed( Policy $policy, $directive, $origin, $page_origin ) {
		$effective = $policy->effective_directive( $directive );
		if ( null === $effective ) {
			return true;
		}
		$scheme      = (string) strtok( $origin, ':' );
		$self_scheme = (string) strtok( $page_origin, ':' );
		$network     = in_array( $scheme, array( 'http', 'https', 'ws', 'wss' ), true );
		foreach ( $policy->source_values( $effective ) as $source ) {
			$source = strtolower( $source );
			if ( "'self'" === $source ) {
				if ( $origin === $page_origin ) {
					return true;
				}
				continue;
			}
			if ( '*' === $source ) {
				if ( $network ) {
					return true;
				}
				continue;
			}
			if ( "'" === $source[0] ) {
				continue;
			}
			if ( preg_match( '/^[a-z][a-z0-9+.\-]*:$/', $source ) ) {
				if ( $source === $scheme . ':' ) {
					return true;
				}
				continue;
			}
			if ( ! $network ) {
				continue;
			}
			// A host without a scheme takes the scheme of the page.
			$pattern = false === strpos( $source, '://' ) ? $self_scheme . '://' . $source : $source;
			if ( Catalog::source_matches( $pattern, $origin ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The addresses in a srcset attribute.
	 *
	 * @param string $srcset Attribute value.
	 * @return string[]
	 */
	private static function srcset( $srcset ) {
		$out = array();
		foreach ( explode( ',', (string) $srcset ) as $candidate ) {
			$url = (string) strtok( trim( $candidate ), " \t\n" );
			if ( '' !== $url && 0 !== strpos( $url, 'data:' ) ) {
				$out[] = $url;
			}
		}
		// A data: address contains commas, so it is looked at as a whole.
		if ( 0 === strpos( ltrim( (string) $srcset ), 'data:' ) ) {
			$out[] = 'data:';
		}
		return $out;
	}

	/**
	 * Origin of an address: `scheme://host[:port]` without a default port, `data:`, `blob:`,
	 * the page's origin for a relative address, or '' for what no fetch directive covers
	 * (empty, a fragment, `javascript:`, `mailto:`, `about:blank`).
	 *
	 * @param string $url    Address.
	 * @param string $page_origin   Origin of the page ('' while working it out).
	 * @param string $scheme Scheme of the page.
	 * @return string
	 */
	private static function origin( $url, $page_origin, $scheme = 'https' ) {
		$url = trim( (string) $url );
		if ( '' === $url || '#' === $url[0] ) {
			return '';
		}
		if ( 0 === strpos( $url, '//' ) ) {
			$url = $scheme . ':' . $url;
		}
		if ( preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $url, $m ) ) {
			$found = strtolower( $m[1] );
			if ( in_array( $found, array( 'data', 'blob' ), true ) ) {
				return $found . ':';
			}
			if ( ! in_array( $found, array( 'http', 'https', 'ws', 'wss' ), true ) ) {
				return '';
			}
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return '';
			}
			$host = strtolower( $parts['host'] );
			if ( ! preg_match( '/^[a-z0-9.\-\[\]:]+$/', $host ) ) {
				return '';
			}
			$default = array(
				'http'  => 80,
				'ws'    => 80,
				'https' => 443,
				'wss'   => 443,
			);
			$port    = isset( $parts['port'] ) && (int) $parts['port'] !== $default[ $found ] ? ':' . (int) $parts['port'] : '';
			return $found . '://' . $host . $port;
		}
		// Relative: the page's own origin.
		return $page_origin;
	}
}
