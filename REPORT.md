# Inklura Sync (wd29-bridge, WooCommerce side): source reconciliation

Work package WP-P for company-manager#2225 (Le Bruit Qui Court, shop
`shop_2803b345vi`). Written 2026-11-24. Everything here was established
read-only: no write endpoint of the client site, the update server or any
database was called, and nothing was deployed.

## Short answer

| Question | Answer |
| --- | --- |
| Version installed on the client site | **0.7.4**, byte-identical to source commit `e6854a4` and to the published archive (sha256 `63832b72...2f7b`). |
| Canonical source | The upstream git history `webdesign29/woocommerce-prestashop-bridge`, extended by the 0.7.5 to 0.8.11 commits that only existed in `~/kerawen-sync-20261020/sync-woo-shopify-0.8.11.bundle`. Branch `c2225/wpp` now holds all of it in one place. The local checkout `~/src/woocommerce-prestashop-bridge` (0.6.9) is **not** canonical: it is upstream 0.6.7 plus an uncommitted diff that never reached any release. |
| Safe to deploy | **Keep 0.7.4.** No later release adds anything #2225 needs (reservation, Woo loyalty, payment fields). If an upgrade window is agreed, the only reasonable candidate is **0.7.5** (small, CI green, protects Manage's catalogue authority). **Do not click the 0.8.12 update** the client's admin is already offered (see section 6). |

## 1. Evidence for the installed version

1. Issues #2226 to #2228 (check of 29/10/2026): "Inklura Sync 0.7.4 actif, licence active, mode live".
2. Today (24/11), public static files fetched with plain GET requests from
   `https://bruit-qui-court.cms-agence-web.com/wp-content/plugins/woocommerce-prestashop-bridge/`:
   - `readme.txt`: `Stable tag: 0.7.4`; sha256 `3a557047...` is **identical** to `readme.txt` in the 0.7.4 archive and differs from every other 0.7.x archive;
   - `includes/admin-design.js`, `admin-design.css`, `record-panel.js` and `product-links.js` match the 0.7.4 deployment manifest hashes.
   - `.md` files answer 404 (blocked by the server) and PHP cannot be read over HTTP, so only those static files are proven identical. The PHP code is assumed identical from the version header and the matching readable files.
3. The client's plugin folder is on this host (`/home/bruit-qui-court-ueqtm`) but not readable by this account, so no full file-by-file hash was possible. Running `scripts/verify-release-archive.sh` (or a sha256 manifest of that folder) as root would close this gap.

## 2. Candidate trees: what each one really is

