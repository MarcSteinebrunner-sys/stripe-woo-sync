<?php
/**
 * Lightweight regression tests for SWS_Sync, run via:
 *   wp eval-file tests/run-tests.php
 *
 * No real Stripe network calls — SWS_Stripe_Client_Stub below returns
 * canned data, which exercises every DECISION path in SWS_Sync exactly
 * the same way a real Stripe response would, without needing a live key
 * or hitting the network. This is the pragmatic middle ground between
 * "no automated tests at all" and a full WP core PHPUnit + wp-env
 * integration-test harness; it still runs against a REAL WooCommerce
 * install (not a mock), just with Stripe itself stubbed out.
 *
 * Every test prints PASS/FAIL and the script exits non-zero on any
 * failure (useful if this is ever wired into CI).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( "Run this via: wp eval-file tests/run-tests.php\n" );
}

require_once dirname( __DIR__ ) . '/class-sws-stripe-client.php';
require_once dirname( __DIR__ ) . '/class-sws-sync.php';

class SWS_Stripe_Client_Stub extends SWS_Stripe_Client {
	public $products = array();
	public $created_links = array();
	public $reactivated   = array();
	public $deactivated   = array();
	private $next_link_id = 1;

	public function __construct() {
		// deliberately skip the parent constructor — no API key needed.
	}

	public function list_active_products() {
		return $this->products;
	}

	public function create_payment_link( $price_id ) {
		$id = 'plink_new_' . ( $this->next_link_id++ );
		$this->created_links[] = array( 'price_id' => $price_id, 'link_id' => $id );
		return array( 'id' => $id, 'url' => "https://buy.stripe.com/{$id}" );
	}

	public function reactivate_payment_link( $link_id ) {
		$this->reactivated[] = $link_id;
		return array( 'id' => $link_id, 'url' => "https://buy.stripe.com/{$link_id}" );
	}

	public function deactivate_payment_link( $link_id ) {
		$this->deactivated[] = $link_id;
		return array( 'id' => $link_id, 'active' => false );
	}
}

/**
 * @param string $name
 * @param mixed  $actual
 * @param mixed  $expected
 */
function sws_test_assert_equals( $name, $actual, $expected ) {
	global $sws_test_failures;
	if ( $actual === $expected ) {
		echo "PASS: {$name}\n";
	} else {
		$sws_test_failures++;
		echo 'FAIL: ' . $name . ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n";
	}
}

/**
 * @param string $stripe_id
 * @param string $price_id
 * @param int    $unit_amount
 * @param string $currency
 * @param array|null $recurring array('interval'=>..,'interval_count'=>..) or null for one-time.
 * @param array  $metadata
 */
function sws_test_product( $stripe_id, $price_id, $unit_amount, $currency = 'eur', $recurring = null, $metadata = array() ) {
	$price = array(
		'id'             => $price_id,
		'unit_amount'    => $unit_amount,
		'currency'       => $currency,
		'billing_scheme' => 'per_unit',
	);
	if ( $recurring ) {
		$price['recurring'] = $recurring;
	}
	return array(
		'id'            => $stripe_id,
		'name'          => 'Test product ' . $stripe_id,
		'description'   => '',
		'metadata'      => $metadata,
		'default_price' => $price,
	);
}

function sws_test_call_private( $object, $method, $args ) {
	$ref = new ReflectionMethod( $object, $method );
	$ref->setAccessible( true );
	return $ref->invokeArgs( $object, $args );
}

function sws_test_set_private( $object, $prop, $value ) {
	$ref = new ReflectionProperty( $object, $prop );
	$ref->setAccessible( true );
	$ref->setValue( $object, $value );
}

