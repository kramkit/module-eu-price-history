<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit;

use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Reduction;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReductionTest extends TestCase
{
    private Reduction $service;
    private array $window;

    protected function setUp(): void
    {
        $this->service = new Reduction(new Input());
        $this->window = $this->service->window('2026-11-27T09:00:00Z');
    }

    private function row(string $from, string $until, string $price): array
    {
        return ['from_utc' => $from, 'until_utc' => $until, 'gross_price' => $price, 'source' => 'ERP/1'];
    }

    public function testFlashSaleAndCampaignBoundaries(): void
    {
        $from = $this->window['from_utc'];
        $until = $this->window['until_utc'];
        self::assertSame('2026-10-28 09:00:00', $from);
        $flash = $this->row('2026-11-10 12:00:00', '2026-11-10 13:00:00', '80.0000');
        $rows = [
            $this->row('2026-10-01 00:00:00', $from, '5.0000'),
            $this->row($from, $flash['from_utc'], '100.0000'),
            $flash,
            $this->row($flash['until_utc'], $until, '100.0000'),
            $this->row($until, '2026-12-24 00:00:00', '75.0000'),
        ];
        $report = $this->service->assess($this->window, $rows, '75', '25');
        self::assertSame('overstated', $report['status']);
        self::assertSame('80.0000', $report['prior_price']);
        self::assertSame($flash, $report['evidence']);
        self::assertSame('5.0000', $report['saving']);
        self::assertSame('6.25', $report['percent_floor']);
        self::assertSame('supported', $this->service->assess($this->window, $rows, '75', '6.25')['status']);
    }

    public function testOneSecondGapWithLowerPriceAfterGap(): void
    {
        $rows = [
            $this->row('2026-10-01 00:00:00', '2026-11-15 09:00:00', '90.0000'),
            $this->row('2026-11-15 09:00:01', '2026-12-01 00:00:00', '60.0000'),
        ];
        $report = $this->service->assess($this->window, $rows, '50', null);
        self::assertSame('incomplete', $report['status']);
        self::assertSame('2026-11-15 09:00:00', $report['gap_from_utc']);
        self::assertSame('2026-11-15 09:00:01', $report['gap_until_utc']);
        self::assertArrayNotHasKey('prior_price', $report);
        self::assertArrayNotHasKey('percent_floor', $report);
        self::assertSame('16.66', $report['max_possible_percent']);
        self::assertSame($rows[1], $report['limiting_interval']);
    }

    public function testPlanningCeilingCanOnlyFallWhenHistoryArrives(): void
    {
        $first = $this->row('2026-10-01 00:00:00', '2026-11-25 00:00:00', '80.0000');
        $last = $this->row($first['until_utc'], $this->window['until_utc'], '76.0000');
        $preview = $this->service->assess($this->window, [$first], '75', '25');
        self::assertSame('incomplete', $preview['status']);
        self::assertSame('6.25', $preview['max_possible_percent']);
        self::assertArrayNotHasKey('prior_price', $preview);
        $complete = $this->service->assess($this->window, [$first, $last], '75', '25');
        self::assertSame('overstated', $complete['status']);
        self::assertSame('1.31', $complete['percent_floor']);
        self::assertArrayNotHasKey('max_possible_percent', $complete);
        $higher = $this->service->assess($this->window, [$first], '85', '5');
        self::assertSame('0.00', $higher['max_possible_percent']);
    }

    public function testIncompleteEdges(): void
    {
        $partial = $this->row('2026-11-01 12:00:00', '2026-11-10 00:00:00', '1.0000');
        $carry = $this->row('2026-10-01 00:00:00', $partial['from_utc'], '10.0000');
        $missing = $this->service->assess($this->window, [], '0', null);
        self::assertArrayNotHasKey('max_possible_percent', $missing);
        self::assertSame($this->window['from_utc'], $missing['gap_from_utc']);
        self::assertSame($this->window['until_utc'], $missing['gap_until_utc']);
        $first = $this->service->assess($this->window, [$partial], '0', '10');
        self::assertSame($partial['from_utc'], $first['gap_until_utc']);
        $last = $this->service->assess($this->window, [$carry, $partial], '0', '10');
        self::assertSame($partial['until_utc'], $last['gap_from_utc']);
    }

    public function testOverlapsRequireReview(): void
    {
        $rows = [
            $this->row('2026-10-01 00:00:00', '2026-11-15 09:00:00', '90.0000'),
            $this->row('2026-11-15 08:59:59', '2026-12-01 00:00:00', '60.0000'),
        ];
        $this->expectException(LocalizedException::class);
        $this->service->assess($this->window, $rows, '50', null);
    }

    public static function offers(): iterable
    {
        yield 'zero baseline' => ['0.0000', '0', null, 'no_reduction', null];
        yield 'free offer' => ['40.0000', '0.0000', '100', 'supported', '100.00'];
        yield 'higher than past sale' => ['80.0000', '85', '15', 'no_reduction', null];
        yield 'same amount' => ['80.0000', '80', null, 'no_reduction', null];
        yield 'rounding up' => ['3.0000', '1', '66.67', 'overstated', '66.66'];
        yield 'rounding down' => ['3.0000', '1', '66.66', 'supported', '66.66'];
        yield 'lower claim' => ['80.0000', '75', '5', 'understated', '6.25'];
        yield 'four decimals' => ['0.0003', '0.0002', '33.33', 'supported', '33.33'];
        yield 'large values' => ['9999999999999999.9999', '9999999999999999.9998', '0.01', 'overstated', '0.00'];
        yield 'no percentage' => ['99.9900', '79.99', null, 'supported', '20.00'];
    }

    #[DataProvider('offers')]
    public function testCarryInAndArithmetic(
        string $gross,
        string $offer,
        ?string $claim,
        string $status,
        ?string $percent
    ): void {
        $row = $this->row('2026-09-01 00:00:00', '2026-12-01 00:00:00', $gross);
        $report = $this->service->assess($this->window, [$row], $offer, $claim);
        self::assertSame($status, $report['status']);
        self::assertSame($percent, $report['percent_floor'] ?? null);
    }

    public function testElapsedUtcDaysAcrossLeapDay(): void
    {
        $report = $this->service->window('2024-03-15T22:30:10Z');
        self::assertSame('2024-02-14 22:30:10', $report['from_utc']);
    }

    public static function invalidInputs(): iterable
    {
        foreach (['2026-02-29T12:00:00Z', '2026-03-31T24:00:00Z', '2026-01-01', '2026-01-01T12:00:00+01:00'] as $date) {
            yield ['time', $date];
        }
        foreach (['-1', '1.12345', '1e2', '1,23', '12345678901234567', '1 ', ''] as $price) {
            yield ['price', $price];
        }
        foreach (['0', '-5', '100.01', '999', '5%', '1.001'] as $claim) {
            yield ['claim', $claim];
        }
    }

    #[DataProvider('invalidInputs')]
    public function testRejectAmbiguousValues(string $method, string $value): void
    {
        $this->expectException(LocalizedException::class);
        (new Input())->$method($value);
    }
}
