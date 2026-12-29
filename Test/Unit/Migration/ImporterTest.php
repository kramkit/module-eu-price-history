<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Migration;

use KramKit\EuPriceHistory\Console\Migrate;
use KramKit\EuPriceHistory\Model\Audience;
use KramKit\EuPriceHistory\Model\Campaign\Records;
use KramKit\EuPriceHistory\Model\Catalog;
use KramKit\EuPriceHistory\Model\EvidenceFile;
use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Ledger;
use KramKit\EuPriceHistory\Model\Migration\Importer;
use KramKit\EuPriceHistory\Model\Selection;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ImporterTest extends TestCase
{
    private const HEADER = 'store,sku,currency,from_utc,until_utc,gross_price,source,country,selection';
    private const STORE = ['store_id' => 2, 'website_id' => 1, 'currency' => 'EUR'];
    private const FIRST = '2025-09-01T08:00:00Z';
    private const SECOND = '2025-09-07T08:00:00Z';
    private const THIRD = '2025-09-11T08:00:00Z';

    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null) {
            unlink($this->file);
        }
    }

    public function testPreviewAcceptsInterleavedRowsAndKeepsScopesSeparate(): void
    {
        [$importer, $db, $catalog, $ledger, $campaigns] = $this->services();
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('commit');
        $db->expects(self::never())->method('rollBack');
        $catalog->expects(self::once())->method('products')
            ->with(self::STORE, ['Kaffee, groß', 'KIT'])
            ->willReturn([
                'Kaffee, groß' => $this->product('Kaffee, groß', 4),
                'KIT' => $this->product('KIT', 1, 'bundle', 1),
            ]);
        $ledger->expects(self::never())->method('append');
        $ledger->expects(self::once())->method('migrationRows')
            ->willReturnCallback(function (array $store, array $groups, bool $lock) use ($ledger): array {
                self::assertSame(self::STORE, $store);
                self::assertFalse($lock);
                self::assertSame([1, 4, 4], array_column(array_column($groups, 'scope'), 'product_id'));
                self::assertSame('5=17*1,6=23*1', $groups[0]['scope']['selection']);
                self::assertSame([4, 2, 6], array_keys($groups[1]['rows']));
                self::assertSame('USD', $groups[2]['scope']['currency']);
                return [$ledger->scopeKey($groups[1]['scope']) => [$groups[1]['rows'][4]]];
            });
        $campaigns->expects(self::never())->method('invalidateMany');
        $path = $this->csv([
            $this->line('"Kaffee, groß"', self::SECOND, self::THIRD),
            $this->line('KIT', self::FIRST, self::THIRD, selection: '"5=17*1,6=23*1"'),
            $this->line('"Kaffee, groß"', self::FIRST, self::SECOND),
            $this->line('"Kaffee, groß"', self::FIRST, self::THIRD, currency: 'USD'),
            $this->line('"Kaffee, groß"', self::SECOND, self::THIRD, price: '8.5000'),
        ], "\r\n");

        $tester = new CommandTester(new Migrate($importer));
        self::assertSame(0, $tester->execute(['store' => 'example', 'file' => $path]));
        self::assertSame([
            'store' => 'example', 'mode' => 'preview', 'products' => 2, 'scopes' => 3,
            'records' => 5, 'new_intervals' => 3, 'unchanged' => 2,
        ], json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testApplyLocksProductsAndInvalidatesOnlyForNewIntervals(): void
    {
        [$importer, $db, $catalog, $ledger, $campaigns] = $this->services();
        $db->expects(self::once())->method('commit');
        $db->expects(self::never())->method('rollBack');
        $catalog->expects(self::exactly(2))->method('products')
            ->willReturnCallback(function (array $store, array $skus, bool $lock, array $ids): array {
                self::assertSame(self::STORE, $store);
                self::assertSame($lock ? [1, 4] : [], $ids);
                self::assertSame($lock ? [] : ['COFFEE', 'TEA'], $skus);
                return ['COFFEE' => $this->product('COFFEE', 4), 'TEA' => $this->product('TEA', 1)];
            });
        $ledger->expects(self::once())->method('migrationRows')
            ->willReturnCallback(static function (array $store, array $groups, bool $lock) use ($ledger): array {
                self::assertTrue($lock);
                self::assertSame('COFFEE', $groups[1]['scope']['sku']);
                return [$ledger->scopeKey($groups[1]['scope']) => [$groups[1]['rows'][2]]];
            });
        $ledger->expects(self::once())->method('append')
            ->willReturnCallback(static function (array $changes): void {
                self::assertSame(['TEA'], array_column(array_column($changes, 'scope'), 'sku'));
            });
        $campaigns->expects(self::once())->method('invalidateMany')
            ->willReturnCallback(static function (array $store, array $changes): void {
                self::assertSame(self::STORE, $store);
                self::assertSame(['TEA'], array_column(array_column($changes, 'scope'), 'sku'));
            });
        $path = $this->csv([$this->line('COFFEE'), $this->line('TEA')]);

        $tester = new CommandTester(new Migrate($importer));
        self::assertSame(0, $tester->execute(['store' => 'example', 'file' => $path, '--apply' => true]));
        self::assertSame([
            'store' => 'example', 'mode' => 'applied', 'products' => 2, 'scopes' => 2,
            'records' => 2, 'new_intervals' => 1, 'unchanged' => 1,
        ], json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testConflictInLaterBatchRollsBackEarlierWritesAndInvalidations(): void
    {
        [$importer, $db, $catalog, $ledger, $campaigns] = $this->services();
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::never())->method('commit');
        $db->expects(self::once())->method('rollBack');
        $this->stubProductBatches($catalog, 4);
        $ledger->expects(self::exactly(2))->method('migrationRows')
            ->willReturnCallback(static function (array $store, array $groups, bool $lock) use ($ledger): array {
                self::assertTrue($lock);
                if (count($groups) === 100) {
                    return [];
                }
                $scope = $groups[0]['scope'];
                $original = $groups[0]['rows'][102];
                $original['gross_price'] = '9.5000';
                return [$ledger->scopeKey($scope) => [$original]];
            });
        $ledger->expects(self::once())->method('append');
        $campaigns->expects(self::once())->method('invalidateMany');
        $rows = array_map(fn(int $id) => $this->line('P-' . $id), range(1, 101));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('CSV record 102. SKU "P-101" at 2025-09-01 08:00:00 UTC. Conflicts');
        $importer->run('example', $this->csv($rows), true);
    }

    public function testTenThousandDifferentSkusUseBoundedCatalogAndLedgerQueries(): void
    {
        [$importer, $db, $catalog, $ledger, $campaigns] = $this->services();
        $db->expects(self::once())->method('commit');
        $this->stubProductBatches($catalog, 100);
        $ledger->expects(self::never())->method('append');
        $ledger->expects(self::exactly(100))->method('migrationRows')->willReturn([]);
        $campaigns->expects(self::never())->method('invalidateMany');
        $rows = array_map(fn(int $id) => $this->line('P-' . $id), range(1, 10000));

        $report = $importer->run('example', $this->csv($rows));

        self::assertSame(10000, $report['products']);
        self::assertSame(10000, $report['new_intervals']);
    }

    #[DataProvider('invalidRows')]
    public function testInvalidRowsFailBeforeTheTransaction(string $row, string $error): void
    {
        [$importer, $db, $catalog, $ledger, $campaigns] = $this->services();
        $db->expects(self::never())->method('beginTransaction');
        $catalog->expects(self::never())->method('products');
        $ledger->expects(self::never())->method('append');
        $campaigns->expects(self::never())->method('invalidateMany');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('CSV record 3. ' . $error);
        $importer->run('example', $this->csv([$this->line('TEA'), $row]), true);
    }

    public static function invalidRows(): array
    {
        $offer = ',' . self::FIRST . ',' . self::SECOND . ',8.50,ERP/2025';
        return [
            'another storefront' => ['Example,TEA,EUR' . $offer . ',DE,', 'The store view must match'],
            'unclosed quote' => ['example,TEA,EUR' . $offer . ',DE,"', 'Supply nine CSV fields'],
            'unknown currency' => ['example,TEA,GBP' . $offer . ',DE,', 'SKU "TEA". Choose a currency'],
            'unknown market' => ['example,TEA,EUR' . $offer . ',GB,', 'SKU "TEA". Select a supported destination'],
            'malformed bundle' => ['example,KIT,EUR' . $offer . ',DE,05=17*1', 'SKU "KIT". Use option=selection'],
        ];
    }

    public function testInputConflictReportsOriginalRecordNumbersAfterSorting(): void
    {
        [$importer, $db, $catalog, $ledger, $campaigns] = $this->services();
        $catalog->expects(self::once())->method('products')->willReturn(['TEA' => $this->product('TEA', 1)]);
        $ledger->expects(self::once())->method('migrationRows')->willReturn([]);
        $ledger->expects(self::never())->method('append');
        $campaigns->expects(self::never())->method('invalidateMany');
        $db->expects(self::once())->method('rollBack');
        $rows = [$this->line('TEA', self::SECOND, self::THIRD), $this->line('TEA', self::FIRST, self::THIRD)];
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('CSV record 2. SKU "TEA" at 2025-09-07 08:00:00 UTC. Overlaps CSV record 3.');
        $importer->run('example', $this->csv($rows));
    }

    private function services(): array
    {
        $db = $this->createMock(AdapterInterface::class);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $catalog = $this->getMockBuilder(Catalog::class)
            ->setConstructorArgs([
                $this->createStub(StoreRepositoryInterface::class), $resource, new Selection(), new Audience($resource),
            ])
            ->onlyMethods(['store', 'currencies', 'products'])->getMock();
        $catalog->method('store')->with('example')->willReturn(self::STORE);
        $catalog->method('currencies')->with('example', 'EUR')->willReturn(['EUR', 'USD']);
        $ledger = $this->getMockBuilder(Ledger::class)->setConstructorArgs([$resource])
            ->onlyMethods(['migrationRows', 'append'])->getMock();
        $campaigns = $this->createMock(Records::class);
        $file = new EvidenceFile(new Input(), new File());
        return [new Importer($resource, $catalog, $file, $ledger, $campaigns), $db, $catalog, $ledger, $campaigns];
    }

    private function stubProductBatches(Catalog $catalog, int $queries): void
    {
        $catalog->expects(self::exactly($queries))->method('products')
            ->willReturnCallback(function (array $store, array $skus, bool $lock, array $ids): array {
                self::assertLessThanOrEqual(100, count($lock ? $ids : $skus));
                $products = [];
                foreach ($lock ? $ids : $skus as $key) {
                    $id = $lock ? $key : (int)substr($key, 2);
                    $sku = 'P-' . $id;
                    $products[$sku] = $this->product($sku, $id);
                }
                return $products;
            });
    }

    private function product(string $sku, int $id, string $type = 'simple', int $options = 0): array
    {
        return ['product_id' => $id, 'sku' => $sku, 'type_id' => $type, 'has_options' => $options];
    }

    private function line(
        string $sku,
        string $from = self::FIRST,
        string $until = self::SECOND,
        string $price = '8.50',
        string $currency = 'EUR',
        string $selection = ''
    ): string {
        return implode(',', ['example', $sku, $currency, $from, $until, $price, 'ERP/2025', 'DE', $selection]);
    }

    private function csv(array $rows, string $ending = "\n"): string
    {
        $file = tempnam(sys_get_temp_dir(), 'price-migration-');
        self::assertIsString($file);
        $this->file = $file;
        $content = implode($ending, [self::HEADER, ...$rows, '']);
        self::assertSame(strlen($content), file_put_contents($file, $content));
        return $file;
    }
}
