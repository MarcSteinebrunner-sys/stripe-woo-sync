<?php
/**
 * Plugin Name:     Stripe WooCommerce Sync
 * Plugin URI:      https://github.com/MarcSteinebrunner-sys/stripe-woo-sync
 * Description:     Syncs products from Stripe into WooCommerce (scheduled via WP-Cron).
 * Author:          Marc Steinebrunner
 * Author URI:      YOUR SITE HERE
 * Text Domain:     stripe-woo-sync
 * Domain Path:     /languages
 * Version:         0.3.0
 * Requires PHP:    7.4
 * Requires Plugins: woocommerce
 * Update URI:      false
 *
 * @package         Stripe_Woo_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'SWS_CRON_HOOK', 'sws_run_stripe_sync' );
define( 'SWS_OPTION_API_KEY', 'sws_stripe_api_key' );
define( 'SWS_OPTION_INTERVAL', 'sws_sync_interval' ); // hourly | twicedaily | daily
define( 'SWS_OPTION_LAST_RESULT', 'sws_last_sync_result' );
define( 'SWS_OPTION_DRY_RUN_RESULT', 'sws_dry_run_result' );
define( 'SWS_OPTION_SKIPPED', 'sws_last_skipped_products' );
define( 'SWS_OPTION_FILTER_ENABLED', 'sws_filter_enabled' );
define( 'SWS_OPTION_FILTER_KEY', 'sws_filter_meta_key' );
define( 'SWS_OPTION_FILTER_VALUE', 'sws_filter_meta_value' );
define( 'SWS_OPTION_RUN_LOG', 'sws_run_log' );
define( 'SWS_OPTION_CONSECUTIVE_FAILURES', 'sws_consecutive_failures' );
define( 'SWS_OPTION_ALERT_EMAIL_ENABLED', 'sws_alert_email_enabled' );
define( 'SWS_OPTION_ALERT_EMAIL_TO', 'sws_alert_email_to' );
define( 'SWS_OPTION_ARCHIVE_CAP_BLOCKED', 'sws_archive_cap_blocked' );
define( 'SWS_OPTION_FILTER_APPLIED', 'sws_filter_applied' );

/**
 * Stable, order-independent hash of a set of IDs. Used to verify that
 * the product set a form submits matches exactly the set the admin
 * confirmed when the page rendered -- for both the Filter tab's "Apply
 * filter now" (issue #21) and the Sync tab's "Archive anyway" (issue
 * #33), the admin's confirmation is only valid for the EXACT list they
 * saw, not whatever happens to be stored/true by the time the request
 * is handled (which a cron run can have changed in between).
 *
 * @param array $ids
 * @return string sha1 hex digest
 */
function sws_confirm_hash( array $ids ) {
	$ids = array_map( 'strval', $ids );
	sort( $ids );
	return sha1( implode( ',', $ids ) );
}

require_once __DIR__ . '/class-sws-crypto.php';
require_once __DIR__ . '/class-sws-sync.php';

/**
 * Activation: schedule the recurring sync event if not already scheduled.
 */
function sws_activate() {
	$interval = get_option( SWS_OPTION_INTERVAL, 'hourly' );
	if ( empty( $interval ) ) {
		$interval = 'hourly'; // guards against an empty value left over from an older plugin version
	}
	if ( ! wp_next_scheduled( SWS_CRON_HOOK ) ) {
		wp_schedule_event( time(), $interval, SWS_CRON_HOOK );
	}
}
register_activation_hook( __FILE__, 'sws_activate' );

/**
 * Deactivation: clear the scheduled event so it doesn't keep firing.
 */
function sws_deactivate() {
	$timestamp = wp_next_scheduled( SWS_CRON_HOOK );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, SWS_CRON_HOOK );
	}
}
register_deactivation_hook( __FILE__, 'sws_deactivate' );

/**
 * The actual cron callback — delegates to the sync class. Always a real
 * (non-dry) run with trigger='cron'.
 */
function sws_run_sync_callback() {
	$sync = new SWS_Sync();
	$sync->run( 'cron', false );
}
add_action( SWS_CRON_HOOK, 'sws_run_sync_callback' );

/**
 * Re-schedule the cron event whenever the interval setting actually
 * changes — previously only the activation hook ever scheduled it, so
 * changing "Hourly" to "Daily" in the UI had no real effect until the
 * plugin was deactivated and reactivated.
 */
function sws_reschedule_cron() {
	$timestamp = wp_next_scheduled( SWS_CRON_HOOK );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, SWS_CRON_HOOK );
	}
	$interval = get_option( SWS_OPTION_INTERVAL, 'hourly' );
	if ( empty( $interval ) ) {
		$interval = 'hourly';
	}
	wp_schedule_event( time(), $interval, SWS_CRON_HOOK );
}
add_action( 'add_option_' . 'sws_sync_interval', 'sws_reschedule_cron' );
add_action( 'update_option_' . 'sws_sync_interval', 'sws_reschedule_cron' );

/**
 * Settings page under WooCommerce > Stripe Sync so the API key doesn't
 * have to be hardcoded.
 */
function sws_register_settings_page() {
	add_submenu_page(
		'woocommerce',
		'Stripe Sync',
		'Stripe Sync',
		'manage_woocommerce',
		'sws-settings',
		'sws_render_settings_page'
	);
}
add_action( 'admin_menu', 'sws_register_settings_page' );

/**
 * A SEPARATE settings group per form/tab — a single shared group across
 * two tabs previously meant that saving on ONE tab's form (which only
 * POSTs that tab's own field) made WordPress's options.php treat the
 * OTHER tab's registered option as "not submitted" and reset it to an
 * empty string. Each <form> now only ever touches the option(s) it
 * actually renders.
 */
