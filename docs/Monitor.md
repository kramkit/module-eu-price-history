# Live campaign monitoring

Run the monitor on a Magento application host after scheduled price, rule, and inventory indexing. Use the exact storefront code. The command examines campaigns with active status whose start has arrived and whose end is still in the future.

```sh
bin/magento kramkit:price-history:monitor example_de
bin/magento kramkit:price-history:monitor example_de --campaign-id=42
bin/magento kramkit:price-history:monitor example_de --limit=25 --after-id=42
```

The monitor reads the live catalog, configuration, index state, and campaign archive. It calculates an unsaved, single-line quote for the campaign's customer group for one unit of the approved selection at the campaign's destination and currency. It checks the effective coupon internally where applicable. The command leaves campaign records, evidence, and shopper quotes untouched. Review a finding in the Admin campaign workflow before deciding whether to withdraw or replace a campaign.

## Reports and pagination

The command emits one JSON object. The `format` field is `1`. `store` contains the resolved storefront code and `as_of_utc` gives the cutoff used for the page's campaign window. Campaign IDs and cursors are decimal strings. `scanned` counts live candidates inspected, including attempts that failed. `affected` counts campaigns for which at least one finding was reported. Each entry in `findings` contains only `campaign_id` and fixed diagnostic `codes`. The report omits archived evidence, coupon values, quote totals, shopper information, and administrator details.

| Exit | Meaning |
| --- | --- |
| `0` | Complete for the requested range or campaign, with no findings. |
| `1` | Complete for the requested range or campaign, with findings to review. |
| `2` | Incomplete scan or command error. Findings already reported still require review. |

For a scheduled check, start without a cursor and accumulate findings across all pages. When `next_after_id` has a value, pass that value to `--after-id` with the same store. `--campaign-id` and `--after-id` are mutually exclusive. An exact campaign outside the selected store's current live set produces `campaign_not_live`.

A page evaluates up to `--limit` live campaigns, with a default of 25 and a maximum of 100. It examines at most four times that many active-status candidates plus a lookahead row. `candidates_examined` also counts expired and future candidates skipped by the live-window check. A page can have a continuation even when it finds no live campaigns. Archives are read one at a time and checked up to 1 MiB per campaign.

`complete` is false while a continuation exists, if a page-level error occurred, or if `incomplete_campaigns` is greater than zero. A known blocker such as an unavailable currency or an index hold is a finding. It counts as a completed assessment of that blocker even though the monitor skips a quote that cannot establish a reliable price. Rerun after fixing the blocker.

## Finding codes

The existing `guest_quote_*` and `guest_coupon_unavailable` codes also describe checks for the campaign's signed-in group. Review the group in Admin.

| Code | Review |
| --- | --- |
| `product_missing` | Locate the former product in the campaign record. A replacement with the same SKU needs its own reviewed evidence and campaign. |
| `product_identity_changed` | Check the exact SKU, product type, and addition of custom options. Review whether the campaign still applies to the same purchasable offer. |
| `product_website_unassigned`, `store_website_changed` | Confirm current product and store assignment to the approved website. |
| `approval_invalid` | In the Admin, confirm distinct author and approver records and the approval timestamp. |
| `policy_archive_invalid` | Review the campaign's frozen scope, fingerprint, policy version, dates, and replay in the restricted audit workflow. |
| `archive_size_limit` | Review the larger archive in the restricted audit workflow. The monitor could not verify it within its size limit. |
| `display_projection_changed` | Compare the published display fields with the replayed decision. Review the campaign before publishing a replacement. |
| `group_display_disabled` | Verify the signed-in group switch at the exact store view before publishing a group offer. |
| `market_changed` | Check that the configured market still matches the approved destination. |
| `store_inactive`, `display_disabled`, `display_scope_unsupported` | Check store activity, the module's display setting, fixed product taxes, and storefront compatibility. |
| `cart_gross_display_held`, `catalog_gross_display_held` | Check the configured tax display for that surface. Catalog checks apply to campaigns without a coupon. |
| `catalog_market_held` | Check whether the default guest tax country used by the catalog matches the approved destination. |
| `currency_unavailable` | Check allowed storefront currencies and the required exchange rate. |
| `index_hold` | Wait for the price, catalog rule, and inventory indexes and scheduled views to finish and rerun the monitor. |
| `guest_quote_amount_changed` | Recheck the current group offer, discounts, exchange rate, and taxes in this store and currency. |
| `guest_coupon_unavailable` | Check that the approved public coupon and rule still apply to a single-unit purchase in the approved group. |
| `guest_quote_unavailable` | Check salability, quantity or component constraints, and the quote's eligibility for a single-unit price check before interpreting its price. |
| `guest_quote_error`, `campaign_check_failed` | Rerun the campaign by ID and investigate application errors through restricted operational logs. |
| `campaign_changed_during_scan` | Check whether the campaign was withdrawn or invalidated while the page was scanned. |

`errors` holds page-level codes. For `invalid_options` or `store_not_found`, correct the command and store code. For `campaign_not_live`, review the campaign's store, status, and dates. For `index_check_failed`, `index_state_changed`, or `monitor_unavailable`, check the application's health and rerun the page when its dependencies are ready. Magento or Symfony may reject malformed command syntax before the monitor can emit its JSON report.

## Scope of the check

The command uses current data as it reads each page. Campaigns, prices, settings, and index state can change between pages. Begin each scheduled run from the first page so earlier campaign IDs are checked again. A clean result covers this native group quote and the monitored display settings. Checkout addresses beyond country, delivery charges, other quantities, products or customer groups, storefront cache state, and theme rendering require their own checks.
