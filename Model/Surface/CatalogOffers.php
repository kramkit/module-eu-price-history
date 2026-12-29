<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Surface;

use KramKit\EuPriceHistory\Model\Campaign\Published;
use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\Capture\IndexStatus;
use KramKit\EuPriceHistory\Model\Capture\Offers;
use KramKit\EuPriceHistory\Model\Capture\ScopePolicy;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status as StockStatus;
use Magento\CatalogInventory\Model\Stock;
use Magento\CatalogInventory\Model\StockStateProvider;
use Magento\CatalogInventory\Model\Stock\ItemFactory;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status as ProductStatus;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory as RuleCollectionFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;

class CatalogOffers
{
    public const MAX_BATCH = 48;
    public const MAX_CONFIGURATIONS = 4;

    /**
     * Connect the public projection to Magento price, stock and scope checks.
     *
     * @param Published $published
     * @param QuoteVerifier $quotes
     * @param CollectionFactory $collections
     * @param StockStatus $stock
     * @param CatalogHelper $catalog
     * @param ScopeConfigInterface $config
     * @param Scope $scope
     * @param Selection $selections
     * @param Money $money
     * @param ResourceConnection $resource
     * @param IndexStatus $indexes
     * @param RuleCollectionFactory $rules
     * @param ItemFactory $stockItems
     * @param StockStateProvider $stockState
     * @param PriceCurrencyInterface $prices
     * @param Offers $offers
     * @param ScopePolicy $policy
     */
    public function __construct(
        private readonly Published $published,
        private readonly QuoteVerifier $quotes,
        private readonly CollectionFactory $collections,
        private readonly StockStatus $stock,
        private readonly CatalogHelper $catalog,
        private readonly ScopeConfigInterface $config,
        private readonly Scope $scope,
        private readonly Selection $selections,
        private readonly Money $money,
        private readonly ResourceConnection $resource,
        private readonly IndexStatus $indexes,
        private readonly RuleCollectionFactory $rules,
        private readonly ItemFactory $stockItems,
        private readonly StockStateProvider $stockState,
        private readonly PriceCurrencyInterface $prices,
        private readonly Offers $offers,
        private readonly ScopePolicy $policy
    ) {
    }

    /**
     * Return an approved offer only for the current shopper and visible price.
     *
     * @param Store $store
     * @param array $requests Product and selection descriptors keyed by request index
     * @param int $groupId
     * @return array<int, array> Verified rows by request key
     */
    public function lookup(Store $store, array $requests, int $groupId = 0): array
    {
        if (!$requests || count($requests) > self::MAX_BATCH || !$this->scope->supports($store)) {
            return [];
        }
        $country = $this->scope->catalogCountry($store);
        if ($country === '' || $country !== $this->scope->market($store) || !$this->scope->catalogGrossDisplay($store)
        ) {
            return [];
        }
        $bySelection = [];
        $parents = [];
        $complex = 0;
        foreach ($requests as $key => $request) {
            $id = (int)($request['product_id'] ?? 0);
            if ($id <= 0 || (float)($request['quantity'] ?? 1) !== 1.0) {
                continue;
            }
            if (!empty($request['attributes']) || !empty($request['grouped_item_id']) || !empty($request['bundle'])) {
                if ($groupId > 0 && (!empty($request['grouped_item_id']) || !empty($request['bundle']))) {
                    continue;
                }
                $parents[$key] = $id;
                if (!empty($request['attributes']) || !empty($request['bundle'])) {
                    $complex++;
                }
            } else {
                $bySelection[''][$key] = $id;
            }
        }
        if ($complex > self::MAX_CONFIGURATIONS) {
            return [];
        }
        $parentProducts = $this->products($store, $parents, $groupId);
        $resolvedParents = [];
        foreach ($parents as $key => $id) {
            $parent = $parentProducts[$id] ?? null;
            if (!$parent || !$this->eligible($parent, false)
                || ($groupId > 0 && $parent->getTypeId() !== Configurable::TYPE_CODE)
                || ($parent->getTypeId() !== 'grouped' && !$this->allowsOneUnit($parent, $store, $groupId))
            ) {
                continue;
            }
            $selection = $this->selections->resolve($parent, $requests[$key]);
            if ($selection) {
                [$productId, $selectionKey] = $selection;
                $bySelection[$selectionKey][$key] = $productId;
                $resolvedParents[$key] = true;
            }
        }

        $matches = [];
        $ready = null;
        $currency = $store->getCurrentCurrencyCode();
        foreach ($bySelection as $selection => $keys) {
            $ids = array_values(array_unique($keys));
            if (!$parents && !$groupId) {
                $verified = $this->nativeBatch($store, $ids, $country, $currency);
                if ($verified !== null) {
                    foreach ($keys as $key => $productId) {
                        if (isset($verified[$productId])) {
                            $matches[$key] = $verified[$productId];
                        }
                    }
                    continue;
                }
            }
            $rows = $this->published->lookup(
                $store->getCode(),
                $currency,
                $ids,
                $selection !== '' ? array_fill_keys($ids, $selection) : [],
                '',
                $groupId
            );
            if (!$rows) {
                continue;
            }
            $ready ??= $this->scope->currencyVerified($store, $currency)
                && $this->indexes->ready() && !$this->automaticCartRules($store, $groupId);
            if (!$ready) {
                return [];
            }
            $products = $this->products($store, array_keys($rows), $groupId);
            foreach ($keys as $key => $productId) {
                $row = $rows[$productId] ?? null;
                $product = $products[$productId] ?? null;
                if (!$row || !$product || !$this->eligible($product, isset($resolvedParents[$key]))
                    || ($row['selection'] ?? '') !== $selection || ($row['code'] ?? '') !== ''
                    || $row['country'] !== $country || $row['sku'] !== $product->getSku()
                    || $row['currency'] !== $currency
                ) {
                    continue;
                }
                $verified = match ($product->getTypeId()) {
                    'bundle' => $selection !== '' && $this->quotes->matches($row, $store->getCode()),
                    'simple' => $this->matchUnit($store, $product, $row)
                        && (!$groupId || $this->quotes->matches($row, $store->getCode())),
                    default => false,
                };
                if ($verified) {
                    $matches[$key] = $row;
                }
            }
        }
        return $matches;
    }

