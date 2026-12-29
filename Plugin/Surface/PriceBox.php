<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Surface;

use KramKit\EuPriceHistory\Block\Surface\Marker;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Pricing\Render\FinalPriceBox;
use Magento\Framework\Pricing\Render;

class PriceBox
{
    /**
     * Provide price placeholders for catalog list renderers.
     *
     * @param Marker $marker
     */
    public function __construct(private readonly Marker $marker)
    {
    }

    /**
     * Attach the appropriate marker beside an eligible list or grouped-line price.
     *
     * @param FinalPriceBox $subject
     * @param string $html
     * @return string
     */
    public function afterToHtml(FinalPriceBox $subject, string $html): string
    {
        if ($html === '' || $subject->getZone() !== Render::ZONE_ITEM_LIST) {
            return $html;
        }
        $product = $subject->getSaleableItem();
        if (!$product instanceof Product) {
            return $html;
        }
        $id = (int)$product->getId();
        $parent = (int)$subject->getData('kramkit_grouped_parent');
        if ($product->getTypeId() === 'simple') {
            return $html . $this->marker->html($id, $parent ? 'grouped' : 'list', $parent);
        }
        if ($product->getTypeId() === 'configurable') {
            return $html . $this->marker->html($id, 'list-configurable');
        }
        return $html;
    }
}
