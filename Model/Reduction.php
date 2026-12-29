<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Exception\LocalizedException;

/** Assess a single reduction from ordered, non-overlapping, merchant-supplied intervals. */
class Reduction
{
    /**
     * @param Input $input
     */
    public function __construct(private readonly Input $input)
    {
    }

    /**
     * Anchor thirty elapsed days to the proposed reduction instant.
     *
     * @param string $start
     * @return array{from_utc: string, until_utc: string}
     */
    public function window(string $start): array
    {
        $until = $this->input->time($start);
        $at = new DateTimeImmutable($until, new DateTimeZone('UTC'));
        return [
            'from_utc' => $at->modify('-30 days')->format('Y-m-d H:i:s'),
            'until_utc' => $until,
        ];
    }

    /**
     * Require complete coverage before deriving a reference or a saving.
     *
     * @param array $window
     * @param array[] $rows
     * @param string $offer
     * @param string|null $claim
     * @return array
     */
    public function assess(array $window, array $rows, string $offer, ?string $claim): array
    {
        $offer = $this->input->price($offer);
        $claim = $this->input->claim($claim);
        $result = $window + ['offer' => $offer, 'claimed_percent' => $claim];
        $cursor = $window['from_utc'];
        $lowest = null;
        $gap = null;
        foreach ($rows as $row) {
            if ($row['until_utc'] <= $window['from_utc'] || $row['from_utc'] >= $window['until_utc']) {
                continue;
            }
            if ($row['from_utc'] > $cursor) {
                $gap ??= $this->gap($cursor, $row['from_utc']);
            }
            if ($lowest !== null && $row['from_utc'] < $cursor) {
                throw new LocalizedException(__('Overlapping evidence requires review.'));
            }
            if ($lowest === null || bccomp($row['gross_price'], $lowest['gross_price'], 4) < 0) {
                $lowest = $row;
            }
            $cursor = $row['until_utc'];
        }
        if ($lowest === null) {
            return $result + $this->gap($window['from_utc'], $window['until_utc']);
        }
        if ($cursor < $window['until_utc']) {
            $gap ??= $this->gap($cursor, $window['until_utc']);
        }

        $prior = $lowest['gross_price'];
        $saving = bcsub($prior, $offer, 4);
        $reduced = bccomp($saving, '0', 4) > 0;
        $percent = $reduced ? bcdiv(bcmul($saving, '100', 4), $prior, 2) : '0.00';
        if ($gap !== null) {
            // More evidence can lower the minimum. It can never increase this discount ceiling.
            return $result + $gap + ['max_possible_percent' => $percent, 'limiting_interval' => $lowest];
        }
        $result += ['prior_price' => $prior, 'evidence' => $lowest];
        if (!$reduced) {
            return $result + ['status' => 'no_reduction'];
        }

        $comparison = $claim === null ? 0 : bccomp($claim, $percent, 2);
        return $result + [
            'status' => match ($comparison) {
                1 => 'overstated',
                -1 => 'understated',
                default => 'supported',
            },
            'saving' => $saving,
            'percent_floor' => $percent,
        ];
    }

    /**
     * Expose the first uncovered interval for repair.
     *
     * @param string $from
     * @param string $until
     * @return array
     */
    private function gap(string $from, string $until): array
    {
        return ['status' => 'incomplete', 'gap_from_utc' => $from, 'gap_until_utc' => $until];
    }
}
