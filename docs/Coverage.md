# Catalog price coverage

A buyer planning a sale needs to find the products whose prices have moved since the last observation. In **Catalog → Inventory → EU Price History → Catalog price coverage**, choose an active store view and one to six customer groups available on its website. Use the existing permission to check prices.

Enter up to 100 exact simple or configurable child SKUs, one on each line. Leave the list empty to browse simple products without custom options in ascending product ID order. Each page covers up to 100 products. A page can have no findings and still have a **Next products** button. The totals count all checks on the page even when current rows are hidden.

## Investigate a finding

For each product and group, the report compares the current Magento final price index with the latest reading from the last 30 UTC dates through the time of the request. It shows the low, high and number of readings within the same store view, website, SKU, product ID, base currency and group. A renamed SKU cannot borrow old observations. Index values retain up to six decimal places.

| Status in JSON | What to do |
| --- | --- |
| `sku_unavailable` | Check spelling, case, website assignment, product type and custom options. For a configurable product use a child SKU. |
| `index_pending` | Check the indexers and retry after publication. Current amounts are withheld if readiness changed during the read. |
| `price_unavailable` | Verify that the product is enabled for this view and has a current group price in the index. |
| `no_readings` | Check [observation settings and scheduling](GroupIndex.md). Earlier readings outside this window do not count. |
| `decreased` or `increased` | Compare the previous and current amounts. A change takes precedence over a missing reading today. |
| `not_seen_today` | The price matches an older reading. Check today's collection before relying on it. |
| `current` | The latest reading is from today and its amount matches. Gaps between observations can still exist. |

For example, a guest reading of EUR 16 and a current index of EUR 15 indicate a decrease. A member may simultaneously see an increase from EUR 10 to EUR 12. Use **Compare** on the affected row to open [Compare group prices](Comparison.md) with the saved SKU, store view and group. Pick the destination, selling currency, quantities and optional reduction timestamp before running live quotes.

Index observations exclude cart discounts. They cannot establish stock, the shopper's tax-inclusive total, continuous history or eligibility for a published reduction. These checks leave the ledger, proposals and index unchanged.

## Automated review

```sh
bin/magento kramkit:price-history:coverage default --groups=0,1,2 --sku=ALPINE-1 --sku=ALPINE-2
bin/magento kramkit:price-history:coverage default --groups=0,1 --attention
bin/magento kramkit:price-history:coverage default --groups=0,1 --attention --after-id=1234
```

Read the single JSON object. Use `next_after_id` as the next cursor until it is null. Keep the store and group list fixed across pages. Explicit SKU lists cannot use a nonzero cursor. The default group is guest (0). Repeated SKUs and groups produce one row per distinct pair. An omitted group has no row. A malformed or excluded group rejects the request.

Exit 0 means every row on this page is current or the page is empty. Exit 2 means that at least one finding needs review. Both permit continuation. Exit 1 signals invalid input or a failed read. The `--attention` option removes current rows from `rows`, preserving the page totals and cursor. Process each page promptly because the catalog can change between requests.
