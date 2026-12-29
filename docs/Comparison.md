# Compare group prices in Admin

Use **Catalog → Inventory → EU Price History → Compare group prices** with permission to check reductions. This read-only report lets a merchandiser catch a tier break, a rejected public coupon or a historical gap before submitting a proposal.

From a saved product in Admin, choose **EU Price History** to open this form with its saved simple SKU and the selected active store view. For a configurable product, select the exact child. The selector shows up to 200 children. Open a child product directly to compare one beyond that limit. Unsaved product edits are not used. The button requires permission to check reductions.

Other Admin pages can link to `kramkit_price_history/compare/index` with numeric `product_id` and optional numeric store-view `store` parameters. Invalid or unavailable records are ignored. The link does not include the SKU, and opening the form does not perform a comparison or save data.

For an existing price change, start with [Catalog price coverage](Coverage.md) and follow the row's **Compare** link. The selected store's configured market is proposed when available. Recheck the market after changing store views.

## Compare current quotes

1. Choose the store view and the destination market. Enter an enabled, option-free simple SKU or the SKU of a specific configurable child.
2. Select one to six available groups. Group 0 represents a guest. Enter up to four different whole quantities from 1 to 1000, separated by commas.
3. Leave currency blank for the base currency or choose a supported selling currency. An optional public coupon doubles the number of tests. The report runs at most 24 combinations. Enter only codes intended for public disclosure. The result omits the code and the input clears after submission.
4. Optionally enter the actual reduction start in UTC, such as `2026-11-27T09:00:00Z`. This sets the end of the historical window. The quote always uses the current Magento pricing configuration.
5. Choose **Compare prices**. Each combination uses its own unsaved single-line cart. Read the total, gross unit amount, discount, applied rule IDs and status together. **Coupon unavailable** means the requested code could not be verified for that quote. Keep the no-code amount separate.

For example, three groups, quantities 1 and 2 and one coupon produce 12 tests. A group price of EUR 90 with a 10% code gives EUR 81. If complete qualifying history sets that group's prior low at EUR 110, the supported saving rounds down to 26.36%. A two-unit tier of EUR 78 each gives EUR 156 before the code. The quantity test never authorizes a one-unit price claim.

## Read the results

- The verified count covers successful quotes. A quote can still have incomplete historical evidence, no reduction or a held claim. Only successful single-unit quotes receive a historical check when a start is supplied. Confirm a public code's eligibility and recheck it through the approval workflow.
- **Price index observations** covers the last 30 UTC dates through the current time in the website base currency, independent of the requested quote currency and start. Each group with a successful quote has its own panel. The dots share a scale. Expand **View daily readings** for daily low, high, number of retained readings and latest observation time. Blank dates remain unknown.
- Catalog observations exclude cart discounts and can use a different tax basis from payable gross quotes. They cannot close a gap in historical evidence. Enable [group observations](GroupIndex.md) to collect signed-in changes.
- No approval, campaign or order is created. Recheck the real customer's tax, eligibility and basket. Use the [CLI comparison](PriceMatrix.md) for up to 48 combinations in a machine-readable report and [customer group review](CustomerGroups.md) for a supported offer.
