<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Review;

/** Project assessed evidence into a bounded Admin chart and an exact interval table. */
class Timeline
{
    private const PAGE_SIZE = 25;
    private const CHART_LIMIT = 120;

    /**
     * Use the assessment bounds and the selected reference, including exception windows.
     *
     * @param array $decision
     * @param int $requestedPage
     * @return array
     */
    public function build(array $decision, int $requestedPage): array
    {
        $page = max(1, $requestedPage);
        $limit = $decision['evidence'] ?? $decision['limiting_interval'] ?? null;
        $from = $decision['from_utc'];
        $until = $decision['until_utc'];
        $reference = [
            'from_utc' => $decision['policy_reference_from_utc'] ?? $from,
            'until_utc' => $decision['policy_reference_until_utc'] ?? $until,
        ];
        $plot = [];
        $rows = [];
        $lastRows = [];
        $counts = ['manual' => 0, 'automatic' => 0, 'corrected' => 0, 'gap' => 0];
        $total = 0;
        foreach ($this->segments($decision, $limit) as $row) {
            ++$counts[$row['kind']];
            if ($total < self::CHART_LIMIT) {
                $plot[] = $row;
            }
            if ($total % self::PAGE_SIZE === 0) {
                $lastRows = [];
            }
            $lastRows[] = $row;
            if (intdiv($total, self::PAGE_SIZE) + 1 === $page) {
                $rows[] = $row;
            }
            ++$total;
        }
        $pages = max(1, (int)ceil($total / self::PAGE_SIZE));
        if ($page > $pages) {
            $page = $pages;
            $rows = $lastRows;
        }
        $summarized = $total > self::CHART_LIMIT;
        $start = $this->timestamp($from);
        $end = $this->timestamp($until);
        $spans = $summarized
            ? $this->summarize($this->segments($decision, $limit), $start, $end)
            : array_map([$this, 'point'], $plot);
        return [
            'chart' => $this->chart($spans, $start, $end, $limit, $reference),
            'counts' => $counts,
            'currency' => $decision['currency'],
            'from_utc' => $from,
            'until_utc' => $until,
            'limit' => $limit,
            'page' => $page,
            'pages' => $pages,
            'reference' => $reference,
            'rows' => $rows,
            'summarized' => $summarized,
            'total' => $total,
            'first_row' => ($page - 1) * self::PAGE_SIZE + 1,
            'last_row' => ($page - 1) * self::PAGE_SIZE + count($rows),
        ];
    }

    /**
     * Clip the ordered ledger to the assessed window and yield every uncovered span.
     *
     * @param array $decision
     * @param array|null $limit
     * @return iterable
     */
    private function segments(array $decision, ?array $limit): iterable
    {
        $windowFrom = $decision['from_utc'];
        $windowUntil = $decision['until_utc'];
        $cursor = $windowFrom;
        foreach ($decision['intervals'] as $row) {
            $from = max($windowFrom, $row['from_utc']);
            $until = min($windowUntil, $row['until_utc']);
            if ($from >= $until) {
                continue;
            }
            if ($from > $cursor) {
                yield $this->gap($cursor, $from);
            }
            yield [
                'from_utc' => $from,
                'until_utc' => $until,
                'kind' => $this->kind($row),
                'limiting' => $row === $limit,
            ] + $row;
            $cursor = max($cursor, $until);
        }
        if ($cursor < $windowUntil) {
            yield $this->gap($cursor, $windowUntil);
        }
    }

    /**
     * Identify the ledger type independently of a merchant's free-form source reference.
     *
     * @param array $row
     * @return string
     */
    private function kind(array $row): string
    {
        if (isset($row['original'])) {
            return 'corrected';
        }
        if (!isset($row['interval_id']) && str_starts_with($row['source'], 'automatic/')) {
            return 'automatic';
        }
        return 'manual';
    }

    /**
     * Represent uncovered time as an interval with no payable price.
     *
     * @param string $from
     * @param string $until
     * @return array
     */
    private function gap(string $from, string $until): array
    {
        return ['from_utc' => $from, 'until_utc' => $until, 'kind' => 'gap', 'limiting' => false];
    }