function sws_register_settings() {
	register_setting( 'sws_connection_group', SWS_OPTION_API_KEY, array(
		'sanitize_callback' => 'sws_sanitize_api_key',
	) );
	register_setting( 'sws_sync_group', SWS_OPTION_INTERVAL );
	register_setting( 'sws_filter_group', SWS_OPTION_FILTER_ENABLED, array( 'sanitize_callback' => 'rest_sanitize_boolean' ) );
	register_setting( 'sws_filter_group', SWS_OPTION_FILTER_KEY, array( 'sanitize_callback' => 'sanitize_text_field' ) );
	register_setting( 'sws_filter_group', SWS_OPTION_FILTER_VALUE, array( 'sanitize_callback' => 'sanitize_text_field' ) );
	register_setting( 'sws_log_group', SWS_OPTION_ALERT_EMAIL_ENABLED, array( 'sanitize_callback' => 'rest_sanitize_boolean' ) );
	register_setting( 'sws_log_group', SWS_OPTION_ALERT_EMAIL_TO, array( 'sanitize_callback' => 'sanitize_email' ) );
}
add_action( 'admin_init', 'sws_register_settings' );

/**
 * Issue #20: changing ANY filter setting (turning it on/off, or editing
 * the key/value) must require a fresh "Apply filter now" confirmation
 * before it's allowed to archive anything again -- the previous
 * confirmation was for a specific key/value/on-off combination that no
 * longer holds. Covers both "option already existed and its value
 * changed" (update_option_*) and "option didn't exist yet, just created"
 * (add_option_*, e.g. the very first time the filter is turned on).
 */
function sws_reset_filter_confirmation() {
	delete_option( SWS_OPTION_FILTER_APPLIED );
	delete_transient( 'sws_filter_preview' );
}
add_action( 'update_option_' . SWS_OPTION_FILTER_ENABLED, 'sws_reset_filter_confirmation' );
add_action( 'add_option_' . SWS_OPTION_FILTER_ENABLED, 'sws_reset_filter_confirmation' );
add_action( 'update_option_' . SWS_OPTION_FILTER_KEY, 'sws_reset_filter_confirmation' );
add_action( 'add_option_' . SWS_OPTION_FILTER_KEY, 'sws_reset_filter_confirmation' );
add_action( 'update_option_' . SWS_OPTION_FILTER_VALUE, 'sws_reset_filter_confirmation' );
add_action( 'add_option_' . SWS_OPTION_FILTER_VALUE, 'sws_reset_filter_confirmation' );

function sws_render_settings_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$can_manage_connection = current_user_can( 'manage_options' );

	$tabs = array();
	if ( $can_manage_connection ) {
		$tabs['connection'] = 'Connection';
	}
	$tabs['table']  = 'Table';
	$tabs['filter'] = 'Filter';
	$tabs['sync']   = 'Sync';
	$tabs['log']    = 'Log';

	$requested_tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';
	$active_tab    = array_key_exists( $requested_tab, $tabs ) ? $requested_tab : array_key_first( $tabs );
	?>
	<div class="wrap">
		<h1>Stripe &rarr; WooCommerce Sync</h1>
		<?php settings_errors(); ?>
		<h2 class="nav-tab-wrapper">
			<?php foreach ( $tabs as $slug => $label ) : ?>
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'sws-settings', 'tab' => $slug ), admin_url( 'admin.php' ) ) ); ?>"
				   class="nav-tab <?php echo $active_tab === $slug ? 'nav-tab-active' : ''; ?>">
					<?php echo esc_html( $label ); ?>
				</a>
			<?php endforeach; ?>
		</h2>
		<div class="sws-tab-content" style="margin-top: 20px;">
			<?php
			if ( 'connection' === $active_tab && $can_manage_connection ) {
				sws_render_tab_connection();
			} elseif ( 'table' === $active_tab ) {
				sws_render_tab_table();
			} elseif ( 'filter' === $active_tab ) {
				sws_render_tab_filter();
			} elseif ( 'log' === $active_tab ) {
				sws_render_tab_log();
			} else {
				sws_render_tab_sync();
			}
			?>
		</div>
	</div>
	<?php
}

/**
 * Tab 1: Connection — Stripe API key. Admin-only (manage_options): this
 * is where the Stripe secret lives, shop managers (manage_woocommerce but
 * typically not manage_options) don't get to see or change it at all.
 */
function sws_render_tab_connection() {
	$api_key = sws_get_stripe_api_key();
	$is_test = sws_is_test_key( $api_key );
	$has_key = ! empty( $api_key );
	?>
	<form method="post" action="options.php">
		<?php settings_fields( 'sws_connection_group' ); ?>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="sws_api_key">Stripe API key</label></th>
				<td>
					<input type="password" id="sws_api_key" name="<?php echo esc_attr( SWS_OPTION_API_KEY ); ?>" value="" class="regular-text" placeholder="<?php echo $has_key ? 'saved (encrypted) - enter a new key to change it' : 'sk_test_... / rk_test_...'; ?>" autocomplete="off" />
					<?php if ( $has_key ) : ?>
						<p class="description">
							A key is already saved (encrypted in the database). Mode: <strong><?php echo $is_test ? 'Test mode' : 'Live mode'; ?></strong>
							<?php if ( ! $is_test ) : ?>
								&mdash; <span style="color:#d63638;">Warning: live key, real payments possible.</span>
							<?php endif; ?>
							<br />Leave blank to keep the existing key.
						</p>
					<?php endif; ?>
					<p class="description">
						Found in the Stripe Dashboard under Developers &rarr; API keys.
						<strong>Recommended: use a Restricted key (rk_...)</strong> scoped to just "Products: Read" and "Payment Links: Write" &mdash; this plugin never needs the full account-wide Secret key, and limiting its blast radius is worth the extra setup step.
						Stored encrypted (AES-256-GCM, key derived from wp-config.php secrets, not reconstructible from the database alone).
					</p>
				</td>
			</tr>
		</table>
		<?php submit_button( 'Save' ); ?>
	</form>
	<?php
}

/**
 * Tab 2: Table — overview of every product this plugin has synced so far.
 */
