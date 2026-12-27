<?php
/**
 * Plugin Name:     Stripe WooCommerce Sync
 * Plugin URI:      PLUGIN SITE HERE
 * Description:     Syncs products from Stripe into WooCommerce (scheduled via WP-Cron).
 * Author:          Marc Steinebrunner
 * Author URI:      YOUR SITE HERE
 * Text Domain:     stripe-woo-sync
 * Domain Path:     /languages
 * Version:         0.2.0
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
define( 'SWS_OPTION_SKIPPED', 'sws_last_skipped_products' );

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
 * The actual cron callback — delegates to the sync class.
 */
function sws_run_sync_callback() {
	$sync = new SWS_Sync();
	$sync->run();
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
 * Two SEPARATE settings groups, one per form. A single shared group across
 * both the Connection and Sync tabs previously meant that saving on ONE
 * tab's form (which only POSTs that tab's own field) made WordPress's
 * options.php treat the OTHER tab's registered option as "not submitted"
 * and reset it to an empty string — e.g. saving the API key silently wiped
 * the configured sync interval. Each <form> now only ever touches the
 * option(s) it actually renders.
 */
function sws_register_settings() {
	register_setting( 'sws_connection_group', SWS_OPTION_API_KEY, array(
		'sanitize_callback' => 'sws_sanitize_api_key',
	) );
	register_setting( 'sws_sync_group', SWS_OPTION_INTERVAL );
}
add_action( 'admin_init', 'sws_register_settings' );

function sws_render_settings_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$can_manage_connection = current_user_can( 'manage_options' );

	$tabs = array();
	if ( $can_manage_connection ) {
		$tabs['connection'] = 'Connection';
	}
	$tabs['table'] = 'Table';
	$tabs['sync']  = 'Sync';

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
				$product_url = get_post_meta( $post->ID, '_product_url', true );
				$dash_url    = 'https://dashboard.stripe.com/' . ( $is_test ? 'test/' : '' ) . 'products/' . rawurlencode( $stripe_id );
				?>
				<tr>
					<td><a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php echo esc_html( $post->post_title ); ?></a></td>
					<td><?php echo $price !== '' ? esc_html( $price ) : '&#8212;'; ?></td>
					<td><?php echo $recurring ? 'Subscription' : 'One-time'; ?></td>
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
 * Tab 3: Sync — schedule + manual trigger + last-run summary.
 */
function sws_render_tab_sync() {
	$next_run = wp_next_scheduled( SWS_CRON_HOOK );
	$last     = get_option( SWS_OPTION_LAST_RESULT );
	?>
	<?php if ( $last && empty( $last['error'] ) ) : ?>
		<div class="notice notice-info inline">
			<p>
				Last sync run: <strong><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $last['timestamp'] ) ); ?></strong>
				&mdash; <?php echo (int) $last['fetched']; ?> found,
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
	<form method="post">
		<?php wp_nonce_field( 'sws_run_now', 'sws_run_now_nonce' ); ?>
		<input type="hidden" name="sws_action" value="run_now" />
		<?php submit_button( 'Sync now', 'secondary' ); ?>
	</form>
	<?php
}

/**
 * Handle the "Sync now" button (manual trigger, bypassing the cron schedule).
 */
function sws_handle_manual_run() {
	if ( isset( $_POST['sws_action'] ) && 'run_now' === $_POST['sws_action']
		&& isset( $_POST['sws_run_now_nonce'] )
		&& wp_verify_nonce( $_POST['sws_run_now_nonce'], 'sws_run_now' )
		&& current_user_can( 'manage_woocommerce' )
	) {
		sws_run_sync_callback();
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-success"><p>Stripe sync executed manually (see log).</p></div>';
		} );
	}
}
add_action( 'admin_init', 'sws_handle_manual_run' );

/**
 * Trigger a sync automatically whenever the Stripe API key is actually
 * changed (not on every options.php POST — WordPress's update_option()
 * only fires these hooks when the stored value genuinely differs from
 * before, and sws_sanitize_api_key() returns the unchanged existing value
 * when the field was left blank, so an unrelated save doesn't re-trigger
 * this). Covers both the very first save (add_option) and later changes
 * (update_option).
 */
add_action( 'add_option_' . 'sws_stripe_api_key', 'sws_run_sync_callback' );
add_action( 'update_option_' . 'sws_stripe_api_key', 'sws_run_sync_callback' );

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
