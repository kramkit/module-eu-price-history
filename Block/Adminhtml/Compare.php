<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Block\Adminhtml;

use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use Magento\Framework\Phrase;

class Compare extends Check
{
    /**
     * Keep significant digits, including fractions below a cent.
     *
     * @param string|null $price
     * @return string
     */
    public function amount(?string $price): string
    {
        if ($price === null) {
            return '—';
        }
        [$whole, $fraction] = explode('.', $price . '.');
        return $whole . '.' . str_pad(rtrim($fraction, '0'), 2, '0');
    }

    /**
     * Explain missing prices separately from holds on a historical claim.
     *
     * @param array $row
     * @return Phrase
     */
    public function resultLabel(array $row): Phrase
    {
        if ($row['status'] !== QuoteVerifier::MATCHED) {
            return match ($row['status']) {
                QuoteVerifier::COUPON_UNAVAILABLE => __('Coupon unavailable'),
                QuoteVerifier::CURRENCY_UNAVAILABLE => __('Currency unavailable'),
                'scope_unavailable' => __('Check group, SKU and store'),
                default => __('Quote unavailable'),
            };
        }
        if ($row['quantity'] !== 1) {
            return __('Quantity test only');
        }
        return match ($row['check']['status'] ?? null) {
            'supported' => __('Save %1%', $row['check']['percent_floor']),
            'incomplete' => __('History gap'),
            'no_reduction' => __('No reduction'),
            null => __('Quote only'),
            default => __('Needs review'),
        };
    }

    /**
     * Preserve the six decimal places of index amounts even above the precision of floating point numbers.
     *
     * @param array $points
     * @return array{string,string}
     */
    public function range(array $points): array
    {
        $low = $points[0]['low'];
        $high = $points[0]['high'];
        foreach ($points as $point) {
            if (bccomp($point['low'], $low, 6) < 0) {
                $low = $point['low'];
            }
            if (bccomp($point['high'], $high, 6) > 0) {
                $high = $point['high'];
            }
        }
        return [$low, $high];
    }

    /**
     * Prepare points on a shared price and time scale without interpolating unsampled dates.
     *
     * @param array $data
     * @return array
     */
    public function plot(array $data): array
    {
        $points = array_merge(...array_values($data['series']));
        if (!$points) {
            return [];
        }
        [$low, $high] = $this->range($points);
        $span = (float)bcsub($high, $low, 6);
        $y = static fn(string $amount): int => $span === 0.0
            ? 40 : 72 - (int)round(64 * (float)bcsub($amount, $low, 6) / $span);
        $first = strtotime($data['from'] . ' UTC');
        $plot = [];
        foreach ($data['series'] as $group => $series) {
            foreach ($series as $point) {
                $day = (int)((strtotime($point['day'] . ' UTC') - $first) / 86400);
                $plot[$group][] = [
                    'x' => 5 + 10 * $day, 'bottom' => $y($point['low']), 'top' => $y($point['high']),
                ];
            }
        }
        return $plot;
    }
}
