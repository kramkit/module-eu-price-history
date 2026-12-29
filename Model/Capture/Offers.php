<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Model\Stock;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status as StockStatus;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Directory\Model\Currency;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;

class Offers
{
    public const PAGE_SIZE = 500;

    private const TIER_KEYS = [
        'tier_guest_global' => [0, false],
        'tier_guest_website' => [0, true],
        'tier_all_global' => [1, false],
        'tier_all_website' => [1, true],
    ];

    /**
     * Initialize the native services used by this component.
     *
     * @param ResourceConnection $resource
     * @param CollectionFactory $collections
     * @param StockStatus $stock
     * @param StockConfigurationInterface $stockConfig
     * @param StoreManagerInterface $stores
     * @param TimezoneInterface $timezone
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CollectionFactory $collections,
        private readonly StockStatus $stock,
        private readonly StockConfigurationInterface $stockConfig,
        private readonly StoreManagerInterface $stores,
        private readonly TimezoneInterface $timezone,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Build the website and store-scoped native guest offer query.
     *
     * @param array $store
     */
    public function query(array $store): Select
    {
        $products = $this->collections->create();
        $products->setStoreId($store['store_id'])
            ->addStoreFilter($store['store_id'])
            ->addPriceData(GroupInterface::NOT_LOGGED_IN_ID, $store['website_id'])
            ->addAttributeToFilter('type_id', 'simple')
            ->addAttributeToFilter('has_options', 0)
            ->addAttributeToFilter('required_options', 0)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['in' => [
                Visibility::VISIBILITY_IN_CATALOG,
                Visibility::VISIBILITY_IN_SEARCH,
                Visibility::VISIBILITY_BOTH,
            ]]);

        $select = $products->getSelect()->reset(Select::COLUMNS)->columns([
            'product_id' => 'e.entity_id',
            'sku' => 'e.sku',
            'indexed_price' => 'price_index.final_price',
        ])->where('price_index.final_price IS NOT NULL')
            ->order('e.entity_id ASC')->limit(self::PAGE_SIZE);
        $website = $this->stores->getWebsite($store['website_id']);
        $this->stock->addStockStatusToSelect($select, $website);
        foreach (['price', 'special_price', 'special_from_date', 'special_to_date'] as $attribute) {
            $products->addExpressionAttributeToSelect('raw_' . $attribute, '{{' . $attribute . '}}', $attribute);
        }
        $this->addQuantityLimits($select, $store['store_id']);
        $baseCurrency = $this->config->getValue(Currency::XML_PATH_CURRENCY_BASE);
        $sameCurrency = $baseCurrency && $baseCurrency === $store['currency']
            && $baseCurrency === $website->getBaseCurrencyCode();
        $this->addTierPrices($select, $store['website_id']);
        $select->columns([
            'tier_currency_verified' => new \Zend_Db_Expr((int)$sameCurrency . ' AND tier_website.rate = 1'),
            'tier_website_enabled' => new \Zend_Db_Expr((int)!$products->getAttribute('tier_price')->isScopeGlobal()),
        ]);

