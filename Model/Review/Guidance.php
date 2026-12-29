<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Review;

/** Suggest inputs for a fresh check of a verified reference and unsupported discount. */
class Guidance
{
    /**
     * Find the highest four-place gross price that yields the requested rounded discount.
     *
     * @param array $decision
     * @return array
     */
    public function alternatives(array $decision): array
    {
        $claim = $decision['claimed_percent'] ?? null;
        $status = $decision['status'];
        if ($claim === null || !in_array($status, ['overstated', 'understated', 'no_reduction'], true)) {
            return [];
        }
        $prior = $decision['prior_price'];
        $calculated = $decision['percent_floor'] ?? '0.00';
        $guidance = [
            'claim' => $claim,
            'current_claim' => bccomp($calculated, '0', 2) > 0 ? $calculated : null,
            'offer' => $decision['offer'],
            'reason' => null,
            'price_ceiling' => null,
        ];
        if ($status === 'understated') {
            return $guidance;
        }
        if (bccomp($prior, '0', 4) <= 0) {
            return array_replace($guidance, ['reason' => 'zero_reference']);
        }

        $ceiling = $this->ceiling($prior, $claim);
        return $ceiling === null
            ? array_replace($guidance, ['reason' => 'precision'])
            : array_replace($guidance, ['price_ceiling' => $ceiling]);
    }

    /**
     * Return a four-decimal target only when the advertised percentage survives the calculation.
     *
     * @param string $prior
     * @param string $claim
     * @return string|null
     */
    public function ceiling(string $prior, string $claim): ?string
    {
        if (bccomp($prior, '0', 4) <= 0) {
            return null;
        }
        $factor = bcsub('100', $claim, 2);
        $ceiling = bcdiv(bcmul($prior, $factor, 6), '100', 4);
        $saving = bcsub($prior, $ceiling, 4);
        $rounded = bcdiv(bcmul($saving, '100', 4), $prior, 2);
        return bccomp($rounded, $claim, 2) === 0 ? $ceiling : null;
    }
}
