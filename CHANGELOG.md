# Release notes

## 1.5.0 · 2026-12-29

- Added [Catalog price coverage](docs/Coverage.md) in Admin and CLI. Review up to 100 SKUs across six customer groups per page. Check current index amounts, daily freshness, latest changes and recent ranges in a batch.
- Added an [EU Price History action on saved products](docs/Comparison.md) and links from coverage findings. Choose a linked simple child for a configurable product.
- Added optional [listing charts](docs/ShopperChart.md#product-listings) for eligible simple products. Opening a card rechecks the offer and loads its periods on demand. Initial page loads avoid a second lookup while restored pages recheck offers.
- Retained the existing ledger schema, campaign approvals and check permission. The new listing setting defaults to off. Follow the [upgrade steps](docs/Operations.md#moving-from-14).

## 1.4.0 · 2026-12-29

- Added [Compare group prices](docs/Comparison.md) in Admin. Compare up to 24 current group, quantity and coupon quotes with distinct single-unit prior prices and daily index ranges. Coupon variants share a historical read per group.
- Added opt-in [observations after price reindexing](docs/GroupIndex.md). Partial publications use only the processed product IDs. Unchanged group prices produce no new reading within the same UTC day.
- Extended signed-in presentation to [configurable product selections and verified cart lines](docs/Variants.md). Each child needs a matching group approval.
- Added touch and keyboard inspection of the [shopper chart](docs/ShopperChart.md), highlighted the selected period and kept amounts together on narrow screens.
- Existing ledgers and approvals remain in place. Follow the [upgrade steps](docs/Operations.md#moving-from-13) to rebuild generated classes and static assets.

## 1.3.0 · 2026-12-29

- Added [customer group histories](docs/CustomerGroups.md) to migration, checks, bulk planning, corrections, independent review, monitoring and optional signed-in display. The group comes from verified session and membership data. Existing guest histories and approvals retain their original scope.
- Added optional hourly index observations for selected signed-in groups. A daily baseline and subsequent price changes are retained as diagnostics, separate from approved selling prices.
- Added a [quote comparison command](docs/PriceMatrix.md) for group, quantity and coupon combinations. It reports payable amounts, cart discounts, applied rules and holds without saving the quotes.
- Extended automatic guest capture to eligible [tier prices](docs/TierPrices.md) and [no-coupon cart discounts](docs/CartRules.md). Unsupported active guest rules interrupt evidence. Group-only, future and coupon-only rules no longer block unrelated guest capture.
- Batched cart publication reads by selection and verified discounted single-line offers against Magento totals. The cart discloses the payable amount after the discount.

Run the [1.2 upgrade steps](docs/Operations.md) before enabling the new version. The schema changes require a database upgrade.

## 1.2.0 · 2026-12-29

- Added an Admin and CLI warning when a brief, unconfirmed price could make a provisional discount misleading. The warning identifies the amount and timestamp for investigation.
- Added optional [shopper price history](docs/ShopperChart.md) on product pages. Eligible new proposals include a bounded series of approved gross prices. Public output omits internal sources, corrections and actor details. Earlier approvals keep their original presentation.
- Added automatic [guest catalog rule capture](docs/CatalogRules.md). It checks date, website, guest assignment, rule price and the current product index in each range. A conflicting special price or incomplete publication prevents a new price interval.
- Batched campaign planning across compatible rows. Dense batches split until all relevant evidence can be inspected. The `--issues-only` switch filters the output while retaining the full summary. Reports include the exact reference interval and withhold targets that cannot produce the stated claim.
- Approval now verifies that the saved public fields and fingerprint still match the proposed evidence. Monitoring compares the opt-in series with the frozen history independently of current visibility.

Review [upgrade and recovery](docs/Operations.md) before enabling the new version. No database schema changes are required from 1.1.0.

## 1.1.0 · 2026-12-29

- Added a [price history chart and exact interval table](docs/Review.md) to reduction checks and frozen proposals. Merchants can see gaps, corrected prices and the interval that limits a claim. The check suggests a percentage and, where possible, a price to test again.
- Added [multi-product CSV migration](docs/Migration.md) with a preview, conflict diagnostics, one transaction per file and safe replay after corrections.
- Added a [read-only campaign monitor](docs/Monitor.md) with bounded scans, resume cursors, restricted output and guest cart verification.
- Replaced repetitive writes for unchanged offers with per-store range checkpoints. Automatic capture checks availability, rules, native prices and indexes again on every pass. It releases the mutation lock between ranges and measures freshness from the first range of the last full scan.
- Combined lookup and live verification for eligible base-currency guest listings. Other contexts retain separate checks.

Run the [upgrade procedure](docs/Operations.md) before using this version. It adds a checkpoint table and a campaign index. Rebuild static assets for the Admin review screen. This local distribution is intended for merchant evaluation.

## 1.0.0 · 2026-12-29

- Added separate destination, currency and bundle ledgers, reviewed corrections, a streaming campaign plan and automatic evidence with explicit interruptions.
- Added versioned market profiles for Germany, metropolitan France and Poland with local time boundaries, reviewed exceptions and unit price calculations.
- Added independent Admin approval, a guest quote recheck, scoped withdrawal, frozen source intervals, JSON export and offline calculation replay.
- Added guest price disclosures for supported Magento and Hyvä price blocks, cart lines, a batched GraphQL field and a PHP feed adapter.
- Added capture health, bounded retention and an upgrade path for the original two tables. Legacy intervals remain unscoped. The capture setting now controls minute reconciliation. Review it before upgrading.

This is a local distribution. Public release qualification, merchant validation and additional platform combinations are tracked separately.

## 0.1.0-alpha.1 · 2026-12-29

- Added a read-only reduction check in Catalog and a JSON command for the same calculation.
- Added scope-checked, transaction-safe CSV import of public gross price intervals with preview and replay protection.
- Added a 30-day UTC window, a traceable minimum, percentage comparison and a planning ceiling for incomplete history.
- Added on-demand and optional hourly Magento guest index sampling with separate 45-day cleanup.

This local alpha covers simple products without options and a single guest offer per store view in base currency. Public storefront display, automatic evidence reconstruction and market-specific policies remain planned.
