<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;

class ScopePolicy
{
    public const ENABLED = 'kramkit_eu_price_history/general/capture';
    public const GROSS_ATTESTED = 'kramkit_eu_price_history/general/gross_attested';
    public const MARKET = 'kramkit_eu_price_history/general/market';
    public const MARKETS = ['DE', 'PL', 'FR'];

    /**
     * Initialize the native services used by this component.
     *
     * @param ScopeConfigInterface $config
     * @param ResourceConnection $resource
     * @param Manager $modules
     * @param IndexStatus $indexes
     * @param CartRules $cartRules
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly ResourceConnection $resource,
        private readonly Manager $modules,
        private readonly IndexStatus $indexes,
        private readonly CartRules $cartRules
    ) {
    }

    /**
     * Check the store-scoped automatic capture opt-in.
     *
     * @param int $storeId
     */
    public function enabled(int $storeId): bool
    {
        return $this->flag(self::ENABLED, $storeId);
    }

    /**
     * Read the configured destination for this store view.
     *
     * @param int $storeId
     */
    public function market(int $storeId): string
    {
        return (string)$this->config->getValue(self::MARKET, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Identify a prerequisite that currently prevents trustworthy scope-wide capture.
     *
     * @param array $store
     */
    public function configurationBlocker(array $store): ?string
    {
        $id = $store['store_id'];
        if (!$this->enabled($id)) {
            return 'capture_disabled';
        }
        if (!in_array($store['country'], self::MARKETS, true)) {
            return 'market_required';
        }
        if ($this->config->getValue('tax/defaults/country', ScopeInterface::SCOPE_STORE, $id) !== $store['country']
            || !$this->flag(self::GROSS_ATTESTED, $id)
            || !$this->flag('tax/calculation/price_includes_tax', $id)
            || !$this->flag('tax/calculation/cross_border_trade_enabled', $id)
            || $this->flag('tax/weee/enable', $id)
            || $this->config->getValue('currency/options/default', ScopeInterface::SCOPE_STORE, $id)
                !== $store['currency']
        ) {
            return 'gross_scope_unverified';
        }
        if ($this->modules->isEnabled('Magento_CatalogStaging') || $this->modules->isEnabled('Magento_SharedCatalog')) {
            return 'unsupported_catalog_context';
        }
        return null;
    }

    /**
     * Check current publication and rule state in addition to merchant configuration.
     *
     * @param array $store
     * @return string|null
     */
    public function blocker(array $store): ?string
    {
        return $this->captureState($store)['blocker'];
    }

    /**
     * Read capture eligibility and the effective guest rule modes for this observation.
     *
     * @param array $store
     * @param string|null $at Observation time in database UTC, or null for a live health check.
     * @return array{blocker: ?string, catalog_rules: bool, cart_rules: int[], cart_date: ?string}
     */
    public function captureState(array $store, ?string $at = null): array
    {
        $empty = ['catalog_rules' => false, 'cart_rules' => [], 'cart_date' => null];
        if ($reason = $this->configurationBlocker($store)) {
            return ['blocker' => $reason] + $empty;
        }
        $db = $this->resource->getConnection();
        $website = $store['website_id'];
        $state = $db->fetchRow('SELECT (' . $this->indexes->realtimeCondition() . ') AS realtime_index_ready, '
            . 'EXISTS (' . $this->guestCatalogRules($website) . ') AS catalog_rules');
        if (!(bool)$state['realtime_index_ready'] && !$this->indexes->ready()) {
            return ['blocker' => 'index_not_current'] + $empty;
        }
        $date = $this->cartRules->date($store['store_id'], $at);
        $rules = $this->cartRules->eligible($website, $date);

        return [
            'blocker' => $rules === null ? 'active_price_rule' : null,
            'catalog_rules' => (bool)$state['catalog_rules'],
            'cart_rules' => $rules ?? [],
            'cart_date' => $date,
        ];
    }

    /**
     * Read a boolean at the same store view as the native offer query.
     *
     * @param string $path
     * @param int $storeId
     */
    private function flag(string $path, int $storeId): bool
    {
        return $this->config->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Detect configured catalog price rules that could alter the guest unit amount on this website.
     *
     * @param int $websiteId
     * @return Select
     */
    private function guestCatalogRules(int $websiteId): Select
    {
        $db = $this->resource->getConnection();
        return $db->select()->from(['rules' => $this->resource->getTableName('catalogrule')], ['rule_id'])
            ->joinInner(
                ['websites' => $this->resource->getTableName('catalogrule_website')],
                'websites.rule_id = rules.rule_id',
                []
            )->joinInner(
                ['guest_group' => $this->resource->getTableName('catalogrule_customer_group')],
                'guest_group.rule_id = rules.rule_id AND guest_group.customer_group_id = '
                    . GroupInterface::NOT_LOGGED_IN_ID,
                []
            )
            ->where('websites.website_id = ?', $websiteId)
            ->where('rules.is_active = 1')
            ->limit(1);
    }

    /**
     * Keep live batched catalog reads on the fast path for rule-free websites.
     *
     * @param int $websiteId
     * @return string
     */
    public function nativeCondition(int $websiteId): string
    {
        return $this->indexes->realtimeCondition()
            . ' AND NOT EXISTS (' . $this->guestCatalogRules($websiteId) . ')'
            . ' AND NOT EXISTS (' . $this->cartRules->exists($websiteId) . ')';
    }
}
