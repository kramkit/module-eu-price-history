<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Migration;

use KramKit\EuPriceHistory\Model\Ledger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use PHPUnit\Framework\TestCase;

final class LedgerQueryTest extends TestCase
{
    public function testBatchedReadKeepsQuestionMarksInExactSkus(): void
    {
        $db = $this->createMock(Mysql::class);
        $db->method('select')->willReturn(new Select($db, $this->createStub(SelectRenderer::class)));
        $db->method('quoteIdentifier')->willReturnCallback(static fn(string $name): string => '`' . $name . '`');
        $db->method('quoteInto')->willReturnCallback(static function (string $sql, string|int $value): string {
            return str_replace('?', "'" . addslashes((string)$value) . "'", $sql);
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn('prefixed_kramkit_eu_price_interval');
        $scope = [
            'store_id' => 2, 'website_id' => 1, 'product_id' => 3, 'sku' => 'Tea?',
            'currency' => 'EUR', 'country' => 'DE', 'selection' => '',
        ];
        $interval = [
            'from_utc' => '2025-09-01 08:00:00', 'until_utc' => '2025-09-11 08:00:00',
            'gross_price' => '12.0000', 'source' => 'ERP/2025',
        ];
        $db->expects(self::once())->method('fetchAll')
            ->willReturnCallback(static function (Select $query) use ($scope, $interval): array {
                $conditions = implode(' ', $query->getPart(Select::WHERE));
                self::assertStringContainsString("CAST(sku AS BINARY) = 'Tea?'", $conditions);
                self::assertStringContainsString("until_utc > '2025-09-01 08:00:00'", $conditions);
                self::assertStringContainsString("from_utc < '2025-09-11 08:00:00'", $conditions);
                self::assertTrue($query->getPart(Select::FOR_UPDATE));
                return [$scope + $interval];
            });
        $ledger = new Ledger($resource);

        self::assertSame(
            [$ledger->scopeKey($scope) => [$interval]],
            $ledger->migrationRows($scope, [['scope' => $scope, 'rows' => [2 => $interval]]], true)
        );
    }
}
