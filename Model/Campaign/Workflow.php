<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Campaign;

use KramKit\EuPriceHistory\Model\Catalog;
use KramKit\EuPriceHistory\Model\History;
use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use KramKit\EuPriceHistory\Model\Surface\PriceChart;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class Workflow
{
    /**
     * @param ResourceConnection $resource
     * @param Catalog $catalog
     * @param History $history
     * @param Input $input
     * @param Records $records
     * @param QuoteVerifier $quotes
     * @param Proof $proof
     * @param Rules $rules
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly History $history,
        private readonly Input $input,
        private readonly Records $records,
        private readonly QuoteVerifier $quotes,
        private readonly Proof $proof,
        private readonly Rules $rules,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Record a supported price decision for independent approval.
     *
     * @param array $request Campaign details submitted by the merchant.
     * @param int $author Administrator who submitted the proposal.
     * @return int
     */
    public function submit(array $request, int $author): int
    {
        if ($author < 1 || !$request['policy'] || empty($request['country'])) {
            throw new LocalizedException(__('Choose a market and sign in before submitting a campaign.'));
        }
        $ends = $this->input->time($request['end']);
        $window = $this->rules->window($request['start'], $request['policy']);
        if ($ends <= max(gmdate('Y-m-d H:i:s'), $window['until_utc'])
            || (isset($request['policy']['sequence_ends_at'])
                && $ends > $this->input->time($request['policy']['sequence_ends_at']))
        ) {
            throw new LocalizedException(__('Choose a future end within the approved promotion period.'));
        }
        if ($request['code'] !== '' && !preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $request['code'])) {
            throw new LocalizedException(__('Enter one public promotion code.'));
        }
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $scope = $this->catalog->scope($request['store'], $request['sku'], true, $request);
            if (isset($scope['customer_group_id'])) {
                $request['customer_group_id'] = $scope['customer_group_id'];
            } else {
                unset($request['customer_group_id']);
            }
            $decision = $this->check($request);
            if ($decision['status'] !== 'supported' || !$this->sameMarket($scope)) {
                throw new LocalizedException(__('Review the market, price and evidence before submission.'));
            }
            // The submission scope owns this flag. Never trust a caller-supplied chart or opt-in.
            unset($request['shopper_chart']);
            if ($request['code'] === '' && $this->config->isSetFlag(
                PriceChart::CONFIG_PATH,
                ScopeInterface::SCOPE_STORE,
                $scope['store_id']
            )) {
                $request['shopper_chart'] = true;
            }
            $snapshot = $this->snapshot($request, $decision);
            $fingerprint = hash('sha256', $snapshot);
            $projection = $this->proof->projection(
                $decision,
                $ends,
                $request['code'],
                $window['until_utc'],
                $request['shopper_chart'] ?? false
            );
            $table = $this->resource->getTableName(Records::TABLE);
            $existing = $db->fetchOne($db->select()->from($table, 'campaign_id')
                ->where('store_id = ?', $scope['store_id'])->where('product_id = ?', $scope['product_id'])
                ->where('fingerprint = ?', $fingerprint)->where('status IN (?)', ['pending', 'active']));
            if (!$existing) {
                $db->insert($table, $scope + [
                    'status' => 'pending',
                    'window_start' => $window['from_utc'],
                    'starts_at' => $window['until_utc'],
                    'ends_at' => $ends,
                    'author_id' => $author,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                    'snapshot' => $snapshot,
                    'fingerprint' => $fingerprint,
                    'display_data' => json_encode($projection, JSON_THROW_ON_ERROR),
                ]);
                $existing = $db->lastInsertId($table);
            }
            $db->commit();
            return (int)$existing;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * Recheck a pending campaign and require a reviewer distinct from its author.
     *
     * @param int $id
     * @param int $reviewer
     * @return void
     */
    public function approve(int $id, int $reviewer): void
    {
        $initial = $this->records->load($id);
        $request = json_decode($initial['snapshot'], true, 32, JSON_THROW_ON_ERROR)['request'];
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $scope = $this->catalog->scope($request['store'], $request['sku'], true, $request);
            $record = $this->records->load($id, true);
            if ($record['status'] !== 'pending' || $reviewer < 1 || $reviewer === (int)$record['author_id']) {
                throw new LocalizedException(__('A different administrator must approve a pending campaign.'));
            }
            $decision = $this->check($request);
            if ($record['ends_at'] <= gmdate('Y-m-d H:i:s') || !$this->sameMarket($scope)
                || $this->snapshot($request, $decision) !== $record['snapshot']
                || !$this->matchesProjection($record, $request, $decision)
            ) {
                $this->records->close($id, $reviewer, 'recheck_failed', 'invalidated');
                $db->commit();
                $expired = true;
            } else {
                $this->activate($record, $request, $reviewer);
                $db->commit();
                $expired = false;
            }
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        if ($expired) {
            throw new LocalizedException(__('This proposal has changed or expired. Submit a fresh price check.'));
        }
    }

    /**
     * Approve exactly the public amounts and optional series reproduced from the proposal.
     *
     * @param array $record
     * @param array $request
     * @param array $decision
     * @return bool
     */
    private function matchesProjection(array $record, array $request, array $decision): bool
    {
        $expected = $this->proof->projection(
            $decision,
            $record['ends_at'],
            $request['code'],
            $record['starts_at'],
            ($request['shopper_chart'] ?? false) === true
        );
        $actual = json_decode($record['display_data'], true, 16);
        return (int)$record['customer_group_id'] === ($decision['customer_group_id'] ?? 0)
            && $expected === $actual
            && hash_equals($record['fingerprint'], hash('sha256', $record['snapshot']));
    }

    /**
     * Activate the decision after checking scope conflicts and the quote for the selected group.
     *
     * @param array $record
     * @param array $request
     * @param int $reviewer
     * @return void
     */
    private function activate(array $record, array $request, int $reviewer): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Records::TABLE);
        $overlap = $db->select()->from($table, 'campaign_id')->where('status = ?', 'active')
            ->where('starts_at < ?', $record['ends_at'])->where('ends_at > ?', $record['starts_at']);
        foreach (['store_id', 'product_id', 'currency', 'country', 'selection', 'customer_group_id'] as $key) {
            $overlap->where($db->quoteIdentifier($key) . ' = ?', $record[$key]);
        }
        if ($db->fetchOne($overlap->forUpdate(true))) {
            throw new LocalizedException(__('Withdraw the overlapping campaign for this selection first.'));
        }
        $display = json_decode($record['display_data'], true, 16, JSON_THROW_ON_ERROR);
        if (!$this->quotes->matches($display, $request['store'])) {
            throw new LocalizedException(__('Check the customer group, cart total, tax and rules for this offer.'));
        }
        $db->update($table, [
            'status' => 'active',
            'approver_id' => $reviewer,
            'approved_at' => gmdate('Y-m-d H:i:s'),
        ], ['campaign_id = ?' => $record['campaign_id']]);
    }

    /**
     * Check the campaign's destination against the configured storefront market.
     *
     * @param array $scope
     * @return bool
     */
    private function sameMarket(array $scope): bool
    {
        $market = $this->config->getValue(
            'kramkit_eu_price_history/general/market',
            ScopeInterface::SCOPE_STORE,
            $scope['store_id']
        );
        return $market === $scope['country'];
    }

    /**
     * Assess the requested campaign without unrelated sample diagnostics.
     *
     * @param array $request
     * @return array
     */
    private function check(array $request): array
    {
        return $this->history->check(
            $request['store'],
            $request['sku'],
            $request['start'],
            $request['offer'],
            $request['claim'],
            $request['policy'],
            $request,
            false
        );
    }

    /**
     * Serialize the request and decision in the campaign archive format.
     *
     * @param array $request
     * @param array $decision
     * @return string
     */
    private function snapshot(array $request, array $decision): string
    {
        return json_encode(['format' => 1, 'request' => $request, 'decision' => $decision], JSON_THROW_ON_ERROR);
    }
}
