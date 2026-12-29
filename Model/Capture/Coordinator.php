<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use KramKit\EuPriceHistory\Model\Catalog;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class Coordinator
{
    private const LOCK = 'kramkit_eu_price_automatic';
    private const MAX_TARGETS = 1000;

    /** @var bool Whether this process already holds the outer mutation guard. */
    private bool $mutating = false;

    /**
     * Initialize the native services used by this component.
     *
     * @param Catalog $catalog
     * @param ScopePolicy $policy
     * @param Recorder $recorder
     * @param StoreManagerInterface $stores
     * @param LockManagerInterface $locks
     * @param ResourceConnection $resource
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly ScopePolicy $policy,
        private readonly Recorder $recorder,
        private readonly StoreManagerInterface $stores,
        private readonly LockManagerInterface $locks,
        private readonly ResourceConnection $resource,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Discover whether any storefront opted in.
     */
    public function enabled(): bool
    {
        foreach ($this->stores->getStores() as $store) {
            if ($this->policy->enabled((int)$store->getId())) {
                return true;
            }
        }
        return false;
    }

    /**
     * Serialize automatic evidence runs and registered Magento mutations.
     *
     * @param callable $run
     */
    public function exclusive(callable $run): mixed
    {
        if (!$this->locks->lock(self::LOCK, 30)) {
            throw new LocalizedException(__('Another automatic price operation is still running. Try again shortly.'));
        }
        try {
            return $run();
        } finally {
            $this->locks->unlock(self::LOCK);
        }
    }

    /**
     * Fence source mutations before they run, including when Magento later throws or the worker exits.
     *
     * @param callable $run
     * @param int[]|null $ids
     * @param string $source
     * @param bool $resume
     */
    public function change(callable $run, ?array $ids, string $source, bool $resume = true): mixed
    {
        if ($this->mutating || $ids === []) {
            return $run();
        }
        $stores = [];
        foreach ($this->stores->getStores() as $store) {
            if ($this->policy->enabled((int)$store->getId())) {
                $stores[] = $store;
            }
        }
        if (!$stores) {
            return $run();
        }
        if ($ids !== null) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) {
                return $run();
            }
            if (count($ids) > self::MAX_TARGETS) {
                $ids = null;
            }
        }

        return $this->exclusive(function () use ($stores, $ids, $source, $run, $resume) {
            $this->mutating = true;
            try {
                foreach ($stores as $store) {
                    if ($ids !== null && $store->getIsActive()) {
                        $this->observe($store->getCode(), $ids, 'before_' . $source);
                    }
                    $this->recorder->interrupt((int)$store->getId(), $source, $ids);
                }
                $result = $run();
                if ($resume) {
                    foreach ($stores as $store) {
                        if ($store->getIsActive()) {
                            $this->observe($store->getCode(), $ids, $source);
                        }
                    }
                }
                return $result;
            } finally {
                $this->mutating = false;
            }
        });
    }

    /**
     * Resolve price-API SKU lists without loading each product model.
     *
     * @param string[] $skus
     * @return int[]|null
     */
    public function productIds(array $skus): ?array
    {
        if (count($skus) > self::MAX_TARGETS) {
            return null;
        }
        if (!$skus) {
            return [];
        }
        $db = $this->resource->getConnection();
        return $db->fetchCol(
            $db->select()->from($this->resource->getTableName('catalog_product_entity'), 'entity_id')
                ->where('sku IN (?)', $skus)
        );
    }

    /**
     * Record a best-effort checkpoint without hiding the outcome of the native mutation.
     *
     * @param string $code
     * @param array|null $ids
     * @param string $source
     */
    private function observe(string $code, ?array $ids, string $source): void
    {
        try {
            if ($ids === null) {
                $db = $this->resource->getConnection();
                $catalog = $this->resource->getTableName('catalog_product_entity');
                if ($db->fetchOne($db->select()->from($catalog, 'entity_id')->limit(1, Checkpoint::SIZE))) {
                    // The pre-change barrier has already closed coverage. Let cron resume in bounded ranges.
                    return;
                }
            }
            $this->recorder->capture($this->catalog->store($code), $ids, $source);
        } catch (Throwable $error) {
            $this->logger->error('Automatic EU price checkpoint failed for {store}', [
                'store' => $code,
                'exception' => $error,
            ]);
        }
    }
}