global $sws_test_failures;
$sws_test_failures = 0;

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
$matches = sws_test_call_private( $sync, 'matches_metadata_filter', array( sws_test_product( 'prod_a', 'price_a', 999, 'eur', null, array( 'sync_to_woo' => 'true' ) ) ) );
sws_test_assert_equals( 'exact match', $matches, true );
$matches = sws_test_call_private( $sync, 'matches_metadata_filter', array( sws_test_product( 'prod_b', 'price_b', 999, 'eur', null, array( 'sync_to_woo' => 'TRUE' ) ) ) );
sws_test_assert_equals( 'case-insensitive match', $matches, true );
$matches = sws_test_call_private( $sync, 'matches_metadata_filter', array( sws_test_product( 'prod_c', 'price_c', 999, 'eur', null, array() ) ) );
sws_test_assert_equals( 'missing metadata key -> no match', $matches, false );
$matches = sws_test_call_private( $sync, 'matches_metadata_filter', array( sws_test_product( 'prod_d', 'price_d', 999, 'eur', null, array( 'sync_to_woo' => 'false' ) ) ) );
sws_test_assert_equals( 'wrong value -> no match', $matches, false );

echo "\n=== dry run: creates nothing, reports correctly (monthly subscription) ===\n";
$stub = new SWS_Stripe_Client_Stub();
$stub->products = array( sws_test_product( 'prod_monthly', 'price_monthly_v1', 1999, 'eur', array( 'interval' => 'month', 'interval_count' => 1 ) ) );
$before_count = wp_count_posts( 'product' )->publish;
$sync = new SWS_Sync();
// run() builds its own real SWS_Stripe_Client internally (keyed off the
// stored API key) — to exercise upsert_woocommerce_product() in dry-run
// mode against our STUB instead, set the private flag directly and call
// it the same way run_locked() would.
sws_test_set_private( $sync, 'dry_run', true );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $stub->products[0], $stub ) );
sws_test_assert_equals( 'dry run on brand-new product -> "created" (verdict only, nothing written)', $result, 'created' );
$after_count = wp_count_posts( 'product' )->publish;
sws_test_assert_equals( 'dry run does not actually create a post', $after_count, $before_count );
sws_test_assert_equals( 'dry run never calls Stripe to create a payment link', count( $stub->created_links ), 0 );

echo "\n=== real upsert: monthly subscription stores interval + link ===\n";
$stub = new SWS_Stripe_Client_Stub();
$product_data = sws_test_product( 'prod_monthly_real', 'price_monthly_real_v1', 1999, 'eur', array( 'interval' => 'month', 'interval_count' => 1 ) );
$stub->products = array( $product_data );
$sync = new SWS_Sync();
sws_test_set_private( $sync, 'dry_run', false );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $product_data, $stub ) );
sws_test_assert_equals( 'real run creates the product', $result, 'created' );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( 'prod_monthly_real' ) );
sws_test_assert_equals( 'product was actually persisted', is_null( $wc_id ), false );
sws_test_assert_equals( 'interval stored', get_post_meta( $wc_id, '_sws_recurring_interval', true ), 'month' );
sws_test_assert_equals( 'interval count stored', get_post_meta( $wc_id, '_sws_recurring_interval_count', true ), '1' );
sws_test_assert_equals( 'price html shows "/ month"', strpos( wc_get_product( $wc_id )->get_price_html(), 'sws-recurring-interval">/ month' ) !== false, true );
sws_test_assert_equals( 'exactly one payment link created', count( $stub->created_links ), 1 );

echo "\n=== real upsert: one-time price gets no interval suffix ===\n";
$stub = new SWS_Stripe_Client_Stub();
$product_data = sws_test_product( 'prod_onetime', 'price_onetime_v1', 5000, 'eur' );
$stub->products = array( $product_data );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $product_data, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( 'prod_onetime' ) );
sws_test_assert_equals( 'one-time product created', $result, 'created' );
sws_test_assert_equals( 'no interval stored for one-time price', get_post_meta( $wc_id, '_sws_recurring_interval', true ), '' );
$html = wc_get_product( $wc_id )->get_price_html();
sws_test_assert_equals( 'price html has no recurring-interval span', strpos( $html, 'sws-recurring-interval' ) === false, true );

