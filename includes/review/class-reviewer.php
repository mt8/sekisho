<?php
/**
 * Review: sources per directive, labels, hints and decisions (§8).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Review;

use MT8\Sekisho\Policy\Policy;
use MT8\Sekisho\Reports\Report_Normalizer;
use MT8\Sekisho\Reports\Report_Store;
use MT8\Sekisho\Workflow;

defined( 'ABSPATH' ) || exit;

/**
 * Reviewer. Never allows anything by itself (§8.4).
 */
class Reviewer {

	const OPTION_DECISIONS = 'sekisho_decisions';
	const COUNT_TRANSIENT  = 'sekisho_undecided';

	const DECISIONS = array( 'allow', 'ignore', 'fix' );

	/**
	 * Days without reports after which a "fix" leaves the To fix list.
	 */
	const FIX_QUIET_DAYS = 7;

	/**
	 * Catalog.
	 *
	 * @var Catalog
	 */
	private $catalog;

	/**
	 * Attributor.
	 *
	 * @var Attributor
	 */
	private $attributor;

	/**
	 * Constructor.
	 *
	 * @param Catalog|null    $catalog    Catalog.
	 * @param Attributor|null $attributor Attributor.
	 */
	public function __construct( $catalog = null, $attributor = null ) {
		$this->catalog    = $catalog ? $catalog : new Catalog();
		$this->attributor = $attributor ? $attributor : new Attributor();
	}

	/**
	 * The catalog.
	 *
	 * @return Catalog
	 */
	public function catalog() {
		return $this->catalog;
	}

	/**
	 * Key of a decision.
	 *
	 * @param string $directive Directive.
	 * @param string $source    Source.
	 * @return string
	 */
	public static function key( $directive, $source ) {
		return Policy::fold( $directive ) . '|' . $source;
	}

	/**
	 * All decisions.
	 *
	 * @return array Key => {directive, source, decision, note, user, time}.
	 */
	public static function decisions() {
		$decisions = get_option( self::OPTION_DECISIONS, array() );
		return is_array( $decisions ) ? $decisions : array();
	}

	/**
	 * Stores a decision (or removes it with 'none'). Decisions survive revisions.
	 *
	 * @param string $directive Directive.
	 * @param string $source    Source.
	 * @param string $decision  allow|ignore|fix|none.
	 * @param string $note      Note.
	 * @return void
	 */
	public static function set_decision( $directive, $source, $decision, $note = '' ) {
		$decisions = self::decisions();
		$key       = self::key( $directive, $source );
		if ( 'none' === $decision ) {
			unset( $decisions[ $key ] );
		} else {
			$decisions[ $key ] = array(
				'directive' => Policy::fold( $directive ),
				'source'    => (string) $source,
				'decision'  => $decision,
				'note'      => (string) $note,
				'user'      => get_current_user_id(),
				'time'      => time(),
			);
		}
		update_option( self::OPTION_DECISIONS, $decisions, false );
		delete_transient( self::COUNT_TRANSIENT );
	}

