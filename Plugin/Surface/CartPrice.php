<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Surface;

use KramKit\EuPriceHistory\Block\Surface\Marker;
use Magento\Checkout\Block\Cart\Item\Renderer;
use Magento\Framework\App\Request\Http;
use Magento\Quote\Model\Quote\Item\AbstractItem;

class CartPrice
{
    /**
     * Provide line markers in the shopping cart page.
     *
     * @param Marker $marker
     * @param Http $request
     */
    public function __construct(private readonly Marker $marker, private readonly Http $request)
    {
    }

    /**
     * Place the offer placeholder after a visible cart line unit price.
     *
     * @param Renderer $subject
     * @param string $html
     * @param AbstractItem $item
     * @return string
     */
    public function afterGetUnitPriceHtml(Renderer $subject, string $html, AbstractItem $item): string
    {
        if ($html === '' || $this->request->getFullActionName() !== 'checkout_cart_index' || $item->getParentItem()) {
            return $html;
        }
        return $html . $this->marker->html((int)$item->getId(), 'cart');
    }
}
