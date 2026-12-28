<?php
/**
 * Issue #20: turning the metadata filter on (or a regular sync while it's
 * on but never explicitly applied) silently archived every non-matching
 * product on the very next cron/manual run, contradicting the Filter
 * tab's own claim that enabling it "does not archive anything yet".
 *
 * Fixed by:
 * - A new option, SWS_OPTION_FILTER_APPLIED, tracks whether the filter
 *   has been explicitly applied (via the "Apply filter now" action,
 *   trigger 'apply_filter') with the CURRENT key/value.
 * - While the filter is enabled but NOT applied, every regular run
 *   (cron, manual "Sync now", dry run) treats a non-matching product as
 *   still "seen" -- exactly as if the filter weren't on -- so it is
 *   never archived just because it doesn't match. Only an explicit
 *   'apply_filter' run is allowed to enact the filter's archiving
 *   effect, and marks it applied on success.
 * - Once applied, a product that LATER stops matching (loses the flag,
 *   or the catalog changes) is treated completely normally by every
 *   later regular run -- archived if missing/non-matching, exactly like
 *   any other disappeared product. This is deliberate and documented on
 *   the Filter tab, not a special case needing separate code.
 * - Changing the filter's key or value (or toggling it off/on) clears
 *   the applied flag (and any stale preview) via WordPress's own
 *   update_option/add_option hooks for those settings -- a stale
 *   confirmation for a DIFFERENT key/value must never silently keep
 *   governing archiving.
 *
 * SAFETY: archive_removed_products() (reached via SWS_Sync::run()) always
 * queries the REAL database for every currently-published product
 * carrying _sws_stripe_product_id -- that includes the two real demo
 * products (13, 14) on this dev install, which are NOT part of any
 * stub's product list here. To keep them safely out of every test
 * below's archive candidate set, they are temporarily hidden (set to
 * 'private') for the duration of this file; the harness-level
 * snapshot/restore in tests/run-tests.php puts them back to their exact
 * original status regardless of how this file finishes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// This test isolates the filter's archiving behavior completely --
// hide EVERY currently-published synced product (real demo products
// 13/14, AND any leftover test product still published from an
// EARLIER file in this same suite run, e.g. issue-1.php/issue-2.php --
// those are only cleaned up in the harness's top-level finally, after
// every file has run, so they can still be present here) so none of
// them get counted as "would be archived by the filter" below. The
// harness-level snapshot/restore in tests/run-tests.php puts the real
// demo products back to their exact original status regardless of how
// this file finishes; any hidden TEST product is deleted for good by
// the harness's normal end-of-suite cleanup either way.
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
update_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
update_option( SWS_OPTION_FILTER_VALUE, 'true' );

echo "=== filter enabled, never applied: a regular run archives NOTHING, over-cap ratio ===\n";
// 4 products, 1 flagged -- 3 of 4 would be "removed" by the filter, a
// ratio that would ALSO exceed the 50% archive cap if it were ever
// evaluated. Confirms the fix blocks this at the filter-gate stage,
// before the cap logic even gets a say.
$stub = new SWS_Stripe_Client_Stub();
$pm  = sws_test_product( 'filt20_matching', 'price_f20m', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) );
$pn1 = sws_test_product( 'filt20_no1', 'price_f20n1', 1000, 'eur' );
$pn2 = sws_test_product( 'filt20_no2', 'price_f20n2', 1000, 'eur' );
$pn3 = sws_test_product( 'filt20_no3', 'price_f20n3', 1000, 'eur' );
$stub->products = array( $pm, $pn1, $pn2, $pn3 );
$inject = function () use ( $stub ) { return $stub; };
add_filter( 'sws_stripe_client', $inject );
$sync = new SWS_Sync();
$sync->run( 'test', false ); // create all 4, filter OFF so far
remove_filter( 'sws_stripe_client', $inject );
$wc_m  = sws_test_call_private( $sync, 'find_existing_product_id', array( $pm['id'] ) );
$wc_n1 = sws_test_call_private( $sync, 'find_existing_product_id', array( $pn1['id'] ) );
$wc_n2 = sws_test_call_private( $sync, 'find_existing_product_id', array( $pn2['id'] ) );
$wc_n3 = sws_test_call_private( $sync, 'find_existing_product_id', array( $pn3['id'] ) );
foreach ( array( $wc_m, $wc_n1, $wc_n2, $wc_n3 ) as $id ) {
	sws_test_assert_equals( 'all 4 published before the filter is ever turned on', get_post_status( $id ), 'publish' );
}

update_option( SWS_OPTION_FILTER_ENABLED, true );
sws_test_assert_equals( 'turning the filter on does NOT mark it applied', get_option( SWS_OPTION_FILTER_APPLIED, false ), false );

add_filter( 'sws_stripe_client', $inject );
$result = $sync->run( 'cron', false ); // regular run, filter ON, never applied
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'cron run with filter on but unapplied: no error', empty( $result['error'] ), true );
sws_test_assert_equals( 'cron run still reports the 3 as filtered_out', $result['filtered_out'], 3 );
sws_test_assert_equals( 'cron run archives NOTHING because of the filter', $result['archived'], 0 );
foreach ( array( $wc_n1, $wc_n2, $wc_n3 ) as $id ) {
	sws_test_assert_equals( 'non-matching product stays published (filter not yet applied)', get_post_status( $id ), 'publish' );
}
sws_test_assert_equals( 'matching product also still published', get_post_status( $wc_m ), 'publish' );
sws_test_assert_equals( 'the 3-of-4 case never lands on the archive-cap blocked list either (filter-gated, not cap-gated)', get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED, array() ), array() );

echo "\n=== same data, same (over-cap) ratio again: still archives nothing unapplied ===\n";
// Same 4 products (3 non-matching of 4 total, still 75%, over the cap)
// -- running again confirms it's not a one-shot fluke; repeated
// unapplied runs never archive. (This deliberately does NOT change the
// ratio -- the UNDER-cap case below is the one that actually
// distinguishes the fix from the pre-existing archive-cap safety net.)
add_filter( 'sws_stripe_client', $inject );
$result = $sync->run( 'manual', false );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'second unapplied run still archives nothing', $result['archived'], 0 );
foreach ( array( $wc_n1, $wc_n2, $wc_n3 ) as $id ) {
	sws_test_assert_equals( 'still published after a second unapplied run', get_post_status( $id ), 'publish' );
}

echo "\n=== UNDER-cap ratio, filter enabled but unapplied: must STILL archive nothing ===\n";
// This is the test that actually distinguishes the fix from the
// pre-existing archive-cap safety net: 1 non-matching product out of 4
// total is only a 25% ratio, well UNDER the 50% MAX_ARCHIVE_FRACTION
// cap -- so the cap alone would NOT have stopped the old, buggy code
// from archiving it. Only the filter-gating fix (treating a
// non-matching product as still "seen" while unapplied) can be the
// reason this stays published; without the fix, this sub-test fails.
//
// Per review: pm/pn1/pn2/pn3 from the scenario above are still
// published but NOT in this sub-test's stub product list -- without
// hiding them first, a run here would see 5 of 8 known products as
// missing (not 1 of 4), tripping the archive cap again for the WRONG
// reason and masking exactly what this sub-test needs to prove. Hide
// them (and clear any blocked-list state) for the duration of this
// sub-test only, then restore them before the apply_filter sub-test
// below, which depends on their denominator being back to 4.
foreach ( array( $wc_m, $wc_n1, $wc_n2, $wc_n3 ) as $id ) {
	wp_update_post( array( 'ID' => $id, 'post_status' => 'private' ) );
}
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );

$ug_m1 = sws_test_product( 'filt20_ug_m1', 'price_f20ugm1', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) );
$ug_m2 = sws_test_product( 'filt20_ug_m2', 'price_f20ugm2', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) );
$ug_m3 = sws_test_product( 'filt20_ug_m3', 'price_f20ugm3', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) );
$ug_n  = sws_test_product( 'filt20_ug_n', 'price_f20ugn', 1000, 'eur' );
update_option( SWS_OPTION_FILTER_ENABLED, false ); // off while creating, same as pm/pn1-3 above
$stub->products = array( $ug_m1, $ug_m2, $ug_m3, $ug_n );
add_filter( 'sws_stripe_client', $inject );
$sync->run( 'test', false ); // create all 4, filter OFF so far
remove_filter( 'sws_stripe_client', $inject );
$wc_ug_m1 = sws_test_call_private( $sync, 'find_existing_product_id', array( $ug_m1['id'] ) );
$wc_ug_n  = sws_test_call_private( $sync, 'find_existing_product_id', array( $ug_n['id'] ) );
update_option( SWS_OPTION_FILTER_ENABLED, true );

add_filter( 'sws_stripe_client', $inject );
$result = $sync->run( 'cron', false );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'under-cap ratio, unapplied: archives nothing (would be 1/4 = 25%, well under the 50% cap)', $result['archived'], 0 );
sws_test_assert_equals( 'under-cap ratio, unapplied: non-matching product stays published', get_post_status( $wc_ug_n ), 'publish' );
sws_test_assert_equals( 'under-cap ratio, unapplied: matching product also stays published', get_post_status( $wc_ug_m1 ), 'publish' );

// Clean up this sub-test's own products, and restore pm/pn1/pn2/pn3 to
// 'publish' (their state before this sub-test hid them) before moving
// on to the apply_filter sub-test, which needs their denominator of 4
// back exactly as it was.
foreach ( array( $wc_ug_m1, sws_test_call_private( $sync, 'find_existing_product_id', array( $ug_m2['id'] ) ), sws_test_call_private( $sync, 'find_existing_product_id', array( $ug_m3['id'] ) ), $wc_ug_n ) as $id ) {
	wp_update_post( array( 'ID' => $id, 'post_status' => 'private' ) );
}
foreach ( array( $wc_m, $wc_n1, $wc_n2, $wc_n3 ) as $id ) {
	wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
}
delete_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
update_option( SWS_OPTION_FILTER_ENABLED, true ); // leave as it was for the next sub-test
$stub->products = array( $pm, $pn1, $pn2, $pn3 ); // restore for the apply_filter sub-test below

echo "\n=== \"Apply filter now\" (trigger apply_filter) actually enacts it, and marks it applied ===\n";
add_filter( 'sws_stripe_client', $inject );
$result = $sync->run( 'apply_filter', false, true );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'apply_filter run reports no error', empty( $result['error'] ), true );
sws_test_assert_equals( 'apply_filter archives the 3 non-matching products', $result['archived'], 3 );
foreach ( array( $wc_n1, $wc_n2, $wc_n3 ) as $id ) {
	sws_test_assert_equals( 'non-matching product archived after explicit apply', get_post_status( $id ), 'draft' );
}
sws_test_assert_equals( 'matching product untouched by apply', get_post_status( $wc_m ), 'publish' );
sws_test_assert_equals( 'SWS_OPTION_FILTER_APPLIED is now true', get_option( SWS_OPTION_FILTER_APPLIED, false ), true );

echo "\n=== once applied, a product that LATER loses the flag is archived by a normal run ===\n";
// Re-publish one of the archived ones and give it the flag back, so we
// have exactly 1 matching + 1 "to lose the flag" published product
// (denominator 2) -- losing the flag is then 1-of-2 = 50%, AT the cap
// boundary (self::MAX_ARCHIVE_FRACTION check is a strict ">", so this
// must NOT be blocked).
wp_update_post( array( 'ID' => $wc_n1, 'post_status' => 'publish' ) );
delete_post_meta( $wc_n1, '_sws_archived_by_sync' );
$pn1_matching = sws_test_product( 'filt20_no1', 'price_f20n1', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) );
$stub->products = array( $pm, $pn1_matching );
add_filter( 'sws_stripe_client', $inject );
$sync->run( 'test', false ); // bring it back in sync, now matching
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'pn1 republished and matching again', get_post_status( $wc_n1 ), 'publish' );

// Now it loses the flag again, on a perfectly ordinary cron run (NOT an
// apply_filter trigger) -- must be archived normally, no extra
// confirmation needed, because the filter is already applied.
$stub->products = array( $pm, $pn1 ); // pn1 without the matching metadata
add_filter( 'sws_stripe_client', $inject );
$result = $sync->run( 'cron', false );
remove_filter( 'sws_stripe_client', $inject );
sws_test_assert_equals( 'regular cron run archives it once applied', $result['archived'], 1 );
sws_test_assert_equals( 'pn1 archived by a plain cron run post-apply', get_post_status( $wc_n1 ), 'draft' );

echo "\n=== changing the filter key/value discards the applied confirmation ===\n";
sws_test_assert_equals( 'still applied before changing anything', get_option( SWS_OPTION_FILTER_APPLIED, false ), true );
update_option( SWS_OPTION_FILTER_VALUE, 'yes' ); // was 'true'
sws_test_assert_equals( 'changing the required value resets applied to false', get_option( SWS_OPTION_FILTER_APPLIED, false ), false );

update_option( SWS_OPTION_FILTER_VALUE, 'true' );
update_option( SWS_OPTION_FILTER_APPLIED, true ); // simulate re-applying
update_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo_v2' );
sws_test_assert_equals( 'changing the key also resets applied to false', get_option( SWS_OPTION_FILTER_APPLIED, false ), false );
update_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );

// Per review: must not leave the filter ON for subsequent files in the
// same suite run (e.g. issue-21.php) -- they don't expect it enabled
// unless they explicitly turn it on themselves.
update_option( SWS_OPTION_FILTER_ENABLED, false );

sws_test_restore_api_key( $previous_key );
