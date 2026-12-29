# Native tier and group prices

Automatic capture can record the gross selling price of one unit of an eligible simple SKU when Magento applies a native **Advanced Pricing** tier. A quantity-one row is also how Magento stores a group price. Set **Customer Group** to **ALL GROUPS** or **NOT LOGGED IN**, choose **All Websites** or the website under capture, and set **Quantity** to `1`. Both fixed prices and percentage discounts can qualify. Magento applies a tier percentage to the regular catalog price.

The capture query reads the tier rows in the same batch as the product and its guest index price. The effective unit amount must agree exactly with the guest final price index and fit the ledger's four decimal places. The tier check uses the base currency shared by the installation, website and capture scope. A tier for an authenticated group or another website, or a tier requiring more than one unit, stays outside this calculation. A fractional purchase threshold that can affect one unit needs reviewed evidence.

A verified open-ended special or an effective [guest catalog rule](CatalogRules.md) can set a lower unit amount. A configured special and an effective rule on the same SKU still require reviewed evidence. When global and website rows overlap, Magento's price index can consider both even though the storefront gives the website row precedence. A guest-specific tier can also take precedence over an all-groups tier at the same quantity. If the index and the storefront can produce different unit prices, automatic capture holds the SKU until the price can be verified again.

## Verify an example

1. Use a salable, option-free simple product in an [attested capture scope](Capture.md) with one available unit. Set its regular price to `100.00` in the scope's base currency.
2. Add a quantity-one **ALL GROUPS** row for the website with a `20.00` percent discount. Let the Magento product price index finish updating and verify `80.00` on the signed-out product page and in a quantity-one cart.
3. Add a lower tier for quantity `5` and a lower tier for an authenticated group. Verify that the signed-out quantity-one price stays at `80.00` and that a new capture records `80.0000` for the same SKU.
