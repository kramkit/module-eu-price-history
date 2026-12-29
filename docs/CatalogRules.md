# Catalog price rules and automatic capture

An eligible simple product can contribute automatic price evidence while a Magento Catalog Price Rule applies. Enable and verify the [automatic capture scope](Capture.md) first. A rule must be active on the website, include the **NOT LOGGED IN** customer group and match the product on the observation date.

Capture uses Magento's daily catalog rule price for that product, website, date and guest group. It verifies that the rule price and effective product match both exist and that the lowest eligible regular, tier or rule price equals the indexed guest final price. Magento calculates the rule price using its rule priority and stop-processing settings. An unaffected simple product can still qualify at its regular price or a qualifying open-ended special price.

An effective rule and a configured special price on the same product require reviewed evidence. Check [tier eligibility](TierPrices.md) separately. A restriction preventing a one-unit purchase excludes the product. A missing or inconsistent rule price excludes the affected product until the indexes agree again. An invalid index or an enabled index view with unprocessed changes delays capture. When the store view and the website's default store view are on different calendar dates, capture pauses while the website has active guest catalog rules. Eligible [automatic cart discounts](CartRules.md) are verified after the catalog price.

Rule saves, deletions and native index publications close affected intervals before new prices are observed. A scheduled start or end can change the daily offer while a price index still holds the earlier value. The recorded history leaves any unverified period uncovered. The first matching observation after publication starts a new interval when the amount changes. A second timely observation at the same price establishes a usable interval.

## Rehearse a rule in a test store

1. Choose a salable simple SKU with no special, options, tiers or quantity restrictions. Use an attested capture scope with the base currency as the storefront default. Record the regular gross unit amount in a signed-out cart.
2. Create an active Catalog Price Rule for the website and **NOT LOGGED IN** group with a condition that targets the SKU. Apply the rule and wait for catalog rule and product price indexing to finish. Keep the selected website free of active Cart Price Rules for this rehearsal.
3. Verify the discounted amount on the product page, in a catalog listing and in a signed-out cart with one unit. Run `bin/magento kramkit:price-history:capture default` twice. Substitute the exact store code when it differs. Allow at least two seconds between observations and keep them within three minutes. Verify the rule amount in the automatic evidence timeline.
4. Disable the rule, apply the change and let the indexes publish again. Verify the regular price in the same guest views. Repeat capture and check the priced intervals and the period left uncovered between them.
