<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Review;

use KramKit\EuPriceHistory\Model\Audience;
use KramKit\EuPriceHistory\Model\Capture\IndexStatus;
use KramKit\EuPriceHistory\Model\Capture\Ledger;
use KramKit\EuPriceHistory\Model\Catalog;
use KramKit\EuPriceHistory\Model\Review\Coverage;
use KramKit\EuPriceHistory\Model\Review\IndexReadings;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class CoverageTest extends TestCase
{
    private const STORE = ['website_id' => 3, 'store_id' => 4, 'currency' => 'EUR'];
    private const NOW = '2026-12-29 12:30:00';

    private function product(int $id, string $sku, string $type = 'simple', int $options = 0): array
    {
        return ['product_id' => $id, 'sku' => $sku, 'type_id' => $type, 'has_options' => $options];
    }

    private function sample(string $sku, string $price, string $at = self::NOW): array
    {
        return ['sku' => $sku, 'last_price' => $price, 'last_at' => $at, 'readings' => '2',
            'low' => '1.000001', 'high' => '999999999.999999'];
    }

    private function service(Catalog $catalog, Audience $audience, IndexStatus $indexes, IndexReadings $readings): Coverage
    {
        $clock = $this->createStub(Ledger::class);
        $clock->method('now')->willReturn(self::NOW);
        return new Coverage($catalog, $audience, $indexes, $clock, $readings);
    }

    public function testStatusPrecedencePrecisionAndGroupIsolation(): void
    {
        $skus = ['missing', 'no-price', 'no-history', 'down', 'up', 'old', 'current'];
        $products = [];
        foreach (array_slice($skus, 1) as $i => $sku) {
            $products[$sku] = $this->product($i + 1, $sku);
        }
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('store')->with('default')->willReturn(self::STORE);
        $catalog->expects(self::once())->method('products')->with(self::STORE, $skus)->willReturn($products);
        $audience = $this->createMock(Audience::class);
        $audience->expects(self::exactly(2))->method('allowed')->willReturnCallback(
            static fn($website, $group) => $website === 3 && in_array($group, [0, 2], true)
        );
        $indexes = $this->createMock(IndexStatus::class);
        $indexes->expects(self::exactly(2))->method('ready')->willReturn(true);
        $readings = $this->createMock(IndexReadings::class);
        $readings->expects(self::never())->method('page');
        $readings->expects(self::exactly(2))->method('current')->willReturnCallback(
            static function ($store, $group, $ids): array {
                self::assertSame(self::STORE, $store);
                self::assertSame(range(1, 6), $ids);
                if ($group === 2) {
                    return [6 => ['sku' => 'current', 'price' => '8.000000']];
                }
                return [2 => ['sku' => 'no-history', 'price' => '2.000000'],
                    3 => ['sku' => 'down', 'price' => '999999999.999998'],
                    4 => ['sku' => 'up', 'price' => '0.000002'],
                    5 => ['sku' => 'old', 'price' => '5.000000'],
                    6 => ['sku' => 'current', 'price' => '6.000000']];
            }
        );
        $readings->expects(self::once())->method('history')
            ->with(self::STORE, [0, 2], range(1, 6), '2026-11-30 00:00:00', self::NOW)
            ->willReturn([0 => [3 => $this->sample('down', '999999999.999999', '2026-12-28 10:00:00'),
                4 => $this->sample('up', '0.000001', '2026-12-28 10:00:00'),
                5 => $this->sample('old', '5.000000', '2026-12-28 10:00:00'),
                6 => $this->sample('current', '6.000000')],
                2 => [6 => $this->sample('current', '9.000000')]]);
        $result = $this->service($catalog, $audience, $indexes, $readings)->inspect('default', ['0', 2, '2'], $skus);
        self::assertSame(['sku_unavailable', 'sku_unavailable', 'price_unavailable', 'price_unavailable',
            'no_readings', 'price_unavailable', 'decreased', 'price_unavailable', 'increased', 'price_unavailable',
            'not_seen_today', 'price_unavailable', 'current', 'decreased'], array_column($result['rows'], 'status'));
        self::assertSame(13, $result['attention']);
        self::assertSame(7, $result['products']);
        self::assertSame(2, $result['rows'][12]['readings']);
        self::assertSame('1.000001', $result['rows'][12]['low']);
        self::assertSame('999999999.999999', $result['rows'][12]['high']);
    }

    public function testRejectsInvalidInputsBeforeReadingCatalog(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('store');
        $service = $this->service($catalog, $this->createStub(Audience::class),
            $this->createStub(IndexStatus::class), $this->createStub(IndexReadings::class));
        foreach ([
            [[], [], '0'], [range(0, 6), [], '0'], [['01'], [], '0'], [[32000], [], '0'],
            [[4294967296], [], '0'], [[0], [], '01'], [[0], [], '-1'], [[0], [], '4294967296'],
            [[0], ['a'], '1'], [[0], array_fill(0, 101, 'a'), '0'], [[0], [''], '0'],
            [[0], [str_repeat('x', 65)], '0'], [[0], ["a\nb"], '0'], [[0], [123], '0'],
        ] as [$groups, $skus, $after]) {
            try {
                $service->inspect('default', $groups, $skus, $after);
                self::fail('Invalid input accepted');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testUnavailableGroupIsRejectedBeforeProductReads(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('store')->willReturn(self::STORE);
        $catalog->expects(self::never())->method('products');
        $audience = $this->createStub(Audience::class);
        $audience->method('allowed')->willReturn(false);
        $this->expectException(LocalizedException::class);
        $this->service($catalog, $audience, $this->createStub(IndexStatus::class),
            $this->createStub(IndexReadings::class))->inspect('default', [2], ['a']);
    }

    public function testExactSkuIdentityAndUnsupportedProducts(): void
    {
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('store')->willReturn(self::STORE);
        $catalog->method('products')->willReturn(['case' => $this->product(1, 'Case'),
            'config' => $this->product(2, 'config', 'configurable'),
            'options' => $this->product(3, 'options', 'simple', 1), 'good' => $this->product(4, 'good')]);
        $audience = $this->createStub(Audience::class);
        $audience->method('allowed')->willReturn(true);
        $indexes = $this->createStub(IndexStatus::class);
        $indexes->method('ready')->willReturn(true);
        $readings = $this->createMock(IndexReadings::class);
        $readings->expects(self::once())->method('current')->with(self::STORE, 0, [4])
            ->willReturn([4 => ['sku' => 'Good', 'price' => '10.000000']]);
        $readings->expects(self::once())->method('history')->willReturn([0 => [4 => $this->sample('Good', '10.000000')]]);
        $result = $this->service($catalog, $audience, $indexes, $readings)
            ->inspect('default', [0], ['case', 'config', 'options', 'good', 'good']);
        self::assertSame(['sku_unavailable', 'sku_unavailable', 'sku_unavailable', 'price_unavailable'],
            array_column($result['rows'], 'status'));
        self::assertNull($result['rows'][3]['last_price']);
        self::assertSame(4, $result['products']);
    }

    public function testIndexTransitionDiscardsCurrentPricesButRetainsHistory(): void
    {
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('store')->willReturn(self::STORE);
        $catalog->method('products')->willReturn(['a' => $this->product(1, 'a')]);
        $audience = $this->createStub(Audience::class);
        $audience->method('allowed')->willReturn(true);
        $indexes = $this->createMock(IndexStatus::class);
        $indexes->expects(self::exactly(2))->method('ready')->willReturn(true, false);
        $readings = $this->createMock(IndexReadings::class);
        $readings->expects(self::once())->method('current')->willReturn([1 => ['sku' => 'a', 'price' => '2.000000']]);
        $readings->expects(self::once())->method('history')->willReturn([0 => [1 => $this->sample('a', '1.000000')]]);
        $result = $this->service($catalog, $audience, $indexes, $readings)->inspect('default', [0], ['a']);
        self::assertFalse($result['indexes_ready']);
        self::assertSame('index_pending', $result['rows'][0]['status']);
        self::assertNull($result['rows'][0]['indexed_price']);
        self::assertSame('1.000000', $result['rows'][0]['last_price']);
    }

    public function testCatalogPageUsesSentinelAndCursorWithoutPerProductQueries(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('store')->willReturn(self::STORE);
        $catalog->expects(self::never())->method('products');
        $audience = $this->createStub(Audience::class);
        $audience->method('allowed')->willReturn(true);
        $indexes = $this->createStub(IndexStatus::class);
        $indexes->method('ready')->willReturn(false);
        $page = [];
        for ($i = 1; $i <= 101; $i++) {
            $page[] = $this->product($i, 'sku-' . $i);
        }
        $readings = $this->createMock(IndexReadings::class);
        $readings->expects(self::once())->method('page')->with(self::STORE, 4294967295, 100)->willReturn($page);
        $readings->expects(self::never())->method('current');
        $readings->expects(self::once())->method('history')
            ->with(self::STORE, [0], range(1, 100), '2026-11-30 00:00:00', self::NOW)->willReturn([]);
        $result = $this->service($catalog, $audience, $indexes, $readings)->inspect('default', [0], [], '4294967295');
        self::assertSame(100, $result['products']);
        self::assertSame(100, $result['next_after_id']);
        self::assertSame(['index_pending' => 100], $result['counts']);
        self::assertSame('sku-100', $result['rows'][99]['sku']);
    }
}
