<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Campaign;

use KramKit\EuPriceHistory\Model\Policy\Rules;
use KramKit\EuPriceHistory\Model\Reduction;
use KramKit\EuPriceHistory\Model\Surface\PriceChart;
use Magento\Framework\Exception\LocalizedException;

class Proof
{
    /**
     * @param Rules $rules
     * @param Reduction $reduction
     * @param PriceChart $charts
     */
    public function __construct(
        private readonly Rules $rules,
        private readonly Reduction $reduction,
        private readonly PriceChart $charts
    ) {
    }

    /**
     * Recalculate a decision using its archived inputs, price evidence and market rule.
     *
     * @param array $record
     * @return array
     */
    public function replay(array $record): array
    {
        if (!is_string($record['snapshot'] ?? null) || !is_string($record['fingerprint'] ?? null)
            || !hash_equals(hash('sha256', $record['snapshot']), $record['fingerprint'])
        ) {
            throw new LocalizedException(__('Check the evidence file and fingerprint.'));
        }
        $proof = json_decode($record['snapshot'], true, 32);
        if (($proof['format'] ?? null) !== 1 || !is_array($proof['request'] ?? null)
            || !is_array($proof['decision']['intervals'] ?? null)
        ) {
            throw new LocalizedException(__('Unsupported evidence file or missing history.'));
        }
        $request = $proof['request'];
        if (!is_string($request['start'] ?? null) || !is_string($request['offer'] ?? null)
            || !is_array($request['policy'] ?? null) || !array_key_exists('claim', $request)
            || ($request['claim'] !== null && !is_string($request['claim']))
        ) {
            throw new LocalizedException(__('The archived request is incomplete.'));
        }
        $decision = $proof['decision'];
        $rows = $decision['intervals'];
        $window = $this->rules->window($request['start'], $request['policy']);
        $calculation = $this->reduction->assess($window, $rows, $request['offer'], $request['claim']);
        $replayed = $this->rules->apply($calculation, $request['policy'], $rows);
        foreach ($replayed as $key => $value) {
            if ($replayed['status'] !== 'supported' || !array_key_exists($key, $decision)
                || $decision[$key] !== $value
            ) {
                throw new LocalizedException(__('The recorded result differs from the replay.'));
            }
        }
        return $replayed;
    }

    /**
     * Prepare the campaign fields used to verify and display the offer.
     *
     * @param array $decision
     * @param string $ends Campaign end as a UTC database timestamp.
     * @param string $code Coupon code, or an empty string for ordinary offers.
     * @param string $start Campaign start as a UTC database timestamp.
     * @param bool $chartOptIn Whether the submission included a store-approved public chart.
     * @return array
     */
    public function projection(
        array $decision,
        string $ends,
        string $code,
        string $start,
        bool $chartOptIn = false
    ): array {
        $fields = [
            'product_id', 'sku', 'currency', 'country', 'selection', 'customer_group_id', 'offer', 'prior_price',
            'saving', 'percent_floor', 'from_utc', 'until_utc',
        ];
        $projection = array_intersect_key($decision, array_flip($fields)) + [
            'ends_at' => $ends,
            'code' => $code,
            'days' => 30,
            'unit' => $decision['unit_prices']['basis'] ?? '',
            'unit_prior' => $decision['unit_prices']['prior_price'] ?? null,
            'unit_offer' => $decision['unit_prices']['offer'] ?? null,
            'rule' => $decision['policy_rule'],
            'start' => $start,
        ];
        if ($chartOptIn && $code === '') {
            $chart = $this->charts->project($decision);
            if ($chart !== null) {
                $projection['price_chart'] = $chart;
            }
        }
        return $projection;
    }
}
