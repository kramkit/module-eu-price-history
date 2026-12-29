# Price history on shopper surfaces

Enable storefront display for the exact store view after approving an offer. The store's Magento default tax country must match the configured market and the catalog or cart must display gross prices. Each displayed reference belongs to a single unit, exact store, market, currency and selection. Magento continues to supply the purchase price.

The module adds a labeled prior price, a strike-through and the verified saving next to supported Magento price blocks. Luma and Hyvä use the same read-only lookup. Standard category, search and catalog product widgets use the catalog price renderers. In configurable product forms, complete the attributes to see an eligible child offer. For a grouped product, set the applicable item's quantity to one. A bundle needs an approved option and component quantity combination.

In enabled price blocks, the native regular-price comparison is hidden from the first paint. When an offer is held, withdrawn or JavaScript is unavailable, shoppers see the Magento purchase price without a crossed-out comparison. A verified reference can appear once the live amount matches the visible price. Tabs withdraw expired claims even when Magento or Varnish served a warm full-page cache response. A visible page checks for early withdrawal every 30 seconds and refreshes on selection, navigation restore and return to the tab. After enabling display for a new store view, refresh the existing full-page and block HTML caches so earlier pages pick up the placeholders.

The cart checks the current shopper's quote and collected line amounts. A verified automatic discount shows the payable amount on a single eligible line. The catalog holds comparisons while an applicable automatic cart rule may change that amount. A campaign that requires a public voucher can display a reference after the code is applied to a qualifying single-line cart. A changed quantity, country, discount or line price can withdraw the disclosure. A public product page cannot look up a voucher by submitting its code. For [signed-in group offers](CustomerGroups.md), enable the separate store-view switch and use standalone simple products or [verified configurable variants](Variants.md). Restricted catalogs, hidden prices, unsupported custom options and ambiguous catalog prices are held.

To offer a 30-day chart below eligible simple product cards, enable the optional [listing disclosure](ShopperChart.md#product-listings). Test the actual category and search renderers, including any custom loaders.

Custom storefronts can leave the default pricing block hooks in place. To signal a competing discount claim, place the `data-kramkit-price-conflict` attribute on its visible price badge in the product card or price area. The history disclosure waits while this badge is visible. Check any custom price renderers and promotions in a guest session before enabling display. Recently viewed widgets that render their own client-side prices need their own integration.

## Live catalog checks

An optional [price history chart](ShopperChart.md) accompanies eligible product page offers. Listing, cart, GraphQL and feed response fields stay unchanged. The storefront requests chart data in its existing offer batch. A website with an active Catalog Price Rule uses the separate Magento catalog checks.

On an attested [native capture scope](Capture.md) with real-time indexes, a plain base-currency listing can check its approved decisions, current prices, stock eligibility, rules and index state in one query for up to 48 products. This describes the warm lookup service. Magento still performs the page, session and configuration work. Scheduled indexes, other currencies, selections and unsupported native amounts use the standard checks. The native path never uses a historical range timestamp as evidence of today's price.

## Guest GraphQL

Use the same Magento `Store` and `Content-Currency` headers as the corresponding catalog query. Query once for each page and repeat when the selected offer changes. The response contains an entry for each request in the same order, with `null` entries for unavailable or unverified offers. Do not keep a display after its `expires_at` timestamp. The query supports up to 48 offers per request, including up to four configurable or bundle selections. Monetary values are decimal strings with no currency symbol.

```graphql
query PriceHistory($offers: [KramKitPriceHistoryInput!]!) {
  kramkit_price_history(offers: $offers) {
    product_id
    sku
    currency
    offer_price
    prior_price
    saving
    saving_percent
    reference_rule
    lookback_days
    window_start
    reduction_start
    expires_at
    unit
    unit_prior_price
    unit_offer_price
  }
}
```

For a simple item submit `{"product_id":38}`. For a configurable item submit its public parent product ID and all selected `attributes` with `attribute_id` and `value_id`. For a grouped item submit its public parent product ID and `grouped_item_id`. For a bundle submit its public parent product ID and the `bundle` array with `option_id`, `selection_id` and optional component `quantity`. An omitted component quantity uses the Magento selection default.

Use `reference_rule` when describing the reference. `lookback_days` is set only for a fixed-day lowest-price window. The calculation of a prior unit price is carried separately for size or weight comparisons. The GraphQL field leaves existing Magento catalog price fields and discounts alone.

## Feed adapter

Inject `KramKit\EuPriceHistory\Model\Surface\FeedOffers` in a feed exporter and call `fields($store, $grossByProductId)` while running in the intended store and currency context. Pass a Magento `Store` instance and a map of product entity IDs to the independently calculated guest gross price of each feed item. The result contains verified optional fields using the GraphQL names, keyed by product entity ID. An absent ID has no eligible reference.

Keep the current payable amount in the feed's ordinary price field and map the optional reference fields to a destination that accepts this meaning. Generate and publish feeds within their offers' validity windows. Cached or distributed feed files need a refresh or withdrawal schedule that respects each entry's `expires_at`. The adapter does not schedule exports or change provider mappings.
