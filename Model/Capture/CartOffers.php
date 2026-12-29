<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Verify the payable merchandise amount when a supported automatic cart rule is active. */
class CartOffers
{
    /**
     * @param QuoteVerifier $quotes
     * @param StoreManagerInterface $stores
     * @param CartRules $rules
     */
    public function __construct(
        private readonly QuoteVerifier $quotes,
        private readonly StoreManagerInterface $stores,
        private readonly CartRules $rules
    ) {
    }

    /**
     * Verify only catalog-qualified offers and discard offers with an uncertain cart amount.
     *
     * @param array $store
     * @param array $offers
     * @param int[] $ruleIds
     * @param string $date The store-local rule date at observation time.
     * @return array|null Null if the native rule date is uncertain for the observation.
     */
    public function apply(array $store, array $offers, array $ruleIds, string $date): ?array
    {
        if (!$offers) {
            return $offers;
        }

        $storeId = $store['store_id'];
        if ($this->rules->date($storeId) !== $date) {
            return null;
        }
        $code = $this->stores->getStore($storeId)->getCode();
        $context = [
            'currency' => $store['currency'], 'country' => $store['country'], 'code' => '', 'selection' => '',
        ];
        foreach ($offers as $id => $offer) {
            $amount = $this->quotes->measure($offer + $context, $code, GroupInterface::NOT_LOGGED_IN_ID, 1);
            if (!$this->verified($amount, $offer['gross_price'], $ruleIds)) {
                unset($offers[$id]);
                continue;
            }
            $offers[$id]['gross_price'] = $amount['gross_price'];
        }
        return $this->rules->date($storeId) === $date ? $offers : null;
    }

    /**
     * Require native rule attribution and a reduction from the verified guest catalog amount.
     *
     * @param array $amount
     * @param string $catalogPrice
     * @param int[] $ruleIds
     * @return bool
     */
    private function verified(array $amount, string $catalogPrice, array $ruleIds): bool
    {
        if ($amount['status'] !== QuoteVerifier::MATCHED || array_diff($amount['rule_ids'], $ruleIds)) {
            return false;
        }

        if ($catalogPrice === '0.0000') {
            return $amount['gross_price'] === '0.0000' && $amount['discount_amount'] === '0.0000';
        }

        return $amount['rule_ids'] && bccomp($amount['discount_amount'], '0', 4) > 0
            && bccomp($amount['gross_price'], '0', 4) >= 0
            && bccomp($amount['gross_price'], $catalogPrice, 4) < 0;
    }
}
