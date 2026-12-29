<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Controller\Adminhtml\Check;

use KramKit\EuPriceHistory\Model\Campaign\Records;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;

class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_EuPriceHistory::export';

    /**
     * @param Action\Context $context
     * @param Records $records
     * @param RawFactory $raw
     */
    public function __construct(
        Action\Context $context,
        private readonly Records $records,
        private readonly RawFactory $raw
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $id = (int)$this->getRequest()->getParam('id');
        $record = $this->records->load($id);
        return $this->raw->create()
            ->setHeader('Content-Type', 'application/json', true)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('Content-Disposition', 'attachment; filename="price-review-' . $id . '.json"', true)
            ->setContents(json_encode($record, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }
}
