<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;

class Product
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
     * Fence existing products saved through Magento Admin and product APIs.
     *
     * @param ProductResource $subject
     * @param callable $proceed
     * @param \Magento\Catalog\Model\Product $product
     */
    public function aroundSave(ProductResource $subject, callable $proceed, $product): mixed
    {
        $id = (int)$product->getId();
        if (!$id) {
            // A new identity has no previous segment. Publication can establish its first checkpoint.
            return $proceed($product);
        }

        return $this->capture->change(static fn() => $proceed($product), [$id], 'product_save');
    }

    /**
     * End the product segment before native removal.
     *
     * @param ProductResource $subject
     * @param callable $proceed
     * @param \Magento\Catalog\Model\Product $product
     */
    public function aroundDelete(ProductResource $subject, callable $proceed, $product): mixed
    {
        return $this->capture->change(
            static fn() => $proceed($product),
            [(int)$product->getId()],
            'product_delete'
        );
    }
}
