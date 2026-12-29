<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Review;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\EuPriceHistory\Model\Capture\Ledger;
use KramKit\EuPriceHistory\Model\Catalog;
use KramKit\EuPriceHistory\Model\History;
use Magento\Framework\App\ResourceConnection;
use Zend_Db_Expr;

/** A daily range describes actual index readings only. Missing days remain empty. */
class Observations
{
    /**
     * @param Catalog $catalog
     * @param Ledger $clock
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly Ledger $clock,
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * Read the last 30 UTC dates for the successfully priced audiences with one grouped sample query.
     *
     * @param string $storeCode
     * @param string $sku
     * @param int[] $groups
     * @return array
     */
    public function read(string $storeCode, string $sku, array $groups): array
    {
        $store = $this->catalog->store($storeCode);
        $product = $this->catalog->products($store, [$sku])[$sku] ?? null;
        if (!$groups || !$product || $product['sku'] !== $sku) {
            return [];
        }
        $now = $this->clock->now();
        $first = (new DateTimeImmutable($now, new DateTimeZone('UTC')))->modify('-29 days')->setTime(0, 0);
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(History::SAMPLES), [
            'customer_group_id', 'day' => new Zend_Db_Expr('DATE(observed_at)'),
            'low' => new Zend_Db_Expr('MIN(indexed_price)'), 'high' => new Zend_Db_Expr('MAX(indexed_price)'),
            'points' => new Zend_Db_Expr('COUNT(*)'), 'last' => new Zend_Db_Expr('MAX(observed_at)'),
        ])->where('store_id = ?', $store['store_id'])->where('website_id = ?', $store['website_id'])
            ->where('product_id = ?', $product['product_id'])->where('sku = ?', $sku)
            ->where('CAST(sku AS BINARY) = ?', $sku)->where('customer_group_id IN (?)', $groups)
            ->where('currency = ?', $store['currency'])->where('observed_at >= ?', $first->format('Y-m-d H:i:s'))
            ->where('observed_at <= ?', $now)
            ->group(['customer_group_id', new Zend_Db_Expr('DATE(observed_at)')])->order('day DESC');
        $series = array_fill_keys($groups, []);
        foreach ($db->fetchAll($query) as $point) {
            $series[(int)$point['customer_group_id']][] = $point;
        }
        return [
            'currency' => $store['currency'], 'from' => $first->format('Y-m-d'),
            'through' => substr($now, 0, 10), 'series' => $series,
        ];
    }
}
