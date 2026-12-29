<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Surface;

use KramKit\EuPriceHistory\Block\Surface\Marker;
use Magento\Catalog\Model\Product;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\AbstractBlock;

class ProductPrice
{
    /**
     * Provide storefront markers for the current product price blocks.
     *
     * @param Marker $marker
     * @param Registry $registry
     */
    public function __construct(private readonly Marker $marker, private readonly Registry $registry)
    {
    }

    /**
     * Place a marker beside the price for the current product or bundle configuration.
     *
     * @param AbstractBlock $subject
     * @param string $html
     * @return string
     */
    public function afterToHtml(AbstractBlock $subject, string $html): string
    {
        $name = $subject->getNameInLayout();
        if ($html === '' || !in_array($name, [
            'product.price.final', 'product.info.price', 'product.price.render.bundle.customization',
            'product.info.bundle.price',
        ], true)) {
            return $html;
        }
        $product = $this->registry->registry('current_product');
        if (!$product instanceof Product) {
            return $html;
        }
        $kind = $product->getTypeId();
        $normalPrice = in_array($name, ['product.price.final', 'product.info.price'], true);
        if (($normalPrice && in_array($kind, ['simple', 'configurable'], true))
            || (!$normalPrice && $kind === 'bundle')
        ) {
            return $html . $this->marker->html((int)$product->getId(), $kind);
        }
        return $html;
    }
}
