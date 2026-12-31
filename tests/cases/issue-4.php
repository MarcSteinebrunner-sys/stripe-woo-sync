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
 * that) into `array( 0 => '' )` -- an integer key 0 with an empty
 * string value -- not an empty array, which then got written back out
 * as-is once any real price was added alongside it (visible as a
 * stray `"0":""` entry once persisted/JSON'd).
 *
 * Fixed by get_links_by_price_meta():
 * - Migrates the legacy pair into `_sws_payment_links_by_price`
 *   whenever it's present, REGARDLESS of how many real entries are
 *   already on record (the first version of this fix only migrated
 *   while that meta was still completely empty -- but every version
 *   since v0.2.0 writes it on the very first sync, so in practice it
 *   almost never was). Never overwrites an existing entry for that
 *   same price.
 * - If the migrated legacy link isn't the product's CURRENT one (the
 *   price already moved on), queues it via #39's pending-deactivation
 *   list -- the normal price-change code path never saw it either, so
 *   without this it would still just stay active forever.
 * - Returns a genuinely empty array when nothing is on record at all,
 *   and drops the stray `0 => ''` entry regardless.
 * - A `$persist` parameter (false during a dry run) makes the migrated/
 *   cleaned values available for the PREVIEW without writing, deleting
 *   or queueing anything -- a dry run must change nothing on `main`.
 *
 * SAFETY: scenarios 1-3 use the same direct private-method-call style
 * as issue-2.php/issue-5.php (one product's own meta); the dry-run
 * scenario goes through SWS_Sync::run() since dry-run behavior is
 * decided at that level, not inside a single private method call.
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

echo "\n=== review: product already synced AFTER the update -- legacy pair ignored because links_by_price wasn't empty ===\n";
// Exact repro from the review: product only had the legacy pair, the
// price changed in Stripe, and it got synced by code that already
// stores the new format (so links_by_price is never empty after
// that) -- WITHOUT this PR's fix. Simulates "sync with the previous
// code, which also leaves the stray 0=>'' entry behind".
$stub = new SWS_Stripe_Client_Stub();
$p4 = sws_test_product( 'legacy4_d', 'price_leg4d_a1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4, $stub ) );
$wc_id4  = sws_test_call_private( $sync, 'find_existing_product_id', array( $p4['id'] ) );
$link_a1 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id4 ) );

// Back-date it to "only the legacy pair was ever written" (pl_a1 / a1).
delete_post_meta( $wc_id4, '_sws_payment_links_by_price' );
update_post_meta( $wc_id4, '_sws_payment_link_id', $link_a1 );
update_post_meta( $wc_id4, '_sws_payment_link_price_id', $p4['default_price']['id'] );

// Simulate "synced once more by a version that already uses the new
// format, but never saw the legacy pair" -- price changes to a2, and
// links_by_price ends up with the stray 0=>'' entry PLUS the new
// price, exactly as the review describes, with the legacy pair
// UNTOUCHED (a buggy older build of this exact fix would do this).
$p4_a2 = sws_test_product( 'legacy4_d', 'price_leg4d_a2', 2000, 'eur' );
$link_a2 = 'plink_legacy4d_a2';
update_post_meta( $wc_id4, '_sws_payment_links_by_price', array( 0 => '', $p4_a2['default_price']['id'] => $link_a2 ) );
update_post_meta( $wc_id4, '_sws_stripe_price_id', $p4_a2['default_price']['id'] );
update_post_meta( $wc_id4, '_sws_payment_link_url', 'https://buy.stripe.com/' . $link_a2 );
// Legacy pair is still there -- never migrated, exactly the bug.
sws_test_assert_equals( 'review setup: legacy pair still present before this run', get_post_meta( $wc_id4, '_sws_payment_link_id', true ), $link_a1 );

// A plain sync run now, at the SAME (a2) price, must still migrate
// the legacy pair (because it's present at all, not because
// links_by_price happened to be empty), drop the stray 0=>'' entry,
// recognize pl_a1 is NOT the current link (a2 is), and queue it for
// deactivation -- then actually deactivate it via the normal pending-
// retry pass in resolve_payment_link(), all in this one run.
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4_a2, $stub ) );
sws_test_assert_equals( 'the legacy link pl_a1 was deactivated even though links_by_price was non-empty', in_array( $link_a1, $stub->deactivated, true ), true );
$links4 = get_post_meta( $wc_id4, '_sws_payment_links_by_price', true );
sws_test_assert_equals( 'the stray 0=>\'\' entry is gone', array_key_exists( 0, $links4 ), false );
sws_test_assert_equals( 'the legacy price/link is still on record (migrated, not dropped)', $links4[ $p4['default_price']['id'] ] ?? null, $link_a1 );
sws_test_assert_equals( 'the a2 entry was not overwritten by the migration', $links4[ $p4_a2['default_price']['id'] ] ?? null, $link_a2 );
sws_test_assert_equals( 'the legacy _sws_payment_link_id meta is gone', get_post_meta( $wc_id4, '_sws_payment_link_id', true ), '' );
sws_test_assert_equals( 'the legacy _sws_payment_link_price_id meta is gone too', get_post_meta( $wc_id4, '_sws_payment_link_price_id', true ), '' );
sws_test_assert_equals( 'no duplicate link was created for the unchanged a2 price', count( array_filter( $stub->created_links, function ( $l ) use ( $p4_a2 ) { return $l['price_id'] === $p4_a2['default_price']['id']; } ) ), 0 );

