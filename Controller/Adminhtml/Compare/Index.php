<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Controller\Adminhtml\Compare;

use KramKit\EuPriceHistory\Model\Review\Comparison;
use KramKit\EuPriceHistory\Model\Review\ComparePrefill;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_EuPriceHistory::check';

    /**
     * @param Action\Context $context
     * @param PageFactory $pages
     * @param Validator $keys
     * @param Comparison $comparison
     * @param ComparePrefill $prefill
     */
    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Validator $keys,
        private readonly Comparison $comparison,
        private readonly ComparePrefill $prefill
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $page = $this->pages->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Compare group prices'));
        $this->getResponse()->setNoCacheHeaders();
        $request = $this->getRequest();
        if (!$request->isPost()) {
            $prefill = $this->prefill->resolve($request->getParam('product_id'), $request->getParam('store'));
            $block = $page->getLayout()->getBlock('kramkit.price.comparison');
            $groupId = $request->getParam('group_id');
            if (is_string($groupId) && isset($block->customerGroups()[$groupId])) {
                $prefill['values']['groups'] = [$groupId];
            }
            $block->setData('values', $prefill['values']);
            $block->setData('children', $prefill['children']);
            $block->setData('children_truncated', $prefill['truncated']);
            if ($prefill['children']) {
                $block->setData('parent_id', (int)$request->getParam('product_id'));
            }
            return $page;
        }
        if (!$this->keys->validate($request)) {
            return $page;
        }
        $block = $page->getLayout()->getBlock('kramkit.price.comparison');
        try {
            $groups = $request->getPostValue('groups', []);
            if (!is_array($groups) || count($groups) > 6 || array_filter($groups, 'is_array')) {
                throw new LocalizedException(__('Select between one and six customer groups.'));
            }
            $values = ['groups' => array_values($groups)];
            foreach (['sku', 'scope_code', 'country', 'currency', 'quantities', 'start'] as $key) {
                $values[$key] = trim($this->field($key));
            }
            $block->setData('values', $values);
            $parentId = $request->getPostValue('parent_id');
            if ($parentId !== null) {
                $prefill = $this->prefill->resolve($parentId, null);
                $block->setData('children', $prefill['children']);
                $block->setData('children_truncated', $prefill['truncated']);
                $block->setData('parent_id', (int)$parentId);
                if (!in_array($values['sku'], array_column($prefill['children'], 'sku'), true)) {
                    throw new LocalizedException(__('The selected child is no longer available. Reopen the product.'));
                }
            }
            $block->setData('comparison', $this->comparison->run($values, $this->field('coupon')));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        }
        return $page;
    }

    /**
     * Reject nested input before it can reach Magento pricing or a subsequent form render.
     *
     * @param string $key
     * @return string
     */
    private function field(string $key): string
    {
        $value = $this->getRequest()->getPostValue($key, '');
        if (!is_string($value) || strlen($value) > 1024) {
            throw new LocalizedException(__('Check the price comparison fields.'));
        }
        return $value;
    }
}
