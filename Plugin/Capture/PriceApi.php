<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;

class PriceApi
{
    /**
     * Initialize the native services used by this component.
     *
     * @param Coordinator $capture
     */
    public function __construct(private readonly Coordinator $capture)
    {
    }

    /**
     * Fence product prices written through the price-storage API.
     *
     * @param object $subject
     * @param callable $proceed
     * @param mixed $prices
     */
    public function aroundUpdate($subject, callable $proceed, $prices): mixed
    {
        return $this->apply($proceed, $prices, 'price_api_update');
    }

    /**
     * Fence replacement tier-price sets.
     *
     * @param object $subject
     * @param callable $proceed
     * @param array $prices
     */
    public function aroundReplace($subject, callable $proceed, array $prices): mixed
    {
        return $this->apply($proceed, $prices, 'price_api_replace');
    }

    /**
     * Fence deleted special and tier prices.
     *
     * @param object $subject
     * @param callable $proceed
     * @param mixed $prices
     */
    public function aroundDelete($subject, callable $proceed, $prices): mixed
    {
        return $this->apply($proceed, $prices, 'price_api_delete');
    }

    /**
     * Resolve affected SKUs and preserve the native write and validation response.
     *
     * @param callable $proceed
     * @param mixed $prices
     * @param string $source
     */
    private function apply(callable $proceed, mixed $prices, string $source): mixed
    {
        if (!is_array($prices) || !$this->capture->enabled()) {
            return $proceed($prices);
        }
        $skus = [];
        foreach ($prices as $price) {
            if (is_object($price) && is_callable([$price, 'getSku'])) {
                $sku = $price->getSku();
                if (is_string($sku) && $sku !== '') {
                    $skus[] = $sku;
                }
            }
        }

        return $this->capture->change(static fn() => $proceed($prices), $this->capture->productIds($skus), $source);
    }
}
