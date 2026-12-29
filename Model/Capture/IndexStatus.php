<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager;

class IndexStatus
{
    public const PRICE = 'catalog_product_price';
    public const PRICE_RULES = ['catalogrule_rule', 'catalogrule_product'];

    /**
     * Initialize the native services used by this component.
     *
     * @param ResourceConnection $resource
     * @param Manager $modules
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Manager $modules
    ) {
    }

    /**
     * Check live index state and outstanding materialized-view versions.
     */
    public function ready(): bool
    {
        $ids = $this->required();
        $db = $this->resource->getConnection();
        $states = $db->fetchPairs(
            $db->select()->from($this->resource->getTableName('indexer_state'), ['indexer_id', 'status'])
                ->where('indexer_id IN (?)', $ids)
        );
        if (count($states) !== count($ids) || array_diff($states, ['valid'])) {
            return false;
        }
        $views = $db->fetchAll(
            $db->select()->from($this->resource->getTableName('mview_state'), ['view_id', 'status', 'version_id'])
                ->where('view_id IN (?)', $ids)->where('mode = ?', 'enabled')
        );
        foreach ($views as $state) {
            if ($state['status'] !== 'idle' || $this->pending($state['view_id'], (int)$state['version_id'], 1)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Return the pending product IDs for a price MView update or null for an unbounded batch.
     *
     * @return int[]|null
     */
    public function priceBatch(): ?array
    {
        $state = $this->viewState(self::PRICE);
        if (!$state || $state['mode'] !== 'enabled' || $state['status'] !== 'idle') {
            return [];
        }
        $rows = $this->pending(self::PRICE, (int)$state['version_id'], 1001);
        return count($rows) > 1000 ? null : array_map('intval', $rows);
    }

    /**
     * Check whether the scheduled rule view will process new work.
     *
     * @param string $id
     */
    public function ruleViewPending(string $id): bool
    {
        $state = $this->viewState($id);
        return $state && $state['mode'] === 'enabled' && $state['status'] === 'idle'
            && $this->pending($id, (int)$state['version_id'], 1);
    }

    /**
     * Read the durable materialized-view state directly from the database.
     *
     * @param string $id
     */
    private function viewState(string $id): array|false
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow(
            $db->select()->from($this->resource->getTableName('mview_state'), ['mode', 'status', 'version_id'])
                ->where('view_id = ?', $id)
        );
    }

    /**
     * Read a bounded pending changelog batch in publication order.
     *
     * @param string $id
     * @param int $version
     * @param int $limit
     */
    private function pending(string $id, int $version, int $limit): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName($id . '_cl');
        if (!$db->isTableExists($table)) {
            // An enabled view without its changelog is ambiguous and cannot establish coverage.
            return array_fill(0, $limit, 0);
        }

        return $db->fetchCol(
            $db->select()->from($table, 'entity_id')->where('version_id > ?', $version)
                ->order('version_id ASC')->limit($limit)
        );
    }

    /**
     * Restrict single-query reads to valid real-time indexes. Scheduled indexes need separate changelog checks.
     *
     * @return string
     */
    public function realtimeCondition(): string
    {
        $db = $this->resource->getConnection();
        $ids = $this->required();
        $valid = $db->select()->from($this->resource->getTableName('indexer_state'), 'COUNT(DISTINCT indexer_id)')
            ->where('indexer_id IN (?)', $ids)->where('status = ?', 'valid');
        $scheduled = $db->select()->from($this->resource->getTableName('mview_state'), 'view_id')
            ->where('view_id IN (?)', $ids)->where('mode = ?', 'enabled');
        return '(' . $valid . ') = ' . count($ids) . ' AND NOT EXISTS (' . $scheduled . ')';
    }

    /**
     * Resolve the indexes used to publish native public amounts and availability.
     *
     * @return string[]
     */
    private function required(): array
    {
        $ids = [self::PRICE, ...self::PRICE_RULES, 'cataloginventory_stock'];
        if ($this->modules->isEnabled('Magento_InventoryIndexer')) {
            $ids[] = 'inventory';
        }
        return $ids;
    }
}
