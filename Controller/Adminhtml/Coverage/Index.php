<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Controller\Adminhtml\Coverage;

use KramKit\EuPriceHistory\Model\Review\Coverage;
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
     * @param Coverage $coverage
     */
    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Validator $keys,
        private readonly Coverage $coverage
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
        $page->getConfig()->getTitle()->prepend(__('Catalog price coverage'));
        $this->getResponse()->setNoCacheHeaders();
        $request = $this->getRequest();
        if (!$request->isPost() || !$this->keys->validate($request)) {
            return $page;
        }
        $block = $page->getLayout()->getBlock('kramkit.price.coverage');
        try {
            $store = $request->getPostValue('scope_code', '');
            $groups = $request->getPostValue('groups', []);
            $skus = $request->getPostValue('skus', '');
            $after = $request->getPostValue('after', '0');
            if (!is_string($store) || strlen($store) > 64 || !is_string($skus) || strlen($skus) > 27000
                || !is_array($groups) || count($groups) > Coverage::GROUPS || array_filter($groups, 'is_array')
                || !is_string($after)
            ) {
                throw new LocalizedException(__('Check the store view, groups and SKU list.'));
            }
            $attention = $request->getPostValue('attention') === '1';
            $block->setData('values', compact('store', 'groups', 'skus', 'attention'));
            $list = trim($skus) === '' ? [] : array_map('trim', preg_split('/\r\n|\r|\n/', trim($skus)));
            $report = $this->coverage->inspect($store, $groups, $list, $after);
            if ($attention) {
                $report['rows'] = array_filter($report['rows'], static fn(array $row) => $row['status'] !== 'current');
            }
            $block->setData('report', $report);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        }
        return $page;
    }
}
