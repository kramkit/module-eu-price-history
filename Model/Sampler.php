<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use KramKit\EuPriceHistory\Model\Capture\IndexStatus;
use KramKit\EuPriceHistory\Model\Capture\Ledger;
use KramKit\EuPriceHistory\Model\Capture\Recorder;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Sampler
{
    private const PAGE_SIZE = 500;

    /**
     * Initialize the native services used by this component.
     *
     * @param ResourceConnection $resource
     * @param Catalog $catalog
     * @param CollectionFactory $collections
     * @param Coordinator $coordinator
     * @param Recorder $recorder
     * @param Ledger $ledger
     * @param Audience $audience
     * @param IndexStatus $indexes
     * @param LockManagerInterface $locks
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly CollectionFactory $collections,
        private readonly Coordinator $coordinator,
        private readonly Recorder $recorder,
        private readonly Ledger $ledger,
        private readonly Audience $audience,
        private readonly IndexStatus $indexes,
        private readonly LockManagerInterface $locks
    ) {
    }

    /**
     * Record legacy diagnostics and reconcile automatic capture when enabled.
     *
     * @param string $code
     */
    public function capture(string $code): array
    {
        $store = $this->catalog->store($code);
        return $store + [
            'products_seen' => $this->sample($store),
            'automatic' => $this->recorder->capture($store, null, 'manual_capture', $this->coordinator->exclusive(...)),
        ];
    }

    /**
     * Collect diagnostic changes only, without touching automatic guest evidence.
     *
     * @param string $code
     * @param int $group
     * @return array
     */
    public function observeGroup(string $code, int $group): array
    {
        $scope = $this->groupScope($code, $group);
        if (!$this->indexes->ready()) {
            throw new LocalizedException(__('Wait for the price and inventory indexes to finish.'));
        }
        return $scope + ['diagnostic_only' => true, 'samples_recorded' => $this->sampleGroup($scope, null, 30)];
    }

    /**
     * Record the current diagnostic price after successful native publication where indexes are ready.
     *
     * @param string $code
     * @param int $group
     * @param int[]|null $ids
     */
    public function observePublishedGroup(string $code, int $group, ?array $ids): void
    {
        if ($ids === [] || $this->resource->getConnection()->getTransactionLevel() !== 0) {
            return;
        }
        $scope = $this->groupScope($code, $group);
        if ($this->indexes->ready()) {
            $this->sampleGroup($scope, $ids, 0);
        }
    }

    /**
     * Refresh automatic evidence without creating a catalog-wide diagnostic sample.
     *
     * @param string $code
     */
    public function reconcile(string $code): array
    {
        $store = $this->catalog->store($code);
        return $store + $this->recorder->capture($store, null, 'cron', $this->coordinator->exclusive(...));
    }

    /**
     * Read the automatic capture status for an active store view.
     *
     * @param string $code
     */
    public function health(string $code): array
    {
        $store = $this->catalog->store($code);
        return $store + $this->recorder->health($store);
    }

    /**
     * Run bounded pruning without racing automatic interval writers.
     */
    public function prune(): void
    {
        $this->ledger->prune($this->coordinator->exclusive(...));
    }

    /**
     * Resolve a signed-in group within an active store's native website.
     *
     * @param string $code
     * @param int $group
     * @return array
     */
    private function groupScope(string $code, int $group): array
    {
        $store = $this->catalog->store($code);
        if ($group <= 0 || !$this->audience->allowed($store['website_id'], (new GroupId($group))->value)) {
            throw new LocalizedException(__('Choose a signed-in group available on this website.'));
        }
        return $store + ['customer_group_id' => $group];
    }

    /**
     * Share one diagnostic lock across hourly, manual and reindex observation for this audience.
     *
     * @param array $scope
     * @param int[]|null $ids
     * @param int $timeout
     * @return int
     */
    private function sampleGroup(array $scope, ?array $ids, int $timeout): int
    {
        $lock = 'kramkit_eu_group_' . $scope['store_id'] . '_' . $scope['customer_group_id'];
        if (!$this->locks->lock($lock, $timeout)) {
            if ($timeout === 0) {
                return 0;
            }
            throw new LocalizedException(__('Another observation for this store and group is still running.'));
        }
        try {
            return $this->sample($scope, $ids);
        } finally {
            $this->locks->unlock($lock);
        }
    }

    /**
     * Read indexed prices for the selected audience in bounded product batches.
     *
     * @param array $store
     * @param int[]|null $ids
     * @return int
     */
    private function sample(array $store, ?array $ids = null): int
    {
        $products = $this->collections->create();
        $products->setStoreId($store['store_id'])
            ->addStoreFilter($store['store_id'])
            ->addPriceData($store['customer_group_id'] ?? 0, $store['website_id'])
            ->addAttributeToFilter('type_id', 'simple')
            ->addAttributeToFilter('has_options', 0)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $select = $products->getSelect()->reset(Select::COLUMNS)->columns([
            'product_id' => 'e.entity_id',
            'sku' => 'e.sku',
            'indexed_price' => 'price_index.final_price',
        ])->where('price_index.final_price IS NOT NULL')->order('e.entity_id ASC')->limit(self::PAGE_SIZE);

        $count = 0;
        if ($ids !== null) {
            foreach (array_chunk($ids, self::PAGE_SIZE) as $batch) {
                [$written] = $this->recordBatch((clone $select)->where('e.entity_id IN (?)', $batch), $store);
                $count += $written;
            }
            return $count;
        }

        $cursor = 0;
        do {
            [$written, $cursor, $seen] = $this->recordBatch((clone $select)->where('e.entity_id > ?', $cursor), $store);
            $count += $written;
        } while ($seen === self::PAGE_SIZE);

        return $count;
    }

    /**
     * Keep the first observation each UTC day and subsequent changes for signed-in groups.
     *
     * @param Select $select
     * @param array $store
     * @return array{int, int, int} Written count, last product ID and result count.
     */
    private function recordBatch(Select $select, array $store): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(History::SAMPLES);
        $at = null;
        if (isset($store['customer_group_id'])) {
            $at = $this->ledger->now();
            // A backward scan on the pruning index can revisit the entire day for every unseen SKU.
            // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql -- Magento Select cannot express an index hint.
            $previous = 'SELECT s.indexed_price FROM ' . $db->quoteIdentifier($table) . ' AS s FORCE INDEX (PRIMARY)'
                . $db->quoteInto(' WHERE s.store_id = ?', $store['store_id'])
                . ' AND s.product_id = e.entity_id'
                . $db->quoteInto(' AND s.website_id = ?', $store['website_id'])
                . $db->quoteInto(' AND s.currency = ?', $store['currency'])
                . ' AND s.sku = e.sku AND CAST(s.sku AS BINARY) = CAST(e.sku AS BINARY)'
                . $db->quoteInto(' AND s.customer_group_id = ?', $store['customer_group_id'])
                . $db->quoteInto(' AND s.observed_at >= ?', substr($at, 0, 10) . ' 00:00:00')
                . ' ORDER BY s.observed_at DESC LIMIT 1';
            $select->where('NOT (price_index.final_price <=> (' . $previous . '))');
        }
        $rows = $db->fetchAll($select);
        if (!$rows) {
            return [0, 0, 0];
        }
        $at ??= $this->ledger->now();
        $batch = array_map(static fn(array $row) => $store + $row + ['observed_at' => $at], $rows);
        $inserted = $db->insertOnDuplicate($table, $batch, ['product_id']);
        $seen = count($rows);
        return [isset($store['customer_group_id']) ? $inserted : $seen, (int)end($rows)['product_id'], $seen];
    }
}
