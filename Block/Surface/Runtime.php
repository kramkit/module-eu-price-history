<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Block\Surface;

use KramKit\EuPriceHistory\Model\Surface\PriceChart;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\View\Element\Template;
use Magento\Store\Model\StoreManagerInterface;

class Runtime extends Template
{
    /**
     * Provide the configuration needed by the storefront presentation script.
     *
     * @param Template\Context $context
     * @param StoreManagerInterface $stores
     * @param ResolverInterface $locale
     * @param PriceChart $chart
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly StoreManagerInterface $stores,
        private readonly ResolverInterface $locale,
        private readonly PriceChart $chart,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Return the store code, selected currency and locale for this cached page.
     *
     * @return array
     */
    public function scope(): array
    {
        $store = $this->stores->getStore();
        return [$store->getCode(), $store->getCurrentCurrencyCode(), str_replace('_', '-', $this->locale->getLocale())];
    }

    /**
     * Check the store view setting before outputting listing chart assets.
     *
     * @return bool
     */
    public function listingChartEnabled(): bool
    {
        return $this->chart->listingEnabled((int)$this->stores->getStore()->getId());
    }
}
