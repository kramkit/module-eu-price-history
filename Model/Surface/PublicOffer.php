<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Surface;

use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Store\Model\Store;

class PublicOffer
{
    /**
     * Provide store currency and locale formatters for public disclosures.
     *
     * @param PriceCurrencyInterface $prices
     * @param ResolverInterface $locale
     * @param PriceChart $chart
     */
    public function __construct(
        private readonly PriceCurrencyInterface $prices,
        private readonly ResolverInterface $locale,
        private readonly PriceChart $chart
    ) {
    }

    /**
     * Project approved evidence into the public GraphQL and feed fields.
     *
     * @param array $row
     * @return array
     */
    public function data(array $row): array
    {
        return [
            'product_id' => (int)$row['product_id'],
            'sku' => $row['sku'],
            'currency' => $row['currency'],
            'offer_price' => $row['offer'],
            'prior_price' => $row['prior_price'],
            'saving' => $row['saving'],
            'saving_percent' => $row['percent_floor'],
            'window_start' => $this->iso($row['from_utc']),
            'reduction_start' => $this->iso($row['until_utc']),
            'expires_at' => $this->iso($row['ends_at']),
            'lookback_days' => in_array($row['rule'], ['lowest_30_days', 'progressive_lowest'], true)
                ? (int)$row['days']
                : null,
            'reference_rule' => $row['rule'],
            'selection' => $row['selection'],
            'unit' => $row['unit'] ?: null,
            'unit_prior_price' => $row['unit_prior'],
            'unit_offer_price' => $row['unit_offer'],
        ];
    }

    /**
     * Build translated storefront labels and withhold ambiguous rounded prices.
     *
     * @param Store $store
     * @param array $row
     * @param bool $includeChart
     * @return array|null
     */
    public function presentation(Store $store, array $row, bool $includeChart = false): ?array
    {
        $data = $this->data($row);
        $currency = $data['currency'];
        $precision = PriceCurrencyInterface::DEFAULT_PRECISION;
        $format = fn(string $amount): string => $this->prices->format(
            (float)$amount,
            false,
            $precision,
            $store,
            $currency
        );
        $prior = $format($data['prior_price']);
        $offer = $format($data['offer_price']);
        if ($prior === $offer) {
            return null;
        }
        $amount = bcadd($data['saving'], '0', $precision);
        $percent = new \NumberFormatter($this->locale->getLocale(), \NumberFormatter::PERCENT);
        $percent->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $saving = '';
        if (bccomp($amount, '0', $precision) > 0) {
            $saving = bccomp($data['saving_percent'], '0', 2) > 0
                ? (string)__('Save %1 (%2)', $format($amount), $percent->format((float)$data['saving_percent'] / 100))
                : (string)__('Save %1', $format($amount));
        }
        $label = $this->referenceLabel($data['reference_rule'], $data['lookback_days']);
        if ($label === '') {
            return null;
        }
        $presentation = [
            'currency' => $currency,
            'offer' => $offer,
            'offer_price' => $data['offer_price'],
            'prior' => $prior,
            'prior_label' => $label,
            'payable_label' => $row['code'] !== '' || !empty($row['cart_discount'])
                ? (string)__('Price with applied discount: %1', $offer) : '',
            'saving_label' => $saving,
            'unit_label' => $data['unit_offer_price'] !== null && $data['unit_prior_price'] !== null && $data['unit']
                ? (string)__(
                    'Unit price %1 per %2. Prior unit price %3 per %2.',
                    $format($data['unit_offer_price']),
                    $data['unit'],
                    $format($data['unit_prior_price'])
                )
                : '',
            'expires_at' => $data['expires_at'],
        ];
        if ($includeChart && isset($row['price_chart']) && $this->chart->enabled((int)$store->getId())) {
            $chart = $this->chart->display($row);
            if ($chart !== null) {
                $presentation['price_chart'] = $chart;
            }
        }
        return $presentation;
    }

    /**
     * Describe the historical reference using the exact approved market rule.
     *
     * @param string $rule
     * @param int|null $days
     * @return string
     */
    private function referenceLabel(string $rule, ?int $days): string
    {
        return (string)match ($rule) {
            'new_goods_lowest' => __('Lowest price since introduction and before this reduction:'),
            'progressive_lowest' => __('Lowest price in the %1 days before the first reduction:', $days),
            'progressive_immediate' => __('Price immediately before the first reduction:'),
            'perishable_immediate' => __('Price immediately before the first reduction:'),
            'lowest_30_days' => __('Lowest price in the %1 days before this reduction:', $days),
            default => '',
        };
    }

    /**
     * Convert a database UTC timestamp to its public ISO 8601 form.
     *
     * @param string $date
     * @return string
     */
    private function iso(string $date): string
    {
        return str_replace(' ', 'T', $date) . 'Z';
    }
}