	/**
	 * Applies a decision. "Allow" adds the source (or a catalog bundle) to the policy in new
	 * revisions; "ignore" and "fix" only record the decision.
	 *
	 * @param string $directive Directive.
	 * @param string $source    Reported source.
	 * @param string $decision  allow|ignore|fix|none.
	 * @param string $note      Note.
	 * @param string $bundle    Catalog service id to allow as a whole (allow only).
	 * @return array|\WP_Error
	 */
	public function decide( $directive, $source, $decision, $note = '', $bundle = '' ) {
		$directive = Policy::fold( $directive );
		if ( ! in_array( $decision, array_merge( self::DECISIONS, array( 'none' ) ), true ) ) {
			return new \WP_Error( 'sekisho_bad_decision', __( 'Unknown decision.', 'sekisho' ) );
		}
		$result = array( 'revs' => array() );
		if ( 'allow' === $decision ) {
			$sources = array();
			if ( '' !== $bundle ) {
				$service = $this->catalog->service( $bundle );
				if ( ! $service ) {
					return new \WP_Error( 'sekisho_bad_bundle', __( 'Unknown catalog entry.', 'sekisho' ) );
				}
				$sources = $service['sources'];
				if ( '' === trim( $note ) ) {
					/* translators: %s: service name. */
					$note = sprintf( __( 'Catalog bundle: %s', 'sekisho' ), $service['label'] );
				}
			} else {
				$expression = self::expression( $source );
				if ( null === $expression ) {
					return new \WP_Error( 'sekisho_not_allowable', __( 'This source cannot be added to a policy.', 'sekisho' ) );
				}
				$sources = array( $directive => array( $expression ) );
			}
			$result = Workflow::allow( $sources, $note );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		self::set_decision( $directive, $source, $decision, $note );
		if ( 'allow' === $decision && '' !== $bundle ) {
			// The other sources of the bundle count as decided too.
			foreach ( $sources as $dir => $list ) {
				foreach ( (array) $list as $expression ) {
					if ( false !== strpos( (string) $expression, '*' ) ) {
						continue;
					}
					self::set_decision( (string) $dir, (string) $expression, 'allow', $note );
				}
			}
		}
		return $result;
	}

	/**
	 * Source expression for a reported source, or null when it cannot be allowed.
	 *
	 * @param string $source Reported source.
	 * @return string|null
	 */
	public static function expression( $source ) {
		$map = array(
			'inline'    => "'unsafe-inline'",
			'eval'      => "'unsafe-eval'",
			'wasm-eval' => "'wasm-unsafe-eval'",
			'data'      => 'data:',
			'blob'      => 'blob:',
		);
		if ( isset( $map[ $source ] ) ) {
			return $map[ $source ];
		}
		if ( preg_match( '~^(https?|wss?)://[a-z0-9.\-]+(:\d+)?$~', $source ) ) {
			return $source;
		}
		return null;
	}

	/**
	 * Sources to review, for the revisions in a slot.
	 *
	 * @param array $filters directive, decision (any|none|allow|ignore|fix), status (any|blocked|reported),
	 *                       unknown (bool), noise (bool: include noise and ignored).
	 * @return array{items: array, total: int, hidden: int}
	 */
	public function sources( array $filters = array() ) {
		$items = $this->group_rows(
			Report_Store::rows( Workflow::slot_revisions() ),
			self::decisions(),
			array(
				'https' => Workflow::is_https(),
				'hosts' => Workflow::site_hosts(),
			)
		);
		foreach ( $items as $index => $item ) {
			$items[ $index ]['carried'] = false;
		}
		$items = array_merge( $items, $this->carried( $items ) );
		$all   = count( $items );
		$items = self::filter( $items, $filters );
		return array(
			'items'  => $items,
			'total'  => $all,
			'hidden' => $all - count( $items ),
		);
	}

	/**
	 * Sources still waiting for a decision that were only reported against earlier revisions.
	 *
	 * Every allow creates a new revision, and reports are counted per revision. Without this,
	 * allowing the first of five sources would move the other four out of the review list until
	 * a visitor happens to trigger them again. They are carried forward while they have no
	 * decision, are not noise, and the policy being worked on does not allow them.
	 *
	 * @param array $current Items of the revisions in a slot.
	 * @return array Items, each with `carried` true.
	 */
	private function carried( array $current ) {
		$slot_revs = Workflow::slot_revisions();
		if ( ! $slot_revs ) {
			return array();
		}
		$have = array();
		foreach ( $current as $item ) {
			$have[ $item['key'] ] = true;
		}
		$policy = Workflow::working_policy()['policy'];
		$out    = array();
		foreach ( $this->older() as $item ) {
			if ( isset( $have[ $item['key'] ] ) || $item['decision'] || $item['noise'] ) {
				continue;
			}
			$directive = $policy->effective_directive( $item['directive'] );
			if ( null !== $item['expression'] && null !== $directive && $policy->has_source( $directive, $item['expression'] ) ) {
				continue; // Allowed since, for example as part of a bundle or by an edit.
			}
			// What happened under an earlier policy says nothing about visitors now.
			$item['blocked']  = false;
			$item['reported'] = false;
			$item['carried']  = true;
			$out[]            = $item;
		}
		return $out;
	}

	/**
	 * Filters grouped items.
	 *
	 * @param array $items   Items.
	 * @param array $filters Filters (see sources()).
	 * @return array
	 */
	public static function filter( array $items, array $filters ) {
		$filters = array_merge(
			array(
				'directive' => '',
				'decision'  => 'any',
				'status'    => 'any',
				'unknown'   => false,
				'noise'     => false,
			),
			$filters
		);
		return array_values(
			array_filter(
				$items,
				static function ( $item ) use ( $filters ) {
					$decision = $item['decision'] ? $item['decision']['decision'] : 'none';
					if ( '' !== $filters['directive'] && $item['directive'] !== $filters['directive'] ) {
						return false;
					}
					if ( 'any' !== $filters['decision'] && $decision !== $filters['decision'] ) {
						return false;
					}
					if ( 'blocked' === $filters['status'] && ! $item['blocked'] ) {
						return false;
					}
					if ( 'reported' === $filters['status'] && ( $item['blocked'] || ! $item['reported'] ) ) {
						return false;
					}
					if ( $filters['unknown'] && ! $item['unknown'] ) {
						return false;
					}
					if ( ! $filters['noise'] && 'any' === $filters['decision'] && ( $item['noise'] || 'ignore' === $decision ) ) {
						return false;
					}
					return true;
				}
			)
		);
	}

	/**
	 * Groups rows into sources per directive and labels them.
	 *
	 * @param array $rows      Table rows.
	 * @param array $decisions Decisions.
	 * @param array $site      https (bool), hosts (string[]).
	 * @return array
	 */
	public function group_rows( array $rows, array $decisions, array $site ) {
		$enforced = (int) Workflow::slot( Workflow::SLOT_ENFORCED );
		$groups   = array();
		foreach ( $rows as $row ) {
			$directive = Policy::fold( $row['directive'] );
			$key       = $directive . '|' . $row['source'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'key'          => $key,
					'directive'    => $directive,
					'directives'   => array(),
					'source'       => (string) $row['source'],
					'hits'         => 0,
					'first_seen'   => $row['first_seen'],
					'last_seen'    => $row['last_seen'],
					'first_page'   => $row['first_page'],
					'last_page'    => $row['last_page'],
					'source_files' => array(),
					'browser_bits' => 0,
					'ctx_bits'     => 0,
					'blocked'      => false,
					'reported'     => false,
					'sample'       => '',
					'revs'         => array(),
				);
			}
			$g                 =& $groups[ $key ];
			$g['hits']        += (int) $row['hits'];
			$g['directives'][] = (string) $row['directive'];
			if ( $row['first_seen'] < $g['first_seen'] ) {
				$g['first_seen'] = $row['first_seen'];
				$g['first_page'] = $row['first_page'];
			}
			if ( $row['last_seen'] > $g['last_seen'] ) {
				$g['last_seen'] = $row['last_seen'];
				$g['last_page'] = $row['last_page'];
			}
			if ( '' !== (string) $row['source_file'] ) {
				$g['source_files'][] = (string) $row['source_file'];
			}
			$g['browser_bits'] |= (int) $row['browsers'];
			$g['ctx_bits']     |= (int) $row['ctx'];
			// "Blocked for visitors" is about now: a revision that was enforced and is not any
			// more (Back to Observe, an older revision) only reported, as far as the lists go.
			if ( 'e' === $row['slot'] && (int) $row['rev'] === $enforced ) {
				$g['blocked'] = true;
			} else {
				$g['reported'] = true;
			}
			if ( '' === $g['sample'] && '' !== (string) $row['sample'] ) {
				$g['sample'] = (string) $row['sample'];
			}
			$g['revs'][] = (int) $row['rev'];
			unset( $g );
		}

		$items = array();
		foreach ( $groups as $key => $g ) {
			$g['directives']   = array_values( array_unique( $g['directives'] ) );
			$g['source_files'] = array_values( array_unique( $g['source_files'] ) );
			$g['revs']         = array_values( array_unique( $g['revs'] ) );
			$items[]           = $this->label( $g, isset( $decisions[ $key ] ) ? $decisions[ $key ] : null, $site );
		}

		// usort() keeps the order of equal items only from PHP 8.0, so the position decides a tie.
		$order = array_keys( $items );
		usort(
			$order,
			static function ( $x, $y ) use ( $items ) {
				$a      = $items[ $x ];
				$b      = $items[ $y ];
				$rank_a = ( $a['unknown'] ? 0 : 1 ) . ( $a['decision'] ? 1 : 0 );
				$rank_b = ( $b['unknown'] ? 0 : 1 ) . ( $b['decision'] ? 1 : 0 );
				if ( $rank_a !== $rank_b ) {
					return strcmp( $rank_a, $rank_b );
				}
				if ( $a['hits'] !== $b['hits'] ) {
					return $b['hits'] - $a['hits'];
				}
				return $x - $y;
			}
		);
		$sorted = array();
		foreach ( $order as $i ) {
			$sorted[] = $items[ $i ];
		}
		return $sorted;
	}

