# Market policies

Market profiles apply to public price reductions for fixed-quantity goods in the configured sales scope. A profile has a country code, version, IANA timezone, local effective date and sources. Assign the profile for the market where the offer is announced. Confirm that the store, audience, product and price evidence match that market before approving a campaign.

| Profile | Effective local date | Standard reference | Reviewed exceptions |
| --- | --- | --- | --- |
| `DE` version `1` | 28 May 2022, `Europe/Berlin` | Lowest total price in the preceding 30 days | A single uninterrupted progressive campaign may retain the initial 30-day low. Perishables may be exempt when an imminent expiry or spoilage drives the markdown and the reason is disclosed to consumers. |
| `FR` version `1` | 28 May 2022, `Europe/Paris` | Lowest price applied to consumers in the preceding 30 days | Successive markdowns in a defined period may retain the price immediately before the first markdown. Goods threatened by rapid deterioration may be exempt. This profile covers metropolitan France. |
| `PL` version `1` | 1 January 2023, `Europe/Warsaw` | Lowest price in the 30 days before the reduction | Truly new goods use the lowest price since first being offered. Fast-spoiling or short-life goods use the price immediately before the first markdown. Use the standard rolling rule for ordinary progressive markdowns. |

- Germany uses PAngV §11 for price reductions and §§4–5 for unit pricing. The regulation specifies the effective date in §20. [Federal Ministry of Justice regulation](https://www.gesetze-im-internet.de/pangv_2022/BJNR492110021.html), [§11 on prior prices](https://www.gesetze-im-internet.de/pangv_2022/__11.html), [§5 on measurement](https://www.gesetze-im-internet.de/pangv_2022/__5.html).
- France uses Consumer Code L112-1-1 and the 16 November 1999 order for unit prices of listed prepackaged goods. French regulated seasonal sales have separate eligibility and public presentation requirements. [Consumer Code and commencement date](https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000044549592/2024-10-03), [unit pricing order](https://www.legifrance.gouv.fr/loda/id/JORFTEXT000000212306), [DGCCRF on seasonal sales](https://www.economie.gouv.fr/dgccrf/les-fiches-pratiques/soldes-droit-des-consommateurs-et-obligations-des-commercants).
- Poland uses Article 4 of the Act on Information on Prices and the 19 December 2022 price display regulation. Article 11 of the amending act supplies the effective date. [Consolidated Polish act](https://eli.gov.pl/api/acts/DU/2023/168/text.html), [amending act](https://eli.gov.pl/api/acts/DU/2022/2581/text.html), [unit pricing regulation](https://eli.gov.pl/api/acts/DU/2022/2776/text.html), [UOKiK explanation](https://prawakonsumenta.uokik.gov.pl/prawo-do-informacji/informacje-o-obnizkach-cen/).

## Time and price evidence

Supply instants as `YYYY-MM-DDTHH:MM:SSZ`. A market's standard window begins at the same wall-clock time 30 calendar days earlier and ends at the exact UTC instant of the reduction. The window includes prior prices at its start and excludes the new offer at its end. When the starting wall time repeats at the autumn time change, the window opens at the first occurrence. When that wall time is skipped in spring, the window opens at the first valid instant after the jump. These are the profile's boundary conventions for using second-level Magento evidence. Review the convention for the intended market before launch. An empty policy uses the original technical window of 30 elapsed UTC days.

A policy analysis can read more evidence than the reference itself requires. The new-goods check reads the original 30-day window to detect known earlier offers, then tests continuous coverage from the approved first public offer. A later progressive markdown needs both the original baseline and all the prices from the first markdown through the proposed step. Treat an interrupted offer, unavailable SKU or a broken evidence chain as a review case. A return to stock or a new season does not restart a product's first offer. [European Commission guidance, sections 2.1, 4.2 and 4.3](https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX%3A52021XC1229%2806%29).

## Local review record

Each exception, optional unit price or comparison price requires an approved record with a `reviewer`, UTC `reviewed_at` timestamp and `reference` pointing to retained merchant evidence. Use a reviewer authorized for the relevant market. Record the approval by the proposed reduction start. The policy engine validates the recorded facts and dates. Approval identity and access are managed at the calling boundary.

| Case | Evidence to retain for local review |
| --- | --- |
| Polish `new_goods` | The actual first public offer and its `first_offered_at` timestamp. Verify it was less than 30 days before the markdown and reconcile earlier sales, discontinued listings and SKU reuse. |
| Polish `perishable` | Product or batch evidence showing rapid deterioration or a short shelf life, the first markdown (`sequence_started_at`) and the selling price right before it. For later steps, keep evidence of a single uninterrupted decreasing sequence. |
| German or French `perishable` | Evidence of `imminent_spoilage`. German cases can also use `imminent_expiry` and must include `disclosure_reference` for the announcement identifying the reason. Version 1 verifies the first actual price cut. A proposed percentage remains in review. |
| German or French `progressive` | The announcement and records showing a single uninterrupted campaign, its `sequence_started_at` and each applied stage. France also requires `sequence_ends_at`. For France the last pre-campaign price must also equal the 30-day low before that start in this version. |
| Fixed-quantity `unit` | The package quantity in the selected unit of measure, its applicability and its stability across all price evidence. Record the correct net or drained quantity when required. |
| `other_reference` | A dated, comparable manufacturer recommendation or competitor price for the same product and scope. Retain the source, amount and approval separately from the reduction reference. |

Start a progressive campaign using the ordinary reference. Request the exception for a later markdown only after the first stage is documented. Gaps, a price increase or a proposed price equal to the last stage hold that decision. Check a fresh discount with the ordinary policy after an interruption. The German original reference is the initial 30-day low even if the last immediately preceding price was higher. The French guard for disagreement between those two prices requires separate review. [European Commission guidance on progressive reductions](https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX%3A52021XC1229%2806%29), [CJEU judgment C‑330/23 on the basis for promotion claims](https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX%3A62023CJ0330).

## Operator data and decision fields

The policy payload below requests a shorter history for a Polish item first offered seven days before a proposed 27 November reduction. The evidence reference is a merchant record identifier.

```json
{
  "market": "PL",
  "version": "1",
  "exception": "new_goods",
  "first_offered_at": "2026-11-20T09:00:00Z",
  "approval": {
    "reviewer": "reviewer/17",
    "reviewed_at": "2026-11-26T10:00:00Z",
    "reference": "merchant-audit/merchandising-17"
  }
}
```

- `unit` has `basis` and `quantity`, a positive decimal string in that basis. Use `0.2500` with `kg` for a 250 g package. Version `1` accepts `kg`, `l`, `m`, `m2`, `m3` for all three profiles and additionally `t` and `item` in Poland. Item counts require whole numbers. Unit prices are the total divided by the fixed quantity and rounded to four decimal places for the decision. The complete prior unit price appears only when the prior total is validated. Goods priced only per unit of measure, changing pack sizes and nonstandard bases need separate review.
- `other_reference` has `kind`, `price` and `source`. Use `recommended_retail_price` or `competitor_price` with a gross decimal in the same currency. An optional `label` must match `Recommended retail price` or `Competitor price` for the selected kind. This field is provided for audit only. Saving and discount percentages come from the applicable prior-price evidence. [DGCCRF on the distinction between a price comparison and a reduction](https://www.economie.gouv.fr/dgccrf/les-fiches-pratiques/annonces-de-reduction-de-prix-ce-que-vous-devez-savoir), [European Commission guidance, sections 2.1 and 3](https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX%3A52021XC1229%2806%29).
- A decision records the applied market, version, timezone, effective date, rule and source links. `from_utc` and `until_utc` give the assessed bounds. `policy_reference_from_utc` and `policy_reference_until_utc` identify the original reference period when a sequence uses it. Capture the original policy payload, approval record, queried rows and resulting decision for campaign replay.
- `policy_review` identifies an unresolved market decision and carries a `policy_reason`. It has no reference or percentage. `policy_exempt` records the verified DE or FR perishable case without a reduction reference or saving. An `incomplete` decision still indicates missing price evidence. Treat all three statuses as ineligible for automatic publication of a reduction claim.

## Verification and rollout

The source and fixture review for version `1` covers effective dates, local time transitions, prior-sale lows, known earlier offers, perishable exemptions and reference prices, interrupted sequences, price rises, package quantity and separately reported comparison prices. The release retains the original evidence and approval identity for review. Merchant approval of a case and acceptance in the configured storefront are separate steps from those code-level fixtures.
