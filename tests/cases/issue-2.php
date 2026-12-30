<?php
/**
 * Issue #2: Payment Links stayed active when a product was archived —
 * archive_single_product() only set the post to draft, never touched
 * Stripe, so anyone with the URL could still "buy" an archived product.
 *
 * Fixed by:
 * - archive_single_product() now deactivates the product's current
 *   Payment Link too.
 * - A failed deactivation is flagged and retried on the NEXT sync run
 *   (retry_pending_link_deactivations(), called once per run before the
 *   main upsert loop — covers products that stay archived indefinitely
 *   and never go through upsert_woocommerce_product() again).
 * - Republishing at the SAME price reactivates that price's link before
 *   the product goes live (previously it blindly reused the cached URL,
 *   which pointed at a now-inactive link).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sync = new SWS_Sync();

echo "=== archiving deactivates the current Payment Link ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p = sws_test_product( 'deactivate_a', 'price_da1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $p['id'] ) );
$link_id = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id ) );
sws_test_assert_equals( 'product has a payment link on record', empty( $link_id ), false );

$no_price = array( 'id' => $p['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price, $stub ) );
sws_test_assert_equals( 'archived -> draft', get_post_status( $wc_id ), 'draft' );
sws_test_assert_equals( 'the link was deactivated on Stripe', in_array( $link_id, $stub->deactivated, true ), true );
sws_test_assert_equals( 'no pending-deactivation retry needed (it succeeded)', get_post_meta( $wc_id, '_sws_pending_deactivation_link_id', true ), '' );

echo "\n=== a failed deactivation is retried on the NEXT run ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p2 = sws_test_product( 'deactivate_b', 'price_db1', 1200, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) );
$wc_id2 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p2['id'] ) );
$link_id2 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id2 ) );

$stub->fail_deactivate_once_for[] = $link_id2; // simulate Stripe rejecting the FIRST attempt
$no_price2 = array( 'id' => $p2['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price2, $stub ) );
sws_test_assert_equals( 'archived even though deactivation failed (WooCommerce side is not blocked by it)', get_post_status( $wc_id2 ), 'draft' );
sws_test_assert_equals( 'first attempt did NOT record a success', in_array( $link_id2, $stub->deactivated, true ), false );
sws_test_assert_equals( 'failure is flagged for retry', get_post_meta( $wc_id2, '_sws_pending_deactivation_link_id', true ), array( $link_id2 ) );

// A product that stays archived forever never goes through
// upsert_woocommerce_product() again -- retry_pending_link_deactivations()
// is what gives it another chance, exactly as the real run_locked() calls
// it once per run before the main loop.
sws_test_call_private( $sync, 'retry_pending_link_deactivations', array( $stub ) );
sws_test_assert_equals( 'retry succeeds this time', in_array( $link_id2, $stub->deactivated, true ), true );
sws_test_assert_equals( 'pending-deactivation flag is cleared after the successful retry', get_post_meta( $wc_id2, '_sws_pending_deactivation_link_id', true ), '' );

echo "\n=== republishing at the SAME price reactivates the link, not a blind reuse ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p3 = sws_test_product( 'deactivate_c', 'price_dc1', 1300, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
$wc_id3 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p3['id'] ) );
$link_id3 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id3 ) );

$no_price3 = array( 'id' => $p3['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price3, $stub ) );
sws_test_assert_equals( 'archived, link deactivated', in_array( $link_id3, $stub->deactivated, true ), true );
sws_test_assert_equals( 'deactivated-by-sync flag set', get_post_meta( $wc_id3, '_sws_payment_link_deactivated_by_sync', true ), 'yes' );

// Product reappears on Stripe at the EXACT SAME price (no price change
// at all) -> must reactivate link_id3, not silently reuse the cached
// (now inactive) URL.
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
sws_test_assert_equals( 'republished', get_post_status( $wc_id3 ), 'publish' );
sws_test_assert_equals( 'the SAME price did not create a brand-new link', count( $stub->created_links ), 1 );
sws_test_assert_equals( 'the original link was explicitly reactivated before going live', in_array( $link_id3, $stub->reactivated, true ), true );
sws_test_assert_equals( 'deactivated-by-sync flag is cleared once reactivated', get_post_meta( $wc_id3, '_sws_payment_link_deactivated_by_sync', true ), '' );

echo "\n=== review follow-up 1: a published product's CURRENT link is never later killed by a stale pending-retry ===\n";
// Sequence from the review: archive (deactivate fails, pending queued)
// -> product returns while deactivation STILL fails (republished anyway,
// link reactivated) -> a LATER run's pending retry must not then
// deactivate that now-current, now-published product's link.
//
// Uses direct private-method calls (same style as the rest of this
// file), not SWS_Sync::run() -- run() would also process every OTHER
// already-published product on the install through the real upsert
// path, which is unnecessary risk for a scenario that's entirely about
// ONE product's own meta.
$stub = new SWS_Stripe_Client_Stub();
$p4 = sws_test_product( 'deactivate_d', 'price_dd1', 1400, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4, $stub ) );
$wc_id4 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p4['id'] ) );
$link_id4 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id4 ) );

// Step 1: product disappears from Stripe -> archived, deactivation fails.
$stub->fail_deactivate_once_for[] = $link_id4;
$no_price4 = array( 'id' => $p4['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price4, $stub ) );
sws_test_assert_equals( 'step1: archived', get_post_status( $wc_id4 ), 'draft' );
sws_test_assert_equals( 'step1: deactivation pending (failed)', get_post_meta( $wc_id4, '_sws_pending_deactivation_link_id', true ), array( $link_id4 ) );

// Step 2: product returns on Stripe at the SAME price -> gets
// republished, link reactivated -- even though the Step-1 deactivation
// is STILL pending/unresolved.
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4, $stub ) );
sws_test_assert_equals( 'step2: republished', get_post_status( $wc_id4 ), 'publish' );
sws_test_assert_equals( 'step2: link reactivated', in_array( $link_id4, $stub->reactivated, true ), true );
sws_test_assert_equals( 'step2: the stale pending-deactivation entry for THIS now-current link is cleared', get_post_meta( $wc_id4, '_sws_pending_deactivation_link_id', true ), '' );

// Step 3: a later run's pending-retry pass must NOT deactivate this
// published product's current link (there is nothing pending left for
// it, but assert this explicitly to guard the exact regression).
sws_test_call_private( $sync, 'retry_pending_link_deactivations', array( $stub ) );
sws_test_assert_equals( 'step3: published product still published', get_post_status( $wc_id4 ), 'publish' );
sws_test_assert_equals( 'step3: its current link was NOT deactivated by the retry pass', in_array( $link_id4, $stub->deactivated, true ), false );

echo "\n=== review follow-up 2: a failed deactivation on a TRASHED product is still retried ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p5 = sws_test_product( 'deactivate_e', 'price_de1', 1500, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p5, $stub ) );
$wc_id5 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p5['id'] ) );
$link_id5 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id5 ) );
$stub->fail_deactivate_once_for[] = $link_id5;
$no_price5 = array( 'id' => $p5['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price5, $stub ) );
sws_test_assert_equals( 'archived, deactivation pending (failed)', get_post_meta( $wc_id5, '_sws_pending_deactivation_link_id', true ), array( $link_id5 ) );
wp_trash_post( $wc_id5 ); // admin trashes the already-archived product
sws_test_assert_equals( 'now in the trash', get_post_status( $wc_id5 ), 'trash' );
sws_test_call_private( $sync, 'retry_pending_link_deactivations', array( $stub ) );
sws_test_assert_equals( 'the trashed product\'s link is STILL retried and deactivated', in_array( $link_id5, $stub->deactivated, true ), true );
sws_test_assert_equals( 'pending flag cleared even though the product is trashed', get_post_meta( $wc_id5, '_sws_pending_deactivation_link_id', true ), '' );

echo "\n=== review follow-up 3: a hidden (private) product's link is NOT reactivated ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p6 = sws_test_product( 'deactivate_f', 'price_df1', 1600, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p6, $stub ) );
$wc_id6 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p6['id'] ) );
$link_id6 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id6 ) );
$no_price6 = array( 'id' => $p6['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price6, $stub ) ); // archive -> deactivate link
sws_test_assert_equals( 'link deactivated on archive', in_array( $link_id6, $stub->deactivated, true ), true );
wp_update_post( array( 'ID' => $wc_id6, 'post_status' => 'private' ) ); // admin hides it (not publishes)
$reactivated_before = count( $stub->reactivated );
// Product reappears on Stripe at the SAME price -> upsert runs, but the
// product is NOT (about to be) published -> must NOT reactivate the link.
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p6, $stub ) );
sws_test_assert_equals( 'private product stays private (not republished)', get_post_status( $wc_id6 ), 'private' );
sws_test_assert_equals( 'the link was NOT reactivated for a hidden product', count( $stub->reactivated ), $reactivated_before );
// An admin later publishing it manually -> the NEXT sync must activate it.
wp_update_post( array( 'ID' => $wc_id6, 'post_status' => 'draft' ) );
update_post_meta( $wc_id6, '_sws_archived_by_sync', 'yes' ); // simulate: the sync itself archived it (draft) at this point
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p6, $stub ) );
sws_test_assert_equals( 'once it is a sync-archived draft again, the next sync republishes AND reactivates', get_post_status( $wc_id6 ), 'publish' );
sws_test_assert_equals( 'link finally reactivated once the product is actually going live', in_array( $link_id6, $stub->reactivated, true ), true );

echo "\n=== review follow-up 4: hidden product, price reverts while hidden (A -> B -> private -> A) ===\n";
// Exact repro from the review: price A -> B, then hide the product ->
// price back to A while still hidden -> publish -> must show price A
// with an ACTIVE link for A, never B's now-inactive one.
$stub = new SWS_Stripe_Client_Stub();
$pA = sws_test_product( 'deactivate_g', 'price_dg_a', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pA, $stub ) );
$wc_idG = sws_test_call_private( $sync, 'find_existing_product_id', array( $pA['id'] ) );
$link_idA = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_idG ) );

$pB = sws_test_product( 'deactivate_g', 'price_dg_b', 2000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pB, $stub ) ); // A -> B while published
$link_idB = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_idG ) );
sws_test_assert_equals( 'A and B are different links', $link_idA !== $link_idB, true );

wp_update_post( array( 'ID' => $wc_idG, 'post_status' => 'private' ) ); // admin hides it
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pA, $stub ) ); // B -> A while HIDDEN
sws_test_assert_equals( 'still private (not republished)', get_post_status( $wc_idG ), 'private' );
sws_test_assert_equals( 'flagged that price A\'s link still needs activating once published', get_post_meta( $wc_idG, '_sws_payment_link_deactivated_by_sync', true ), 'yes' );

wp_update_post( array( 'ID' => $wc_idG, 'post_status' => 'draft' ) );
update_post_meta( $wc_idG, '_sws_archived_by_sync', 'yes' ); // simulate: sync itself put it in draft
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pA, $stub ) ); // admin publishes -> sync runs
sws_test_assert_equals( 'republished showing price A', get_post_status( $wc_idG ), 'publish' );
sws_test_assert_equals( 'price A\'s own link (not B\'s) was reactivated', in_array( $link_idA, $stub->reactivated, true ), true );
sws_test_assert_equals( 'exactly one link ever created for A (the republish didn\'t create a second)', count( array_filter( $stub->created_links, function ( $l ) use ( $pA ) { return $l['price_id'] === $pA['default_price']['id']; } ) ), 1 );

echo "\n=== review follow-up 5: same sequence, but via the TRASH instead of private ===\n";
$stub = new SWS_Stripe_Client_Stub();
$pA2 = sws_test_product( 'deactivate_h', 'price_dh_a', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pA2, $stub ) );
$wc_idH = sws_test_call_private( $sync, 'find_existing_product_id', array( $pA2['id'] ) );
$link_idA2 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_idH ) );

$pB2 = sws_test_product( 'deactivate_h', 'price_dh_b', 2000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pB2, $stub ) ); // A -> B

wp_trash_post( $wc_idH ); // admin trashes it
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pA2, $stub ) ); // B -> A while TRASHED
sws_test_assert_equals( 'still trashed (not republished)', get_post_status( $wc_idH ), 'trash' );
sws_test_assert_equals( 'flagged that price A\'s link still needs activating once published', get_post_meta( $wc_idH, '_sws_payment_link_deactivated_by_sync', true ), 'yes' );

wp_update_post( array( 'ID' => $wc_idH, 'post_status' => 'draft' ) ); // admin restores it
update_post_meta( $wc_idH, '_sws_archived_by_sync', 'yes' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pA2, $stub ) );
sws_test_assert_equals( 'republished showing price A', get_post_status( $wc_idH ), 'publish' );
sws_test_assert_equals( 'price A\'s own link was reactivated', in_array( $link_idA2, $stub->reactivated, true ), true );
