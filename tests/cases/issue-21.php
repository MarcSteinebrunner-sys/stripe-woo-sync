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
// Per review: explicitly turned off at the START too -- once combined
// with issue-20.php (which may leave it enabled depending on run
// order/timing), this file must not inherit that state; every
// sub-test below turns it on itself at the exact point it needs to.
update_option( SWS_OPTION_FILTER_ENABLED, false );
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

echo "\n=== the preview handler passes the stored API key to the sws_stripe_client filter ===\n";
// Per review: the stub used everywhere else in this file ignores the
// key entirely (via the 'sws_stripe_client' filter's return value), so
// this file would never have caught sws_handle_preview_filter() being
// called with an empty/missing $api_key. Spy on the filter's SECOND
// argument directly instead.
if ( defined( 'SWS_OPTION_FILTER_APPLIED' ) ) {
	delete_option( SWS_OPTION_FILTER_APPLIED );
}
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
$captured_key = null;
$spy = function ( $client, $passed_key ) use ( &$captured_key, $stub ) {
	$captured_key = $passed_key;
	return $stub;
};
add_filter( 'sws_stripe_client', $spy, 10, 2 );
$_POST['sws_action']               = 'preview_filter';
$_POST['sws_preview_filter_nonce'] = wp_create_nonce( 'sws_preview_filter' );
sws_handle_preview_filter();
remove_filter( 'sws_stripe_client', $spy, 10 );
sws_test_assert_equals( 'preview handler passes the real stored key to the filter', $captured_key, SWS_TEST_FAKE_KEY );
$preview_ok = get_transient( 'sws_filter_preview' );
sws_test_assert_equals( 'and the preview itself succeeded with it', is_wp_error( $preview_ok ), false );

echo "\n=== a missing API key shows the correct message instead of a blank/wrong failure ===\n";
delete_transient( 'sws_filter_preview' );
$no_key_previous = get_option( SWS_OPTION_API_KEY, false );
delete_option( SWS_OPTION_API_KEY );
$_POST['sws_action']               = 'preview_filter';
$_POST['sws_preview_filter_nonce'] = wp_create_nonce( 'sws_preview_filter' );
sws_handle_preview_filter();
unset( $_POST['sws_action'], $_POST['sws_preview_filter_nonce'] );
$no_key_preview = get_transient( 'sws_filter_preview' );
sws_test_assert_equals( 'missing key: preview is a WP_Error', is_wp_error( $no_key_preview ), true );
sws_test_assert_equals( 'missing key: with the right message', is_wp_error( $no_key_preview ) ? $no_key_preview->get_error_message() : null, 'No Stripe API key configured.' );
if ( false !== $no_key_previous ) {
	update_option( SWS_OPTION_API_KEY, $no_key_previous );
} else {
	delete_option( SWS_OPTION_API_KEY );
}
delete_transient( 'sws_filter_preview' );

echo "\n=== the confirmed set is the archived set: Stripe changing between the live re-check and the actual write cannot sneak in ===\n";
// Per review: the OLD code re-fetched Stripe a SECOND, independent
// time inside run() after the handler's own live re-check already
// verified the hash -- a stub whose list_active_products() changes
// on each call reproduces that window directly. If the fix (passing
// $current['products'] straight into run(), skipping its own fetch)
// is working, list_active_products() is called exactly ONCE MORE
// (the live re-check) for the whole handler invocation, and the
// archived set matches call #1's data, never call #2's (which, if it
// were ever consulted, would additionally -- and wrongly -- archive
// the matching product too).
//
// Fresh products here (not $pm/$pn -- $pn is already archived by the
// "correct flow" sub-test above) so this sub-test's denominator is its
// own, not contaminated by earlier state in this same file.
if ( defined( 'SWS_OPTION_FILTER_APPLIED' ) ) {
	delete_option( SWS_OPTION_FILTER_APPLIED );
}
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
update_option( SWS_OPTION_FILTER_ENABLED, false );
// pm is still published from earlier in this file (only pn got
// archived by the "correct flow" sub-test) -- hide it so it can't be
// swept into this sub-test's own to_archive_ids computation, which
// must be exactly [rn] for the assertions below to mean anything.
wp_update_post( array( 'ID' => $wc_m, 'post_status' => 'private' ) );
$rm = sws_test_product( 'f21_race_m', 'price_f21racem', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) );
$rn = sws_test_product( 'f21_race_n', 'price_f21racen', 1000, 'eur' );
add_filter( 'sws_stripe_client', $inject );
$stub->products = array( $rm, $rn );
$sync->run( 'test', false ); // create both, published, filter OFF
remove_filter( 'sws_stripe_client', $inject );
$wc_rm = sws_test_call_private( $sync, 'find_existing_product_id', array( $rm['id'] ) );
$wc_rn = sws_test_call_private( $sync, 'find_existing_product_id', array( $rn['id'] ) );
sws_test_assert_equals( 'race test setup: rm created and published', get_post_status( $wc_rm ), 'publish' );
sws_test_assert_equals( 'race test setup: rn created and published', get_post_status( $wc_rn ), 'publish' );
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED ); // that 'test' run above may have flagged $pm (still published, not in this sub-test's stub list) as blocked -- irrelevant noise for this sub-test
update_option( SWS_OPTION_FILTER_ENABLED, true );

