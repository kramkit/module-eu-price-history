<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use KramKit\EuPriceHistory\Model\Capture\GroupIndex;
use Magento\Catalog\Model\Indexer\Product\Price;

class PriceIndex
{
    /**
     * Initialize the native services used by this component.
     *
     * @param Coordinator $capture
     * @param GroupIndex $groups
     */
    public function __construct(
        private readonly Coordinator $capture,
        private readonly GroupIndex $groups
    ) {
    }

    /**
     * Fence direct materialized price-index execution.
     *
     * @param Price $subject
     * @param callable $proceed
     * @param int[] $ids
     */
    public function aroundExecute(Price $subject, callable $proceed, $ids): mixed
    {
        return $this->groups->action(
            fn() => $this->capture->change(static fn() => $proceed($ids), $ids, 'scheduled_price_publication'),
            $ids
        );
    }

    /**
     * Fence publication of one indexed product.
     *
     * @param Price $subject
     * @param callable $proceed
     * @param int|string $id
     */
    public function aroundExecuteRow(Price $subject, callable $proceed, $id): mixed
    {
        return $this->groups->action(
            fn() => $this->capture->change(static fn() => $proceed($id), [$id], 'price_publication'),
            [$id]
        );
    }

    /**
     * Fence publication of a targeted product list.
     *
     * @param Price $subject
     * @param callable $proceed
     * @param array $ids
     */
    public function aroundExecuteList(Price $subject, callable $proceed, array $ids): mixed
    {
        return $this->groups->action(
            fn() => $this->capture->change(static fn() => $proceed($ids), $ids, 'price_publication'),
            $ids
        );
    }

    /**
     * Fence publication of an entire price index.
     *
     * @param Price $subject
     * @param callable $proceed
     */
    public function aroundExecuteFull(Price $subject, callable $proceed): mixed
    {
        return $this->groups->action(fn() => $this->capture->change($proceed, null, 'full_price_publication'), null);
    }
}
