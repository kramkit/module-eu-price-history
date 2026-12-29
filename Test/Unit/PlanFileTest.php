<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit;

use KramKit\EuPriceHistory\Model\History;
use KramKit\EuPriceHistory\Model\PlanFile;
use KramKit\EuPriceHistory\Model\Review\Guidance;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;
use PHPUnit\Framework\TestCase;

final class PlanFileTest extends TestCase
{
    private const HEADER = "sku,start,offer,claim,country,currency,selection\n";
    private const START = '2026-11-27T09:00:00Z';

    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null) {
            unlink($this->file);
        }
    }

    public function testDryRunStreamsDecisionsAndContinuesPastInvalidRows(): void
    {
        $history = $this->createMock(History::class);
        $history->expects(self::never())->method('import');
        $history->expects(self::exactly(3))->method('check')->willReturnCallback(function (
            string $store,
            string $sku,
            string $start,
            string $offer,
            ?string $claim,
            array $policy,
            array $context,
            bool $diagnostics
        ): array {
            self::assertSame('example', $store);
            self::assertSame(self::START, $start);
            self::assertFalse($diagnostics);
            if ($sku === 'Kaffee, groß') {
                self::assertSame(['market' => 'DE', 'version' => '1'], $policy);
                self::assertSame('EUR', $context['currency']);
                self::assertSame('5=17*1', $context['selection']);
                self::assertSame('19', $offer);
                self::assertSame('33.50', $claim);
                return [
                    'status' => 'overstated', 'sku' => $sku, 'currency' => 'EUR', 'prior_price' => '24.9950',
                    'claimed_percent' => '33.50', 'percent_floor' => '23.98', 'intervals' => ['private evidence'],
                ];
            }
            if ($sku === 'INVALID-MARKET') {
                throw new LocalizedException(__('Select a supported destination.'));
            }
            self::assertSame([], $policy);
            self::assertSame('', $context['selection']);
            self::assertSame('', $claim);
            return [
                'status' => 'incomplete', 'sku' => $sku, 'currency' => 'EUR',
                'gap_from_utc' => '2026-11-24 12:00:00', 'gap_until_utc' => '2026-11-24 12:00:01',
            ];
        });
        $path = $this->csv(self::HEADER . implode("\n", [
            '"Kaffee, groß",' . self::START . ',19,33.50,DE,EUR,5=17*1',
            'MISSING-COLUMNS,' . self::START . ',9',
            'INVALID-MARKET,' . self::START . ',9,,XX,EUR,',
            'TEA,' . self::START . ',9,,,,',
        ]) . "\n");
        $records = [];
        $emit = static function (array $row) use (&$records): void {
            $records[] = $row;
        };
        $counts = (new PlanFile(new File(), $history, new Guidance()))->run('example', $path, $emit);

        self::assertSame(['overstated' => 1, 'invalid' => 2, 'incomplete' => 1], $counts);
        self::assertSame([2, 3, 4, 5], array_column($records, 'record'));
        self::assertSame('16.6216', $records[0]['price_ceiling_for_claim']);
        self::assertArrayNotHasKey('intervals', $records[0]);
        self::assertSame('Check the number of campaign columns.', $records[1]['reason']);
        self::assertSame('Select a supported destination.', $records[2]['reason']);
        self::assertSame('2026-11-24 12:00:01', $records[3]['gap_until_utc']);
    }

    public function testSplitAudiencesBeforeReadingHistoryAndRejectMalformedGroupIds(): void
    {
        $history = $this->createMock(History::class);
        $history->expects(self::never())->method('check');
        $history->expects(self::exactly(2))->method('planBatch')
            ->willReturnCallback(static function (string $store, array $plans): array {
                self::assertCount(2, $plans);
                self::assertCount(1, array_unique(array_column($plans, 'customer_group_id')));
                return array_map(static fn(array $row) => [
                    'status' => 'supported', 'sku' => $row['sku'],
                    'customer_group_id' => (int)$row['customer_group_id'],
                ], $plans);
            });
        $csv = trim(self::HEADER) . ",customer_group_id\n";
        foreach (['1', '2', '1', '2', '-1', '2x', '', '32000', '00'] as $group) {
            $csv .= 'TEA,' . self::START . ',75,,DE,EUR,,' . $group . "\n";
        }
        $rows = [];
        $result = (new PlanFile(new File(), $history, new Guidance()))->run(
            'example',
            $this->csv($csv),
            static function (array $row) use (&$rows): void {
                $rows[] = $row;
            }
        );
        self::assertSame(['supported' => 4, 'invalid' => 5], $result);
        self::assertSame([1, 2, 1, 2], array_column($rows, 'customer_group_id'));
        self::assertSame(range(2, 10), array_column($rows, 'record'));
    }

    public function testTenThousandPlansEachProduceARecordWithoutWrites(): void
    {
        $history = $this->createMock(History::class);
        $history->expects(self::never())->method('import');
        $history->expects(self::never())->method('check');
        $history->expects(self::exactly(100))->method('planBatch')
            ->willReturnCallback(static function (string $store, array $plans): array {
                self::assertSame('example', $store);
                self::assertCount(100, $plans);
                return array_map(static fn(array $row) => ['status' => 'supported', 'sku' => $row['sku']], $plans);
            });
        $path = $this->csv(self::HEADER . str_repeat('TEA,' . self::START . ",9,,,,\n", 10000));
        $lastRecord = 0;
        $emit = static function (array $row) use (&$lastRecord): void {
            $lastRecord = $row['record'];
        };
        $summary = (new PlanFile(new File(), $history, new Guidance()))->run('example', $path, $emit);

        self::assertSame(10001, $lastRecord);
        self::assertSame(['supported' => 10000], $summary);
    }

    public function testDenseBatchSplitsAndInvalidEncodingKeepsRecordOrder(): void
    {
        $history = $this->createMock(History::class);
        $history->expects(self::exactly(3))->method('planBatch')
            ->willReturnCallback(static function (string $store, array $plans): ?array {
                if (count($plans) > 2) {
                    return null;
                }
                return array_map(static fn(array $plan) => [
                    'status' => 'overstated', 'sku' => $plan['sku'], 'prior_price' => '0.5000',
                    'claimed_percent' => '33.33', 'from_utc' => '2026-10-28 09:00:00',
                    'until_utc' => '2026-11-27 09:00:00',
                    'evidence' => [
                        'from_utc' => '2026-10-01 00:00:00', 'until_utc' => '2026-11-28 00:00:00',
                        'source' => 'private',
                    ],
                ], $plans);
            });
        $history->expects(self::never())->method('check');
        $valid = ',2026-11-27T09:00:00Z,0.40,33.33,DE,EUR,' . "\n";
        $csv = $this->csv(self::HEADER . 'A' . $valid . "BAD\xC3" . $valid . 'B' . $valid
            . 'C' . $valid . 'D' . $valid);
        $rows = [];
        $counts = (new PlanFile(new File(), $history, new Guidance()))
            ->run('example', $csv, static function (array $row) use (&$rows): void {
                $rows[] = $row;
            });
        self::assertSame(['overstated' => 4, 'invalid' => 1], $counts);
        self::assertSame([2, 3, 4, 5, 6], array_column($rows, 'record'));
        self::assertSame(['A', '', 'B', 'C', 'D'], array_column($rows, 'sku'));
        self::assertTrue($rows[0]['price_target_unavailable']);
        self::assertArrayNotHasKey('price_ceiling_for_claim', $rows[0]);
        self::assertSame('2026-10-28 09:00:00', $rows[4]['reference_from_utc']);
        self::assertSame('2026-11-27 09:00:00', $rows[4]['reference_until_utc']);
        self::assertStringNotContainsString('private', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function testEmptyPlanIsRejected(): void
    {
        $history = $this->createMock(History::class);
        $history->expects(self::never())->method('check');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The plan contains no products.');

        (new PlanFile(new File(), $history, new Guidance()))->run('example', $this->csv(self::HEADER), static function (): void {
            self::fail('A header-only plan should not emit a decision.');
        });
    }

    private function csv(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'price-plan-');
        self::assertIsString($file);
        $this->file = $file;
        self::assertSame(strlen($contents), file_put_contents($file, $contents));
        return $file;
    }
}
