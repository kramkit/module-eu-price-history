<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Campaign;

use KramKit\EuPriceHistory\Model\Audience;
use KramKit\EuPriceHistory\Model\Selection;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\Quote\Item;
use Magento\SalesRule\Model\Validator;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/** Measure an unsaved, single-line quote for one audience at the configured destination. */
class QuoteVerifier
{
    public const MATCHED = 'matched';
    public const AMOUNT_CHANGED = 'guest_quote_amount_changed';
    public const CURRENCY_UNAVAILABLE = 'currency_unavailable';
    public const COUPON_UNAVAILABLE = 'guest_coupon_unavailable';
    public const QUOTE_UNAVAILABLE = 'guest_quote_unavailable';
    public const QUOTE_ERROR = 'guest_quote_error';

    /**
     * @param StoreRepositoryInterface $stores
     * @param ProductRepositoryInterface $products
     * @param QuoteFactory $quotes
     * @param CurrencyFactory $currencies
     * @param Selection $selection
     * @param ResourceConnection $resource
     * @param Audience $audience
     * @param Validator $validator
     * @param StoreManagerInterface $manager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly ProductRepositoryInterface $products,
        private readonly QuoteFactory $quotes,
        private readonly CurrencyFactory $currencies,
        private readonly Selection $selection,
        private readonly ResourceConnection $resource,
        private readonly Audience $audience,
        private readonly Validator $validator,
        private readonly StoreManagerInterface $manager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Verify the proposed amount payable in a quote for the selected group for the requested scope.
     *
     * @param array $row Campaign display data.
     * @param string $storeCode
     * @return bool
     */
    public function matches(array $row, string $storeCode): bool
    {
        $result = $this->verify($row, $storeCode);
        if ($result === self::QUOTE_ERROR) {
            $this->logger->notice('EU price verification held because the group quote could not be calculated.');
        }
        return $result === self::MATCHED;
    }

    /**
     * Compare the native quote for the selected group and return a diagnostic code without logging checkout data.
     *
     * @param array $row Approved display data.
     * @param string $storeCode
     * @return string
     */
    public function verify(array $row, string $storeCode): string
    {
        $measurement = $this->measure($row, $storeCode, (int)($row['customer_group_id'] ?? 0));
        if ($measurement['status'] !== self::MATCHED) {
            return $measurement['status'];
        }
        return bccomp($measurement['gross_price'], $row['offer'], 4) === 0 ? self::MATCHED : self::AMOUNT_CHANGED;
    }

