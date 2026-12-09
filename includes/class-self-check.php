<?php
/**
 * Self-check: is the header really on the response? (§6.4)
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Policy\Policy_Serializer;

defined( 'ABSPATH' ) || exit;

/**
 * Self-check with loopback requests to the site's own pages: the front page, and the paths
 * listed in the settings. These are the only HTTP requests the plugin makes, and only when the
 * user starts the check (button, WP-CLI, Site Health).
 */
class Self_Check {

	const OPTION = 'sekisho_check';

	/**
	 * Runs the check and stores the result. The front page is always checked, first.
	 *
	 * @param string[]|null $paths Other pages to check (paths). Null: the ones in the settings.
	 * @return array Result.
	 */
	public static function run( $paths = null ) {
		$paths    = Settings::sanitize_paths( null === $paths ? (array) Settings::get( 'check_paths' ) : (array) $paths );
		$expected = self::expected();
		$mode     = Workflow::state()['mode'];

		$url       = home_url( '/' );
		$responses = array( self::fetch( $url ), self::fetch( $url ) );
		$variant   = self::variant_url( $url );
		$other     = $variant ? self::fetch( $variant ) : null;
		$result    = self::analyze( $expected, $responses, $other, $mode, $variant );
		$pages     = array( '/' );
		$scan      = self::scan_page( $responses[0], $url, '/' );

		// When the site does not answer at all, the other pages would only repeat the failure.
		if ( '' === $responses[0]['error'] ) {
			foreach ( $paths as $path ) {
				$url     = home_url( $path );
				$first   = self::fetch( $url );
				$one     = self::analyze( $expected, array( $first, self::fetch( $url ) ), null, $mode, '', $path );
				$result  = self::result( array_merge( $result['items'], $one['items'] ) );
				$pages[] = $path;
				$scan    = array_merge( $scan, self::scan_page( $first, $url, $path ) );
			}
		}
		$result             = self::result( array_merge( $result['items'], self::scan_items( $scan ) ) );
		$result['scan']     = $scan;
		$result['pages']    = $pages;
		$result['audience'] = 'plugin' === $mode ? Workflow::audience() : Workflow::AUDIENCE_EVERYONE;
		update_option( self::OPTION, $result, false );
		return $result;
	}

	/**
	 * What the HTML of a page loads that the working policy does not allow (see Page_Scan).
	 *
	 * @param array  $response From fetch().
	 * @param string $url      URL of the page.
	 * @param string $page     Path of the page.
	 * @return array[] Each: page, directive, source, tag.
	 */
	private static function scan_page( array $response, $url, $page ) {
		if ( '' !== $response['error'] || $response['code'] < 200 || $response['code'] >= 300 || Workflow::STAGE_OFF === Workflow::stage() ) {
			return array();
		}
		$out = array();
		foreach ( Page_Scan::scan( $response['body'], $url, Workflow::working_policy()['policy'] ) as $finding ) {
			$out[] = array_merge( array( 'page' => $page ), $finding );
		}
		return $out;
	}

	/**
	 * One item per page for the findings of the scan.
	 *
	 * @param array[] $scan From scan_page().
	 * @return array Items.
	 */
	public static function scan_items( array $scan ) {
		$by_page = array();
		foreach ( $scan as $finding ) {
			$by_page[ $finding['page'] ][] = $finding['directive'] . ' ' . $finding['source'];
		}
		$items = array();
		foreach ( $by_page as $page => $list ) {
			$list  = array_values( array_unique( $list ) );
			$shown = implode( ', ', array_slice( $list, 0, 10 ) );
			$more  = count( $list ) - 10;
			if ( $more > 0 ) {
				/* translators: %d: number of sources. */
				$shown .= ' ' . sprintf( _n( '… and %d more.', '… and %d more.', $more, 'sekisho' ), $more );
			}
			$item = self::item(
				'recommended',
				'scan',
				__( 'The page loads what the policy does not allow', 'sekisho' ),
				/* translators: %s: list of directives and sources. */
				sprintf( __( 'Written in the HTML a visitor receives: %s. With the policy enforced, browsers block these for visitors: allow them on the Policy tab, or remove them from the page. What scripts load afterwards is not found this way.', 'sekisho' ), $shown )
			);
			$item['page'] = $page;
			$items[]      = $item;
		}
		return $items;
	}

	/**
	 * The last result, or null.
	 *
	 * @return array|null
	 */
	public static function last() {
		$result = get_option( self::OPTION, null );
		return is_array( $result ) ? $result : null;
	}

