<?php
/**
 * Issue #33: "Archive anyway" bypassed the archive safety cap for
 * whatever was CURRENTLY stored in SWS_OPTION_ARCHIVE_CAP_BLOCKED at
 * the time of the click, not what the admin actually saw rendered on
 * their screen -- a cron run between page-load and the click could
 * extend the list unnoticed, and products never shown/confirmed would
 * get archived anyway.
 *
 * Fixed by:
 * - The "Archive anyway" form now submits a confirm_hash of the
 *   blocked list's post IDs, computed fresh at render time.
 * - sws_handle_manual_run()'s 'archive_blocked' branch re-reads
 *   SWS_OPTION_ARCHIVE_CAP_BLOCKED FRESH (a separate read from whatever
 *   rendered the page) and refuses to call SWS_Sync::run() at all
 *   unless the submitted hash matches that current list exactly.
 *
 * Note: class-sws-sync.php's archive_removed_products() already has a
 * separate, correct $require_confirmed_match defense-in-depth check
 * (compares the actual to-archive set against the stored blocked list
 * AT RUN TIME, inside the sync itself, from issue #1) -- that's
 * unrelated and untouched. This fix is purely at the HANDLER level,
 * closing issue #33's specific gap: verifying what the browser
 * submitted against what's currently stored BEFORE even calling run().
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
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
update_option( SWS_OPTION_FILTER_ENABLED, false );

$admin_id      = 1;
$previous_user = get_current_user_id();
wp_set_current_user( $admin_id );

function sws_test33_capture_notices( $callback ) {
	remove_all_actions( 'admin_notices' );
	$callback();
	ob_start();
	do_action( 'admin_notices' );
	$html = ob_get_clean();
	remove_all_actions( 'admin_notices' );
	return $html;
}

$stub = new SWS_Stripe_Client_Stub();
$pa = sws_test_product( 'f33_a', 'price_f33a', 1000, 'eur' );
$pb = sws_test_product( 'f33_b', 'price_f33b', 1000, 'eur' );
$pc = sws_test_product( 'f33_c', 'price_f33c', 1000, 'eur' );
$stub->products = array( $pa, $pb, $pc );
$inject = function () use ( $stub ) { return $stub; };
add_filter( 'sws_stripe_client', $inject );
$sync = new SWS_Sync();
$sync->run( 'test', false ); // create all 3, published
remove_filter( 'sws_stripe_client', $inject );
$wc_a = sws_test_call_private( $sync, 'find_existing_product_id', array( $pa['id'] ) );
$wc_b = sws_test_call_private( $sync, 'find_existing_product_id', array( $pb['id'] ) );
$wc_c = sws_test_call_private( $sync, 'find_existing_product_id', array( $pc['id'] ) );

echo "=== exact reproduction: cron extends the blocked list between page-load and click ===\n";
// Step 1: a and b disappear from Stripe -- a run blocks them (2 of 3
// previously-published = 66%, over the 50% cap), the admin opens the
// Sync tab and sees exactly [a, b] listed. Keep that page's hash.
$stub->products = array( $pc );
add_filter( 'sws_stripe_client', $inject );
$sync->run( 'cron', false );
remove_filter( 'sws_stripe_client', $inject );
$blocked_at_page_load = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
sws_test_assert_equals( 'exactly a and b are blocked after step 1', count( $blocked_at_page_load ), 2 );
$hash_admin_saw = sws_confirm_hash( wp_list_pluck( $blocked_at_page_load, 'post_id' ) );
sws_test_assert_equals( 'a still published (blocked)', get_post_status( $wc_a ), 'publish' );
sws_test_assert_equals( 'b still published (blocked)', get_post_status( $wc_b ), 'publish' );

// Step 2: before the admin clicks, Stripe now returns NOTHING at all --
// a cron run extends the stored blocked list to all 3 (a, b, AND c),
// without the admin ever seeing that on their still-open page.
$stub->products = array();
add_filter( 'sws_stripe_client', $inject );
$sync->run( 'cron', false );
remove_filter( 'sws_stripe_client', $inject );
$blocked_after_cron = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
sws_test_assert_equals( 'the stored list grew to 3 behind the admin\'s back', count( $blocked_after_cron ), 3 );

// Step 3: the admin clicks "Archive anyway" on their STILL-OPEN page --
// the form submits the OLD hash (for just a, b), not the new one.
$_POST['sws_action']                = 'archive_blocked';
$_POST['sws_archive_blocked_nonce'] = wp_create_nonce( 'sws_archive_blocked' );
$_POST['sws_confirm_hash']          = $hash_admin_saw;
// Per review: without the stub injected here too, the handler's
// 'archive_blocked' branch would be refused because of a REAL Stripe
// call failing with the fake key, not because of the hash check this
// sub-test actually wants to prove -- masking a removed/broken check.
add_filter( 'sws_stripe_client', $inject );
$html = sws_test33_capture_notices( 'sws_handle_manual_run' );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'stale click: refused, not success', strpos( $html, 'notice-success' ) === false, true );
sws_test_assert_equals( 'stale click: a NOT archived', get_post_status( $wc_a ), 'publish' );
sws_test_assert_equals( 'stale click: b NOT archived', get_post_status( $wc_b ), 'publish' );
sws_test_assert_equals( 'stale click: c (never shown to the admin) NOT archived either', get_post_status( $wc_c ), 'publish' );

echo "\n=== a correctly matching hash DOES archive ===\n";
$current_blocked  = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
$hash_current      = sws_confirm_hash( wp_list_pluck( $current_blocked, 'post_id' ) );
$_POST['sws_action']                = 'archive_blocked';
$_POST['sws_archive_blocked_nonce'] = wp_create_nonce( 'sws_archive_blocked' );
$_POST['sws_confirm_hash']          = $hash_current;
add_filter( 'sws_stripe_client', $inject ); // still empty products -- genuinely confirmed this time
$html = sws_test33_capture_notices( 'sws_handle_manual_run' );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'matching hash: success', strpos( $html, 'notice-success' ) !== false, true );
sws_test_assert_equals( 'matching hash: a archived', get_post_status( $wc_a ), 'draft' );
sws_test_assert_equals( 'matching hash: b archived', get_post_status( $wc_b ), 'draft' );
sws_test_assert_equals( 'matching hash: c archived too (it was genuinely confirmed this round)', get_post_status( $wc_c ), 'draft' );

echo "\n=== missing confirm_hash refuses ===\n";
// Re-set up a fresh blocked scenario.
wp_update_post( array( 'ID' => $wc_a, 'post_status' => 'publish' ) );
delete_post_meta( $wc_a, '_sws_archived_by_sync' );
$stub->products = array( $pa );
add_filter( 'sws_stripe_client', $inject );
$sync->run( 'test', false ); // re-sync pa back in
remove_filter( 'sws_stripe_client', $inject );
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
$stub->products = array();
add_filter( 'sws_stripe_client', $inject );
$sync->run( 'cron', false ); // blocks pa (1 of 1 = 100%)
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'pa blocked again for this sub-test', count( get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED, array() ) ), 1 );

$_POST['sws_action']                = 'archive_blocked';
$_POST['sws_archive_blocked_nonce'] = wp_create_nonce( 'sws_archive_blocked' );
unset( $_POST['sws_confirm_hash'] );
// Per review: same reasoning as the "stale click" step above -- inject
// the stub so a missing/broken hash check would actually be exposed
// (a real, failing network call would otherwise mask it).
add_filter( 'sws_stripe_client', $inject );
$html = sws_test33_capture_notices( 'sws_handle_manual_run' );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'missing hash: refused', strpos( $html, 'notice-success' ) === false, true );
$wc_a_now = sws_test_call_private( $sync, 'find_existing_product_id', array( $pa['id'] ) );
sws_test_assert_equals( 'missing hash: pa NOT archived', get_post_status( $wc_a_now ), 'publish' );

unset( $_POST['sws_action'], $_POST['sws_archive_blocked_nonce'], $_POST['sws_confirm_hash'] );
wp_set_current_user( $previous_user );
sws_test_restore_api_key( $previous_key );
