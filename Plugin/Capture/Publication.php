<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use KramKit\EuPriceHistory\Model\Capture\GroupIndex;
use KramKit\EuPriceHistory\Model\Capture\IndexStatus;
use Magento\CatalogRule\Model\Indexer\IndexBuilder;

class Publication
{
    /**
     * Initialize the native services used by this component.
     *
     * @param Coordinator $capture
     * @param IndexStatus $indexes
     * @param GroupIndex $groups
     */
    public function __construct(
        private readonly Coordinator $capture,
        private readonly IndexStatus $indexes,
        private readonly GroupIndex $groups
    ) {
    }

    /**
     * Wrap full publication outside the native working-state transition.
     *
     * @param object $subject
     * @param callable $proceed
     */
    public function aroundReindexAll($subject, callable $proceed): mixed
    {
        $id = $subject->getId();
        if ($id === IndexStatus::PRICE) {
            return $this->groups->publication(fn() => $this->capture->change($proceed, null, 'full_price_publication'));
        }
        if (in_array($id, IndexStatus::PRICE_RULES, true)) {
            return $this->capture->change($proceed, null, 'rule_index_publication');
        }

        return $proceed();
    }

    /**
     * Wait for the indexer to save state after targeted publication.
     *
     * @param object $subject
     * @param callable $proceed
     * @param int|string $id
     * @return mixed
     */
    public function aroundReindexRow($subject, callable $proceed, $id): mixed
    {
        return $subject->getId() === IndexStatus::PRICE
            ? $this->groups->publication(static fn() => $proceed($id))
            : $proceed($id);
    }

    /**
     * Wait for the indexer to save state after targeted batch publication.
     *
     * @param object $subject
     * @param callable $proceed
     * @param int[] $ids
     * @return mixed
     */
    public function aroundReindexList($subject, callable $proceed, $ids): mixed
    {
        return $subject->getId() === IndexStatus::PRICE
            ? $this->groups->publication(static fn() => $proceed($ids))
            : $proceed($ids);
    }

    /**
     * Fence publication of a single product's rule prices at the native writer.
     *
     * @param IndexBuilder $subject
     * @param callable $proceed
     * @param int|string $id
     */
    public function aroundReindexById(IndexBuilder $subject, callable $proceed, $id): mixed
    {
        return $this->capture->change(static fn() => $proceed($id), [$id], 'rule_index_publication');
    }

    /**
     * Fence partial catalog rule publication for a list of entries.
     *
     * @param IndexBuilder $subject
     * @param callable $proceed
     * @param int[] $ids
     */
    public function aroundReindexByIds(IndexBuilder $subject, callable $proceed, array $ids): mixed
    {
        return $this->capture->change(static fn() => $proceed($ids), $ids, 'rule_index_publication');
    }

    /**
     * Fence an entire rule publication if it runs directly through the native writer.
     *
     * @param IndexBuilder $subject
     * @param callable $proceed
     */
    public function aroundReindexFull(IndexBuilder $subject, callable $proceed): mixed
    {
        return $this->capture->change($proceed, null, 'rule_index_publication');
    }

    /**
     * Fence changes to the price or rule index operating mode.
     *
     * @param object $subject
     * @param callable $proceed
     * @param bool $scheduled
     */
    public function aroundSetScheduled($subject, callable $proceed, $scheduled): mixed
    {
        if (in_array($subject->getId(), [IndexStatus::PRICE, ...IndexStatus::PRICE_RULES], true)) {
            return $this->capture->change(
                static fn() => $proceed($scheduled),
                null,
                'index_mode_change',
                false
            );
        }
        return $proceed($scheduled);
    }

    /**
     * Wrap scheduled publication through final MView version advancement.
     *
     * @param object $subject
     * @param callable $proceed
     */
    public function aroundUpdate($subject, callable $proceed): mixed
    {
        $id = $subject->getId();
        if ($id === IndexStatus::PRICE) {
            return $this->groups->publication(function () use ($proceed) {
                if ($this->capture->enabled()) {
                    return $this->capture->change(
                        $proceed,
                        $this->indexes->priceBatch(),
                        'scheduled_price_publication'
                    );
                }
                return $proceed();
            });
        }
        if (in_array($id, IndexStatus::PRICE_RULES, true) && $this->capture->enabled()
            && $this->indexes->ruleViewPending($id)
        ) {
            return $this->capture->change($proceed, null, 'scheduled_rule_publication');
        }

        return $proceed();
    }
}
