<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Block\Adminhtml;

use KramKit\EuPriceHistory\Model\Market;
use KramKit\EuPriceHistory\Model\Review\Guidance;
use KramKit\EuPriceHistory\Model\Review\Timeline;
use Magento\Backend\Block\Template;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Model\ResourceModel\Group\CollectionFactory as GroupCollectionFactory;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Check extends Template
{
    /** @var array<int, string>|null Magento group names by ID for the current Admin page. */
    private ?array $customerGroups = null;

    /**
     * @param Template\Context $context
     * @param StoreManagerInterface $stores
     * @param AuthorizationInterface $permissions
     * @param Market $market
     * @param Timeline $timeline
     * @param Guidance $guidance
     * @param GroupCollectionFactory $groups
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly StoreManagerInterface $stores,
        private readonly AuthorizationInterface $permissions,
        private readonly Market $market,
        private readonly Timeline $timeline,
        private readonly Guidance $guidance,
        private readonly GroupCollectionFactory $groups,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Check the current administrator's permission before rendering a campaign action.
     *
     * @param string $action
     * @return bool
     */
    public function allowed(string $action): bool
    {
        return $this->permissions->isAllowed('KramKit_EuPriceHistory::' . $action);
    }

    /**
     * Provide the available destination choices for the check form.
     *
     * @return array[]
     */
    public function markets(): array
    {
        return $this->market->toOptionArray();
    }

    /**
     * List active storefronts and their base currencies.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        $options = [];
        foreach ($this->stores->getStores() as $store) {
            if ($store->getIsActive()) {
                $options[$store->getCode()] = $store->getName() . ' (' . $store->getBaseCurrencyCode() . ')';
            }
        }
        return $options;
    }

    /**
     * List actual Magento groups in ID order, starting with the guest group.
     *
     * @return array<int, string>
     */
    public function customerGroups(): array
    {
        if ($this->customerGroups === null) {
            $groups = $this->groups->create()->toOptionHash();
            unset($groups[GroupInterface::CUST_GROUP_ALL]);
            ksort($groups, SORT_NUMERIC);
            $this->customerGroups = $groups;
        }
        return $this->customerGroups;
    }

    /**
     * Display the stored group ID even if the named group is no longer available.
     *
     * @param int $id
     * @return Phrase
     */
    public function groupLabel(int $id): Phrase
    {
        $name = $this->customerGroups()[$id] ?? null;
        return $name === null ? __('Unavailable group (ID %1)', $id) : __('%1 (ID %2)', $name, $id);
    }

    /**
     * Build the shared timeline for a live check or frozen proposal.
     *
     * @param array $decision
     * @param int $page
     * @return array
     */
    public function evidence(array $decision, int $page): array
    {
        return $this->timeline->build($decision, $page);
    }

    /**
     * Provide alternative price or claim inputs for a fresh check.
     *
     * @param array $report
     * @return array
     */
    public function guidance(array $report): array
    {
        return $this->guidance->alternatives($report);
    }

    /**
     * Explain the result using the original check values.
     *
     * @param array $report
     * @return \Magento\Framework\Phrase
     */
    public function summary(array $report): \Magento\Framework\Phrase
    {
        return match ($report['status']) {
            'policy_review' => __('Review the market policy. Reason: %1', $report['policy_reason']),
            'policy_exempt' => __('Reviewed exception. No percentage or prior price will be published.'),
            'incomplete' => __(
                'Missing price history from %1 to %2 UTC. Import the missing evidence before using a reference price.',
                $report['gap_from_utc'],
                $report['gap_until_utc']
            ),
            'no_reduction' => __('The offer is at or above the prior low. Review the promotion.'),
            'overstated' => __('The advertised discount exceeds the saving against the prior low.'),
            'understated' => __('The advertised discount is below the calculated saving. Review the percentage.'),
            'supported' => __('The supplied prices support this reduction.'),
        };
    }
}
