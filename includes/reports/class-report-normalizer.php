<?php
/**
 * Turns both report formats into one record shape (§7.3).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Report normalizer. Pure: no WordPress state.
 */
class Report_Normalizer {

	const MAX_REPORTS = 20;

	const LEN_DIRECTIVE = 40;
	const LEN_SOURCE    = 255;
	const LEN_FILE      = 255;
	const LEN_PAGE      = 255;
	const LEN_SAMPLE    = 40;

	// Browser flags, merged with a bitwise OR in the table.
	const BROWSER_CHROME  = 1;
	const BROWSER_FIREFOX = 2;
	const BROWSER_SAFARI  = 4;
	const BROWSER_EDGE    = 8;
	const BROWSER_OTHER   = 16;
	const BROWSER_IN_APP  = 32;
	const BROWSER_REGULAR = 64; // Not an in-app browser, so "in-app only" can be told after merging.

	/**
	 * Keywords browsers put in the blocked URL.
	 */
	const KEYWORDS = array( 'inline', 'eval', 'wasm-eval', 'data', 'blob', 'self', 'trusted-types-policy', 'trusted-types-sink' );

	/**
	 * Extracts raw reports from a request body.
	 *
	 * @param string $content_type Content-Type (parameters are ignored).
	 * @param string $body         Body.
	 * @return array[] Raw reports in the `report-uri` field names (document-uri, blocked-uri, …).
	 */
	public function parse_body( $content_type, $body ) {
		$type = strtolower( trim( explode( ';', (string) $content_type )[0] ) );
		if ( ! in_array( $type, array( 'application/csp-report', 'application/reports+json', 'application/json' ), true ) ) {
			return array();
		}
		$data = json_decode( (string) $body, true );
		if ( ! is_array( $data ) ) {
			return array();
		}

		$reports = array();
		if ( isset( $data['csp-report'] ) && is_array( $data['csp-report'] ) ) {
			$reports[] = $data['csp-report'];
		} elseif ( self::is_list( $data ) ) {
			foreach ( array_slice( $data, 0, self::MAX_REPORTS ) as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['type'] ) || 'csp-violation' !== $item['type'] || ! isset( $item['body'] ) || ! is_array( $item['body'] ) ) {
					continue;
				}
				$reports[] = self::from_reporting_api( $item );
			}
		} elseif ( isset( $data['type'] ) && 'csp-violation' === $data['type'] && isset( $data['body'] ) && is_array( $data['body'] ) ) {
			$reports[] = self::from_reporting_api( $data );
		}
		return array_slice( $reports, 0, self::MAX_REPORTS );
	}

	/**
	 * Maps a Reporting API report to the `report-uri` field names.
	 *
	 * @param array $item Report.
	 * @return array
	 */
	private static function from_reporting_api( array $item ) {
		$body = $item['body'];
		$map  = array(
			'documentURL'        => 'document-uri',
			'blockedURL'         => 'blocked-uri',
			'effectiveDirective' => 'effective-directive',
			'violatedDirective'  => 'violated-directive',
			'sourceFile'         => 'source-file',
			'sample'             => 'script-sample',
			'disposition'        => 'disposition',
		);
		$out  = array();
		foreach ( $map as $from => $to ) {
			if ( isset( $body[ $from ] ) && is_scalar( $body[ $from ] ) ) {
				$out[ $to ] = (string) $body[ $from ];
			}
		}
		if ( ! isset( $out['document-uri'] ) && isset( $item['url'] ) && is_scalar( $item['url'] ) ) {
			$out['document-uri'] = (string) $item['url'];
		}
		return $out;
	}

	/**
	 * Normalizes one raw report.
	 *
	 * @param array    $raw        Raw report (report-uri field names).
	 * @param string[] $site_hosts Hosts that count as this site.
	 * @param bool     $samples    Keep a sample.
	 * @return array|null Record, or null when the report is dropped.
	 */
	public function normalize( array $raw, array $site_hosts, $samples = false ) {
		$document = self::str( $raw, 'document-uri' );
		$doc      = self::parse_url( $document );
		if ( ! $doc || ! in_array( $doc['host'], array_map( 'strtolower', $site_hosts ), true ) ) {
			return null;
		}

		$directive = strtolower( self::str( $raw, 'effective-directive' ) );
		if ( '' === $directive ) {
			$violated  = trim( self::str( $raw, 'violated-directive' ) );
			$directive = strtolower( (string) strtok( $violated, " \t" ) );
		}
		if ( ! preg_match( '/^[a-z][a-z\-]{0,39}$/', $directive ) ) {
			return null;
		}

		$origin = $doc['scheme'] . '://' . $doc['host'] . ( null !== $doc['port'] ? ':' . $doc['port'] : '' );
		$source = $this->source( self::str( $raw, 'blocked-uri' ), $directive, $origin );
		if ( '' === $source ) {
			return null;
		}

		$file   = '';
		$sfile  = self::str( $raw, 'source-file' );
		$parsed = self::parse_url( $sfile );
		if ( $parsed ) {
			$file_origin = $parsed['scheme'] . '://' . $parsed['host'] . ( null !== $parsed['port'] ? ':' . $parsed['port'] : '' );
			$file        = $file_origin === $origin ? $parsed['path'] : $file_origin;
		} elseif ( '' !== $sfile ) {
			$file = self::keyword_or_scheme( $sfile );
		}

		$sample = '';
		if ( $samples ) {
			$sample = self::clean( self::str( $raw, 'script-sample' ), self::LEN_SAMPLE );
		}

		return array(
			'directive'   => self::clamp( $directive, self::LEN_DIRECTIVE ),
			'source'      => self::clamp( $source, self::LEN_SOURCE ),
			'source_file' => self::clamp( $file, self::LEN_FILE ),
			'page'        => self::clamp( '' === $doc['path'] ? '/' : $doc['path'], self::LEN_PAGE ),
			'sample'      => $sample,
		);
	}

	/**
	 * Reduces a blocked URL to its origin, or a keyword.
	 *
	 * @param string $blocked   Blocked URL as reported.
	 * @param string $directive Directive.
	 * @param string $origin    Origin of the document.
	 * @return string
	 */
	public function source( $blocked, $directive, $origin ) {
		$blocked = trim( (string) $blocked );
		if ( '' === $blocked ) {
			// Safari sends an empty blocked URL for inline code.
			return preg_match( '/^(script|style)-src/', $directive ) ? 'inline' : '';
		}
		$lower = strtolower( $blocked );
		if ( in_array( $lower, self::KEYWORDS, true ) ) {
			return 'self' === $lower ? $origin : $lower;
		}
		$parsed = self::parse_url( $blocked );
		if ( $parsed ) {
			return $parsed['scheme'] . '://' . $parsed['host'] . ( null !== $parsed['port'] ? ':' . $parsed['port'] : '' );
		}
		if ( preg_match( '/^[a-z][a-z\-]{0,30}-extension$/', $lower ) ) {
			// Firefox reports a bare "moz-extension".
			return $lower . ':';
		}
		return self::keyword_or_scheme( $blocked );
	}

	/**
	 * A non-HTTP URL reduced to its scheme (`data`, `blob`, `chrome-extension`), or ''.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function keyword_or_scheme( $value ) {
		if ( preg_match( '/^([a-z][a-z0-9+.\-]{0,30}):/i', $value, $m ) ) {
			$scheme = strtolower( $m[1] );
			return in_array( $scheme, array( 'data', 'blob' ), true ) ? $scheme : $scheme . ':';
		}
		return '';
	}

	/**
	 * Browser flags from a User-Agent. The User-Agent itself is never stored.
	 *
	 * @param string $user_agent User-Agent.
	 * @return int
	 */
	public static function browser_flags( $user_agent ) {
		$ua    = (string) $user_agent;
		$flags = 0;
		if ( preg_match( '/Edg(e|A|iOS)?\//', $ua ) ) {
			$flags |= self::BROWSER_EDGE;
		} elseif ( preg_match( '/Firefox\/|FxiOS\//', $ua ) ) {
			$flags |= self::BROWSER_FIREFOX;
		} elseif ( preg_match( '/Chrome\/|CriOS\/|Chromium\//', $ua ) ) {
			$flags |= self::BROWSER_CHROME;
		} elseif ( preg_match( '/Safari\//', $ua ) && preg_match( '/Version\//', $ua ) ) {
			$flags |= self::BROWSER_SAFARI;
		} else {
			$flags |= self::BROWSER_OTHER;
		}
		if ( preg_match( '/FBAN|FBAV|FB_IAB|Instagram|Line\/|MicroMessenger|Twitter|TikTok|musical_ly|Snapchat|Pinterest|LinkedInApp|GSA\/|; wv\)|WebView/i', $ua ) ) {
			$flags |= self::BROWSER_IN_APP;
		} else {
			$flags |= self::BROWSER_REGULAR;
		}
		return $flags;
	}

	/**
	 * Labels of browser flags.
	 *
	 * @param int $flags Flags.
	 * @return string[]
	 */
	public static function browser_labels( $flags ) {
		$labels = array(
			self::BROWSER_CHROME  => 'Chrome',
			self::BROWSER_FIREFOX => 'Firefox',
			self::BROWSER_SAFARI  => 'Safari',
			self::BROWSER_EDGE    => 'Edge',
			self::BROWSER_OTHER   => __( 'other', 'sekisho' ),
			self::BROWSER_IN_APP  => __( 'in-app', 'sekisho' ),
		);
		$out    = array();
		foreach ( $labels as $flag => $label ) {
			if ( (int) $flags & $flag ) {
				$out[] = $label;
			}
		}
		return $out;
	}

	/**
	 * Parses an http(s), ws(s) URL into scheme, host, port (null when default) and path.
	 *
	 * @param string $url URL.
	 * @return array|null
	 */
	private static function parse_url( $url ) {
		if ( ! preg_match( '~^(https?|wss?)://~i', $url ) ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$scheme  = strtolower( $parts['scheme'] );
		$port    = isset( $parts['port'] ) ? (int) $parts['port'] : null;
		$default = array(
			'http'  => 80,
			'ws'    => 80,
			'https' => 443,
			'wss'   => 443,
		);
		if ( null !== $port && $default[ $scheme ] === $port ) {
			$port = null;
		}
		$host = strtolower( $parts['host'] );
		if ( ! preg_match( '/^[a-z0-9.\-\[\]:]+$/', $host ) ) {
			return null;
		}
		$path = isset( $parts['path'] ) ? self::clean( $parts['path'], self::LEN_PAGE ) : '';
		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
			'path'   => $path,
		);
	}

	/**
	 * A string field.
	 *
	 * @param array  $raw Raw report.
	 * @param string $key Key.
	 * @return string
	 */
	private static function str( array $raw, $key ) {
		return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
	}

	/**
	 * Removes control characters and clamps.
	 *
	 * @param string $value  Value.
	 * @param int    $length Max characters.
	 * @return string
	 */
	private static function clean( $value, $length ) {
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', (string) $value );
		if ( ! preg_match( '//u', $value ) ) {
			$value = (string) preg_replace( '/[^\x20-\x7E]/', '?', $value );
		}
		return self::clamp( trim( $value ), $length );
	}

	/**
	 * Clamps a string to a number of characters.
	 *
	 * @param string $value  Value.
	 * @param int    $length Max characters.
	 * @return string
	 */
	private static function clamp( $value, $length ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( (string) $value, 0, $length, 'UTF-8' );
		}
		return substr( (string) $value, 0, $length );
	}

	/**
	 * Whether an array is a list (array_is_list() is PHP 8.1+).
	 *
	 * @param array $data Array.
	 * @return bool
	 */
	private static function is_list( array $data ) {
		return array() === $data || array_keys( $data ) === range( 0, count( $data ) - 1 );
	}
}
