<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Controller\Adminhtml\Check;

use KramKit\EuPriceHistory\Model\GroupId;
use KramKit\EuPriceHistory\Model\Campaign\Records;
use KramKit\EuPriceHistory\Model\Campaign\Workflow;
use KramKit\EuPriceHistory\Model\History;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth;
use Magento\Customer\Api\Data\GroupInterface;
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
     * @param History $history
     * @param Records $records
     * @param Workflow $workflow
     * @param Auth $admin
     * @param Validator $formKeys
     */
    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly History $history,
        private readonly Records $records,
        private readonly Workflow $workflow,
        private readonly Auth $admin,
        private readonly Validator $formKeys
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
        $page->getConfig()->getTitle()->prepend(__('EU Price History'));
        $request = $this->getRequest();
        $block = $page->getLayout()->getBlock('kramkit.price.history');
        try {
            if ($request->isPost()) {
                $operation = $this->field('operation') ?: 'check';
                if ($operation !== 'check') {
                    $this->change($operation);
                    return $this->resultRedirectFactory->create()->setPath('*/*/index');
                }
                $values = [];
                foreach (['scope_code', 'sku', 'start', 'end', 'offer', 'claim', 'country',
                    'currency', 'selection', 'code', 'policy_json'] as $key) {
                    $values[$key] = $this->field($key);
                }
                $group = $request->getPostValue('customer_group_id', GroupInterface::NOT_LOGGED_IN_ID);
                $values['customer_group_id'] = is_string($group) || is_int($group) ? (string)$group : '';
                $block->setData('values', $values);
                $plan = $this->plan();
                $report = $this->history->check(
                    $plan['store'],
                    $plan['sku'],
                    $plan['start'],
                    $plan['offer'],
                    $plan['claim'],
                    $plan['policy'],
                    $plan
                );
                $block->setData('report', $report);
                $block->setData('evidence_page', (int)$this->field('evidence_page'));
            }
            if ($id = (int)$request->getParam('review_id')) {
                $block->setData('review', $this->records->load($id));
                $block->setData('review_page', (int)$request->getParam('review_page'));
                $block->setData('show_review_snapshot', $request->getParam('review_snapshot') === '1');
            }
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        }
        $block->setData('health', $this->records->health());
        $block->setData('campaigns', $this->records->recent((int)$request->getParam('before')));
        return $page;
    }

    /**
     * Authorize and dispatch an Admin campaign or evidence update.
     *
     * @param string $operation
     * @return void
     */
    private function change(string $operation): void
    {
        $permission = match ($operation) {
            'submit' => 'submit',
            'approve', 'withdraw' => 'approve',
            'correct' => 'correct',
            default => throw new LocalizedException(__('Unknown campaign operation.')),
        };
        $actor = (int)$this->admin->getUser()?->getId();
        if (!$actor || !$this->formKeys->validate($this->getRequest())
            || !$this->_authorization->isAllowed('KramKit_EuPriceHistory::' . $permission)
        ) {
            throw new LocalizedException(__('This action requires a valid session and the corresponding permission.'));
        }
        $id = (int)$this->field('record_id');
        switch ($operation) {
            case 'submit':
                $id = $this->workflow->submit($this->plan(), $actor);
                $this->messageManager->addSuccessMessage(__('Campaign %1 is ready for independent review.', $id));
                return;
            case 'correct':
                $this->records->correct(
                    $id,
                    (int)$this->field('revision'),
                    $this->field('new_price'),
                    $this->field('source'),
                    $actor
                );
                $this->messageManager->addSuccessMessage(__('Correction recorded. Recheck affected campaigns.'));
                return;
            case 'approve':
                $this->workflow->approve($id, $actor);
                $this->messageManager->addSuccessMessage(__('Campaign %1 approved.', $id));
                return;
            case 'withdraw':
                $this->records->close($id, $actor, 'merchant_withdrawal');
                $this->messageManager->addSuccessMessage(__('Campaign %1 withdrawn.', $id));
        }
    }

    /**
     * Build the campaign request and market policy from the submitted form.
     *
     * @return array
     */
    private function plan(): array
    {
        $country = $this->field('country');
        $policy = $country ? ['market' => $country, 'version' => '1'] : [];
        if ($this->field('policy_json') !== '') {
            $extra = json_decode($this->field('policy_json'), true, 16);
            if (!$country || !is_array($extra) || isset($extra['market']) || isset($extra['version'])) {
                throw new LocalizedException(__('Select a market and supply valid policy details without overrides.'));
            }
            $policy += $extra;
        }
        return [
            'store' => $this->field('scope_code'),
            'sku' => $this->field('sku'),
            'start' => $this->field('start'),
            'end' => $this->field('end'),
            'offer' => $this->field('offer'),
            'claim' => $this->field('claim') === '' ? null : $this->field('claim'),
            'country' => $country,
            'customer_group_id' => (new GroupId(
                $this->getRequest()->getPostValue('customer_group_id', GroupInterface::NOT_LOGGED_IN_ID)
            ))->value,
            'currency' => $this->field('currency'),
            'selection' => $this->field('selection'),
            'code' => $this->field('code'),
            'policy' => $policy,
        ];
    }

    /**
     * Read and trim a scalar form value.
     *
     * @param string $name
     * @return string
     */
    private function field(string $name): string
    {
        $value = $this->getRequest()->getPostValue($name);
        return is_string($value) ? trim($value) : '';
    }
}
