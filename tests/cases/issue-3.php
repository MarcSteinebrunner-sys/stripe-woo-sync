<?php
/**
 * Issue #3: products trashed or set to private after a sync archive
 * were republished. Fixed by: only republish from the exact 'draft'
 * state the sync itself left a product in, AND clear
 * _sws_archived_by_sync the moment an admin moves it OUT of that draft
 * state for any other reason (private/trash/pending) — so a later,
 * unrelated manual draft is never mistaken for "the sync archived
 * this".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sync = new SWS_Sync();

echo "=== manually-private product is never touched, even if its price disappears ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p = sws_test_product( 'private_guard', 'price_pg_v1', 1500, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $p['id'] ) );
wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'private' ) );
$p_no_price = array( 'id' => $p['id'], 'name' => 'x', 'description' => '' ); // price pulled on Stripe
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p_no_price, $stub ) );
sws_test_assert_equals( 'skipped, not archived', $result, 'skipped' );
sws_test_assert_equals( 'status untouched', get_post_status( $wc_id ), 'private' );
sws_test_assert_equals( 'archived_by_sync flag NOT set', get_post_meta( $wc_id, '_sws_archived_by_sync', true ), '' );

echo "\n=== trashed/private after a sync-archive is never auto-republished ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p = sws_test_product( 'republish_guard', 'price_rg1', 1200, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $p['id'] ) );

// Simulate: the sync archived it (price disappeared), flagging it.
$no_price = array( 'id' => $p['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price, $stub ) );
sws_test_assert_equals( 'archived by sync -> draft', get_post_status( $wc_id ), 'draft' );
sws_test_assert_equals( 'archived_by_sync flag set', get_post_meta( $wc_id, '_sws_archived_by_sync', true ), 'yes' );

// Admin then trashes it themselves (not the sync).
wp_trash_post( $wc_id );
sws_test_assert_equals( 'admin trashed it', get_post_status( $wc_id ), 'trash' );

// Product reappears with a valid price on Stripe -> sync runs again.
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
sws_test_assert_equals( 'trashed product is NOT auto-republished', get_post_status( $wc_id ), 'trash' );

// Same check for "private" instead of trash.
wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'draft' ) ); // untrash first
update_post_meta( $wc_id, '_sws_archived_by_sync', 'yes' );
wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'private' ) );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
sws_test_assert_equals( 'private product is NOT auto-republished', get_post_status( $wc_id ), 'private' );

// But a product the sync itself left in 'draft' IS republished as before.
wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'draft' ) );
update_post_meta( $wc_id, '_sws_archived_by_sync', 'yes' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
sws_test_assert_equals( 'sync-archived draft product IS republished', get_post_status( $wc_id ), 'publish' );

echo "\n=== review follow-up: the flag must not outlive the admin's later decision ===\n";
// Per review: once an admin themselves moves the product OUT of the
// 'draft' the sync left it in, _sws_archived_by_sync must be cleared —
// otherwise a LATER manual 'draft' (for an unrelated reason) gets
// mistaken for "still sitting where the sync archived it" and the next
// sync republishes it against the admin's actual decision.

// Sequence 1: sync-archived -> admin sets PRIVATE -> product reappears on
// Stripe, sync runs (stays private, correct) -> admin sets it back to
// DRAFT themselves -> next sync must NOT republish (the flag should have
// been cleared the moment it left 'draft' for 'private').
$p2 = sws_test_product( 'republish_guard_private', 'price_rgp1', 1300, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) );
$wc_id2 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p2['id'] ) );
$no_price2 = array( 'id' => $p2['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price2, $stub ) );
wp_update_post( array( 'ID' => $wc_id2, 'post_status' => 'private' ) );
sws_test_assert_equals( 'seq1: flag cleared on draft -> private', get_post_meta( $wc_id2, '_sws_archived_by_sync', true ), '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) ); // reappears on Stripe
sws_test_assert_equals( 'seq1: stays private through a sync while private', get_post_status( $wc_id2 ), 'private' );
wp_update_post( array( 'ID' => $wc_id2, 'post_status' => 'draft' ) ); // admin's OWN later decision
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) );
sws_test_assert_equals( 'seq1: admin\'s later manual draft is NOT republished', get_post_status( $wc_id2 ), 'draft' );

// Sequence 2: sync-archived -> admin TRASHES it -> product reappears,
// sync runs (stays trashed) -> admin RESTORES it from trash (-> draft,
// WordPress's untrash default) -> next sync must NOT republish.
$p3 = sws_test_product( 'republish_guard_trash', 'price_rgt1', 1400, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
$wc_id3 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p3['id'] ) );
$no_price3 = array( 'id' => $p3['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price3, $stub ) );
wp_trash_post( $wc_id3 );
sws_test_assert_equals( 'seq2: flag cleared on draft -> trash', get_post_meta( $wc_id3, '_sws_archived_by_sync', true ), '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
sws_test_assert_equals( 'seq2: stays trashed through a sync while trashed', get_post_status( $wc_id3 ), 'trash' );
wp_untrash_post( $wc_id3 ); // admin's OWN restore
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
sws_test_assert_equals( 'seq2: admin\'s own restore-from-trash is NOT republished', get_post_status( $wc_id3 ), 'draft' );

// Sequence 3: sync-archived -> admin sets PENDING -> product reappears,
// sync runs -> admin sets DRAFT themselves -> next sync must NOT republish.
$p4 = sws_test_product( 'republish_guard_pending', 'price_rgpe1', 1500, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4, $stub ) );
$wc_id4 = sws_test_call_private( $sync, 'find_existing_product_id', array( $p4['id'] ) );
$no_price4 = array( 'id' => $p4['id'], 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price4, $stub ) );
wp_update_post( array( 'ID' => $wc_id4, 'post_status' => 'pending' ) );
sws_test_assert_equals( 'seq3: flag cleared on draft -> pending', get_post_meta( $wc_id4, '_sws_archived_by_sync', true ), '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4, $stub ) );
wp_update_post( array( 'ID' => $wc_id4, 'post_status' => 'draft' ) ); // admin's OWN later decision
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4, $stub ) );
sws_test_assert_equals( 'seq3: admin\'s later manual draft (via pending) is NOT republished', get_post_status( $wc_id4 ), 'draft' );
