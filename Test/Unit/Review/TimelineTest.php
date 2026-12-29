<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Review;

use KramKit\EuPriceHistory\Model\Review\Timeline;
use PHPUnit\Framework\TestCase;

class TimelineTest extends TestCase
{
    private const START = '2026-11-01 00:00:00';
    private const END = '2026-12-01 00:00:00';

    public function testClippingProvenanceAndVerifiedLimitingEvidence(): void
    {
        $first = $this->row('2026-10-30 00:00:00', '2026-11-08 00:00:00', '90.0000', 'automatic/minute');
        $corrected = $this->row('2026-11-10 00:00:00', '2026-11-15 00:00:00', '75.0000', 'invoice/reviewed') + [
            'interval_id' => '7',
            'original' => ['gross_price' => '85.0000', 'source' => 'invoice/original'],
        ];
        $last = $this->row('2026-11-15 00:00:00', '2026-12-02 00:00:00', '100.0000', 'automatic/manual') + [
            'interval_id' => '8',
        ];
        $panel = $this->timeline([$first, $corrected, $last], ['limiting_interval' => $corrected]);

        self::assertSame(['automatic', 'gap', 'corrected', 'manual'], array_column($panel['rows'], 'kind'));
        self::assertSame(self::START, $panel['rows'][0]['from_utc']);
        self::assertSame(self::END, $panel['rows'][3]['until_utc']);
        self::assertSame('2026-11-08 00:00:00', $panel['rows'][1]['from_utc']);
        self::assertSame('2026-11-10 00:00:00', $panel['rows'][1]['until_utc']);
        self::assertArrayNotHasKey('gross_price', $panel['rows'][1]);
        self::assertSame('85.0000', $panel['rows'][2]['original']['gross_price']);
        self::assertSame([false, false, true, false], array_column($panel['rows'], 'limiting'));
        self::assertSame(['from' => 0.3, 'until' => 14 / 30, 'value' => 0.0], $panel['chart']['limit']);
    }

    public function testEmptyHistoryShowsAnEntireGapWithoutInventingPrices(): void
    {
        $panel = $this->timeline([], [], 90000);
        self::assertSame(1, $panel['page']);
        self::assertSame(1, $panel['counts']['gap']);
        self::assertSame(self::START, $panel['rows'][0]['from_utc']);
        self::assertSame(self::END, $panel['rows'][0]['until_utc']);
        self::assertNull($panel['chart']['low']);
        self::assertNull($panel['chart']['high']);
        self::assertNull($panel['chart']['limit']);
        self::assertNull($panel['chart']['points'][0]['low']);
    }

    public function testProgressiveReferenceComesFromTheArchivedDecision(): void
    {
        $referenceFrom = '2026-11-10 23:59:59';
        $referenceUntil = '2026-11-11 00:00:00';
        $prior = $this->row(self::START, $referenceUntil, '85.0000', 'manual/1');
        $firstStep = $this->row($referenceUntil, self::END, '75.0000', 'manual/2');
        $panel = $this->timeline([$prior, $firstStep], [
            'evidence' => $prior,
            'policy_reference_from_utc' => $referenceFrom,
            'policy_reference_until_utc' => $referenceUntil,
        ]);

        self::assertSame(['from_utc' => $referenceFrom, 'until_utc' => $referenceUntil], $panel['reference']);
        self::assertSame('75.0000', $panel['chart']['low']);
        self::assertSame($panel['chart']['reference']['from'], $panel['chart']['limit']['from']);
        self::assertSame($panel['chart']['reference']['until'], $panel['chart']['limit']['until']);
        self::assertSame(1.0, $panel['chart']['limit']['value']);
        self::assertTrue($panel['rows'][0]['limiting']);
        self::assertFalse($panel['rows'][1]['limiting']);
    }

    public function testDenseOverviewPreservesGapsExtremaAndAReferenceBeyondFirstPage(): void
    {
        $rows = [];
        $start = strtotime(self::START . ' UTC');
        for ($i = 0; $i < 200; ++$i) {
            $from = $start + $i * 3600;
            $gap = $i === 72 ? 1 : 0;
            $rows[] = $this->row(
                gmdate('Y-m-d H:i:s', $from),
                gmdate('Y-m-d H:i:s', $from + 3600 - $gap),
                $i === 160 ? '1.0000' : '20.0000',
                'manual/' . $i
            );
        }
        $rows[160]['original'] = ['gross_price' => '17.0000', 'source' => 'manual/first'];
        $lastPage = $this->timeline($rows, ['limiting_interval' => $rows[160]], 1000000);
        $referencePage = $this->timeline($rows, ['limiting_interval' => $rows[160]], 7);
        $mixedBuckets = array_filter(
            $lastPage['chart']['points'],
            static fn (array $point): bool => $point['gap'] && $point['low'] !== null
        );

        self::assertTrue($lastPage['summarized']);
        self::assertLessThanOrEqual(120, count($lastPage['chart']['points']));
        self::assertSame('1.0000', $lastPage['chart']['low']);
        self::assertSame('20.0000', $lastPage['chart']['high']);
        self::assertSame(2, $lastPage['counts']['gap']);
        self::assertCount(2, $mixedBuckets);
        $amended = array_filter($lastPage['chart']['points'], static fn (array $point) => $point['corrected']);
        self::assertCount(1, $amended);
        self::assertSame('mixed', reset($amended)['kind']);
        self::assertSame($lastPage['pages'], $lastPage['page']);
        self::assertSame(201, $lastPage['first_row']);
        self::assertSame(202, $lastPage['last_row']);
        self::assertCount(2, $lastPage['rows']);
        self::assertCount(25, $referencePage['rows']);
        self::assertSame(0.0, $referencePage['chart']['limit']['value']);
        self::assertTrue($referencePage['rows'][11]['limiting']);
    }

    public function testLargePricesRemainDistinctAtLedgerPrecision(): void
    {
        $middle = '2026-11-15 00:00:00';
        $first = $this->row(self::START, $middle, '9999999999999999.9998', 'manual/1');
        $last = $this->row($middle, self::END, '9999999999999999.9999', 'manual/2');
        $chart = $this->timeline([$first, $last], ['evidence' => $first])['chart'];

        self::assertSame(0.0, $chart['points'][0]['low']);
        self::assertSame(1.0, $chart['points'][1]['high']);
    }

    private function timeline(array $rows, array $fields = [], int $page = 1): array
    {
        $decision = $fields + [
            'from_utc' => self::START,
            'until_utc' => self::END,
            'currency' => 'EUR',
            'intervals' => $rows,
        ];
        return (new Timeline())->build($decision, $page);
    }

    private function row(string $from, string $until, string $price, string $source): array
    {
        return ['from_utc' => $from, 'until_utc' => $until, 'gross_price' => $price, 'source' => $source];
    }
}
