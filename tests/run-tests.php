<?php
/**
 * Lightweight regression tests for SWS_Sync, run via:
 *   wp eval-file tests/run-tests.php
 *
 * This file is the HARNESS ONLY: environment/safety guard, the Stripe
 * client stub, shared helper functions, option/key snapshot+restore,
 * test-product cleanup (including trash), and the loader that runs
 * every file under tests/cases/*.php. The actual test assertions live
 * in those files — one per fixed issue (tests/cases/issue-<N>.php),
 * plus general feature coverage not tied to a single issue in
 * tests/cases/phase1-core.php. Add a NEW issue-<N>.php file for a new
 * bug fix rather than appending to this one or to an existing case
 * file for an unrelated issue — keeps each PR's test diff isolated to
 * its own file and avoids every bug-fix PR touching the same lines of
 * one shared test script.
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
 * NOT a production site. Every test product uses a Stripe ID starting
 * with SWS_TEST_ID_PREFIX, and every option this suite touches
 * (including the API key, snapshotted/restored through its real
 * encrypted value, never an unencrypted placeholder) is snapshotted
 * before and restored after — even if an assertion fails or a PHP
 * error is thrown partway through — so running the suite twice in a
 * row gives the same result and never leaves test data or changed
 * settings behind in the shop. NEVER point this at a live shop or run
 * it with a real Stripe key — it creates and deletes real WooCommerce
 * products.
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
 * A fake but correctly-SHAPED Stripe secret key (passes
 * sws_is_valid_key_format()) used by any case file that needs a stored,
 * decryptable key present — e.g. to get past run()'s empty-key check
 * and reach the injected stub. Never a real key, never unencrypted:
 * callers must store it via SWS_Crypto::encrypt().
 */
const SWS_TEST_FAKE_KEY = 'sk_test_FAKEKEYFORAUTOMATEDTESTSONLY00000000000000000000';

/**
 * Sets the stored API key to SWS_TEST_FAKE_KEY (encrypted, as the real
 * settings form would store it) WITHOUT ever triggering the real
 * key-change auto-sync hook — that hook would otherwise fire a REAL
 * Stripe API call (with no filter in place yet) the moment the option
 * changes. Returns the previous raw option value (or false if it
 * didn't exist) so the caller can pass it to sws_test_restore_api_key().
 *
 * @return mixed
 */
function sws_test_set_fake_api_key() {
	$previous = get_option( SWS_OPTION_API_KEY, false );
	remove_action( 'add_option_sws_stripe_api_key', 'sws_run_sync_on_key_change' );
	remove_action( 'update_option_sws_stripe_api_key', 'sws_run_sync_on_key_change' );
	update_option( SWS_OPTION_API_KEY, SWS_Crypto::encrypt( SWS_TEST_FAKE_KEY ) );
	add_action( 'add_option_sws_stripe_api_key', 'sws_run_sync_on_key_change' );
	add_action( 'update_option_sws_stripe_api_key', 'sws_run_sync_on_key_change' );
	return $previous;
}

/**
 * @param mixed $previous Return value of sws_test_set_fake_api_key().
 */
function sws_test_restore_api_key( $previous ) {
	remove_action( 'add_option_sws_stripe_api_key', 'sws_run_sync_on_key_change' );
	remove_action( 'update_option_sws_stripe_api_key', 'sws_run_sync_on_key_change' );
	if ( false === $previous ) {
		delete_option( SWS_OPTION_API_KEY );
	} else {
		update_option( SWS_OPTION_API_KEY, $previous );
	}
	add_action( 'add_option_sws_stripe_api_key', 'sws_run_sync_on_key_change' );
	add_action( 'update_option_sws_stripe_api_key', 'sws_run_sync_on_key_change' );
}

/**
 * Every option this suite ever reads/writes, snapshotted before the run
 * and restored after — so a shop's real filter/alert/interval/API-key
 * settings are never left changed, and a failed/interrupted run doesn't
 * poison the next one either. Add a key here if a new case file
 * reads/writes a new option.
 */
function sws_test_snapshot_options() {
	$keys = array(
		SWS_OPTION_API_KEY,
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
		SWS_OPTION_ARCHIVE_CAP_BLOCKED,
		SWS_OPTION_FILTER_APPLIED,
	);
	global $wpdb;
	$snapshot = array();
	foreach ( $keys as $key ) {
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
	// The API key gets the hook-safe restore path (see
	// sws_test_restore_api_key()) so popping it back never fires a real
	// sync attempt; every other option is a plain get/set, no hooks of
	// consequence attached.
	if ( isset( $snapshot[ SWS_OPTION_API_KEY ] ) ) {
		$info = $snapshot[ SWS_OPTION_API_KEY ];
		sws_test_restore_api_key( $info['existed'] ? $info['value'] : false );
		unset( $snapshot[ SWS_OPTION_API_KEY ] );
	}
	foreach ( $snapshot as $key => $info ) {
		if ( $info['existed'] ) {
			update_option( $key, $info['value'] );
		} else {
			delete_option( $key );
		}
	}
}

/**
 * Deletes every WooCommerce product (ANY status — publish, draft,
 * private, pending, AND trash) whose Stripe product ID starts with
 * SWS_TEST_ID_PREFIX. Per review: WP_Query's post_status => 'any' does
 * NOT include 'trash' (a documented WordPress quirk), so a test product
 * left in the trash by an assertion survived previous cleanup runs —
 * explicitly listing every status, trash included, fixes that.
 */
function sws_test_delete_test_products() {
	$query = new WP_Query( array(
		'post_type'      => 'product',
		'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash', 'auto-draft', 'inherit' ),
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
		wp_delete_post( $post_id, true ); // true = force-delete, bypass trash entirely
	}
}

/**
 * Stripe IDs of every CURRENTLY PUBLISHED synced product that this
 * suite did NOT itself create (i.e. not using SWS_TEST_ID_PREFIX) --
 * READ-ONLY, ids only. Pass these into a "seen" array for any
 * archive-cap test so a real product already on the dev install is
 * never mistaken for "disappeared from Stripe" and swept into a
 * to_archive set. Deliberately does NOT construct any fake Stripe
 * product/price data for these -- a PREVIOUS version of this helper
 * did, and running one of those through the real upsert path
 * overwrote two real demo products' actual Payment Link metadata with
 * stub-generated fake IDs.
 *
 * @return string[]
 */
function sws_test_other_published_stripe_ids() {
	$query = new WP_Query( array(
		'post_type'      => 'product',
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_query'     => array(
			array(
				'key'     => '_sws_stripe_product_id',
				'compare' => 'EXISTS',
			),
		),
	) );
	$ids = array();
	foreach ( $query->posts as $post_id ) {
		$stripe_id = get_post_meta( $post_id, '_sws_stripe_product_id', true );
		if ( 0 !== strpos( $stripe_id, SWS_TEST_ID_PREFIX ) ) {
			$ids[] = $stripe_id;
		}
	}
	return $ids;
}

