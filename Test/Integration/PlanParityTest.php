<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Integration;

use KramKit\EuPriceHistory\Model\Capture\Checkpoint;
use KramKit\EuPriceHistory\Model\Capture\Ledger as Automatic;
use KramKit\EuPriceHistory\Model\History;
use KramKit\EuPriceHistory\Model\Ledger;
use KramKit\EuPriceHistory\Model\PlanFile;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

/** Requires an isolated, small Magento Open Source fixture with the default website and no large product IDs. */
final class PlanParityTest extends TestCase
{
    private const START = '2026-11-27 09:00:00';
    private const FROM = '2026-10-28 09:00:00';

    public function testPlansPreserveScopeBoundariesCorrectionsAndDenseHistory(): void
    {
        if (getenv('KRAMKIT_TEST_PLAN_ROLLBACK') !== '1') {
            self::markTestSkipped('Run on an isolated Magento test catalog with a default EUR store.');
        }
        $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $history = $om->get(History::class);
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $table = $resource->getTableName(...);
        $productTable = $table('catalog_product_entity');
        self::assertLessThan(2047, (int)$db->fetchOne($db->select()->from($productTable, 'MAX(entity_id)')));
        self::assertSame(0, $db->getTransactionLevel());
        $csv = tempnam(sys_get_temp_dir(), 'plan-');
        self::assertIsString($csv);
        $db->beginTransaction();
        try {
            $context = ['store_id' => 1, 'website_id' => 1, 'currency' => 'EUR', 'country' => 'DE'];
            $lines = ['sku,start,offer,claim,country,currency,selection'];
            $plans = [];
            foreach (range(2047, 2052) as $id) {
                $sku = 'Alp-' . $id;
                $db->insert($productTable, [
                    'entity_id' => $id, 'sku' => $sku, 'attribute_set_id' => 4, 'type_id' => 'simple',
                ]);
                $db->insert($table('catalog_product_website'), ['product_id' => $id, 'website_id' => 1]);
                $plans[$id] = [
                    'sku' => $sku, 'start' => '2026-11-27T09:00:00Z', 'offer' => '75',
                    'claim' => '6.25', 'country' => 'DE', 'currency' => 'EUR', 'selection' => '',
                ];
                $lines[] = implode(',', $plans[$id]);
            }
            foreach ([0 => self::START, 1 => '2026-11-27 08:59:59'] as $block => $at) {
                $db->insertOnDuplicate($table(Checkpoint::TABLE), [
                    'store_id' => 1, 'block_id' => $block, 'verified_at' => $at, 'fingerprint' => null,
                ], ['verified_at', 'fingerprint']);
            }
            $auto = $context + [
                'from_utc' => self::FROM, 'until_utc' => '2026-11-27 08:59:30',
                'seen_at' => '2026-11-27 08:59:30', 'gross_price' => '80.0000',
                'source' => 'automatic/cron', 'is_open' => 1,
            ];
            foreach ([2047, 2048, 2049] as $id) {
                $db->insert($table(Automatic::INTERVALS), ['product_id' => $id, 'sku' => 'Alp-' . $id] + $auto);
            }
            $db->insert($table(Automatic::INTERVALS), [
                'product_id' => 2049, 'sku' => 'Alp-2049', 'from_utc' => '2026-11-01 09:00:00',
            ] + $auto);
            $manual = $context + [
                'product_id' => 2050, 'sku' => 'Alp-2050', 'from_utc' => '2026-10-01 00:00:00',
                'until_utc' => self::START, 'gross_price' => '100.0000', 'source' => 'ERP/regular',
                'imported_at' => self::START,
            ];
            $db->insert($table(Ledger::TABLE), $manual);
            $intervalId = $db->lastInsertId($table(Ledger::TABLE));
            foreach (['74.0000', '80.0000'] as $price) {
                $db->insert($table(Ledger::CORRECTION), [
                    'interval_id' => $intervalId, 'reviewer_id' => 1, 'created_at' => self::START,
                    'gross_price' => $price, 'source' => 'ERP/revision',
                ]);
            }
            $db->insert($table(Ledger::TABLE), [
                'from_utc' => self::START, 'until_utc' => '2026-11-28 09:00:00', 'gross_price' => '1.0000',
            ] + $manual);
            $db->insert($table(Ledger::TABLE), [
                'sku' => 'ALP-2051', 'product_id' => 2051, 'gross_price' => '1.0000',
            ] + $manual);
            $point = [
                'product_id' => 2048, 'sku' => 'Alp-2048', 'is_open' => 0, 'gross_price' => '60.0000',
                'from_utc' => self::START, 'until_utc' => self::START, 'seen_at' => '2026-11-27 08:59:59',
            ] + $auto;
            foreach ([
                [], ['gross_price' => '70.0000'], ['sku' => 'ALP-2048', 'gross_price' => '25.0000'],
                ['seen_at' => self::START, 'gross_price' => '24.0000'],
                ['country' => 'PL', 'gross_price' => '23.0000'],
                ['source' => 'import', 'gross_price' => '22.0000'],
                ['product_id' => 2047, 'sku' => 'Alp-2047'],
            ] as $change) {
                $db->insert($table(Automatic::INTERVALS), $change + $point);
            }
            $batch = $history->planBatch('default', $plans);
            self::assertSame('supported', $batch[2047]['status']);
            self::assertArrayNotHasKey('unconfirmed_price', $batch[2047]);
            self::assertSame('60.0000', $batch[2048]['unconfirmed_price']);
            self::assertSame('2026-11-27 08:59:59', $batch[2048]['unconfirmed_at_utc']);
            self::assertArrayNotHasKey('max_possible_percent', $batch[2048]);
            self::assertArrayNotHasKey('prior_price', $batch[2048]);
            self::assertSame('2026-11-27 08:59:59', $batch[2048]['gap_from_utc']);
            self::assertArrayNotHasKey('prior_price', $batch[2049]);
            self::assertSame('80.0000', $batch[2050]['prior_price']);
            self::assertArrayNotHasKey('prior_price', $batch[2051]);
            foreach ($plans as $id => $plan) {
                $one = $history->check(
                    'default', $plan['sku'], $plan['start'], '75', '6.25', ['market' => 'DE', 'version' => '1'],
                    $plan, false
                );
                foreach ([
                    'status', 'prior_price', 'percent_floor', 'gap_from_utc', 'gap_until_utc',
                    'unconfirmed_price', 'unconfirmed_at_utc',
                ] as $key) {
                    self::assertSame($one[$key] ?? null, $batch[$id][$key] ?? null, $id . ' ' . $key);
                }
            }

            $rows = [];
            $begin = strtotime(self::FROM . ' UTC');
            for ($i = 0; $i <= 4096; ++$i) {
                $rows[] = [
                    'product_id' => 2052, 'sku' => 'Alp-2052',
                    'from_utc' => gmdate('Y-m-d H:i:s', $begin + $i * 600),
                    'until_utc' => $i === 4096 ? self::START : gmdate('Y-m-d H:i:s', $begin + ($i + 1) * 600),
                    'gross_price' => $i === 4096 ? '80.0000' : '100.0000',
                ] + $manual;
            }
            foreach (array_chunk($rows, 500) as $group) {
                $db->insertMultiple($table(Ledger::TABLE), $group);
            }
            self::assertNull($history->planBatch('default', $plans));
            file_put_contents($csv, implode("\n", $lines) . "\n");
            $results = [];
            $om->get(PlanFile::class)->run('default', $csv, static function (array $row) use (&$results): void {
                $results[] = $row;
            });
            self::assertSame([2, 3, 4, 5, 6, 7], array_column($results, 'record'));
            self::assertSame('60.0000', $results[1]['unconfirmed_price']);
            self::assertSame('supported', $results[5]['status']);
            self::assertSame('80.0000', $results[5]['prior_price']);
        } finally {
            $db->rollBack();
            unlink($csv);
        }
        self::assertLessThan(2047, (int)$db->fetchOne($db->select()->from($productTable, 'MAX(entity_id)')));
    }
}
