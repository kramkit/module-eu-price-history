<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;

class Ledger
{
    public const TABLE = 'kramkit_eu_price_interval';
    public const CORRECTION = 'kramkit_eu_price_correction';
    private const INTERVAL = ['from_utc', 'until_utc', 'gross_price', 'source'];

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Load evidence intervals, applying reviewed amendments unless original rows are requested.
     *
     * @param array $scope
     * @param string $from Inclusive UTC bound.
     * @param string $until Exclusive UTC bound.
     * @param bool $original Preserve source values for import reconciliation.
     * @param bool $lock Lock the source rows in the caller's transaction.
     * @return array[]
     */
    public function rows(array $scope, string $from, string $until, bool $original = false, bool $lock = false): array
    {
        $fields = self::INTERVAL;
        if (!$original) {
            $fields[] = 'interval_id';
        }
        $query = $this->select(self::TABLE, $scope, $fields)
            ->where('from_utc < ?', $until)
            ->where('until_utc > ?', $from)
            ->order('from_utc ASC')
            ->forUpdate($lock);
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($query);
        if ($original || !$rows) {
            return $rows;
        }
        return $this->amend($rows);
    }

    /**
     * Read bounded manual evidence for a batch with identical window and selling context.
     *
     * A null result requests smaller reads for a densely populated batch.
     *
     * @param array $scope
     * @param array $skus Product ID to byte-exact SKU.
     * @param string $from
     * @param string $until
     * @param int $limit
     * @return array|null
     */
    public function forPlan(array $scope, array $skus, string $from, string $until, int $limit): ?array
    {
        $db = $this->resource->getConnection();
        $latest = $db->select()
            ->from(['rev' => $this->resource->getTableName(self::CORRECTION)], 'rev.gross_price')
            ->where('rev.interval_id = i.interval_id')->order('rev.correction_id DESC')->limit(1);
        $query = $db->select()->from(['i' => $this->resource->getTableName(self::TABLE)], [
            'product_id', 'sku', 'from_utc', 'until_utc',
            'gross_price' => new \Zend_Db_Expr('COALESCE((' . $latest . '), i.gross_price)'),
        ])->where('product_id IN (?)', array_keys($skus))
            ->where('customer_group_id = ?', $scope['customer_group_id'] ?? 0)
            ->where('from_utc < ?', $until)->where('until_utc > ?', $from)
            ->order(['product_id ASC', 'from_utc ASC'])->limit($limit + 1);
        foreach (['store_id', 'website_id', 'currency', 'country', 'selection'] as $key) {
            $query->where($db->quoteIdentifier($key) . ' = ?', $scope[$key]);
        }
        $rows = $db->fetchAll($query);
        if (count($rows) > $limit) {
            return null;
        }
        $result = [];
        foreach ($rows as $row) {
            $id = $row['product_id'];
            if (($skus[$id] ?? null) === $row['sku']) {
                unset($row['sku'], $row['product_id']);
                $result[$id][] = $row;
            }
        }
        return $result;
    }

    /**
     * Apply reviewed corrections in revision order and retain the full trail for evidence review.
     *
     * @param array $rows
     * @return array
     */
    private function amend(array $rows): array
    {
        $db = $this->resource->getConnection();
        $changes = $db->fetchAll($db->select()->from($this->resource->getTableName(self::CORRECTION))
            ->where('interval_id IN (?)', array_column($rows, 'interval_id'))->order('correction_id ASC'));
        $byId = [];
        foreach ($changes as $change) {
            $byId[$change['interval_id']][] = $change;
        }
        foreach ($rows as &$row) {
            $trail = $byId[$row['interval_id']] ?? [];
            if ($trail) {
                $row['original'] = ['gross_price' => $row['gross_price'], 'source' => $row['source']];
                $row['amendments'] = $trail;
                $last = end($trail);
                $row['source'] = $last['source'];
                $row['gross_price'] = $last['gross_price'];
            }
        }
        return $rows;
    }

    /**
     * Read original evidence within each requested scope and time window in one query.
     *
     * @param array $store
     * @param array[] $groups Bounded list of scopes with chronologically sorted intervals.
     * @param bool $lock
     * @return array[]
     */
    public function migrationRows(array $store, array $groups, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $columns = [
            'store_id', 'product_id', 'website_id', 'currency', 'sku', 'country', 'selection', 'customer_group_id',
        ];
        $query = $db->select()->from($this->resource->getTableName(self::TABLE), [...$columns, ...self::INTERVAL])
            ->where('store_id = ?', $store['store_id'])->where('website_id = ?', $store['website_id']);
        $ranges = [];
        foreach ($groups as ['scope' => $scope, 'rows' => $rows]) {
            $matches = [$db->quoteInto('customer_group_id = ?', $scope['customer_group_id'] ?? 0)];
            foreach (['product_id', 'currency', 'sku', 'country', 'selection'] as $column) {
                $matches[] = $db->quoteInto($db->quoteIdentifier($column) . ' = ?', $scope[$column]);
            }
            $matches[] = $db->quoteInto('CAST(sku AS BINARY) = ?', $scope['sku']);
            $matches[] = $db->quoteInto('from_utc < ?', max(array_column($rows, 'until_utc')));
            $matches[] = $db->quoteInto('until_utc > ?', reset($rows)['from_utc']);
            $ranges[] = '(' . implode(' AND ', $matches) . ')';
        }
        $query->where(implode(' OR ', $ranges), null, Select::TYPE_CONDITION)
            ->order('from_utc ASC')->forUpdate($lock);
        $grouped = [];
        $fields = array_flip(self::INTERVAL);
        foreach ($db->fetchAll($query) as $row) {
            $grouped[$this->scopeKey($row)][] = array_intersect_key($row, $fields);
        }
        return $grouped;
    }

