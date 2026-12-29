<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Surface;

use KramKit\EuPriceHistory\Model\Campaign\Published;
use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\GroupedProduct\Model\Product\Type\Grouped;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Tax\Helper\Data as TaxHelper;

class CartOffers
{
    /**
     * Connect cart totals and selection verification to current published decisions.
     *
     * @param Published $published
     * @param QuoteVerifier $quotes
     * @param Selection $selections
     * @param Scope $scope
     * @param TaxHelper $tax
     * @param Money $money
     * @param Json $json
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private readonly Published $published,
        private readonly QuoteVerifier $quotes,
        private readonly Selection $selections,
        private readonly Scope $scope,
        private readonly TaxHelper $tax,
        private readonly Money $money,
        private readonly Json $json,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Verify approved offers against the caller's current cart and collected gross totals.
     *
     * @param Store $store
     * @param Quote $quote
     * @param int[] $itemIds IDs from the caller's current cart
     * @param int $groupId
     * @return array
     */
    public function lookup(Store $store, Quote $quote, array $itemIds, int $groupId = 0): array
    {
        $currency = $store->getCurrentCurrencyCode();
        if (!$this->scope->supports($store) || !$this->scope->currencyVerified($store, $currency)
            || !$quote->getIsActive() || (int)$quote->getCustomerGroupId() !== $groupId
            || ($groupId === 0 && ($quote->getCustomerId() || !$quote->getCustomerIsGuest()))
            || ($groupId > 0 && ($quote->getCustomerIsGuest() || !$this->scope->ownsCart((int)$quote->getCustomerId())))
            || (int)$quote->getStoreId() !== (int)$store->getId() || $quote->getQuoteCurrencyCode() !== $currency
            || (!$this->tax->displayCartPriceInclTax($store) && !$this->tax->displayCartBothPrices($store))
        ) {
            return [];
        }

        $country = $this->scope->market($store);
        $shippingCountry = $quote->getShippingAddress()->getCountryId();
        $billingCountry = $quote->getBillingAddress()->getCountryId();
        if (!$country || ($shippingCountry && $shippingCountry !== $country)
            || ($billingCountry && $billingCountry !== $country)
            || ((!$shippingCountry || !$billingCountry) && $this->scope->catalogCountry($store) !== $country)
        ) {
            return [];
        }
        $items = $quote->getAllVisibleItems();
        $code = (string)$quote->getCouponCode();
        if ($code !== '' && (count($items) !== 1 || !$quote->getAppliedRuleIds())) {
            return [];
        }
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        if ($quote->getHasError() || (string)$quote->getCouponCode() !== $code
            || (int)$quote->getCustomerGroupId() !== $groupId
        ) {
            return [];
        }
        $items = $quote->getAllVisibleItems();
        $requested = array_fill_keys($itemIds, true);
        $offers = [];
        $groups = [];
        foreach ($items as $item) {
            if (!isset($requested[(int)$item->getId()]) || (float)$item->getQty() !== 1.0 || $item->getHasError()) {
                continue;
            }
            $identity = $this->identity($item, $groupId);
            if (!$identity) {
                continue;
            }
            [$productId, $sku, $selection, $parent] = $identity;
            $groups[$selection][] = [$item, $productId, $sku, $parent];
        }
        foreach ($groups as $selection => $lines) {
            $ids = array_unique(array_column($lines, 1));
            $rows = $this->published->lookup(
                $store->getCode(),
                $currency,
                $ids,
                $selection !== '' ? array_fill_keys($ids, $selection) : [],
                $code,
                $groupId
            );
            $quoteMatches = [];
            foreach ($lines as [$item, $productId, $sku, $parent]) {
                $row = $rows[$productId] ?? null;
                $discounted = (float)$item->getDiscountAmount() > 0;
                if (!$row || $row['country'] !== $country || $row['sku'] !== $sku || $row['selection'] !== $selection
                    || $row['code'] !== $code || $row['currency'] !== $currency
                    || !$this->matchesPayable($row, $item)
                    || ($discounted && (count($items) !== 1 || !$item->getAppliedRuleIds()))
                    || ($parent && !$this->currentVariant($item, $parent, $productId))
                    || (($discounted || $code !== '' || $selection !== '' || $groupId)
                        && !($quoteMatches[$productId] ??= $this->quotes->matches($row, $store->getCode())))
                ) {
                    continue;
                }
                $offers[(int)$item->getId()] = ['cart_discount' => $discounted] + $row;
            }
        }
        return $offers;
    }

