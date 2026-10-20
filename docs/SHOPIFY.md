# Shopify connection (0.8.0)

The WooCommerce edition can connect one Shopify store independently of its existing PrestaShop partner. It uses Shopify Admin GraphQL API **2026-10**. Shopify queues, source identities, native mappings and cursors use separate `inklura_shopify_*` tables/options. Do not replace the PrestaShop partner webhook with a Shopify URL.

## Configure

1. In Shopify's Dev Dashboard, prepare an app for the store. Use a non-embedded app home pointing to `https://YOUR-WOO-SITE/wp-admin/admin.php?page=inklura-shopify`. Request `read_products,write_products,read_inventory,write_inventory,read_locations,read_customers,write_customers,read_orders`, omitting optional write/customer/order scopes when their features are disabled. Customer data access must be permitted by Shopify. This connector does not require payment, transaction, fulfillment-write or gift-card scopes.
2. Install the app on the intended Shopify store. **Client credentials** authentication is for an app and store in the same Shopify organization. Enter its client ID and secret in **WooCommerce → Shopify Sync**. Tokens are obtained server-side and renewed before their 24-hour expiry. Alternatively configure an existing offline Admin API access token and app secret; externally expired/rotated tokens need replacement. This release does not implement a public-app OAuth installation flow for unrelated merchant organizations.
3. Enter the exact `STORE.myshopify.com` domain. Save in disabled mode, then **Verify connection** to list locations. Select one location, choose directions and optional customer/order imports, then start in **Audit**. Currency and the store-wide tax-inclusive/exclusive price basis must match WooCommerce. Tax rates are not inferred from matching currencies.
4. Configure webhooks using the native admin button. The receiver is `https://YOUR-WOO-SITE/wp-json/inklura-sync/v1/shopify/webhook`. Choose webhook API version 2026-10 in the app. Product/customer/order/inventory notifications are authenticated against the raw body and configured shop, and persisted before acknowledgment. Duplicate delivery IDs are ignored. Records are fetched again from Shopify rather than trusting delivery order or embedded prices.
5. Review the audit queue and switch to **Live** when ready. Live writes also require the existing Sync license to permit live operation. New imported products are drafts unless publication is explicitly enabled. New exported products are always Shopify drafts.

Secrets are native private options with autoload disabled. Secret inputs are never prefilled, secrets are never returned in diagnostics, and blank secret inputs preserve the stored value. Keep database backups protected. A mapped connection's domain/location cannot be changed in place; migrate connection history explicitly. Disabling retains all mappings, jobs and native history. An authenticated app-uninstalled delivery pauses sync and discards the cached access token.

## Supported records

| Record | Behavior |
| --- | --- |
| Products | Import simple/variable products up to 100 variants. Titles, HTML descriptions (sanitized by WordPress), options, SKUs, the primary barcode, regular/sale prices. Imported variant IDs are durable. Linked title/description/SKU/barcode/price/taxable-flag edits can flow back to Shopify. |
| New Woo products | Explicitly export an existing simple product by Woo ID, or opt into automatic creation on save. Unique app-owned Shopify custom IDs allow recovery after lost create responses. Create as a draft, initialize inventory at zero, then transfer the native count through the journalled inventory operation. Variable creation from Woo, media, collections, taxonomy, weight, tax-rate/class translation, mixed taxable/exempt variants, multi-barcode sets and custom fields are outside this release. |
| Customers | Import registered profiles to customer-role accounts, with generated private passwords and no invitation mail. Never merge by email; a collision stops for identity review. Linked first/last name, email and phone can flow both ways. Shopify owns address updates when a default address is provided. No address, password, login session, marketing consent, tax-exemption or balance is exported. Missing source addresses do not clear an existing Woo address. |
| New Woo customers | Explicitly export by Woo ID, or opt into creation on native registration/save. Shopify's unique app-owned source ID is the upsert key; email is never the matching identifier. Staff and mixed-role accounts are rejected. |
| Stock | One selected location, managed whole quantities. A one-sided change flows to the other side. Concurrent differing counts, management changes, parent-shared stock and unavailable location balances stop for review. No aggregation across warehouses and no fractional quantity rounding. |
| Orders | Shopify → native Woo consultation copies with mapped customer/products, exact component checks and matching native tax rates. Custom Shopify statuses display paid/pending/cancelled/refund state without a new payment. Up to 100 product lines and 20 shipping lines. Order access is normally limited to Shopify's standard recent-order window; this release does not request `read_all_orders`. |
| Refunds/financial edits | Refund notifications refresh source status and total-refunded metadata; no refund is executed or invented in Woo. Changed order financial structure, missing/deleted/custom lines and unmatched tax components require review. Native line identities/history are preserved. |

