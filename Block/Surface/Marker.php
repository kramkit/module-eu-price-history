<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Block\Surface;

use KramKit\EuPriceHistory\Model\Surface\Scope;
use Magento\Framework\Escaper;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/** Cacheable placeholders describe a placement and do not contain campaign data. */
class Marker
{
    /**
     * Configure the renderer for cacheable storefront price placements.
     *
     * @param Escaper $escaper
     * @param StoreManagerInterface $stores
     * @param Scope $scope
     */
    public function __construct(
        private readonly Escaper $escaper,
        private readonly StoreManagerInterface $stores,
        private readonly Scope $scope
    ) {
    }

    /**
     * Render an empty lookup placeholder for an enabled placement.
     *
     * @param int $id The product or cart item ID
     * @param string $placement The kind of price block
     * @param int $parent The public parent ID for a grouped item
     * @return string
     */
    public function html(int $id, string $placement, int $parent = 0): string
    {
        $store = $this->stores->getStore();
        if ($id <= 0 || !$store instanceof Store || !$this->scope->canMark($store)) {
            return '';
        }
        $status = in_array($placement, ['configurable', 'list-configurable', 'grouped', 'bundle', 'cart'], true)
            ? ' role="status" aria-atomic="true"'
            : '';
        return sprintf(
            '<span class="kramkit-price-history" data-kramkit-price-id="%d" data-kramkit-price-kind="%s"'
            . ' data-kramkit-price-parent="%d"%s></span>',
            $id,
            $this->escaper->escapeHtmlAttr($placement),
            $parent,
            $status
        );
    }
}