    /**
     * Reuse live capture checks for an entire attested gross-price batch without loading individual products.
     *
     * Any unsupported offer sends the whole batch through the standard Magento product and tax checks.
     *
     * @param Store $store
     * @param int[] $ids
     * @param string $country
     * @param string $currency
     * @return array|null Verified by ID, or null when standard verification is required.
     */
    private function nativeBatch(Store $store, array $ids, string $country, string $currency): ?array
    {
        $scope = [
            'store_id' => (int)$store->getId(),
            'website_id' => (int)$store->getWebsiteId(),
            'country' => $country,
            'currency' => $currency,
        ];
        if ($currency !== $store->getBaseCurrencyCode()
            || $this->config->isSetFlag('sales/msrp/enabled', ScopeInterface::SCOPE_STORE, $store->getId())
            || $this->policy->configurationBlocker($scope) !== null
        ) {
            return null;
        }
        $published = $this->published->query($store->getCode(), $currency, $ids);
        if ($published === null) {
            return [];
        }
        $db = $this->resource->getConnection();
        $custom = $db->select()->from($this->resource->getTableName('catalog_product_option'), 'option_id')
            ->where('product_id = e.entity_id');
        $live = $this->offers->query($scope)
            ->where('e.entity_id IN (?)', $ids)
            ->where('NOT EXISTS (?)', $custom);
        // Keep every candidate visible to the verifier. Missing native data must trigger the fallback.
        $published->reset(Select::COLUMNS)->joinLeft(
            ['live' => $live],
            'live.product_id = c.product_id',
            ['*']
        )->columns([
            'display_data' => 'c.display_data',
            'candidate_id' => 'c.product_id',
            'verified_scope' => new \Zend_Db_Expr('(' . $this->policy->nativeCondition($scope['website_id']) . ')'),
        ])->where('c.selection = ?', '');
        $matches = [];
        foreach ($db->fetchAll($published) as $product) {
            $row = json_decode($product['display_data'], true, 16, JSON_THROW_ON_ERROR);
            if ($row['selection'] !== '' || $row['code'] !== '' || ($row['customer_group_id'] ?? 0) !== 0) {
                continue;
            }
            if (!$product['verified_scope'] || !$product['product_id']) {
                return null;
            }
            $native = $this->offers->qualify($product, $scope['store_id']);
            $id = (int)$product['candidate_id'];
            if (!$native || isset($matches[$id]) || $row['sku'] !== $native['sku']
                || $row['country'] !== $country || (int)$row['product_id'] !== $id || $row['currency'] !== $currency
                || !$this->money->matches($native['gross_price'], $row['offer'])
            ) {
                return null;
            }
            $matches[$id] = $row;
        }
        return $matches;
    }

    /**
     * Check whether an automatic cart rule can affect the advertised price.
     *
     * @param Store $store
     * @param int $groupId
     * @return bool
     */
    private function automaticCartRules(Store $store, int $groupId): bool
    {
        $rules = $this->rules->create();
        $rules->setValidationFilter((int)$store->getWebsiteId(), $groupId);
        return (bool)$rules->getConnection()->fetchOne($rules->getSelect()->limit(1));
    }