function sws_render_tab_table() {
	$query = new WP_Query( array(
		'post_type'      => 'product',
		'post_status'    => array( 'publish', 'draft' ),
		'posts_per_page' => -1,
		'meta_query'     => array(
			array(
				'key'     => '_sws_stripe_product_id',
				'compare' => 'EXISTS',
			),
		),
		'orderby'        => 'title',
		'order'          => 'ASC',
	) );

	$api_key = sws_get_stripe_api_key();
	$is_test = sws_is_test_key( $api_key );

	$last = get_option( SWS_OPTION_LAST_RESULT );
	if ( $last && ! empty( $last['error'] ) ) {
		printf(
			'<div class="notice notice-error inline"><p>The last sync run failed and made NO changes (existing products were left untouched): %s</p></div>',
			esc_html( $last['error'] )
		);
	}

	if ( empty( $query->posts ) ) {
		echo '<p>No products synced yet.</p>';
		sws_render_skipped_section( $is_test );
		return;
	}
	?>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th>Product</th>
				<th>Price</th>
				<th>Type</th>
				<th>Status</th>
				<th>Stripe product</th>
				<th>Payment link</th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $query->posts as $post ) :
				$stripe_id   = get_post_meta( $post->ID, '_sws_stripe_product_id', true );
				$price       = get_post_meta( $post->ID, '_price', true );
				$recurring   = 'yes' === get_post_meta( $post->ID, '_sws_stripe_price_recurring', true );
				$interval    = get_post_meta( $post->ID, '_sws_recurring_interval', true );
				$interval_n  = get_post_meta( $post->ID, '_sws_recurring_interval_count', true );
				$product_url = get_post_meta( $post->ID, '_product_url', true );
				$dash_url    = 'https://dashboard.stripe.com/' . ( $is_test ? 'test/' : '' ) . 'products/' . rawurlencode( $stripe_id );
				$type_label  = $recurring ? trim( 'Subscription ' . sws_format_recurring_suffix( $interval, $interval_n ) ) : 'One-time';
				?>
				<tr>
					<td><a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php echo esc_html( $post->post_title ); ?></a></td>
					<td><?php echo $price !== '' ? esc_html( $price ) : '&#8212;'; ?></td>
					<td><?php echo esc_html( $type_label ); ?></td>
					<td><?php echo 'publish' === $post->post_status ? '<span style="color:#2271b1;">Active</span>' : '<span style="color:#d63638;">Archived</span>'; ?></td>
					<td><a href="<?php echo esc_url( $dash_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $stripe_id ); ?></a></td>
					<td><?php echo $product_url ? '<a href="' . esc_url( $product_url ) . '" target="_blank" rel="noopener noreferrer">open</a>' : '&#8212;'; ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<p class="description"><?php echo count( $query->posts ); ?> product(s) in total.</p>
	<?php
	sws_render_skipped_section( $is_test );
}

/**
 * List of Stripe products the last sync run skipped (no WooCommerce product
 * exists for these, so this is a separate list, not an extra table column).
 *
 * @param bool $is_test
 */