class SWS_Stripe_Client_Stub extends SWS_Stripe_Client {
	public $products = array();
	public $created_links = array();
	public $reactivated   = array();
	public $deactivated   = array();
	/** @var string[] Link IDs whose NEXT deactivate_payment_link() call should fail once. */
	public $fail_deactivate_once_for = array();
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
		$key = array_search( $link_id, $this->fail_deactivate_once_for, true );
		if ( false !== $key ) {
			unset( $this->fail_deactivate_once_for[ $key ] );
			return new WP_Error( 'stripe_error', "Simulated deactivation failure for {$link_id}." );
		}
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
 * Loads and runs every tests/cases/*.php file, in filename order. Each
 * file executes inside THIS function's scope (include()/require() share
 * the including scope's variables), so a case file can freely use
 * $sws_test_failures and the helpers above without re-requiring
 * anything, and can declare its own local $sync/$stub.
 *
 * Wrapped in try/finally by the bottom of this script so cleanup always
 * happens regardless of how a case file's assertions turn out.
 */
/**
 * Snapshot of every OTHER real published synced product's exact status
 * and archived-by-sync meta (never the test suite's own
 * SWS_TEST_ID_PREFIX products) -- taken once, before ANY test case
 * runs, and restored in the harness-level try/finally below no matter
 * which test fails or errors. A test that legitimately needs to
 * temporarily hide a real product (e.g. the zero-active-products
 * repro, which is inherently site-wide) can do so directly; it no
 * longer needs its own cleanup logic, since this single snapshot
 * covers the whole suite.
 *
 * @return array<int,array{post_status:string,archived_meta:string}>
 */
function sws_test_snapshot_other_published_products() {
	$query = new WP_Query( array(
		'post_type'      => 'product',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_query'     => array( array( 'key' => '_sws_stripe_product_id', 'compare' => 'EXISTS' ) ),
	) );
	$snapshot = array();
	foreach ( $query->posts as $post_id ) {
		$stripe_id = get_post_meta( $post_id, '_sws_stripe_product_id', true );
		if ( 0 !== strpos( $stripe_id, SWS_TEST_ID_PREFIX ) ) {
			$snapshot[ $post_id ] = array(
				'post_status'   => get_post_status( $post_id ),
				'archived_meta' => get_post_meta( $post_id, '_sws_archived_by_sync', true ),
			);
		}
	}
	return $snapshot;
}

function sws_test_restore_other_published_products( $snapshot ) {
	foreach ( $snapshot as $post_id => $data ) {
		if ( get_post_status( $post_id ) !== $data['post_status'] ) {
			wp_update_post( array( 'ID' => $post_id, 'post_status' => $data['post_status'] ) );
		}
		if ( '' === $data['archived_meta'] ) {
			delete_post_meta( $post_id, '_sws_archived_by_sync' );
		} else {
			update_post_meta( $post_id, '_sws_archived_by_sync', $data['archived_meta'] );
		}
	}
}

function sws_test_run_all() {
	global $sws_test_failures;
	$sws_test_failures = 0;

	$case_files = glob( __DIR__ . '/cases/*.php' );
	sort( $case_files );
	if ( empty( $case_files ) ) {
		echo "No test case files found under tests/cases/ — nothing to run.\n";
		return;
	}
	foreach ( $case_files as $case_file ) {
		echo "\n########## " . basename( $case_file ) . " ##########\n";
		require $case_file;
	}
}

$sws_test_option_snapshot = sws_test_snapshot_options();
$sws_test_other_products_snapshot = sws_test_snapshot_other_published_products();
// Force the metadata filter OFF for the duration of the suite,
// regardless of what the shop currently has configured -- every test
// product is created without sync_to_woo metadata, so a shop that has
// the filter turned ON would otherwise see its own test products
// filtered out and fail 3+ assertions for a reason that has nothing to
// do with the code under test. The snapshot above already restores
// the real setting afterward.
update_option( SWS_OPTION_FILTER_ENABLED, false );
try {
	sws_test_run_all();
} finally {
	sws_test_delete_test_products();
	sws_test_restore_other_published_products( $sws_test_other_products_snapshot );
	sws_test_restore_options( $sws_test_option_snapshot );
}

global $sws_test_failures;
echo "\n" . ( $sws_test_failures > 0 ? "{$sws_test_failures} FAILURE(S)\n" : "ALL TESTS PASSED\n" );
if ( $sws_test_failures > 0 ) {
	exit( 1 );
}
