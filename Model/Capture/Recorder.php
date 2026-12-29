<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Throwable;
use UnexpectedValueException;

class Recorder
{
    private const RULE_DATE_UNVERIFIED = 'catalog_rule_date_unverified';
    private const CART_DATE_UNVERIFIED = 'cart_rule_date_unverified';

    /**
     * Initialize the native services used by this component.
     *
     * @param ResourceConnection $resource
     * @param ScopePolicy $policy
     * @param Offers $offers
     * @param Ledger $ledger
     * @param Checkpoint $checkpoint
     * @param CartOffers $cartOffers
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopePolicy $policy,
        private readonly Offers $offers,
        private readonly Ledger $ledger,
        private readonly Checkpoint $checkpoint,
        private readonly CartOffers $cartOffers
    ) {
    }

    /**
     * Reconcile full ranges under short write locks, or only the IDs inside an existing mutation guard.
     *
     * @param array $store
     * @param array|null $ids
     * @param string $source
     * @param callable|null $guard
     * @return array
     */
    public function capture(array $store, ?array $ids, string $source, ?callable $guard = null): array
    {
        $guard ??= static fn(callable $work) => $work();
        $store['country'] = $this->policy->market($store['store_id']);
        $groups = [];
        foreach ($ids ?? [] as $id) {
            $groups[$this->checkpoint->block((int)$id)][] = (int)$id;
        }
        ksort($groups);
        $cursor = 0;
        $counts = [
            'products_seen' => 0, 'products_eligible' => 0, 'ranges' => 0, 'unchanged_ranges' => 0,
            'first_range_at' => null,
        ];
        $query = null;
        while (true) {
            $result = $guard(function () use ($store, $ids, $source, $cursor, &$groups, &$query, $counts) {
                $storeId = $store['store_id'];
                $at = $this->ledger->now();
                $state = $this->policy->captureState($store, $at);
                $blocker = $state['blocker'];
                if ($this->policy->market($storeId) !== $store['country']) {
                    $blocker = 'market_changed';
                }
                if ($this->resource->getConnection()->getTransactionLevel() !== 0) {
                    $blocker = 'open_catalog_transaction';
                }
                if ($blocker) {
                    $this->interrupt($storeId, $blocker, $blocker === 'index_not_current' ? $ids : null);
                    return ['status' => 'blocked', 'reason' => $blocker, 'products_eligible' => 0];
                }
                $block = $ids === null ? $this->nextBlock($storeId, $cursor) : array_key_first($groups);
                if ($block === null) {
                    $at = $this->ledger->now();
                    $late = $ids === null && $counts['first_range_at'] !== null
                        && strtotime($at . ' UTC') - strtotime($counts['first_range_at'] . ' UTC')
                            > Continuity::FRESH_FOR;
                    $status = $late ? 'stale' : 'ready';
                    $reason = $late ? 'reconciliation_overdue' : $source;
                    $this->ledger->report(
                        $storeId,
                        $status,
                        $reason,
                        $at,
                        $ids === null ? $counts : null
                    );
                    return ['status' => $status, 'reason' => $reason] + $counts;
                }
                $targets = $groups[$block] ?? null;
                unset($groups[$block]);
                $query ??= $this->offers->query($store);
                return $this->range($store, $query, $block, $targets, $source, $at, $state);
            });
            if (isset($result['status'])) {
                return $result;
            }
            $cursor = $result['block'] + 1;
            $counts['first_range_at'] ??= $result['at'];
            $counts['products_seen'] += $result['seen'];
            $counts['products_eligible'] += $result['eligible'];
            ++$counts['ranges'];
            $counts['unchanged_ranges'] += (int)$result['unchanged'];
        }
    }

    /**
     * Include removed products still carrying open evidence. Skip sparse stretches of unused entity IDs.
     *
     * @param int $storeId
     * @param int $cursor
     * @return int|null
     */
    private function nextBlock(int $storeId, int $cursor): ?int
    {
        $db = $this->resource->getConnection();
        $lower = $cursor * Checkpoint::SIZE;
        $next = $db->fetchOne($db->select()->from($this->resource->getTableName('catalog_product_entity'), 'entity_id')
            ->where('entity_id >= ?', $lower)->order('entity_id ASC')->limit(1));
        if ($next !== false && $this->checkpoint->block((int)$next) === $cursor) {
            return $cursor;
        }
        $open = $db->fetchOne($db->select()->from($this->resource->getTableName(Ledger::INTERVALS), 'product_id')
            ->where('store_id = ?', $storeId)->where('is_open = 1')->where('product_id >= ?', $lower)
            ->order('product_id ASC')->limit(1));
        $values = array_filter([$next, $open], 'is_numeric');
        return $values ? $this->checkpoint->block((int)min($values)) : null;
    }

