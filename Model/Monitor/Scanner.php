<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Monitor;

use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\Capture\IndexStatus;
use KramKit\EuPriceHistory\Model\Surface\Scope;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use Throwable;

class Scanner
{
    private const INCOMPLETE_CODES = [
        'archive_size_limit',
        'campaign_changed_during_scan',
        'campaign_check_failed',
        QuoteVerifier::QUOTE_ERROR,
    ];

    /**
     * @param StoreRepositoryInterface $storeRepository
     * @param StoreManagerInterface $storeManager
     * @param Campaigns $campaigns
     * @param Archive $archive
     * @param Scope $scope
     * @param IndexStatus $indexes
     * @param QuoteVerifier $quotes
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private readonly StoreRepositoryInterface $storeRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly Campaigns $campaigns,
        private readonly Archive $archive,
        private readonly Scope $scope,
        private readonly IndexStatus $indexes,
        private readonly QuoteVerifier $quotes,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Inspect one bounded page in the selected Magento store context.
     *
     * @param string $storeCode
     * @param string $now UTC database timestamp fixed for the page.
     * @param int $limit
     * @param string|null $campaignId
     * @param string|null $afterId
     * @return array
     */
    public function scan(string $storeCode, string $now, int $limit, ?string $campaignId, ?string $afterId): array
    {
        try {
            $store = $this->storeRepository->get($storeCode);
        } catch (NoSuchEntityException) {
            return ['errors' => ['store_not_found']];
        }
        if (!$store instanceof Store || !$store->getId() || $store->getCode() !== $storeCode) {
            return ['errors' => ['store_not_found']];
        }

        $previous = $this->storeManager->getStore()->getId();
        $this->storeManager->setCurrentStore($store->getId());
        try {
            return ['store' => $storeCode] + $this->inspect($store, $now, $limit, $campaignId, $afterId);
        } finally {
            $this->storeManager->setCurrentStore($previous);
        }
    }

    /**
     * Collect and classify campaign findings without including stored evidence or checkout values.
     *
     * @param Store $store
     * @param string $now
     * @param int $limit
     * @param string|null $campaignId
     * @param string|null $afterId
     * @return array
     */
    private function inspect(Store $store, string $now, int $limit, ?string $campaignId, ?string $afterId): array
    {
        $storeId = (int)$store->getId();
        $page = $this->campaigns->page($storeId, $now, $limit, $campaignId, $afterId);
        $findings = [];
        $errors = $campaignId !== null && !$page['ids'] ? ['campaign_not_live'] : [];
        $incomplete = 0;
        $ready = null;
        if ($page['ids']) {
            try {
                $ready = $this->indexes->ready();
            } catch (Throwable) {
                $errors[] = 'index_check_failed';
            }
        }
        foreach ($page['ids'] as $id) {
            try {
                $record = $this->campaigns->read($storeId, $id, $now);
                $codes = $record ? $this->check($store, $record, $ready) : ['campaign_changed_during_scan'];
            } catch (Throwable) {
                $codes = ['campaign_check_failed'];
            }
            if ($codes) {
                $findings[] = ['campaign_id' => $id, 'codes' => $codes];
                if (array_intersect($codes, self::INCOMPLETE_CODES)) {
                    ++$incomplete;
                }
            }
        }
        if ($ready) {
            try {
                if (!$this->indexes->ready()) {
                    $errors[] = 'index_state_changed';
                }
            } catch (Throwable) {
                $errors[] = 'index_check_failed';
            }
        }
        return [
            'candidates_examined' => $page['candidates'],
            'scanned' => count($page['ids']),
            'affected' => count($findings),
            'incomplete_campaigns' => $incomplete,
            'complete' => $page['next'] === null && !$errors && !$incomplete,
            'next_after_id' => $page['next'],
            'errors' => $errors,
            'findings' => $findings,
        ];
    }