        return $select;
    }

    /**
     * Read the four native quantity-one keys without multiplying the product rows.
     *
     * @param Select $select
     * @param int $websiteId
     */
    private function addTierPrices(Select $select, int $websiteId): void
    {
        $db = $this->resource->getConnection();
        $guest = GroupInterface::NOT_LOGGED_IN_ID;
        $table = $this->resource->getTableName('catalog_product_entity_tier_price');
        foreach (self::TIER_KEYS as $alias => [$allGroups, $websiteScoped]) {
            $tierWebsite = $websiteScoped ? $websiteId : 0;
            $select->joinLeft(
                [$alias => $table],
                "$alias.entity_id = e.entity_id AND $alias.all_groups = $allGroups"
                    . " AND $alias.customer_group_id = $guest AND $alias.qty = 1 AND $alias.website_id = $tierWebsite",
                [$alias . '_value' => 'value', $alias . '_percent' => 'percentage_value']
            );
        }
        $select->joinLeft(
            ['tier_website' => $this->resource->getTableName('catalog_product_index_website')],
            'tier_website.website_id = ' . $websiteId,
            []
        );

        // A fractional threshold or malformed audience can affect the cart while escaping the native index.
        $tierRows = $db->select()->from(
            ['tier' => $table],
            new \Zend_Db_Expr('1')
        )->where('tier.entity_id = e.entity_id')->where('tier.website_id IN (?)', [0, $websiteId])
            ->where('(tier.all_groups <> 0 OR tier.customer_group_id = ?)', $guest)
            ->where('tier.qty <= 1')
            ->where('(tier.qty < 1 OR tier.all_groups > 1 OR tier.customer_group_id <> ?)', $guest);
        $select->columns(['has_unsupported_tier' => new \Zend_Db_Expr('EXISTS (' . $tierRows . ')')]);
    }

    /**
     * Find the native rule date at the observation time, if storefront and website agree.
     *
     * @param array $store
     * @param string $at Database observation time in UTC
     */
    public function ruleDate(array $store, string $at): ?string
    {
        $default = $this->stores->getWebsite($store['website_id'])->getDefaultStore();
        if (!$default || !$default->getId()) {
            return null;
        }

        $utc = new DateTimeImmutable($at, new DateTimeZone('UTC'));
        $date = $this->timezone->scopeDate($store['store_id'], $utc, true)->format('Y-m-d');
        $defaultId = (int)$default->getId();
        $websiteDate = $defaultId === $store['store_id']
            ? $date
            : $this->timezone->scopeDate($defaultId, $utc, true)->format('Y-m-d');
        return $date === $websiteDate ? $date : null;
    }

    /**
     * Add the native daily rule price and verify that a current guest rule matches the product.
     *
     * @param Select $select
     * @param int $websiteId
     * @param string $date
     */
    public function addCatalogRules(Select $select, int $websiteId, string $date): void
    {
        $db = $this->resource->getConnection();
        $guest = GroupInterface::NOT_LOGGED_IN_ID;
        $select->joinLeft(
            ['rule_price' => $this->resource->getTableName('catalogrule_product_price')],
            'rule_price.product_id = e.entity_id AND rule_price.website_id = ' . $websiteId
                . ' AND rule_price.customer_group_id = ' . $guest
                . $db->quoteInto(' AND rule_price.rule_date = ?', $date),
            ['indexed_catalog_rule_price' => 'rule_price.rule_price']
        );

        $matchingRule = $db->select()->from(
            ['rule_product' => $this->resource->getTableName('catalogrule_product')],
            new \Zend_Db_Expr('1')
        )->joinInner(
            ['rule_definition' => $this->resource->getTableName('catalogrule')],
            'rule_definition.rule_id = rule_product.rule_id AND rule_definition.is_active = 1',
            []
        )->joinInner(
            ['rule_website' => $this->resource->getTableName('catalogrule_website')],
            'rule_website.rule_id = rule_product.rule_id AND rule_website.website_id = rule_product.website_id',
            []
        )->joinInner(
            ['rule_group' => $this->resource->getTableName('catalogrule_customer_group')],
            'rule_group.rule_id = rule_product.rule_id'
                . ' AND rule_group.customer_group_id = rule_product.customer_group_id',
            []
        )->where('rule_product.product_id = e.entity_id')
            ->where('rule_product.website_id = ?', $websiteId)
            ->where('rule_product.customer_group_id = ?', $guest)
            ->where('(rule_definition.from_date IS NULL OR rule_definition.from_date <= ?)', $date)
            ->where('(rule_definition.to_date IS NULL OR rule_definition.to_date >= ?)', $date);
        $select->columns(['has_catalog_rule' => new \Zend_Db_Expr('EXISTS (' . $matchingRule . ')')]);
    }

    /**
     * Read a keyset page, optionally limited to the affected products.
     *
     * @param Select $query
     * @param int $cursor
     * @param array|null $ids
     */
    public function page(Select $query, int $cursor, ?array $ids): array
    {
        $page = (clone $query)->where('e.entity_id > ?', $cursor);
        if ($ids !== null) {
            $page->where('e.entity_id IN (?)', $ids);
        }
        return $this->resource->getConnection()->fetchAll($page);
    }

    /**
     * Verify the native single-unit price against the guest final price index.
     *
     * @param array $row
     * @param int $storeId
     */
    public function qualify(array $row, int $storeId): ?array
    {
        if (!(int)$row['is_salable'] || (bool)($row['has_unsupported_tier'] ?? false)) {
            return null;
        }
        $regular = $this->money($row['raw_price']);
        $final = $this->money($row['indexed_price']);
        if ($regular === null || $final === null) {
            return null;
        }
        $base = $regular;
        $special = $row['raw_special_price'];
        $rulePrice = $row['indexed_catalog_rule_price'] ?? null;
        if ((bool)($row['has_catalog_rule'] ?? false) !== ($rulePrice !== null)) {
            return null;
        }
        if ($rulePrice !== null) {
            $rule = $this->money($rulePrice);
            if ($rule === null || $special !== null) {
                return null;
            }
            if (bccomp($rule, $base, 4) < 0) {
                $base = $rule;
            }
        }
        if ($special !== null) {
            $special = $this->money($special);
            if ($special === null || $row['raw_special_to_date']
                || !$this->timezone->isScopeDateInInterval($storeId, $row['raw_special_from_date'])
            ) {
                return null;
            }
            if (bccomp($special, $base, 4) < 0) {
                $base = $special;
            }
        }
        if (!$this->tierPriceMatches($row, $regular, $base, $final)) {
            return null;
        }

        return ['product_id' => (int)$row['product_id'], 'sku' => $row['sku'], 'gross_price' => $final];
    }

    /**
     * Verify both the index calculation and the storefront's tier precedence at quantity one.
     *
     * @param array $row
     * @param string $regular
     * @param string $base Lowest verified regular, special or rule price
     * @param string $final
     */
    private function tierPriceMatches(array $row, string $regular, string $base, string $final): bool
    {
        $tiers = [];
        $indexExpected = $base;
        foreach (array_keys(self::TIER_KEYS) as $key) {
            $fixed = $row[$key . '_value'] ?? null;
            $percent = $row[$key . '_percent'] ?? null;
            if ($fixed === null && $percent === null) {
                continue;
            }
            $price = $percent === null ? $this->money($fixed) : $this->percentTierPrice($regular, $percent);
            if (empty($row['tier_currency_verified']) || $price === null) {
                return false;
            }
            $tiers[$key] = $price;
            if (bccomp($price, $indexExpected, 4) < 0) {
                $indexExpected = $price;
            }
        }
        if ($indexExpected !== $final) {
            return false;
        }

        // The storefront's website row replaces the global row for the same group and quantity.
        if (empty($row['tier_website_enabled'])) {
            unset($tiers['tier_guest_website'], $tiers['tier_all_website']);
        }
        $guest = $tiers['tier_guest_website'] ?? $tiers['tier_guest_global'] ?? null;
        $all = $tiers['tier_all_website'] ?? $tiers['tier_all_global'] ?? null;
        // At the same quantity a guest-specific tier can take precedence over an all-groups tier.
        $nativeTier = $guest ?? $all;
        return ($nativeTier !== null && bccomp($nativeTier, $base, 4) < 0 ? $nativeTier : $base) === $final;
    }

    /**
     * Apply a percent discount to the regular amount using exact decimal arithmetic.
     *
     * @param string $regular
     * @param mixed $percent
     */
    private function percentTierPrice(string $regular, mixed $percent): ?string
    {
        $discount = $this->money($percent);
        if ($discount === null || bccomp($discount, '100', 4) > 0) {
            return null;
        }

        $product = bcmul($regular, bcsub('100', $discount, 4), 8);
        return $this->money(bcdiv($product, '100', 10));
    }

    /**
     * Apply the guest's native quantity settings in the same bulk query.
     *
     * @param Select $select
     * @param int $storeId
     */
    private function addQuantityLimits(Select $select, int $storeId): void
    {
        $db = $this->resource->getConnection();
        $select->joinInner(
            ['stock_item' => $this->resource->getTableName('cataloginventory_stock_item')],
            'stock_item.product_id = e.entity_id AND stock_item.stock_id = ' . Stock::DEFAULT_STOCK_ID,
            []
        );
        $minimum = $db->getCheckSql(
            'stock_item.use_config_min_sale_qty = 1',
            (float)$this->stockConfig->getMinSaleQty($storeId, GroupInterface::NOT_LOGGED_IN_ID),
            'stock_item.min_sale_qty'
        );
        $maximum = $db->getCheckSql(
            'stock_item.use_config_max_sale_qty = 1',
            (float)$this->stockConfig->getMaxSaleQty($storeId),
            'stock_item.max_sale_qty'
        );
        $increments = $db->getCheckSql(
            'stock_item.use_config_enable_qty_inc = 1',
            (int)$this->stockConfig->getEnableQtyIncrements($storeId),
            'stock_item.enable_qty_increments'
        );
        $select->where($minimum . ' <= 1')->where($maximum . ' >= 1')->where($increments . ' = 0');
    }

    /**
     * Accept only exact, nonnegative values representable by the evidence ledger.
     *
     * @param mixed $value
     */
    private function money(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,4}0*)?\z/', $value)) {
            return null;
        }

        return bcadd($value, '0', 4);
    }
}
