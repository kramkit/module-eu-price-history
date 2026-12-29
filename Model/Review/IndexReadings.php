<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Review;

use KramKit\EuPriceHistory\Model\History;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Zend_Db_Expr;

/** Bounded catalog and observation reads for the merchant's coverage report. */
class IndexReadings
{
    /**
     * @param ResourceConnection $resource
     * @param CollectionFactory $collections
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CollectionFactory $collections
    ) {
    }

    /**
     * Select one website page and a sentinel without offset pagination.
     *
     * @param array $store
     * @param int $after
     * @param int $limit
     * @return array
     */
    public function page(array $store, int $after, int $limit): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(['p' => $this->resource->getTableName('catalog_product_entity')], [
            'product_id' => 'entity_id', 'sku', 'type_id', 'has_options',
        ])->joinInner(
            ['w' => $this->resource->getTableName('catalog_product_website')],
            'w.product_id = p.entity_id',
            []
        )->where('w.website_id = ?', $store['website_id'])->where('p.type_id = ?', 'simple')
            ->where('p.has_options = ?', 0)->where('p.entity_id > ?', $after)
            ->order('p.entity_id ASC')->limit($limit + 1);

        return $db->fetchAll($select);
    }

    /**
     * Use Magento's price table resolver, including separate website and group dimensions.
     *
     * @param array $store
     * @param int $group
     * @param int[] $ids
     * @return array
     */
    public function current(array $store, int $group, array $ids): array
    {
        $products = $this->collections->create();
        $products->setStoreId($store['store_id'])->addStoreFilter($store['store_id'])
            ->addPriceData($group, $store['website_id'])
            ->addAttributeToFilter('type_id', 'simple')->addAttributeToFilter('has_options', 0)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $query = $products->getSelect()->reset(Select::COLUMNS)->columns([
            'product_id' => 'e.entity_id', 'sku' => 'e.sku', 'price' => 'price_index.final_price',
        ])->where('e.entity_id IN (?)', $ids)->where('price_index.final_price IS NOT NULL');

        return $this->resource->getConnection()->fetchAssoc($query);
    }

    /**
     * Aggregate the entire page and retrieve the price from the exact latest second for each product and group.
     *
     * Always check the stored SKU byte for byte, including on case-insensitive installations.
     *
     * @param array $store
     * @param int[] $groups
     * @param int[] $ids
     * @param string $from
     * @param string $until
     * @return array
     */
    public function history(array $store, array $groups, array $ids, string $from, string $until): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(History::SAMPLES);
        $ranges = $db->select()->from(['s' => $table], [
            's.product_id', 's.customer_group_id', 's.sku',
            'last_at' => new Zend_Db_Expr('MAX(s.observed_at)'),
            'readings' => new Zend_Db_Expr('COUNT(*)'),
            'low' => new Zend_Db_Expr('MIN(s.indexed_price)'),
            'high' => new Zend_Db_Expr('MAX(s.indexed_price)'),
        ])->joinInner(
            ['p' => $this->resource->getTableName('catalog_product_entity')],
            'p.entity_id = s.product_id AND CAST(p.sku AS BINARY) = CAST(s.sku AS BINARY)',
            []
        )->where('s.store_id = ?', $store['store_id'])->where('s.product_id IN (?)', $ids)
            ->where('s.website_id = ?', $store['website_id'])->where('s.currency = ?', $store['currency'])
            ->where('s.customer_group_id IN (?)', $groups)->where('s.observed_at >= ?', $from)
            ->where('s.observed_at <= ?', $until)->group(['s.product_id', 's.customer_group_id', 's.sku']);
        $query = $db->select()->from(['r' => $ranges])->joinInner(
            ['latest' => $table],
            'latest.product_id = r.product_id AND latest.customer_group_id = r.customer_group_id'
            . ' AND latest.sku = r.sku AND CAST(latest.sku AS BINARY) = CAST(r.sku AS BINARY)'
            . ' AND latest.observed_at = r.last_at',
            ['last_price' => 'indexed_price']
        )->where('latest.store_id = ?', $store['store_id'])->where('latest.website_id = ?', $store['website_id'])
            ->where('latest.currency = ?', $store['currency']);
        $history = [];
        foreach ($db->fetchAll($query) as $row) {
            $history[(int)$row['customer_group_id']][(int)$row['product_id']] = $row;
        }
        return $history;
    }
}
