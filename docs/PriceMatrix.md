# Compare current Magento quotes

For an interactive report with prior prices and daily index ranges, open [Compare group prices in Admin](Comparison.md).

Use the comparison command to see how native tier, catalog and cart pricing affects a simple SKU at different quantities for different customer groups. Each comparison uses an unsaved single-line quote with the requested destination country.

```sh
bin/magento kramkit:price-history:compare default ALPINE-1 \
    --groups=0,1,2 --quantities=1,2 --country=DE
```

Use the exact store view code and the exact SKU of a simple product without options assigned to that store's website. Group `0` is the signed-out audience. Each other ID must identify a customer group available on the website. The default group is `0`, the default quantity is `1`, and the country must be `DE`, `PL` or `FR`. Use `--currency=EUR` to specify an available store currency. The base currency is used by default.

Quantities are whole numbers from 1 through 1,000. A comparison can contain up to 48 rows across the distinct groups, distinct quantities and coupon variants. Add `--code=ALPINE-DEMO` with the coupon you want to check to measure each combination without the coupon and then with it. The quote verifier supports unrestricted primary coupons. Coupon codes passed as arguments may be visible to the operating system or recorded in shell history.

Each measurement is one JSON line. A successful coupon row can look like this.

```json
{"customer_group_id":1,"quantity":2,"coupon_requested":true,"coupon_applied":true,"currency":"EUR","gross_line_total":"75.0000","gross_unit_price":"37.5000","discount_amount":"5.0000","rule_ids":[12],"status":"matched"}
```

The gross line total is the payable quote amount. The unit price divides that total by the requested quantity and rounds to four decimal places. `discount_amount` is the cart discount collected by Magento. Tier and catalog reductions are reflected in the gross amounts. `rule_ids` contains numeric applied cart rule IDs. The output contains no coupon value or customer details.

A failed scope or measurement keeps its place in the comparison and reports its status with null amounts, an empty rule list and `coupon_applied` set to `false`. `coupon_requested` identifies the coupon variant even if it fails. Exit code `0` means all measurements matched. Exit code `2` means at least one measurement failed or the comparison could not run. Input errors produce `invalid_options`, and a storefront or SKU that cannot be resolved for a group produces `scope_unavailable`.