    /**
     * Evaluate a live campaign using the frozen scope and current native Magento state.
     *
     * @param Store $store
     * @param array $record
     * @param bool|null $ready
     * @return string[]
     */
    private function check(Store $store, array $record, ?bool $ready): array
    {
        $codes = $this->catalogHolds($store, $record);
        $catalogMatches = !$codes;
        if (!$record['approval_valid'] || !$record['approved_at']) {
            $codes[] = 'approval_invalid';
        }
        $marketMatches = $this->scope->market($store) === $record['country'];
        if (!$marketMatches) {
            $codes[] = 'market_changed';
        }
        $archive = $this->archive->inspect($record);
        if ($archive['code'] !== null) {
            $codes[] = $archive['code'];
        }
        $codes = array_merge($codes, $this->displayHolds($store, $archive['projection'], $marketMatches));
        $currencyReady = $this->scope->currencyVerified($store, $record['currency']);
        if (!$currencyReady) {
            $codes[] = QuoteVerifier::CURRENCY_UNAVAILABLE;
        }
        if ($ready === false) {
            $codes[] = 'index_hold';
        }
        if ($catalogMatches && $ready && $currencyReady && $archive['projection'] !== null && $store->isActive()
            && !in_array('display_scope_unsupported', $codes, true)
        ) {
            try {
                $quote = $this->quotes->verify($archive['projection'], $store->getCode());
            } catch (Throwable) {
                $quote = QuoteVerifier::QUOTE_ERROR;
            }
            if ($quote !== QuoteVerifier::MATCHED) {
                $codes[] = $quote;
            }
        }
        return $codes;
    }

    /**
     * Compare the archived product and website identity to live catalog rows.
     *
     * @param Store $store
     * @param array $record
     * @return string[]
     */
    private function catalogHolds(Store $store, array $record): array
    {
        $codes = [];
        if ((int)$record['website_id'] !== (int)$store->getWebsiteId()) {
            $codes[] = 'store_website_changed';
        }
        if ($record['live_sku'] === null) {
            $codes[] = 'product_missing';
        } elseif ($record['live_sku'] !== $record['sku']
            || $record['live_type'] !== ($record['selection'] === '' ? 'simple' : 'bundle')
            || ($record['selection'] === '' && (int)$record['live_has_options'] !== 0)
        ) {
            $codes[] = 'product_identity_changed';
        } elseif ($record['assigned_website'] === null && !$codes) {
            $codes[] = 'product_website_unassigned';
        }
        return $codes;
    }

    /**
     * Identify store-wide display holds relevant to the approved campaign's surfaces.
     *
     * @param Store $store
     * @param array|null $projection
     * @param bool $marketMatches
     * @return string[]
     */
    private function displayHolds(Store $store, ?array $projection, bool $marketMatches): array
    {
        if (!$store->isActive()) {
            return ['store_inactive'];
        }
        if (!$this->config->isSetFlag(Scope::DISPLAY_PATH, ScopeInterface::SCOPE_STORE, $store->getId())) {
            return ['display_disabled'];
        }
        if (!$this->scope->supports($store)) {
            return ['display_scope_unsupported'];
        }
        $codes = [];
        if (!empty($projection['customer_group_id'])
            && !$this->config->isSetFlag(Scope::GROUP_DISPLAY, ScopeInterface::SCOPE_STORE, $store->getId())
        ) {
            $codes[] = 'group_display_disabled';
        }
        $cartDisplay = (int)$this->config->getValue(
            TaxConfig::XML_PATH_DISPLAY_CART_PRICE,
            ScopeInterface::SCOPE_STORE,
            $store->getId()
        );
        if (!in_array($cartDisplay, [TaxConfig::DISPLAY_TYPE_INCLUDING_TAX, TaxConfig::DISPLAY_TYPE_BOTH], true)) {
            $codes[] = 'cart_gross_display_held';
        }
        if (($projection['code'] ?? null) === '') {
            if (!$this->scope->catalogGrossDisplay($store)) {
                $codes[] = 'catalog_gross_display_held';
            }
            if ($marketMatches && $this->scope->catalogCountry($store) !== $projection['country']) {
                $codes[] = 'catalog_market_held';
            }
        }
        return $codes;
    }
}
