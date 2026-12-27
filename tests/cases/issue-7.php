<?php
/**
 * Issue #7: "Sync now"/"Dry run" always showed a green success notice,
 * even when the sync failed or was skipped. Fixed by: only 'success'
 * === $status renders as success; every other value (missing, NULL,
 * unknown string, lock_error) renders an error notice.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo "=== manual run notice reflects the ACTUAL result, not always success ===\n";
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
// Exercises the actual admin POST handler (not just the formatter) with
// a real nonce, a real admin user, a validly encrypted fake key (via
// the shared sws_test_set_fake_api_key() helper, so
// sws_get_stripe_api_key() actually returns a non-empty string instead
// of failing to decrypt a raw placeholder), and a stub Stripe client
// that fails via the sws_stripe_client filter -- captures what
// admin_notices actually echoes, the same code path a real "Sync now"
// click goes through.
$admin_id = 1; // the WP install's default admin user.
$previous_user = get_current_user_id();
wp_set_current_user( $admin_id );

$previous_key = sws_test_set_fake_api_key();

$_POST['sws_action']        = 'run_now';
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
// -- that hung the whole test run for minutes in an earlier version).
// We only want to capture the ONE notice sws_handle_manual_run() adds.
remove_all_actions( 'admin_notices' );
sws_handle_manual_run();
ob_start();
do_action( 'admin_notices' );
$notice_html = ob_get_clean();
remove_all_actions( 'admin_notices' );
remove_filter( 'sws_stripe_client', $inject_failure );
unset( $_POST['sws_action'], $_POST['sws_run_now_nonce'] );
wp_set_current_user( $previous_user );
sws_test_restore_api_key( $previous_key );

sws_test_assert_equals( 'handler-level: API error never shows notice-success', strpos( $notice_html, 'notice-success' ) === false, true );
sws_test_assert_equals( 'handler-level: API error shows notice-error', strpos( $notice_html, 'notice-error' ) !== false, true );
sws_test_assert_equals( 'handler-level: notice contains the actual simulated error (not just any error)', strpos( $notice_html, $simulated_error_message ) !== false, true );
