<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Integration;

use KramKit\EuPriceHistory\Model\Capture\Checkpoint;
use KramKit\EuPriceHistory\Model\Capture\Ledger;
use KramKit\EuPriceHistory\Model\Capture\Timeline;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

/** Exercise actual SQL and table prefixes inside a rolled-back transaction on a disposable installation. */
final class CaptureLedgerTest extends TestCase
{
    public function testRangeBoundariesPartialMutationsAndOutage(): void
    {
        if (getenv('KRAMKIT_TEST_CAPTURE_ROLLBACK') !== '1') {
            self::markTestSkipped('Use a disposable Magento database for the capture rollback test.');
        }
        $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $store = ['store_id' => 65534, 'website_id' => 1, 'country' => 'DE', 'currency' => 'EUR'];
        $ledger = $om->get(Ledger::class);
        $timeline = $om->get(Timeline::class);
        $tables = ['store', Ledger::INTERVALS, Checkpoint::TABLE];
        $isEmpty = static function () use ($tables, $db, $resource, $store): bool {
            foreach ($tables as $table) {
                $query = $db->select()->from($resource->getTableName($table), 'store_id')
                    ->where('store_id = ?', $store['store_id'])->limit(1);
                if ($db->fetchOne($query)) {
                    return false;
                }
            }
            return true;
        };
        self::assertTrue($isEmpty(), 'The synthetic store ID must be unused.');
        self::assertSame(0, $db->getTransactionLevel());
        $offers = [];
        foreach ([2046, 2047, 2048] as $id) {
            $offers[$id] = ['product_id' => $id, 'sku' => 'ITEM-' . $id, 'gross_price' => '75.0000'];
        }
        $first = array_slice($offers, 0, 2, true);
        $read = static fn(int $id) => $timeline->read(
            $store + $offers[$id],
            '2026-11-27 09:00:00',
            '2026-11-27 10:00:00'
        );
        $record = static fn(int $block, array $rows, string $time, ?array $targets = null) =>
            $ledger->reconcile($store, $block, $rows, '2026-11-27 ' . $time, 'cron', $targets);

        $db->beginTransaction();
        try {
            self::assertFalse($record(0, $first, '09:00:00'));
            self::assertFalse($record(1, [2048 => $offers[2048]], '09:00:00'));
            self::assertSame([], $read(2047));
            self::assertTrue($record(0, $first, '09:01:00'));
            self::assertSame('2026-11-27 09:01:00', $read(2047)[0]['until_utc']);
            self::assertSame([], $read(2048));
            self::assertFalse($record(0, [2047 => $offers[2047]], '09:01:05', [2047]));
            $ledger->close($store['store_id'], [2047]);
            self::assertSame('2026-11-27 09:01:05', $read(2047)[0]['until_utc']);
            self::assertSame('2026-11-27 09:01:00', $read(2046)[0]['until_utc']);

            self::assertFalse($record(0, $first, '09:02:00'));
            self::assertTrue($record(0, $first, '09:03:00'));
            self::assertCount(2, $read(2047));
            self::assertSame('2026-11-27 09:01:05', $read(2047)[0]['until_utc']);
            self::assertSame('2026-11-27 09:02:01', $read(2047)[1]['from_utc']);
            self::assertSame('2026-11-27 09:03:00', $read(2046)[0]['until_utc']);
            self::assertFalse($record(0, $first, '09:06:01'));
            self::assertTrue($record(0, $first, '09:07:00'));
            $rows = $read(2046);
            self::assertCount(2, $rows);
            self::assertSame('2026-11-27 09:03:00', $rows[0]['until_utc']);
            self::assertSame('2026-11-27 09:06:02', $rows[1]['from_utc']);
            self::assertFalse($record(0, [], '09:08:00'));
            self::assertSame('2026-11-27 09:07:00', $read(2046)[1]['until_utc']);
        } finally {
            $db->rollBack();
        }
        self::assertTrue($isEmpty());
    }
}
