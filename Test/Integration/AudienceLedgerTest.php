<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Integration;

use KramKit\EuPriceHistory\Model\Campaign\Records;
use KramKit\EuPriceHistory\Model\Capture\Ledger;
use KramKit\EuPriceHistory\Model\Catalog;
use KramKit\EuPriceHistory\Model\History;
use KramKit\EuPriceHistory\Model\Review\IndexReadings;
use KramKit\EuPriceHistory\Model\Review\Observations;
use KramKit\EuPriceHistory\Model\Migration\Importer;
use KramKit\EuPriceHistory\Model\PlanFile;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

/** Requires a disposable store with an enabled simple SKU, DE, EUR and customer groups 0, 1 and 2. */
final class AudienceLedgerTest extends TestCase
{
    public function testGroupImportPlanAndCorrectionStayInTheirOwnAudience(): void
    {
        $sku = getenv('KRAMKIT_TEST_GROUP_SKU');
        if (!$sku || getenv('KRAMKIT_TEST_GROUP_ROLLBACK') !== '1') {
            self::markTestSkipped('Use a disposable DE/EUR test store with an unused simple product.');
        }
        $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $migration = $om->get(Importer::class);
        $plans = $om->get(PlanFile::class);
        $history = $om->get(History::class);
        $csv = tempnam(sys_get_temp_dir(), 'prices-');
        self::assertIsString($csv);
        self::assertSame(0, $db->getTransactionLevel());
        $db->beginTransaction();
        try {
            $end = '2026-11-12T00:00:00Z';
            $header = 'store,sku,currency,from_utc,until_utc,gross_price,source,country,selection,customer_group_id';
            $lines = [$header];
            $schedule = ['sku,start,offer,claim,country,currency,selection,customer_group_id'];
            foreach ([0 => 120, 1 => 100, 2 => 80] as $group => $amount) {
                $lines[] = "default,$sku,EUR,2026-10-01T00:00:00Z,$end,$amount,ERP/test,DE,,$group";
                $schedule[] = "$sku,$end,75,,DE,EUR,,$group";
                $schedule[] = "$sku,$end,75,,DE,EUR,,$group";
            }
            file_put_contents($csv, implode("\n", $lines) . "\n");
            $before = $migration->run('default', $csv);
            self::assertSame(3, $before['scopes']);
            self::assertSame(3, $migration->run('default', $csv, true)['new_intervals']);
            self::assertSame(3, $migration->run('default', $csv, true)['unchanged']);
            $check = static function (int $group) use ($history, $sku, $end): array {
                return $history->check(
                    'default',
                    $sku,
                    $end,
                    '75',
                    null,
                    ['market' => 'DE', 'version' => '1'],
                    ['country' => 'DE', 'customer_group_id' => $group]
                );
            };
            $private = $check(2);
            self::assertSame('80.0000', $private['prior_price']);
            self::assertSame('6.25', $private['percent_floor']);
            self::assertSame(0, $private['index_samples']['count']);
            foreach ([0 => 30, 1 => 40, 2 => 50] as $group => $price) {
                $db->insert($resource->getTableName(History::SAMPLES), [
                    'product_id' => $private['product_id'], 'sku' => $sku, 'customer_group_id' => $group,
                    'store_id' => 1, 'website_id' => 1, 'currency' => 'EUR', 'indexed_price' => $price,
                    'observed_at' => '2026-11-01 09:00:00',
                ]);
            }
            foreach ([0 => 30, 1 => 40, 2 => 50] as $group => $price) {
                $samples = $check($group)['index_samples'];
                self::assertSame(1, $samples['count']);
                self::assertSame((float)$price, (float)$samples['lowest']);
            }
            self::assertSame('80.0000', $check(2)['prior_price']);
            $clock = $this->createStub(Ledger::class);
            $clock->method('now')->willReturn('2026-11-30 23:50:00');
            $readings = new Observations($om->get(Catalog::class), $clock, $resource);
            foreach ([
                ['2026-11-01 10:00:00', 'EUR', 67],
                ['2026-11-01 11:00:00', 'USD', 1],
                ['2026-10-31 23:59:59', 'EUR', 2],
                ['2026-11-30 23:50:01', 'EUR', 3],
                ['2026-11-30 23:50:00', 'EUR', 71],
            ] as [$at, $currency, $price]) {
                $db->insert($resource->getTableName(History::SAMPLES), [
                    'product_id' => $private['product_id'], 'sku' => $sku, 'customer_group_id' => 2,
                    'store_id' => 1, 'website_id' => 1, 'currency' => $currency, 'indexed_price' => $price,
                    'observed_at' => $at,
                ]);
            }
            $id = (int)$private['product_id'];
            $db->insert($resource->getTableName(History::SAMPLES), [
                'product_id' => $id, 'sku' => 'PREVIOUS-' . substr($sku, 0, 50), 'customer_group_id' => 2,
                'store_id' => 1, 'website_id' => 1, 'currency' => 'EUR', 'indexed_price' => 1,
                'observed_at' => '2026-11-29 23:01:00',
            ]);
            $batch = $om->get(IndexReadings::class)->history(
                $om->get(Catalog::class)->store('default'),
                [2, 1],
                [$id],
                '2026-11-01 00:00:00',
                '2026-11-30 23:50:00'
            );
            self::assertArrayNotHasKey(0, $batch);
            self::assertSame(3, (int)$batch[2][$id]['readings']);
            self::assertSame(50.0, (float)$batch[2][$id]['low']);
            self::assertSame(71.0, (float)$batch[2][$id]['high']);
            self::assertSame(71.0, (float)$batch[2][$id]['last_price']);
            self::assertSame('2026-11-30 23:50:00', $batch[2][$id]['last_at']);
            self::assertSame(40.0, (float)$batch[1][$id]['last_price']);
            $output = $readings->read('default', $sku, [2, 1]);
            self::assertSame('2026-11-01', $output['from']);
            self::assertSame([2, 1], array_keys($output['series']));
            $series = $output['series'][2];
            self::assertSame(['2026-11-30', '2026-11-01'], array_column($series, 'day'));
            self::assertSame([1, 2], array_map('intval', array_column($series, 'points')));
            self::assertSame([71.0, 50.0], array_map('floatval', array_column($series, 'low')));
            self::assertSame(67.0, (float)$series[1]['high']);
            self::assertSame(40.0, (float)$output['series'][1][0]['low']);
            self::assertSame([], $readings->read('default', $sku, []));
            $om->get(Records::class)->correct((int)$private['evidence']['interval_id'], 0, '90', 'ERP/recheck', 1);
            self::assertSame('90.0000', $check(2)['prior_price']);
            self::assertSame('100.0000', $check(1)['prior_price']);
            self::assertSame('120.0000', $check(0)['prior_price']);
            self::assertSame(3, $migration->run('default', $csv, true)['unchanged']);
            file_put_contents($csv, implode("\n", $schedule) . "\n");
            $rows = [];
            $plans->run('default', $csv, static function (array $row) use (&$rows): void {
                $rows[] = $row;
            });
            self::assertSame([0, 0, 1, 1, 2, 2], array_column($rows, 'customer_group_id'));
            self::assertSame(
                ['120.0000', '120.0000', '100.0000', '100.0000', '90.0000', '90.0000'],
                array_column($rows, 'prior_price')
            );
            $excluded = $resource->getTableName('customer_group_excluded_website');
            $db->insert($excluded, ['customer_group_id' => 2, 'website_id' => 1]);
            try {
                $check(2);
                self::fail('Excluded customer group returned a result.');
            } catch (LocalizedException $error) {
                self::assertStringContainsString('website', $error->getMessage());
            }
            self::assertSame('120.0000', $check(0)['prior_price']);
        } finally {
            $db->rollBack();
            unlink($csv);
        }
        self::assertSame(0, $db->getTransactionLevel());
    }
}
