<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Review;

use KramKit\EuPriceHistory\Block\Adminhtml\Compare;
use PHPUnit\Framework\TestCase;

final class ComparisonPlotTest extends TestCase
{
    public function testPointsUseOneScaleAcrossAudiencesAndLeaveMissingDatesBlank(): void
    {
        $block = (new \ReflectionClass(Compare::class))->newInstanceWithoutConstructor();
        $series = [
            2 => [['day' => '2026-11-30', 'low' => '9999999999999999.000003', 'high' => '9999999999999999.000005']],
            1 => [['day' => '2026-11-01', 'low' => '9999999999999999.000001', 'high' => '9999999999999999.000001']],
            0 => [],
        ];
        self::assertSame([
            2 => [['x' => 295, 'bottom' => 40, 'top' => 8]],
            1 => [['x' => 5, 'bottom' => 72, 'top' => 72]],
        ], $block->plot(['series' => $series, 'from' => '2026-11-01']));
        self::assertSame([], $block->plot(['series' => [2 => []]]));
        self::assertSame('9999999999999999.000001', $block->amount($series[1][0]['low']));
        self::assertSame('59.00', $block->amount('59.000000'));
        self::assertSame('59.10', $block->amount('59.100000'));
        self::assertSame('—', $block->amount(null));
    }

    public function testConstantPriceUsesMidpointAndDateCalculationIsIndependentOfDst(): void
    {
        $block = (new \ReflectionClass(Compare::class))->newInstanceWithoutConstructor();
        self::assertSame([1 => [['x' => 295, 'bottom' => 40, 'top' => 40]]], $block->plot([
            'from' => '2026-03-15',
            'series' => [1 => [['day' => '2026-04-13', 'low' => '4.500000', 'high' => '4.500000']]],
        ]));
    }
}
