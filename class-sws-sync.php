<?php
/**
 * SWS_Sync — syncs active Stripe products into WooCommerce as "external"
 * products, each pointing at a Stripe Payment Link (no WooCommerce
 * checkout/cart involved — same pattern used on the existing shop).
 *
 * v0.3.0 additions (Phase 1 of the feature roadmap):
 * - Stores recurring.interval/interval_count so the price display can show
 *   "/ month", "every 3 months" etc. (one-time prices are unaffected).
 * - Optional metadata filter ("only sync products flagged in Stripe") — off
 *   by default, so existing installs behave exactly as before unless this
 *   is explicitly turned on. Non-matching products are counted separately
 *   (`filtered_out`), never reported as an error.
 * - Dry-run mode: computes the exact same create/update/archive/skip
 *   decisions as a real run WITHOUT calling WooCommerce's save() or any
 *   Stripe write endpoint (payment link create/reactivate/deactivate).
 * - A rolling log of the last N runs (timestamp, trigger, counts, error)
 *   plus an optional email alert after N consecutive failures (not one
 *   email per failed run).
 *
 * Still true from the prior two hardening rounds:
 * - Aborts cleanly (changes nothing) on a Stripe API error or an
 *   implausibly-empty product list, instead of archiving the whole shop.
 * - Uses WC_Product_External (always re-instantiated as that type, even if
 *   an admin changed the product type manually) so WooCommerce's own price
 *   lookup/sorting/caching stays correct and set_button_text() can never
 *   fatal on the wrong subclass.
 * - A single product's unexpected failure is caught and skipped, not left
 *   to crash the rest of the batch.
 * - Only (re)publishes a product the sync itself previously archived, and
 *   only ever acts on a product that is CURRENTLY 'publish' — a manual
 *   private/trash is left alone forever, not just "mostly" respected.
 * - Payment Links are tracked per distinct price, so reverting A -> B -> A
 *   reactivates the original link instead of hitting Stripe's
 *   idempotency-key cache and getting back a stale, deactivated object.
 * - Price and payment-link updates are applied together or not at all.
 * - A real MySQL-level lock (GET_LOCK), atomic even under concurrent
 *   requests (needed now more than ever once webhooks land in Phase 2).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-sws-stripe-client.php';

class SWS_Sync {

	const BUTTON_LABEL = 'Buy now';

	/** MySQL GET_LOCK() timeout (seconds, 0 = don't block/wait). */
	const LOCK_TIMEOUT = 0;

	/**
	 * MySQL GET_LOCK() names are server-wide, not scoped to one database —
	 * two separate shops (or two sites in a multisite) on the same MySQL
	 * server would otherwise block each other's sync under a shared literal
	 * lock name, with the run silently skipped and no visible message about
	 * why. Scope the name to this site's actual DB name + table prefix,
	 * hashed down so it always fits MySQL's 64-character GET_LOCK() name
	 * limit regardless of how long those happen to be.
	 *
	 * @return string
	 */
	private function get_lock_name() {
		global $wpdb;
		return 'sws_sync_' . substr( md5( $wpdb->dbname . '|' . $wpdb->prefix ), 0, 24 );
	}

	/**
	 * Never archive more than this fraction of previously-published synced
	 * products in a single run. A sudden near-total drop almost always
	 * means something is wrong upstream (wrong/misconfigured Stripe
	 * account, a key with the wrong permissions, a bug) rather than a
	 * genuine "the merchant deleted most of their catalog" event.
	 *
	 * NOT applied when $bypass_archive_cap is explicitly set (used by the
	 * one deliberate, admin-confirmed "apply metadata filter now" action —
	 * see sws_handle_apply_filter() in the main plugin file).
	 */
	const MAX_ARCHIVE_FRACTION = 0.5;

	const MAX_LOG_ENTRIES          = 20;
	const FAILURE_ALERT_THRESHOLD  = 3;

	/** @var string Set right before returning 'skipped', read by run_locked(). */
	private $last_skip_reason = '';

	/** @var bool Current run's dry-run flag, read by every mutating helper. */
	private $dry_run = false;

	/** @var bool Set by archive_removed_products() when "Archive anyway"
	 * found the confirmed list stale and archived nothing, read by
	 * run_locked() to report it distinctly in the result. */
	private $archive_confirmation_outdated = false;

	/**
	 * Entry point, called by the cron hook, the manual "Sync now"/"Dry run"
	 * buttons, or the key-change auto-trigger.
	 *
	 * @param string $trigger             'cron'|'manual'|'key_change'|'dry_run'|'apply_filter'
	 * @param bool   $dry_run             Compute results without writing anything.
	 * @param bool   $bypass_archive_cap  Skip the MAX_ARCHIVE_FRACTION safety
	 *                                    check — only for an explicit,
	 *                                    admin-confirmed one-off action.
	 * @param array|null $products_override  Issue #21: use this EXACT,
	 *                                    already-fetched Stripe product list
	 *                                    instead of fetching Stripe again.
	 *                                    Only ever passed by the "Apply
	 *                                    filter now" handler, reusing the
	 *                                    fetch it just verified the admin's
	 *                                    confirmation against — closes the
	 *                                    window a second, independent fetch
	 *                                    would otherwise leave for Stripe to
	 *                                    change in between verifying and
	 *                                    acting.
	 */
	public function run( $trigger = 'cron', $dry_run = false, $bypass_archive_cap = false, $products_override = null ) {
		global $wpdb;
		$this->archive_confirmation_outdated = false;

		$lock_name = $this->get_lock_name();
		$lock_result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, self::LOCK_TIMEOUT ) );

		if ( null === $lock_result ) {
			// GET_LOCK() itself errored (e.g. lost DB connection) — distinct
			// from "someone else is already running a sync" (which returns
			// the string '0', not NULL).
			$this->log( 'Could not acquire the sync lock — GET_LOCK() itself failed (check the DB connection). Skipping this run.' );
			return array( 'status' => 'lock_error' );
		}
		if ( '1' !== $lock_result ) {
			$this->log( 'A sync is already running (another process holds the lock) — skipping this trigger.' );
			return array( 'status' => 'already_running' );
		}

		$this->dry_run = $dry_run;

		try {
			$result = $this->run_locked( $trigger, $bypass_archive_cap, $products_override );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}

		return $result;
	}

	private function run_locked( $trigger, $bypass_archive_cap, $products_override = null ) {
		$api_key = sws_get_stripe_api_key();

		if ( empty( $api_key ) ) {
			$this->log( 'No Stripe API key configured — skipping sync.' );
			return array( 'status' => 'no_api_key' );
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->log( 'WooCommerce is not active — skipping sync.' );
			return array( 'status' => 'woocommerce_inactive' );
		}

		$this->log( 'Sync started' . ( $this->dry_run ? ' (DRY RUN)' : '' ) . " (trigger: {$trigger})." );

		// Filterable so tests can inject a stubbed client instead of a real
		// Stripe network call — see tests/run-tests.php, which exercises
		// this through the full run() path and the admin handlers, not
		// just individual methods.
		$client   = apply_filters( 'sws_stripe_client', new SWS_Stripe_Client( $api_key ), $api_key );
		$products = null !== $products_override ? $products_override : $client->list_active_products();

		// CRITICAL: an API error (revoked key, network issue, Stripe outage)
		// must NOT be treated as "the shop now has zero/fewer products".
		// Abort the entire run, change nothing, and surface the error.
		if ( is_wp_error( $products ) ) {
			return $this->finish_run( $trigger, array( 'error' => $products->get_error_message() ) );
		}

		if ( ! $this->dry_run ) {
			$this->retry_pending_link_deactivations( $client );
		}

		$filter_enabled = (bool) get_option( SWS_OPTION_FILTER_ENABLED, false );
		$filter_applied = (bool) get_option( SWS_OPTION_FILTER_APPLIED, false );
		$matching         = array();
		$filtered_out     = 0;
		$filtered_out_ids = array();
		// Issue #36: while the filter is enabled but not yet applied, an
		// ALREADY-synced non-matching product must keep getting its
		// price/link/content updated normally on every regular run --
		// only a brand-new non-matching product (never synced before)
		// is excluded from creation. $to_upsert starts as exactly
		// $matching and gets those already-existing stragglers added
		// below, once filter/apply state is known; $matching itself
		// stays the "actually matches the filter" set for reporting.
		$to_upsert = array();

		foreach ( $products as $stripe_product ) {
			if ( $filter_enabled && ! $this->matches_metadata_filter( $stripe_product ) ) {
				$filtered_out++;
				$filtered_out_ids[] = $stripe_product['id'];
				continue;
			}
			$matching[]  = $stripe_product;
			$to_upsert[] = $stripe_product;
		}

		$previously_published_count = $this->count_previously_synced_published();

		// A filtered-out product count never counts as a "catalog shrank
		// unexpectedly" signal — that's an intentional config choice, not a
		// misconfigured account. The zero-products guard only fires when
		// NOTHING came back from Stripe at all (truly empty/wrong account),
		// not when the filter legitimately narrows an otherwise non-empty
		// catalog down to zero matches.
		//
		// Per review: this must behave exactly like the normal archive cap,
		// not like a hard, un-overridable error — an admin who is SURE the
		// key/account is correct (e.g. the last product really was removed
		// from Stripe) needs the same "see what's blocked, then Archive
		// anyway" path, even for this edge case. Only the explicit,
		// admin-confirmed "Archive anyway" action (trigger
		// 'archive_blocked') skips this guard — "Apply filter now" also
		// passes $bypass_archive_cap=true, but for a DIFFERENT reason
		// (bypassing the normal cap for its own confirmed action), and
		// must never be allowed to sweep the whole catalog on what
		// could just be an empty/erroring Stripe response.
		if ( 0 === count( $products ) && $previously_published_count > 0 && 'archive_blocked' !== $trigger ) {
			$blocked_query = new WP_Query( array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => '_sws_stripe_product_id',
						'compare' => 'EXISTS',
					),
				),
			) );
			if ( ! $this->dry_run ) {
				update_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED, $this->describe_blocked_products( $blocked_query->posts ) );
			}
			$message = "Stripe returned ZERO active products, but {$previously_published_count} product(s) are currently published from a previous sync. This looks like a misconfigured key/account rather than a real catalog change — nothing was archived. Use \"Archive anyway\" on the Sync tab if this is genuinely correct (e.g. every product really was removed from Stripe).";
			return $this->finish_run( $trigger, array( 'error' => $message ) );
		}

		$created = 0;
		$updated = 0;
		$skipped = 0;
		$seen_stripe_ids = array();
		$skipped_items   = array();

		if ( $filter_enabled && ! $filter_applied && 'apply_filter' !== $trigger ) {
			// The filter hasn't been explicitly applied yet (issue #20) --
			// turning the setting on by itself, or a regular cron/manual
			// run while it's on but unapplied, must NEVER archive a
			// product just because it doesn't match it. Only an explicit
			// "Apply filter now" run (trigger 'apply_filter') is allowed
			// to actually enact the filter's archiving effect. Until
			// then, every filtered-out product is treated as still
			// "seen" so the normal archive-removed-products logic below
			// leaves it alone, exactly as if the filter weren't on.
			$seen_stripe_ids = array_merge( $seen_stripe_ids, $filtered_out_ids );

			// Issue #36: an already-synced non-matching product must
			// ALSO keep getting updated normally (price, Payment Link,
			// content) for as long as it merely stays "not yet
			// archived" -- being filtered out is not the same as being
			// frozen. Only genuinely NEW non-matching products (never
			// synced before, no existing WooCommerce product for them)
			// stay excluded from creation.
			//
			// Per review: ONLY a currently-PUBLISHED non-matching
			// product qualifies -- a product the sync itself already
			// archived (draft, _sws_archived_by_sync) must stay
			// archived. Without this, editing the filter's key/value
			// (which resets sws_filter_applied) republished and
			// reactivated the Payment Link of every product the filter
			// had previously archived, with no confirmation at all.
			foreach ( $products as $stripe_product ) {
				if ( in_array( $stripe_product['id'], $filtered_out_ids, true ) ) {
					$existing_id = $this->find_existing_product_id( $stripe_product['id'] );
					if ( $existing_id && 'publish' === get_post_status( $existing_id ) ) {
						$to_upsert[] = $stripe_product;
					}
				}
			}
		}

		foreach ( $to_upsert as $stripe_product ) {
			$seen_stripe_ids[] = $stripe_product['id'];
			try {
				$result = $this->upsert_woocommerce_product( $stripe_product, $client );
			} catch ( \Throwable $e ) {
				// A single bad product (e.g. one an admin manually
				// converted to a different product type, or any other
				// unexpected data/state issue) must never abort the
				// whole batch — log it and move on to the next product.
				$result = 'skipped';
				$this->last_skip_reason = 'Unexpected error: ' . $e->getMessage();
				$this->log( "Unexpected error processing {$stripe_product['id']}: " . $e->getMessage() );
			}
			if ( 'created' === $result ) {
				$created++;
			} elseif ( 'updated' === $result ) {
				$updated++;
			} else {
				$skipped++;
				$skipped_items[] = array(
					'stripe_id' => $stripe_product['id'],
					'name'      => $stripe_product['name'] ?? $stripe_product['id'],
					'reason'    => $this->last_skip_reason,
				);
			}
		}

		if ( ! $this->dry_run ) {
			update_option( SWS_OPTION_SKIPPED, $skipped_items );
		}

		$archived = $this->archive_removed_products( $seen_stripe_ids, $previously_published_count, $bypass_archive_cap, $client, 'archive_blocked' === $trigger );

		// "Apply filter now" succeeding (no error, whatever it archived)
		// IS the explicit confirmation issue #20 requires -- from this
		// point on, the filter actively governs archiving on every
		// later regular run too (a product that later loses the flag
		// gets archived normally, same as any other disappeared
		// product; this is deliberate and documented on the Filter tab).
		if ( 'apply_filter' === $trigger && $filter_enabled && ! $this->dry_run ) {
			update_option( SWS_OPTION_FILTER_APPLIED, true );
		}

		return $this->finish_run( $trigger, array(
			'fetched'      => count( $products ),
			'filtered_out' => $filtered_out,
			'created'      => $created,
			'updated'      => $updated,
			'skipped'      => $skipped,
			'archived'     => $archived,
			'archive_confirmation_outdated' => $this->archive_confirmation_outdated,
		) );
	}

	/**
	 * Common tail for every run: persist the result (real vs. dry-run get
	 * their own separate option so a preview never clobbers the last REAL
	 * result), append to the rolling run log, and handle the
	 * consecutive-failure email alert.
	 *
	 * @param string $trigger
	 * @param array  $data Either array('error' => string) or the full
	 *                     counts array (fetched/filtered_out/created/...).
	 * @return array The full result entry, so callers (e.g. the "Sync now"
	 *               admin notice) can report the ACTUAL outcome instead of
	 *               always assuming success.
	 */
	private function finish_run( $trigger, $data ) {
		$is_error = isset( $data['error'] );
		$entry    = array_merge(
			array(
				'timestamp' => time(),
				'trigger'   => $trigger,
				'dry_run'   => $this->dry_run,
				'status'    => $is_error ? 'error' : 'success',
			),
			$data
		);

		if ( $is_error ) {
			$this->log( 'Aborting sync — ' . $data['error'] );
		} else {
			$this->log( sprintf(
				'Sync finished. %d fetched, %d filtered out, %d created, %d updated, %d skipped, %d archived.',
				$data['fetched'],
				$data['filtered_out'],
				$data['created'],
				$data['updated'],
				$data['skipped'],
				$data['archived']
			) );
		}

		if ( $this->dry_run ) {
			update_option( SWS_OPTION_DRY_RUN_RESULT, $entry );
			// Dry runs are informational previews, not real sync attempts —
			// they don't count toward the consecutive-failure alert and
			// aren't persisted to SWS_OPTION_LAST_RESULT (which drives the
			// "last REAL run" summary shown in the Sync tab).
			$this->append_run_log( $entry );
			return $entry;
		}

		update_option( SWS_OPTION_LAST_RESULT, $entry );
		$this->append_run_log( $entry );
		$this->handle_failure_alert( $is_error );
		return $entry;
	}

	/**
	 * @param array $entry
	 */
	private function append_run_log( $entry ) {
		$log   = get_option( SWS_OPTION_RUN_LOG, array() );
		$log[] = $entry;
		if ( count( $log ) > self::MAX_LOG_ENTRIES ) {
			$log = array_slice( $log, -1 * self::MAX_LOG_ENTRIES );
		}
		update_option( SWS_OPTION_RUN_LOG, $log );
	}

	/**
	 * Tracks consecutive REAL-run failures (dry runs never reach this) and
	 * sends ONE email once the threshold is crossed — not one email per
	 * failed run, which would be noise for a recurring Stripe outage.
	 * Resets to zero on the next success so a later renewed failure streak
	 * alerts again.
	 *
	 * @param bool $is_error
	 */
	private function handle_failure_alert( $is_error ) {
		$count = (int) get_option( SWS_OPTION_CONSECUTIVE_FAILURES, 0 );

		if ( ! $is_error ) {
			if ( $count > 0 ) {
				update_option( SWS_OPTION_CONSECUTIVE_FAILURES, 0 );
			}
			return;
		}

		$count++;
		update_option( SWS_OPTION_CONSECUTIVE_FAILURES, $count );

		if ( $count === self::FAILURE_ALERT_THRESHOLD && get_option( SWS_OPTION_ALERT_EMAIL_ENABLED, false ) ) {
			$to = get_option( SWS_OPTION_ALERT_EMAIL_TO, '' );
			if ( empty( $to ) ) {
				$to = get_option( 'admin_email' );
			}
			$last = get_option( SWS_OPTION_LAST_RESULT, array() );
			$error_message = $last['error'] ?? 'unknown error';
			// Never include the API key/webhook secret here — $error_message
			// comes from Stripe's own error response text, which does not
			// echo back credentials, but double-guard anyway by never
			// touching sws_get_stripe_api_key()/webhook-secret getters in
			// this code path at all.
			wp_mail(
				$to,
				'[Stripe WooCommerce Sync] 3 sync runs in a row have failed',
				"The Stripe WooCommerce Sync plugin has failed {$count} times in a row.\n\nMost recent error:\n{$error_message}\n\nCheck WooCommerce > Stripe Sync > Sync for details. This alert won't repeat until the next success resets the counter."
			);
		}
	}

	/**
	 * @param array $stripe_product
	 * @return bool True if it should be synced (filter disabled counts as
	 *              "always true", callers only invoke this when enabled).
	 */
	private function matches_metadata_filter( $stripe_product ) {
		$key   = get_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
		$value = get_option( SWS_OPTION_FILTER_VALUE, 'true' );
		$actual = $stripe_product['metadata'][ $key ] ?? null;
		return null !== $actual && 0 === strcasecmp( (string) $actual, (string) $value );
	}

	/**
	 * @return int How many WC products currently carry our Stripe-sync meta
	 *             AND are currently 'publish' (used for the archive-safety
	 *             checks above).
	 */
	private function count_previously_synced_published() {
		$query = new WP_Query( array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'     => '_sws_stripe_product_id',
					'compare' => 'EXISTS',
				),
			),
		) );
		return count( $query->posts );
	}

	/**
	 * Any previously-synced WC product whose Stripe product is no longer in
	 * the active (and filter-matching) list gets set to draft AND flagged
	 * `_sws_archived_by_sync = yes`, so a LATER run knows it is safe to
	 * auto-republish if the product reappears. ONLY products that are
	 * CURRENTLY 'publish' are touched at all.
	 *
	 * A safety cap (MAX_ARCHIVE_FRACTION) refuses to archive more than half
	 * of the previously-published set in one run, UNLESS $bypass_cap is
	 * true (the one explicit, admin-confirmed "apply metadata filter now"
	 * action deliberately opts out of this, since the admin already saw
	 * and confirmed the exact count beforehand).
	 *
	 * @param array             $seen_stripe_ids Stripe product IDs seen in THIS run.
	 * @param int               $previously_published_count
	 * @param bool              $bypass_cap
	 * @param SWS_Stripe_Client $client Needed to deactivate each archived
	 *                                  product's current Payment Link.
	 * @return int Number of products archived (or that WOULD be, in a dry run).
	 */
	private function archive_removed_products( $seen_stripe_ids, $previously_published_count, $bypass_cap = false, $client = null, $require_confirmed_match = false ) {
		$query = new WP_Query( array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'     => '_sws_stripe_product_id',
					'compare' => 'EXISTS',
				),
			),
		) );

		$to_archive = array();
		foreach ( $query->posts as $post_id ) {
			$stripe_id = get_post_meta( $post_id, '_sws_stripe_product_id', true );
			if ( ! in_array( $stripe_id, $seen_stripe_ids, true ) ) {
				$to_archive[] = $post_id;
			}
		}

		if ( $this->dry_run ) {
			return count( $to_archive ); // report what WOULD happen, touch nothing
		}

		if ( $bypass_cap ) {
			// The explicit, admin-confirmed "Archive anyway" / "Apply
			// filter now" action. For "Archive anyway" specifically
			// ($require_confirmed_match), the admin confirmed an EXACT
			// list a moment ago via the Preview step — if even one
			// MORE product has since disappeared too, archive nothing
			// extra and re-show the updated (larger) list for a fresh
			// confirmation, rather than silently sweeping it in.
			if ( $require_confirmed_match ) {
				$confirmed_ids = wp_list_pluck( (array) get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED, array() ), 'post_id' );
				$extra = array_diff( $to_archive, $confirmed_ids );
				if ( $extra ) {
					update_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED, $this->describe_blocked_products( $to_archive ) );
					$this->archive_confirmation_outdated = true;
					$this->log( 'Archive anyway: the set of affected products changed since it was confirmed — archived nothing, showing the updated list instead.' );
					return 0;
				}
			}
			foreach ( $to_archive as $post_id ) {
				$this->archive_single_product( $post_id, $client );
			}
			delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
			return count( $to_archive );
		}

		// A product that was ALREADY on the blocked list from a PREVIOUS
		// run stays excluded from automatic archiving on this run too,
		// no matter what today's fraction looks like — a later
		// denominator shift (e.g. unrelated new products appearing,
		// which lowers the percentage even though these specific
		// products are still just as gone) must never let a
		// previously-blocked removal slip through without an explicit
		// "Archive anyway" confirmation.
		$previously_blocked_ids = wp_list_pluck( (array) get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED, array() ), 'post_id' );
		$still_blocked   = array_values( array_intersect( $to_archive, $previously_blocked_ids ) );
		$new_candidates  = array_values( array_diff( $to_archive, $previously_blocked_ids ) );

		$exceeds_cap = $previously_published_count > 0
			&& count( $to_archive ) / $previously_published_count > self::MAX_ARCHIVE_FRACTION;

		if ( $exceeds_cap || $still_blocked ) {
			$blocked_ids = $exceeds_cap ? $to_archive : $still_blocked;
			$this->log( sprintf(
				'%d of %d previously-published products %s blocked from archiving (safety cap or a prior unconfirmed block) — leaving them untouched. Use the admin UI\'s "Archive anyway" action if this is intentional.',
				count( $blocked_ids ),
				$previously_published_count,
				1 === count( $blocked_ids ) ? 'is' : 'are'
			) );
			update_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED, $this->describe_blocked_products( $blocked_ids ) );
			// Anything NOT part of the blocked set (i.e. a genuinely new
			// candidate, when the overall cap itself wasn't exceeded)
			// still gets archived normally this run.
			$archivable_now = $exceeds_cap ? array() : $new_candidates;
			foreach ( $archivable_now as $post_id ) {
				$this->archive_single_product( $post_id, $client );
			}
			return count( $archivable_now );
		}

		delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
		foreach ( $to_archive as $post_id ) {
			$this->archive_single_product( $post_id, $client );
		}

		return count( $to_archive );
	}

	/**
	 * Builds the human-readable list stored for the admin UI when the
	 * archive-safety-cap blocks a run — shown on the Sync tab with an
	 * "Archive anyway" action that reruns with the cap bypassed.
	 *
	 * @param int[] $post_ids
	 * @return array[] array of array('post_id','name','stripe_id')
	 */
	private function describe_blocked_products( $post_ids ) {
		$items = array();
		foreach ( $post_ids as $post_id ) {
			$items[] = array(
				'post_id'   => $post_id,
				'name'      => get_the_title( $post_id ),
				'stripe_id' => get_post_meta( $post_id, '_sws_stripe_product_id', true ),
			);
		}
		return $items;
	}

	/**
	 * Sets the product to draft AND deactivates its current Stripe Payment
	 * Link, so a bookmarked/shared copy of the URL stops accepting
	 * payments the moment the product is archived — previously only the
	 * WooCommerce side was updated, leaving the link live indefinitely.
	 *
	 * A failed deactivation is flagged (`_sws_pending_deactivation_link_id`,
	 * the same field resolve_payment_link() already retries on a product's
	 * next real sync) AND additionally retried the next time ANY sync
	 * runs, via retry_pending_link_deactivations() — a product that stays
	 * archived forever (never re-synced through upsert_woocommerce_product
	 * again) would otherwise never get another chance to retry.
	 *
	 * @param int                     $post_id
	 * @param SWS_Stripe_Client|null  $client
	 */
	private function archive_single_product( $post_id, $client = null ) {
		if ( $this->dry_run ) {
			return;
		}

		$link_id = $this->current_payment_link_id_for( $post_id );
		if ( $link_id && $client ) {
			$result = $client->deactivate_payment_link( $link_id );
			if ( is_wp_error( $result ) ) {
				$this->log( "Failed to deactivate Payment Link {$link_id} while archiving product #{$post_id}: " . $result->get_error_message() . ' — will retry on the next run.' );
				$this->queue_pending_deactivation( $post_id, $link_id );
			} else {
				$this->clear_pending_deactivation( $post_id, $link_id );
			}
			// Marks that THIS link, for THIS price, was deactivated by an
			// archive — resolve_payment_link() checks this so a later
			// republish at the SAME price reactivates it instead of
			// blindly reusing the (now inactive) cached URL.
			update_post_meta( $post_id, '_sws_payment_link_deactivated_by_sync', 'yes' );
		}

		wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
		update_post_meta( $post_id, '_sws_archived_by_sync', 'yes' );
		$this->log( "Archived WC product #{$post_id}." );
	}

	/**
	 * @param int $post_id
	 * @return string|null The Payment Link ID for the product's CURRENT
	 *                      price, or null if none is on record.
	 */
	private function current_payment_link_id_for( $post_id ) {
		$price_id       = get_post_meta( $post_id, '_sws_stripe_price_id', true );
		$links_by_price = $this->get_links_by_price_meta( $post_id );
		return $price_id && isset( $links_by_price[ $price_id ] ) ? $links_by_price[ $price_id ] : null;
	}

	/**
	 * Reads `_sws_payment_links_by_price` (price_id => link_id) safely,
	 * migrates the OLDER, pre-"links_by_price" meta format into it, and
	 * drops any stray garbage entry (issue #4).
	 *
	 * Bugs fixed here:
	 * - `(array) get_post_meta( $id, $key, true )` turned a genuinely
	 *   MISSING meta value (get_post_meta() returns '' for that) into
	 *   `array('')` -- a one-element array with an empty-string KEY --
	 *   which then got written back out as-is by later code, on every
	 *   shop that had ever synced before this fix. Any such stray
	 *   `''` key is dropped here, regardless of whether migration runs.
	 * - A product synced by an EARLIER plugin version had only a
	 *   single `_sws_payment_link_id` / `_sws_payment_link_price_id`
	 *   pair. The first version of this fix only migrated it while
	 *   `_sws_payment_links_by_price` was still completely empty --
	 *   but every version since v0.2.0 writes that meta on the FIRST
	 *   sync, so by the time a shop upgrades to this fix it is
	 *   normally no longer empty, and the legacy pair was never
	 *   migrated at all. Fixed: migration now runs whenever the
	 *   legacy pair is present, however many entries are already on
	 *   record -- without overwriting an existing entry for that same
	 *   price. If the legacy link turns out not to be the product's
	 *   CURRENT one (price already moved on), it's queued via #39's
	 *   pending-deactivation list rather than assumed already handled,
	 *   since the normal price-change code path never saw it either.
	 *
	 * @param int  $post_id
	 * @param bool $persist Pass false from a dry run: the migrated/
	 *                       cleaned values are still returned and USED
	 *                       for the preview, but nothing is written to
	 *                       the database and nothing is queued.
	 * @return array price_id => link_id
	 */
	private function get_links_by_price_meta( $post_id, $persist = true ) {
		$raw            = get_post_meta( $post_id, '_sws_payment_links_by_price', true );
		$links_by_price = is_array( $raw ) ? $raw : array();
		$changed        = false;

		// Drop the stray `0 => ''` garbage entry left behind by the old
		// `(array) get_post_meta(...)` cast: a genuinely missing meta
		// value makes get_post_meta() return '' (single=true mode),
		// and `(array) ''` is `array(0 => '')` -- an integer key 0
		// with an empty string value -- NOT an empty array. Once any
		// real price got added afterwards, that stray entry stayed
		// mixed in forever (seen as `"0":""` once persisted/JSON'd).
		foreach ( array( 0, '', null ) as $stray_key ) {
			if ( array_key_exists( $stray_key, $links_by_price ) && '' === $links_by_price[ $stray_key ] ) {
				unset( $links_by_price[ $stray_key ] );
				$changed = true;
			}
		}

		$legacy_link_id  = get_post_meta( $post_id, '_sws_payment_link_id', true );
		$legacy_price_id = get_post_meta( $post_id, '_sws_payment_link_price_id', true );
		if ( $legacy_link_id && $legacy_price_id ) {
			if ( ! isset( $links_by_price[ $legacy_price_id ] ) ) {
				$links_by_price[ $legacy_price_id ] = $legacy_link_id;
				$changed                             = true;

				// The legacy link is only "current" if it matches the
				// product's current price. If it doesn't, the normal
				// price-change code in resolve_payment_link() never
				// saw it (it was invisible before this fix), so it
				// must be queued explicitly or it stays active
				// forever, untracked -- exactly the bug #4 reports.
				$current_price_id = get_post_meta( $post_id, '_sws_stripe_price_id', true );
				if ( $persist && $current_price_id && $legacy_price_id !== $current_price_id ) {
					$this->queue_pending_deactivation( $post_id, $legacy_link_id );
				}
			} elseif ( $persist && $links_by_price[ $legacy_price_id ] !== $legacy_link_id ) {
				// The SAME price already has a DIFFERENT link on
				// record (e.g. a shop that synced with an older,
				// pre-migration build in between: it created a brand
				// new link for the unchanged price because it never
				// saw the legacy pair, leaving the old one active and
				// untracked). The legacy link is never the one in use
				// here by definition -- queue it for deactivation
				// before the legacy meta is deleted below, or it's
				// lost track of forever, same as the #4 bug itself.
				$this->queue_pending_deactivation( $post_id, $legacy_link_id );
			}
			if ( $persist ) {
				delete_post_meta( $post_id, '_sws_payment_link_id' );
				delete_post_meta( $post_id, '_sws_payment_link_price_id' );
				$this->log( "Migrated legacy Payment Link meta for WC product #{$post_id} into _sws_payment_links_by_price." );
			}
		}

		if ( $persist && $changed ) {
			update_post_meta( $post_id, '_sws_payment_links_by_price', $links_by_price );
		}

		return $links_by_price;
	}

	/**
	 * Issue #5: `_sws_pending_deactivation_link_id` used to store a
	 * single scalar link ID — a SECOND failed deactivation (for a
	 * DIFFERENT link on the same product) silently overwrote the
	 * first, losing track of it forever. These three helpers make it a
	 * list instead, transparently migrating an old scalar value if one
	 * is still on record from before this fix.
	 *
	 * @param int $post_id
	 * @return string[] Pending deactivation link IDs (deduplicated).
	 */
	private function pending_deactivation_link_ids( $post_id ) {
		$raw = get_post_meta( $post_id, '_sws_pending_deactivation_link_id', true );
		if ( is_array( $raw ) ) {
			return array_values( array_unique( array_filter( $raw ) ) );
		}
		return $raw ? array( $raw ) : array();
	}

	/**
	 * Queues a link for a deactivation retry on a later run. Does NOT
	 * decide whether that's currently safe (e.g. whether this link is
	 * the product's active one right now) — callers already know their
	 * own context for that; see archive_single_product() and
	 * upsert_woocommerce_product() for why. The actual "never
	 * deactivate the current link" guarantee (issue #5's first
	 * acceptance criterion) lives in the CONSUMING code instead:
	 * retry_pending_link_deactivations() and resolve_payment_link()'s
	 * own early retry pass both check this at retry time, which is
	 * when it actually matters (the "current" link can change between
	 * when something is queued and when it's retried).
	 *
	 * @param int    $post_id
	 * @param string $link_id
	 */
	private function queue_pending_deactivation( $post_id, $link_id ) {
		if ( ! $link_id ) {
			return;
		}
		$pending = $this->pending_deactivation_link_ids( $post_id );
		if ( ! in_array( $link_id, $pending, true ) ) {
			$pending[] = $link_id;
		}
		update_post_meta( $post_id, '_sws_pending_deactivation_link_id', $pending );
	}

	/**
	 * Removes one link from the pending-deactivation list — called
	 * whenever that link is confirmed deactivated, OR becomes (or
	 * stays) the product's current link again (issue #5's second
	 * acceptance criterion: reactivating a link removes it from the
	 * pending list, so a later retry can never accidentally kill it).
	 *
	 * @param int    $post_id
	 * @param string $link_id
	 */
	private function clear_pending_deactivation( $post_id, $link_id ) {
		$pending = array_values( array_diff( $this->pending_deactivation_link_ids( $post_id ), array( $link_id ) ) );
		if ( empty( $pending ) ) {
			delete_post_meta( $post_id, '_sws_pending_deactivation_link_id' );
		} else {
			update_post_meta( $post_id, '_sws_pending_deactivation_link_id', $pending );
		}
	}

	/**
	 * Retries every still-pending Payment Link deactivation that a
	 * PREVIOUS archive_single_product() call couldn't complete — covers
	 * the case of a product that stays archived indefinitely (never goes
	 * through upsert_woocommerce_product() again, so resolve_payment_link()'s
	 * own retry logic never gets a chance to run for it). Called once per
	 * sync run, before the main upsert loop.
	 *
	 * @param SWS_Stripe_Client $client
	 */
	private function retry_pending_link_deactivations( $client ) {
		$query = new WP_Query( array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash', 'auto-draft', 'inherit' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'     => '_sws_pending_deactivation_link_id',
					'compare' => 'EXISTS',
				),
			),
		) );
		foreach ( $query->posts as $post_id ) {
			$pending_ids = $this->pending_deactivation_link_ids( $post_id );
			if ( empty( $pending_ids ) ) {
				continue;
			}
			// Never deactivate a link that has since become the CURRENT
			// one again for a product that is actually PUBLISHED again
			// (e.g. it republished at the same price after this pending
			// entry was queued, and resolve_payment_link() didn't get a
			// chance to clear it for whatever reason) — clearing the
			// stale entry here is enough, no API call needed. A product
			// that is NOT published must still have its link(s)
			// deactivated regardless of what the price-map says is
			// "current" — an archived/trashed product's link should
			// never stay active just because no OTHER price took over.
			// Issue #5: this now loops over EVERY pending link for this
			// product (previously only one could ever be remembered at
			// a time, silently losing track of any earlier one), and
			// re-checks "is this the current link" per entry so a
			// DIFFERENT, genuinely-stale link is still retried even
			// when one of the others turns out to be current again.
			$is_published = 'publish' === get_post_status( $post_id );
			$current_link  = $is_published ? $this->current_payment_link_id_for( $post_id ) : null;
			foreach ( $pending_ids as $link_id ) {
				if ( $is_published && $link_id === $current_link ) {
					$this->clear_pending_deactivation( $post_id, $link_id );
					continue;
				}
				$result = $client->deactivate_payment_link( $link_id );
				if ( ! is_wp_error( $result ) ) {
					$this->clear_pending_deactivation( $post_id, $link_id );
				}
			}
		}
	}

	/**
	 * Preview how many currently-published synced products would be
	 * archived if the metadata filter were applied right now — used by the
	 * admin UI's confirmation step BEFORE the filter setting is actually
	 * turned on/applied. Entirely read-only (one Stripe list call, no
	 * WooCommerce writes), safe to call at any time.
	 *
	 * @param SWS_Stripe_Client $client
	 * @param string            $key
	 * @param string            $value
	 * @return array|WP_Error array('matching' => int, 'would_archive' => int, 'total_published' => int, 'to_archive_ids' => int[])
	 */
	public function preview_filter_impact( $client, $key, $value ) {
		$products = $client->list_active_products();
		if ( is_wp_error( $products ) ) {
			return $products;
		}

		$matching_ids = array();
		foreach ( $products as $stripe_product ) {
			$actual = $stripe_product['metadata'][ $key ] ?? null;
			if ( null !== $actual && 0 === strcasecmp( (string) $actual, (string) $value ) ) {
				$matching_ids[] = $stripe_product['id'];
			}
		}

		$query = new WP_Query( array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'     => '_sws_stripe_product_id',
					'compare' => 'EXISTS',
				),
			),
		) );

		$to_archive_ids = array();
		foreach ( $query->posts as $post_id ) {
			$stripe_id = get_post_meta( $post_id, '_sws_stripe_product_id', true );
			if ( ! in_array( $stripe_id, $matching_ids, true ) ) {
				$to_archive_ids[] = $post_id;
			}
		}

		return array(
			'matching'        => count( $matching_ids ),
			'would_archive'   => count( $to_archive_ids ),
			'total_published' => count( $query->posts ),
			'to_archive_ids'  => $to_archive_ids,
			// Issue #21: the EXACT Stripe product list this preview was
			// computed from. Handing this straight to run() lets the
			// actual apply reuse this one fetch instead of fetching
			// Stripe a second time -- which would otherwise leave a
			// window between "we just verified X" and "we act on
			// whatever Stripe says NOW" for Stripe to change in.
			'products'        => $products,
		);
	}

	/**
	 * Create or update the WooCommerce "external" product matching one
	 * Stripe product, via WC_Product_External (not raw wp_insert_post +
	 * meta) so WooCommerce's own price lookup table / sorting / caching
	 * all stay consistent. Matching key: post meta `_sws_stripe_product_id`.
	 *
	 * In dry-run mode, every decision below (create vs. update vs. skip,
	 * archive-or-not, price/link resolution outcome) is computed exactly
	 * the same way — only the actual WRITES (product->save(), post meta,
	 * Stripe payment-link create/reactivate/deactivate, image download)
	 * are skipped.
	 *
	 * @param array             $stripe_product
	 * @param SWS_Stripe_Client $client
	 * @return string 'created'|'updated'|'skipped'
	 */
	private function upsert_woocommerce_product( $stripe_product, $client ) {
		$stripe_id     = $stripe_product['id'];
		$default_price = isset( $stripe_product['default_price'] ) ? $stripe_product['default_price'] : null;

		$existing_id     = $this->find_existing_product_id( $stripe_id );
		$is_new          = empty( $existing_id );
		$currently_live  = ! $is_new && 'publish' === get_post_status( $existing_id );

		$has_usable_price = ! empty( $default_price ) && ! empty( $default_price['id'] )
			&& $this->has_fixed_amount( $default_price )
			&& $this->currency_matches_shop( $default_price );

		if ( ! $has_usable_price ) {
			$reason = empty( $default_price ) || empty( $default_price['id'] )
				? 'No price (default_price) set on Stripe.'
				: ( ! $this->has_fixed_amount( $default_price )
					? 'Price has no fixed amount (tiered/custom pricing is not supported by this sync).'
					: sprintf(
						'Stripe price currency (%s) does not match the shop currency (%s).',
						strtoupper( $default_price['currency'] ),
						strtoupper( get_woocommerce_currency() )
					) );

			// Only an existing product that is CURRENTLY published gets
			// archived here — never touch a product an admin already
			// hid/trashed themselves, and never do anything for a
			// brand-new product that was simply never valid to begin with.
			if ( $currently_live ) {
				$this->archive_single_product( $existing_id, $client );
				$reason .= $this->dry_run ? ' Existing product would be archived.' : ' Existing product archived.';
			} elseif ( ! $is_new ) {
				$reason .= ' Existing product left untouched (already not published).';
			} else {
				$reason .= ' Not created.';
			}

			$this->last_skip_reason = $reason;
			$this->log( "Product {$stripe_id}: {$reason}" );
			return 'skipped';
		}

		$is_recurring     = ! empty( $default_price['recurring'] );
		$recurring_interval       = $is_recurring ? ( $default_price['recurring']['interval'] ?? '' ) : '';
		$recurring_interval_count = $is_recurring ? ( (int) ( $default_price['recurring']['interval_count'] ?? 1 ) ) : 1;

		// Always re-instantiate as WC_Product_External, even for an
		// existing post — if an admin manually changed the product type
		// (e.g. to "Simple"), wc_get_product() would return THAT subclass
		// instead, and calling set_button_text() on it is a fatal error
		// (undefined method) that previously took down the rest of the
		// sync batch with it. Constructing WC_Product_External directly
		// and calling save() both self-heals the type back to External
		// (WooCommerce's own data store re-applies the product_type term
		// based on get_type() on save) and makes this call always safe.
		// In dry-run mode we still construct it (read-only: pulls current
		// data) but never call save() on it.
		$product = new WC_Product_External( $is_new ? 0 : $existing_id );

		$product->set_name( sanitize_text_field( $stripe_product['name'] ) );
		$product->set_description( wp_kses_post( $stripe_product['description'] ?? '' ) );
		$product->set_button_text( self::BUTTON_LABEL );

		// Clear any manually-set WooCommerce sale price. Stripe is the
		// single source of truth for price on a synced product; a stale
		// promotional sale price left over from a manual edit would
		// otherwise keep winning WooCommerce's own get_price() logic and
		// display an old discounted number next to the new real price.
		$product->set_sale_price( '' );

		// Only touch publication status in the cases we're actually
		// responsible for: a brand-new product gets published; an EXISTING
		// product only gets (re-)published if WE were the ones who
		// archived it previously (the flag is cleared once we do) AND it
		// is still sitting exactly where our own archive left it ('draft').
		// If an admin has since trashed it or set it to private themselves,
		// the flag alone must not override that — only a product our own
		// archive_single_product() put into 'draft' gets auto-republished.
		if ( $is_new ) {
			$product->set_status( 'publish' );
		} elseif ( 'yes' === get_post_meta( $existing_id, '_sws_archived_by_sync', true )
			&& 'draft' === get_post_status( $existing_id )
		) {
			$product->set_status( 'publish' );
		}

		// Resolve the payment link BEFORE committing the new price, and
		// only commit the price if the link step actually succeeded — a
		// product must never end up showing a NEW price next to an OLD
		// (possibly now-invalid) payment link, or vice versa.
		$link = $this->resolve_payment_link( $is_new ? 0 : $existing_id, $stripe_id, $default_price, $client, 'publish' === $product->get_status() );
		if ( false === $link ) {
			$this->last_skip_reason = 'Payment link could not be created/updated on Stripe — price left unchanged to avoid a mismatch between the displayed price and the checkout link.';
			$this->log( "Product {$stripe_id}: payment link step failed, not updating price this run." );
			return 'skipped';
		}

		$price_decimal = $this->format_amount( $default_price['unit_amount'], $default_price['currency'] );
		$product->set_regular_price( $price_decimal );
		$product->set_price( $price_decimal );
		$product->set_product_url( $link['url'] );

		if ( $this->dry_run ) {
			// Everything above (including resolve_payment_link()) was
			// purely a read/simulate pass; nothing to save, and we already
			// know create-vs-update from $is_new.
			$this->log( ( $is_new ? 'Would create' : 'Would update' ) . " WC product for Stripe product {$stripe_id} (dry run)." );
			return $is_new ? 'created' : 'updated';
		}

		$product_id = $product->save();

		if ( ! $product_id ) {
			$this->last_skip_reason = 'Could not save the WooCommerce product.';
			$this->log( "Failed to save WC product for {$stripe_id}." );
			return 'skipped';
		}

		if ( 'yes' === get_post_meta( $product_id, '_sws_archived_by_sync', true ) && 'publish' === get_post_status( $product_id ) ) {
			delete_post_meta( $product_id, '_sws_archived_by_sync' );
		}

		update_post_meta( $product_id, '_sws_stripe_product_id', $stripe_id );
		update_post_meta( $product_id, '_sws_stripe_price_id', $default_price['id'] );
		update_post_meta( $product_id, '_sws_stripe_price_recurring', $is_recurring ? 'yes' : 'no' );
		update_post_meta( $product_id, '_sws_recurring_interval', $recurring_interval );
		update_post_meta( $product_id, '_sws_recurring_interval_count', $recurring_interval_count );
		update_post_meta( $product_id, '_sws_payment_links_by_price', $link['links_by_price'] );
		update_post_meta( $product_id, '_sws_payment_link_url', $link['url'] );

		// Deactivate the OLD link (flagged by resolve_payment_link() when
		// the price actually changed) only now that the product itself
		// has successfully saved with the new price/link — if this call
		// fails, flag it for a retry on the next run rather than losing
		// track of it.
		if ( $link['deactivate'] ) {
			$deactivate = $client->deactivate_payment_link( $link['deactivate'] );
			if ( is_wp_error( $deactivate ) ) {
				$this->log( "Failed to deactivate old Payment Link {$link['deactivate']} for {$stripe_id}: " . $deactivate->get_error_message() . ' — will retry next run.' );
				// Issue #5: ADD to the pending list instead of
				// overwriting it -- a second, unrelated failed
				// deactivation (e.g. this product's price changed
				// again before the first retry succeeded) must not
				// silently lose track of an earlier still-pending one.
				$this->queue_pending_deactivation( $product_id, $link['deactivate'] );
			}
		}

		if ( $is_new && ! empty( $stripe_product['images'][0] ) ) {
			$this->maybe_set_featured_image( $product_id, $stripe_product['images'][0] );
		}

		$this->log( ( $is_new ? 'Created' : 'Updated' ) . " WC product #{$product_id} for Stripe product {$stripe_id}." );
		return $is_new ? 'created' : 'updated';
	}

	/**
	 * @param array $price Stripe price object.
	 * @return bool
	 */
	private function has_fixed_amount( $price ) {
		if ( ! empty( $price['billing_scheme'] ) && 'per_unit' !== $price['billing_scheme'] ) {
			return false; // tiered or graduated
		}
		return isset( $price['unit_amount'] ) && null !== $price['unit_amount'];
	}

	/**
	 * @param array $price Stripe price object.
	 * @return bool
	 */
	private function currency_matches_shop( $price ) {
		return strtoupper( $price['currency'] ) === strtoupper( get_woocommerce_currency() );
	}

	/**
	 * Resolve (create, reuse, or reactivate) the Payment Link for the
	 * product's CURRENT price. Tracks every distinct price this product has
	 * ever had in `_sws_payment_links_by_price` (price_id => link_id) so
	 * reverting to an earlier price REACTIVATES the link that already
	 * exists for it instead of calling create_payment_link() again — which,
	 * inside Stripe's ~24h idempotency-key cache window, would simply
	 * return the old (deactivated) link object rather than a fresh, active
	 * one.
	 *
	 * In dry-run mode, no Stripe write call is made at all — the outcome
	 * (would-create / would-reactivate / would-reuse) is inferred purely
	 * from existing post meta, and a placeholder URL is returned so the
	 * rest of upsert_woocommerce_product()'s logic still has something to
	 * work with without needing its own dry-run branch for this part.
	 *
	 * @param int                $existing_product_id 0 for a not-yet-created product.
	 * @param string             $stripe_id
	 * @param array              $default_price
	 * @param SWS_Stripe_Client  $client
	 * @param bool               $will_be_published Whether the product IS
	 *                           currently published or is ABOUT to become
	 *                           published by this very save — a link is
	 *                           only ever reactivated for a product that
	 *                           will actually be visible; a hidden
	 *                           (private/draft/trashed) product keeps
	 *                           whatever link state it already has instead
	 *                           of silently reactivating a link nobody
	 *                           should be able to use yet.
	 * @return array|false array('url', 'links_by_price', 'deactivate' => link_id|null), or false if this step failed.
	 */
	private function resolve_payment_link( $existing_product_id, $stripe_id, $default_price, $client, $will_be_published = true ) {
		$price_id          = $default_price['id'];
		$links_by_price     = $existing_product_id ? $this->get_links_by_price_meta( $existing_product_id, ! $this->dry_run ) : array();
		$current_price_id  = $existing_product_id ? get_post_meta( $existing_product_id, '_sws_stripe_price_id', true ) : '';
		$price_changed     = $current_price_id !== $price_id;
		$to_deactivate     = null;

		if ( $this->dry_run ) {
			if ( isset( $links_by_price[ $price_id ] ) ) {
				$url = $price_changed
					? '[dry run] would reactivate existing Payment Link for this price'
					: ( get_post_meta( $existing_product_id, '_sws_payment_link_url', true ) ?: '[dry run] would reuse existing Payment Link' );
			} else {
				$url = '[dry run] would create a new Payment Link';
			}
			return array(
				'url'            => $url,
				'links_by_price' => $links_by_price,
				'deactivate'     => null,
			);
		}

		// Retry any deactivation that failed on a previous run before
		// doing anything else — otherwise a transient failure here means
		// the old link just stays active forever (nobody ever looks at it
		// again once the price has already moved on). NEVER retry it if
		// it's actually the link THIS run is about to use again for the
		// current price — that would deactivate the very link we're
		// re-activating a few lines below.
		if ( $existing_product_id ) {
			$current_price_link = $links_by_price[ $price_id ] ?? null;
			// Issue #5: retries EVERY pending link for this product, not
			// just a single remembered one -- a second, different
			// failure used to silently overwrite the first, losing
			// track of it forever.
			foreach ( $this->pending_deactivation_link_ids( $existing_product_id ) as $pending ) {
				if ( $pending === $current_price_link ) {
					continue;
				}
				$retry = $client->deactivate_payment_link( $pending );
				if ( ! is_wp_error( $retry ) ) {
					$this->clear_pending_deactivation( $existing_product_id, $pending );
				}
			}
		}

		if ( isset( $links_by_price[ $price_id ] ) ) {
			$link_id = $links_by_price[ $price_id ];
			if ( $price_changed ) {
				if ( ! $will_be_published ) {
					// Hidden product (private/draft/trash, not something
					// we're republishing) — never reactivate a link
					// nobody should be able to use yet. Just record the
					// mapping and flag that THIS price's link still needs
					// activating once the product actually goes live —
					// without the flag, the cached URL stored here would
					// be reused blindly on a later republish (review
					// bug: price A -> B -> private -> back to A -> publish
					// showed A's price next to B's now-inactive link).
					$url = get_post_meta( $existing_product_id, '_sws_payment_link_url', true ) ?: "https://dashboard.stripe.com/payment-links/{$link_id}";
					update_post_meta( $existing_product_id, '_sws_payment_link_deactivated_by_sync', 'yes' );
				} else {
					// We've seen this price before (A -> B -> A) — reactivate
					// its original link instead of creating a new one.
					$result = $client->reactivate_payment_link( $link_id );
					if ( is_wp_error( $result ) ) {
						$this->log( "Failed to reactivate Payment Link {$link_id} for {$stripe_id}: " . $result->get_error_message() );
						return false;
					}
					$url = $result['url'];
				}
			} else {
				// Nothing changed since last run — the URL we already
				// have on file for this price is still correct, UNLESS
				// this exact link was deactivated by an earlier archive
				// (the product is now being republished at the SAME
				// price) — in that case the cached URL points at a now
				// INACTIVE link and must be explicitly reactivated, not
				// reused blindly. Also fall back to an API call if that
				// meta is somehow missing. Either way, NEVER make a
				// reactivation call for a product that isn't (about to
				// be) published — see the $will_be_published docblock.
				$deactivated_by_sync = 'yes' === get_post_meta( $existing_product_id, '_sws_payment_link_deactivated_by_sync', true );
				$url = ( $deactivated_by_sync && $will_be_published ) ? '' : get_post_meta( $existing_product_id, '_sws_payment_link_url', true );
				if ( ! $url && $will_be_published ) {
					$result = $client->reactivate_payment_link( $link_id );
					if ( is_wp_error( $result ) ) {
						$this->log( "Failed to reactivate Payment Link {$link_id} for {$stripe_id}: " . $result->get_error_message() );
						return false;
					}
					$url = $result['url'];
					if ( $deactivated_by_sync ) {
						delete_post_meta( $existing_product_id, '_sws_payment_link_deactivated_by_sync' );
					}
				} elseif ( ! $url ) {
					// Hidden product, no cached URL to fall back on —
					// just reference the link by its dashboard URL rather
					// than making a write call for something nobody will
					// see yet.
					$url = "https://dashboard.stripe.com/payment-links/{$link_id}";
				}
			}
		} else {
			$result = $client->create_payment_link( $price_id );
			if ( is_wp_error( $result ) ) {
				$this->log( "Failed to create Payment Link for {$stripe_id}: " . $result->get_error_message() );
				return false;
			}
			$link_id = $result['id'];
			$url     = $result['url'];
		}

		$links_by_price[ $price_id ] = $link_id;

		// This price has a live link again one way or another (reused,
		// reactivated, or freshly created) — any stale "deactivated by
		// archive" flag for an earlier price no longer applies, and if
		// THIS link was the one flagged pending-deactivation, that flag
		// is now stale too: deactivating it next run would kill the
		// link this product is actively using again. (Review-reported
		// bug: a product could return to 'publish' with its link active
		// again while a pending-deactivation retry for that SAME link
		// was still queued from before, and the next run's retry would
		// then deactivate a published product's current link.)
		//
		// ONLY clear these when $will_be_published is true — for a
		// hidden product we deliberately did NOT reactivate anything
		// above, so the flags must survive untouched until a LATER run
		// actually republishes it and does the real reactivation.
		if ( $existing_product_id && $will_be_published ) {
			delete_post_meta( $existing_product_id, '_sws_payment_link_deactivated_by_sync' );
			// Issue #5: removes just THIS link from the pending list
			// (not the whole list), so an unrelated, genuinely-still-
			// pending link for a DIFFERENT price on this same product
			// survives untouched.
			$this->clear_pending_deactivation( $existing_product_id, $link_id );
		}

		// Price actually changed to something DIFFERENT from before: the
		// OLD link needs deactivating so a bookmarked/shared copy of it
		// stops accepting payments at the stale price. The caller performs
		// the actual deactivation call AFTER the product is saved (so a
		// failure there doesn't block the save that already succeeded);
		// we just flag which link id that is.
		if ( $price_changed && $current_price_id && isset( $links_by_price[ $current_price_id ] ) ) {
			$to_deactivate = $links_by_price[ $current_price_id ];
		}

		return array(
			'url'             => $url,
			'links_by_price'  => $links_by_price,
			'deactivate'      => $to_deactivate,
		);
	}

	/**
	 * @param string $stripe_product_id
	 * @return int|null WC product post ID, or null if none found yet.
	 */
	private function find_existing_product_id( $stripe_product_id ) {
		$query = new WP_Query( array(
			'post_type'      => 'product',
			// 'any' deliberately excludes 'trash' in WordPress — without
			// listing it explicitly, a product an admin trashed gets
			// treated as "doesn't exist" and recreated from scratch on
			// the next sync instead of staying gone.
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'trash' ),
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'   => '_sws_stripe_product_id',
					'value' => $stripe_product_id,
				),
			),
		) );

		return ! empty( $query->posts ) ? (int) $query->posts[0] : null;
	}

	/**
	 * Stripe amounts are integer "smallest currency unit" (cents for EUR/USD,
	 * no subdivision for zero-decimal currencies like JPY). This scaffold
	 * only handles the common 2-decimal case.
	 *
	 * @param int    $unit_amount
	 * @param string $currency
	 * @return string e.g. "19.99"
	 */
	private function format_amount( $unit_amount, $currency ) {
		$zero_decimal = in_array( strtolower( $currency ), array( 'jpy', 'krw', 'vnd' ), true );
		return $zero_decimal ? (string) $unit_amount : number_format( $unit_amount / 100, 2, '.', '' );
	}

	/**
	 * Download a Stripe product image and set it as the WC product's
	 * featured image. Stripe image URLs commonly have no file extension
	 * (e.g. ".../img_abc123"), which media_sideload_image() rejects
	 * outright since it guesses the file type from the URL alone. We
	 * instead download the bytes ourselves and derive the extension from
	 * the response's actual Content-Type header.
	 *
	 * Uses wp_safe_remote_get() (not wp_remote_get()) — it additionally
	 * blocks requests that resolve to internal/private IP ranges, which
	 * matters here because the URL being fetched ultimately originates
	 * from Stripe-hosted product data, not a value we fully control.
	 *
	 * @param int    $post_id
	 * @param string $image_url
	 */
	private function maybe_set_featured_image( $post_id, $image_url ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$response = wp_safe_remote_get( $image_url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			$this->log( "Could not download image for product #{$post_id}: " . ( is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ) );
			return;
		}

		$content_type = wp_remote_retrieve_header( $response, 'content-type' );
		$ext_map      = array(
			'image/jpeg' => 'jpg',
			'image/jpg'  => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
		);
		$ext = $ext_map[ $content_type ] ?? null;
		if ( ! $ext ) {
			$this->log( "Unrecognized image content-type ({$content_type}) for product #{$post_id} — skipping image." );
			return;
		}

		$bits = wp_upload_bits( 'sws-' . $post_id . '-' . time() . '.' . $ext, null, wp_remote_retrieve_body( $response ) );
		if ( ! empty( $bits['error'] ) ) {
			$this->log( "Could not store image for product #{$post_id}: " . $bits['error'] );
			return;
		}

		$attachment = array(
			'post_mime_type' => $content_type,
			'post_title'     => sanitize_file_name( basename( $bits['file'] ) ),
			'post_content'   => '',
			'post_status'    => 'inherit',
		);
		$attachment_id = wp_insert_attachment( $attachment, $bits['file'], $post_id );
		if ( is_wp_error( $attachment_id ) ) {
			$this->log( "Could not create attachment for product #{$post_id}: " . $attachment_id->get_error_message() );
			return;
		}
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $bits['file'] ) );
		set_post_thumbnail( $post_id, $attachment_id );
	}

	/**
	 * Minimal logging helper — writes to the WordPress debug log when
	 * WP_DEBUG_LOG is enabled, prefixed so it's easy to grep. Never passed
	 * an API key or webhook secret anywhere in this class.
	 *
	 * @param string $message
	 */
	private function log( $message ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[Stripe WooCommerce Sync] ' . $message );
		}
	}
}
