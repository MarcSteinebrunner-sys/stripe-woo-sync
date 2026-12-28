<?php
/**
 * Issue #21: "Apply filter now" bypassed the archive safety cap on the
 * assumption that the admin had just confirmed an exact preview -- the
 * server never actually checked this. Fixed by:
 * - preview_filter_impact() now also returns the exact to_archive_ids,
 *   not just a count.
 * - The preview transient additionally stores the key/value it was
 *   built with and a confirm_hash of the to_archive_ids.
 * - The "Apply filter now" form submits that confirm_hash.
 * - sws_handle_apply_filter() refuses to run anything (deleting the
 *   stale preview and refreshing it with current numbers instead)
 *   unless ALL of: the filter is enabled, a valid (non-error) preview
 *   exists, its key/value match the CURRENT settings, the submitted
 *   hash matches the preview's stored hash, AND a fresh, live
 *   recomputation of the to-archive set still matches that same hash.
 *
 * SAFETY: this exercises the real admin handlers (sws_handle_preview_filter(),
 * sws_handle_apply_filter()) via a real nonce + admin user, the same way
 * tests/cases/issue-7.php does for sws_handle_manual_run(). Both handlers
 * end up calling SWS_Sync::run()/preview_filter_impact(), which always
 * scan EVERY currently-published synced product in the real database --
 * every OTHER such product (the two real demo products 13/14, and any
 * leftover test product still published from an earlier file in this
 * same suite run) is temporarily hidden (private) for the duration of
 * this file so it can never be swept into a to_archive set here. The
 * harness-level snapshot/restore in tests/run-tests.php puts the real
 * demo products back to their exact original status regardless of how
 * this file finishes.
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
if ( defined( 'SWS_OPTION_FILTER_APPLIED' ) ) {
	delete_option( SWS_OPTION_FILTER_APPLIED );
}
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
delete_transient( 'sws_filter_preview' );
// Turned on AFTER creating the test products below (not before) --
// this branch doesn't have issue #20's fix yet, where enabling the
// filter first would prevent the non-matching product from ever being
// created at all (it would be filtered out of the initial sync too).
update_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
update_option( SWS_OPTION_FILTER_VALUE, 'true' );

$admin_id      = 1;
$previous_user = get_current_user_id();
wp_set_current_user( $admin_id );

function sws_test21_capture_notices( $callback ) {
	remove_all_actions( 'admin_notices' );
	$callback();
	ob_start();
	do_action( 'admin_notices' );
	$html = ob_get_clean();
	remove_all_actions( 'admin_notices' );
	return $html;
}

$stub = new SWS_Stripe_Client_Stub();
$pm = sws_test_product( 'f21_matching', 'price_f21m', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) );
$pn = sws_test_product( 'f21_nonmatching', 'price_f21n', 1000, 'eur' );
$stub->products = array( $pm, $pn );
$inject = function () use ( $stub ) { return $stub; };
add_filter( 'sws_stripe_client', $inject );
$sync = new SWS_Sync();
$sync->run( 'test', false ); // create both, published (filter still OFF here)
remove_filter( 'sws_stripe_client', $inject );
$wc_m = sws_test_call_private( $sync, 'find_existing_product_id', array( $pm['id'] ) );
$wc_n = sws_test_call_private( $sync, 'find_existing_product_id', array( $pn['id'] ) );
sws_test_assert_equals( 'pm created', is_numeric( $wc_m ) && $wc_m > 0, true );
sws_test_assert_equals( 'pn created', is_numeric( $wc_n ) && $wc_n > 0, true );

// NOW turn the filter on -- both test products already exist and are
// published, exactly matching the real-world "I already have products
// synced, THEN I turn the filter on" sequence the issue describes.
update_option( SWS_OPTION_FILTER_ENABLED, true );

echo "=== apply refuses with no preview at all ===\n";
$_POST['sws_action']             = 'apply_filter';
$_POST['sws_apply_filter_nonce'] = wp_create_nonce( 'sws_apply_filter' );
$_POST['sws_confirm_hash']       = 'whatever';
add_filter( 'sws_stripe_client', $inject );
$html = sws_test21_capture_notices( 'sws_handle_apply_filter' );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'no preview: warning notice, not success', strpos( $html, 'notice-success' ) === false, true );
sws_test_assert_equals( 'no preview: nothing archived (pn still published)', get_post_status( $wc_n ), 'publish' );

echo "\n=== apply refuses when the filter is disabled, even with a valid preview+hash ===\n";
add_filter( 'sws_stripe_client', $inject );
$_POST['sws_action']               = 'preview_filter';
$_POST['sws_preview_filter_nonce'] = wp_create_nonce( 'sws_preview_filter' );
sws_handle_preview_filter();
$preview = get_transient( 'sws_filter_preview' );
sws_test_assert_equals( 'preview stores to_archive_ids', in_array( $wc_n, $preview['to_archive_ids'], true ), true );
sws_test_assert_equals( 'preview stores a confirm_hash', ! empty( $preview['confirm_hash'] ), true );

update_option( SWS_OPTION_FILTER_ENABLED, false );
$_POST['sws_action']             = 'apply_filter';
$_POST['sws_apply_filter_nonce'] = wp_create_nonce( 'sws_apply_filter' );
$_POST['sws_confirm_hash']       = $preview['confirm_hash'];
$html = sws_test21_capture_notices( 'sws_handle_apply_filter' );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'filter disabled: refused, not success', strpos( $html, 'notice-success' ) === false, true );
sws_test_assert_equals( 'filter disabled: pn NOT archived', get_post_status( $wc_n ), 'publish' );
update_option( SWS_OPTION_FILTER_ENABLED, true );

echo "\n=== apply refuses when the filter's key/value changed since the preview ===\n";
delete_transient( 'sws_filter_preview' );
add_filter( 'sws_stripe_client', $inject );
$_POST['sws_action']               = 'preview_filter';
$_POST['sws_preview_filter_nonce'] = wp_create_nonce( 'sws_preview_filter' );
sws_handle_preview_filter();
$preview = get_transient( 'sws_filter_preview' );

update_option( SWS_OPTION_FILTER_VALUE, 'yes' ); // was 'true'
$_POST['sws_action']             = 'apply_filter';
$_POST['sws_apply_filter_nonce'] = wp_create_nonce( 'sws_apply_filter' );
$_POST['sws_confirm_hash']       = $preview['confirm_hash'];
$html = sws_test21_capture_notices( 'sws_handle_apply_filter' );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'settings changed since preview: refused', strpos( $html, 'notice-success' ) === false, true );
sws_test_assert_equals( 'settings changed since preview: pn NOT archived', get_post_status( $wc_n ), 'publish' );
update_option( SWS_OPTION_FILTER_VALUE, 'true' );

echo "\n=== apply refuses when the confirm_hash is missing ===\n";
delete_transient( 'sws_filter_preview' );
add_filter( 'sws_stripe_client', $inject );
$_POST['sws_action']               = 'preview_filter';
$_POST['sws_preview_filter_nonce'] = wp_create_nonce( 'sws_preview_filter' );
sws_handle_preview_filter();
$_POST['sws_action']             = 'apply_filter';
$_POST['sws_apply_filter_nonce'] = wp_create_nonce( 'sws_apply_filter' );
unset( $_POST['sws_confirm_hash'] );
$html = sws_test21_capture_notices( 'sws_handle_apply_filter' );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'missing hash: refused', strpos( $html, 'notice-success' ) === false, true );
sws_test_assert_equals( 'missing hash: pn NOT archived', get_post_status( $wc_n ), 'publish' );

echo "\n=== apply refuses when the set to archive changed since the preview (same key/value) ===\n";
delete_transient( 'sws_filter_preview' );
add_filter( 'sws_stripe_client', $inject );
$_POST['sws_action']               = 'preview_filter';
$_POST['sws_preview_filter_nonce'] = wp_create_nonce( 'sws_preview_filter' );
sws_handle_preview_filter();
$preview = get_transient( 'sws_filter_preview' );
sws_test_assert_equals( 'preview to_archive is just pn', $preview['to_archive_ids'], array( $wc_n ) );

// pm ALSO loses its matching metadata before the apply click -- the live
// to-archive set would now be [pm, pn], different from the preview's [pn].
$pm_losing_flag = sws_test_product( 'f21_matching', 'price_f21m', 1000, 'eur' );
$stub->products = array( $pm_losing_flag, $pn );

$_POST['sws_action']             = 'apply_filter';
$_POST['sws_apply_filter_nonce'] = wp_create_nonce( 'sws_apply_filter' );
$_POST['sws_confirm_hash']       = $preview['confirm_hash'];
$html = sws_test21_capture_notices( 'sws_handle_apply_filter' );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'set changed since preview: refused', strpos( $html, 'notice-success' ) === false, true );
sws_test_assert_equals( 'set changed since preview: pm NOT archived', get_post_status( $wc_m ), 'publish' );
sws_test_assert_equals( 'set changed since preview: pn NOT archived either', get_post_status( $wc_n ), 'publish' );
$refreshed = get_transient( 'sws_filter_preview' );
sws_test_assert_equals( 'the preview was refreshed with the new, larger set', count( $refreshed['to_archive_ids'] ?? array() ), 2 );

echo "\n=== the full, correct flow DOES apply and marks it applied ===\n";
delete_transient( 'sws_filter_preview' );
if ( defined( 'SWS_OPTION_FILTER_APPLIED' ) ) {
	delete_option( SWS_OPTION_FILTER_APPLIED );
}
$stub->products = array( $pm, $pn ); // back to the original, stable state
add_filter( 'sws_stripe_client', $inject );
$_POST['sws_action']               = 'preview_filter';
$_POST['sws_preview_filter_nonce'] = wp_create_nonce( 'sws_preview_filter' );
sws_handle_preview_filter();
$preview = get_transient( 'sws_filter_preview' );

$_POST['sws_action']             = 'apply_filter';
$_POST['sws_apply_filter_nonce'] = wp_create_nonce( 'sws_apply_filter' );
$_POST['sws_confirm_hash']       = $preview['confirm_hash'];
$html = sws_test21_capture_notices( 'sws_handle_apply_filter' );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'correct flow: success notice', strpos( $html, 'notice-success' ) !== false, true );
sws_test_assert_equals( 'correct flow: pn archived', get_post_status( $wc_n ), 'draft' );
sws_test_assert_equals( 'correct flow: pm untouched', get_post_status( $wc_m ), 'publish' );
sws_test_assert_equals( 'correct flow: preview transient cleared', get_transient( 'sws_filter_preview' ), false );
if ( defined( 'SWS_OPTION_FILTER_APPLIED' ) ) {
	sws_test_assert_equals( 'correct flow: SWS_OPTION_FILTER_APPLIED is now true', get_option( SWS_OPTION_FILTER_APPLIED, false ), true );
}

unset( $_POST['sws_action'], $_POST['sws_apply_filter_nonce'], $_POST['sws_preview_filter_nonce'], $_POST['sws_confirm_hash'] );
delete_transient( 'sws_filter_preview' );
wp_set_current_user( $previous_user );
sws_test_restore_api_key( $previous_key );
