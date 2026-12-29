<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Surface;

use Magento\Catalog\Model\Product;
use Magento\Framework\Pricing\Render;
use Magento\GroupedProduct\Block\Product\View\Type\Grouped;

class GroupedPrice
{
    /**
     * Identify the parent so each grouped child price can be verified in context.
     *
     * @param Grouped $subject
     * @param Product $product
     * @param string $priceType
     * @param string|null $zone
     * @param array $arguments
     * @return array
     */
    public function beforeGetProductPriceHtml(
        Grouped $subject,
        Product $product,
        string $priceType,
        ?string $zone = Render::ZONE_ITEM_LIST,
        array $arguments = []
    ): array {
        $arguments['kramkit_grouped_parent'] = (int)$subject->getProduct()->getId();
        return [$product, $priceType, $zone, $arguments];
    }
}
