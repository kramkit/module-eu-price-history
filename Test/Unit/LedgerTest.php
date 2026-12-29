<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit;

use KramKit\EuPriceHistory\Model\Ledger;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

final class LedgerTest extends TestCase
{
    public function testManualEvidenceSplitsAutomaticSpansAndPreservesProvenance(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $ledger = new Ledger($resource);
        $manual = $this->row('03', '05', '80.0000', 'ERP/approved') + [
            'original' => ['gross_price' => '85.0000', 'source' => 'ERP/17'],
        ];
        $automatic = $this->row('01', '07', '100.0000', 'store/reconciled');

        self::assertSame([
            $this->row('01', '03', '100.0000', 'store/reconciled'),
            $manual,
            $this->row('05', '07', '100.0000', 'store/reconciled'),
        ], $ledger->overlay([$manual], [$automatic]));
    }

    public function testAdjacentTimesCreateNoDuplicatesAndMissingCoverageRemainsMissing(): void
    {
        $ledger = new Ledger($this->createStub(ResourceConnection::class));
        $manual = [
            $this->row('00', '01', '100.0000', 'ERP/1'),
            $this->row('02', '04', '90.0000', 'ERP/2'),
            $this->row('06', '07', '80.0000', 'ERP/3'),
        ];
        $automatic = [
            $this->row('01', '02', '95.0000', 'store/1'),
            $this->row('02', '04', '1.0000', 'store/2'),
            $this->row('04', '05', '85.0000', 'store/3'),
        ];

        self::assertSame($manual, $ledger->overlay($manual, []));
        self::assertSame($automatic, $ledger->overlay([], $automatic));
        self::assertSame([
            $manual[0], $automatic[0], $manual[1], $automatic[2], $manual[2],
        ], $ledger->overlay($manual, $automatic));
    }

    private function row(string $from, string $until, string $price, string $source): array
    {
        return [
            'from_utc' => "2026-11-26 12:00:$from",
            'until_utc' => "2026-11-26 12:00:$until",
            'gross_price' => $price,
            'source' => $source,
        ];
    }
}
