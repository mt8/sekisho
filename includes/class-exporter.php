<?php
/**
 * Export (Apache / nginx / header / JSON) and JSON import (§10).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Policy\Policy_Serializer;
use MT8\Sekisho\Review\Reviewer;

defined( 'ABSPATH' ) || exit;

/**
 * Exporter. Sekisho never writes server configuration files itself.
 */
class Exporter {

	const FORMATS = array( 'apache', 'nginx', 'header', 'json' );

	const FILENAMES = array(
		'apache' => 'sekisho-apache.txt',
		'nginx'  => 'sekisho-nginx.conf',
		'header' => 'sekisho-header.txt',
		'json'   => 'sekisho-policy.json',
	);

	/**
	 * Exports the policy of a slot.
	 *
	 * @param string $format        apache|nginx|header|json.
	 * @param string $slot          enforced|candidate.
	 * @param bool   $reporting     Include the reporting directives.
	 * @param bool   $exclude_admin Apache: leave out the admin directory.
	 * @param int    $rev           Revision to export instead of a slot (0: the slot).
	 * @return array{text: string, filename: string, rev: int, header: string}|\WP_Error
	 */
	public static function export( $format, $slot = 'enforced', $reporting = true, $exclude_admin = true, $rev = 0 ) {
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			return new \WP_Error( 'sekisho_bad_format', __( 'Unknown format.', 'sekisho' ) );
		}
		$slot = Workflow::SLOT_CANDIDATE === $slot ? Workflow::SLOT_CANDIDATE : Workflow::SLOT_ENFORCED;
		$rev  = $rev ? (int) $rev : Workflow::slot( $slot );
		$data = $rev ? Workflow::revision( $rev ) : null;
		if ( ! $data ) {
			return new \WP_Error( 'sekisho_empty_slot', __( 'There is no policy in this slot.', 'sekisho' ) );
		}
		$policy = Policy::from_array( $data['policy'] );
		$time   = gmdate( 'Y-m-d H:i' ) . ' UTC';
		$header = Workflow::SLOT_ENFORCED === $slot ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';

		if ( 'json' === $format ) {
			$text = self::json( $policy, $rev, $slot );
		} else {
			$lines = self::header_lines( $policy, $rev, Workflow::SLOT_ENFORCED === $slot ? 'e' : 'r', $header, $reporting, Workflow::is_https(), (bool) Settings::get( 'samples' ) );
			/* translators: 1: revision id, 2: slot name, 3: date and time. */
			$comment = sprintf( __( 'Sekisho revision %1$d (%2$s slot), exported %3$s', 'sekisho' ), $rev, $slot, $time );
			if ( ! $reporting ) {
				$comment .= ', ' . __( 'without reporting', 'sekisho' );
			}
			$admin_path = (string) wp_parse_url( admin_url( '/' ), PHP_URL_PATH );
			$text       = self::render( $format, $lines, $comment, $exclude_admin, '' === $admin_path ? '/wp-admin/' : $admin_path );
		}

