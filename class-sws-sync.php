<?php
/**
 * SWS_Sync — syncs active Stripe products into WooCommerce as "external"
 * products, each pointing at a Stripe Payment Link (no WooCommerce
 * checkout/cart involved — same pattern used on the existing shop).
 *
 * Hardened across two security/QA review rounds:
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
 * - Payment Links are tracked per distinct price (not just "the current
 *   one"), so reverting A -> B -> A reactivates the original link instead
 *   of hitting Stripe's idempotency-key cache and getting back a stale,
 *   still-deactivated object.
 * - Price and payment-link updates are applied together or not at all for
 *   a given product, so a failed link step never leaves a new price next
 *   to an old link (or vice versa).
 * - A real MySQL-level lock (GET_LOCK) instead of a transient, which is
 *   not atomic against two truly simultaneous requests.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-sws-stripe-client.php';

class SWS_Sync {

	const BUTTON_LABEL = 'Buy now';

	/** MySQL GET_LOCK() name + timeout (seconds, 0 = don't block/wait). */
	const LOCK_NAME    = 'sws_sync_lock';
	const LOCK_TIMEOUT = 0;

	/**
	 * Never archive more than this fraction of previously-published synced
	 * products in a single run. A sudden near-total drop almost always
	 * means something is wrong upstream (wrong/misconfigured Stripe
	 * account, a key with the wrong permissions, a bug) rather than a
	 * genuine "the merchant deleted most of their catalog" event.
	 */
	const MAX_ARCHIVE_FRACTION = 0.5;

	/** @var string Set right before returning 'skipped', read by run(). */
	private $last_skip_reason = '';

	/**
	 * Entry point, called by the cron hook (or the manual "Sync now" button).
	 */
	public function run() {
		global $wpdb;

		$got_lock = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::LOCK_NAME, self::LOCK_TIMEOUT ) );
		if ( 1 !== $got_lock ) {
			$this->log( 'A sync is already running (or the lock could not be acquired) — skipping this trigger.' );
			return;
		}

		try {
			$this->run_locked();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::LOCK_NAME ) );
		}
	}

	private function run_locked() {
		$api_key = sws_get_stripe_api_key();

		if ( empty( $api_key ) ) {
			$this->log( 'No Stripe API key configured — skipping sync.' );
			return;
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->log( 'WooCommerce is not active — skipping sync.' );
			return;
		}

		$this->log( 'Sync started.' );

		$client   = new SWS_Stripe_Client( $api_key );
		$products = $client->list_active_products();

		// CRITICAL: an API error (revoked key, network issue, Stripe outage)
		// must NOT be treated as "the shop now has zero/fewer products".
		// Abort the entire run, change nothing, and surface the error.
		if ( is_wp_error( $products ) ) {
			$this->log( 'Aborting sync — Stripe API error: ' . $products->get_error_message() );
			update_option( SWS_OPTION_LAST_RESULT, array(
				'timestamp' => time(),
				'error'     => $products->get_error_message(),
			) );
			return;
		}

		$previously_published_count = $this->count_previously_synced_published();
		if ( 0 === count( $products ) && $previously_published_count > 0 ) {
			$message = "Stripe returned ZERO active products, but {$previously_published_count} product(s) are currently published from a previous sync. This looks like a misconfigured key/account rather than a real catalog change — aborting without archiving anything.";
			$this->log( $message );
			update_option( SWS_OPTION_LAST_RESULT, array(
				'timestamp' => time(),
				'error'     => $message,
			) );
			return;
		}

		$created = 0;
		$updated = 0;
		$skipped = 0;
		$seen_stripe_ids = array();
		$skipped_items   = array();

		foreach ( $products as $stripe_product ) {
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

		update_option( SWS_OPTION_SKIPPED, $skipped_items );

		$archived = $this->archive_removed_products( $seen_stripe_ids, $previously_published_count );

		$summary = array(
			'timestamp' => time(),
			'fetched'   => count( $products ),
			'created'   => $created,
			'updated'   => $updated,
			'skipped'   => $skipped,
			'archived'  => $archived,
		);
		update_option( SWS_OPTION_LAST_RESULT, $summary );

		$this->log( sprintf(
			'Sync finished. %d fetched, %d created, %d updated, %d skipped, %d archived.',
			count( $products ),
			$created,
			$updated,
			$skipped,
			$archived
		) );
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
	 * the active list (deactivated or deleted on Stripe's side) gets set to
	 * draft AND flagged `_sws_archived_by_sync = yes`, so a LATER run knows
	 * it is safe to auto-republish if the product reappears. ONLY products
	 * that are CURRENTLY 'publish' are touched at all — this query itself
	 * is scoped to post_status=publish, so a product an admin already set
	 * to private/draft/trash is never looked at here, let alone modified.
	 *
	 * A safety cap (MAX_ARCHIVE_FRACTION) refuses to archive more than half
	 * of the previously-published set in one run; if that would be
	 * exceeded, nothing is archived and the run is flagged instead (same
	 * reasoning as the all-zero-products guard in run_locked()).
	 *
	 * @param array $seen_stripe_ids Stripe product IDs seen in THIS run.
	 * @param int   $previously_published_count
	 * @return int Number of products archived.
	 */
	private function archive_removed_products( $seen_stripe_ids, $previously_published_count ) {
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

		if ( $previously_published_count > 0
			&& count( $to_archive ) / $previously_published_count > self::MAX_ARCHIVE_FRACTION
		) {
			$this->log( sprintf(
				'Refusing to archive %d of %d previously-published products in one run (over the %.0f%% safety cap) — leaving them untouched. Check the Stripe account/key if this many products are genuinely gone.',
				count( $to_archive ),
				$previously_published_count,
				self::MAX_ARCHIVE_FRACTION * 100
			) );
			return 0;
		}

		foreach ( $to_archive as $post_id ) {
			$this->archive_single_product( $post_id );
		}

		return count( $to_archive );
	}

	/**
	 * @param int $post_id
	 */
	private function archive_single_product( $post_id ) {
		wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
		update_post_meta( $post_id, '_sws_archived_by_sync', 'yes' );
		$this->log( "Archived WC product #{$post_id}." );
	}

	/**
	 * Create or update the WooCommerce "external" product matching one
	 * Stripe product, via WC_Product_External (not raw wp_insert_post +
	 * meta) so WooCommerce's own price lookup table / sorting / caching
	 * all stay consistent. Matching key: post meta `_sws_stripe_product_id`.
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
				$this->archive_single_product( $existing_id );
				$reason .= ' Existing product archived.';
			} elseif ( ! $is_new ) {
				$reason .= ' Existing product left untouched (already not published).';
			} else {
				$reason .= ' Not created.';
			}

			$this->last_skip_reason = $reason;
			$this->log( "Product {$stripe_id}: {$reason}" );
			return 'skipped';
		}

		$is_recurring = ! empty( $default_price['recurring'] );

		// Always re-instantiate as WC_Product_External, even for an
		// existing post — if an admin manually changed the product type
		// (e.g. to "Simple"), wc_get_product() would return THAT subclass
		// instead, and calling set_button_text() on it is a fatal error
		// (undefined method) that previously took down the rest of the
		// sync batch with it. Constructing WC_Product_External directly
		// and calling save() both self-heals the type back to External
		// (WooCommerce's own data store re-applies the product_type term
		// based on get_type() on save) and makes this call always safe.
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
		// archived it previously (the flag is cleared once we do). A
		// product an admin deliberately set to draft/private/trash
		// themselves (no flag) is left exactly as they set it.
		if ( $is_new ) {
			$product->set_status( 'publish' );
		} elseif ( 'yes' === get_post_meta( $existing_id, '_sws_archived_by_sync', true ) ) {
			$product->set_status( 'publish' );
		}

		// Resolve the payment link BEFORE committing the new price, and
		// only commit the price if the link step actually succeeded — a
		// product must never end up showing a NEW price next to an OLD
		// (possibly now-invalid) payment link, or vice versa.
		$link = $this->resolve_payment_link( $is_new ? 0 : $existing_id, $stripe_id, $default_price, $client );
		if ( false === $link ) {
			$this->last_skip_reason = 'Payment link could not be created/updated on Stripe — price left unchanged to avoid a mismatch between the displayed price and the checkout link.';
			$this->log( "Product {$stripe_id}: payment link step failed, not updating price this run." );
			return 'skipped';
		}

		$price_decimal = $this->format_amount( $default_price['unit_amount'], $default_price['currency'] );
		$product->set_regular_price( $price_decimal );
		$product->set_price( $price_decimal );
		$product->set_product_url( $link['url'] );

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
				update_post_meta( $product_id, '_sws_pending_deactivation_link_id', $link['deactivate'] );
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
	 * Returns a result bundle instead of writing post meta itself — for a
	 * brand-new product there IS no post id yet at the point this needs to
	 * run (the payment link must be resolved before the price is set and
	 * the product saved, so a failed link step never leaves a new price
	 * sitting next to an old/no link). The caller persists everything in
	 * this bundle once the real product id is known, for both the new and
	 * existing cases alike.
	 *
	 * @param int                $existing_product_id 0 for a not-yet-created product.
	 * @param string             $stripe_id
	 * @param array              $default_price
	 * @param SWS_Stripe_Client  $client
	 * @return array|false array('url', 'link_id', 'links_by_price', 'deactivate' => link_id|null), or false if this step failed.
	 */
	private function resolve_payment_link( $existing_product_id, $stripe_id, $default_price, $client ) {
		$price_id          = $default_price['id'];
		$links_by_price     = $existing_product_id ? (array) get_post_meta( $existing_product_id, '_sws_payment_links_by_price', true ) : array();
		$current_price_id  = $existing_product_id ? get_post_meta( $existing_product_id, '_sws_stripe_price_id', true ) : '';
		$price_changed     = $current_price_id !== $price_id;
		$to_deactivate     = null;

		// Retry any deactivation that failed on a previous run before
		// doing anything else — otherwise a transient failure here means
		// the old link just stays active forever (nobody ever looks at it
		// again once the price has already moved on).
		if ( $existing_product_id ) {
			$pending = get_post_meta( $existing_product_id, '_sws_pending_deactivation_link_id', true );
			if ( $pending ) {
				$retry = $client->deactivate_payment_link( $pending );
				if ( ! is_wp_error( $retry ) ) {
					delete_post_meta( $existing_product_id, '_sws_pending_deactivation_link_id' );
				}
			}
		}

		if ( isset( $links_by_price[ $price_id ] ) ) {
			$link_id = $links_by_price[ $price_id ];
			if ( $price_changed ) {
				// We've seen this price before (A -> B -> A) — reactivate
				// its original link instead of creating a new one.
				$result = $client->reactivate_payment_link( $link_id );
				if ( is_wp_error( $result ) ) {
					$this->log( "Failed to reactivate Payment Link {$link_id} for {$stripe_id}: " . $result->get_error_message() );
					return false;
				}
				$url = $result['url'];
			} else {
				// Nothing changed since last run — the URL we already
				// have on file for this price is still correct. Only
				// fall back to an API call (reactivate is a safe no-op
				// if it's already active) if that meta is somehow missing.
				$url = get_post_meta( $existing_product_id, '_sws_payment_link_url', true );
				if ( ! $url ) {
					$result = $client->reactivate_payment_link( $link_id );
					if ( is_wp_error( $result ) ) {
						$this->log( "Failed to refresh Payment Link {$link_id} for {$stripe_id}: " . $result->get_error_message() );
						return false;
					}
					$url = $result['url'];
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
	 * WP_DEBUG_LOG is enabled, prefixed so it's easy to grep.
	 *
	 * @param string $message
	 */
	private function log( $message ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[Stripe WooCommerce Sync] ' . $message );
		}
	}
}
