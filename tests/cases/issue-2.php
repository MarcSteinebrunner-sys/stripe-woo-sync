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
sws_test_assert_equals( 'failure is flagged for retry', get_post_meta( $wc_id2, '_sws_pending_deactivation_link_id', true ), $link_id2 );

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