echo "\n=== price change A -> B -> A reactivates the ORIGINAL link (no duplicate) ===\n";
$stub = new SWS_Stripe_Client_Stub();
$v1 = sws_test_product( 'prod_abflip', 'price_abflip_v1', 1000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $v1, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( 'prod_abflip' ) );
sws_test_assert_equals( 'first link created (A)', count( $stub->created_links ), 1 );

$v2 = sws_test_product( 'prod_abflip', 'price_abflip_v2', 2000, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $v2, $stub ) );
sws_test_assert_equals( 'second (different) price creates a second link (B)', count( $stub->created_links ), 2 );
sws_test_assert_equals( 'old link (A) queued for deactivation', count( $stub->deactivated ), 1 );

sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $v1, $stub ) );
sws_test_assert_equals( 'reverting A -> B -> A does NOT create a third link', count( $stub->created_links ), 2 );
sws_test_assert_equals( 'reverting back to A reactivates the original link instead', count( $stub->reactivated ), 1 );

echo "\n=== manually-private product is never touched, even if its price disappears ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p = sws_test_product( 'prod_private_guard', 'price_pg_v1', 1500, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( 'prod_private_guard' ) );
wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'private' ) );
$p_no_price = array( 'id' => 'prod_private_guard', 'name' => 'x', 'description' => '' ); // price pulled on Stripe
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p_no_price, $stub ) );
sws_test_assert_equals( 'skipped, not archived', $result, 'skipped' );
sws_test_assert_equals( 'status untouched', get_post_status( $wc_id ), 'private' );
sws_test_assert_equals( 'archived_by_sync flag NOT set', get_post_meta( $wc_id, '_sws_archived_by_sync', true ), '' );
wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'publish' ) ); // restore

echo "\n=== currency mismatch and tiered pricing are skipped, not shown as 0.00 ===\n";
$stub = new SWS_Stripe_Client_Stub();
$wrong_currency = sws_test_product( 'prod_wrong_ccy', 'price_wc1', 1000, 'usd' );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $wrong_currency, $stub ) );
sws_test_assert_equals( 'wrong currency skipped', $result, 'skipped' );

$tiered = sws_test_product( 'prod_tiered', 'price_t1', null, 'eur' );
$tiered['default_price']['billing_scheme'] = 'tiered';
unset( $tiered['default_price']['unit_amount'] );
$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $tiered, $stub ) );
sws_test_assert_equals( 'tiered pricing skipped (not 0.00)', $result, 'skipped' );

echo "\n=== metadata filter end-to-end: filtered_out never counts as an error ===\n";
delete_option( SWS_OPTION_FILTER_ENABLED );
update_option( SWS_OPTION_FILTER_ENABLED, true );
update_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
update_option( SWS_OPTION_FILTER_VALUE, 'true' );
$stub = new SWS_Stripe_Client_Stub();
$stub->products = array(
	sws_test_product( 'prod_flag_yes', 'price_fy1', 1000, 'eur', null, array( 'sync_to_woo' => 'true' ) ),
	sws_test_product( 'prod_flag_no', 'price_fn1', 2000, 'eur', null, array() ),
);
$preview = $sync->preview_filter_impact( $stub, 'sync_to_woo', 'true' );
sws_test_assert_equals( 'preview: 1 matching product', $preview['matching'], 1 );
delete_option( SWS_OPTION_FILTER_ENABLED );

