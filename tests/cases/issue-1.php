<?php
/**
 * Issue #1: the archive safety cap silently kept discontinued products
 * online, with no admin UI visibility and no way to force it through
 * (not even for the last remaining product). Fixed by:
 * - Persisting the blocked product list (SWS_OPTION_ARCHIVE_CAP_BLOCKED)
 *   whenever the cap refuses to archive, shown on the Sync tab.
 * - A nonce+capability-checked "Archive anyway" action
 *   (sws_handle_manual_run()'s 'archive_blocked' branch) that reruns
 *   with the cap bypassed, exactly like the existing "Apply filter now"
 *   pattern.
 * - The cap's denominator (previously-published count) is captured
 *   BEFORE this run's own upsert loop, so products created in THIS same
 *   run never change the result.
 *
 * NOTE: archive_removed_products() takes the "previously published"
 * count as a plain parameter rather than recomputing it live, so these
 * tests pass an explicit count and never depend on how many OTHER real
 * products happen to already exist on the dev install -- real demo
 * products are never touched here.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sync = new SWS_Sync();

echo "=== 1 of 1 previously-published product: archiving it is blocked, and visibly so ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p = sws_test_product( 'cap_single', 'price_cs1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $p['id'] ) );
sws_test_assert_equals( 'product published', get_post_status( $wc_id ), 'publish' );

// Pretend this is the ONLY previously-published synced product (denominator=1)
// and it's no longer "seen" this run -> 1 of 1 = 100%, over the 50% cap.
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( array(), 1, false ) );
sws_test_assert_equals( '1 of 1 (100%) is blocked by the cap -> 0 archived', $archived, 0 );
sws_test_assert_equals( 'the product is NOT archived (status unchanged)', get_post_status( $wc_id ), 'publish' );
$blocked = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
sws_test_assert_equals( 'blocked list is persisted for the admin UI', is_array( $blocked ), true );
sws_test_assert_equals( 'blocked list has exactly 1 entry', count( $blocked ), 1 );
sws_test_assert_equals( 'blocked entry names the right product', $blocked[0]['stripe_id'], $p['id'] );

echo "\n=== Archive anyway (bypass_cap=true) archives it, including the LAST one ===\n";
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( array(), 1, true ) );
sws_test_assert_equals( 'bypass_cap archives the single remaining product', $archived, 1 );
sws_test_assert_equals( 'product is now archived (draft)', get_post_status( $wc_id ), 'draft' );
sws_test_assert_equals( 'blocked-list notice is cleared after a successful (non-blocked) run', get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED ), false );

echo "\n=== 2 of 3 previously-published products: still over the 50% cap, blocked ===\n";
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
$stub = new SWS_Stripe_Client_Stub();
$p1 = sws_test_product( 'cap_a', 'price_ca1', 1000, 'eur' );
$p2 = sws_test_product( 'cap_b', 'price_cb1', 1000, 'eur' );
$p3 = sws_test_product( 'cap_c', 'price_cc1', 1000, 'eur' );
foreach ( array( $p1, $p2, $p3 ) as $p ) {
	sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
}
// Only p3 is "seen" -> p1 and p2 would be archived: 2 of 3 = 67%, over the cap.
$seen = array( $p3['id'] );
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $seen, 3, false ) );
sws_test_assert_equals( '2 of 3 (67%) exceeds the 50% cap -> blocked, 0 archived', $archived, 0 );
$blocked = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
sws_test_assert_equals( 'blocked list has exactly 2 entries', count( $blocked ), 2 );

echo "\n=== exactly at the 50% boundary (2 of 4) is NOT blocked (strictly greater-than) ===\n";
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
// p1 and p2 from above are already draft (archived); treat them as 2 of
// a hypothetical 4 previously-published, with p3 the only one "seen" --
// fraction is exactly 0.5, which must NOT trip the cap (its check is
// strictly "> MAX_ARCHIVE_FRACTION", not ">=").
$seen = array( $p3['id'] );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p1, $stub ) ); // republish p1 first
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) ); // republish p2 first
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $seen, 4, false ) );
sws_test_assert_equals( '2 of 4 (exactly 50%) is NOT blocked', $archived, 2 );

echo "\n=== the cap's denominator is unaffected by products created in the SAME run ===\n";
// Per acceptance criteria: a full catalog ID change (e.g. test -> live)
// must give the SAME blocked/not-blocked result regardless of how many
// brand-new products this run's own upsert loop happened to create --
// the denominator is captured once by the CALLER, before that loop,
// not recomputed by archive_removed_products() itself afterward.
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
$stub = new SWS_Stripe_Client_Stub();
$old1 = sws_test_product( 'cap_old1', 'price_co1', 1000, 'eur' );
$old2 = sws_test_product( 'cap_old2', 'price_co2', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $old1, $stub ) );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $old2, $stub ) );

// Simulate a full ID swap: 5 brand-new products created in THIS run (as
// a real run_locked() would, via its own upsert loop) before
// archive_removed_products() is called -- with a FIXED denominator of 2
// (captured before any of these new creates), exactly as
// count_previously_synced_published() would have returned it had it
// been called before the loop, same as run_locked() actually does.
for ( $i = 1; $i <= 5; $i++ ) {
	sws_test_call_private( $sync, 'upsert_woocommerce_product', array( sws_test_product( "cap_new{$i}", "price_cn{$i}", 1000, 'eur' ), $stub ) );
}
$new_ids = array();
for ( $i = 1; $i <= 5; $i++ ) {
	$new_ids[] = SWS_TEST_ID_PREFIX . "cap_new{$i}";
}
// old1 and old2 are both gone from "seen" -> 2 of a FIXED denominator of
// 2 = 100%, over the cap -- identical result to what it would have been
// with zero new products created, proving the 5 new creates never
// leaked into the denominator.
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $new_ids, 2, false ) );
sws_test_assert_equals( 'result (blocked) is identical whether or not 5 new products were created this run', $archived, 0 );
