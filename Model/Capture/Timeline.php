<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use Magento\Framework\App\ResourceConnection;

class Timeline
{
    /**
     * Initialize the native services used by this component.
     *
     * @param ResourceConnection $resource
     * @param Checkpoint $checkpoint
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Checkpoint $checkpoint
    ) {
    }

    /**
     * Read closed automatic evidence, including a segment that started before the requested window.
     *
     * @param array $scope
     * @param string $fromUtc
     * @param string $untilUtc
     * @return array<array{from_utc:string,until_utc:string,gross_price:string,source:string}>
     */
    public function read(array $scope, string $fromUtc, string $untilUtc): array
    {
        $id = (int)$scope['product_id'];
        return $this->readMany($scope, [$id => $scope['sku']], $fromUtc, $untilUtc)[$id] ?? [];
    }

    /**
     * Find the lowest closed candidate without a whole second of coverage for each exact SKU.
     *
     * Keep this diagnostic outside the evidence timeline and the public calculation.
     *
     * @param array $scope
     * @param array $skus Exact SKU by product ID.
     * @param array $window
     * @return array
     */
    public function unconfirmed(array $scope, array $skus, array $window): array
    {
        if (!$skus || $scope['selection'] !== '' || !in_array($scope['country'], ScopePolicy::MARKETS, true)) {
            return [];
        }
        $db = $this->resource->getConnection();
        $rank = 'ROW_NUMBER() OVER (PARTITION BY product_id, CAST(sku AS BINARY)'
            . ' ORDER BY gross_price, seen_at, interval_id)';
        $candidates = $db->select()->from($this->resource->getTableName(Ledger::INTERVALS), [
            'product_id', 'sku', 'seen_at', 'gross_price', 'position' => new \Zend_Db_Expr($rank),
        ])->where('product_id IN (?)', array_keys($skus))
            ->where('is_open = 0 AND from_utc = until_utc AND seen_at <= from_utc')
            ->where('seen_at >= ?', $window['from_utc'])->where('seen_at < ?', $window['until_utc'])
            ->where('CAST(source AS BINARY) LIKE ?', 'automatic/%');
        foreach (['store_id', 'website_id', 'currency', 'country'] as $field) {
            $candidates->where($db->quoteIdentifier($field) . ' = ?', $scope[$field]);
        }
        $rows = $db->fetchAll($db->select()->from(['short_prices' => $candidates])->where('position = 1'));
        $result = [];
        foreach ($rows as $row) {
            $id = $row['product_id'];
            if (($skus[$id] ?? null) === $row['sku']) {
                $result[$id] = [
                    'unconfirmed_price' => $row['gross_price'],
                    'unconfirmed_at_utc' => $row['seen_at'],
                ];
            }
        }
        return $result;
    }

    /**
     * Verify evidence independently per SKU. A null result requires smaller reads.
     *
     * @param array $scope
     * @param array $skus Exact SKU by product ID.
     * @param string $fromUtc
     * @param string $untilUtc
     * @param int|null $limit
     * @return array|null
     */
    public function readMany(
        array $scope,
        array $skus,
        string $fromUtc,
        string $untilUtc,
        ?int $limit = null
    ): ?array {
        if (!$skus || $fromUtc >= $untilUtc || !in_array($scope['country'] ?? '', ScopePolicy::MARKETS, true)) {
            return [];
        }
        $db = $this->resource->getConnection();
        $until = 'GREATEST(i.until_utc, COALESCE(c.verified_at, i.until_utc))';
        $last = 'GREATEST(i.seen_at, COALESCE(c.verified_at, i.seen_at))';
        $block = count($skus) === 1
            ? (string)$this->checkpoint->block((int)array_key_first($skus))
            : '(i.product_id DIV ' . Checkpoint::SIZE . ')';
        $select = $db->select()->from(['i' => $this->resource->getTableName(Ledger::INTERVALS)], [
            'product_id', 'sku',
            'from_utc', 'until_utc' => new \Zend_Db_Expr($until), 'gross_price', 'source',
        ])->joinLeft(
            ['c' => $this->resource->getTableName(Checkpoint::TABLE)],
            'i.is_open = 1 AND c.store_id = i.store_id AND c.block_id = ' . $block,
            []
        )->where('i.from_utc < ?', $untilUtc)
            ->where($until . ' > ?', $fromUtc)
            ->where('i.from_utc < ' . $until)
            ->where($until . ' <= ' . $last)
            ->where('i.product_id IN (?)', array_keys($skus))->order(['i.product_id ASC', 'i.from_utc ASC']);
        foreach (['store_id', 'website_id', 'currency', 'country'] as $field) {
            $select->where($db->quoteIdentifier('i.' . $field) . ' = ?', $scope[$field]);
        }
        if (count($skus) === 1) {
            $select->where('CAST(i.sku AS BINARY) = ?', reset($skus));
        }
        if ($limit !== null) {
            $select->limit($limit + 1);
        }
        $rows = $db->fetchAll($select);
        if ($limit !== null && count($rows) > $limit) {
            return null;
        }
        $previousEnd = [];
        $rejected = [];
        $result = [];
        foreach ($rows as $row) {
            $id = $row['product_id'];
            if (isset($rejected[$id]) || ($skus[$id] ?? null) !== $row['sku']) {
                continue;
            }
            if ((isset($previousEnd[$id]) && $row['from_utc'] < $previousEnd[$id])
                || !str_starts_with($row['source'], 'automatic/')
            ) {
                $rejected[$id] = true;
                unset($result[$id]);
                continue;
            }
            $previousEnd[$id] = $row['until_utc'];
            unset($row['product_id'], $row['sku']);
            $result[$id][] = $row;
        }
        return $result;
    }
}