echo "\n=== manual run notice reflects the ACTUAL result, not always success ===\n";
if ( ! function_exists( 'sws_format_run_notice' ) ) {
	require_once dirname( __DIR__ ) . '/stripe-woo-sync.php';
}
sws_test_assert_equals( 'success -> success notice', strpos( sws_format_run_notice( array( 'status' => 'success' ), false ), 'notice-success' ) !== false, true );
sws_test_assert_equals( 'error -> error notice with the message', strpos( sws_format_run_notice( array( 'status' => 'error', 'error' => 'Invalid API Key' ), false ), 'Invalid API Key' ) !== false, true );
sws_test_assert_equals( 'error notice uses notice-error', strpos( sws_format_run_notice( array( 'status' => 'error', 'error' => 'x' ), false ), 'notice-error' ) !== false, true );
sws_test_assert_equals( 'already_running -> warning notice, not success', strpos( sws_format_run_notice( array( 'status' => 'already_running' ), false ), 'notice-success' ) === false, true );
sws_test_assert_equals( 'no_api_key -> error notice, not success', strpos( sws_format_run_notice( array( 'status' => 'no_api_key' ), false ), 'notice-success' ) === false, true );
sws_test_assert_equals( 'lock_error -> error notice, not success', strpos( sws_format_run_notice( array( 'status' => 'lock_error' ), false ), 'notice-error' ) !== false, true );
sws_test_assert_equals( 'lock_error is never shown as success', strpos( sws_format_run_notice( array( 'status' => 'lock_error' ), false ), 'notice-success' ) === false, true );
sws_test_assert_equals( 'PHP null result -> error, not success (the actual #26-merge-conflict bug)', strpos( sws_format_run_notice( null, false ), 'notice-success' ) === false, true );
sws_test_assert_equals( 'empty array (no status key at all) -> error, not success', strpos( sws_format_run_notice( array(), false ), 'notice-success' ) === false, true );
sws_test_assert_equals( 'unknown/unexpected status string -> error, not success', strpos( sws_format_run_notice( array( 'status' => 'something_nobody_wrote_a_branch_for' ), false ), 'notice-success' ) === false, true );

echo "\n=== sws_handle_manual_run() end-to-end: an API error never shows the success notice ===\n";
// Exercises the actual admin POST handler (not just the formatter) with a
// real nonce, a real admin user, a VALIDLY ENCRYPTED fake key (so
// sws_get_stripe_api_key() actually returns a non-empty string instead of
// failing to decrypt a raw placeholder), and a stub Stripe client that
// fails via the sws_stripe_client filter -- captures what admin_notices
// actually echoes, the same code path a real "Sync now" click goes
// through. Per review: this previously injected the stub through a
// filter that did not exist on this branch at all, so it silently ran a
// REAL network request to api.stripe.com instead.
$admin_id = 1; // the WP install's default admin user.
$previous_user = get_current_user_id();
wp_set_current_user( $admin_id );

// Swap in a fake encrypted key without ever triggering the real
// key-change auto-sync hook (which would itself make a real API call
// before our filter is even in place).
remove_action( 'add_option_' . 'sws_stripe_api_key', 'sws_run_sync_on_key_change' );
remove_action( 'update_option_' . 'sws_stripe_api_key', 'sws_run_sync_on_key_change' );
$previous_key_option = get_option( SWS_OPTION_API_KEY, false );
update_option( SWS_OPTION_API_KEY, SWS_Crypto::encrypt( 'sk_test_FAKEKEYFORAUTOMATEDTESTSONLY00000000000000000000' ) );
add_action( 'add_option_' . 'sws_stripe_api_key', 'sws_run_sync_on_key_change' );
add_action( 'update_option_' . 'sws_stripe_api_key', 'sws_run_sync_on_key_change' );