function sws_render_skipped_section( $is_test ) {
	$skipped = get_option( SWS_OPTION_SKIPPED, array() );
	if ( empty( $skipped ) ) {
		return;
	}
	?>
	<h2 style="margin-top: 30px;">Skipped in the last sync</h2>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th>Product (Stripe)</th>
				<th>Reason</th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $skipped as $item ) :
				$dash_url = 'https://dashboard.stripe.com/' . ( $is_test ? 'test/' : '' ) . 'products/' . rawurlencode( $item['stripe_id'] );
				?>
				<tr>
					<td><a href="<?php echo esc_url( $dash_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $item['name'] ); ?></a></td>
					<td><?php echo esc_html( $item['reason'] ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

/**
 * Tab 3: Filter — optional "only sync products Stripe-flagged for this"
 * metadata filter. Off by default; enabling it never immediately archives
 * anything on its own — the admin previews the impact (Dry run / Preview
 * button) and explicitly applies it via a confirmed, cap-bypassing action.
 */
function sws_render_tab_filter() {
	$enabled = (bool) get_option( SWS_OPTION_FILTER_ENABLED, false );
	$key     = get_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
	$value   = get_option( SWS_OPTION_FILTER_VALUE, 'true' );
	?>
	<form method="post" action="options.php">
		<?php settings_fields( 'sws_filter_group' ); ?>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="sws_filter_enabled">Only sync flagged products</label></th>
				<td>
					<label>
						<input type="checkbox" id="sws_filter_enabled" name="<?php echo esc_attr( SWS_OPTION_FILTER_ENABLED ); ?>" value="1" <?php checked( $enabled ); ?> />
						Only sync Stripe products carrying a matching metadata key/value (default: OFF &mdash; every active Stripe product is synced, same as before this setting existed).
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sws_filter_key">Metadata key</label></th>
				<td><input type="text" id="sws_filter_key" name="<?php echo esc_attr( SWS_OPTION_FILTER_KEY ); ?>" value="<?php echo esc_attr( $key ); ?>" class="regular-text" /></td>
			</tr>
			<tr>
				<th scope="row"><label for="sws_filter_value">Required value</label></th>
				<td><input type="text" id="sws_filter_value" name="<?php echo esc_attr( SWS_OPTION_FILTER_VALUE ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" /></td>
			</tr>
		</table>
		<p class="description">On each Stripe product, set metadata <code><?php echo esc_html( $key ); ?> = <?php echo esc_html( $value ); ?></code> to include it once this is enabled. Comparison is case-insensitive.</p>
		<?php submit_button( 'Save filter settings' ); ?>
	</form>

	<?php if ( $enabled ) : ?>
		<h2 style="margin-top: 30px;">Apply the filter</h2>
		<p>Turning this setting on (or editing the key/value) does <strong>not</strong> archive anything by itself &mdash; preview the impact first, then apply it explicitly below. Regular syncs (cron, manual "Sync now") never archive a product just because it stopped matching the filter, until you do this at least once.</p>
		<?php if ( get_option( SWS_OPTION_FILTER_APPLIED, false ) ) : ?>
			<p class="description">The filter has been applied with the CURRENT key/value. From now on, every regular sync treats a non-matching product exactly like one removed from Stripe &mdash; it gets archived normally, no further confirmation needed, unless you change the key/value (or turn the filter off and on again), which asks for a fresh confirmation.</p>
		<?php else : ?>
			<p class="description">The filter has <strong>not</strong> been applied yet (or a setting changed since the last time it was) &mdash; nothing is being archived because of it on regular syncs right now.</p>
		<?php endif; ?>
		<form method="post">
			<?php wp_nonce_field( 'sws_preview_filter', 'sws_preview_filter_nonce' ); ?>
			<input type="hidden" name="sws_action" value="preview_filter" />
			<?php submit_button( 'Preview impact', 'secondary', 'submit', false ); ?>
		</form>
		<?php
		$preview = get_transient( 'sws_filter_preview' );
		if ( $preview && ! is_wp_error( $preview ) ) :
			?>
			<div class="notice notice-warning inline" style="margin-top: 10px;">
				<p>
					Of Stripe's active products, <strong><?php echo (int) $preview['matching']; ?></strong> match this filter.
					Applying it now would archive <strong><?php echo (int) $preview['would_archive']; ?></strong> of the
					<?php echo (int) $preview['total_published']; ?> currently-published synced product(s) that do NOT match
					(set to draft, never deleted &mdash; reversible by disabling the filter and syncing again).
				</p>
			</div>
			<form method="post" onsubmit="return confirm('Archive <?php echo (int) $preview['would_archive']; ?> product(s) that do not match the filter? This sets them to draft, it does not delete them.');">
				<?php wp_nonce_field( 'sws_apply_filter', 'sws_apply_filter_nonce' ); ?>
				<input type="hidden" name="sws_action" value="apply_filter" />
				<input type="hidden" name="sws_confirm_hash" value="<?php echo esc_attr( $preview['confirm_hash'] ?? '' ); ?>" />
				<?php submit_button( 'Apply filter now', 'primary', 'submit', false ); ?>
			</form>
		<?php elseif ( is_wp_error( $preview ) ) : ?>
			<div class="notice notice-error inline"><p>Preview failed: <?php echo esc_html( $preview->get_error_message() ); ?></p></div>
		<?php endif; ?>
	<?php endif; ?>
	<?php
}

/**
 * Handle the Filter tab's "Preview impact" button — read-only, stores the
 * result in a short-lived transient so it survives the redirect back to
 * the same page.
 */
function sws_handle_preview_filter() {
	if ( ! ( isset( $_POST['sws_action'] ) && 'preview_filter' === $_POST['sws_action']
		&& isset( $_POST['sws_preview_filter_nonce'] )
		&& wp_verify_nonce( $_POST['sws_preview_filter_nonce'], 'sws_preview_filter' )
		&& current_user_can( 'manage_woocommerce' ) )
	) {
		return;
	}

	$api_key = sws_get_stripe_api_key();
	if ( empty( $api_key ) ) {
		set_transient( 'sws_filter_preview', new WP_Error( 'sws_no_api_key', __( 'No Stripe API key configured.', 'stripe-woo-sync' ) ), 5 * MINUTE_IN_SECONDS );
		return;
	}
	$client = apply_filters( 'sws_stripe_client', new SWS_Stripe_Client( $api_key ), $api_key );
	$sync   = new SWS_Sync();
	$key    = get_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
	$value  = get_option( SWS_OPTION_FILTER_VALUE, 'true' );
	$result = $sync->preview_filter_impact( $client, $key, $value );
	if ( is_wp_error( $result ) ) {
		set_transient( 'sws_filter_preview', $result, 5 * MINUTE_IN_SECONDS );
		return;
	}
	// Issue #21: the preview must carry enough to be VERIFIED again at
	// apply time -- the exact key/value it was built with, and a hash of
	// the exact product-ID set it found, so "Apply filter now" can refuse
	// if either has changed since this moment instead of blindly trusting
	// the page the admin is looking at.
	$result['key']          = $key;
	$result['value']        = $value;
	$result['confirm_hash'] = sws_confirm_hash( $result['to_archive_ids'] );
	// Per review: don't store the full Stripe product list in the
	// transient -- nothing reads it back out of there (the handler
	// re-fetches its own copy via $current when it actually needs it).
	// With a large catalog this could otherwise balloon the stored
	// transient considerably, which matters for sites using a
	// persistent object cache with a size limit.
	unset( $result['products'] );
	set_transient( 'sws_filter_preview', $result, 5 * MINUTE_IN_SECONDS );
}
add_action( 'admin_init', 'sws_handle_preview_filter' );

/**
 * Handle the Filter tab's "Apply filter now" button — a real sync run,
 * but one that deliberately bypasses the archive-fraction safety cap: the
 * admin already saw and confirmed the exact count via the preview step
 * immediately before this, so the usual "this looks suspicious" guard
 * would only be in the way here.
 *
 * Issue #21: that trust was previously unverified -- the server never
 * checked that a preview even existed, that it matched the CURRENT
 * filter settings, or that the set of products to archive hadn't
 * changed since. All of that is verified now; any failure refuses to
 * run anything, refreshes the preview with current numbers, and asks
 * for a fresh confirmation instead.
 */
function sws_handle_apply_filter() {
	if ( ! ( isset( $_POST['sws_action'] ) && 'apply_filter' === $_POST['sws_action']
		&& isset( $_POST['sws_apply_filter_nonce'] )
		&& wp_verify_nonce( $_POST['sws_apply_filter_nonce'], 'sws_apply_filter' )
		&& current_user_can( 'manage_woocommerce' ) )
	) {
		return;
	}

	$refuse = function ( $message ) {
		delete_transient( 'sws_filter_preview' );
		// Refresh with a current preview immediately, so the page the
		// admin is redirected back to shows up-to-date numbers rather
		// than nothing at all.
		$api_key = sws_get_stripe_api_key();
		if ( ! empty( $api_key ) ) {
			$client = apply_filters( 'sws_stripe_client', new SWS_Stripe_Client( $api_key ), $api_key );
			$sync   = new SWS_Sync();
			$key    = get_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' );
			$value  = get_option( SWS_OPTION_FILTER_VALUE, 'true' );
			$result = $sync->preview_filter_impact( $client, $key, $value );
			if ( ! is_wp_error( $result ) ) {
				$result['key']          = $key;
				$result['value']        = $value;
				$result['confirm_hash'] = sws_confirm_hash( $result['to_archive_ids'] );
				unset( $result['products'] ); // see sws_handle_preview_filter()
				set_transient( 'sws_filter_preview', $result, 5 * MINUTE_IN_SECONDS );
			}
		}
		add_action( 'admin_notices', function () use ( $message ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
		} );
	};

	// (a) the filter itself must currently be enabled.
	if ( ! get_option( SWS_OPTION_FILTER_ENABLED, false ) ) {
		$refuse( 'The filter is disabled — nothing was archived. Enable it first if you want to apply it.' );
		return;
	}

	// (b) a preview must exist and not be an error.
	$preview = get_transient( 'sws_filter_preview' );
	if ( empty( $preview ) || is_wp_error( $preview ) || ! is_array( $preview ) ) {
		$refuse( 'No valid preview found (missing or expired) — nothing was archived. Preview the impact again, then apply.' );
		return;
	}

	// (c) the preview's key/value must match the CURRENT settings exactly.
	if ( ( $preview['key'] ?? null ) !== get_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' )
		|| ( $preview['value'] ?? null ) !== get_option( SWS_OPTION_FILTER_VALUE, 'true' )
	) {
		$refuse( 'The filter settings changed since you previewed — nothing was archived. Review the updated numbers below and apply again.' );
		return;
	}

	// (d) the submitted hash must match exactly what the preview stored.
	$submitted_hash = isset( $_POST['sws_confirm_hash'] ) && is_string( $_POST['sws_confirm_hash'] ) ? $_POST['sws_confirm_hash'] : '';
	if ( '' === $submitted_hash || ! isset( $preview['confirm_hash'] ) || ! hash_equals( $preview['confirm_hash'], $submitted_hash ) ) {
		$refuse( 'The preview could not be confirmed — nothing was archived. Preview the impact again, then apply.' );
		return;
	}

	// (e) the ACTUAL set to archive right now must still be exactly what
	// was previewed -- re-fetches Stripe fresh, so anything that changed
	// in the meantime (on Stripe, or in WooCommerce) is caught here too.
	$api_key = sws_get_stripe_api_key();
	if ( empty( $api_key ) ) {
		$refuse( 'No Stripe API key configured — nothing was archived.' );
		return;
	}
	$client  = apply_filters( 'sws_stripe_client', new SWS_Stripe_Client( $api_key ), $api_key );
	$sync    = new SWS_Sync();
	$current = $sync->preview_filter_impact( $client, get_option( SWS_OPTION_FILTER_KEY, 'sync_to_woo' ), get_option( SWS_OPTION_FILTER_VALUE, 'true' ) );
	if ( is_wp_error( $current ) ) {
		$refuse( 'Could not re-verify the preview against Stripe — nothing was archived: ' . $current->get_error_message() );
		return;
	}
	$current_hash = sws_confirm_hash( $current['to_archive_ids'] );
	if ( ! hash_equals( $preview['confirm_hash'], $current_hash ) ) {
		$refuse( 'The set of products to archive changed since you previewed — nothing was archived. Review the updated numbers below and apply again.' );
		return;
	}

	// All checks passed -- the admin's confirmation is still valid. Reuse
	// the EXACT product list $current was just verified against (rather
	// than letting run() fetch Stripe a third time) -- otherwise Stripe
	// could change again in the gap between this check and run()'s own
	// fetch, archiving something that was never actually confirmed.
	$result = $sync->run( 'apply_filter', false, true, $current['products'] );
	delete_transient( 'sws_filter_preview' );

	// Issue #20's SWS_OPTION_FILTER_APPLIED constant may not exist yet if
	// that fix hasn't merged -- guard so this never fatals either way.
	// Only mark it applied if the run actually SUCCEEDED -- a lock_error,
	// already_running, no_api_key, woocommerce_inactive, or an internal
	// error must never be recorded as "the filter is now applied": that
	// would leave non-matching products ungoverned by archiving on every
	// later regular run while the admin believes it's in effect.
	if ( defined( 'SWS_OPTION_FILTER_APPLIED' ) && 'success' === ( $result['status'] ?? null ) ) {
		update_option( SWS_OPTION_FILTER_APPLIED, true );
	}

	if ( 'success' !== ( $result['status'] ?? null ) ) {
		add_action( 'admin_notices', function () use ( $result ) {
			echo '<div class="notice notice-warning"><p>The filter run itself did not complete successfully (' . esc_html( $result['status'] ?? 'unknown' ) . ( ! empty( $result['error'] ) ? ': ' . esc_html( $result['error'] ) : '' ) . ') — nothing was marked as applied. Try again.</p></div>';
		} );
		return;
	}

	add_action( 'admin_notices', function () {
		echo '<div class="notice notice-success"><p>Filter applied — see the Table/Log tabs for the result.</p></div>';
	} );
}
add_action( 'admin_init', 'sws_handle_apply_filter' );

/**
 * Tab 4: Sync — schedule + manual trigger + last-run summary.
 */
function sws_render_tab_sync() {
	$next_run = wp_next_scheduled( SWS_CRON_HOOK );
	$last     = get_option( SWS_OPTION_LAST_RESULT );
	$dry      = get_option( SWS_OPTION_DRY_RUN_RESULT );
	?>
	<?php if ( $last && empty( $last['error'] ) ) : ?>
		<div class="notice notice-info inline">
			<p>
				Last sync run (<?php echo esc_html( $last['trigger'] ?? 'cron' ); ?>): <strong><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $last['timestamp'] ) ); ?></strong>
				&mdash; <?php echo (int) $last['fetched']; ?> found,
				<?php echo (int) ( $last['filtered_out'] ?? 0 ); ?> filtered out,
				<?php echo (int) $last['created']; ?> created,
				<?php echo (int) $last['updated']; ?> updated,
				<?php echo (int) $last['skipped']; ?> skipped,
				<?php echo (int) $last['archived']; ?> archived.
			</p>
		</div>
	<?php elseif ( $last && ! empty( $last['error'] ) ) : ?>
		<div class="notice notice-error inline">
			<p>Last sync run (<?php echo esc_html( wp_date( 'Y-m-d H:i:s', $last['timestamp'] ) ); ?>) FAILED and changed nothing: <?php echo esc_html( $last['error'] ); ?></p>
		</div>
	<?php endif; ?>

	<?php if ( $dry && empty( $dry['error'] ) ) : ?>
		<div class="notice notice-warning inline">
			<p>
				Last DRY RUN preview (<?php echo esc_html( wp_date( 'Y-m-d H:i:s', $dry['timestamp'] ) ); ?>, nothing was changed):
				<?php echo (int) $dry['fetched']; ?> found,
				<?php echo (int) ( $dry['filtered_out'] ?? 0 ); ?> filtered out,
				<?php echo (int) $dry['created']; ?> would be created,
				<?php echo (int) $dry['updated']; ?> would be updated,
				<?php echo (int) $dry['skipped']; ?> would be skipped,
				<?php echo (int) $dry['archived']; ?> would be archived.
			</p>
		</div>
	<?php endif; ?>

	<?php
	$blocked = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED );
	if ( $blocked ) :
		?>
		<div class="notice notice-warning inline">
			<p>
				<strong><?php echo count( $blocked ); ?> product(s) are blocked from being archived</strong> by the safety cap (more than <?php echo (int) ( SWS_Sync::MAX_ARCHIVE_FRACTION * 100 ); ?>% of previously-published products would be archived in one run). Nothing has changed for these yet:
			</p>
			<ul style="list-style: disc; margin-left: 20px;">
				<?php foreach ( $blocked as $item ) : ?>
					<li><?php echo esc_html( $item['name'] ); ?> (<code><?php echo esc_html( $item['stripe_id'] ); ?></code>)</li>
				<?php endforeach; ?>
			</ul>
			<?php
			// Issue #33: the admin's confirmation is only valid for the
			// EXACT list rendered right here, right now -- a cron run
			// between this page load and the click below could otherwise
			// extend the stored list unnoticed, and the old handler would
			// bypass the cap against whatever was CURRENTLY stored instead
			// of what was actually shown and confirmed.
			$blocked_hash = sws_confirm_hash( wp_list_pluck( $blocked, 'post_id' ) );
			?>
			<form method="post" onsubmit="return confirm('Archive these <?php echo count( $blocked ); ?> product(s) now, bypassing the safety cap? This sets them to draft, it does not delete them.');">
				<?php wp_nonce_field( 'sws_archive_blocked', 'sws_archive_blocked_nonce' ); ?>
				<input type="hidden" name="sws_action" value="archive_blocked" />
				<input type="hidden" name="sws_confirm_hash" value="<?php echo esc_attr( $blocked_hash ); ?>" />
				<?php submit_button( 'Archive anyway', 'secondary', 'submit', false ); ?>
			</form>
		</div>
	<?php endif; ?>

	<form method="post" action="options.php">
		<?php settings_fields( 'sws_sync_group' ); ?>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="sws_interval">Sync interval</label></th>
				<td>
					<select id="sws_interval" name="<?php echo esc_attr( SWS_OPTION_INTERVAL ); ?>">
						<?php foreach ( array( 'hourly' => 'Hourly', 'twicedaily' => 'Twice daily', 'daily' => 'Daily' ) as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( get_option( SWS_OPTION_INTERVAL, 'hourly' ), $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">Next scheduled run: <strong><?php echo $next_run ? esc_html( wp_date( 'Y-m-d H:i:s', $next_run ) ) : 'not scheduled'; ?></strong></p>
				</td>
			</tr>
		</table>
		<?php submit_button( 'Save interval' ); ?>
	</form>
	<form method="post" style="display:inline-block; margin-right: 10px;">
		<?php wp_nonce_field( 'sws_run_now', 'sws_run_now_nonce' ); ?>
		<input type="hidden" name="sws_action" value="run_now" />
		<?php submit_button( 'Sync now', 'secondary', 'submit', false ); ?>
	</form>
	<form method="post" style="display:inline-block;">
		<?php wp_nonce_field( 'sws_dry_run', 'sws_dry_run_nonce' ); ?>
		<input type="hidden" name="sws_action" value="dry_run" />
		<?php submit_button( 'Dry run (preview only, changes nothing)', 'secondary', 'submit', false ); ?>
	</form>
	<?php
}

/**
 * Build the right admin notice for a sync result returned by SWS_Sync::run().
 *
 * @param array|null $result
 * @param bool       $is_dry_run
 * @return string HTML for a single <div class="notice..."> element.
 */
function sws_format_run_notice( $result, $is_dry_run ) {
	// Default-to-success was the bug: a missing/unknown/NULL status now
	// falls through to a generic error notice instead of silently being
	// treated as success — "nothing ran" must never look the same as
	// "it ran and worked".
	$status = is_array( $result ) ? ( $result['status'] ?? null ) : null;

	if ( 'success' === $status ) {
		if ( $is_dry_run ) {
			return '<div class="notice notice-success"><p>Dry run complete — nothing was changed, see the preview above.</p></div>';
		}
		if ( ! empty( $result['archive_confirmation_outdated'] ) ) {
			return '<div class="notice notice-warning"><p>The list of affected products changed since you confirmed it — nothing was archived. Review the updated list below and confirm again.</p></div>';
		}
		return '<div class="notice notice-success"><p>Stripe sync executed manually.</p></div>';
	}
	if ( 'already_running' === $status ) {
		return '<div class="notice notice-warning"><p>Did not run — a sync is already in progress (cron or another manual trigger). Try again shortly.</p></div>';
	}
	if ( 'no_api_key' === $status ) {
		return '<div class="notice notice-error"><p>Did not run — no Stripe API key is configured yet (Connection tab).</p></div>';
	}
	if ( 'woocommerce_inactive' === $status ) {
		return '<div class="notice notice-error"><p>Did not run — WooCommerce is not active.</p></div>';
	}
	if ( 'lock_error' === $status ) {
		return '<div class="notice notice-error"><p>Did not run — the database lock could not be acquired (check the DB connection).</p></div>';
	}
	if ( 'error' === $status ) {
		return '<div class="notice notice-error"><p>' . ( $is_dry_run ? 'Dry run' : 'Sync' ) . ' FAILED and changed nothing: ' . esc_html( is_array( $result ) ? ( $result['error'] ?? 'unknown error' ) : 'unknown error' ) . '</p></div>';
	}
	// Any other/unknown/missing status — never assume success.
	return '<div class="notice notice-error"><p>Did not complete — unexpected result' . ( is_array( $result ) && isset( $result['status'] ) ? ' (' . esc_html( $result['status'] ) . ')' : '' ) . '. Check the Log tab.</p></div>';
}

/**
 * Handle the "Sync now" / "Dry run" buttons (manual triggers, bypassing
 * the cron schedule). The admin notice reflects the ACTUAL result (success,
 * error, lock already held, etc.) instead of always claiming success.
 */
function sws_handle_manual_run() {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_POST['sws_action'] ) ) {
		return;
	}

	if ( 'run_now' === $_POST['sws_action']
		&& isset( $_POST['sws_run_now_nonce'] )
		&& wp_verify_nonce( $_POST['sws_run_now_nonce'], 'sws_run_now' )
	) {
		$sync   = new SWS_Sync();
		$result = $sync->run( 'manual', false );
		add_action( 'admin_notices', function () use ( $result ) {
			echo sws_format_run_notice( $result, false );
		} );
	} elseif ( 'dry_run' === $_POST['sws_action']
		&& isset( $_POST['sws_dry_run_nonce'] )
		&& wp_verify_nonce( $_POST['sws_dry_run_nonce'], 'sws_dry_run' )
	) {
		$sync   = new SWS_Sync();
		$result = $sync->run( 'manual', true );
		add_action( 'admin_notices', function () use ( $result ) {
			echo sws_format_run_notice( $result, true );
		} );
	} elseif ( 'archive_blocked' === $_POST['sws_action']
		&& isset( $_POST['sws_archive_blocked_nonce'] )
		&& wp_verify_nonce( $_POST['sws_archive_blocked_nonce'], 'sws_archive_blocked' )
	) {
		// Issue #33: re-read the blocked list FRESH, right now, rather
		// than trusting that it's still the same one the admin saw
		// rendered -- a cron run between page-load and this click could
		// have extended it unnoticed. Only bypass the cap if what's
		// submitted matches EXACTLY what's currently stored.
		$current_blocked      = get_option( SWS_OPTION_ARCHIVE_CAP_BLOCKED, array() );
		$current_blocked_hash = sws_confirm_hash( wp_list_pluck( (array) $current_blocked, 'post_id' ) );
		$submitted_hash       = isset( $_POST['sws_confirm_hash'] ) && is_string( $_POST['sws_confirm_hash'] ) ? $_POST['sws_confirm_hash'] : '';

		if ( '' === $submitted_hash || ! hash_equals( $current_blocked_hash, $submitted_hash ) ) {
			add_action( 'admin_notices', function () {
				echo '<div class="notice notice-warning"><p>The list of blocked products changed since you loaded this page — nothing was archived. Review the updated list below and confirm again.</p></div>';
			} );
		} else {
			// The admin just saw and confirmed the exact blocked list in
			// the notice above (name + Stripe ID per product, and now
			// verified against what's currently stored too) — safe to
			// bypass the archive-fraction cap for this one deliberate
			// run. A real sync still runs (not just a blind archive of
			// the stale list), so anything that changed on Stripe since
			// the cap blocked it is picked up correctly too.
			$sync   = new SWS_Sync();
			$result = $sync->run( 'archive_blocked', false, true );
			add_action( 'admin_notices', function () use ( $result ) {
				echo sws_format_run_notice( $result, false );
			} );
		}
	}
}
add_action( 'admin_init', 'sws_handle_manual_run' );

