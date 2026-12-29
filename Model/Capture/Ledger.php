<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Ledger
{
    public const INTERVALS = 'kramkit_eu_price_auto_interval';
    private const STATE = 'kramkit_eu_price_capture_state';
    private const PRUNE_BATCH_SIZE = 1000;
    private const PRUNE_BATCHES = 20;
    private const RETENTION_DAYS = 90;

    /**
     * Initialize the native services used by this component.
     *
     * @param ResourceConnection $resource
     * @param Continuity $continuity
     * @param Checkpoint $checkpoint
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Continuity $continuity,
        private readonly Checkpoint $checkpoint
    ) {
    }

    /**
     * Use the primary database UTC clock for consistent checkpoint boundaries.
     */
    public function now(): string
    {
        return (string)$this->db()->fetchOne('SELECT UTC_TIMESTAMP()');
    }

    /**
     * Recheck one aligned range. A partial catalog mutation cannot certify its neighbours.
     *
     * @param array $store
     * @param int $block
     * @param array $offers
     * @param string $at
     * @param string $source
     * @param int[]|null $ids
     * @return bool Whether we could advance a matching checkpoint.
     */
    public function reconcile(
        array $store,
        int $block,
        array $offers,
        string $at,
        string $source,
        ?array $ids
    ): bool {
        $db = $this->db();
        $table = $this->resource->getTableName(Checkpoint::TABLE);
        $key = ['store_id' => $store['store_id'], 'block_id' => $block];
        $previous = $db->fetchRow($db->select()->from($table)
            ->where('store_id = ?', $key['store_id'])->where('block_id = ?', $block)->forUpdate(true)) ?: [];
        $fingerprint = $ids === null ? $this->checkpoint->fingerprint($store, $offers) : null;
        $matched = $fingerprint !== null && $this->checkpoint->matches($previous, $fingerprint, $at);
        if (!$matched) {
            $this->mergeRange($store, $block, $offers, $at, $source, $ids, $previous['verified_at'] ?? null);
        }
        if ($ids === null) {
            $db->insertOnDuplicate($table, $key + [
                'verified_at' => $at,
                'fingerprint' => $fingerprint,
            ], ['verified_at', 'fingerprint']);
        } elseif (isset($previous['fingerprint'])) {
            $db->update($table, ['fingerprint' => null], [
                'store_id = ?' => $key['store_id'], 'block_id = ?' => $block,
            ]);
        }
        return $matched;
    }

    /**
     * Keep stable open intervals, preserve the confirmed prefix of every departure and insert new candidates.
     *
     * @param array $store
     * @param int $block
     * @param array $offers
     * @param string $at
     * @param string $source
     * @param int[]|null $ids
     * @param string|null $verified
     * @return void
     */
    private function mergeRange(
        array $store,
        int $block,
        array $offers,
        string $at,
        string $source,
        ?array $ids,
        ?string $verified
    ): void {
        $db = $this->db();
        $table = $this->resource->getTableName(self::INTERVALS);
        $select = $db->select()->from($table)
            ->where('store_id = ?', $store['store_id'])
            ->where('is_open = 1')
            ->where('product_id >= ?', $block * Checkpoint::SIZE)
            ->where('product_id < ?', ($block + 1) * Checkpoint::SIZE)
            ->forUpdate(true);
        if ($ids !== null) {
            $select->where('product_id IN (?)', $ids);
        }
        $closing = [];
        $extend = [];
        foreach ($db->fetchAll($select) as $stored) {
            $id = $stored['product_id'];
            $row = $this->checkpoint->effective($stored, $verified);
            if (isset($offers[$id])) {
                $next = $this->continuity->advance($row, $store + $offers[$id], $at, $source);
                if (isset($next['interval_id'])) {
                    if ($ids !== null && $next !== $stored) {
                        $extend[] = $next;
                    }
                    unset($offers[$id]);
                    continue;
                }
            }
            $closing[] = $stored['interval_id'];
        }
        if ($closing) {
            $this->freeze(['interval_id IN (?)' => $closing], $verified);
        }
        if ($extend) {
            $db->insertOnDuplicate($table, $extend, ['seen_at', 'until_utc']);
        }
        if ($offers) {
            $new = [];
            $start = gmdate('Y-m-d H:i:s', strtotime($at . ' UTC') + 1);
            foreach ($offers as $offer) {
                $new[] = $store + $offer + [
                    'from_utc' => $start,
                    'until_utc' => $start,
                    'seen_at' => $at,
                    'source' => 'automatic/' . $source,
                    'is_open' => 1,
                ];
            }
            $db->insertMultiple($table, $new);
        }
    }

    /**
     * Invalidate matching range fingerprints before a native change, even when its write later fails.
     *
     * @param int $storeId
     * @param int[]|null $ids
     * @return void
     */
    public function close(int $storeId, ?array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $db = $this->db();
        $table = $this->resource->getTableName(Checkpoint::TABLE);
        $ranges = ['store_id = ?' => $storeId];
        $rows = ['store_id = ?' => $storeId, 'is_open = ?' => 1];
        if ($ids !== null) {
            $ranges['block_id IN (?)'] = array_unique(array_map([$this->checkpoint, 'block'], $ids));
            $rows['product_id IN (?)'] = $ids;
        }
        $db->update($table, ['fingerprint' => null], $ranges);
        $this->freeze($rows, null, $storeId);
    }

    /**
     * Closed rows carry their own evidence timestamp and never depend on subsequent page observations.
     *
     * @param array $conditions
     * @param string|null $verified
     * @param int|null $storeId
     * @return void
     */
    private function freeze(array $conditions, ?string $verified, ?int $storeId = null): void
    {
        $db = $this->db();
        $data = ['is_open' => 0];
        if ($storeId !== null) {
            $query = $db->select()->from($this->resource->getTableName(Checkpoint::TABLE), 'verified_at')
                ->where('store_id = ?', $storeId)
                ->where('block_id = (product_id DIV ' . Checkpoint::SIZE . ')');
            $timestamp = 'COALESCE((' . $query . '), seen_at)';
        } elseif ($verified !== null) {
            $timestamp = $db->quote($verified);
        }
        if (isset($timestamp)) {
            $data['until_utc'] = new \Zend_Db_Expr('GREATEST(until_utc, ' . $timestamp . ')');
            $data['seen_at'] = new \Zend_Db_Expr('GREATEST(seen_at, ' . $timestamp . ')');
        }
        $db->update($this->resource->getTableName(self::INTERVALS), $data, $conditions);
    }

    /**
     * Upsert operational status and, for a complete scan, its counts and timestamp.
     *
     * @param int $storeId
     * @param string $status
     * @param string $reason
     * @param string $at
     * @param array|null $counts
     */
    public function report(int $storeId, string $status, string $reason, string $at, ?array $counts = null): void
    {
        $row = [
            'store_id' => $storeId,
            'status' => $status,
            'reason' => $reason,
            'attempted_at' => $at,
        ];
        if ($counts !== null) {
            $row += [
                'products_seen' => $counts['products_seen'],
                'products_eligible' => $counts['products_eligible'],
                // A slow sweep cannot make its first range fresh by finishing a later one.
                'reconciled_at' => $counts['first_range_at'] ?? $at,
            ];
        }
        $this->db()->insertOnDuplicate($this->resource->getTableName(self::STATE), $row);
    }

    /**
     * Read the last recorded scope status.
     *
     * @param int $storeId
     */
    public function health(int $storeId): array
    {
        $db = $this->db();
        return $db->fetchRow(
            $db->select()->from($this->resource->getTableName(self::STATE))->where('store_id = ?', $storeId)
        ) ?: [];
    }

    /**
     * Give mutations a chance to run between maintenance batches.
     *
     * @param callable $guard
     */
    public function prune(callable $guard): void
    {
        $now = strtotime($this->now() . ' UTC');
        $cutoff = gmdate('Y-m-d H:i:s', $now - self::RETENTION_DAYS * 86400);
        for ($batch = 0; $batch < self::PRUNE_BATCHES; ++$batch) {
            if ($guard(fn() => $this->pruneIntervals($cutoff)) < self::PRUNE_BATCH_SIZE) {
                break;
            }
        }
        $this->pruneSamples(gmdate('Y-m-d H:i:s', $now - 45 * 86400));
    }

    /**
     * Refresh long-running evidence from its verified range. Discard abandoned and closed rows.
     *
     * @param string $cutoff
     * @return int
     */
    private function pruneIntervals(string $cutoff): int
    {
        $db = $this->db();
        $table = $this->resource->getTableName(self::INTERVALS);
        $rows = $db->fetchAll($db->select()->from(['i' => $table])->joinLeft(
            ['c' => $this->resource->getTableName(Checkpoint::TABLE)],
            'i.is_open = 1 AND c.store_id = i.store_id AND c.block_id = (i.product_id DIV ' . Checkpoint::SIZE . ')',
            ['verified_at']
        )->where('i.seen_at < ?', $cutoff)->order('i.seen_at ASC')->limit(self::PRUNE_BATCH_SIZE));
        $expired = [];
        $active = [];
        foreach ($rows as $row) {
            $verified = $row['verified_at'];
            unset($row['verified_at']);
            if ($verified === null || $verified < $cutoff) {
                $expired[] = $row['interval_id'];
            } else {
                $active[] = $this->checkpoint->effective($row, $verified);
            }
        }
        if ($active) {
            $db->insertOnDuplicate($table, $active, ['seen_at', 'until_utc']);
        }
        if ($expired) {
            $db->delete($table, ['interval_id IN (?)' => $expired]);
        }
        return count($rows);
    }

    /**
     * Delete old diagnostic points independently of evidence.
     *
     * @param string $cutoff
     */
    private function pruneSamples(string $cutoff): void
    {
        $db = $this->db();
        $table = $this->resource->getTableName('kramkit_eu_price_sample');
        $condition = $db->quoteInto('observed_at < ?', $cutoff);
        for ($batch = 0; $batch < self::PRUNE_BATCHES; ++$batch) {
            // The names are fixed infrastructure identifiers. The cutoff is quoted by Magento's adapter.
            $deleted = $db->query(
                // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql -- Magento's delete API has no row limit.
                'DELETE FROM ' . $db->quoteIdentifier($table) . ' WHERE ' . $condition . ' LIMIT '
                . self::PRUNE_BATCH_SIZE
            )->rowCount();
            if ($deleted < self::PRUNE_BATCH_SIZE) {
                break;
            }
        }
    }

    /**
     * Access the default Magento adapter shared with catalog reads.
     */
    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
