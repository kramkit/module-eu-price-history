# Automatic price evidence

Automatic capture is opt-in per store view. It uses the Magento website price index for customer group 0, with amount and eligibility checks for a public single-unit simple product. The original capture command continues to save diagnostic index observations. An observation alone cannot close an evidence interval.

## Enable a reviewed scope

1. Select DE, PL or FR as the dedicated public tax destination for the store view. Set the storefront default currency to the website base currency.
2. Confirm that Magento catalog prices include tax, cross-border trade preserves gross catalog amounts, and fixed product taxes are disabled. Check a signed-out storefront product and a quantity-one cart with the configured destination. Verify the catalog amount against the guest price index. Check the payable merchandise amount separately if a cart discount applies. Repeat this check after tax, pricing or storefront changes.
3. Review catalog and cart rules, automatic coupons, checkout adjustments, inventory quantity restrictions and extensions that change the eligible public price. Automatic evidence requires an unmodified native guest offer. Disable automatic capture for any store view that cannot meet the attestation.
4. Enable **Confirm Public Gross Index Prices** and automatic capture in the store view configuration. Verify that the native price, rule and inventory indexes are valid and that enabled index views have finished processing their changelogs.
5. Run Magento cron every minute. Start with a manual capture if needed.

Example for an isolated Magento store view with code `default` and base currency EUR.

```bash
bin/magento config:set --scope=stores --scope-code=default kramkit_eu_price_history/general/market DE
bin/magento config:set --scope=stores --scope-code=default kramkit_eu_price_history/general/gross_attested 1
bin/magento config:set --scope=stores --scope-code=default kramkit_eu_price_history/general/capture 1
bin/magento kramkit:price-history:capture default
```

Set tax and currency through the normal configuration workflow after reviewing the affected tax treatment. Verify the scope before enabling capture in a merchant store. The sample command returns the diagnostic product count and an automatic status with its reason. Its diagnostic path uses 500-row pages. Minute reconciliation only processes automatic evidence. [Hourly group index observations](CustomerGroups.md) have a separate opt-in and never close evidence gaps.

## How a scan works

The recorder revisits the native offer data in fixed ranges of 2,048 product IDs. It also checks ranges containing previously open offers after a product disappears. Each range commits independently. The recorder releases its lock before moving on. A failed or partial range cannot renew neighbouring offers.

For a complete range, the recorder compares the store, website, destination, currency and exact ordered set of eligible product IDs, SKUs and gross amounts with the previous fingerprint. A matching set within the freshness limit can advance a single timestamp. A change, targeted interruption or late scan forces a comparison with the stored intervals. Closing an interval saves its verified end permanently. Future range checks apply only to open intervals.

In the automatic capture result, `ranges` counts all processed ranges, `unchanged_ranges` counts those renewed from a matching fingerprint and `first_range_at` gives the first observation time in UTC. On a completed scan the health field `reconciled_at` uses this first observation, or the completion time for an empty catalog. The dashboard can report stale data even immediately after a slow scan.

## What qualifies

The product must be a visible, enabled, indexed, salable simple SKU assigned to the website, without product options. Eligible [quantity-one tiers](TierPrices.md) are evaluated in the catalog batch. The guest minimum and maximum sale quantities must permit one unit, and quantity increments must be disabled. Magento's guest indexed final price must equal the store-view native amount at quantity one, to at most four decimal places. An active open-ended native special price can qualify. An expiring or not-yet-active special is excluded while that special is configured. Eligible [guest catalog rules](CatalogRules.md) can qualify when the rule amount matches the product index. Combining a rule and a configured special on the same SKU requires reviewed evidence. For applicable unconditional [cart price rules](CartRules.md), a separate one-unit quote verifies the discounted amount. Unsupported active no-coupon guest rules pause capture. Coupon-only, future and other-group rules do not affect this guest stack. [Signed-in groups](CustomerGroups.md) require reviewed evidence. Commerce catalog staging and shared catalogs require another evidence source.

Native saves, deletes, catalog import, mass offer updates, price-storage API writes, native price and rule index publication, and relevant configuration changes interrupt the affected open segments. Large or unbounded operations interrupt the store scope. A prior verified observation can close a known prefix before the transition. The new value starts only after a safe post-change observation. An absent or uncertain product closes its open segment and does not establish a replacement until it qualifies again.

The recorder uses the primary database's UTC clock. When the amount changes, the containing second is left uncovered, including when several changes share a second. A price published for one minute can contribute its known interior and still leave a gap at each boundary. If the next matching checkpoint is more than three minutes late, the new observation starts a fresh segment. An unavailable scanner, pending index, stale price or uncertain price source therefore cannot extend coverage from a previous value. Store-view, website, product ID, byte-exact SKU, currency and destination are matched during reads.

## Operations and recovery

- A first observation creates a candidate. A later matching checkpoint while fresh closes a positive duration. Empty and conflicting intervals are excluded from automatic evidence reads. The merchant check reports gaps explicitly.
- Capture health includes the last attempt, last full reconciliation and counts. Common blockers are `market_required`, `gross_scope_unverified`, `active_price_rule`, `index_not_current` and `reconciliation_overdue`. Restart cron or repair the source, then run eligible checkpoints. Recovery starts new coverage and leaves historical gaps visible for manual correction.
- Catalog mutation and reconciliation share a Magento lock. A retryable lock timeout can occur during a long capture or bulk operation. Keep the lock backend shared by all Magento processes. During maintenance, interrupt automatic capture before changing prices outside Magento's supported entry points. Direct SQL, arbitrary price plugins, custom checkout adjustments and independent external price feeds require reviewed evidence.
- Automatic segments expire 90 days after their last verified checkpoint. Diagnostic samples expire after 45 days. Pruning uses bounded batches and leaves imported evidence and existing campaign records to their own lifecycle.
- Before relying on the automatic scope, repeat the one-minute sale rehearsal and signed-out storefront and cart checks on the real deployment. Save reviewed merchant intervals to cover dates and transitions that automatic capture cannot establish.
