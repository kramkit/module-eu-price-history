# Observe signed-in group prices after reindexing

Magento's catalog price index can publish a group price and replace it before the next hourly observation. Reindex observations add a chance to capture that short-lived amount. Each observation records the indexed final price in the website base currency for an enabled simple product without options, in the exact store view and signed-in customer group.

## Enable observations

1. Open **Stores → Configuration → KramKit → EU Price History** at the exact store view.
2. Select the signed-in groups for that website in **Observe Hourly Group Index Prices**.
3. Set **Observe Group Prices After Reindexing** to **Yes** and save. This setting defaults to **No**. Use the same store view and group when checking the diagnostic history in **Catalog → Inventory → EU Price History**.

To verify the setup on a test store, capture a baseline with the [group capture command](CustomerGroups.md#observe-the-price-index-hourly). Change a quantity-one tier for a selected group on an enabled simple SKU. Let Magento publish the index in its configured mode. Check the diagnostic count and latest sample for the same group, then restore the price and check again after another successful publication. Allow a new UTC second for each observation. Repeating a reindex at an unchanged price adds no sample within the same UTC day.

## Coverage and timing

- Update on Save and scheduled price indexing check only the product IDs processed by the native action. Scheduled checks wait until the materialized view saves its new version. A full price reindex checks the eligible catalog for each selected store and group.
- The module waits for the native publication to succeed and for any surrounding Magento database transaction to commit. Rollbacks and failed publications produce no observation. Each check reads the live index, so a later publication can supersede a value before a check reads it.
- Disabled stores and groups excluded from the website are ineligible. The price, rule and inventory indexes must be ready. If pending index work or another group observation prevents the check, the hourly job can still pick up the current indexed price later. Observation failures are logged separately from the native operation.
- Checks run synchronously after native publication. Measure the extra work on a test store before enabling large group selections. Full reindexes scan the eligible products in batches for each selected store and group.
- The existing sample key retains one value per scope and UTC second. The first value each UTC day and later changes observed in distinct seconds contribute to the diagnostic count and minimum. A price can appear and disappear between observable publications, and an absent row cannot establish when a price ended.

The history covers catalog index observations. Use the [quote comparison](PriceMatrix.md) for taxes, cart adjustments and quantity checks. Supply [reviewed intervals](CustomerGroups.md#import-and-check-the-history) for signed-in price reductions. Group observations never authorize an approved reference or fill a gap in the evidence.
