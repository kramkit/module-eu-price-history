# Migrate price evidence

Use `kramkit:price-history:migrate` to transfer reviewed historical prices from an ERP, case file or existing ledger into one Magento store view. Verify that each gross amount was publicly offered in the stated currency, destination and selection for the whole interval. Keep the original export and its references in the merchant's evidence archive.

## Prepare the CSV

The header below selects the guest group. To migrate signed-in prices, append `customer_group_id` and specify a valid ID on every row, including `0` for guests. See [mixed-group imports](CustomerGroups.md). An interval for another audience can cover the same dates independently.

Export a UTF-8 comma-separated file with the exact extended evidence header. Use one line per record, quote fields containing commas and double any quote characters within a quoted field. Export up to 50,000 data records and 16 MiB per file. Records can appear in any order.

```csv
store,sku,currency,from_utc,until_utc,gross_price,source,country,selection
en_us,ALPINE-1,EUR,2026-10-20T08:00:00Z,2026-10-25T08:00:00Z,80,ERP/2026-10,DE,
en_us,"Kaffee, groß",EUR,2026-10-15T08:00:00Z,2026-10-25T08:00:00Z,17.9500,ERP/2026-10,DE,
en_us,ALPINE-1,EUR,2026-10-15T08:00:00Z,2026-10-20T08:00:00Z,90,ERP/2026-10,DE,
en_us,OUTDOOR-KIT,EUR,2026-10-15T08:00:00Z,2026-10-25T08:00:00Z,45,ERP/2026-10,DE,"5=17*1,6=23*1"
```

- Every `store` value must match the exact active store view code passed to the command. Supply a separate file for each store.
- Use the exact SKU of a simple product without options or a bundle with its canonical selection. Each product must be assigned to the store view's website. Leave `selection` empty for simple products. For bundles, use sorted `option=selection*quantity` components matching the historical offer.
- Use the store view's base currency or a currency available in that store, with an uppercase three-letter code. Use `DE`, `PL` or `FR` for the public destination. An empty `country` identifies analysis-only history.
- Use `YYYY-MM-DDTHH:MM:SSZ` for timestamps. The start is inclusive and the end is exclusive. Each interval must have positive duration and already have ended. Adjacent intervals are allowed.
- Use a decimal point and up to four fractional digits for the nonnegative gross unit price. Use a source reference of at most 128 ASCII characters, starting with a letter or digit. Subsequent characters can also include period, underscore, colon, slash or hyphen. Keep credentials and personal data out of the reference.

## Preview, apply and verify

```sh
bin/magento kramkit:price-history:migrate en_us /private/evidence.csv
bin/magento kramkit:price-history:migrate en_us /private/evidence.csv --apply
bin/magento kramkit:price-history:migrate en_us /private/evidence.csv
```

The command previews by default. A successful run returns one JSON result with the store, mode, number of products and offer scopes, number of data records, `new_intervals` and `unchanged`. The unchanged count includes exact duplicates within the file and replays of source intervals already in the ledger. After a successful apply, preview the same file again and check that `new_intervals` is zero. Use the normal reduction check to review sample products in their intended offer scope.

The apply validates against current product assignments and existing evidence and commits the whole file in one transaction. Conflicts, including overlaps within the same SKU, currency, group, destination and selection, roll back the entire file. Error messages identify the CSV record when one can be determined, counting the header as record 1. Resolve the conflicting evidence before retrying. If Magento reports a lock wait or deadlock, wait for the concurrent operation to finish and retry. Rehearse large files on an isolated copy and schedule apply during low catalog activity because product rows remain locked through the transaction.

Replaying a source interval preserves any reviewed amendments. To fix an incorrect original price or source, submit a reviewed correction through the existing workflow. Newly added manual evidence supersedes intersecting automatic evidence for calculations. The apply also invalidates overlapping pending or active campaigns in the same product and offer scope when their end time has yet to pass. Review and resubmit affected campaigns as needed.
