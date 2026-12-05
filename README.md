# Lenful Connect for WooCommerce · v0.2.0

A WooCommerce administrator plugin that connects to Lenful V8 using the existing **Seller API**, syncs selected Woo orders to the **channel inbox**, offers **optional automatic sync** based on WooCommerce filters, and displays per-item tracking and a cautious gross-profit comparison once the inbox entry is linked to a real Lenful order.

## Install

1. WordPress → Plugins → Add New → Upload Plugin → select `lenful-connect-for-woocommerce.zip` → Install and activate. Requires active WooCommerce, WordPress 6.4+, PHP 7.4+ with OpenSSL. Compatible with WooCommerce HPOS; does **not** query `wp_posts` order tables directly.
2. Lenful V8 seller dashboard → **API Keys**: generate a key with `stores:read`, `orders:read`, `orders:write`, and `tracking:read` scopes. Some deployments may require granting these scopes individually. Copy the key when first created.
3. WordPress Admin → **Lenful Connect → Connection & Auto-sync**: enter the **HTTPS URL** of your Lenful V8 server and the key → Save settings → Check connection → select your Lenful destination store → Save settings.
4. WordPress Admin → **Lenful Connect → Orders & Tracking**: filter orders, select up to 20, click **Sync selected**; or use the per-order **Sync order** button. A successful response from V8 marks the order **Synced to inbox** (not yet fulfilled).
5. For automatic sync, enable **Automatic sync**, keep **Paid orders only** checked if desired, choose WooCommerce statuses (default Processing / Completed), a lookback range, minimum order total, and batch size. Save. Orders which match will be queued after payment/status changes, and a 5-minute recovery scan catches missed events.
6. After mapping the inbox record to a **real** Lenful order, open **Details & timeline → Refresh Lenful order & tracking**. Compare each Lenful item, carrier, status, tracking number and event history. Gross difference is Woo total minus Lenful order amount in **USD cents only**; non-USD orders are left unconverted.

## 0.2.0 order dashboard

- Compact order rows keep payment, WooCommerce, and Lenful sync states separate, with tracking pills, product expansion, financials, active filter chips, and copyable order IDs.
- Selection is retained in the browser while paging, but bulk sync remains capped at 20 orders and still requires the existing server-side nonce/capability checks.
- Order details are split into shipment/tracking, financials, and sync metadata tabs. Tracking links to 17TRACK only when a real Lenful tracking number exists.
- The dashboard does not add demo orders or simulate webhook events because the current extension has no write-capable 17TRACK webhook route.

## Accurate operational definitions

- **Synced to inbox** = Lenful confirmed receiving the Woo order as a *channel inbox record* (`POST /api/public/v1/stores/{store_id}/channel-orders/intake`, `items:[]`). **It does not create a paid fulfillment order or debit the seller wallet**. The seller still maps products and creates a fulfillment order in Lenful V8. Synced badges are verified using Lenful's status API, not local optimistic flags alone.
- Lenful's `linked_order_id` must be populated by the Lenful inbox→order workflow before tracking, shipping service and cost become available. The plugin does **not** invent a link based solely on Woo order number.
- Tracking details use `GET /api/public/v1/orders/{id}` + `/trackings` + `/tracking-events`. The last endpoint is an accompanying V8 read-only addition; without it the UI explicitly shows **timeline unavailable** instead of fabricated events.
- Shipping method code is shown as returned by the current Seller API; human-readable method names require an additional permitted API field.
- V8 order amount `revenue_total` is denominated in **USD cents**, used as the amount charged by Lenful, **not supplier-only cost**. Gross difference excludes refunds, taxes, marketplace/payment fees, advertising and overhead. No currency conversion is guessed.
- Auto-sync defaults **OFF**; paid-only defaults **ON**. Auto-sync uses WooCommerce's `WC_Order::is_paid()` and the **allowed order statuses**. Manual sync deliberately does not enforce the paid-only filter: seller explicitly chooses each order.
- The unfiltered Orders page uses efficient native WooCommerce pagination. Free-text search and local paid/sync filters are applied to the most recent **200** Woo orders matching the Woo date/status query; a visible warning is shown at the cap. This is not an exhaustive arbitrary-history search and needs a later indexed search implementation for very large shops.
- Jobs use WooCommerce Action Scheduler when present, with WordPress cron fallback. **WP-Cron depends on site visits**. A server cron invoking `wp-cron.php` is strongly recommended for stores that require unattended syncing.

## API security and recovery

- Admin permission: `manage_woocommerce`; every POST action uses a WordPress nonce.
- API key encrypted at rest with AES-256-GCM using WordPress salts; never sent to JavaScript, never in GET query strings or plugin logs.
- HTTPS only; WordPress safe HTTP client blocks unsafe destinations, redirects disabled, SSL verification enforced.
- Idempotency key is `(seller, source_platform="woocommerce", immutable source_shop_id, external_order_id=Woo ID)` in Lenful V8. A duplicate remote sync returns the same inbox record.
- The immutable `source_shop_id` is generated on activation and retained even if the WordPress domain changes, so remote sync keys remain stable. **Do not delete the `lenful_woo_source_shop_id` option** during site migration.
- Background scanning is bounded to 1–10 orders per 5 minutes (plus individually queued payment events). For strict request quotas and high volume stores, tune concurrency and optionally use a dedicated queue worker.
- On a rate limit / connectivity failure, the next scan can retry. Failed calls do not mark orders synced. On supported V8 statuses, the plugin uses `channel-orders/status` to correct local state.
- The plugin **does not** create tracking updates in Woo or email customers automatically; such actions require a separate explicit consented feature.

## Testing status

PHP syntax checked using `php -l` in isolation, plus source contract inspection. **Not yet tested against a real WordPress/WooCommerce installation or live Lenful V8 DB**. Pilot on a staging shop and staging Lenful server with a test API key before production deployment.

## Packaging for wordpress.org

The standalone CLI smoke harness lives one level up, at `../lenful-connect-for-woocommerce-smoke-test.php` — intentionally **outside** this plugin folder, so it is never part of the ZIP you upload and Plugin Check never sees it. It fakes WordPress core functions in isolation to test the pure adapter logic without a full WP install, which would otherwise trip naming-convention sniffs meant for real plugin runtime code. This `README.md` is dev-only too; wordpress.org reads `readme.txt`, not this file — exclude it when hand-building the upload ZIP (`.distignore`/hidden files are not accepted by the review tooling, so don't rely on it).