/**
 * Tab 5: Log — last N runs, plus the failure-alert email setting.
 */
function sws_render_tab_log() {
	?>
	<form method="post" action="options.php">
		<?php settings_fields( 'sws_log_group' ); ?>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="sws_alert_email_enabled">Email alert</label></th>
				<td>
					<label>
						<input type="checkbox" id="sws_alert_email_enabled" name="<?php echo esc_attr( SWS_OPTION_ALERT_EMAIL_ENABLED ); ?>" value="1" <?php checked( (bool) get_option( SWS_OPTION_ALERT_EMAIL_ENABLED, false ) ); ?> />
						Send ONE email after <?php echo (int) SWS_Sync::FAILURE_ALERT_THRESHOLD; ?> sync runs in a row have failed (not one email per failed run).
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sws_alert_email_to">Send to</label></th>
				<td><input type="email" id="sws_alert_email_to" name="<?php echo esc_attr( SWS_OPTION_ALERT_EMAIL_TO ); ?>" value="<?php echo esc_attr( get_option( SWS_OPTION_ALERT_EMAIL_TO, '' ) ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
				<p class="description">Leave blank to use the site admin email.</p></td>
			</tr>
		</table>
		<?php submit_button( 'Save' ); ?>
	</form>

	<h2 style="margin-top: 30px;">Last <?php echo (int) SWS_Sync::MAX_LOG_ENTRIES; ?> runs</h2>
	<?php
	$log = array_reverse( get_option( SWS_OPTION_RUN_LOG, array() ) );
	if ( empty( $log ) ) {
		echo '<p>No runs recorded yet.</p>';
		return;
	}
	?>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th>Time</th>
				<th>Trigger</th>
				<th>Result</th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $log as $entry ) : ?>
				<tr>
					<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $entry['timestamp'] ) ); ?></td>
					<td><?php echo esc_html( $entry['trigger'] . ( ! empty( $entry['dry_run'] ) ? ' (dry run)' : '' ) ); ?></td>
					<td>
						<?php if ( ! empty( $entry['error'] ) ) : ?>
							<span style="color:#d63638;">FAILED: <?php echo esc_html( $entry['error'] ); ?></span>
						<?php else : ?>
							<?php echo (int) $entry['fetched']; ?> found,
							<?php echo (int) ( $entry['filtered_out'] ?? 0 ); ?> filtered out,
							<?php echo (int) $entry['created']; ?> created,
							<?php echo (int) $entry['updated']; ?> updated,
							<?php echo (int) $entry['skipped']; ?> skipped,
							<?php echo (int) $entry['archived']; ?> archived
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