	/**
	 * GET without following redirects.
	 *
	 * @param string $url URL.
	 * @return array{error: string, code: int, headers: array, body: string}
	 */
	private static function fetch( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter for loopback requests.
				'user-agent'  => 'Sekisho self-check; WordPress/' . get_bloginfo( 'version' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'error'   => $response->get_error_message(),
				'code'    => 0,
				'headers' => array(),
				'body'    => '',
			);
		}
		$headers = array();
		foreach ( array( 'content-security-policy', 'content-security-policy-report-only', 'reporting-endpoints' ) as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );
			if ( is_array( $value ) ) {
				$headers[ $name ] = array_values( array_map( 'strval', $value ) );
			} elseif ( '' !== (string) $value ) {
				$headers[ $name ] = array( (string) $value );
			}
		}
		return array(
			'error'   => '',
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $headers,
			'body'    => substr( (string) wp_remote_retrieve_body( $response ), 0, 512 * 1024 ),
		);
	}

	/**
	 * The other host variant (www / non-www), or ''.
	 *
	 * @param string $url Home URL.
	 * @return string
	 */
	public static function variant_url( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host || 'localhost' === $host || filter_var( $host, FILTER_VALIDATE_IP ) || false === strpos( $host, '.' ) ) {
			return '';
		}
		$other = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
		return (string) preg_replace( '~^(https?://)' . preg_quote( $host, '~' ) . '~i', '$1' . $other, $url, 1 );
	}

	/**
	 * What a visitor should receive: header name => policy without reporting directives,
	 * plus the revision ids.
	 *
	 * @return array{policies: array, revs: array}
	 */
	public static function expected() {
		$state      = Workflow::state();
		$serializer = new Policy_Serializer();
		$policies   = array();
		$revs       = array();
		$map        = array(
			'content-security-policy'             => (int) $state['enforced'],
			'content-security-policy-report-only' => (int) $state['candidate'],
		);
		// The check is not logged in. With reports from administrators only, a visitor receives
		// the enforced policy without a report address, and no Report-Only policy.
		$silent = 'plugin' === $state['mode'] && Workflow::AUDIENCE_ADMINS === Workflow::audience( $state );
		if ( $silent ) {
			unset( $map['content-security-policy-report-only'] );
		}
		foreach ( $map as $name => $id ) {
			$policy = $id ? Workflow::revision_policy( $id ) : null;
			if ( $policy instanceof Policy ) {
				$policies[ $name ] = self::normalize_policy( $serializer->serialize( $policy ) );
				if ( ! $silent ) {
					$revs[ $name ] = $id;
				}
			}
		}
		return array(
			'policies' => $policies,
			'revs'     => $revs,
			'silent'   => $silent && ! $policies && Workflow::STAGE_OFF !== Workflow::stage( $state ),
		);
	}

	/**
	 * Policy text without reporting directives and 'report-sample', whitespace normalized.
	 *
	 * @param string $value Header value (one policy).
	 * @return string
	 */
	public static function normalize_policy( $value ) {
		$parts = array();
		foreach ( explode( ';', strtolower( (string) $value ) ) as $part ) {
			$tokens = preg_split( '/\s+/', trim( $part ), -1, PREG_SPLIT_NO_EMPTY );
			if ( ! $tokens || in_array( $tokens[0], array( 'report-uri', 'report-to' ), true ) ) {
				continue;
			}
			$tokens  = array_values( array_diff( $tokens, array( "'report-sample'" ) ) );
			$parts[] = implode( ' ', $tokens );
		}
		return implode( '; ', $parts );
	}

	/**
	 * Analyzes the two responses of one page. Pure, for tests.
	 *
	 * @param array      $expected  From expected().
	 * @param array      $responses Two responses from fetch().
	 * @param array|null $variant   Response of the other host variant, or null.
	 * @param string     $mode      plugin|server.
	 * @param string     $variant_url URL of the other host variant.
	 * @param string     $page      Path of the page the responses are for.
	 * @return array{status: string, time: int, items: array}
	 */
	public static function analyze( array $expected, array $responses, $variant, $mode, $variant_url = '', $page = '/' ) {
		$items = self::analyze_page( $expected, $responses, $variant, $mode, $variant_url, $page );
		foreach ( $items as $index => $item ) {
			$items[ $index ]['page'] = $page;
		}
		return self::result( $items );
	}

	/**
	 * The items for one page.
	 *
	 * @param array      $expected  From expected().
	 * @param array      $responses Two responses from fetch().
	 * @param array|null $variant   Response of the other host variant, or null.
	 * @param string     $mode      plugin|server.
	 * @param string     $variant_url URL of the other host variant.
	 * @param string     $page      Path of the page.
	 * @return array Items.
	 */
	private static function analyze_page( array $expected, array $responses, $variant, $mode, $variant_url, $page ) {
		$items = array();
		$first = $responses[0];

		if ( '' !== $first['error'] || $first['code'] < 200 || $first['code'] >= 400 ) {
			// No connection at all: the check could not run, which says nothing about the header.
			// An error status from the site itself (404, 500) is a problem with that page.
			$items[] = self::item(
				'' !== $first['error'] ? 'recommended' : 'critical',
				'' !== $first['error'] ? 'unreachable' : 'loopback',
				__( 'The page could not be fetched', 'sekisho' ),
				'' !== $first['error']
					/* translators: %s: error message. */
					? sprintf( __( 'The loopback request failed: %s. The check could not run; open the site in a browser and look at the response headers instead.', 'sekisho' ), $first['error'] )
					/* translators: %d: HTTP status code. */
					: sprintf( __( 'The page answered with HTTP status %d.', 'sekisho' ), $first['code'] )
			);
			return $items;
		}

		// A listed page that redirects says nothing about the page it leads to.
		if ( '/' !== $page && $first['code'] >= 300 ) {
			$items[] = self::item(
				'recommended',
				'redirect',
				__( 'The page redirects', 'sekisho' ),
				/* translators: %d: HTTP status code. */
				sprintf( __( 'It answered with HTTP status %d, so its header was not checked. List the address it redirects to instead.', 'sekisho' ), $first['code'] )
			);
			return $items;
		}

		foreach ( $responses as $index => $response ) {
			if ( 1 === $index && '' !== $response['error'] ) {
				continue;
			}
			$label = 0 === $index ? __( 'First response', 'sekisho' ) : __( 'Second response (as a page cache serves it)', 'sekisho' );
			foreach ( array( 'content-security-policy', 'content-security-policy-report-only' ) as $name ) {
				$received = isset( $response['headers'][ $name ] ) ? self::split_policies( $response['headers'][ $name ] ) : array();
				$want     = isset( $expected['policies'][ $name ] ) ? $expected['policies'][ $name ] : null;
				$header   = 'content-security-policy' === $name ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';

				if ( null === $want ) {
					if ( $received ) {
						$items[] = self::item(
							'recommended',
							'unexpected_' . $name,
							/* translators: 1: response label, 2: header name. */
							sprintf( __( '%1$s: an unexpected %2$s header', 'sekisho' ), $label, $header ),
							__( 'Sekisho has no policy for this slot, but the response carries one. It comes from the server configuration or another plugin: remove it, or (in Server mode) update or delete the lines you pasted from the Export screen.', 'sekisho' )
						);
					}
					continue;
				}

				$normalized = array_map( array( self::class, 'normalize_policy' ), $received );
				if ( ! $received ) {
					$items[] = self::item(
						'critical',
						'missing_' . $name,
						/* translators: 1: response label, 2: header name. */
						sprintf( __( '%1$s: the %2$s header is missing', 'sekisho' ), $label, $header ),
						'server' === $mode
							? __( 'In Server mode the web server sends the header. Paste the configuration from the Export screen and reload the server.', 'sekisho' )
							: __( 'A page cache or a CDN probably serves this page without running WordPress. Purge the cache; if it keeps happening, switch to Server mode and add the header to the server configuration.', 'sekisho' )
					);
					continue;
				}
				if ( ! in_array( $want, $normalized, true ) ) {
					$items[] = self::item(
						'critical',
						'drift_' . $name,
						/* translators: 1: response label, 2: header name. */
						sprintf( __( '%1$s: %2$s differs from the current revision', 'sekisho' ), $label, $header ),
						'server' === $mode
							? __( 'The server sends a different policy. Export the current revision again and replace the lines in the server configuration.', 'sekisho' )
							: __( 'The page was probably served from a cache made before the last change. Purge the page cache.', 'sekisho' )
					);
				} elseif ( 'plugin' === $mode && isset( $expected['revs'][ $name ] ) && ! self::has_revision( $received, (int) $expected['revs'][ $name ] ) ) {
					$items[] = self::item(
						'recommended',
						'stale_' . $name,
						/* translators: 1: response label, 2: header name. */
						sprintf( __( '%1$s: %2$s reports against an older revision', 'sekisho' ), $label, $header ),
						__( 'The policy is right but the report address names an older revision, so the page comes from a cache. Purge the page cache.', 'sekisho' )
					);
				}
				if ( count( $received ) > 1 ) {
					$items[] = self::item(
						'recommended',
						'extra_' . $name,
						/* translators: 1: response label, 2: header name. */
						sprintf( __( '%1$s: more than one %2$s policy', 'sekisho' ), $label, $header ),
						__( 'Another plugin or the server configuration also sends a policy. Browsers apply all of them, so the stricter one wins and reports become confusing. Remove the other one.', 'sekisho' )
					);
				}
			}
		}

		if ( preg_match( '/<meta[^>]+http-equiv\s*=\s*["\']?content-security-policy/i', $first['body'] ) ) {
			$items[] = self::item(
				'recommended',
				'meta',
				__( 'The page also has a Content-Security-Policy meta tag', 'sekisho' ),
				__( 'Browsers apply it together with the header, so the stricter one wins. Remove the meta tag (it usually comes from the theme or another plugin).', 'sekisho' )
			);
		}

		if ( is_array( $variant ) && '' === $variant['error'] && $variant['code'] >= 200 && $variant['code'] < 300 ) {
			$items[] = self::item(
				'recommended',
				'variant',
				/* translators: %s: URL. */
				sprintf( __( '%s answers without redirecting', 'sekisho' ), $variant_url ),
				__( '\'self\' does not cover the other host name, so pages served there lose their own scripts and styles when the policy is enforced. Redirect that host to the site address.', 'sekisho' )
			);
		}

		if ( ! $items ) {
			$items[] = self::item(
				'good',
				'ok',
				__( 'The header is delivered as configured', 'sekisho' ),
				$expected['policies']
					? __( 'Both responses carry the current revision.', 'sekisho' )
					: ( ! empty( $expected['silent'] )
						? __( 'Visitors receive no header now (only administrators receive the Report-Only policy), and the page carries none.', 'sekisho' )
						: __( 'No policy is in use, and the page carries none.', 'sekisho' ) )
			);
		}
		return $items;
	}

	/**
	 * Splits header values into policies (a header may hold several, separated by commas).
	 *
	 * @param array $values Header values.
	 * @return string[]
	 */
	private static function split_policies( array $values ) {
		$out = array();
		foreach ( $values as $value ) {
			foreach ( explode( ',', (string) $value ) as $policy ) {
				if ( '' !== trim( $policy ) ) {
					$out[] = trim( $policy );
				}
			}
		}
		return $out;
	}

	/**
	 * Whether one of the policies reports against a revision.
	 *
	 * @param array $policies Policies.
	 * @param int   $rev      Revision.
	 * @return bool
	 */
	private static function has_revision( array $policies, $rev ) {
		foreach ( $policies as $policy ) {
			if ( preg_match( '/[?&]rev=(\d+)/', $policy, $m ) && (int) $m[1] === $rev ) {
				return true;
			}
			if ( false === strpos( $policy, 'sekisho-report' ) ) {
				return true; // Reporting paused: nothing to compare.
			}
		}
		return false;
	}

	/**
	 * Builds an item.
	 *
	 * @param string $status  good|recommended|critical.
	 * @param string $id      Id.
	 * @param string $label   Label.
	 * @param string $message What to do.
	 * @return array
	 */
	private static function item( $status, $id, $label, $message ) {
		return array(
			'status'  => $status,
			'id'      => $id,
			'label'   => $label,
			'message' => $message,
		);
	}

	/**
	 * Result with the overall status.
	 *
	 * @param array $items Items.
	 * @return array
	 */
	private static function result( array $items ) {
		$status = 'good';
		foreach ( $items as $item ) {
			if ( 'critical' === $item['status'] ) {
				$status = 'critical';
				break;
			}
			if ( 'recommended' === $item['status'] ) {
				$status = 'recommended';
			}
		}
		return array(
			'status' => $status,
			'time'   => time(),
			'items'  => $items,
		);
	}

	/**
	 * Site Health test (§6.4).
	 *
	 * @return array
	 */
	public static function site_health_test() {
		$last   = self::last();
		$result = $last && time() - (int) $last['time'] < HOUR_IN_SECONDS ? $last : self::run();
		$list   = '';
		foreach ( $result['items'] as $item ) {
			$page  = isset( $item['page'] ) ? '<code>' . esc_html( $item['page'] ) . '</code> ' : '';
			$list .= '<li>' . $page . '<strong>' . esc_html( $item['label'] ) . '</strong>: ' . esc_html( $item['message'] ) . '</li>';
		}
		$labels = array(
			'good'        => __( 'The Content Security Policy header is delivered as configured', 'sekisho' ),
			'recommended' => __( 'The Content Security Policy header needs attention', 'sekisho' ),
			'critical'    => __( 'The Content Security Policy header is not delivered as configured', 'sekisho' ),
		);
		$label  = $labels[ $result['status'] ];
		if ( in_array( 'unreachable', array_column( $result['items'], 'id' ), true ) ) {
			$label = __( 'The Content Security Policy header could not be checked', 'sekisho' );
		}
		return array(
			'label'       => $label,
			'status'      => $result['status'],
			'badge'       => array(
				'label' => __( 'Security', 'sekisho' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Sekisho requested the front page and the pages listed in its settings, twice each (the second response is the one a page cache serves), and compared the headers with the current revision.', 'sekisho' ) . '</p><ul>' . $list . '</ul>',
			'actions'     => sprintf( '<p><a href="%1$s">%2$s</a></p>', esc_url( admin_url( 'tools.php?page=sekisho' ) ), esc_html__( 'Open Tools > Sekisho', 'sekisho' ) ),
			'test'        => 'sekisho_header',
		);
	}
}
