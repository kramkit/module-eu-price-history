<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

/** Convert verified checkpoints to whole-second, half-open evidence. */
class Continuity
{
    public const FRESH_FOR = 180;

    /**
     * Extend an eligible segment or open a new candidate at a safe second boundary.
     *
     * @param array|null $previous
     * @param array $offer
     * @param string $observedAt
     * @param string $source
     */
    public function advance(?array $previous, array $offer, string $observedAt, string $source): array
    {
        if ($previous && $observedAt >= $previous['seen_at']
            && strtotime($observedAt . ' UTC') - strtotime($previous['seen_at'] . ' UTC') <= self::FRESH_FOR
            && $this->sameOffer($previous, $offer)
        ) {
            $previous['until_utc'] = max($previous['until_utc'], $observedAt);
            $previous['seen_at'] = $observedAt;
            return $previous;
        }

        // An observation can occur anywhere within its second. Discard that second as a boundary.
        $start = gmdate('Y-m-d H:i:s', strtotime($observedAt . ' UTC') + 1);
        return $offer + [
            'from_utc' => $start,
            'until_utc' => $start,
            'seen_at' => $observedAt,
            'source' => 'automatic/' . $source,
            'is_open' => 1,
        ];
    }

    /**
     * Match the current amount and exact evidence identity.
     *
     * @param array $previous
     * @param array $offer
     */
    private function sameOffer(array $previous, array $offer): bool
    {
        foreach (['store_id', 'website_id', 'product_id', 'sku', 'currency', 'country', 'gross_price'] as $field) {
            if ((string)$previous[$field] !== (string)$offer[$field]) {
                return false;
            }
        }

        return true;
    }
}