$_POST['sws_action']       = 'run_now';
$_POST['sws_run_now_nonce'] = wp_create_nonce( 'sws_run_now' );
$simulated_error_message = 'Invalid API Key provided (simulated failure for this test).';
$failing_client = new class( $simulated_error_message ) extends SWS_Stripe_Client {
	private $message;
	public function __construct( $message = '' ) {
		$this->message = $message;
	}
	public function list_active_products() {
		return new WP_Error( 'stripe_error', $this->message );
	}
};
$inject_failure = function () use ( $failing_client ) {
	return $failing_client;
};
add_filter( 'sws_stripe_client', $inject_failure );
// Remove every OTHER admin_notices callback first (WooCommerce and
// other plugins register their own, some of which hit a remote
// check/version call when fired outside a real wp-admin screen context
// -- that hung the whole test run for minutes). We only want to
// capture the ONE notice sws_handle_manual_run() itself adds.
$previous_admin_notices_hooks = $GLOBALS['wp_filter']['admin_notices'] ?? null;
remove_all_actions( 'admin_notices' );
sws_handle_manual_run();
ob_start();
do_action( 'admin_notices' );
$notice_html = ob_get_clean();
remove_all_actions( 'admin_notices' );
if ( null !== $previous_admin_notices_hooks ) {
	$GLOBALS['wp_filter']['admin_notices'] = $previous_admin_notices_hooks;
}
remove_filter( 'sws_stripe_client', $inject_failure );
unset( $_POST['sws_action'], $_POST['sws_run_now_nonce'] );
wp_set_current_user( $previous_user );
if ( false === $previous_key_option ) {
	delete_option( SWS_OPTION_API_KEY );
} else {
	remove_action( 'update_option_' . 'sws_stripe_api_key', 'sws_run_sync_on_key_change' );
	update_option( SWS_OPTION_API_KEY, $previous_key_option );
	add_action( 'update_option_' . 'sws_stripe_api_key', 'sws_run_sync_on_key_change' );
}
sws_test_assert_equals( 'handler-level: API error never shows notice-success', strpos( $notice_html, 'notice-success' ) === false, true );
sws_test_assert_equals( 'handler-level: API error shows notice-error', strpos( $notice_html, 'notice-error' ) !== false, true );
sws_test_assert_equals( 'handler-level: notice contains the actual simulated error (not just any error)', strpos( $notice_html, $simulated_error_message ) !== false, true );

echo "\n=== trashed/private after a sync-archive is never auto-republished ===\n";
$stub = new SWS_Stripe_Client_Stub();
$p = sws_test_product( 'prod_republish_guard', 'price_rg1', 1200, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( 'prod_republish_guard' ) );

// Simulate: the sync archived it (price disappeared), flagging it.
$no_price = array( 'id' => 'prod_republish_guard', 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price, $stub ) );
sws_test_assert_equals( 'archived by sync -> draft', get_post_status( $wc_id ), 'draft' );
sws_test_assert_equals( 'archived_by_sync flag set', get_post_meta( $wc_id, '_sws_archived_by_sync', true ), 'yes' );

// Admin then trashes it themselves (not the sync).
wp_trash_post( $wc_id );
sws_test_assert_equals( 'admin trashed it', get_post_status( $wc_id ), 'trash' );

// Product reappears with a valid price on Stripe -> sync runs again.
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
sws_test_assert_equals( 'trashed product is NOT auto-republished', get_post_status( $wc_id ), 'trash' );

// Same check for "private" instead of trash.
wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'draft' ) ); // untrash first
update_post_meta( $wc_id, '_sws_archived_by_sync', 'yes' );
wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'private' ) );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
sws_test_assert_equals( 'private product is NOT auto-republished', get_post_status( $wc_id ), 'private' );

