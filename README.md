# KramKit EU Price History

> [Guided demo](https://kramkit.com/extensions/eu-price-history/#demo) · [Screenshots](https://kramkit.com/extensions/eu-price-history/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/eu-price-history/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=eu-price-history)

**1.5.0** · Magento Open Source · [Release notes](CHANGELOG.md) · [Recovery guide](docs/Operations.md)

Check a proposed reduction against the public gross prices that applied before the sale. Identify the interval that sets the reference, find gaps, submit the decision for independent review and show the approved saving when the shopper's offer still matches.

A product usually sells for EUR 100. One hour at EUR 80 changes what the next sale can advertise. At EUR 75 the saving against that earlier low is EUR 5, or **6.25%**. A 25% claim is held. A price of EUR 85 cannot support a reduction against EUR 80.

## Choose a workflow

| Task | Where to start |
| --- | --- |
| Bring in earlier prices from an ERP or a previous installation | [Preview and apply a multi-product CSV](docs/Migration.md) |
| Understand why a discount was held | [Read the chart, verify gaps and recheck a price](docs/Review.md) |
| Keep a record of eligible public prices | [Set up automatic capture and check freshness](docs/Capture.md) |
| Find changed or missing prices across SKUs and groups | [Inspect catalog coverage in Admin or CLI](docs/Coverage.md) |
| Compare groups, quantities, public codes and prior prices | [Run the Admin comparison](docs/Comparison.md) |
| Track short-lived group price changes | [Observe hourly and after price reindexing](docs/GroupIndex.md) |
| Show an approved price for a signed-in shopper's selected variant | [Verify configurable products and cart lines](docs/Variants.md) |
| Verify and publish different prices for one SKU | [Review each customer group separately](docs/CustomerGroups.md) |
| Diagnose tiers, quantities and coupon eligibility | [Compare current Magento quotes](docs/PriceMatrix.md) |
| Record a public tier or a no-coupon discount | [Verify tier prices](docs/TierPrices.md) and [cart price rules](docs/CartRules.md) |
| Check a guest price affected by a promotion | [Verify native catalog rules](docs/CatalogRules.md) |
| Let shoppers inspect the preceding public prices | [Enable product page and listing charts](docs/ShopperChart.md) |
| Recheck approved campaigns after price or stock updates | [Run the live campaign monitor](docs/Monitor.md) |
| Present a reviewed offer on other sales surfaces | [Check catalog, cart, GraphQL and feed integration](docs/Surfaces.md) |

## Before you start

Use one store view per seller, channel and public tax destination. Check one unit for a guest or a verified signed-in group. Signed-in offers require separately reviewed history and a store-view opt-in. The merchant must verify prices, stock eligibility, tax, public codes, other promotional copy and the applicability of [market policies](docs/Policies.md). No module can certify a merchant's legal compliance. Leave display and automatic capture off until the scope has been verified.

- **Germany, metropolitan France and Poland** have versioned market profiles. A blank country retains the original technical check over 720 elapsed hours. It cannot authorize publication.
- **Simple products and variations** use the exact saleable simple SKU without custom options. Use the selected child of a configurable or grouped product. Each bundle requires an exact combination. A parent minimum cannot stand in for a shopper's choice.
- **Currencies** have separate histories. Supply actual public amounts in each currency. A current rate cannot reconstruct past selling prices. Automatic capture is for the website base currency.
- **Advertised vouchers** require an independently reviewed code, an unrestricted primary coupon for the selected group and a matching single-line cart. Keep private, negotiated and conditional prices outside the public evidence. Do not submit confidential codes.
- **Scope limits** include guest-only automatic evidence, feeds and GraphQL, dedicated tax markets and supported Magento price renderers. Shopper output is disabled for catalog staging, restricted catalog permissions and shared catalogs. Validate custom themes, price plugins, feeds and tax integrations separately.

## Install

Use PHP 8.2 or newer, a supported PHP and Magento combination, BCMath, Intl, JSON and the components in [composer.json](composer.json). Local acceptance used Magento Open Source 2.4.9 and MySQL 8.4. Back up code, configuration and database before changing the installed version. For existing installs read [Upgrade and recovery](docs/Operations.md) first.

Extract the archive into an empty `app/code/KramKit/EuPriceHistory` directory in the build. Run the following from the Magento root. Adapt compilation and static deployment to the normal deployment process.

```sh
bin/magento module:enable KramKit_EuPriceHistory
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f en_US
bin/magento cache:clean config layout block_html full_page
bin/magento list kramkit:price-history
```

## Rehearse a reduction

Use store code `default`, currency EUR, destination DE and a simple product with SKU `ALPINE-1`. Create a UTF-8 CSV outside the web root. These historical dates are for a calculation exercise. To publish a new campaign, supply the actual ledger, reduction timestamp, current gross offer and a future end.

```csv
store,sku,currency,from_utc,until_utc,gross_price,source,country,selection
default,ALPINE-1,EUR,2026-10-01T12:00:00Z,2026-11-10T12:00:00Z,100,ERP/before,DE,
default,ALPINE-1,EUR,2026-11-10T12:00:00Z,2026-11-10T13:00:00Z,80,ERP/flash,DE,
default,ALPINE-1,EUR,2026-11-10T13:00:00Z,2026-11-27T09:00:00Z,100,ERP/after,DE,
default,ALPINE-1,EUR,2026-11-27T09:00:00Z,2026-11-30T09:00:00Z,75,ERP/sale,DE,
```

Preview the import before applying it. Check the supplied store, currency, SKU and count. A dry run leaves the ledger unchanged.

```sh
bin/magento kramkit:price-history:import default ALPINE-1 /private/ledger.csv --country=DE
bin/magento kramkit:price-history:import default ALPINE-1 /private/ledger.csv --country=DE --apply
bin/magento kramkit:price-history:check default ALPINE-1 2026-11-27T09:00:00Z 75 --country=DE --claim=25
bin/magento kramkit:price-history:check default ALPINE-1 2026-11-27T09:00:00Z 75 --country=DE --claim=6.25
```

The checks return `overstated` and `supported` respectively. Both identify `ERP/flash`. The current price starts exactly at the boundary and stays outside the history. Omit the claim for a price-only check. Use `--currency=USD` for a separate eligible currency and `--selection='1=1*1,2=2*1'` for a bundle. Quote the selection in CSV when it contains commas. Use ascending option and selection IDs, unique selection IDs and integer quantities. The original seven-column header through `source` is reserved for unscoped history.

## Results

The command writes JSON with scope, UTC boundaries, price, percentage, intersecting source intervals and a diagnostic index summary. Run a fresh check to see corrections. Campaign submission separately freezes the evidence.

| Status | Action |
| --- | --- |
| `supported` | The offer is below the documented minimum. An optional claim matches the calculated saving truncated to two percentage decimals. Check scope and presentation before use. |
| `overstated` or `understated` | Compare the claim with `percent_floor` and review the amount or advertised percentage. |
| `no_reduction` | The proposed price equals or exceeds the prior low. A zero prior price also gives this result. |
| `incomplete` | Inspect the first missing interval. With partial evidence, `max_possible_percent` is a planning ceiling using the lowest known interval. A lower [unconfirmed observation](docs/Review.md) suppresses that ceiling and flags the time to investigate. The check withholds the reference until the full interval is covered. |

Market outcomes `policy_review` and `policy_exempt` withhold the claim. See the [policy guide](docs/Policies.md) for approval fields and rule examples.

A held result exits with 2. Input and execution errors exit nonzero. Treat only a successful command with a valid supported result as a positive calculation. A future start leaves part of the window open. Check again after actual history reaches the start. The 0.01–100 percentage input uses a decimal point and omits the percent sign.

## Review an entire campaign

Provide an absolute path to a UTF-8 CSV in this format. The plan command streams JSON lines in input order, then writes a summary by status. It checks the standard profile for the supplied country. It creates no campaigns and changes no product prices.

```csv
sku,start,offer,claim,country,currency,selection
ALPINE-1,2026-11-27T09:00:00Z,75,25,DE,EUR,
ALPINE-1,2026-11-27T09:00:00Z,75,6.25,DE,EUR,
```

```sh
bin/magento kramkit:price-history:plan default /private/plan.csv
bin/magento kramkit:price-history:plan default /private/plan.csv --issues-only
```

Use `--issues-only` to list held and invalid rows. The summary counts every row. Exit 0 means all rows were supported. Exit 2 indicates at least one held or invalid row. Check for the summary before accepting a file as completely processed.

Rows with a verified minimum include `reference_from_utc` and `reference_until_utc` for the determining interval within the window. When a percentage is requested, `price_ceiling_for_claim` gives the highest four-place gross amount that reproduces it. For example, against a reference of 0.5000, neither 0.3333 nor 0.3334 produces 33.33%. The field `price_target_unavailable` flags cases where no exact target exists.

The command reads 100 records at a time. For best throughput keep offers with the same start, destination, currency, selection and [customer group](docs/CustomerGroups.md) together. Dense histories use smaller reads. A single plan can span several reads of a changing catalog. Always recheck the final offer during approval.

## Approve and display

1. Select the public tax destination at **Stores → Configuration → KramKit → EU Price History**. Review [automatic evidence](docs/Capture.md) before enabling it. Imported evidence can support campaigns with automatic capture off.
2. Open **Catalog → Inventory → EU Price History**. Choose the store, customer group and market. Enter the exact SKU, original UTC start, proposed gross amount and optional advertised percentage. Expand the details for a currency, bundle, public voucher or reviewed exception. Choose **Check reduction**.
3. Review the source rows and missing periods. Correct a wrong imported amount by appending a new price and source reference. Overlapping pending and active campaigns in that scope are invalidated. Fill missing periods with a reviewed import.
4. Add a future end and choose **Submit for independent review**. A different administrator opens the campaign, verifies the complete proposal and selects **Recheck cart and approve**. Approval repeats the check and compares an unsaved quote for the selected group to the amount. Resolve conflicting campaigns first.
5. Turn on **Show Approved Campaigns** for the tested view. Verify eligible and ineligible prices in a signed-out session. For group offers also enable **Show Approved Signed-in Group Offers** at store view level and verify a member of each target group. The module leaves product prices, tax configuration, cart discounts and catalog rules under merchant control. See [shopper surfaces](docs/Surfaces.md) for how native crossed-out prices are hidden, disclosure refresh, GraphQL and feeds.
6. Check the dashboard, export the record and replay the calculation. [Operations](docs/Operations.md) covers permissions, expiry, recovery, archive handling and safe withdrawal.

## Evidence contract

- The `import` command accepts one exact SKU and store per file, up to 2 MiB and 5,000 records. The [`migrate` command](docs/Migration.md) accepts multiple SKUs in one store, up to 16 MiB and 50,000 records. Use an ASCII source reference of up to 128 characters starting with a letter or digit and continuing with letters, digits, period, underscore, colon, slash or hyphen. Keep personal data and credentials out of the reference.
- Intervals include their start and exclude their end. Adjacent intervals meet at the same timestamp. An interval already active at the beginning counts. Gaps may be filled later. Future evidence, zero duration, incompatible scopes and overlapping intervals are rejected.
- Import validates the batch before writing. Exact replays are idempotent, including normalized decimal amounts. A changed price or source for an existing interval conflicts. An applied import locks the product and assignment during its transaction. Corrections preserve the original row and every amendment. Replaying an original import cannot undo corrections. Review every batch against the source before applying.
- The ledger retains its records until the operator removes them through a separate data lifecycle process. Keep store and product identity stable during evaluation. Changes to the seller, tax market or availability must be reflected by the evidence provider. A continuous row is an assertion that the offer actually applied throughout its duration.

## Verification

Run from a Magento installation containing PHPUnit and the module in app/code. Generate the Magento factories first with the normal compilation step. The optional storefront scheduler tests run separately with Node.js 22 or later and its built-in test runner.

```sh
node --test app/code/KramKit/EuPriceHistory/Test/Frontend/listing.test.js
```

Run the PHP unit suite from the Magento root.

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/code/KramKit/EuPriceHistory/Test/bootstrap.php app/code/KramKit/EuPriceHistory/Test/Unit
```

The optional integration check uses a real active simple-product campaign without a voucher. Run it only on an isolated store where guest display is enabled and the current quote matches the approved offer. Supply the actual campaign ID. For the currency regression example, EUR 75 converts to USD 90 at a fixture rate of 1.20. Omit the currency and converted amount variables to skip that assertion.

```sh
KRAMKIT_TEST_CAMPAIGN_ID=3 KRAMKIT_TEST_CURRENCY=USD KRAMKIT_TEST_CONVERTED_OFFER=90.00 \
    vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php \
    app/code/KramKit/EuPriceHistory/Test/Integration/GuestCampaignTest.php
```

On a disposable database, test range boundaries, partial changes, interruptions and recovery with the command below. It writes temporary evidence in a transaction, rolls back the transaction and verifies cleanup. The database may advance its automatic ID sequence.

```sh
KRAMKIT_TEST_CAPTURE_ROLLBACK=1 vendor/bin/phpunit --no-configuration --do-not-cache-result \
    --bootstrap app/bootstrap.php app/code/KramKit/EuPriceHistory/Test/Integration/CaptureLedgerTest.php
```

The optional planning parity test uses a disposable Magento Open Source catalog with default store and website IDs of 1, EUR as its base currency, an empty test scope and product IDs below 2,047. It inserts synthetic products and intervals inside a rolled-back transaction. Use a disposable installation because automatic ID sequences can advance.

```sh
KRAMKIT_TEST_PLAN_ROLLBACK=1 vendor/bin/phpunit --no-configuration --do-not-cache-result \
    --bootstrap app/bootstrap.php app/code/KramKit/EuPriceHistory/Test/Integration/PlanParityTest.php
```

The audience test requires an unused simple SKU in the disposable EUR store, country DE and groups 0, 1 and 2 available on website 1. It verifies group-specific imports, corrections, overlapping observation timestamps, daily ranges and UTC boundaries, planning, website exclusion and rollback.

```sh
KRAMKIT_TEST_GROUP_ROLLBACK=1 KRAMKIT_TEST_GROUP_SKU=ALPINE-10 \
    vendor/bin/phpunit --no-configuration --do-not-cache-result \
    --bootstrap app/bootstrap.php app/code/KramKit/EuPriceHistory/Test/Integration/AudienceLedgerTest.php
```
