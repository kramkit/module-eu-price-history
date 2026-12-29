# Shopper price history chart

In Magento Admin, go to **Stores > Configuration > KramKit > EU Price History > Public Selling Prices**. Choose the store view, enable **Show 30-Day Price History on Product Pages**, then submit a campaign with a standard 30-day reference and complete public gross selling prices. A second administrator approves the campaign through the existing workflow. To make the chart visible, enable **Show Approved Campaigns** and refresh the full-page and block HTML caches for the storefront.

On Luma and Hyvä, an eligible guest or [group offer](CustomerGroups.md) on a product page can show a **30-day price history** disclosure below its verified prior price. The step line represents the gross selling price for each period before the reduction began. Open **View price periods** for a keyboard-accessible table with exact price changes, formatted in the store locale and the verified market's time zone. The reduction price remains visible in the existing price block. For a configurable or bundle product, choose the approved options and applicable quantities. For a grouped product, set the eligible line quantity to one.

When the price changed, the chart opens on the first period at the lowest price. Tap or click the chart, use the previous and next buttons, or focus a button and press Left, Right, Home or End. The marker, amount, start and end times and selected table row follow the chosen period. A brief drop can be narrower than a screen pixel. The chart preserves its actual duration. Use the table to compare repeated lows.

## Product listings

Enable **Show 30-Day Price History on Product Listings** at the store-view scope to add the same disclosure on eligible simple product cards, including category pages and search results that use the supported price renderer. Keep **Show Approved Campaigns** and **Show 30-Day Price History on Product Pages** enabled. The listing option does not require a new approval for a campaign that already contains a chart.

The closed disclosure appears below the verified prior price. Opening it loads the periods for that card after the offer is verified again. Only one listing chart is open at a time. A shopper can reopen a previously loaded chart while its offer stays verified. Listing batches send a chart identifier for eligible offers and fetch periods only when the shopper opens the disclosure. Configurable cards and cart lines have no listing chart.

## Eligibility

Both chart settings default to off. The chart uses the same store, customer group, destination, currency, selection, current price, approval and expiry checks as the verified offer. A changed selection, conflicting promotion, expired offer, or failed live verification removes the chart along with the price disclosure. Turning a chart setting off removes its charts on subsequent live lookups. Refresh the full-page and block HTML caches after changing the settings.

Chart data is prepared when a proposal is submitted with the product page setting enabled and becomes available through the storefront lookup after approval. Earlier proposals retain their original disclosures. Coupon offers and policy exceptions use their own disclosures. The chart keeps every price change after merging adjacent equal prices. Histories with more than 48 distinct consecutive periods use the usual prior price and saving. Only timestamps, gross prices and the market time zone are shared with the chart. Cart, GraphQL and feed responses keep their existing fields.
