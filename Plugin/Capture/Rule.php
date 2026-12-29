<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;

class Rule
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
     * Invalidate open scope coverage before altering a catalog or cart rule.
     *
     * @param object $subject
     * @param callable $proceed
     * @param \Magento\Framework\Model\AbstractModel $rule
     */
    public function aroundSave($subject, callable $proceed, $rule): mixed
    {
        return $this->capture->change(static fn() => $proceed($rule), null, 'price_rule_save', false);
    }

    /**
     * Invalidate open scope coverage before removing a catalog or cart rule.
     *
     * @param object $subject
     * @param callable $proceed
     * @param \Magento\Framework\Model\AbstractModel $rule
     */
    public function aroundDelete($subject, callable $proceed, $rule): mixed
    {
        return $this->capture->change(static fn() => $proceed($rule), null, 'price_rule_delete', false);
    }
}
