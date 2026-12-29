<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Monitor;

use KramKit\EuPriceHistory\Model\Campaign\Records;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Zend_Db_Expr;

/** Load bounded pages of approved campaign candidates and one archive at a time. */
class Campaigns
{
    public const MAX_ARCHIVE_BYTES = 1048576;
    private const CANDIDATES_PER_CAMPAIGN = 4;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Visit a bounded number of active-status rows and select campaigns currently in their live window.
     *
     * @param int $storeId
     * @param string $now UTC database timestamp fixed for the page.
     * @param int $limit Maximum live campaigns to evaluate.
     * @param string|null $campaignId Exact campaign ID.
     * @param string|null $afterId Exclusive continuation cursor.
     * @return array{ids: string[], candidates: int, next: ?string}
     */
    public function page(int $storeId, string $now, int $limit, ?string $campaignId, ?string $afterId): array
    {
        $db = $this->resource->getConnection();
        $query = $this->active($storeId, ['campaign_id', 'starts_at', 'ends_at']);
        if ($campaignId !== null) {
            $query->where('c.campaign_id = CAST(? AS UNSIGNED)', $campaignId);
        } elseif ($afterId !== null) {
            $query->where('c.campaign_id > CAST(? AS UNSIGNED)', $afterId);
        }
        $budget = $campaignId === null ? $limit * self::CANDIDATES_PER_CAMPAIGN : 1;
        $rows = $db->fetchAll($query->order('c.campaign_id ASC')->limit($budget + 1));
        $ids = [];
        $candidates = 0;
        $cursor = null;
        foreach ($rows as $row) {
            if ($candidates === $budget || count($ids) === $limit) {
                return ['ids' => $ids, 'candidates' => $candidates, 'next' => $cursor];
            }
            $cursor = (string)$row['campaign_id'];
            ++$candidates;
            if ($row['starts_at'] <= $now && $row['ends_at'] > $now) {
                $ids[] = $cursor;
            }
        }
        return ['ids' => $ids, 'candidates' => $candidates, 'next' => null];
    }

    /**
     * Read one live archive within the size cap and its current catalog identity.
     *
     * @param int $storeId
     * @param string $id
     * @param string $now UTC database timestamp fixed for the page.
     * @return array|false
     */
    public function read(int $storeId, string $id, string $now): array|false
    {
        $db = $this->resource->getConnection();
        $cap = self::MAX_ARCHIVE_BYTES;
        $approval = 'c.approver_id > 0 AND c.approver_id <> c.author_id AND c.author_id > 0';
        $query = $this->active($storeId, [
            'store_id', 'website_id', 'product_id', 'sku', 'currency', 'country', 'selection', 'customer_group_id',
            'window_start', 'starts_at', 'ends_at', 'display_data', 'fingerprint', 'approved_at',
            'approval_valid' => new Zend_Db_Expr($approval),
            'snapshot' => new Zend_Db_Expr("CASE WHEN OCTET_LENGTH(c.snapshot) <= $cap THEN c.snapshot END"),
        ])->joinLeft(
            ['p' => $this->resource->getTableName('catalog_product_entity')],
            'p.entity_id = c.product_id',
            ['live_sku' => 'sku', 'live_type' => 'type_id', 'live_has_options' => 'has_options']
        )->joinLeft(
            ['w' => $this->resource->getTableName('catalog_product_website')],
            'w.product_id = c.product_id AND w.website_id = c.website_id',
            ['assigned_website' => 'website_id']
        )->where('c.campaign_id = CAST(? AS UNSIGNED)', $id)
            ->where('c.starts_at <= ?', $now)->where('c.ends_at > ?', $now);
        return $db->fetchRow($query);
    }

    /**
     * Restrict selection to active-status records for the exact store ID.
     *
     * @param int $storeId
     * @param array $columns
     * @return Select
     */
    private function active(int $storeId, array $columns): Select
    {
        return $this->resource->getConnection()->select()
            ->from(['c' => $this->resource->getTableName(Records::TABLE)], $columns)
            ->where('c.store_id = ?', $storeId)->where('c.status = ?', 'active');
    }
}
