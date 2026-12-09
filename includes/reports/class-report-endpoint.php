<?php
/**
 * The public report endpoint: POST {home}/?sekisho-report=1&rev=…&slot=…&ctx=… (§7.1, §7.2).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Reports;

use MT8\Sekisho\Plugin;
use MT8\Sekisho\Workflow;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Browsers send reports without a nonce; the input is validated and never changes the policy.

/**
 * Report endpoint. Runs on `plugins_loaded` (priority 0) and exits there, before the theme,
 * `init` and the main query. It always answers 204 with an empty body.
 */
class Report_Endpoint {

	const MAX_BODY = 65536;

	/**
	 * Whether maybe_handle() exits (tests turn this off).
	 *
	 * @var bool
	 */
	public static $terminate = true;

	/**
	 * Handles the request when it is a report.
	 *
	 * @return void
	 */
	public static function maybe_handle() {
		if ( ! isset( $_GET['sekisho-report'] ) ) {
			return;
		}
		if ( ! Plugin::disabled() ) {
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
			$type   = '';
			if ( isset( $_SERVER['CONTENT_TYPE'] ) ) {
				$type = sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) );
			} elseif ( isset( $_SERVER['HTTP_CONTENT_TYPE'] ) ) {
				$type = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CONTENT_TYPE'] ) );
			}
			$ua    = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			$query = array(
				'rev'  => isset( $_GET['rev'] ) ? sanitize_text_field( wp_unslash( $_GET['rev'] ) ) : '',
				'slot' => isset( $_GET['slot'] ) ? sanitize_text_field( wp_unslash( $_GET['slot'] ) ) : '',
				'ctx'  => isset( $_GET['ctx'] ) ? sanitize_text_field( wp_unslash( $_GET['ctx'] ) ) : '',
				'key'  => isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '',
			);
			$body  = 'POST' === $method ? self::read_body() : '';
			self::process( $method, $type, $body, $query, $ua );
		}
		self::respond();
	}

	/**
	 * Reads at most MAX_BODY + 1 bytes of the body.
	 *
	 * @return string
	 */
	private static function read_body() {
		$body = file_get_contents( 'php://input', false, null, 0, self::MAX_BODY + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Request body stream.
		return is_string( $body ) ? $body : '';
	}

	/**
	 * Sends 204 with no body and exits.
	 *
	 * @return void
	 */
	public static function respond() {
		if ( ! headers_sent() ) {
			status_header( 204 );
			header( 'Cache-Control: no-store' );
			header( 'X-Robots-Tag: noindex' );
		}
		if ( self::$terminate ) {
			exit;
		}
	}

	/**
	 * Validates and stores the reports of one request.
	 *
	 * @param string $method       HTTP method.
	 * @param string $content_type Content-Type.
	 * @param string $body         Body.
	 * @param array  $query        rev, slot, ctx and (while only administrators receive the policy) key.
	 * @param string $user_agent   User-Agent (only the browser family is kept).
	 * @return int Reports stored.
	 */
	public static function process( $method, $content_type, $body, array $query, $user_agent = '' ) {
		if ( 'POST' !== $method || strlen( (string) $body ) > self::MAX_BODY ) {
			return 0;
		}
		$data = Workflow::compiled();
		if ( ! empty( $data['until'] ) && (int) $data['until'] <= time() && Workflow::maybe_end_visitor_reports() ) {
			$data = Workflow::compiled();
		}
		if ( empty( $data['revs'] ) || ! empty( $data['paused'] ) || ( isset( $data['flood'] ) && (int) $data['flood'] > time() ) ) {
			return 0;
		}
		// With reports from administrators only, the address carries a key that only their
		// pages show, so nobody else can send reports.
		$admins = ! empty( $data['admins'] );
		if ( $admins ) {
			$key = isset( $query['key'] ) ? (string) $query['key'] : '';
			if ( empty( $data['key'] ) || ! hash_equals( (string) $data['key'], $key ) ) {
				return 0;
			}
		}

		$rev  = isset( $query['rev'] ) && ctype_digit( (string) $query['rev'] ) ? (int) $query['rev'] : 0;
		$slot = isset( $query['slot'] ) ? (string) $query['slot'] : '';
		$ctx  = isset( $query['ctx'] ) && 'a' === $query['ctx'] ? 'a' : 'u';
		if ( ! $rev || ! in_array( $rev, array_map( 'intval', (array) $data['revs'] ), true ) || ! in_array( $slot, array( 'e', 'r' ), true ) ) {
			return 0;
		}

		$normalizer = new Report_Normalizer();
		$hosts      = isset( $data['hosts'] ) ? (array) $data['hosts'] : array();
		$samples    = ! empty( $data['samples'] );
		$browsers   = Report_Normalizer::browser_flags( $user_agent );

		// Reports of one request that land on the same row are counted with one statement.
		$records = array();
		foreach ( $normalizer->parse_body( $content_type, $body ) as $raw ) {
			$record = $normalizer->normalize( $raw, $hosts, $samples );
			if ( null === $record ) {
				continue;
			}
			$fp = Report_Store::fingerprint( $rev, $slot, $record );
			if ( isset( $records[ $fp ] ) ) {
				++$records[ $fp ]['hits'];
				$records[ $fp ]['record']['page'] = $record['page'];
			} else {
				$records[ $fp ] = array(
					'record' => $record,
					'hits'   => 1,
				);
			}
		}
		if ( ! $records ) {
			return 0;
		}

		$full   = Report_Store::is_full();
		$stored = 0;
		foreach ( $records as $item ) {
			if ( Report_Store::add( $item['record'], $rev, $slot, $ctx, $browsers, $item['hits'], $full, ! $admins ) ) {
				$stored += $item['hits'];
			}
		}
		return $stored;
	}
}
