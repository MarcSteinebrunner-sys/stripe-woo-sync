<?php
/**
 * Issue #36: while the metadata filter is enabled but NOT yet applied
 * (issue #20), a non-matching product was completely skipped -- not just
 * excluded from archiving, but excluded from EVERY update. If it stayed
 * published, its price, Payment Link and content silently went stale:
 * customers could keep buying at an old price indefinitely, with no
 * error reported (the run just counted it as "filtered out").
 *
 * Fixed by: while the filter is enabled but not yet applied, an
 * ALREADY-synced non-matching product (one with an existing WooCommerce
 * product for it, in any status) is added to \$to_upsert alongside the
 * matching ones -- it still gets its price/link/content updated on every
 * regular run, exactly as if the filter weren't on. A genuinely NEW
 * non-matching product (no existing WooCommerce product yet) is still
 * excluded from creation; "filtered_out" is unchanged.
 *
 * Once the filter is actually applied ('apply_filter' trigger
 * succeeding), a later run that finds the same product still
 * non-matching archives it normally (issue #20's existing, unrelated
 * behavior) -- it does NOT keep being updated forever once applied.
 *
 * SAFETY: see issue-21.php's header for why every OTHER currently-
 * published synced product is temporarily hidden for this whole file.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$other_query = new WP_Query( array(
	'post_type'      => 'product',
	'post_status'    => 'publish',
	'posts_per_page' => -1,
	'fields'         => 'ids',
	'meta_query'     => array( array( 'key' => '_sws_stripe_product_id', 'compare' => 'EXISTS' ) ),
) );
foreach ( $other_query->posts as $other_post_id ) {
	wp_update_post( array( 'ID' => $other_post_id, 'post_status' => 'private' ) );
}

$previous_key = sws_test_set_fake_api_key();
delete_option( SWS_OPTION_FILTER_APPLIED );
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
update_option( SWS_OPTION_FILTER_ENABLED, false );
update_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
update_option( SWS_OPTION_FILTER_VALUE, 'true' );

$sync  = new SWS_Sync();
$stub  = new SWS_Stripe_Client_Stub();
$inject = function () use ( $stub ) { return $stub; };

echo "=== setup: 1 matching + 1 non-matching product, filter still off ===\n";
$pm = sws_test_product( 'filt36_m', 'price_f36m', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) );
$pn = sws_test_product( 'filt36_n', 'price_f36n_v1', 1000, 'eur' ); // 10.00
$stub->products = array( $pm, $pn );
add_filter( 'sws_stripe_client', $inject );
$sync->run( 'test', false );
remove_filter( 'sws_stripe_client', $inject );
$wc_m = sws_test_call_private( $sync, 'find_existing_product_id', array( $pm['id'] ) );
$wc_n = sws_test_call_private( $sync, 'find_existing_product_id', array( $pn['id'] ) );
sws_test_assert_equals( 'pm published', get_post_status( $wc_m ), 'publish' );
sws_test_assert_equals( 'pn published', get_post_status( $wc_n ), 'publish' );
sws_test_assert_equals( 'pn starts at price_f36n_v1', get_post_meta( $wc_n, '_sws_stripe_price_id', true ), 'price_f36n_v1' );
$link_n_v1 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_n ) );

echo "\n=== filter enabled but NOT applied: pn's price change is still applied on a regular run ===\n";
update_option( SWS_OPTION_FILTER_ENABLED, true );
// Stripe-side: pn's price goes from 10.00 (v1) to 50.00 (v2) -- a NEW
// Stripe price object, same product, matching the real-world "price
// changed" shape used throughout this suite (e.g. issue-2.php).
$pn_v2 = sws_test_product( 'filt36_n', 'price_f36n_v2', 5000, 'eur' );
$stub->products = array( $pm, $pn_v2 );
add_filter( 'sws_stripe_client', $inject );
$result = $sync->run( 'cron', false );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'cron run: no error', empty( $result['error'] ), true );
sws_test_assert_equals( 'cron run: pn still reported as filtered_out', $result['filtered_out'], 1 );
sws_test_assert_equals( 'cron run: pn NOT archived', get_post_status( $wc_n ), 'publish' );
sws_test_assert_equals( 'pn price record updated to v2 despite being filtered out', get_post_meta( $wc_n, '_sws_stripe_price_id', true ), 'price_f36n_v2' );
$product_n = wc_get_product( $wc_n );
sws_test_assert_equals( 'pn WooCommerce price actually shows 50.00, not the stale 10.00', (float) $product_n->get_regular_price(), 50.0 );
$link_n_v2 = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_n ) );
sws_test_assert_equals( 'pn now has a NEW, different Payment Link for the new price', $link_n_v1 !== $link_n_v2, true );
sws_test_assert_equals( 'the OLD link (v1, still at 10.00) was deactivated -- customers can no longer buy at the stale price', in_array( $link_n_v1, $stub->deactivated, true ), true );
sws_test_assert_equals( 'pm (matching) is untouched', get_post_status( $wc_m ), 'publish' );

echo "\n=== running it again confirms it's not a one-shot fluke ===\n";
$pn_v3 = sws_test_product( 'filt36_n', 'price_f36n_v3', 7500, 'eur' ); // 75.00
$stub->products = array( $pm, $pn_v3 );
add_filter( 'sws_stripe_client', $inject );
$result = $sync->run( 'cron', false );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'second run: still filtered_out, still updated', $result['filtered_out'], 1 );
sws_test_assert_equals( 'pn price updated again to v3', get_post_meta( $wc_n, '_sws_stripe_price_id', true ), 'price_f36n_v3' );
$product_n2 = wc_get_product( $wc_n );
sws_test_assert_equals( 'pn WooCommerce price now shows 75.00', (float) $product_n2->get_regular_price(), 75.0 );

echo "\n=== a genuinely NEW non-matching product is still NOT created while unapplied ===\n";
$p_new = sws_test_product( 'filt36_new', 'price_f36new', 2000, 'eur' ); // never synced before
$stub->products = array( $pm, $pn_v3, $p_new );
add_filter( 'sws_stripe_client', $inject );
$result = $sync->run( 'cron', false );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'new non-matching product: reported as filtered_out (2 now: pn + the new one)', $result['filtered_out'], 2 );
sws_test_assert_equals( 'new non-matching product: created=0 for it (only pm would ever be "created" at this point, and it already exists)', $result['created'], 0 );
$wc_new = sws_test_call_private( $sync, 'find_existing_product_id', array( $p_new['id'] ) );
sws_test_assert_equals( 'the brand-new non-matching product was NOT created at all', $wc_new, null );

echo "\n=== once the filter is actually applied, a later run archives pn normally (unchanged issue #20 behavior) ===\n";
$stub->products = array( $pm, $pn_v3 ); // drop p_new from the picture, keep pm+pn as in the apply step
add_filter( 'sws_stripe_client', $inject );
$apply_result = $sync->run( 'apply_filter', false, true );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'apply_filter run succeeds', empty( $apply_result['error'] ), true );
sws_test_assert_equals( 'pn archived by the explicit apply (issue #20 behavior, unchanged)', get_post_status( $wc_n ), 'draft' );
sws_test_assert_equals( 'SWS_OPTION_FILTER_APPLIED is now true', get_option( SWS_OPTION_FILTER_APPLIED, false ), true );

// Re-publish pn and give it the flag back so the "once applied" case
// can be tested cleanly: a non-matching product that ever reappears
// AFTER the filter is applied must be archived normally by the next
// regular run, NOT kept updated the way it was while unapplied.
wp_update_post( array( 'ID' => $wc_n, 'post_status' => 'publish' ) );
delete_post_meta( $wc_n, '_sws_archived_by_sync' );
$pn_matching = sws_test_product( 'filt36_n', 'price_f36n_v3', 7500, 'eur', null, array( 'sync_to_woo' => 'true' ) );
$stub->products = array( $pm, $pn_matching );
add_filter( 'sws_stripe_client', $inject );
$sync->run( 'test', false ); // bring it back in, now matching
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'pn republished and matching again', get_post_status( $wc_n ), 'publish' );

$pn_v4_nonmatching = sws_test_product( 'filt36_n', 'price_f36n_v4', 9900, 'eur' ); // loses the flag AND changes price
$stub->products = array( $pm, $pn_v4_nonmatching );
add_filter( 'sws_stripe_client', $inject );
$result = $sync->run( 'cron', false );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'once applied: a plain cron run archives it (not "keeps it updated")', $result['archived'], 1 );
sws_test_assert_equals( 'pn archived by the regular run now that the filter is applied', get_post_status( $wc_n ), 'draft' );
sws_test_assert_equals( 'pn price record was NOT updated to v4 (it was archived instead of upserted)', get_post_meta( $wc_n, '_sws_stripe_price_id', true ), 'price_f36n_v3' );

delete_option( SWS_OPTION_FILTER_APPLIED );
update_option( SWS_OPTION_FILTER_ENABLED, false );
sws_test_restore_api_key( $previous_key );
