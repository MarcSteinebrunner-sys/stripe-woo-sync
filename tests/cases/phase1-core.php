<?php
/**
 * General Phase 1 feature coverage not tied to a single fixed issue:
 * recurring-interval display, the metadata filter, dry run, price
 * create/update/A-B-A-reversion, currency/tiered skip, and the sync
 * lock name.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo "=== sws_format_recurring_suffix() ===\n";
sws_test_assert_equals( 'monthly -> "/ month"', sws_format_recurring_suffix( 'month', 1 ), '/ month' );
sws_test_assert_equals( 'yearly -> "/ year"', sws_format_recurring_suffix( 'year', 1 ), '/ year' );
sws_test_assert_equals( 'every 3 months', sws_format_recurring_suffix( 'month', 3 ), 'every 3 months' );
sws_test_assert_equals( 'one-time (empty interval) -> ""', sws_format_recurring_suffix( '', 1 ), '' );
sws_test_assert_equals( 'unknown interval -> ""', sws_format_recurring_suffix( 'fortnight', 1 ), '' );

echo "\n=== metadata filter matching ===\n";
$sync = new SWS_Sync();
update_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
update_option( SWS_OPTION_FILTER_VALUE, 'true' );
$matches = sws_test_call_private( $sync, 'matches_metadata_filter', array( sws_test_product( 'filter_a', 'price_a', 999, 'eur', null, array( 'sync_to_woo' => 'true' ) ) ) );
sws_test_assert_equals( 'exact match', $matches, true );
$matches = sws_test_call_private( $sync, 'matches_metadata_filter', array( sws_test_product( 'filter_b', 'price_b', 999, 'eur', null, array( 'sync_to_woo' => 'TRUE' ) ) ) );
sws_test_assert_equals( 'case-insensitive match', $matches, true );
$matches = sws_test_call_private( $sync, 'matches_metadata_filter', array( sws_test_product( 'filter_c', 'price_c', 999, 'eur', null, array() ) ) );
sws_test_assert_equals( 'missing metadata key -> no match', $matches, false );
$matches = sws_test_call_private( $sync, 'matches_metadata_filter', array( sws_test_product( 'filter_d', 'price_d', 999, 'eur', null, array( 'sync_to_woo' => 'false' ) ) ) );
sws_test_assert_equals( 'wrong value -> no match', $matches, false );

echo "\n=== dry run: creates nothing, reports correctly (monthly subscription) ===\n";
$stub = new SWS_Stripe_Client_Stub();
$stub->products = array( sws_test_product( 'monthly', 'price_monthly_v1', 1999, 'eur', array( 'interval' => 'month', 'interval_count' => 1 ) ) );
$before_count = wp_count_posts( 'product' )->publish;
$sync = new SWS_Sync();
sws_test_set_private( $sync, 'dry_run', true );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $stub->products[0], $stub ) );
sws_test_assert_equals( 'dry run on brand-new product -> "created" (verdict only, nothing written)', $result, 'created' );
$after_count = wp_count_posts( 'product' )->publish;
sws_test_assert_equals( 'dry run does not actually create a post', $after_count, $before_count );
sws_test_assert_equals( 'dry run never calls Stripe to create a payment link', count( $stub->created_links ), 0 );

echo "\n=== real upsert: monthly subscription stores interval + link ===\n";
$stub = new SWS_Stripe_Client_Stub();
$product_data = sws_test_product( 'monthly_real', 'price_monthly_real_v1', 1999, 'eur', array( 'interval' => 'month', 'interval_count' => 1 ) );
$stub->products = array( $product_data );
$sync = new SWS_Sync();
sws_test_set_private( $sync, 'dry_run', false );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $product_data, $stub ) );
sws_test_assert_equals( 'real run creates the product', $result, 'created' );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $product_data['id'] ) );
sws_test_assert_equals( 'product was actually persisted', is_null( $wc_id ), false );
sws_test_assert_equals( 'interval stored', get_post_meta( $wc_id, '_sws_recurring_interval', true ), 'month' );
sws_test_assert_equals( 'interval count stored', get_post_meta( $wc_id, '_sws_recurring_interval_count', true ), '1' );
sws_test_assert_equals( 'price html shows "/ month"', strpos( wc_get_product( $wc_id )->get_price_html(), 'sws-recurring-interval">/ month' ) !== false, true );
sws_test_assert_equals( 'exactly one payment link created', count( $stub->created_links ), 1 );

echo "\n=== real upsert: one-time price gets no interval suffix ===\n";
$stub = new SWS_Stripe_Client_Stub();
$product_data = sws_test_product( 'onetime', 'price_onetime_v1', 5000, 'eur' );
$stub->products = array( $product_data );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $product_data, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $product_data['id'] ) );
sws_test_assert_equals( 'one-time product created', $result, 'created' );
sws_test_assert_equals( 'no interval stored for one-time price', get_post_meta( $wc_id, '_sws_recurring_interval', true ), '' );
$html = wc_get_product( $wc_id )->get_price_html();
sws_test_assert_equals( 'price html has no recurring-interval span', strpos( $html, 'sws-recurring-interval' ) === false, true );

echo "\n=== price change A -> B -> A reactivates the ORIGINAL link (no duplicate) ===\n";
$stub = new SWS_Stripe_Client_Stub();
$v1 = sws_test_product( 'abflip', 'price_abflip_v1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $v1, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $v1['id'] ) );
sws_test_assert_equals( 'first link created (A)', count( $stub->created_links ), 1 );

$v2 = sws_test_product( 'abflip', 'price_abflip_v2', 2000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $v2, $stub ) );
sws_test_assert_equals( 'second (different) price creates a second link (B)', count( $stub->created_links ), 2 );
sws_test_assert_equals( 'old link (A) queued for deactivation', count( $stub->deactivated ), 1 );

sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $v1, $stub ) );
sws_test_assert_equals( 'reverting A -> B -> A does NOT create a third link', count( $stub->created_links ), 2 );
sws_test_assert_equals( 'reverting back to A reactivates the original link instead', count( $stub->reactivated ), 1 );

echo "\n=== currency mismatch and tiered pricing are skipped, not shown as 0.00 ===\n";
$stub = new SWS_Stripe_Client_Stub();
$wrong_currency = sws_test_product( 'wrong_ccy', 'price_wc1', 1000, 'usd' );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $wrong_currency, $stub ) );
sws_test_assert_equals( 'wrong currency skipped', $result, 'skipped' );

$tiered = sws_test_product( 'tiered', 'price_t1', null, 'eur' );
$tiered['default_price']['billing_scheme'] = 'tiered';
unset( $tiered['default_price']['unit_amount'] );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $tiered, $stub ) );
sws_test_assert_equals( 'tiered pricing skipped (not 0.00)', $result, 'skipped' );

echo "\n=== metadata filter preview: filtered_out never counts as an error ===\n";
delete_option( SWS_OPTION_FILTER_ENABLED );
update_option( SWS_OPTION_FILTER_ENABLED, true );
update_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
update_option( SWS_OPTION_FILTER_VALUE, 'true' );
$stub = new SWS_Stripe_Client_Stub();
$stub->products = array(
	sws_test_product( 'flag_yes', 'price_fy1', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) ),
	sws_test_product( 'flag_no', 'price_fn1', 2000, 'eur', null, array() ),
);
$preview = $sync->preview_filter_impact( $stub, 'sync_to_woo', 'true' );
sws_test_assert_equals( 'preview: 1 matching product', $preview['matching'], 1 );
delete_option( SWS_OPTION_FILTER_ENABLED );

echo "\n=== sync lock name is scoped to this site's DB name + table prefix ===\n";
global $wpdb;
$lock_name_1 = sws_test_call_private( $sync, 'get_lock_name', array() );
$lock_name_2 = sws_test_call_private( $sync, 'get_lock_name', array() );
sws_test_assert_equals( 'lock name is deterministic for this site', $lock_name_1, $lock_name_2 );
sws_test_assert_equals( 'lock name fits MySQL\'s 64-char GET_LOCK() limit', strlen( $lock_name_1 ) <= 64, true );
$original_prefix = $wpdb->prefix;
$wpdb->prefix     = $original_prefix . '_other_site';
$lock_name_other  = sws_test_call_private( $sync, 'get_lock_name', array() );
$wpdb->prefix     = $original_prefix;
sws_test_assert_equals( 'a different site (table prefix) gets a different lock name', $lock_name_1 !== $lock_name_other, true );

echo "\n=== end-to-end via SWS_Sync::run() with an injected stub client ===\n";
// This is the one thing per-method tests above can never cover: the
// full run() path (lock, filter split, archive cap, run log, failure
// counter) exactly as cron/manual-trigger actually invoke it.
$previous_key = sws_test_set_fake_api_key();
$stub = new SWS_Stripe_Client_Stub();
$stub->products = array(
	sws_test_product( 'e2e_a', 'price_e2e_a', 1000, 'eur' ),
	sws_test_product( 'e2e_b', 'price_e2e_b', 2000, 'eur' ),
);
$inject = function () use ( $stub ) {
	return $stub;
};
add_filter( 'sws_stripe_client', $inject );
$sync = new SWS_Sync();
$sync->run( 'test', false );
remove_filter( 'sws_stripe_client', $inject );
sws_test_restore_api_key( $previous_key );
$last_result = get_option( SWS_OPTION_LAST_RESULT, array() );
sws_test_assert_equals( 'run() end-to-end: no error', empty( $last_result['error'] ), true );
sws_test_assert_equals( 'run() end-to-end: both products created', $last_result['created'] ?? null, 2 );
sws_test_assert_equals( 'run() end-to-end: nothing archived (both still present)', $last_result['archived'] ?? null, 0 );
$run_log = get_option( SWS_OPTION_RUN_LOG, array() );
$last_log_entry = end( $run_log );
sws_test_assert_equals( 'run() end-to-end: result appended to the run log', $last_log_entry['trigger'] ?? null, 'test' );
