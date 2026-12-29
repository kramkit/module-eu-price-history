<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Observer\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class ScopeChange implements ObserverInterface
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
     * Invalidate open coverage after a relevant native store lifecycle event.
     *
     * @param Observer $observer
     */
    public function execute(Observer $observer): void
    {
        $this->capture->change(static fn() => null, null, 'store_scope_change', false);
    }
}