Shopify product/customer imports become native Woo records and can be captured by the existing Woo/PrestaShop pair under its own native-customer, tax, conflict and license settings. Shopify order consultation copies are excluded from that pair so they cannot enroll as new Woo-source KerAwen financial orders. A direct Shopify/PrestaShop connector, Woo-order export, fulfillment actions, coupon-rule translation and shared Shopify/KerAwen gift-card/store-credit/loyalty checkout are not implemented by this release.

## Recovery and operations

- Webhooks do no Shopify API work before acknowledgment. A worker fetches bounded pages of each enabled resource and retains independent cursors to recover missed notifications. Unchanged source timestamps/native profiles do not create repeated jobs; a six-hour product sweep additionally checks inventory. Old failed/conflicting jobs block newer jobs for that resource; other resources continue.
- Local change hooks enqueue mapped records. Optional native creation hooks are opt-in. Manual retry keeps all identity and conflict checks. Deletion notifications require review and never delete native accounts/products.
- Incoming native writes and local mapping/baseline changes share a database transaction. Inventory pulls lock the native stock row and compare its current count. Outgoing inventory writes use `inventorySetQuantities` with `changeFromQuantity`, an event-specific `@idempotent` key and a persisted intent containing the original arguments. Lost responses replay that key before advancing the baseline. Incomplete intents older than 23 hours require review instead of making a fresh potentially duplicate adjustment. Catalogue/customer write ambiguities or simultaneous edits can require profile review; no unsafe last-writer override is provided.
- New source records use an app-owned `id` metafield definition and lookup-before-create. A create timeout can be recovered by source ID without creating another product/customer. Identity or content changes during recovery require review.
- The regular WP-Cron minute hook runs the Shopify worker. The Woo server CLI `--command=tick` also runs it after the existing pair. Dedicated commands:

```sh
php includes/worker-cli.php --root=/absolute/wordpress --platform=woo --command=shopify-tick
php includes/worker-cli.php --root=/absolute/wordpress --platform=woo --command=shopify-health
```

- The admin queue and worker show internal diagnostic codes only. Rate limits/transient network failures use bounded backoff. A conflict is a request for a data/identity decision, not permission to overwrite native payment/history.

## Validation

`php tests/shopify.php` exercises domain/GID validation, raw-body HMAC, settings, scope-free transport error handling, current token renewal, decimal quantities and concurrent-change decisions. `tests/shopify-native.php` refuses all databases except `wd29woo` at `woo.example.test`; it runs real WooCommerce and InnoDB operations with an injected Shopify API emulator. Run both HPOS and legacy fixtures. The emulator is not evidence that Shopify has accepted the app scopes/schema or that live webhooks have been delivered; record live acceptance separately after installing the app.

API contracts: [Shopify authentication](https://shopify.dev/docs/apps/build/authentication-authorization), [inventory comparison and idempotency](https://shopify.dev/docs/api/admin-graphql/latest/mutations/inventorySetQuantities), [webhook verification](https://shopify.dev/docs/apps/build/webhooks/verify-deliveries), [unique source IDs](https://shopify.dev/docs/apps/build/metafields/working-with-custom-ids).
