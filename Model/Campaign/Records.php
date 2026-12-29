<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Campaign;

use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Ledger;
use KramKit\EuPriceHistory\Model\Sampler;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\StoreRepositoryInterface;

class Records
{
    public const TABLE = 'kramkit_eu_price_campaign';

    /**
     * @param ResourceConnection $resource
     * @param Input $input
     * @param StoreRepositoryInterface $stores
     * @param Sampler $sampler
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Input $input,
        private readonly StoreRepositoryInterface $stores,
        private readonly Sampler $sampler
    ) {
    }

    /**
     * Load a campaign and verify its archived evidence fingerprint.
     *
     * @param int $id
     * @param bool $lock Lock the row inside the caller's transaction.
     * @return array
     */
    public function load(int $id, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $record = $db->fetchRow($db->select()->from($this->resource->getTableName(self::TABLE))
            ->where('campaign_id = ?', $id)->forUpdate($lock));
        if (!$record || !hash_equals($record['fingerprint'], hash('sha256', $record['snapshot']))) {
            throw new LocalizedException(__('The requested campaign is missing or its evidence has changed.'));
        }
        return $record;
    }

    /**
     * List recent campaigns using the campaign ID as a pagination cursor.
     *
     * @param int $before Return campaigns below this ID when supplied.
     * @return array[]
     */
    public function recent(int $before = 0): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::TABLE), [
            'campaign_id', 'store_id', 'sku', 'country', 'currency', 'display_data', 'starts_at', 'ends_at',
            'status', 'author_id', 'approver_id', 'reason', 'customer_group_id',
        ])->order('campaign_id DESC')->limit(50);
        if ($before > 0) {
            $query->where('campaign_id < ?', $before);
        }
        return $db->fetchAll($query);
    }

    /**
     * Include new stores, current eligibility problems and missed reconciliation deadlines.
     *
     * @return array[]
     */
    public function health(): array
    {
        $report = [];
        foreach ($this->stores->getList() as $store) {
            if ($store->getId() && $store->isActive()) {
                $report[] = ['store' => $store->getCode()] + $this->sampler->health($store->getCode());
            }
        }
        return $report;
    }

    /**
     * Close a pending or active campaign and record the actor and reason.
     *
     * @param int $id
     * @param int $actor
     * @param string $reason
     * @param string $status
     * @return void
     */
    public function close(int $id, int $actor, string $reason, string $status = 'withdrawn'): void
    {
        $this->closeMany([$id], $actor, $reason, $status);
    }

    /**
     * Close the selected live campaigns with one timestamp.
     *
     * @param int[] $ids
     * @param int $actor
     * @param string $reason
     * @param string $status
     * @return void
     */
    private function closeMany(array $ids, int $actor, string $reason, string $status): void
    {
        $this->resource->getConnection()->update($this->resource->getTableName(self::TABLE), [
            'status' => $status,
            'reason' => $reason,
            'closed_by' => $actor,
            'closed_at' => gmdate('Y-m-d H:i:s'),
        ], ['campaign_id IN (?)' => $ids, 'status IN (?)' => ['pending', 'active']]);
    }

    /**
     * Invalidate overlapping decisions inside the same transaction as the evidence change.
     *
     * @param array $scope
     * @param array[] $intervals Changed evidence intervals.
     * @param int $actor Use zero for automatic invalidation.
     * @return void
     */
    public function invalidate(array $scope, array $intervals, int $actor = 0): void
    {
        $this->invalidateMany($scope, [['scope' => $scope, 'rows' => $intervals]], $actor);
    }

    /**
     * Invalidate live decisions for new evidence in a bounded batch from one store view.
     *
     * @param array $store
     * @param array[] $changes Changed scopes and new intervals.
     * @param int $actor Use zero for automatic invalidation.
     * @return void
     */
    public function invalidateMany(array $store, array $changes, int $actor = 0): void
    {
        $byScope = [];
        $products = [];
        foreach ($changes as ['scope' => $scope, 'rows' => $rows]) {
            $key = $this->campaignScopeKey($scope);
            foreach ($rows as $row) {
                $byScope[$key][] = $row;
            }
            $products[$scope['product_id']] = true;
        }
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::TABLE), [
            'campaign_id', 'window_start', 'starts_at', 'store_id', 'website_id', 'product_id',
            'currency', 'country', 'selection', 'customer_group_id',
        ])->where('store_id = ?', $store['store_id'])->where('website_id = ?', $store['website_id'])
            ->where('product_id IN (?)', array_keys($products))->where('status IN (?)', ['pending', 'active'])
            ->where('ends_at > ?', gmdate('Y-m-d H:i:s'))->order('campaign_id ASC')->forUpdate(true);
        $closed = [];
        foreach ($db->fetchAll($query) as $campaign) {
            foreach ($byScope[$this->campaignScopeKey($campaign)] ?? [] as $interval) {
                if ($campaign['window_start'] < $interval['until_utc']
                    && $interval['from_utc'] < $campaign['starts_at']
                ) {
                    $closed[] = (int)$campaign['campaign_id'];
                    break;
                }
            }
        }
        foreach (array_chunk($closed, 500) as $ids) {
            $this->closeMany($ids, $actor, 'evidence_changed', 'invalidated');
        }
    }

    /**
     * Identify the product and offer context within the selected storefront.
     *
     * @param array $scope
     * @return string
     */
    private function campaignScopeKey(array $scope): string
    {
        return implode("\0", [
            $scope['product_id'], $scope['currency'], $scope['country'], $scope['selection'],
            $scope['customer_group_id'] ?? 0,
        ]);
    }

    /**
     * Append a reviewed correction only when the expected revision still matches.
     *
     * @param int $id Price interval ID.
     * @param int $revision Expected correction revision.
     * @param string $price Replacement gross price.
     * @param string $source Evidence reference for the correction.
     * @param int $actor Reviewer ID.
     * @return void
     */
    public function correct(int $id, int $revision, string $price, string $source, int $actor): void
    {
        $amount = $this->input->price($price);
        if ($actor <= 0 || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,127}\z/', $source)) {
            throw new LocalizedException(__('Supply a reviewer and a valid correction reference.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Ledger::CORRECTION);
        $intervals = $this->resource->getTableName(Ledger::TABLE);
        $productId = $db->fetchOne($db->select()->from($intervals, 'product_id')->where('interval_id = ?', $id));
        $db->beginTransaction();
        try {
            // Match the lock order used for imports and campaign submissions.
            $db->fetchOne($db->select()->from($this->resource->getTableName('catalog_product_entity'), 'entity_id')
                ->where('entity_id = ?', (int)$productId)->forUpdate(true));
            $item = $db->fetchRow($db->select()->from($intervals)
                ->where('interval_id = ?', $id)->forUpdate(true));
            $last = $db->fetchOne($db->select()->from($table, 'correction_id')
                ->where('interval_id = ?', $id)->order('correction_id DESC')->limit(1)->forUpdate(true));
            if (!$item || (int)$last !== $revision) {
                throw new LocalizedException(__('Refresh the interval before submitting another correction.'));
            }
            $db->insert($table, [
                'interval_id' => $id,
                'gross_price' => $amount,
                'source' => $source,
                'reviewer_id' => $actor,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->invalidate($item, [$item], $actor);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