/**
 * Trigger a sync automatically whenever the Stripe API key is actually
 * changed (not on every options.php POST — WordPress's update_option()
 * only fires these hooks when the stored value genuinely differs from
 * before, and sws_sanitize_api_key() returns the unchanged existing value
 * when the field was left blank, so an unrelated save doesn't re-trigger
 * this). Covers both the very first save (add_option) and later changes
 * (update_option).
 */
function sws_run_sync_on_key_change() {
	$sync = new SWS_Sync();
	$sync->run( 'key_change', false );
}
add_action( 'add_option_' . 'sws_stripe_api_key', 'sws_run_sync_on_key_change' );
add_action( 'update_option_' . 'sws_stripe_api_key', 'sws_run_sync_on_key_change' );

/**
 * Plugins list page: add a direct "Settings" link next to
 * Activate/Deactivate, so the settings page doesn't have to be found via
 * the WooCommerce submenu every time.
 */
function sws_plugin_action_links( $links ) {
	$settings_url  = admin_url( 'admin.php?page=sws-settings' );
	$settings_link = '<a href="' . esc_url( $settings_url ) . '">Settings</a>';
	array_unshift( $links, $settings_link );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'sws_plugin_action_links' );

/**
 * Admin product list: add a "Source" column showing which products came
 * from Stripe (with a direct link to that product in the Stripe Dashboard),
 * so nobody accidentally hand-edits a product that the next sync run will
 * just overwrite again.
 */
