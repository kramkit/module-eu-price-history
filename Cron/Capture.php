<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Cron;

use KramKit\EuPriceHistory\Model\GroupId;
use KramKit\EuPriceHistory\Model\Sampler;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Capture
{
    /**
     * @param StoreManagerInterface $stores
     * @param ScopeConfigInterface $config
     * @param Sampler $sampler
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly Sampler $sampler,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Isolate diagnostic failures by store and group. An empty setting collects nothing.
     *
     * @return void
     */
    public function observeGroups(): void
    {
        $failed = false;
        foreach ($this->stores->getStores() as $store) {
            if (!$store->getIsActive()) {
                continue;
            }
            $selected = (string)$this->config->getValue(
                'kramkit_eu_price_history/general/observe_groups',
                ScopeInterface::SCOPE_STORE,
                $store->getId()
            );
            foreach (array_unique(explode(',', $selected)) as $id) {
                if ($id === '') {
                    continue;
                }
                try {
                    $this->sampler->observeGroup($store->getCode(), (new GroupId($id))->value);
                } catch (\Throwable $error) {
                    $failed = true;
                    $this->logger->error('Group price observation failed for {store} and group {group}', [
                        'store' => $store->getCode(),
                        'group' => (int)$id,
                        'exception' => $error,
                    ]);
                }
            }
        }
        if ($failed) {
            throw new \RuntimeException('Some group observations failed. Review the application log.');
        }
    }

    /**
     * Record enabled store views, then report any failed captures.
     *
     * @return void
     */
    public function execute(): void
    {
        $failed = [];
        foreach ($this->stores->getStores() as $store) {
            if (!$store->getIsActive() || !$this->config->isSetFlag(
                'kramkit_eu_price_history/general/capture',
                ScopeInterface::SCOPE_STORE,
                $store->getId()
            )) {
                continue;
            }
            try {
                $this->sampler->reconcile($store->getCode());
            } catch (\Throwable $error) {
                $failed[] = $store->getCode();
                $this->logger->error('EU price capture failed for {store}', [
                    'store' => $store->getCode(),
                    'exception' => $error,
                ]);
            }
        }
        if ($failed) {
            throw new \RuntimeException('EU price capture failed for ' . implode(', ', $failed));
        }
    }
}