| Candidate | Version | Reality |
| --- | --- | --- |
| `~/src/woocommerce-prestashop-bridge` (git, `main` at `591469b`) | header 0.6.9 | Upstream 0.6.7 (`591469b`) plus an **uncommitted** 8-file diff dated 2026-10-09: instant sync after the response (`deliverNow` / `applyReceivedNow`), per-database worker lock name, profile/address capture hooks. **None of it is in any later version** (checked up to 0.8.13); its decimal-stock fix landed separately in 0.7.3. Preserved on branch `c2225/wpp-wip-0.6.9`. Its `origin` tracking refs were 6 weeks behind before this work's fetch. |
| `~/kerawen-sync-20261015/plugin-before` | 0.6.7 | Backup of the **KerAwen test site** before its 0.7.3 deploy. Identical to `591469b`. |
| `~/kerawen-sync-20261015/plugin-before-0.7.4` | **0.7.3**, not 0.7.4 | Backup of the **KerAwen test site** (`/home/kerawen-test-wp`) taken by `deploy-0.7.4.py` *before* it installed 0.7.4. Identical to 0.7.3 (`0ef6e4b`) except a locally edited `OPERATIONS.md`. **Correction to the audit:** this folder is neither the client's copy nor 0.7.4. |
| `~/kerawen-sync-20261015/release-0.7.4/woocommerce-prestashop-bridge-0.7.4.zip` | 0.7.4 | The archive the client runs; 45/45 files identical to `e6854a4`. |
| `~/src/inklura-sync-woo-finance-20261020` (no git) | 0.7.11 | 97/97 files identical to commit `e0fa6f3` (0.7.11), as is `sync-woo-0.7.11-source.tgz`. An export, no own work. |
| `~/kerawen-sync-20261020/*.zip`, `*.tgz`, `*.bundle` | 0.7.5 to 0.8.11 | Archives plus git bundles. The 0.8.11 bundle contains the **real history** 0.1.0 to 0.8.11 (54 commits) descending from upstream `main`. Every 0.7.5 and 0.7.9 to 0.8.11 archive is identical to its commit. |
| `~/kerawen-sync-20261020/private/woocommerce-prestashop-bridge-0.8.12.zip` | 0.8.12 | **The version on the update server today** (same sha256 `9f8868bb...`). No source commit exists; reconstructed as `38c9b4b` on `c2225/wpp`. |
| upstream `review/english-admin-20261102` (`49dc9f0`, open PR #5) | 0.8.13 | Cut from 0.8.11; contains the 0.8.12 discount change plus English-default admin and French translations. Never merged, no archive. |

Other corrections to the audit:
- `ManualRecords` (`manual_records_compare` / `manual_record_apply`, used by the caisse's `catalogue-publish.ts`) is **not** an 0.8.x addition: it exists since 0.6.0 (`3d6df10`) and is in the installed 0.7.4. Between 0.7.4 and 0.8.12 `ManualRecords.php` changes by **one line** (0.7.9 adds `active` to the customer identity group).
- "Inklura Sync has no git checkout" is wrong: upstream git exists, it was just not fetched locally, and 0.7.5 to 0.8.11 lived only in bundles.

## 3. Branches produced (local only, not pushed)

Repository `~/src/woocommerce-prestashop-bridge`, worktree `~/worktrees/c2225-wpp`.

- **`c2225/wpp`**: canonical history. Real upstream commits 0.1.0 to 0.8.11 (one commit per version, from the bundle), then
  - `38c9b4b` release 0.8.12 rebuilt from the published archive (archive has no tests, so tests stay at 0.8.11),
  - `55d9454` merge of upstream `49dc9f0` (0.8.13 review candidate, tree taken as is),
  - this `REPORT.md` and `scripts/verify-release-archive.sh`.
- **`c2225/wpp-releases`**: orphan, linear, **one commit per published archive** (33 commits, 0.2.2 to 0.8.12). Each tree is exactly the archive; each message records archive path, sha256 and the identical source commit (or why none). Use it to diff what was actually shipped.
- **`c2225/wpp-wip-0.6.9`**: `591469b` plus the uncommitted 0.6.9 diff from the main checkout, so it is not lost. Not for deploy.
- Helper refs `refs/wpp/bundle-0.8.{2,7,8,11}` hold the fetched bundle heads (deletable; all their commits are reachable from `c2225/wpp`).

### Version map

`=` means every archive file is identical to that commit.

| Version | Date | Source commit | Archive | Note |
| --- | --- | --- | --- | --- |
| 0.1.0 to 0.2.1 | 09-15 | `d11ee18` to `ba6e888` | none | upstream tags `v0.1.x-rc.1` |
| 0.2.2 | 09-15 | `3253bda` = | dist | |
| 0.3.0, 0.3.1, 0.3.2 | 09-22/23 | none | dist | archive only |
| 0.4.0 | 09-23 | `91a586f` | dist | archive README differs |
| 0.5.0, 0.5.1 | 09-27 | `2f1a960` =, `a47f0b0` = | dist | |
| 0.6.0, 0.6.1, 0.6.2 | 09-27 | `3d6df10` =, `ba7d344` =, `04334b1` = | dist | ManualRecords appears in 0.6.0 |
| 0.6.3 | 09-27 | none | dist | archive only |
| 0.6.4 to 0.6.7 | 10-09 | `2155104` =, `78d33be`, `8d528b6`, `591469b` | 0.6.4 dist | |
| 0.6.8, 0.6.9 | 10-09 | none (uncommitted) | none | `c2225/wpp-wip-0.6.9` |
| 0.7.0, 0.7.1, 0.7.2 | 10-13 | `c7e01cc`, `24e4380`, `35215b4` | none | Woo Marketplace edition |
| 0.7.3 | 10-15 | `0ef6e4b` = | release/ | |
| **0.7.4** | 10-15 | **`e6854a4` =** (upstream `main` merge `2a53f9d`) | release-0.7.4/ | **installed on the client** |
| 0.7.5 | 10-20 | `1adb54b` = | 20261020 | |
| 0.7.6 | 10-20 | none | only PrestaShop companion `wd29woobridge-0.7.6.zip` | no WooCommerce archive found |
| 0.7.7, 0.7.8 | 10-20 | none | 20261020 | archive only; folded into 0.7.9 |
| 0.7.9, 0.7.10, 0.7.11 | 10-20 | `a92a81d` =, `b99104c` =, `e0fa6f3` = | 20261020 | |
| 0.8.0 to 0.8.11 | 10-20/21 | `7cec650` = to `026ea92` = | 20261020 | Shopify connector |
| 0.8.12 | 10-22 | `38c9b4b` (rebuilt) | private/ | **on the update server now** |
| 0.8.13 | 11-02 | `49dc9f0` (open PR #5) | none | not released |

`wd29woobridge-*.zip` archives are the bundled **PrestaShop companion module**, outside this reconciliation.

## 4. What each version after 0.7.4 adds

Code size against 0.7.4 (`includes/` plus main file): 0.7.5 about +60 lines, 0.7.11 +177, 0.8.12 +1,855.

- **0.7.5**: an accepted incoming catalogue import marks older outgoing snapshots of the same product "Superseded by accepted incoming catalog", so an old price is never sent back after a tax recovery or a priority decision. Import and native capture share one lock (`GET_LOCK`, 5 s). Stock, order and other records untouched. *Relevant here:* Manage is the catalogue authority and pushes products through `manual_record_apply`.
- **0.7.6 to 0.7.8** (archive only) then **0.7.9**: customer identity guards (locally changed identity, role or profile becomes a conflict), account deactivation and reactivation sent across (a PrestaShop-side deactivation blocks WooCommerce logins of the imported account), orders keep the registered customer's canonical identity, a native change to a mirrored order becomes a visible conflict. Read-only display of KerAwen points (`KerawenAccount.php`), which needs Commerce Pro and the KerAwen registry: not applicable here. `ManualRecords` adds `active` to the customer fingerprint (changes customer comparisons; the caisse only compares products).
- **0.7.10**: PrestaShop-origin registered customers stay in captures after a Woo purchase.
- **0.7.11**: routes `commerce_order` / `commerce_finance` operations to Commerce Pro when installed (`inklura_commerce_receive`), refuses them otherwise.
- **0.8.0 to 0.8.12**: an independent **Shopify** connection (new `includes/Shopify/*`, new tables created when enabled, webhooks, catalogue/customer/stock/order/photo/coupon sync, Shopify app-proxy account page) plus small Woo core fixes (0.8.5 tag baseline, deferred media writes). Shopify is off by default. 0.8.12 drops subscription-only flags from Shopify discounts.
- **0.8.13** (unreleased): English-default admin, French `.mo`. The `ManualRecords` group label `identité` becomes `I18n::t('identity')` (locale-dependent label); check the comparison display before shipping.

Absent from every version 0.7.4 to 0.8.13: **web stock reservation** (all `reserv` hits are "preserve"), a **WooCommerce loyalty/points producer** for Manage, and **`date_paid`** on order snapshots (`payment_method` is only cleared on mirrors). WEB-03 / WEB-05 / reconciliation work must start from `c2225/wpp`, not from the older trees.

## 5. Caisse compatibility (the client's peer is the caisse, not PrestaShop)

The caisse (`~/bext/sites/pos-inklura-prism`, `sync.ts`, `PROTOCOL_VERSION = 1`) talks as the `ps` side and calls `health`, `tick`, `events` (stock deltas, order handling statuses), `manual_records_compare` and `manual_record_apply` (products). `Protocol::VERSION` is 1 in every version 0.7.4 to 0.8.13 and all these operations exist in all of them: no version breaks the wire format.

**Finding (every version, including the installed one; from code reading, not executed):** the caisse's order handling events (`web-order-handling.ts`: `{kind:"order", key:"woo:order:<n>", payload:{status:"preparing"|"ready"|"collected"|"cancelled", at, by}}`) are **accepted** by the plugin's `events` op (HTTP 200, enqueued) and then **fail at apply**: `Engine::apply` reads `$payload['data']['key']`, finds nothing and throws "Payload identity mismatch.". No plugin version contains `preparing`/`ready`/`collected`. The caisse therefore believes these statuses reached the web shop while they accumulate as failed rows in the plugin queue. Needs a caisse-side or plugin-side fix and a read-only look at the client's plugin failure list. Outside WP-P.

## 6. Deploy safety

- **0.7.4 (installed)**: own CI green (14/14: `php -l`, protocol, manual orders/records, customer guard, processes, actions, admin context, product links, record panel, `node --check`). Keep it.
- **0.7.5 (only candidate)**: CI green (14/14). Changes only the incoming-product apply path and protects Manage's authority. **Not on the update server** (feed jumps from 0.7.4 to 0.8.12), so it would need a manual archive upload after a database and plugin folder backup, rehearsed on a non-client WooCommerce first (KerAwen test or demo WordPress), with client agreement. Nothing in #2225 *requires* it.
- **0.7.9 to 0.7.11**: CI green (0.7.9 16/16). Customer/account behaviour aimed at a PrestaShop peer and Commerce Pro routing: no benefit for a caisse peer, new conflict states to explain. Not recommended for this client.
- **0.8.x / 0.8.12**: not recommended. No source commit for 0.8.12; 1,855 new lines loaded on every request; `tests/record-panel-admin.php` **fails since 0.8.0** (test fake returns the order snapshot for any meta key; fixed only in the unmerged 0.8.13 test), so 0.8.0 to 0.8.12 shipped with a red check; never exercised against a caisse peer.
- **0.8.13**: unreleased review candidate. **0.6.9 WIP**: never released.

### Risk: the updater already offers 0.8.12

`GET https://plugins.inklura.fr/api/update?slug=woocommerce-prestashop-bridge` (public, no licence key) answers `version: 0.8.12`, `last_updated: 2026-10-22`. The client has an active licence, so their WordPress admin can offer a one-click update to 0.8.12 at any time. 0.7.4 contains no `auto_update` code, so it only happens if someone clicks or WordPress plugin auto-updates are on. Decide (Inklura side) whether to warn the client or hold the feed. This work changed nothing there.

## 7. Checks run and limits

- Archive vs commit, file by file (git blob hashes), for every archive: recorded in the `c2225/wpp-releases` commit messages. `scripts/verify-release-archive.sh <zip> <commit>` reproduces any line (exit 0 identical, 1 differs, 2 usage). Exercised: 0.7.4 zip vs `e6854a4` gives 0; 0.7.7 zip vs `a92a81d` gives 1; 0.8.12 zip vs `38c9b4b` gives 0; bad arguments give 2.
- The plugin's own CI commands (`.github/workflows/check.yml`) on exported trees, PHP 8.4.27: 0.7.4 14/14, 0.7.5 14/14, 0.7.9 16/16, 0.8.11 15/16, 0.8.12 15/16 (record-panel-admin), 0.8.13 14/14 (order-review and order-customers also pass).
- **Not run:** the `*-integration.php` / `*-native.php` suites; they need a real WordPress/WooCommerce/MySQL and exit 255 without one in every version, so they prove nothing either way. No end-to-end run against a caisse instance.
- Client PHP files are not hash-verified (no read access, see 1.3).