    /**
     * Load current, stock-filtered catalog models and indexed group prices in a batch.
     *
     * @param Store $store
     * @param int[] $ids
     * @param int $groupId
     * @return array<int,Product>
     */
    private function products(Store $store, array $ids, int $groupId = 0): array
    {
        if (!$ids) {
            return [];
        }
        $collection = $this->collections->create();
        $collection->addStoreFilter($store)
            ->addIdFilter(array_values(array_unique($ids)))
            ->addAttributeToSelect(['status', 'visibility', 'tax_class_id'])
            ->addAttributeToFilter('status', ProductStatus::STATUS_ENABLED)
            ->addPriceData($groupId, (int)$store->getWebsiteId());
        if ($this->config->isSetFlag('sales/msrp/enabled', ScopeInterface::SCOPE_STORE, $store->getId())) {
            $collection->addAttributeToSelect('msrp');
        }
        $this->stock->addStockDataToCollection($collection, true);
        $collection->setFlag('has_stock_status_filter', true);
        $db = $this->resource->getConnection();
        $customize = $db->select()->from($this->resource->getTableName('catalog_product_option'), 'option_id')
            ->where('product_id = e.entity_id');
        $stockColumns = [
            'item_id', 'min_sale_qty', 'use_config_min_sale_qty', 'max_sale_qty', 'use_config_max_sale_qty',
            'enable_qty_increments', 'use_config_enable_qty_inc', 'qty_increments', 'use_config_qty_increments',
            'is_qty_decimal',
        ];
        $aliased = [];
        foreach ($stockColumns as $column) {
            $aliased['kramkit_stock_' . $column] = $column;
        }
        $collection->getSelect()->where('NOT EXISTS (?)', $customize)->joinLeft(
            ['kramkit_stock' => $this->resource->getTableName('cataloginventory_stock_item')],
            $db->quoteInto(
                'kramkit_stock.product_id = e.entity_id AND kramkit_stock.stock_id = ?',
                Stock::DEFAULT_STOCK_ID
            ),
            $aliased
        );
        return $collection->getItems();
    }

    /**
     * Check that this SKU can be described publicly for the requested presentation.
     *
     * @param Product $product
     * @param bool $linked Whether a public parent explicitly selects the product
     * @return bool
     */
    private function eligible(Product $product, bool $linked): bool
    {
        return ($linked || in_array((int)$product->getVisibility(), [
            Visibility::VISIBILITY_IN_CATALOG,
            Visibility::VISIBILITY_IN_SEARCH,
            Visibility::VISIBILITY_BOTH,
        ], true))
            && (!$product->hasData('msrp') || !(float)$product->getData('msrp')
                || !$this->config->isSetFlag('sales/msrp/enabled', ScopeInterface::SCOPE_STORE, $product->getStoreId()))
            && (!(bool)$product->getData('has_options') || $product->getTypeId() !== 'simple');
    }

    /**
     * Compare the current gross unit price from Magento with the approved amount.
     *
     * @param Store $store
     * @param Product $product
     * @param array $row
     * @return bool
     */
    private function matchUnit(Store $store, Product $product, array $row): bool
    {
        $indexedPrice = $product->getData('final_price');
        if (!is_numeric($indexedPrice) || !$this->allowsOneUnit($product, $store, $row['customer_group_id'] ?? 0)) {
            return false;
        }
        $converted = $this->prices->convertAndRound((float)$indexedPrice, $store, $row['currency']);
        $gross = $this->catalog->getTaxPrice($product, $converted, true, null, null, null, $store, null, true);
        return $this->money->matches($gross, $row['offer']);
    }

    /**
     * Apply Magento quantity limits and increments to the unit in the offer.
     *
     * @param Product $product
     * @param Store $store
     * @param int $groupId
     * @return bool
     */
    private function allowsOneUnit(Product $product, Store $store, int $groupId = 0): bool
    {
        if (!$product->getData('kramkit_stock_item_id')) {
            return false;
        }
        $stockData = [];
        foreach ($product->getData() as $name => $value) {
            if (str_starts_with($name, 'kramkit_stock_')) {
                $stockData[substr($name, strlen('kramkit_stock_'))] = $value;
            }
        }
        $item = $this->stockItems->create()->addData($stockData);
        $item->setStoreId((int)$store->getId())->setCustomerGroupId($groupId);
        return (!$item->getMinSaleQty() || $item->getMinSaleQty() <= 1)
            && (!$item->getMaxSaleQty() || $item->getMaxSaleQty() >= 1)
            && !$this->stockState->checkQtyIncrements($item, 1)->getHasError();
    }
}
