# Customer group prices

Use separate evidence when a signed-in Magento customer group has its own advertised prices. A guest and members of two groups may see three different offers for the same SKU at the same time. Each reduction check, correction, review and publication uses its own group. An empty history for a group stays empty. Never fill it with guest observations or the price available to another group.

Confirm with the merchant which offers are genuinely available to everyone in the group and which prior-price rules apply. Exclude individual agreements, private coupons, customer-specific limits and prices that depend on other basket contents. Use one store view with a consistent gross tax treatment for the entire target market. A group ID does not describe a customer's tax or delivery address.

## Establish the current price

Use the [Admin comparison](Comparison.md) or [CLI comparison](PriceMatrix.md) to check website and global tier rows, customer group prices, automatic discounts and any advertised code. Verify the gross amount in a real session belonging to the group. Use an option-free simple SKU and a group available on this website.

```sh
bin/magento kramkit:price-history:compare default ALPINE-2 --groups=0,1,2 --quantities=1,2 --country=DE
```

Group `0` is **NOT LOGGED IN**. Use exact decimal IDs for signed-in groups. Check IDs in the Admin group selector on the target installation. Names can change and IDs can differ across stores. A blank value, a leading zero, a sign or Magento's all-groups marker cannot identify an audience.

## Observe the price index hourly

To record changes between scans, optionally [observe group prices after reindexing](GroupIndex.md).

At the exact store view under **Stores → Configuration → KramKit → EU Price History**, select **Observe Hourly Group Index Prices**. The default is empty. The hourly job runs at minute 17 and works independently of guest capture and storefront display. Select only groups available on this website. To run one diagnostic scan manually, use a positive signed-in group ID.

```sh
bin/magento kramkit:price-history:capture default --customer-group=2
```

The command reports `diagnostic_only` and `samples_recorded`. It scans enabled simple SKUs without options in the website base currency. It checks the current indexes, records the first value observed each UTC day and records subsequent changes. A repeat scan of unchanged prices writes no additional samples. The key includes the group and observation second. Check job logs for unavailable groups or stale indexes. Allow for one catalog scan per selected group and monitor the [bounded cleanup](Capture.md) of samples older than 45 days.

Run a reduction check for the same group, currency and time window to see its observation count, minimum and latest stored timestamp. A sample can miss a short sale, cart adjustment, tax or stock condition. It cannot establish the duration of a public offer. The displayed minimum is a lead for investigation. Only qualifying evidence contributes to the approved reference.

## Import and check the history

Automatic evidence covers guest prices only. Import reviewed intervals for each signed-in group, including previous promotions. The following historical example uses one SKU and three simultaneous offers. Replace the dates, prices and group IDs before applying to a merchant store.

```csv
store,sku,currency,from_utc,until_utc,gross_price,source,country,selection,customer_group_id
default,ALPINE-2,EUR,2026-10-25T09:00:00Z,2026-11-27T09:00:00Z,120,ERP/public,DE,,0
default,ALPINE-2,EUR,2026-10-25T09:00:00Z,2026-11-27T09:00:00Z,110,ERP/member,DE,,1
default,ALPINE-2,EUR,2026-10-25T09:00:00Z,2026-11-27T09:00:00Z,80,ERP/trade,DE,,2
```

```sh
bin/magento kramkit:price-history:migrate default /private/groups.csv
bin/magento kramkit:price-history:migrate default /private/groups.csv --apply
bin/magento kramkit:price-history:check default ALPINE-2 2026-11-27T09:00:00Z 70 --country=DE --customer-group=2 --claim=12.50
```

Review the preview before applying. A reduction to EUR 70 for group 2 uses EUR 80, giving 12.50%. A one-SKU import for a signed-in group uses the same ten-column header and only the matching group rows. Pass `--country=DE --customer-group=2` to `kramkit:price-history:import` for that example. Use the original guest header for single-SKU guest imports. The [multi-product migration](Migration.md) accepts both the nine-column guest header and the ten-column mixed header.

To check several campaigns with `kramkit:price-history:plan`, append the same field to the planning CSV. The original seven-column plan still selects guests. Every row of an extended plan needs an explicit ID.

```csv
sku,start,offer,claim,country,currency,selection,customer_group_id
ALPINE-2,2026-11-27T09:00:00Z,100,,DE,EUR,,0
ALPINE-2,2026-11-27T09:00:00Z,90,,DE,EUR,,1
ALPINE-2,2026-11-27T09:00:00Z,70,12.50,DE,EUR,,2
```

## Approve and show a group offer

1. In **Catalog → Inventory → EU Price History**, choose the store, market and customer group. Check the exact SKU, dates and gross offer. Verify the group on the evidence and on the pending campaign. Have a different administrator recheck and approve the proposal. The quote verifier uses the selected group without attaching a real customer.
2. Open **Stores → Configuration → KramKit → EU Price History** at the exact store view. Enable **Show Approved Campaigns** and **Show Approved Signed-in Group Offers**. The second switch defaults to off. Refresh block and full-page caches. Enable the [shopper chart](ShopperChart.md) before submission if group members should see the timeline.
3. Test a guest, an eligible member and a member of another group. Verify visible amounts and withdrawal. The private lookup cross-checks the session, HTTP context, current membership and website eligibility. A cart must also belong to the signed-in customer. Known tax countries must agree with the store market. Check the [campaign monitor](Monitor.md) after changes.
4. To stop group displays, disable the second switch and refresh caches. Withdraw obsolete approvals before changing group assignments or repurposing an ID. The public feed and GraphQL integration remain guest-only.

Signed-in presentation covers one unit of a standalone simple product or a [verified configurable variant](Variants.md). Catalog price blocks hold a disclosure while an applicable automatic cart rule may change the amount. The cart checks the collected price and a fresh quote for the same group. A discounted line must be the only visible line in the cart. Quantity comparisons in Admin and the CLI are diagnostic and never authorize a multi-unit claim.
