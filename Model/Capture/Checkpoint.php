<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Capture;

/** Compact a verified, complete range of public offers without changing the evidence scope. */
class Checkpoint
{
    public const TABLE = 'kramkit_eu_price_checkpoint';

    // Persisted range geometry. A size change needs an explicit migration of open intervals.
    public const SIZE = 2048;

    /**
     * Map a native product identifier to its fixed range.
     *
     * @param int $id
     * @return int
     */
    public function block(int $id): int
    {
        return intdiv($id, self::SIZE);
    }

    /**
     * Hash the exact qualified set in product ID order, including store, website, market and currency.
     *
     * @param array $store
     * @param array $offers
     * @return string
     */
    public function fingerprint(array $store, array $offers): string
    {
        return hash('sha256', json_encode([$store, $offers], JSON_THROW_ON_ERROR));
    }

    /**
     * A range may advance only with matching live evidence and an unbroken observation cadence.
     *
     * @param array $previous
     * @param string $fingerprint
     * @param string $at
     * @return bool
     */
    public function matches(array $previous, string $fingerprint, string $at): bool
    {
        return ($previous['fingerprint'] ?? null) === $fingerprint
            && $at >= $previous['verified_at']
            && strtotime($at . ' UTC') - strtotime($previous['verified_at'] . ' UTC') <= Continuity::FRESH_FOR;
    }

    /**
     * Materialize the last verified prefix of an open interval before extending or closing it.
     *
     * @param array $row
     * @param string|null $verified
     * @return array
     */
    public function effective(array $row, ?string $verified): array
    {
        if ($verified !== null && $row['is_open'] && $verified > $row['seen_at']) {
            $row['seen_at'] = $verified;
            $row['until_utc'] = max($row['until_utc'], $verified);
        }
        return $row;
    }
}
