<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use KramKit\EuPriceHistory\Model\GroupId;
use KramKit\EuPriceHistory\Model\Sampler;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Model\CallbackPool;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class GroupIndex
{
    private const GROUPS = 'kramkit_eu_price_history/general/observe_groups';
    private const REINDEX = 'kramkit_eu_price_history/general/observe_reindex';

    /** @var array<string,string[]>|null Store and group selections while an outer publication is open. */
    private ?array $groups = null;

    /** @var int[]|null Successfully indexed IDs, or null for a full publication. */
    private ?array $indexed = [];

    /**
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $stores
     * @param ScopeConfigInterface $config
     * @param Sampler $sampler
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly Sampler $sampler,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Observe successful price actions after the outer indexer or view publishes its durable state.
     *
     * @param callable $run
     * @return mixed
     */
    public function publication(callable $run): mixed
    {
        if ($this->groups !== null) {
            return $run();
        }
        try {
            $this->groups = $this->configuredGroups();
        } catch (Throwable $error) {
            $this->logFailure($error);
            $this->groups = [];
        }
        try {
            $result = $run();
            $indexed = $this->indexed;
            $groups = $this->groups;
        } finally {
            $this->indexed = [];
            $this->groups = null;
        }
        if ($indexed !== []) {
            $this->afterPublication($groups, $indexed);
        }
        return $result;
    }

    /**
     * Collect the actual successful action batches, including direct action calls.
     *
     * @param callable $run
     * @param int[]|null $ids
     * @return mixed
     */
    public function action(callable $run, ?array $ids): mixed
    {
        return $this->publication(function () use ($run, $ids) {
            $result = $run();
            if (!$this->groups) {
                return $result;
            }
            if ($ids === null) {
                $this->indexed = null;
            } elseif ($this->indexed !== null) {
                foreach ($ids as $value) {
                    $id = (int)$value;
                    if ($id > 0) {
                        $this->indexed[$id] = $id;
                    }
                }
            }
            return $result;
        });
    }

    /**
     * Use Magento's connection callbacks to wait for the outermost successful commit.
     *
     * @param array<string,string[]> $groups
     * @param int[]|null $ids
     */
    private function afterPublication(array $groups, ?array $ids): void
    {
        try {
            $db = $this->resource->getConnection();
            $observe = fn() => $this->observe($groups, $ids);
            if ($db->getTransactionLevel() === 0) {
                $observe();
            } else {
                CallbackPool::attach(spl_object_hash($db), $observe);
            }
        } catch (Throwable $error) {
            $this->logFailure($error);
        }
    }

    /**
     * Read opted-in active store views and their hourly group selections.
     *
     * @return array<string, string[]>
     */
    private function configuredGroups(): array
    {
        $groups = [];
        foreach ($this->stores->getStores() as $store) {
            if (!$store->getIsActive()
                || !$this->config->isSetFlag(self::REINDEX, ScopeInterface::SCOPE_STORE, $store->getId())
            ) {
                continue;
            }
            $selected = (string)$this->config->getValue(self::GROUPS, ScopeInterface::SCOPE_STORE, $store->getId());
            if ($selected !== '') {
                $groups[$store->getCode()] = array_unique(explode(',', $selected));
            }
        }
        return $groups;
    }

    /**
     * Isolate failures by store and signed-in group, including inside a commit callback.
     *
     * @param array<string,string[]> $groups
     * @param int[]|null $ids
     */
    private function observe(array $groups, ?array $ids): void
    {
        foreach ($groups as $store => $selected) {
            foreach ($selected as $value) {
                if ($value === '' || $value === '0') {
                    continue;
                }
                try {
                    $this->sampler->observePublishedGroup((string)$store, (new GroupId($value))->value, $ids);
                } catch (Throwable $error) {
                    $this->logFailure($error, (string)$store, $value);
                }
            }
        }
    }

    /**
     * Preserve a successful native operation even when the diagnostic logger fails.
     *
     * @param Throwable $error
     * @param string $store
     * @param string $group
     */
    private function logFailure(Throwable $error, string $store = '', string $group = ''): void
    {
        try {
            $this->logger->error('Group price observation after index publication failed', [
                'store' => $store,
                'group' => $group,
                'exception' => $error,
            ]);
        } catch (Throwable) {
            // A logger failure must not change the native publication outcome.
            return;
        }
    }
}
