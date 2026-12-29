# Review price history and discount claims

Open **EU Price History** in Magento Admin. Select the storefront, [customer group](CustomerGroups.md) and destination, enter the product or child SKU, reduction start in UTC, and proposed gross unit price. Enter the advertised percentage when the promotion makes a percentage claim. Choose **Check reduction**.

## Read the evidence

The chart and table cover the period used in the decision. For a policy that selects its reference from a smaller part of the evidence period, the screen also shows those reference dates. An interval's start is inclusive and its end is exclusive.

- **Manual evidence** identifies an imported public offer. Its source column shows the merchant's evidence reference.
- **Automatic evidence** identifies a confirmed capture interval. Green dashed marks identify it in the chart.
- **Corrected evidence** identifies an interval with a reviewed amendment. The chart uses the corrected amount, and the table shows both the original amount and source.
- **Evidence gap** identifies time for which the check has no recorded price. Use the exact table dates to find dated evidence for that scope. The separate **Guest index observations** summary is diagnostic.
- **Reference interval** highlights the evidence selected by the check. An incomplete history can instead highlight the **Lowest known interval** and show a provisional planning limit. Restore complete coverage before using a reduction claim.

A short price change can end before two checkpoints verify even one full second. For incomplete histories the check looks for closed observations in the same scope within the review window. If the lowest such price undercuts the documented intervals or no intervals exist, the check withholds the provisional percentage. The Admin warning and the CLI fields `unconfirmed_price` and `unconfirmed_at_utc` identify the observation to investigate. Verify the price and duration against your source records. A point observation supplies no interval, reference price or public disclosure.

For long histories the overview groups nearby spans into time buckets. A stripe marks a group with a gap. A triangle above the chart marks a group containing a correction, including a mixture of reviewed and original prices. A ring identifies a short reference interval. Price marks use only documented amounts. Use **Previous evidence page** or **Next evidence page** to read all exact amounts, sources and gaps. The table is available with JavaScript disabled. Use **Record correction** from an eligible manually sourced interval to amend an amount or source.

## Recheck an unsupported claim

**Options to recheck** shows potential changes after the market and the evidence establish a reference price. If the current offer supports a percentage, the screen shows the exact calculated percentage that can be rechecked at that offer. If the advertised percentage is too high, the screen can show the highest gross unit price that yields it at the ledger's four-place precision. For a reference of 100.0000 EUR and a proposed offer of 75.0000 EUR advertised at 30%, recheck either 25.00% at 75.0000 EUR or 30.00% at 70.0000 EUR.

Enter the revised inputs and run the check again. Compare the result with the actual amount a guest pays in the selected storefront, currency and destination. Some very small reference amounts cannot yield the exact requested discount using four price decimals. In that case, choose a new percentage and price. Complete any policy review or evidence repair before using the result to plan a change.

## Review a frozen proposal

Choose **Review** on a campaign row. **Frozen price history** shows the intervals and reference saved on submission. Use **View full frozen proposal and policy details** for the complete archived inputs, policy result, raw intervals and correction history. Administrators with export access can use **Download evidence (JSON)** to retain the full record.

The live approval action rechecks the price and cart for the selected customer group before publication. See [Roles and audit](Operations.md) and [Market policy rules](Policies.md) for the review requirements.