	/**
	 * Adds labels, hints and the decision to a group.
	 *
	 * @param array      $g        Group.
	 * @param array|null $decision Decision.
	 * @param array      $site     https, hosts.
	 * @return array
	 */
	private function label( array $g, $decision, array $site ) {
		$attribution = array();
		foreach ( $g['source_files'] as $file ) {
			$found = $this->attributor->attribute( $file );
			if ( $found ) {
				$attribution[ $found['type'] . ':' . $found['slug'] ] = $found;
			}
		}
		$attribution = array_values( $attribution );

		$catalog = array();
		foreach ( $this->catalog->match( $g['source'], $g['directive'] ) as $id ) {
			$service   = $this->catalog->service( $id );
			$catalog[] = array(
				'id'    => $id,
				'label' => $service['label'],
				'note'  => isset( $service['note'] ) ? $service['note'] : '',
			);
		}

		$known = $catalog || $attribution;
		$noise = Noise_Rules::match( $g['source'], implode( ' ', $g['source_files'] ), $g['browser_bits'], $known );

		$hints  = array();
		$scheme = (string) wp_parse_url( $g['source'], PHP_URL_SCHEME );
		$host   = strtolower( (string) wp_parse_url( $g['source'], PHP_URL_HOST ) );
		if ( 'http' === $scheme && ! empty( $site['https'] ) && in_array( $host, (array) $site['hosts'], true ) ) {
			$hints[] = array(
				'code'    => 'mixed',
				'message' => __( 'Mixed content: this site\'s own files are referenced with http://. Fix the URLs; do not allow.', 'sekisho' ),
			);
		}
		if ( 'eval' === $g['source'] ) {
			$names   = wp_list_pluck( $attribution, 'name' );
			$message = __( "Code is turned into a script (eval, new Function). Allowing it needs 'unsafe-eval' and a note that says why.", 'sekisho' );
			if ( $names ) {
				/* translators: %s: component names. */
				$message = sprintf( __( "Code is turned into a script (eval, new Function) by: %s. Allowing it needs 'unsafe-eval' and a note that says why.", 'sekisho' ), implode( ', ', $names ) );
			}
			$hints[] = array(
				'code'    => 'eval',
				'message' => $message,
			);
		}
		// With reports from administrators only, every report comes from a logged-in user, so
		// that says nothing. What the admin bar is known to load is named instead.
		$admins = Workflow::AUDIENCE_ADMINS === Workflow::audience() && 'plugin' === Workflow::state()['mode'];
		if ( ! $admins && Report_Store::CTX_LOGGED_IN === $g['ctx_bits'] ) {
			$hints[] = array(
				'code'    => 'logged_in',
				'message' => __( 'Appears only for logged-in users (for example the admin bar).', 'sekisho' ),
			);
		}
		if ( $admins && 'img-src' === $g['directive'] && preg_match( '~^https://([a-z0-9]+\.)?gravatar\.com$~', (string) $g['source'] ) ) {
			$hints[] = array(
				'code'    => 'admin_bar',
				'message' => __( 'The admin bar loads your avatar from here on every page. Visitors need it only where the site shows avatars (comments, author boxes).', 'sekisho' ),
			);
		}
		if ( Noise_Rules::in_app_only( $g['browser_bits'] ) ) {
			$hints[] = array(
				'code'    => 'in_app',
				'message' => __( 'Seen only from in-app browsers: probably injected by the app.', 'sekisho' ),
			);
		}
		$unknown = ! $known && ! $noise && ! in_array( $g['source'], Report_Normalizer::KEYWORDS, true );
		if ( $unknown ) {
			$hints[] = array(
				'code'    => 'unknown',
				'message' => __( 'Unknown: not in the catalog and not attributed to a plugin, theme or WordPress. Find out what loads it before allowing it.', 'sekisho' ),
			);
		}

		$g['attribution'] = $attribution;
		$g['catalog']     = $catalog;
		$g['noise']       = $noise;
		$g['hints']       = $hints;
		$g['unknown']     = $unknown;
		$g['decision']    = $decision;
		$g['expression']  = self::expression( $g['source'] );
		$g['browsers']    = Report_Normalizer::browser_labels( $g['browser_bits'] );
		$g['logged_in']   = (bool) ( $g['ctx_bits'] & Report_Store::CTX_LOGGED_IN );
		$g['visitors']    = (bool) ( $g['ctx_bits'] & Report_Store::CTX_VISITOR );
		return $g;
	}