echo "\n=== review: a dry run must not write, delete or queue anything ===\n";
$previous_key3 = sws_test_set_fake_api_key();
$stub = new SWS_Stripe_Client_Stub();
$p5 = sws_test_product( 'legacy4_e', 'price_leg4e_a1', 1000, 'eur' );
$inject5 = function () use ( $stub ) {
	return $stub;
};
add_filter( 'sws_stripe_client', $inject5 );
$stub->products = array( $p5 );
$sync5 = new SWS_Sync();
$sync5->run( 'test', false ); // real sync, creates it
remove_filter( 'sws_stripe_client', $inject5 );
$wc_id5  = sws_test_call_private( $sync, 'find_existing_product_id', array( $p5['id'] ) );
$link_e1 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id5 ) );
delete_post_meta( $wc_id5, '_sws_payment_links_by_price' );
update_post_meta( $wc_id5, '_sws_payment_link_id', $link_e1 );
update_post_meta( $wc_id5, '_sws_payment_link_price_id', $p5['default_price']['id'] );

// Snapshot everything that must stay untouched by a dry run.
$meta_before = array(
	'_sws_payment_links_by_price' => get_post_meta( $wc_id5, '_sws_payment_links_by_price', true ),
	'_sws_payment_link_id'        => get_post_meta( $wc_id5, '_sws_payment_link_id', true ),
	'_sws_payment_link_price_id'  => get_post_meta( $wc_id5, '_sws_payment_link_price_id', true ),
	'_sws_pending_deactivation_link_id' => get_post_meta( $wc_id5, '_sws_pending_deactivation_link_id', true ),
);
$deactivated_before = count( $stub->deactivated );
$created_before     = count( $stub->created_links );

$p5_a2 = sws_test_product( 'legacy4_e', 'price_leg4e_a2', 2000, 'eur' );
$stub->products = array( $p5_a2 );
add_filter( 'sws_stripe_client', $inject5 );
$dry_result = $sync5->run( 'dry_run', true ); // DRY RUN -- price change + legacy pair present
remove_filter( 'sws_stripe_client', $inject5 );

sws_test_assert_equals( 'dry run: no error', empty( $dry_result['error'] ), true );
sws_test_assert_equals( 'dry run: _sws_payment_links_by_price unchanged', get_post_meta( $wc_id5, '_sws_payment_links_by_price', true ), $meta_before['_sws_payment_links_by_price'] );
sws_test_assert_equals( 'dry run: legacy _sws_payment_link_id NOT deleted', get_post_meta( $wc_id5, '_sws_payment_link_id', true ), $meta_before['_sws_payment_link_id'] );
sws_test_assert_equals( 'dry run: legacy _sws_payment_link_price_id NOT deleted', get_post_meta( $wc_id5, '_sws_payment_link_price_id', true ), $meta_before['_sws_payment_link_price_id'] );
sws_test_assert_equals( 'dry run: nothing queued for pending deactivation', get_post_meta( $wc_id5, '_sws_pending_deactivation_link_id', true ), $meta_before['_sws_pending_deactivation_link_id'] );
sws_test_assert_equals( 'dry run: no real deactivation call was made', count( $stub->deactivated ), $deactivated_before );
sws_test_assert_equals( 'dry run: no real link was created either', count( $stub->created_links ), $created_before );
sws_test_restore_api_key( $previous_key3 );

