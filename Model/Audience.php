<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use Magento\Framework\App\ResourceConnection;

class Audience
{
    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Validate a group and, when provided, the live customer's membership on this website.
     *
     * @param int $website
     * @param int $group
     * @param int|null $customer
     * @return bool
     */
    public function allowed(int $website, int $group, ?int $customer = null): bool
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(['g' => $this->resource->getTableName('customer_group')], 'customer_group_id')
            ->joinLeft(
                ['excluded' => $this->resource->getTableName('customer_group_excluded_website')],
                'excluded.customer_group_id = g.customer_group_id AND excluded.website_id = ' . $website,
                []
            )->where('excluded.entity_id IS NULL')->where('g.customer_group_id = ?', $group);
        if ($customer !== null) {
            $select->joinInner(
                ['member' => $this->resource->getTableName('customer_entity')],
                'member.group_id = g.customer_group_id',
                []
            )->where('member.entity_id = ?', $customer);
        }
        return $db->fetchOne($select) !== false;
    }
}