	/**
	 * "To fix": sources marked fix that are still reported (any revision).
	 *
	 * @param int|null $now Current time.
	 * @return array
	 */
	public function to_fix( $now = null ) {
		$now       = null === $now ? time() : (int) $now;
		$decisions = array_filter(
			self::decisions(),
			static function ( $d ) {
				return 'fix' === $d['decision'];
			}
		);
		if ( ! $decisions ) {
			return array();
		}
		$items = $this->group_rows(
			Report_Store::rows(),
			$decisions,
			array(
				'https' => Workflow::is_https(),
				'hosts' => Workflow::site_hosts(),
			)
		);
		$cut   = gmdate( 'Y-m-d H:i:s', $now - self::FIX_QUIET_DAYS * DAY_IN_SECONDS );
		return array_values(
			array_filter(
				$items,
				static function ( $item ) use ( $cut ) {
					return $item['decision'] && $item['last_seen'] >= $cut;
				}
			)
		);
	}

	/**
	 * Reports against revisions no longer in a slot ("Older policies").
	 *
	 * @return array
	 */
	public function older() {
		$slot_revs = Workflow::slot_revisions();
		if ( ! $slot_revs ) {
			return $this->group_rows(
				Report_Store::rows(),
				self::decisions(),
				array(
					'https' => Workflow::is_https(),
					'hosts' => Workflow::site_hosts(),
				)
			);
		}
		return $this->group_rows(
			Report_Store::rows( $slot_revs, true ),
			self::decisions(),
			array(
				'https' => Workflow::is_https(),
				'hosts' => Workflow::site_hosts(),
			)
		);
	}