		return array(
			'text'     => $text,
			'filename' => self::FILENAMES[ $format ],
			'rev'      => $rev,
			'header'   => $header,
		);
	}

	/**
	 * Header name => value for an export.
	 *
	 * @param Policy $policy    Policy.
	 * @param int    $rev       Revision.
	 * @param string $slot      e|r.
	 * @param string $header    Header name.
	 * @param bool   $reporting Include reporting.
	 * @param bool   $https     Site uses HTTPS.
	 * @param bool   $samples   Add 'report-sample'.
	 * @return array<string, string>
	 */
	public static function header_lines( Policy $policy, $rev, $slot, $header, $reporting, $https, $samples ) {
		$serializer = new Policy_Serializer();
		$value      = $serializer->serialize( $policy, $reporting && $samples );
		$lines      = array();
		if ( $reporting ) {
			$url   = Workflow::report_url( $rev, $slot, 'u' );
			$value = $serializer->with_reporting( $value, $url, $https ? 'sekisho-' . $slot : null );
			if ( $https ) {
				$lines['Reporting-Endpoints'] = 'sekisho-' . $slot . '="' . $url . '"';
			}
		}
		$lines[ $header ] = $value;
		return $lines;
	}

	/**
	 * Renders header lines in a server format.
	 *
	 * @param string $format        apache|nginx|header.
	 * @param array  $lines         Header name => value.
	 * @param string $comment       Comment (revision and time).
	 * @param bool   $exclude_admin Apache: leave out the admin directory.
	 * @param string $admin_path    URL path of the admin directory.
	 * @return string
	 */
	public static function render( $format, array $lines, $comment, $exclude_admin = false, $admin_path = '/wp-admin/' ) {
		$out = array();
		if ( 'apache' === $format ) {
			$out[]  = '# BEGIN Sekisho';
			$out[]  = '# ' . $comment;
			$out[]  = '<IfModule mod_headers.c>';
			$indent = "\t";
			if ( $exclude_admin ) {
				$out[]  = "\t" . '<If "%{REQUEST_URI} !~ m#^' . str_replace( '#', '', $admin_path ) . '#">';
				$indent = "\t\t";
			}
			foreach ( $lines as $name => $value ) {
				// mod_headers reads % as a format specifier and " ends the value.
				$value = str_replace( array( '%', '"' ), array( '%%', '\\"' ), $value );
				$out[] = $indent . 'Header always set ' . $name . ' "' . $value . '"';
			}
			if ( $exclude_admin ) {
				$out[] = "\t</If>";
			}
			$out[] = '</IfModule>';
			$out[] = '# END Sekisho';
		} elseif ( 'nginx' === $format ) {
			$out[] = '# ' . $comment;
			foreach ( $lines as $name => $value ) {
				// Policies contain single quotes ('self'); the endpoint list contains double quotes.
				$quote = false !== strpos( $value, '"' ) ? "'" : '"';
				$out[] = 'add_header ' . $name . ' ' . $quote . $value . $quote . ' always;';
			}
		} else {
			$out[] = '# ' . $comment;
			foreach ( $lines as $name => $value ) {
				$out[] = $name . ': ' . $value;
			}
		}
		return implode( "\n", $out ) . "\n";
	}

	/**
	 * JSON export: policy, notes and decisions.
	 *
	 * @param Policy $policy Policy.
	 * @param int    $rev    Revision.
	 * @param string $slot   Slot.
	 * @return string
	 */
	public static function json( Policy $policy, $rev, $slot ) {
		$data = array(
			'format'    => 'sekisho-policy',
			'version'   => 1,
			'exported'  => gmdate( 'c' ),
			'revision'  => (int) $rev,
			'slot'      => $slot,
			'policy'    => $policy->to_array(),
			'decisions' => array_values( Reviewer::decisions() ),
		);
		return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
	}

	/**
	 * Imports a JSON export as a new candidate revision (never into the enforced slot).
	 * Decisions are added where this site has none for the same source.
	 *
	 * @param string $json JSON text.
	 * @param string $note Note.
	 * @return array{rev: int, decisions: int}|\WP_Error
	 */
	public static function import( $json, $note = '' ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) || ! isset( $data['format'], $data['policy'] ) || 'sekisho-policy' !== $data['format'] || ! is_array( $data['policy'] ) ) {
			return new \WP_Error( 'sekisho_bad_import', __( 'This is not a Sekisho policy export.', 'sekisho' ) );
		}
		$policy = Policy::from_array( $data['policy'] );
		if ( '' === trim( $note ) ) {
			/* translators: %d: revision id on the exporting site. */
			$note = sprintf( __( 'Imported from JSON (revision %d on the exporting site)', 'sekisho' ), isset( $data['revision'] ) ? (int) $data['revision'] : 0 );
		}

		if ( Workflow::STAGE_OFF === Workflow::stage() ) {
			$rev = Workflow::start_observing( $policy, $note, 'import' );
		} else {
			$result = Workflow::save_policy( $policy, $note, 'candidate', 'import' );
			$rev    = is_wp_error( $result ) ? $result : $result['rev'];
		}
		if ( is_wp_error( $rev ) ) {
			return $rev;
		}

		$added    = 0;
		$existing = Reviewer::decisions();
		foreach ( isset( $data['decisions'] ) && is_array( $data['decisions'] ) ? $data['decisions'] : array() as $decision ) {
			if ( ! is_array( $decision ) || ! isset( $decision['directive'], $decision['source'], $decision['decision'] ) ) {
				continue;
			}
			$directive = Policy::fold( sanitize_text_field( (string) $decision['directive'] ) );
			$source    = sanitize_text_field( (string) $decision['source'] );
			if ( ! Policy::is_known( $directive ) || ! in_array( $decision['decision'], Reviewer::DECISIONS, true ) || isset( $existing[ Reviewer::key( $directive, $source ) ] ) ) {
				continue;
			}
			Reviewer::set_decision( $directive, $source, $decision['decision'], isset( $decision['note'] ) ? sanitize_textarea_field( (string) $decision['note'] ) : '' );
			++$added;
		}
		return array(
			'rev'       => (int) $rev,
			'decisions' => $added,
		);
	}
}