    /**
     * Identify an exact ledger scope independently of column order and numeric database types.
     *
     * @param array $scope
     * @return string
     */
    public function scopeKey(array $scope): string
    {
        return implode("\0", [
            $scope['store_id'], $scope['website_id'], $scope['product_id'], $scope['currency'],
            $scope['country'], $scope['selection'], $scope['sku'], $scope['customer_group_id'] ?? 0,
        ]);
    }

    /**
     * Merge chronologically sorted streams, accepting only nonconflicting additions and exact replays.
     *
     * @param array[] $rows Incoming intervals, keyed by CSV record number for migration.
     * @param array[] $existing
     * @param array|null $scope Scope for migration conflict diagnostics.
     * @return array[]
     */
    public function additions(array $rows, array $existing, ?array $scope = null): array
    {
        $new = [];
        $position = 0;
        $previous = null;
        $previousRecord = 0;
        foreach ($rows as $record => $row) {
            if ($row === $previous) {
                continue;
            }
            while (isset($existing[$position]) && $existing[$position]['until_utc'] <= $row['from_utc']) {
                ++$position;
            }
            $current = $existing[$position] ?? null;
            $overlapsInput = $previous && $previous['until_utc'] > $row['from_utc'];
            if ($overlapsInput || ($current && $current !== $row && $current['from_utc'] < $row['until_utc'])) {
                if ($scope === null) {
                    throw new LocalizedException(__('Conflicting price evidence at %1 UTC.', $row['from_utc']));
                }
                $conflict = $overlapsInput
                    ? __('Overlaps CSV record %1.', $previousRecord)
                    : __('Conflicts with original ledger evidence starting at %1 UTC.', $current['from_utc']);
                throw new LocalizedException(__(
                    'CSV record %1. SKU "%2" at %3 UTC. %4',
                    $record,
                    $scope['sku'],
                    $row['from_utc'],
                    $conflict
                ));
            }
            if ($current !== $row) {
                $new[] = $row;
            }
            $previous = $row;
            $previousRecord = $record;
        }
        return $new;
    }

    /**
     * Append previously validated original intervals in bounded SQL statements.
     *
     * @param array[] $groups Changed scopes and new intervals.
     * @param string $time
     * @return void
     */
    public function append(array $groups, string $time): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $batch = [];
        foreach ($groups as ['scope' => $scope, 'rows' => $rows]) {
            foreach ($rows as $row) {
                $batch[] = ['customer_group_id' => $scope['customer_group_id'] ?? 0]
                    + $scope + $row + ['imported_at' => $time];
                if (count($batch) === 500) {
                    $db->insertMultiple($table, $batch);
                    $batch = [];
                }
            }
        }
        if ($batch) {
            $db->insertMultiple($table, $batch);
        }
    }

    /**
     * Merge ordered evidence streams, giving reviewed intervals precedence over automatic spans.
     *
     * @param array[] $manual Reviewed evidence intervals.
     * @param array[] $automatic Automatically captured evidence intervals.
     * @return array[]
     */
    public function overlay(array $manual, array $automatic): array
    {
        if (!$automatic) {
            return $manual;
        }
        $output = $manual;
        $index = 0;
        foreach ($automatic as $segment) {
            $cursor = $segment['from_utc'];
            $end = $segment['until_utc'];
            while (isset($manual[$index]) && $manual[$index]['until_utc'] <= $cursor) {
                ++$index;
            }
            for ($i = $index; isset($manual[$i]) && $manual[$i]['from_utc'] < $end; ++$i) {
                if ($manual[$i]['from_utc'] > $cursor) {
                    $output[] = ['from_utc' => $cursor, 'until_utc' => $manual[$i]['from_utc']] + $segment;
                }
                $cursor = max($cursor, $manual[$i]['until_utc']);
            }
            if ($cursor < $end) {
                $output[] = ['from_utc' => $cursor] + $segment;
            }
        }
        usort($output, fn(array $a, array $b) => $a['from_utc'] <=> $b['from_utc']);
        return $output;
    }

    /**
     * Build an evidence query scoped to one exact SKU and sales context.
     *
     * @param string $table
     * @param array $scope
     * @param array $columns
     * @return Select
     */
    public function select(string $table, array $scope, array $columns): Select
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from($this->resource->getTableName($table), $columns);
        if ($table === self::TABLE || $table === History::SAMPLES) {
            $scope += ['customer_group_id' => 0];
        }
        foreach ($scope as $key => $value) {
            $select->where($db->quoteIdentifier($key) . ' = ?', $value);
        }
        return $select->where('CAST(sku AS BINARY) = ?', $scope['sku']);
    }
}
