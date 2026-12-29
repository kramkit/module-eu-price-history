<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Rule\Condition\Combine;
use Magento\SalesRule\Model\Rule\Condition\Product\Combine as ProductCombine;
use Zend_Db_Expr;

/** Limit automatic evidence to the native, unconditional guest rule stack. */
class CartRules
{
    private const MAX_RULES = 64;

    /**
     * @param ResourceConnection $resource
     * @param CollectionFactory $rules
     * @param TimezoneInterface $timezone
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CollectionFactory $rules,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * Resolve the observation date in the store view Magento uses to calculate the cart rules.
     *
     * @param int $storeId
     * @param string|null $at Database time in UTC, or null for the current application time.
     * @return string
     */
    public function date(int $storeId, ?string $at = null): string
    {
        $utc = $at === null ? null : new DateTimeImmutable($at, new DateTimeZone('UTC'));
        return $this->timezone->scopeDate($storeId, $utc, true)->format('Y-m-d');
    }

    /**
     * Load the active no-coupon rule stack once for the observation. Return null when the stack is unverified.
     *
     * @param int $websiteId
     * @param string $date
     * @return int[]|null
     */
    public function eligible(int $websiteId, string $date): ?array
    {
        $rows = $this->resource->getConnection()->fetchAll($this->query($websiteId, $date)->limit(self::MAX_RULES + 1));
        if (count($rows) > self::MAX_RULES) {
            return null;
        }

        $ids = [];
        foreach ($rows as $row) {
            if (!$this->unconditional($row)) {
                return null;
            }
            $ids[] = (int)$row['rule_id'];
        }
        return $ids;
    }

    /**
     * Guard the catalog fast path with the same guest rules Magento would inspect in the live store.
     *
     * @param int $websiteId
     * @return Select
     */
    public function exists(int $websiteId): Select
    {
        return $this->query($websiteId)->reset(Select::COLUMNS)->columns(new Zend_Db_Expr('1'))->limit(1);
    }

    /**
     * Reuse Magento's active date, website, group and no-coupon filters without loading rule models.
     *
     * @param int $websiteId
     * @param string|null $date
     * @return Select
     */
    private function query(int $websiteId, ?string $date = null): Select
    {
        return $this->rules->create()
            ->setValidationFilter($websiteId, GroupInterface::NOT_LOGGED_IN_ID, '', $date)->getSelect();
    }

    /**
     * Check that a native monetary action can reduce the amount for one unit without other prerequisites.
     *
     * @param array $rule
     * @return bool
     */
    private function unconditional(array $rule): bool
    {
        return in_array($rule['simple_action'], [Rule::BY_PERCENT_ACTION, Rule::BY_FIXED_ACTION,
            Rule::CART_FIXED_ACTION], true)
            && (float)$rule['discount_amount'] > 0
            && in_array((int)$rule['discount_step'], [0, 1], true)
            && ((float)$rule['discount_qty'] === 0.0 || (float)$rule['discount_qty'] >= 1.0)
            && (int)$rule['apply_to_shipping'] === 0
            && (int)($rule['simple_free_shipping'] ?? 0) === 0
            && (int)$rule['uses_per_customer'] === 0
            && (int)$rule['uses_per_coupon'] === 0
            && $this->emptyTree($rule['conditions_serialized'], Combine::class)
            && $this->emptyTree($rule['actions_serialized'], ProductCombine::class);
    }

    /**
     * Accept an empty native combine tree or the native absence of a tree.
     *
     * @param string|null $value
     * @param string $type
     * @return bool
     */
    private function emptyTree(?string $value, string $type): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        $tree = json_decode($value, true, 32);
        return is_array($tree)
            && ($tree['type'] ?? null) === $type
            && ($tree['conditions'] ?? []) === []
            && !array_diff(array_keys($tree), ['type', 'attribute', 'operator', 'value', 'is_value_processed',
                'aggregator', 'conditions']);
    }
}