    /**
     * Read the purchased SKU and component identity from a real quote line.
     *
     * @param Item $item
     * @param int $groupId
     * @return array{int, string, string, Product|null}|null
     */
    private function identity(Item $item, int $groupId): ?array
    {
        $product = $item->getProduct();
        if (!$product || (int)$product->getStatus() !== Status::STATUS_ENABLED || !$product->isSalable()) {
            return null;
        }
        $children = $item->getChildren();
        $parent = null;
        if ($product->getTypeId() === Configurable::TYPE_CODE && count($children) === 1) {
            $child = reset($children);
            if ($groupId > 0) {
                $parent = $product;
                if (!$child instanceof Item || !$this->purchasedVariant($item, $parent, $child)) {
                    return null;
                }
            }
            $product = $child->getProduct();
            if (!$product || (int)$product->getStatus() !== Status::STATUS_ENABLED || !$product->isSalable()) {
                return null;
            }
        }
        if ($product->getTypeId() === 'simple' && !$product->getData('has_options')) {
            if ($groupId > 0 && !$parent
                && ($children || $item->getOptionByCode('product_type')?->getValue() === Grouped::TYPE_CODE)
            ) {
                return null;
            }
            return [(int)$product->getId(), $product->getData('sku'), '', $parent];
        }
        if ($groupId > 0 || $product->getTypeId() !== 'bundle' || !$children
            || count($children) > Selection::MAX_COMPONENTS
        ) {
            return null;
        }
        $quantities = [];
        foreach ($children as $child) {
            $selectionOption = $child->getOptionByCode('selection_id');
            $bundleOption = $child->getOptionByCode('bundle_selection_attributes');
            if (!$selectionOption || !$bundleOption) {
                return null;
            }
            $selectionId = (int)$selectionOption->getValue();
            $attributes = $this->json->unserialize($bundleOption->getValue());
            $optionId = (int)($attributes['option_id'] ?? 0);
            $qty = (float)$child->getQty();
            if ($optionId <= 0 || $selectionId <= 0 || $qty <= 0 || (int)$qty != $qty
                || isset($quantities[$optionId][$selectionId]) || (float)($attributes['qty'] ?? 0) !== $qty
            ) {
                return null;
            }
            $quantities[$optionId][$selectionId] = (int)$qty;
        }
        return [(int)$product->getId(), $product->getData('sku'), $this->selections->key($quantities), null];
    }

    /**
     * Require the native configurable quote options to agree with its sole child line.
     *
     * @param Item $item
     * @param Product $parent
     * @param Item $child
     * @return bool
     */
    private function purchasedVariant(Item $item, Product $parent, Item $child): bool
    {
        $product = $child->getProduct();
        $id = (int)$child->getProductId();
        return $product && $id > 0 && (int)$product->getId() === $id
            && $parent->isVisibleInSiteVisibility()
            && (int)$parent->getId() === (int)$item->getProductId()
            && !$parent->getOptions() && !$product->getOptions()
            && !$item->getOptionByCode('option_ids') && !$child->getOptionByCode('option_ids')
            && (!$this->config->isSetFlag('sales/msrp/enabled', ScopeInterface::SCOPE_STORE, $parent->getStoreId())
                || (!(float)$parent->getData('msrp') && !(float)$product->getData('msrp')))
            && !$item->isChildrenCalculated() && $child->getCustomPrice() === null
            && !$child->getHasError() && !$child->isDeleted() && !$child->getChildren()
            && $child->getParentItem() === $item && (int)$child->getParentItemId() === (int)$item->getId()
            && (float)$child->getQty() === 1.0
            && (int)$item->getOptionByCode('simple_product')?->getValue() === $id
            && (float)$item->getOptionByCode('product_qty_' . $id)?->getValue() === 1.0
            && (int)$child->getOptionByCode('parent_product_id')?->getValue() === (int)$parent->getId();
    }

    /**
     * Verify that the stored attribute selection still unambiguously identifies the purchased child.
     *
     * @param Item $item
     * @param Product $parent
     * @param int $productId
     * @return bool
     */
    private function currentVariant(Item $item, Product $parent, int $productId): bool
    {
        $raw = $item->getOptionByCode('attributes')?->getValue();
        if (!is_string($raw) || strlen($raw) > 800) {
            return false;
        }
        try {
            $values = $this->json->unserialize($raw);
        } catch (\InvalidArgumentException) {
            return false;
        }
        if (!is_array($values) || count($values) > Selection::MAX_COMPONENTS) {
            return false;
        }
        $attributes = [];
        foreach ($values as $id => $value) {
            $attributes[] = ['attribute_id' => $id, 'value_id' => $value];
        }
        return $this->selections->resolve($parent, ['attributes' => $attributes]) === [$productId, ''];
    }

    /**
     * Compare the exact collected gross line amount with the approved offer.
     *
     * @param array $row
     * @param Item $item
     * @return bool
     */
    private function matchesPayable(array $row, Item $item): bool
    {
        $amount = 0.0;
        $discount = 0.0;
        $lines = $item->isChildrenCalculated() ? $item->getChildren() : [$item];
        foreach ($lines as $line) {
            if ($line->getCustomPrice() !== null || !is_numeric($line->getRowTotal())
                || !is_numeric($line->getRowTotalInclTax())
            ) {
                return false;
            }
            $discount += (float)$line->getDiscountAmount();
            $amount += (float)$line->getRowTotal() + (float)$line->getTaxAmount()
                + (float)$line->getDiscountTaxCompensationAmount() - (float)$line->getDiscountAmount();
        }
        return ($row['code'] !== '' ? $discount > 0.0
            : ($discount === 0.0 || $discount > 0.0 && !$item->isChildrenCalculated()))
            && $this->money->matches($amount, $row['offer']);
    }
}
