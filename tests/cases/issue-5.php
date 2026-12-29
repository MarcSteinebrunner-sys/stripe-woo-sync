<?php
/**
 * Issue #5: `_sws_pending_deactivation_link_id` stored a single scalar
 * link ID -- a SECOND failed deactivation (for a DIFFERENT link on the
 * same product) silently overwrote the first, losing track of it
 * forever. Also, reactivating a link didn't reliably clear it from this
 * single slot in every code path, so a stale pending retry could later
 * deactivate the product's CURRENT, actively-used link.
 *
 * Fixed by:
 * - `_sws_pending_deactivation_link_id` is now always a LIST (array) of
 *   link IDs, via three new helpers: pending_deactivation_link_ids(),
 *   queue_pending_deactivation(), clear_pending_deactivation().
 * - Every site that used to read/write this meta directly now goes
 *   through those helpers, so adding a SECOND pending link never loses
 *   track of the first, and clearing one link never wipes out an
 *   unrelated one still pending for a different price.
 * - retry_pending_link_deactivations() and resolve_payment_link()'s own
 *   early retry pass both now loop over EVERY pending link, re-checking
 *   "is this the CURRENT link" per entry (not just once for a single
 *   value) -- the current link is never deactivated by a retry.
 *
 * This file uses the same direct private-method-call style as
 * issue-2.php (not SWS_Sync::run()) -- these scenarios are entirely
 * about one product's own meta/sequence, and run() would needlessly
 * process every other already-published product too.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sync = new SWS_Sync();

echo "=== a second, different failure does not overwrite the first (multiple pending links) ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p = sws_test_product( 'pending5_a', 'price_p5_1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $p['id'] ) );
$link_1 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id ) );

// Price 1 -> 2, deactivating link 1 fails.
$stub->fail_deactivate_once_for[] = $link_1;
$p2 = sws_test_product( 'pending5_a', 'price_p5_2', 2000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) );
$link_2 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_id ) );
sws_test_assert_equals( 'link 1 queued pending after the first failure', get_post_meta( $wc_id, '_sws_pending_deactivation_link_id', true ), array( $link_1 ) );

// Price 2 -> 3, deactivating link 2 ALSO fails -- must ADD to the list,
// not overwrite it and lose track of link 1. (Also re-fail link 1's
// own opportunistic retry here -- resolve_payment_link() retries EVERY
// pending link on every call now, so without this it would legitimately
// succeed and clear link 1 right here, which is a correct behavior
// improvement, not what this sub-test is checking.)
$stub->fail_deactivate_once_for[] = $link_1;
$stub->fail_deactivate_once_for[] = $link_2;
$p3 = sws_test_product( 'pending5_a', 'price_p5_3', 3000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
$pending_now = get_post_meta( $wc_id, '_sws_pending_deactivation_link_id', true );
sort( $pending_now );
$expected = array( $link_1, $link_2 );
sort( $expected );
sws_test_assert_equals( 'BOTH link 1 and link 2 are still remembered as pending (not overwritten)', $pending_now, $expected );

// A later run successfully retries both.
sws_test_call_private( $sync, 'retry_pending_link_deactivations', array( $stub ) );
sws_test_assert_equals( 'link 1 finally deactivated by the retry', in_array( $link_1, $stub->deactivated, true ), true );
sws_test_assert_equals( 'link 2 finally deactivated by the retry too', in_array( $link_2, $stub->deactivated, true ), true );
sws_test_assert_equals( 'pending list is now empty', get_post_meta( $wc_id, '_sws_pending_deactivation_link_id', true ), '' );

echo "\n=== exact reproduction from the issue: price A -> B (fails) -> A (reactivated) -> the retry for B queues separately, never kills A ===\n";
$stub = new SWS_Stripe_Client_Stub();
$pA = sws_test_product( 'pending5_b', 'price_p5b_a', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pA, $stub ) );
$wc_idB = sws_test_call_private( $sync, 'find_existing_product_id', array( $pA['id'] ) );
$link_A = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_idB ) );

// Step 1: A -> B, deactivating A fails -> A is pending.
$stub->fail_deactivate_once_for[] = $link_A;
$pB = sws_test_product( 'pending5_b', 'price_p5b_b', 2000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pB, $stub ) );
$link_B = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_idB ) );
sws_test_assert_equals( 'step1: A is pending after the failed deactivation', get_post_meta( $wc_idB, '_sws_pending_deactivation_link_id', true ), array( $link_A ) );

// Step 2: B -> A again. A is reactivated (its pending entry must be
// cleared, since it's current again); B's own deactivation ALSO fails
// this time -- B must be queued pending WITHOUT disturbing anything
// else (there's nothing else here, but this exercises the exact
// "queue after a reactivation already happened" ordering from the
// issue).
$stub->fail_deactivate_once_for[] = $link_B;
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pA, $stub ) );
sws_test_assert_equals( 'step2: republished showing price A', get_post_status( $wc_idB ), 'publish' );
sws_test_assert_equals( 'step2: link A was reactivated', in_array( $link_A, $stub->reactivated, true ), true );
sws_test_assert_equals( 'step2: A is current again', sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_idB ) ), $link_A );
sws_test_assert_equals( 'step2: ONLY B is pending now -- A was cleared, not left behind', get_post_meta( $wc_idB, '_sws_pending_deactivation_link_id', true ), array( $link_B ) );

// Step 3: a later run's retry pass must deactivate B (genuinely stale)
// but NEVER A (the product's actual current link) -- this is the
// issue's core complaint ("the pending retry succeeds and disables
// link A"), now provably impossible: A isn't even in the pending list
// after step 2, and even if it somehow were, the is-current check
// would still protect it.
sws_test_call_private( $sync, 'retry_pending_link_deactivations', array( $stub ) );
sws_test_assert_equals( 'step3: B was deactivated by the retry (genuinely stale)', in_array( $link_B, $stub->deactivated, true ), true );
sws_test_assert_equals( 'step3: A was NEVER deactivated by any retry', in_array( $link_A, $stub->deactivated, true ), false );
sws_test_assert_equals( 'step3: product still published, link A still current', get_post_status( $wc_idB ), 'publish' );
sws_test_assert_equals( 'step3: pending list is now empty', get_post_meta( $wc_idB, '_sws_pending_deactivation_link_id', true ), '' );

echo "\n=== a pending link that is currently active is never deactivated by retry_pending_link_deactivations(), even if queued directly ===\n";
// Defense-in-depth: simulate a pending entry somehow ending up equal
// to the product's own current link (shouldn't happen via the normal
// code paths anymore, but the retry loop's own safety check must
// still hold regardless of how it got there).
$stub = new SWS_Stripe_Client_Stub();
$pC = sws_test_product( 'pending5_c', 'price_p5c_1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pC, $stub ) );
$wc_idC = sws_test_call_private( $sync, 'find_existing_product_id', array( $pC['id'] ) );
$link_C = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_idC ) );
update_post_meta( $wc_idC, '_sws_pending_deactivation_link_id', array( $link_C ) ); // force the edge case directly
sws_test_call_private( $sync, 'retry_pending_link_deactivations', array( $stub ) );
sws_test_assert_equals( 'the current link was NOT deactivated', in_array( $link_C, $stub->deactivated, true ), false );
sws_test_assert_equals( 'the stale entry was cleared anyway (no API call needed)', get_post_meta( $wc_idC, '_sws_pending_deactivation_link_id', true ), '' );
sws_test_assert_equals( 'product still published with its link intact', get_post_status( $wc_idC ), 'publish' );

echo "\n=== a legacy single-scalar value (pre-fix data) is still read and cleared correctly ===\n";
$stub = new SWS_Stripe_Client_Stub();
$pD = sws_test_product( 'pending5_d', 'price_p5d_1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pD, $stub ) );
$wc_idD = sws_test_call_private( $sync, 'find_existing_product_id', array( $pD['id'] ) );
$link_D = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_idD ) );
$pD2 = sws_test_product( 'pending5_d', 'price_p5d_2', 2000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pD2, $stub ) ); // price changes, link_D needs deactivating
update_post_meta( $wc_idD, '_sws_pending_deactivation_link_id', $link_D ); // simulate an OLD, pre-fix scalar value on disk
sws_test_call_private( $sync, 'retry_pending_link_deactivations', array( $stub ) );
sws_test_assert_equals( 'legacy scalar pending value was still retried and deactivated', in_array( $link_D, $stub->deactivated, true ), true );
sws_test_assert_equals( 'cleared afterward', get_post_meta( $wc_idD, '_sws_pending_deactivation_link_id', true ), '' );