class SWS_Test21_Changing_Stub extends SWS_Stripe_Client_Stub {
	public $call_count = 0;
	public $first_call_products;
	public $second_call_products;
	public function list_active_products() {
		$this->call_count++;
		// Calls #1 (the preview) AND #2 (the handler's own live
		// re-check) both legitimately see the SAME, unchanged data --
		// Stripe hasn't actually changed yet at that point. Only a
		// hypothetical THIRD call (run() re-fetching on its own, which
		// the fix eliminates) would ever see the changed data.
		return $this->call_count <= 2 ? $this->first_call_products : $this->second_call_products;
	}
}
$changing_stub = new SWS_Test21_Changing_Stub();
// First call (the preview + the live re-check both legitimately see
// this): rm matching, rn not -- rn is the one to_archive. Second call
// (would only ever be consulted by a THIRD, now-eliminated fetch
// inside run()): rm ALSO lost its flag -- if that fetch still
// happened and were wrongly used, rm would get archived too.
$rm_losing_flag = sws_test_product( 'f21_race_m', 'price_f21racem', 1000, 'eur' );
$changing_stub->first_call_products  = array( $rm, $rn );
$changing_stub->second_call_products = array( $rm_losing_flag, $rn );
$changing_inject = function () use ( $changing_stub ) { return $changing_stub; };
add_filter( 'sws_stripe_client', $changing_inject );
$_POST['sws_action']               = 'preview_filter';
$_POST['sws_preview_filter_nonce'] = wp_create_nonce( 'sws_preview_filter' );
sws_handle_preview_filter();
$preview = get_transient( 'sws_filter_preview' );
sws_test_assert_equals( 'race test: preview to_archive is just rn (from call #1)', $preview['to_archive_ids'], array( $wc_rn ) );
sws_test_assert_equals( 'race test: exactly one Stripe fetch so far (the preview)', $changing_stub->call_count, 1 );

$_POST['sws_action']             = 'apply_filter';
$_POST['sws_apply_filter_nonce'] = wp_create_nonce( 'sws_apply_filter' );
$_POST['sws_confirm_hash']       = $preview['confirm_hash'];
$html = sws_test21_capture_notices( 'sws_handle_apply_filter' );
remove_filter( 'sws_stripe_client', $changing_inject );
sws_test_assert_equals( 'race test: apply succeeds (the live re-check still sees call #1\'s data)', strpos( $html, 'notice-success' ) !== false, true );
sws_test_assert_equals( 'race test: list_active_products() was called exactly ONCE MORE (the live re-check), never a third time by run()', $changing_stub->call_count, 2 );
sws_test_assert_equals( 'race test: rn archived (it was actually confirmed)', get_post_status( $wc_rn ), 'draft' );
sws_test_assert_equals( 'race test: rm NOT archived (call #2\'s data, which would have un-matched it, was never consulted for the archive itself)', get_post_status( $wc_rm ), 'publish' );

unset( $_POST['sws_action'], $_POST['sws_apply_filter_nonce'], $_POST['sws_preview_filter_nonce'], $_POST['sws_confirm_hash'] );
delete_transient( 'sws_filter_preview' );
wp_set_current_user( $previous_user );
sws_test_restore_api_key( $previous_key );