echo "\n=== review follow-up: the SAME price already has a DIFFERENT link on record ===\n";
// Exact repro from the latest review: product with only the legacy
// pair (pl_old / a1), link active, idempotency key expired. Synced
// with a build that doesn't know about migration yet at the SAME
// price -- it never sees pl_old, so it creates a brand-new pl_new for
// a1 instead of reusing it. Result on disk: links_by_price has an
// entry for a1 already (pl_new), while the legacy pair STILL points
// at a DIFFERENT link (pl_old) for that very same price.
$previous_key4 = sws_test_set_fake_api_key();
$stub = new SWS_Stripe_Client_Stub();
$p6 = sws_test_product( 'legacy4_f', 'price_leg4f_a1', 1000, 'eur' );
$inject6 = function () use ( $stub ) {
	return $stub;
};
add_filter( 'sws_stripe_client', $inject6 );
$stub->products = array( $p6 );
$sync6 = new SWS_Sync();
$sync6->run( 'test', false ); // real sync, creates it with pl_old
remove_filter( 'sws_stripe_client', $inject6 );
$wc_id6  = sws_test_call_private( $sync, 'find_existing_product_id', array( $p6['id'] ) );
$link_old = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id6 ) );

// Simulate the "synced again with a pre-migration build, same price"
// state: legacy pair kept pointing at pl_old, but links_by_price now
// has a DIFFERENT, newer link (pl_new) for the exact same price.
$link_new = 'plink_legacy4f_new';
update_post_meta( $wc_id6, '_sws_payment_links_by_price', array( $p6['default_price']['id'] => $link_new ) );
update_post_meta( $wc_id6, '_sws_payment_link_id', $link_old );
update_post_meta( $wc_id6, '_sws_payment_link_price_id', $p6['default_price']['id'] );

// A plain sync run at the SAME (unchanged) price must now (a) keep
// using pl_new (it's the one on record for that price -- never
// overwritten), (b) queue pl_old for deactivation since it's a
// DIFFERENT, now-orphaned link for the very same price, and (c)
// still delete the legacy pair once that's handled.
add_filter( 'sws_stripe_client', $inject6 );
$sync6->run( 'test', false );
remove_filter( 'sws_stripe_client', $inject6 );
sws_test_assert_equals( 'pl_old (the conflicting legacy link) was deactivated', in_array( $link_old, $stub->deactivated, true ), true );
$links6 = get_post_meta( $wc_id6, '_sws_payment_links_by_price', true );
sws_test_assert_equals( 'pl_new (the already-recorded link) was NOT overwritten by the legacy pair', $links6[ $p6['default_price']['id'] ] ?? null, $link_new );
sws_test_assert_equals( 'the legacy _sws_payment_link_id meta is gone', get_post_meta( $wc_id6, '_sws_payment_link_id', true ), '' );
sws_test_assert_equals( 'the legacy _sws_payment_link_price_id meta is gone too', get_post_meta( $wc_id6, '_sws_payment_link_price_id', true ), '' );
sws_test_assert_equals( 'no duplicate/third link was created for the unchanged price', count( array_filter( $stub->created_links, function ( $l ) use ( $p6 ) { return $l['price_id'] === $p6['default_price']['id']; } ) ), 1 );

echo "\n=== review follow-up: both IDs the same -- nothing queued, nothing to do ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p7 = sws_test_product( 'legacy4_g', 'price_leg4g_a1', 1000, 'eur' );
$inject7 = function () use ( $stub ) {
	return $stub;
};
add_filter( 'sws_stripe_client', $inject7 );
$stub->products = array( $p7 );
$sync7 = new SWS_Sync();
$sync7->run( 'test', false );
remove_filter( 'sws_stripe_client', $inject7 );
$wc_id7  = sws_test_call_private( $sync, 'find_existing_product_id', array( $p7['id'] ) );
$link_g1 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id7 ) );
// Legacy pair happens to point at the EXACT SAME link already on
// record for that price -- a no-op case, nothing should be queued.
update_post_meta( $wc_id7, '_sws_payment_link_id', $link_g1 );
update_post_meta( $wc_id7, '_sws_payment_link_price_id', $p7['default_price']['id'] );
add_filter( 'sws_stripe_client', $inject7 );
$sync7->run( 'test', false );
remove_filter( 'sws_stripe_client', $inject7 );
sws_test_assert_equals( 'nothing was deactivated -- both IDs were already identical', count( $stub->deactivated ), 0 );
sws_test_assert_equals( 'the legacy pair is still cleaned up', get_post_meta( $wc_id7, '_sws_payment_link_id', true ), '' );
sws_test_restore_api_key( $previous_key4 );
