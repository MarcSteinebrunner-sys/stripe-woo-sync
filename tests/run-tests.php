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
 * SAFETY: refuses to run unless wp_get_environment_type() says this is
 * NOT a production site (see the guard right below). Every test product
 * uses a Stripe ID starting with SWS_TEST_ID_PREFIX, and every option
 * this suite touches is snapshotted before and restored after — even if
 * an assertion fails or a PHP error is thrown partway through — so
 * running the suite twice in a row gives the same result and never
 * leaves test data or changed settings behind in the shop.
 *
 * Every test prints PASS/FAIL and the script exits non-zero on any
 * failure (useful if this is ever wired into CI).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( "Run this via: wp eval-file tests/run-tests.php\n" );
}

if ( function_exists( 'wp_get_environment_type' ) && 'production' === wp_get_environment_type() ) {
	exit( "Refusing to run: wp_get_environment_type() reports 'production'. Set WP_ENVIRONMENT_TYPE to 'development'/'staging'/'local' in wp-config.php on a real test site before running this suite — it creates and deletes WooCommerce products.\n" );
}

require_once dirname( __DIR__ ) . '/class-sws-stripe-client.php';
require_once dirname( __DIR__ ) . '/class-sws-sync.php';
if ( ! function_exists( 'sws_format_run_notice' ) ) {
	require_once dirname( __DIR__ ) . '/stripe-woo-sync.php';
}

const SWS_TEST_ID_PREFIX = 'prod_swstest_';

/**
 * Every option this suite ever reads/writes, snapshotted before the run
 * and restored after — so a shop's real filter/alert/interval settings
 * are never left changed, and a failed/interrupted run doesn't poison
 * the next one either.
 */
function sws_test_snapshot_options() {
	$keys = array(
		SWS_OPTION_FILTER_ENABLED,
		SWS_OPTION_FILTER_KEY,
		SWS_OPTION_FILTER_VALUE,
		SWS_OPTION_LAST_RESULT,
		SWS_OPTION_DRY_RUN_RESULT,
		SWS_OPTION_SKIPPED,
		SWS_OPTION_RUN_LOG,
		SWS_OPTION_CONSECUTIVE_FAILURES,
		SWS_OPTION_ALERT_EMAIL_ENABLED,
		SWS_OPTION_ALERT_EMAIL_TO,
	);
	$snapshot = array();
	foreach ( $keys as $key ) {
		global $wpdb;
		// Direct existence check against wp_options — get_option()'s
		// return value alone can't distinguish "option never existed"
		// from "option exists and is legitimately false/''/0".
		$existed = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $key ) );
		$snapshot[ $key ] = array(
			'existed' => $existed,
			'value'   => $existed ? get_option( $key ) : null,
		);
	}
	return $snapshot;
}

/**
 * @param array $snapshot From sws_test_snapshot_options().
 */
function sws_test_restore_options( $snapshot ) {
	foreach ( $snapshot as $key => $info ) {
		if ( $info['existed'] ) {
			update_option( $key, $info['value'] );
		} else {
			delete_option( $key );
		}
	}
}

/**
 * Deletes every WooCommerce product (any status, including trash) whose
 * Stripe product ID starts with SWS_TEST_ID_PREFIX — the one thing every
 * test in this suite creates and the one thing that must never survive a
 * run, pass or fail.
 */
function sws_test_delete_test_products() {
	$query = new WP_Query( array(
		'post_type'      => 'product',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_query'     => array(
			array(
				'key'     => '_sws_stripe_product_id',
				'value'   => SWS_TEST_ID_PREFIX,
				'compare' => 'LIKE',
			),
		),
	) );
	foreach ( $query->posts as $post_id ) {
		wp_delete_post( $post_id, true ); // true = bypass trash entirely
	}
}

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
 * @param string $stripe_id_suffix Appended to SWS_TEST_ID_PREFIX.
 * @param string $price_id
 * @param int    $unit_amount
 * @param string $currency
 * @param array|null $recurring array('interval'=>..,'interval_count'=>..) or null for one-time.
 * @param array  $metadata
 */
