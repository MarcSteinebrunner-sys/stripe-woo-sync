<?php
/**
 * Issue #1: the archive safety cap silently kept discontinued products
 * online, with no admin UI visibility and no way to force it through
 * (not even for the last remaining product).
 *
 * Fixed by:
 * - Persisting the blocked product list (SWS_OPTION_ARCHIVE_CAP_BLOCKED)
 *   whenever archiving is blocked -- by the cap OR by Stripe returning
 *   zero active products while previously-published products exist.
 * - A nonce+capability-checked "Archive anyway" action that reruns with
 *   the cap bypassed, matching exactly the blocked list the admin saw.
 *   If that exact set has changed since (something else ALSO
 *   disappeared, or came back), it archives nothing extra and shows
 *   the updated list for a fresh confirmation instead.
 * - A product that is blocked stays blocked on every later run too --
 *   not just the one that first blocked it -- until it's explicitly
 *   confirmed via "Archive anyway" or it reappears on Stripe. A
 *   denominator shift from unrelated new/removed products must never
 *   let a previously-blocked removal slip through unconfirmed.
 * - The cap's denominator is captured by the CALLER before any upsert
 *   loop runs, so products created in the SAME run never change the
 *   result.
 *
 * NOTE: archive_removed_products() always queries the REAL database for
 * every currently-published synced product -- every test below
 * includes sws_test_other_published_stripe_ids() in its "seen" list so
 * real products already on the dev install are never mistaken for
 * "disappeared" and swept into a to_archive set.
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

$others = sws_test_other_published_stripe_ids();
// Pretend this is the ONLY previously-published synced product
// (denominator=1) and it's no longer "seen" this run -> 1 of 1 = 100%,
// over the 50% cap. $others stays in "seen" so real products are safe.
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $others, 1, false, $stub, false ) );
sws_test_assert_equals( '1 of 1 (100%) is blocked by the cap -> 0 archived', $archived, 0 );
sws_test_assert_equals( 'the product is NOT archived (status unchanged)', get_post_status( $wc_id ), 'publish' );
$blocked = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
sws_test_assert_equals( 'blocked list is persisted for the admin UI', is_array( $blocked ), true );
sws_test_assert_equals( 'blocked list has exactly 1 entry', count( $blocked ), 1 );
sws_test_assert_equals( 'blocked entry names the right product', $blocked[0]['stripe_id'], $p['id'] );

echo "\n=== Archive anyway (bypass_cap=true, confirmed match) archives it, including the LAST one ===\n";
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $others, 1, true, $stub, true ) );
sws_test_assert_equals( 'bypass_cap archives the single remaining product', $archived, 1 );
sws_test_assert_equals( 'product is now archived (draft)', get_post_status( $wc_id ), 'draft' );
sws_test_assert_equals( 'blocked-list notice is cleared after a successful (non-blocked) run', get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED ), false );

echo "\n=== \"Archive anyway\" only archives the CONFIRMED set -- never more ===\n";
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
$stub = new SWS_Stripe_Client_Stub();
$pa = sws_test_product( 'confirm_a', 'price_cfa', 1000, 'eur' );
$pb = sws_test_product( 'confirm_b', 'price_cfb', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pa, $stub ) );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pb, $stub ) );
$wc_a = sws_test_call_private( $sync, 'find_existing_product_id', array( $pa['id'] ) );
$wc_b = sws_test_call_private( $sync, 'find_existing_product_id', array( $pb['id'] ) );
// Step 1: preview/block with ONLY pa missing (pb still seen) -> blocked
// list should contain pa only, denominator chosen so the cap trips.
$seen_with_pb_only = array_merge( $others, array( $pb['id'] ) );
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $seen_with_pb_only, 1, false, $stub, false ) );
sws_test_assert_equals( 'pa alone is blocked (1 of 1 = 100%)', $archived, 0 );
$blocked = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
sws_test_assert_equals( 'confirmed/blocked set is exactly [pa]', count( $blocked ), 1 );
sws_test_assert_equals( 'blocked entry is pa', $blocked[0]['stripe_id'], $pa['id'] );
// Step 2: before the admin clicks "Archive anyway", pb ALSO disappears
// from Stripe (not part of what was confirmed) -> bypass must archive
// NOTHING extra, and refresh the blocked list to include pb too.
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $others, 1, true, $stub, true ) );
sws_test_assert_equals( 'an unconfirmed extra removal archives NOTHING via Archive anyway', $archived, 0 );
sws_test_assert_equals( 'pa is still published (not archived without reconfirmation)', get_post_status( $wc_a ), 'publish' );
sws_test_assert_equals( 'pb is still published (never confirmed at all)', get_post_status( $wc_b ), 'publish' );
$blocked = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
sws_test_assert_equals( 'the blocked list is refreshed to the new, larger set', count( $blocked ), 2 );
// Step 3: admin re-confirms the NEW (larger) list -> now it archives both.
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $others, 1, true, $stub, true ) );
sws_test_assert_equals( 're-confirming the updated list archives both', $archived, 2 );
sws_test_assert_equals( 'pa archived', get_post_status( $wc_a ), 'draft' );
sws_test_assert_equals( 'pb archived', get_post_status( $wc_b ), 'draft' );

echo "\n=== a blocked product STAYS blocked on a later run, even if the denominator shifts ===\n";
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
$stub = new SWS_Stripe_Client_Stub();
$pc = sws_test_product( 'stay_blocked', 'price_sb1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pc, $stub ) );
$wc_c = sws_test_call_private( $sync, 'find_existing_product_id', array( $pc['id'] ) );
// Run 1: pc disappears, denominator=1 (just pc) -> 100%, blocked.
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $others, 1, false, $stub, false ) );
sws_test_assert_equals( 'run 1: blocked', $archived, 0 );
sws_test_assert_equals( 'pc still published after run 1', get_post_status( $wc_c ), 'publish' );
// Run 2: three BRAND NEW products appear (raising the denominator to 4,
// so pc's removal would now be "only" 1-of-4 = 25%, under the cap) --
// per review, pc must stay blocked regardless, since it was never
// explicitly confirmed. A regular run (bypass_cap=false) must not
// silently let it through just because unrelated products showed up.
$pd = sws_test_product( 'stay_blocked_d', 'price_sbd', 1000, 'eur' );
$pe = sws_test_product( 'stay_blocked_e', 'price_sbe', 1000, 'eur' );
$pf = sws_test_product( 'stay_blocked_f', 'price_sbf', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pd, $stub ) );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pe, $stub ) );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $pf, $stub ) );
$seen_run2 = array_merge( $others, array( $pd['id'], $pe['id'], $pf['id'] ) ); // pc still missing
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $seen_run2, 4, false, $stub, false ) );
sws_test_assert_equals( 'run 2: pc is NOT swept in just because the ratio now looks fine', $archived, 0 );
sws_test_assert_equals( 'pc still published after run 2 (never confirmed)', get_post_status( $wc_c ), 'publish' );
$blocked = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
sws_test_assert_equals( 'pc is still on the blocked list', in_array( $pc['id'], wp_list_pluck( $blocked, 'stripe_id' ), true ), true );
// Confirming it explicitly still works.
$archived = sws_test_call_private( $sync, 'archive_removed_products', array( $seen_run2, 4, true, $stub, true ) );
sws_test_assert_equals( 'explicit confirmation still archives pc', $archived, 1 );
sws_test_assert_equals( 'pc archived once confirmed', get_post_status( $wc_c ), 'draft' );

echo "\n=== zero active products from Stripe: blocked (not a hard error), and overridable ===\n";
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
// This scenario is inherently site-wide (Stripe returning nothing
// implicates every currently-published synced product, real demo ones
// included) -- temporarily hide any OTHER real published synced
// product for the duration of this one test. The harness-level
// try/finally (tests/run-tests.php) snapshots and restores every such
// product's exact status/meta regardless of how this suite finishes,
// so no local restore logic is needed here.
$other_query = new WP_Query( array(
	'post_type'      => 'product',
	'post_status'    => 'publish',
	'posts_per_page' => -1,
	'fields'         => 'ids',
	'meta_query'     => array( array( 'key' => '_sws_stripe_product_id', 'compare' => 'EXISTS' ) ),
) );
foreach ( $other_query->posts as $other_post_id ) {
	$other_stripe_id = get_post_meta( $other_post_id, '_sws_stripe_product_id', true );
	if ( 0 !== strpos( $other_stripe_id, SWS_TEST_ID_PREFIX ) ) {
		wp_update_post( array( 'ID' => $other_post_id, 'post_status' => 'private' ) );
	}
}

$previous_key = sws_test_set_fake_api_key();
$stub = new SWS_Stripe_Client_Stub();
$pg = sws_test_product( 'zero_guard', 'price_zg1', 1000, 'eur' );
$stub->products = array( $pg );
$inject = function () use ( $stub ) { return $stub; };
add_filter( 'sws_stripe_client', $inject );
$sync2 = new SWS_Sync();
$sync2->run( 'test', false ); // create pg
remove_filter( 'sws_stripe_client', $inject );
$wc_g = sws_test_call_private( $sync, 'find_existing_product_id', array( $pg['id'] ) );
sws_test_assert_equals( 'pg published', get_post_status( $wc_g ), 'publish' );

// Stripe now returns ZERO active products at all (simulating a wrong/
// revoked key) -- must be blocked, not archive pg, and not a hard
// un-overridable error either.
$stub->products = array();
$inject = function () use ( $stub ) { return $stub; };
add_filter( 'sws_stripe_client', $inject );
$sync2 = new SWS_Sync();
$result = $sync2->run( 'test', false );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'pg is NOT archived when Stripe returns zero products', get_post_status( $wc_g ), 'publish' );
$blocked = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
sws_test_assert_equals( 'the zero-products case also populates the blocked list', is_array( $blocked ) && count( $blocked ) >= 1, true );

// Archive anyway (bypass_archive_cap=true) must still be able to
// resolve this -- the admin is explicitly confirming it's correct.
add_filter( 'sws_stripe_client', $inject );
$result2 = $sync2->run( 'archive_blocked', false, true );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'Archive anyway works even for the zero-active-products case', get_post_status( $wc_g ), 'draft' );
$link_g = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_g ) );
sws_test_assert_equals( 'pg\'s Payment Link was deactivated by Archive anyway', in_array( $link_g, $stub->deactivated, true ), true );
sws_test_restore_api_key( $previous_key );
// Other real products are restored automatically by the harness-level
// try/finally in tests/run-tests.php, regardless of how this run ends.

echo "\n=== \"Apply filter now\" must NOT be allowed to sweep the catalog on an empty Stripe response ===\n";
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
$previous_key2 = sws_test_set_fake_api_key();
$stub2 = new SWS_Stripe_Client_Stub();
$ph = sws_test_product( 'apply_filter_guard', 'price_afg1', 1000, 'eur' );
$stub2->products = array( $ph );
$inject2 = function () use ( $stub2 ) { return $stub2; };
add_filter( 'sws_stripe_client', $inject2 );
$sync3 = new SWS_Sync();
$sync3->run( 'test', false ); // create ph, published
remove_filter( 'sws_stripe_client', $inject2 );
$wc_h = sws_test_call_private( $sync, 'find_existing_product_id', array( $ph['id'] ) );
sws_test_assert_equals( 'ph published', get_post_status( $wc_h ), 'publish' );

// Simulate the exact review scenario: Stripe returns an empty list
// (e.g. a transient blip) and the admin happens to click "Apply
// filter now" (trigger='apply_filter', bypass_archive_cap=true) at
// that exact moment -- this must be blocked just like a normal run,
// NOT treated the same as the explicit "Archive anyway" action.
$stub2->products = array();
add_filter( 'sws_stripe_client', $inject2 );
$sync3 = new SWS_Sync();
$sync3->run( 'apply_filter', false, true );
remove_filter( 'sws_stripe_client', $inject2 );
sws_test_assert_equals( 'ph is NOT archived by apply_filter on an empty Stripe response', get_post_status( $wc_h ), 'publish' );
sws_test_restore_api_key( $previous_key2 );

echo "\n=== \"Apply filter now\" DOES deactivate the Payment Link when it legitimately archives something ===\n";
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
$previous_key3 = sws_test_set_fake_api_key();
$stub3 = new SWS_Stripe_Client_Stub();
$pi = sws_test_product( 'apply_filter_deactivate', 'price_afd1', 1000, 'eur' );
$pj = sws_test_product( 'apply_filter_deactivate_keep', 'price_afdk1', 1000, 'eur' );
$stub3->products = array( $pi, $pj );
$inject3 = function () use ( $stub3 ) { return $stub3; };
add_filter( 'sws_stripe_client', $inject3 );
$sync4 = new SWS_Sync();
$sync4->run( 'test', false ); // create pi, pj -- both published
remove_filter( 'sws_stripe_client', $inject3 );
$wc_i = sws_test_call_private( $sync, 'find_existing_product_id', array( $pi['id'] ) );
$link_i = sws_test_call_private( $sync, 'current_payment_link_id_for', array( $wc_i ) );

// pi's metadata no longer matches the filter (pj's still does) -- a
// legitimate, non-zero "Apply filter now" bypass that archives
// exactly one real product.
$stub3->products = array( $pj );
add_filter( 'sws_stripe_client', $inject3 );
$sync4->run( 'apply_filter', false, true );
remove_filter( 'sws_stripe_client', $inject3 );
sws_test_assert_equals( 'pi was archived by apply_filter', get_post_status( $wc_i ), 'draft' );
sws_test_assert_equals( 'pi\'s Payment Link was deactivated too', in_array( $link_i, $stub3->deactivated, true ), true );
sws_test_restore_api_key( $previous_key3 );

