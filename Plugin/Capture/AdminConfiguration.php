<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use Magento\Config\Model\Config;

class AdminConfiguration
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
     * Interrupt automatic evidence before Admin applies price or scope configuration.
     *
     * @param Config $subject
     * @param callable $proceed
     */
    public function aroundSave(Config $subject, callable $proceed): mixed
    {
        if (in_array($subject->getSection(), [
            'kramkit_eu_price_history', 'currency', 'tax', 'catalog', 'cataloginventory', 'general',
        ], true)) {
            return $this->capture->change($proceed, null, 'scope_configuration', false);
        }
        return $proceed();
    }
}