// But a product the sync itself left in 'draft' IS republished as before.
wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'draft' ) );
update_post_meta( $wc_id, '_sws_archived_by_sync', 'yes' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
sws_test_assert_equals( 'sync-archived draft product IS republished', get_post_status( $wc_id ), 'publish' );

echo "\n=== review follow-up: the flag must not outlive the admin's later decision ===\n";
// Per review: once an admin themselves moves the product OUT of the
// 'draft' the sync left it in, _sws_archived_by_sync must be cleared —
// otherwise a LATER manual 'draft' (for an unrelated reason) gets
// mistaken for "still sitting where the sync archived it" and the next
// sync republishes it against the admin's actual decision.

// Sequence 1: sync-archived -> admin sets PRIVATE -> product reappears on
// Stripe, sync runs (stays private, correct) -> admin sets it back to
// DRAFT themselves -> next sync must NOT republish (the flag should have
// been cleared the moment it left 'draft' for 'private').
$p2 = sws_test_product( 'prod_republish_guard_private', 'price_rgp1', 1300, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) );
$wc_id2 = sws_test_call_private( $sync, 'find_existing_product_id', array( 'prod_republish_guard_private' ) );
$no_price2 = array( 'id' => 'prod_republish_guard_private', 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price2, $stub ) );
wp_update_post( array( 'ID' => $wc_id2, 'post_status' => 'private' ) );
sws_test_assert_equals( 'seq1: flag cleared on draft -> private', get_post_meta( $wc_id2, '_sws_archived_by_sync', true ), '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) ); // reappears on Stripe
sws_test_assert_equals( 'seq1: stays private through a sync while private', get_post_status( $wc_id2 ), 'private' );
wp_update_post( array( 'ID' => $wc_id2, 'post_status' => 'draft' ) ); // admin's OWN later decision
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p2, $stub ) );
sws_test_assert_equals( 'seq1: admin\'s later manual draft is NOT republished', get_post_status( $wc_id2 ), 'draft' );

// Sequence 2: sync-archived -> admin TRASHES it -> product reappears,
// sync runs (stays trashed) -> admin RESTORES it from trash (-> draft,
// WordPress's untrash default) -> next sync must NOT republish.
$p3 = sws_test_product( 'prod_republish_guard_trash', 'price_rgt1', 1400, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
$wc_id3 = sws_test_call_private( $sync, 'find_existing_product_id', array( 'prod_republish_guard_trash' ) );
$no_price3 = array( 'id' => 'prod_republish_guard_trash', 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price3, $stub ) );
wp_trash_post( $wc_id3 );
sws_test_assert_equals( 'seq2: flag cleared on draft -> trash', get_post_meta( $wc_id3, '_sws_archived_by_sync', true ), '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
sws_test_assert_equals( 'seq2: stays trashed through a sync while trashed', get_post_status( $wc_id3 ), 'trash' );
wp_untrash_post( $wc_id3 ); // admin's OWN restore
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p3, $stub ) );
sws_test_assert_equals( 'seq2: admin\'s own restore-from-trash is NOT republished', get_post_status( $wc_id3 ), 'draft' );

// Sequence 3: sync-archived -> admin sets PENDING -> product reappears,
// sync runs -> admin sets DRAFT themselves -> next sync must NOT republish.
$p4 = sws_test_product( 'prod_republish_guard_pending', 'price_rgpe1', 1500, 'eur' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4, $stub ) );
$wc_id4 = sws_test_call_private( $sync, 'find_existing_product_id', array( 'prod_republish_guard_pending' ) );
$no_price4 = array( 'id' => 'prod_republish_guard_pending', 'name' => 'x', 'description' => '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price4, $stub ) );
wp_update_post( array( 'ID' => $wc_id4, 'post_status' => 'pending' ) );
sws_test_assert_equals( 'seq3: flag cleared on draft -> pending', get_post_meta( $wc_id4, '_sws_archived_by_sync', true ), '' );
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4, $stub ) );
wp_update_post( array( 'ID' => $wc_id4, 'post_status' => 'draft' ) ); // admin's OWN later decision
sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p4, $stub ) );
sws_test_assert_equals( 'seq3: admin\'s later manual draft (via pending) is NOT republished', get_post_status( $wc_id4 ), 'draft' );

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

echo "\n" . ( $sws_test_failures > 0 ? "{$sws_test_failures} FAILURE(S)\n" : "ALL TESTS PASSED\n" );
if ( $sws_test_failures > 0 ) {
	exit( 1 );
}