    /**
     * Commit the complete observed range and its timestamp together, never advancing a failed range.
     *
     * @param array $store
     * @param Select $query
     * @param int $block
     * @param array|null $ids
     * @param string $source
     * @param string $at
     * @param array $state
     * @return array
     */
    private function range(
        array $store,
        Select $query,
        int $block,
        ?array $ids,
        string $source,
        string $at,
        array $state
    ): array {
        $page = (clone $query)->where('e.entity_id < ?', ($block + 1) * Checkpoint::SIZE)
            ->limit(Checkpoint::SIZE + 1);
        if ($state['catalog_rules']) {
            $date = $this->offers->ruleDate($store, $at);
            if ($date === null) {
                $this->interrupt($store['store_id'], self::RULE_DATE_UNVERIFIED);
                return ['status' => 'blocked', 'reason' => self::RULE_DATE_UNVERIFIED, 'products_eligible' => 0];
            }
            $this->offers->addCatalogRules($page, $store['website_id'], $date);
        }

        $db = $this->resource->getConnection();
        $writing = false;
        try {
            $rows = $this->offers->page($page, $block * Checkpoint::SIZE - 1, $ids);
            $offers = [];
            $last = -1;
            foreach ($rows as $row) {
                if ((int)$row['product_id'] <= $last) {
                    throw new UnexpectedValueException('Ambiguous guest offer identity in price range.');
                }
                $last = (int)$row['product_id'];
                $offer = $this->offers->qualify($row, $store['store_id']);
                if ($offer !== null) {
                    $offers[$last] = $offer;
                }
            }
            if ($state['cart_rules']) {
                $offers = $this->cartOffers->apply($store, $offers, $state['cart_rules'], $state['cart_date']);
                if ($offers === null) {
                    $this->interrupt($store['store_id'], self::CART_DATE_UNVERIFIED);
                    return ['status' => 'blocked', 'reason' => self::CART_DATE_UNVERIFIED, 'products_eligible' => 0];
                }
            }

            // The outer mutation guard covers the quotes; only the evidence write needs a database transaction.
            $db->beginTransaction();
            $writing = true;
            $unchanged = $this->ledger->reconcile($store, $block, $offers, $at, $source, $ids);
            $db->commit();
        } catch (Throwable $error) {
            if ($writing) {
                $db->rollBack();
            }
            $this->interrupt($store['store_id'], 'capture_error', $ids);
            throw $error;
        }
        return [
            'block' => $block, 'seen' => count($rows), 'eligible' => count($offers),
            'unchanged' => $unchanged, 'at' => $at,
        ];
    }

    /**
     * Close the affected segments and publish the blocking condition.
     *
     * @param int $storeId
     * @param string $reason
     * @param array|null $ids
     */
    public function interrupt(int $storeId, string $reason, ?array $ids = null): void
    {
        $this->ledger->close($storeId, $ids);
        $this->ledger->report($storeId, 'blocked', $reason, $this->ledger->now());
    }

    /**
     * Combine current capture prerequisites with the last complete reconciliation.
     *
     * @param array $store
     */
    public function health(array $store): array
    {
        $state = $this->ledger->health($store['store_id']);
        $store['country'] = $this->policy->market($store['store_id']);
        $scope = $this->policy->captureState($store);
        $blocker = $scope['blocker'];
        $now = null;
        if ($blocker === null && $scope['catalog_rules']) {
            $now = $this->ledger->now();
            if ($this->offers->ruleDate($store, $now) === null) {
                $blocker = self::RULE_DATE_UNVERIFIED;
            }
        }
        if ($blocker !== null) {
            return [
                'status' => $blocker === 'capture_disabled' ? 'disabled' : 'blocked',
                'reason' => $blocker,
            ] + $state;
        }
        if (!$state) {
            return ['status' => 'pending', 'reason' => 'no_capture'];
        }
        $seen = $state['reconciled_at'] ?? null;
        if ($state['status'] === 'ready' && ($seen === null
            || strtotime(($now ?? $this->ledger->now()) . ' UTC') - strtotime($seen . ' UTC') > Continuity::FRESH_FOR)
        ) {
            return ['status' => 'stale', 'reason' => 'reconciliation_overdue'] + $state;
        }
        return $state;
    }
}
