<?php
/**
 * Issue #4: resolve_payment_link() only ever read
 * `_sws_payment_links_by_price` -- a product synced by an EARLIER
 * plugin version, which only ever wrote the older single
 * `_sws_payment_link_id` / `_sws_payment_link_price_id` pair, was
 * treated as if it had no Payment Link history at all.
 *
 * Effect before this fix:
 * - A price change left the OLD link active forever (never tracked,
 *   so never deactivated).
 * - An unchanged price, with Stripe's ~24h idempotency-key cache
 *   window already expired, created a brand-new, DUPLICATE link
 *   instead of reusing/reactivating the one already on record.
 *
 * Related bug, same area: `(array) get_post_meta( $id, $key, true )`
 * turns a genuinely MISSING meta value (get_post_meta() returns '' for
 * that) into `array('')` -- a one-element array containing an empty
 * string -- not an empty array, which then got written back out as-is.
 *
 * Fixed by get_links_by_price_meta(): migrates the legacy pair into
 * `_sws_payment_links_by_price` exactly once (then deletes the legacy
 * meta), and returns a genuinely empty array when nothing is on record
 * at all, instead of (array) casting '' into array('').
 *
 * SAFETY: uses the same direct private-method-call style as
 * issue-2.php/issue-5.php (not SWS_Sync::run()) -- these scenarios are
 * entirely about one product's own meta.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sync = new SWS_Sync();

echo "=== migration: unchanged price, legacy meta -> reused, no duplicate link ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p = sws_test_product( 'legacy4_a', 'price_leg4a', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $p['id'] ) );
$link_id = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id ) );
sws_test_assert_equals( 'sanity: one link created so far', count( $stub->created_links ), 1 );

// Simulate a product that was last synced by an EARLIER plugin version:
// wipe the current-format meta, write only the legacy pair.
delete_post_meta( $wc_id, '_sws_payment_links_by_price' );
update_post_meta( $wc_id, '_sws_payment_link_id', $link_id );
update_post_meta( $wc_id, '_sws_payment_link_price_id', $p['default_price']['id'] );

// A regular sync run at the SAME price -- must reuse/migrate the
// legacy link, NOT create a duplicate (the bug: with an expired
// idempotency key and no migration, this used to call
// create_payment_link() again because links_by_price looked empty).
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
sws_test_assert_equals( 'no duplicate link was created', count( $stub->created_links ), 1 );
sws_test_assert_equals( 'the product still points at the SAME link after migration', sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id ) ), $link_id );
$migrated = get_post_meta( $wc_id, '_sws_payment_links_by_price', true );
sws_test_assert_equals( 'legacy pair was migrated into _sws_payment_links_by_price', $migrated[ $p['default_price']['id'] ] ?? null, $link_id );
sws_test_assert_equals( 'the legacy _sws_payment_link_id meta is gone (migrated exactly once)', get_post_meta( $wc_id, '_sws_payment_link_id', true ), '' );
sws_test_assert_equals( 'the legacy _sws_payment_link_price_id meta is gone too', get_post_meta( $wc_id, '_sws_payment_link_price_id', true ), '' );

echo "\n=== migration: price CHANGES after a legacy-only product -- the old link is deactivated, not left active forever ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p2 = sws_test_product( 'legacy4_b', 'price_leg4b1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) );
$wc_id2 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p2['id'] ) );
$link_old = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id2 ) );

// Same simulation: this product's only history is the legacy pair.
delete_post_meta( $wc_id2, '_sws_payment_links_by_price' );
update_post_meta( $wc_id2, '_sws_payment_link_id', $link_old );
update_post_meta( $wc_id2, '_sws_payment_link_price_id', $p2['default_price']['id'] );

// Price actually changes now -- the OLD (legacy-tracked) link must be
// recognized and deactivated; before the fix, resolve_payment_link()
// never saw it at all (links_by_price looked completely empty), so it
// stayed active forever, untracked.
$p2_new_price = sws_test_product( 'legacy4_b', 'price_leg4b2', 2000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2_new_price, $stub ) );
sws_test_assert_equals( 'the OLD (legacy) link was deactivated on the price change', in_array( $link_old, $stub->deactivated, true ), true );
$new_link = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id2 ) );
sws_test_assert_equals( 'a new link now tracks the new price', $new_link !== $link_old, true );
$migrated2 = get_post_meta( $wc_id2, '_sws_payment_links_by_price', true );
sws_test_assert_equals( 'the old price is still on record too (migrated, not dropped)', $migrated2[ $p2['default_price']['id'] ] ?? null, $link_old );

echo "\n=== reverting to the legacy price afterward reactivates it, not a fresh create ===\n";
$stub->fail_deactivate_once_for = array(); // irrelevant here, just being explicit
$links_before = count( $stub->created_links );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) ); // back to price_leg4b1
sws_test_assert_equals( 'reverting to the legacy price did NOT create a new link', count( $stub->created_links ), $links_before );
sws_test_assert_equals( 'the legacy link was reactivated instead', in_array( $link_old, $stub->reactivated, true ), true );

echo "\n=== a brand-new product (no meta at all yet) is unaffected -- missing meta is an empty array, not array('') ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p3 = sws_test_product( 'legacy4_c', 'price_leg4c', 1000, 'eur' );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
sws_test_assert_equals( 'brand-new product creates cleanly (no warnings/fatal from a garbage array(\'\'))', $result, 'created' );
$wc_id3 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p3['id'] ) );
$links3 = get_post_meta( $wc_id3, '_sws_payment_links_by_price', true );
sws_test_assert_equals( 'exactly one entry, no stray empty-string key', count( $links3 ), 1 );
sws_test_assert_equals( 'no bogus empty-string key present', isset( $links3[''] ), false );