    /**
     * Measure one basket using native tax, tier, catalog and cart calculations without persisting a customer.
     *
     * @param array $row
     * @param string $storeCode
     * @param int $groupId
     * @param int $quantity
     * @return array
     */
    public function measure(array $row, string $storeCode, int $groupId = 0, int $quantity = 1): array
    {
        $store = $this->stores->getActiveStoreByCode($storeCode);
        $previousStore = $this->manager->getStore();
        $quoteStore = null;
        $previous = null;
        try {
            $this->manager->setCurrentStore($store);
            if (method_exists($this->validator, '_resetState')) {
                $this->validator->_resetState();
            }
            if ($quantity < 1 || $groupId < 0 || $groupId === 32000
                || ($groupId && !$this->audience->allowed((int)$store->getWebsiteId(), $groupId))
            ) {
                return ['status' => self::QUOTE_UNAVAILABLE];
            }
            if (!in_array($row['currency'], $store->getAvailableCurrencyCodes(true), true)) {
                return ['status' => self::CURRENCY_UNAVAILABLE];
            }
            $currency = $this->currencies->create()->load($row['currency']);
            if ((float)$store->getBaseCurrency()->getRate($currency) <= 0) {
                return ['status' => self::CURRENCY_UNAVAILABLE];
            }
            $product = $this->products->getById((int)$row['product_id'], false, (int)$store->getId(), true);
            $product->setCustomerGroupId($groupId);
            if ($product->getSku() !== $row['sku'] || (int)$product->getStatus() !== 1 || !$product->isSalable()) {
                return ['status' => self::QUOTE_UNAVAILABLE];
            }
            $coupon = $row['code'] !== ''
                ? $this->couponRule($row['code'], (int)$store->getWebsiteId(), $groupId) : 0;
            if ($row['code'] !== '' && !$coupon) {
                return ['status' => self::COUPON_UNAVAILABLE];
            }
            $options = $this->selection->options($row['selection']);
            $quote = $this->quotes->create();
            $quote->setStore($store)->setCustomerIsGuest($groupId === 0)->setCustomerGroupId($groupId);
            // Product loading can refresh the store repository. Resolve the quote's own store afterwards.
            $quoteStore = $quote->getStore();
            $previous = $quoteStore->getData('current_currency');
            $quoteStore->setData('current_currency', $currency);
            $quote->setForcedCurrency($currency);
            $item = $quote->addProduct($product, new DataObject(['qty' => $quantity] + $options));
            if (!$item instanceof Item || $item->getHasError() || (float)$item->getQty() !== (float)$quantity
                || !$this->sameComponents($item, $options)
            ) {
                return ['status' => self::QUOTE_UNAVAILABLE];
            }
            $quote->getBillingAddress()->setCountryId($row['country']);
            $quote->getShippingAddress()->setCountryId($row['country']);
            $quote->setCouponCode($row['code']);
            $quote->collectTotals();
            $address = $quote->getShippingAddress();
            if ($quote->getStore()->getCurrentCurrency()->getCode() !== $row['currency']) {
                return ['status' => self::CURRENCY_UNAVAILABLE];
            }
            if ($quote->getHasError() || count($quote->getAllVisibleItems()) !== 1
                || (float)$address->getShippingAmount() !== 0.0
            ) {
                return ['status' => self::QUOTE_UNAVAILABLE];
            }
            $ids = array_values(array_filter(array_map('intval', explode(',', (string)$quote->getAppliedRuleIds()))));
            if ((int)$quote->getCustomerGroupId() !== $groupId || $item->getCustomPrice() !== null) {
                return ['status' => self::QUOTE_UNAVAILABLE];
            }
            if (($coupon && !in_array($coupon, $ids, true)) || (string)$quote->getCouponCode() !== $row['code']
                || ($row['code'] !== '' && (float)$address->getDiscountAmount() >= 0)
            ) {
                return ['status' => self::COUPON_UNAVAILABLE];
            }
            $total = $quote->getGrandTotal();
            if (!is_numeric($total) || !is_finite((float)$total)) {
                return ['status' => self::QUOTE_UNAVAILABLE];
            }
            return [
                'status' => self::MATCHED,
                'gross_price' => number_format((float)$total, 4, '.', ''),
                'discount_amount' => number_format(-(float)$address->getDiscountAmount(), 4, '.', ''),
                'rule_ids' => $ids,
            ];
        } catch (LocalizedException) {
            return ['status' => self::QUOTE_ERROR];
        } finally {
            $quoteStore?->setData('current_currency', $previous);
            $this->manager->setCurrentStore($previousStore);
        }
    }

    /**
     * Match every quoted component and quantity to the approved bundle selection.
     *
     * @param Item $item
     * @param array $options Canonical Magento bundle buy request fields.
     * @return bool
     */
    private function sameComponents(Item $item, array $options): bool
    {
        if (!$options) {
            return !$item->getChildren();
        }
        $expected = [];
        foreach ($options['bundle_option'] as $option => $ids) {
            foreach ($ids as $id) {
                $expected[$id] = $options['bundle_option_qty'][$option];
            }
        }
        foreach ($item->getChildren() as $child) {
            $id = (int)$child->getOptionByCode('selection_id')?->getValue();
            if (!isset($expected[$id]) || (float)$child->getQty() !== (float)$expected[$id]) {
                return false;
            }
            unset($expected[$id]);
        }
        return !$expected;
    }

    /**
     * Resolve an unrestricted primary code assigned to this website and audience.
     *
     * @param string $code
     * @param int $website
     * @param int $groupId
     * @return int
     */
    private function couponRule(string $code, int $website, int $groupId): int
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(['c' => $this->resource->getTableName('salesrule_coupon')], [
            'code', 'rule_id',
        ])
            ->joinInner(['r' => $this->resource->getTableName('salesrule')], 'r.rule_id = c.rule_id', [])
            ->joinInner(['g' => $this->resource->getTableName('salesrule_customer_group')], 'g.rule_id = r.rule_id', [])
            ->joinInner(['w' => $this->resource->getTableName('salesrule_website')], 'w.rule_id = r.rule_id', [])
            ->where('g.customer_group_id = ?', $groupId)->where('w.website_id = ?', $website)
            ->where('r.is_active = 1 AND r.use_auto_generation = 0 AND c.is_primary = 1')
            ->where('COALESCE(c.usage_limit, 0) = 0 AND COALESCE(c.usage_per_customer, 0) = 0')
            ->where('COALESCE(r.uses_per_coupon, 0) = 0 AND COALESCE(r.uses_per_customer, 0) = 0')
            ->where('c.code = ?', $code);
        $match = $db->fetchRow($query);
        return $match && $match['code'] === $code ? (int)$match['rule_id'] : 0;
    }
}
