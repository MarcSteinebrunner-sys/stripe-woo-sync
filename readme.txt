=== Stripe WooCommerce Sync ===
Contributors: marcsteinebrunner
Tags: stripe, woocommerce, sync, external products, payment links
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Syncs active products from a Stripe account into WooCommerce as External/Affiliate products, each backed by a Stripe Payment Link.

== Description ==

Stripe WooCommerce Sync periodically (via WP-Cron, plus a manual "Sync now"
button) reads the active products and their default prices from a Stripe
account and creates/updates a matching WooCommerce "external" product for
each one. Checkout happens entirely on Stripe's side via a Payment Link —
WooCommerce's own cart/checkout is never used for these products.

Supports both one-time and subscription (recurring) Stripe prices. Products
removed/deactivated on Stripe's side are archived (set to draft) rather than
deleted; manually unpublished/trashed products are left untouched by later
syncs.

The Stripe API key is stored encrypted (AES-256-GCM, key derived from your
site's own wp-config.php secrets).

== Installation ==

1. Upload the plugin to `/wp-content/plugins/stripe-woo-sync`
1. Activate it through the Plugins menu (requires WooCommerce to be active)
1. Go to WooCommerce &rarr; Stripe Sync &rarr; Connection and enter a Stripe
   API key (a Restricted key scoped to Products: Read + Payment Links: Write
   is recommended over the full Secret key)
1. Check the Sync tab for the chosen interval, or click "Sync now" to run
   immediately

== Changelog ==

= 0.3.0 =
* Show the billing interval next to the price for subscription products
  ("/ month", "every 3 months", etc.) on both the product page and product
  listings. One-time prices are unaffected.
* Optional metadata filter: only sync Stripe products carrying a matching
  metadata key/value (default: OFF, every active product is synced as
  before). Non-matching products are counted separately, never reported
  as an error. Enabling the filter never archives anything by itself —
  use "Preview impact" then "Apply filter now" (Filter tab) to do that
  deliberately, with the exact count shown and confirmed first.
* Dry run: preview exactly what a real sync would create/update/
  archive/skip, without writing anything to WooCommerce or calling any
  Stripe write endpoint.
* Run log: last 20 runs (time, trigger, counts/error) under the new Log
  tab, plus an optional single email alert after 3 consecutive failures
  (not one email per failed run). Never logs API keys or secrets.
* Real MySQL GET_LOCK() instead of a transient for the run-lock — atomic
  even under concurrent requests (needed for the upcoming webhook support).

= 0.2.0 =
* Abort the sync run entirely on a Stripe API error instead of archiving
  every previously-synced product.
* Switch to WC_Product_External for create/update so WooCommerce's price
  lookup table, sorting and caching stay consistent.
* Only re-publish a product the sync itself previously archived; a manual
  unpublish/trash by an admin is now respected on later runs.
* Re-assert the Payment Link URL on every run (a manually edited product
  URL no longer sticks) and deactivate the old Payment Link when a price
  changes.
* Idempotency key on Payment Link creation to avoid duplicates on retry.
* Skip (with a visible reason) products with tiered/variable pricing or a
  currency that doesn't match the shop currency, instead of showing 0.00.
* Products removed from Stripe now get archived if an existing WooCommerce
  product already carried their price; trashed products are recognized
  instead of being recreated.
* AES-256-GCM encryption (was CBC, no integrity check) for the stored API
  key; refuses to save if wp-config.php lacks real AUTH_KEY/SECURE_AUTH_KEY
  secrets (no guessable fallback).
* API key format validation before saving; separate settings groups for
  the Connection and Sync tabs (saving one no longer blanks the other).
* Run-lock (transient) to prevent cron and a manual "Sync now" overlapping.
* Connection tab restricted to users with `manage_options` (shop managers
  can use the Table/Sync tabs, not the API key).
* `uninstall.php` removes all plugin options (including the encrypted key)
  on deletion.

= 0.1.0 =
* Initial scaffold.