    /**
     * Convert one exact span into a chart value.
     *
     * @param array $row
     * @return array
     */
    private function point(array $row): array
    {
        return [
            'from' => $this->timestamp($row['from_utc']),
            'until' => $this->timestamp($row['until_utc']),
            'low' => $row['gross_price'] ?? null,
            'high' => $row['gross_price'] ?? null,
            'kind' => $row['kind'],
            'corrected' => $row['kind'] === 'corrected',
            'gap' => $row['kind'] === 'gap',
        ];
    }

    /**
     * Summarize dense evidence into time buckets that retain price extrema and every coverage gap.
     *
     * @param iterable $segments
     * @param int $start
     * @param int $end
     * @return array
     */
    private function summarize(iterable $segments, int $start, int $end): array
    {
        $width = (int)ceil(($end - $start) / self::CHART_LIMIT);
        $buckets = [];
        foreach ($segments as $row) {
            $span = $this->point($row);
            $first = intdiv($span['from'] - $start, $width);
            $last = intdiv($span['until'] - $start - 1, $width);
            for ($key = $first; $key <= $last; ++$key) {
                if (!isset($buckets[$key])) {
                    $from = $start + $key * $width;
                    $buckets[$key] = [
                        'from' => $from,
                        'until' => min($end, $from + $width),
                        'low' => null,
                        'high' => null,
                        'kind' => 'gap',
                        'corrected' => false,
                        'gap' => false,
                    ];
                }
                $b = &$buckets[$key];
                $b['gap'] = $b['gap'] || $span['gap'];
                $b['corrected'] = $b['corrected'] || $span['corrected'];
                if ($span['low'] !== null) {
                    $b['kind'] = $b['kind'] === 'gap' || $b['kind'] === $span['kind'] ? $span['kind'] : 'mixed';
                    $b['low'] = $this->extreme($b['low'], $span['low'], -1);
                    $b['high'] = $this->extreme($b['high'], $span['high'], 1);
                }
                unset($b);
            }
        }
        return array_values($buckets);
    }

    /**
     * Compare stored prices at ledger precision.
     *
     * @param string|null $current
     * @param string $price
     * @param int $direction
     * @return string
     */
    private function extreme(?string $current, string $price, int $direction): string
    {
        return $current === null || bccomp($price, $current, 4) === $direction ? $price : $current;
    }

    /**
     * Normalize chart positions without converting exact prices to floats.
     *
     * @param array $spans
     * @param int $start
     * @param int $end
     * @param array|null $limit
     * @param array $reference
     * @return array
     */
    private function chart(array $spans, int $start, int $end, ?array $limit, array $reference): array
    {
        $low = null;
        $high = null;
        foreach ($spans as $span) {
            if ($span['low'] !== null) {
                $low = $this->extreme($low, $span['low'], -1);
                $high = $this->extreme($high, $span['high'], 1);
            }
        }
        $duration = max(1, $end - $start);
        $range = $low !== null ? bcsub($high, $low, 4) : '0.0000';
        $pricePosition = static fn (string $price): float => $range === '0.0000'
            ? 0.5 : (float)bcdiv(bcsub($price, $low, 4), $range, 8);
        $timePosition = static fn (int $time): float => (max($start, min($end, $time)) - $start) / $duration;
        $points = [];
        foreach ($spans as $span) {
            $points[] = [
                'from' => $timePosition($span['from']),
                'until' => $timePosition($span['until']),
                'low' => $span['low'] !== null ? $pricePosition($span['low']) : null,
                'high' => $span['high'] !== null ? $pricePosition($span['high']) : null,
                'kind' => $span['kind'],
                'corrected' => $span['corrected'],
                'gap' => $span['gap'],
            ];
        }
        return [
            'points' => $points,
            'low' => $low,
            'high' => $high,
            'reference' => [
                'from' => $timePosition($this->timestamp($reference['from_utc'])),
                'until' => $timePosition($this->timestamp($reference['until_utc'])),
            ],
            'limit' => $limit !== null ? [
                'from' => $timePosition($this->timestamp(max($limit['from_utc'], $reference['from_utc']))),
                'until' => $timePosition($this->timestamp(min($limit['until_utc'], $reference['until_utc']))),
                'value' => $pricePosition($limit['gross_price']),
            ] : null,
        ];
    }

    /**
     * Interpret a canonical database timestamp without using the configured store timezone.
     *
     * @param string $utc
     * @return int
     */
    private function timestamp(string $utc): int
    {
        return (int)strtotime($utc . ' UTC');
    }
}
