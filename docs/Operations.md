# Running EU Price History

## Upgrade and recovery

1. Rehearse on an isolated copy. Record the active code version and export the current configuration, database and any approved evidence outside the public web root. Verify that a second database can be restored. Keep the original code and matching configuration for rollback.
2. If upgrading from 0.1.0-alpha.1, turn off hourly samples at every scope before replacing the module. The same setting now opts a view into minute reconciliation. Pause scheduled work during the code and schema change. Retain the legacy `kramkit_eu_price_sample` and `kramkit_eu_price_interval` tables.
3. Install the new code using the [installation steps](../README.md). Run `bin/magento setup:db:status`. Upgrading from the alpha also adds country and selection, automatic segments, capture status, corrections and campaigns. Legacy rows keep empty scope values. Version 1.1 adds a range checkpoint table and an index on campaign store, status and ID. Allow time for index creation on large archives. Magento applies the configured table prefix.
4. Review existing prices in the legacy scope. Import a reviewed ledger for each market and currency. Verify the market, tax display, quote totals and current index states. Resume normal scheduling after the installation check. Enable automatic capture only for reviewed stores that meet the [capture requirements](Capture.md).
5. For a display issue, switch off **Show Approved Campaigns**, clean block HTML, layout and full-page caches, purge the relevant reverse-proxy pages and verify a fresh guest session. For a single wrong campaign select **Withdraw**. The public lookup excludes withdrawn, invalidated and expired records. Open tabs can take up to a refresh cycle to clear after early withdrawal.
6. For a full rollback stop writes and scheduled work, preserve newer evidence separately and restore the matched application, configuration and database snapshot together. Rebuild generated code, static assets and indexes using the usual deployment procedure. Check prices, sample counts and store configuration in isolation before resuming traffic. Reconcile any orders or catalog changes made after the snapshot before restoring a live database. Running old schema declarations on new evidence risks losing columns or records.

### Moving from 1.4

Version 1.5 uses the existing database schema and permissions. Replace the code on a clean build, run setup and database status checks, regenerate dependency injection metadata and deploy frontend and Admin assets. Clean configuration, layout, block HTML and full-page caches and refresh any proxy cache. Verify a previously approved offer, then open a saved product and check the **EU Price History** action. Confirm a known group in [Catalog price coverage](Coverage.md). No new collector is required.

