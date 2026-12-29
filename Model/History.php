<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use KramKit\EuPriceHistory\Model\Campaign\Records;
use KramKit\EuPriceHistory\Model\Capture\Timeline;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class History
{
    public const SAMPLES = 'kramkit_eu_price_sample';
    private const PLAN_INTERVAL_LIMIT = 4096;

    /**
     * @param ResourceConnection $resource
     * @param Catalog $catalog
     * @param EvidenceFile $file
     * @param Reduction $reduction
     * @param Ledger $ledger
     * @param Timeline $timeline
     * @param Rules $rules
     * @param Records $records
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly EvidenceFile $file,
        private readonly Reduction $reduction,
        private readonly Ledger $ledger,
        private readonly Timeline $timeline,
        private readonly Rules $rules,
        private readonly Records $records
    ) {
    }

    /**
     * Preview or atomically append non-conflicting price evidence.
     *
     * @param string $store
     * @param string $sku
     * @param string $path
     * @param bool $apply Write the verified new intervals when enabled.
     * @param array $context Optional market, currency and bundle selection.
     * @return array
     */
    public function import(string $store, string $sku, string $path, bool $apply, array $context = []): array
    {
        $scope = $this->catalog->scope($store, $sku, false, $context);
        $time = gmdate('Y-m-d H:i:s');
        $extra = $scope['country'] || $scope['selection'] ? [$scope['country'], $scope['selection']] : [];
        if (isset($scope['customer_group_id'])) {
            $extra[] = (string)$scope['customer_group_id'];
        }
        $rows = $this->file->read($path, $store, $sku, $scope['currency'], $time, $extra);
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            if ($apply && $scope !== $this->catalog->scope($store, $sku, true, $context)) {
                throw new LocalizedException(__('The product changed during import. Review its current scope.'));
            }
            $until = max(array_column($rows, 'until_utc'));
            $existing = $this->ledger->rows($scope, $rows[0]['from_utc'], $until, true, $apply);
            $new = $this->ledger->additions($rows, $existing);
            if ($apply && $new) {
                $this->ledger->append([['scope' => $scope, 'rows' => $new]], $time);
                $this->records->invalidate($scope, $new);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        return $scope + [
            'mode' => $apply ? 'applied' : 'preview',
            'new_intervals' => count($new),
            'unchanged' => count($rows) - count($new),
        ];
    }

    /**
     * Assess a proposed reduction and retain the evidence used by the decision.
     *
     * @param string $store
     * @param string $sku
     * @param string $start Reduction start in ISO UTC form.
     * @param string $offer Proposed gross selling price.
     * @param string|null $claim Advertised percentage, when supplied.
     * @param array $policy Versioned market policy inputs.
     * @param array $context Optional market, currency and bundle selection.
     * @param bool $diagnostics Include the separate sample summary when enabled.
     * @return array
     */
    public function check(
        string $store,
        string $sku,
        string $start,
        string $offer,
        ?string $claim,
        array $policy = [],
        array $context = [],
        bool $diagnostics = true
    ): array {
        $window = $this->rules->window($start, $policy);
        $scope = $this->catalog->scope($store, $sku, false, $context);
        if (($policy['market'] ?? '') !== $scope['country']) {
            throw new LocalizedException(__('Match the policy market to the destination in the evidence.'));
        }
        $from = $window['from_utc'];
        $until = $window['until_utc'];
        $manual = $this->ledger->rows($scope, $from, $until);
        $auto = !isset($scope['customer_group_id']) && $scope['country'] && !$scope['selection']
            ? $this->timeline->read($scope, $from, $until) : [];
        $rows = $this->ledger->overlay($manual, $auto);
        $decision = $this->decide($window, $rows, $offer, $claim, $policy);
        $report = $scope + $decision + [
            'interval_count' => count($rows),
            'intervals' => $rows,
        ];
        if ($diagnostics) {
            $report['index_samples'] = $this->samples($scope, $from, $until);
        }
        return $this->warnAboutShortPrices($scope, $window, [$report])[0];
    }

    /**
     * Check one homogeneous plan slice. Dense histories fall back to individual reads without truncation.
     *
     * @param string $code
     * @param array $plans Input keyed by CSV record.
     * @return array|null
     */
    public function planBatch(string $code, array $plans): ?array
    {
        $context = reset($plans);
        if (!$context) {
            return [];
        }
        $policy = $context['country'] === '' ? [] : ['market' => $context['country'], 'version' => '1'];
        $window = $this->rules->window($context['start'], $policy);
        $store = $this->catalog->store($code);
        $products = $this->catalog->products($store, array_unique(array_column($plans, 'sku')));
        $selling = $context;
        if ($selling['currency'] === '') {
            $selling['currency'] = $store['currency'];
        }
        $this->catalog->validateContext($selling, $this->catalog->currencies($code, $store['currency']));
        $this->catalog->validateGroup($selling, $store);
        $valid = [];
        $results = [];
        $skus = [];
        foreach ($plans as $line => $plan) {
            foreach (['country', 'currency', 'selection', 'start'] as $key) {
                if ($context[$key] !== $plan[$key]) {
                    return null;
                }
            }
            if (($plan['customer_group_id'] ?? 0) !== ($context['customer_group_id'] ?? 0)) {
                return null;
            }
            $sku = $plan['sku'];
            try {
                $scope = $this->catalog->productScope($store, $sku, $selling, $products[$sku] ?? []);
                $valid[$line] = $scope;
                $skus[$scope['product_id']] = $sku;
            } catch (LocalizedException $error) {
                $results[$line] = ['status' => 'invalid', 'sku' => $sku, 'reason' => $error->getMessage()];
            }
        }
        if (!$valid) {
            return $results;
        }
        $scope = reset($valid);
        $bounds = [$scope, $skus, $window['from_utc'], $window['until_utc'], self::PLAN_INTERVAL_LIMIT];
        $manual = $this->ledger->forPlan(...$bounds);
        if ($manual === null) {
            return null;
        }
        $auto = !isset($scope['customer_group_id']) && $scope['country'] && !$scope['selection']
            ? $this->timeline->readMany(...$bounds) : [];
        if ($auto === null) {
            return null;
        }
        foreach ($valid as $line => $scope) {
            $id = $scope['product_id'];
            $rows = $this->ledger->overlay($manual[$id] ?? [], $auto[$id] ?? []);
            $plan = $plans[$line];
            try {
                $results[$line] = $scope + $this->decide($window, $rows, $plan['offer'], $plan['claim'], $policy);
            } catch (LocalizedException $error) {
                $results[$line] = ['status' => 'invalid', 'sku' => $scope['sku'], 'reason' => $error->getMessage()];
            }
        }
        return $this->warnAboutShortPrices($scope, $window, $results);
    }

    /**
     * Flag a lower point observation for investigation when the history has gaps.
     *
     * @param array $scope
     * @param array $window
     * @param array $results
     * @return array
     */
    private function warnAboutShortPrices(array $scope, array $window, array $results): array
    {
        $skus = [];
        foreach ($results as $row) {
            if ($row['status'] === 'incomplete') {
                $skus[$row['product_id']] = $row['sku'];
            }
        }
        if (!$skus || isset($scope['customer_group_id'])) {
            return $results;
        }
        $points = $this->timeline->unconfirmed($scope, $skus, $window);
        foreach ($results as $key => $row) {
            if ($row['status'] !== 'incomplete' || !isset($points[$row['product_id']])) {
                continue;
            }
            $point = $points[$row['product_id']];
            $limit = $row['limiting_interval']['gross_price'] ?? null;
            if ($limit === null || bccomp($point['unconfirmed_price'], $limit, 4) < 0) {
                $results[$key] += $point;
                unset($results[$key]['max_possible_percent']);
            }
        }
        return $results;
    }

    /**
     * Use the same reduction and policy calculation for individual and batched checks.
     *
     * @param array $window
     * @param array $rows
     * @param string $offer
     * @param string|null $claim
     * @param array $policy
     * @return array
     */
    private function decide(array $window, array $rows, string $offer, ?string $claim, array $policy): array
    {
        $assessment = $this->reduction->assess($window, $rows, $offer, $claim);
        return $this->rules->apply($assessment, $policy, $rows);
    }

    /**
     * Summarize the selected group's index observations independently of qualifying evidence.
     *
     * @param array $scope
     * @param string $from
     * @param string $until
     * @return array
     */
    private function samples(array $scope, string $from, string $until): array
    {
        if ($scope['selection']) {
            return ['count' => 0, 'lowest' => null, 'latest_utc' => null];
        }
        unset($scope['country'], $scope['selection']);
        $samples = $this->ledger->select(self::SAMPLES, $scope, [
            'count' => new \Zend_Db_Expr('COUNT(*)'),
            'lowest' => new \Zend_Db_Expr('MIN(indexed_price)'),
            'latest_utc' => new \Zend_Db_Expr('MAX(observed_at)'),
        ])->where('observed_at >= ?', $from)->where('observed_at < ?', $until);
        $summary = $this->resource->getConnection()->fetchRow($samples);
        $summary['count'] = (int)$summary['count'];
        return $summary;
    }
}
