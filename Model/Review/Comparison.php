<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Review;

use InvalidArgumentException;
use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\GroupId;
use KramKit\EuPriceHistory\Model\History;
use KramKit\EuPriceHistory\Model\Input;
use Magento\Framework\Exception\LocalizedException;

/** Read-only Admin comparison of current group quotes and independently documented reductions. */
class Comparison
{
    /**
     * @param PriceMatrix $matrix
     * @param History $history
     * @param Input $input
     * @param Observations $observations
     */
    public function __construct(
        private readonly PriceMatrix $matrix,
        private readonly History $history,
        private readonly Input $input,
        private readonly Observations $observations
    ) {
    }

    /**
     * Run at most 24 independent measurements. A coupon never enters the returned data or the historical plan.
     *
     * @param array $values
     * @param string $coupon
     * @return array
     */
    public function run(array $values, string $coupon): array
    {
        $groups = $values['groups'];
        if (!$groups || count($groups) > 6) {
            throw new LocalizedException(__('Select between one and six customer groups.'));
        }
        $groups = array_unique(array_map(static fn($id) => (new GroupId($id))->value, $groups));
        $units = array_unique(array_map('trim', explode(',', $values['quantities'], 5)));
        if (count($units) > 4 || count($groups) * count($units) * ($coupon === '' ? 1 : 2) > 24) {
            throw new LocalizedException(__('Choose up to four quantities and 24 combinations including coupons.'));
        }
        if ($values['start'] !== '') {
            $this->input->time($values['start']);
        }
        try {
            $rows = $this->matrix->compare(
                $values['scope_code'],
                $values['sku'],
                implode(',', $groups),
                implode(',', $units),
                $values['country'],
                $values['currency'],
                $coupon === '' ? null : $coupon
            );
        } catch (InvalidArgumentException) {
            throw new LocalizedException(__(
                'Check the SKU, store, market, coupon and whole quantities from 1 to 1000.'
            ));
        }

        $plans = [];
        $eligible = [];
        $matched = 0;
        foreach ($rows as $key => $row) {
            if ($row['status'] !== QuoteVerifier::MATCHED) {
                continue;
            }
            ++$matched;
            $group = $row['customer_group_id'];
            $eligible[$group] = $group;
            if ($values['start'] !== '' && $row['quantity'] === 1) {
                $plans[$group][$key] = [
                    'customer_group_id' => $group, 'sku' => $values['sku'], 'start' => $values['start'],
                    'currency' => $row['currency'], 'country' => $values['country'], 'selection' => '',
                    'claim' => '', 'offer' => $row['gross_unit_price'],
                ];
            }
        }
        foreach ($plans as $batch) {
            foreach ($this->decisions($values['scope_code'], $batch) as $key => $decision) {
                $rows[$key]['check'] = array_intersect_key($decision, array_flip([
                    'status', 'prior_price', 'percent_floor', 'gap_from_utc', 'gap_until_utc',
                ]));
            }
        }
        return [
            'rows' => $rows,
            'matched' => $matched,
            'currency' => current(array_filter(array_column($rows, 'currency'))) ?: null,
            'observations' => $eligible
                ? $this->observations->read($values['scope_code'], $values['sku'], array_values($eligible)) : [],
        ];
    }

    /**
     * Share one evidence read across coupon variants. Dense timelines use the individual check.
     *
     * @param string $store
     * @param array $plans
     * @return array
     */
    private function decisions(string $store, array $plans): array
    {
        $results = $this->history->planBatch($store, $plans);
        if ($results !== null) {
            return $results;
        }
        foreach ($plans as $key => $plan) {
            $results[$key] = $this->history->check(
                $store,
                $plan['sku'],
                $plan['start'],
                $plan['offer'],
                null,
                ['market' => $plan['country'], 'version' => '1'],
                $plan,
                false
            );
        }
        return $results;
    }
}