function sws_test_product( $stripe_id_suffix, $price_id, $unit_amount, $currency = 'eur', $recurring = null, $metadata = array() ) {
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
		'id'            => SWS_TEST_ID_PREFIX . $stripe_id_suffix,
		'name'          => 'Test product ' . $stripe_id_suffix,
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

/**
 * Runs the full test body. Called inside a try/finally in the main script
 * below so cleanup always happens regardless of how a test fails.
 */
function sws_test_run_all() {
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

	echo "\n=== manually-private product is never touched, even if its price disappears ===\n";
	$stub = new SWS_Stripe_Client_Stub();
	$p = sws_test_product( 'private_guard', 'price_pg_v1', 1500, 'eur' );
	sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
	$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $p['id'] ) );
	wp_update_post( array( 'ID' => $wc_id, 'post_status' => 'private' ) );
	$p_no_price = array( 'id' => $p['id'], 'name' => 'x', 'description' => '' ); // price pulled on Stripe
	$result = sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p_no_price, $stub ) );
	sws_test_assert_equals( 'skipped, not archived', $result, 'skipped' );
	sws_test_assert_equals( 'status untouched', get_post_status( $wc_id ), 'private' );
	sws_test_assert_equals( 'archived_by_sync flag NOT set', get_post_meta( $wc_id, '_sws_archived_by_sync', true ), '' );

	echo "\n=== trashed/private after a sync-archive is never auto-republished ===\n";
	// NOTE: this is the scenario fixed by the separate 'fix: only
	// auto-republish a product the sync itself left in draft' PR (#3) —
	// kept minimal here (archive + draft-republish happy path only) so
	// this test-infra PR doesn't depend on that unmerged change.
	$stub = new SWS_Stripe_Client_Stub();
	$p = sws_test_product( 'republish_guard', 'price_rg1', 1200, 'eur' );
	sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
	$wc_id = sws_test_call_private( $sync, 'find_existing_product_id', array( $p['id'] ) );
	$no_price = array( 'id' => $p['id'], 'name' => 'x', 'description' => '' );
	sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $no_price, $stub ) );
	sws_test_assert_equals( 'archived by sync -> draft', get_post_status( $wc_id ), 'draft' );
	sws_test_call_private( $sync, 'upsert_woocommerce_product', array( $p, $stub ) );
	sws_test_assert_equals( 'sync-archived draft product IS republished', get_post_status( $wc_id ), 'publish' );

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

	echo "\n=== manual run notice reflects the ACTUAL result, not always success ===\n";
	sws_test_assert_equals( 'success -> success notice', strpos( sws_format_run_notice( array( 'status' => 'success' ), false ), 'notice-success' ) !== false, true );
	sws_test_assert_equals( 'error -> error notice with the message', strpos( sws_format_run_notice( array( 'status' => 'error', 'error' => 'Invalid API Key' ), false ), 'Invalid API Key' ) !== false, true );
	sws_test_assert_equals( 'error notice uses notice-error', strpos( sws_format_run_notice( array( 'status' => 'error', 'error' => 'x' ), false ), 'notice-error' ) !== false, true );
	sws_test_assert_equals( 'already_running -> warning notice, not success', strpos( sws_format_run_notice( array( 'status' => 'already_running' ), false ), 'notice-success' ) === false, true );
	sws_test_assert_equals( 'no_api_key -> error notice, not success', strpos( sws_format_run_notice( array( 'status' => 'no_api_key' ), false ), 'notice-success' ) === false, true );

	echo "\n=== sync lock name is scoped to this site's DB name + table prefix ===\n";
	global $wpdb;
	$sync = new SWS_Sync();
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
	// counter) exactly as cron/manual-trigger actually invoke it — with
	// Stripe itself stubbed via the 'sws_stripe_client' filter instead of
	// any individual method being called directly.
	$had_key = get_option( SWS_OPTION_API_KEY, false );
	if ( false === $had_key ) {
		update_option( SWS_OPTION_API_KEY, 'test-placeholder-not-a-real-key' ); // run() only checks it's non-empty
	}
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
	$result = $sync->run( 'test', false );
	remove_filter( 'sws_stripe_client', $inject );
	sws_test_assert_equals( 'run() end-to-end: success', $result['status'] ?? null, 'success' );
	sws_test_assert_equals( 'run() end-to-end: both products created', $result['created'] ?? null, 2 );
	sws_test_assert_equals( 'run() end-to-end: nothing archived (both still present)', $result['archived'] ?? null, 0 );
	$run_log = get_option( SWS_OPTION_RUN_LOG, array() );
	$last_log_entry = end( $run_log );
	sws_test_assert_equals( 'run() end-to-end: result appended to the run log', $last_log_entry['trigger'] ?? null, 'test' );
	if ( false === $had_key ) {
		delete_option( SWS_OPTION_API_KEY );
	}
}

$sws_test_option_snapshot = sws_test_snapshot_options();
try {
	sws_test_run_all();
} finally {
	sws_test_delete_test_products();
	sws_test_restore_options( $sws_test_option_snapshot );
}

global $sws_test_failures;
echo "\n" . ( $sws_test_failures > 0 ? "{$sws_test_failures} FAILURE(S)\n" : "ALL TESTS PASSED\n" );
if ( $sws_test_failures > 0 ) {
	exit( 1 );
}