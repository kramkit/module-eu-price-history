<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;

class Bulk
{
    private const OFFER_ATTRIBUTES = [
        'price', 'special_price', 'special_from_date', 'special_to_date', 'status', 'visibility',
        'tax_class_id', 'sku', 'type_id', 'has_options', 'required_options', 'quantity_and_stock_status',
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
     * Fence price and eligibility changes at the mass-attribute entry point.
     *
     * @param object $subject
     * @param callable $proceed
     * @param int[] $ids
     * @param array $data
     * @param int|string $storeId
     */
    public function aroundUpdateAttributes($subject, callable $proceed, $ids, $data, $storeId): mixed
    {
        if (!array_intersect(array_keys($data), self::OFFER_ATTRIBUTES)) {
            return $proceed($ids, $data, $storeId);
        }
        return $this->capture->change(
            static fn() => $proceed($ids, $data, $storeId),
            $ids,
            'mass_attribute_update'
        );
    }

    /**
     * Fence changes to the affected product-website assignments.
     *
     * @param object $subject
     * @param callable $proceed
     * @param int[] $ids
     * @param int[] $websiteIds
     * @param string $type
     */
    public function aroundUpdateWebsites($subject, callable $proceed, $ids, $websiteIds, $type): mixed
    {
        return $this->capture->change(
            static fn() => $proceed($ids, $websiteIds, $type),
            $ids,
            'website_assignment'
        );
    }
}
