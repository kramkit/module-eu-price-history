<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Block\Adminhtml\Product\Edit\Button;

use Magento\Catalog\Block\Adminhtml\Product\Edit\Button\Generic;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\UiComponent\Context;

class History extends Generic
{
    /**
     * @param Context $context
     * @param Registry $registry
     * @param AuthorizationInterface $authorization
     */
    public function __construct(
        Context $context,
        Registry $registry,
        private readonly AuthorizationInterface $authorization
    ) {
        parent::__construct($context, $registry);
    }

    /**
     * @inheritDoc
     */
    public function getButtonData()
    {
        $product = $this->getProduct();
        if (!$product || !$product->getId() || !$this->authorization->isAllowed('KramKit_EuPriceHistory::check')) {
            return [];
        }
        $params = ['product_id' => (int)$product->getId()];
        $store = $this->context->getRequestParam('store');
        if (is_scalar($store) && ctype_digit((string)$store) && (int)$store > 0) {
            $params['store'] = (int)$store;
        }
        $url = $this->getUrl('kramkit_price_history/compare/index', $params);
        return [
            'label' => __('EU Price History'),
            'on_click' => 'location.href = ' . json_encode($url) . ';',
            'sort_order' => 35,
        ];
    }
}
