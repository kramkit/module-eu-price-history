<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use Magento\Config\Model\ResourceModel\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;

class Configuration
{
    private const SCOPE_PATHS = [
        'kramkit_eu_price_history/', 'currency/', 'tax/', 'catalog/price/', 'cataloginventory/', 'general/locale/',
    ];

    /**
     * Initialize the native services used by this component.
     *
     * @param Coordinator $capture
     */
    public function __construct(private readonly Coordinator $capture)
    {
    }

    /**
     * Fence relevant settings written through the native configuration resource.
     *
     * @param Config $subject
     * @param callable $proceed
     * @param string $path
     * @param mixed $value
     * @param mixed $scope
     * @param int|string $scopeId
     */
    public function aroundSaveConfig(
        Config $subject,
        callable $proceed,
        $path,
        $value,
        $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
        $scopeId = 0
    ): mixed {
        return $this->apply(static fn() => $proceed($path, $value, $scope, $scopeId), $path);
    }

    /**
     * Fence relevant settings restored to inherited values.
     *
     * @param Config $subject
     * @param callable $proceed
     * @param string $path
     * @param mixed $scope
     * @param int|string $scopeId
     */
    public function aroundDeleteConfig(
        Config $subject,
        callable $proceed,
        $path,
        $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
        $scopeId = 0
    ): mixed {
        return $this->apply(static fn() => $proceed($path, $scope, $scopeId), $path);
    }

    /**
     * Run ordinary configuration writes directly when they have no capture effect.
     *
     * @param callable $proceed
     * @param string $path
     */
    private function apply(callable $proceed, string $path): mixed
    {
        foreach (self::SCOPE_PATHS as $prefix) {
            if (str_starts_with($path, $prefix)) {
                // The writer invalidates Magento's configuration cache after saving the values.
                return $this->capture->change($proceed, null, 'scope_configuration', false);
            }
        }

        return $proceed();
    }
}