	/**
	 * Number of undecided sources (not noise) for the menu.
	 *
	 * @param bool $fresh Skip the cache.
	 * @return int
	 */
	public function undecided_count( $fresh = false ) {
		$cached = get_transient( self::COUNT_TRANSIENT );
		if ( ! $fresh && false !== $cached ) {
			return (int) $cached;
		}
		$count = 0;
		if ( Workflow::slot_revisions() && Report_Store::table_exists() ) {
			foreach ( $this->sources( array( 'decision' => 'none' ) )['items'] as $item ) {
				if ( ! $item['noise'] ) {
					++$count;
				}
			}
		}
		set_transient( self::COUNT_TRANSIENT, $count, 5 * MINUTE_IN_SECONDS );
		return $count;
	}

	/**
	 * Readiness for enforcement (§9): advice, not a gate.
	 *
	 * @param int|null $now Current time.
	 * @return array
	 */
	public function readiness( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$state   = Workflow::state();
		$items   = Workflow::slot_revisions() ? $this->sources( array( 'noise' => true ) )['items'] : array();
		$index   = $items ? Report_Store::first_seen_index() : array();
		$total   = 0;
		$latest  = '';
		$pending = 0;
		foreach ( $items as $item ) {
			$total += $item['hits'];
			foreach ( $item['directives'] as $raw ) {
				$k     = $raw . '|' . $item['source'];
				$first = isset( $index[ $k ] ) ? $index[ $k ] : $item['first_seen'];
				if ( $first > $latest ) {
					$latest = $first;
				}
			}
			if ( ! $item['decision'] && ! $item['noise'] ) {
				++$pending;
			}
		}
		$days_observed = $state['observe_start'] ? (int) floor( ( $now - (int) $state['observe_start'] ) / DAY_IN_SECONDS ) : 0;
		$quiet_days    = '' !== $latest ? (int) floor( ( $now - (int) strtotime( $latest . ' UTC' ) ) / DAY_IN_SECONDS ) : $days_observed;
		return array(
			'days_observed' => $days_observed,
			'total_reports' => $total,
			'quiet_days'    => $quiet_days,
			'undecided'     => $pending,
			'last_new'      => $latest,
			'audience'      => Workflow::audience( $state ),
			'ready'         => $days_observed >= 7 && $quiet_days >= 3 && 0 === $pending,
		);
	}
}