function sws_add_source_column( $columns ) {
	$columns['sws_source'] = 'Source';
	return $columns;
}
add_filter( 'manage_product_posts_columns', 'sws_add_source_column' );

function sws_render_source_column( $column, $post_id ) {
	if ( 'sws_source' !== $column ) {
		return;
	}
	$stripe_id = get_post_meta( $post_id, '_sws_stripe_product_id', true );
	if ( empty( $stripe_id ) ) {
		echo '&#8212;';
		return;
	}
	$api_key  = sws_get_stripe_api_key();
	$is_test  = sws_is_test_key( $api_key );
	$dash_url = 'https://dashboard.stripe.com/' . ( $is_test ? 'test/' : '' ) . 'products/' . rawurlencode( $stripe_id );
	printf(
		'<a href="%s" target="_blank" rel="noopener noreferrer" title="Open in Stripe Dashboard">&#128279; Stripe</a>',
		esc_url( $dash_url )
	);
}
add_action( 'manage_product_posts_custom_column', 'sws_render_source_column', 10, 2 );

/**
 * A quiet reminder in the product editor itself, for the same reason —
 * manual edits to a Stripe-synced product get clobbered on the next run
 * (title/description/price/payment-link; see SWS_Sync).
 */
function sws_edit_screen_notice() {
	global $post;
	if ( ! $post || 'product' !== $post->post_type ) {
		return;
	}
	$stripe_id = get_post_meta( $post->ID, '_sws_stripe_product_id', true );
	if ( empty( $stripe_id ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>This product is synced automatically from Stripe (' . esc_html( $stripe_id ) . '). Changes to title/price/description/payment link will be overwritten on the next sync run &mdash; please edit it in Stripe instead. (Unpublishing/trashing it here IS respected by the sync.)</p></div>';
}
add_action( 'edit_form_top', 'sws_edit_screen_notice' );

/**
 * Clears `_sws_archived_by_sync` the moment an admin takes a product OUT
 * of the exact 'draft' state the sync itself left it in — trashing it,
 * making it private, or restoring it from trash all count. Without this,
 * the flag survives the admin's decision and the NEXT sync run (seeing
 * the flag still set to 'yes') republishes the product again even though
 * the admin never put it back in that specific 'draft' state themselves.
 *
 * Deliberately does NOT fire for draft -> draft (no real transition) or
 * for a transition the sync's OWN archive_single_product() just made
 * (that one correctly keeps the flag so a later sync knows to
 * republish) — this hook only needs to clear the flag when something
 * OTHER than our own archiving moved the post away from 'draft'.
 *
 * @param string  $new_status
 * @param string  $old_status
 * @param WP_Post $post
 */
function sws_clear_archive_flag_on_status_change( $new_status, $old_status, $post ) {
	if ( 'product' === $post->post_type && 'draft' === $old_status && 'draft' !== $new_status ) {
		delete_post_meta( $post->ID, '_sws_archived_by_sync' );
	}
}
add_action( 'transition_post_status', 'sws_clear_archive_flag_on_status_change', 10, 3 );

/**
 * Format the "/ month" / "every 3 months" price suffix for a recurring
 * (subscription) price. Returns '' for a one-time price ($interval empty)
 * so callers never need a separate branch for that case. Fully
 * translatable — ready for a bundled German translation in a later phase.
 *
 * @param string     $interval       'day'|'week'|'month'|'year', or '' for one-time.
 * @param int|string $interval_count
 * @return string
 */
function sws_format_recurring_suffix( $interval, $interval_count ) {
	if ( empty( $interval ) ) {
		return '';
	}
	$count = max( 1, (int) $interval_count );

	$labels = array(
		'day'   => array( __( 'day', 'stripe-woo-sync' ), __( 'days', 'stripe-woo-sync' ) ),
		'week'  => array( __( 'week', 'stripe-woo-sync' ), __( 'weeks', 'stripe-woo-sync' ) ),
		'month' => array( __( 'month', 'stripe-woo-sync' ), __( 'months', 'stripe-woo-sync' ) ),
		'year'  => array( __( 'year', 'stripe-woo-sync' ), __( 'years', 'stripe-woo-sync' ) ),
	);
	if ( ! isset( $labels[ $interval ] ) ) {
		return '';
	}

	if ( 1 === $count ) {
		/* translators: %s: billing interval unit, e.g. "month" */
		return sprintf( __( '/ %s', 'stripe-woo-sync' ), $labels[ $interval ][0] );
	}
	/* translators: 1: number of units, 2: billing interval unit plural, e.g. "3", "months" */
	return sprintf( __( 'every %1$d %2$s', 'stripe-woo-sync' ), $count, $labels[ $interval ][1] );
}

/**
 * Append the recurring-interval suffix to a synced product's displayed
 * price, on both the single product page and product listings (both use
 * WooCommerce's own get_price_html(), so one filter covers both). A
 * one-time price (no interval stored) is completely unaffected.
 *
 * @param string     $html
 * @param WC_Product $product
 * @return string
 */
function sws_append_recurring_to_price_html( $html, $product ) {
	$product_id = $product->get_id();
	$stripe_id  = get_post_meta( $product_id, '_sws_stripe_product_id', true );
	if ( empty( $stripe_id ) ) {
		return $html;
	}
	$interval = get_post_meta( $product_id, '_sws_recurring_interval', true );
	if ( empty( $interval ) ) {
		return $html; // one-time price — no suffix
	}
	$count  = get_post_meta( $product_id, '_sws_recurring_interval_count', true );
	$suffix = sws_format_recurring_suffix( $interval, $count );
	if ( '' === $suffix ) {
		return $html;
	}
	return $html . ' <span class="sws-recurring-interval">' . esc_html( $suffix ) . '</span>';
}
add_filter( 'woocommerce_get_price_html', 'sws_append_recurring_to_price_html', 10, 2 );
