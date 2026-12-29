<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;

class StoreScope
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
     * Fence store metadata changes outside the native write transaction.
     *
     * @param object $subject
     * @param callable $proceed
     * @param mixed $scope
     */
    public function aroundSave($subject, callable $proceed, $scope): mixed
    {
        return $this->capture->change(static fn() => $proceed($scope), null, 'store_scope_save', false);
    }

    /**
     * End open segments before removing a store or website.
     *
     * @param object $subject
     * @param callable $proceed
     * @param mixed $scope
     */
    public function aroundDelete($subject, callable $proceed, $scope): mixed
    {
        return $this->capture->change(static fn() => $proceed($scope), null, 'store_scope_delete', false);
    }
}
