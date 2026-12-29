<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Campaign;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;

/** Read only the public projection. Consumers must also verify the live shopper price. */
class Published
{
    /**
     * @param ResourceConnection $resource
     * @param StoreRepositoryInterface $stores
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreRepositoryInterface $stores,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Find active display decisions for the requested storefront and product scope.
     *
     * @param string $storeCode
     * @param string $currency
     * @param int[] $productIds
     * @param string[] $selections Approved selection keys indexed by product ID.
     * @param string $code Exact coupon code, or an empty string for ordinary offers.
     * @param int $groupId
     * @return array[]
     */
    public function lookup(
        string $storeCode,
        string $currency,
        array $productIds,
        array $selections = [],
        string $code = '',
        int $groupId = 0
    ): array {
        $query = $this->query($storeCode, $currency, $productIds, $groupId);
        if ($query === null) {
            return [];
        }
        $db = $this->resource->getConnection();
        $output = [];
        foreach ($db->fetchAll($query) as $entry) {
            $productId = (int)$entry['product_id'];
            $row = json_decode($entry['display_data'], true, 16, JSON_THROW_ON_ERROR);
            if (($row['customer_group_id'] ?? 0) === $groupId && ($row['product_id'] ?? null) === $productId
                && $row['selection'] === ($selections[$productId] ?? '') && $row['code'] === $code
            ) {
                $output[$productId] = $row;
            }
        }
        return $output;
    }

    /**
     * Build the scoped read once so eligible catalog consumers can verify offers in the same query.
     *
     * @param string $storeCode
     * @param string $currency
     * @param int[] $productIds
     * @param int $groupId
     * @return \Magento\Framework\DB\Select|null
     */
    public function query(
        string $storeCode,
        string $currency,
        array $productIds,
        int $groupId = 0
    ): ?\Magento\Framework\DB\Select {
        $store = $this->stores->getActiveStoreByCode($storeCode);
        $id = (int)$store->getId();
        $path = 'kramkit_eu_price_history/general/';
        if (!$id || !$productIds || !$this->config->isSetFlag($path . 'display', ScopeInterface::SCOPE_STORE, $id)) {
            return null;
        }
        $market = $this->config->getValue($path . 'market', ScopeInterface::SCOPE_STORE, $id);
        if (!$market || !in_array($currency, $store->getAvailableCurrencyCodes(true), true)) {
            return null;
        }
        $db = $this->resource->getConnection();
        $now = gmdate('Y-m-d H:i:s');
        return $db->select()
            ->from(['c' => $this->resource->getTableName(Records::TABLE)], ['product_id', 'display_data'])
            ->joinInner(
                ['p' => $this->resource->getTableName('catalog_product_entity')],
                'p.entity_id = c.product_id AND CAST(p.sku AS BINARY) = c.sku',
                []
            )->joinInner(
                ['w' => $this->resource->getTableName('catalog_product_website')],
                'w.product_id = c.product_id AND w.website_id = c.website_id',
                []
            )->where('c.store_id = ?', $id)
            ->where('c.customer_group_id = ?', $groupId)
            ->where('c.website_id = ?', $store->getWebsiteId())
            ->where('c.country = ?', $market)
            ->where('c.currency = ?', $currency)
            ->where('c.product_id IN (?)', array_unique(array_map('intval', $productIds)))
            ->where('c.status = ?', 'active')
            ->where('c.starts_at <= ?', $now)
            ->where('c.ends_at > ?', $now);
    }
}