The [listing chart](ShopperChart.md#product-listings) is off by default. Enable it for one store view with an existing approved chart. Test a category, search and a signed-in session before extending the rollout. To remove the listing disclosure alone, turn off the listing setting and refresh caches. The product page setting and approved history can remain in place.

### Moving from 1.3

No database schema change is required. Use the existing installation steps on a clean build, regenerate dependency injection and interception metadata and deploy the frontend and Admin static assets for each active locale. Refresh configuration, layout, block HTML and full-page caches. Confirm database status, then run the campaign monitor.

Existing group approvals can now appear on eligible [configurable selections](Variants.md) when signed-in display is enabled. Verify parent links and test two customer groups before exposing the updated storefront. Check [Admin comparisons](Comparison.md) with the same check permission. [Observation after reindexing](GroupIndex.md) defaults to off. Test publication time with a small group selection before enabling it in production. Turning this option off leaves hourly observations and reviewed evidence intact.

### Moving from 1.2

Pause scheduled capture and evidence writes. Review [tier prices](TierPrices.md) and [cart rules](CartRules.md) before resuming. Existing capture settings can make previously excluded SKUs or stores eligible. Disable capture for any store that cannot confirm the gross guest amount or complete a scan within the freshness window.

Deploy to a clean build with fresh generated classes, interception metadata and static assets. Run `setup:upgrade` and verify `setup:db:status`. The interval, campaign and index sample tables gain a `customer_group_id` column defaulting to zero. The manual interval uniqueness key and the sample primary key gain the group dimension. Allow time to rebuild the index. Keep the matched database backup for recovery. Reverting only the code would mix separate histories.

Recheck a saved guest campaign, review the monitor and verify two capture passes. Signed-in display and hourly group observations default to off. Confirm [group assignments, imported evidence and the store-view switch](CustomerGroups.md) before enabling it. Clean configuration, layout, block and full-page caches and refresh any reverse proxy after deployment.

### Moving from 1.1

Existing catalog capture settings remain in effect. A store previously held solely because of a Catalog Price Rule can start collecting eligible public prices after upgrade. Review [rule eligibility](CatalogRules.md) and disable capture in any store that cannot attest to the native guest amount. Keep imported history for any missing dates.

Run the installation steps and rebuild interception metadata and frontend assets in a clean output directory. Test a previously approved campaign with the monitor. Product page charts default to off and apply only to eligible proposals submitted with the setting enabled. Follow [shopper chart setup](ShopperChart.md) and confirm the guest offer, chart and withdrawal on a signed-out product page.

### Moving from 1.0

Pause scheduled capture and catalog writers during the schema change. Keep the existing automatic intervals. The first complete pass compares them with current qualifying offers before creating any reusable range checkpoints. A long pause creates a gap. After upgrading, review capture health, the first two passes, a frozen campaign and the [monitor report](Monitor.md). Deploy static content to a clean output directory. An incremental deployment can retain the older chart script. Check that the [evidence table](Review.md) is usable with and without the chart. Rehearse restoration on a copy before changing a live database.

## Roles

Grant the minimum required Magento ACL resources. The Admin screen spans all active store views. Grant `KramKit_EuPriceHistory::check` only to people authorized for that scope. This includes viewing source history and the frozen proposal. Additional permissions control actions.

| Suffix after `KramKit_EuPriceHistory::` | Capability |
| --- | --- |
| `check` | View the dashboard and detailed evidence and check a price |
| `submit` | Create pending proposals on the check screen |
| `approve` | Recheck a proposal, approve another person's submission or withdraw a campaign |
| `correct` | Append a new price and source to an imported interval |
| `export` | Download the campaign record as JSON |
| `config` | Manage settings with the corresponding Magento configuration permissions |

Keep submission, correction and approval roles separate. The application enforces distinct Magento user IDs for submission and approval. The external review reference for a market exception is a merchant attestation. Verify its identity and supporting documents independently. Restrict production shell access because Magento CLI users can use the import and audit commands directly.

## Audit trail

Run the examples as a restricted operator. Prepare a private directory with access limited to the reviewer. Use the campaign ID from the Admin dashboard.

```sh
umask 077
bin/magento kramkit:price-history:audit health
bin/magento kramkit:price-history:audit export 1 > /private/campaign-1.json
bin/magento kramkit:price-history:audit replay /private/campaign-1.json
```

Replay uses the archived request, policy and source intervals. It can run on a compatible installation without the original product or ledger. It verifies the stored snapshot checksum and repeats the calculation. A matching checksum detects accidental changes. It cannot authenticate the author or prevent someone with write access from replacing the archive and checksum together. Store exports with independent access controls and a retention policy. The current cart and present-day eligibility require a separate live check.

The campaign keeps the original calculation when the public display ends or evidence is corrected. An identical submission reuses its open record. An overlapping edit invalidates pending and active campaigns. A correction must reference the current revision. Replace invalidated approvals with a new submission and review. Expiry is evaluated at read time, so a historical approval can retain the status `active` after its display window closes.

## Health and capacity

The dashboard and `audit health` report the active view, current blocker, latest attempt, latest completed reconciliation, observed products and eligible count. Inspect each store. A stale result calls for a cron, lock, catalog or index investigation. A scheduled capture can finish normally with a blocked scope. Monitor its status and counts as well as process exit codes.

The reconciliation job is scheduled once a minute. It processes stores in sequence, using a separate transaction and lock for each range of 2,048 product IDs. Catalog updates and reconciliation share a lock with a 30-second acquisition limit. Broad changes still close all affected open intervals. Large catalogs resume on the next sweep. Measure update latency and the time between actual checks of the same range, including queue delays, index work and overlapping jobs. If the combined schedule misses the 180-second freshness limit, use reviewed imports. The first range of the last completed scan sets the health clock.

Hourly pruning at minute 37 removes diagnostic samples older than 45 days and automatic intervals whose last checkpoint is older than 90 days, in bounded batches. Monitor growth if deletion falls behind. Import and correction records and frozen campaigns have no automatic expiry. Keep them according to the merchant's legal and operational retention policy. Test restoration and replay before removing historical data. Avoid personal data in source identifiers, approval references or filenames.
