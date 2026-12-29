<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Capture;

use KramKit\EuPriceHistory\Model\Audience;
use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use KramKit\EuPriceHistory\Model\Capture\IndexStatus;
use KramKit\EuPriceHistory\Model\Capture\Ledger;
use KramKit\EuPriceHistory\Model\Capture\Recorder;
use KramKit\EuPriceHistory\Model\Catalog;
use KramKit\EuPriceHistory\Model\History;
use KramKit\EuPriceHistory\Model\Sampler;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;

class GroupSamplerTest extends TestCase
{
    private const STORE = ['website_id' => 2, 'store_id' => 3, 'currency' => 'EUR'];
    private const AT = '2026-11-28 09:10:11';
    private const ROW = ['product_id' => 457, 'sku' => 'TEA-42', 'indexed_price' => '80.000000'];

    public function testTargetedObservationUsesBoundedQueriesAndWritesOnlyChangedRows(): void
    {
        $db = $this->createMock(Mysql::class);
        $db->method('getTransactionLevel')->willReturn(0);
        $db->method('quoteIdentifier')->willReturnCallback(static fn(string $name): string => '`' . $name . '`');
        $db->method('quoteInto')->willReturnCallback(
            static function (string $sql, array|int|string|null $values): string {
                $quoted = $values === null ? '' : "'" . implode("','", (array)$values) . "'";
                return str_replace('?', $quoted, $sql);
            }
        );
        $renderer = $this->createStub(SelectRenderer::class);
        $renderer->method('render')->willReturnCallback(
            static fn(Select $query) => 'SELECT indexed_price FROM samples WHERE '
                . implode(' ', $query->getPart(Select::WHERE))
        );
        $db->method('select')->willReturnCallback(static fn() => new Select($db, $renderer));
        $queries = [];
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(
            static function (Select $query) use (&$queries): array {
                $conditions = implode(' ', $query->getPart(Select::WHERE));
                $queries[] = $conditions;
                self::assertStringContainsString('NOT (price_index.final_price <=> (SELECT', $conditions);
                self::assertStringContainsString('AS s FORCE INDEX (PRIMARY)', $conditions);
                self::assertStringContainsString("s.observed_at >= '2026-11-28 00:00:00'", $conditions);
                self::assertStringContainsString("s.customer_group_id = '4'", $conditions);
                self::assertStringNotContainsString('e.entity_id > ', $conditions);
                return count($queries) === 1 ? [self::ROW] : [];
            }
        );
        $db->expects(self::once())->method('insertOnDuplicate')->with(
            History::SAMPLES,
            [self::STORE + ['customer_group_id' => 4] + self::ROW + ['observed_at' => self::AT]],
            ['product_id']
        )->willReturn(1);

        $collection = $this->createMock(Collection::class);
        $collection->method('setStoreId')->willReturnSelf();
        $collection->expects(self::once())->method('addStoreFilter')->with(3)->willReturnSelf();
        $collection->expects(self::once())->method('addPriceData')->with(4, 2)->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('getSelect')->willReturn((new Select($db, $renderer))->from(['e' => 'products']));
        $collections = $this->createStub(CollectionFactory::class);
        $collections->method('create')->willReturn($collection);
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::once())->method('lock')->with('kramkit_eu_group_3_4', 0)->willReturn(true);
        $locks->expects(self::once())->method('unlock')->with('kramkit_eu_group_3_4')->willReturn(true);

        $this->sampler($db, $collections, $locks)->observePublishedGroup('default', 4, range(1, 501));

        self::assertStringContainsString("e.entity_id IN ('1','2'", $queries[0]);
        self::assertStringContainsString("'499','500')", $queries[0]);
        self::assertStringNotContainsString("'501'", $queries[0]);
        self::assertStringContainsString("e.entity_id IN ('501')", $queries[1]);
    }

    public function testUncommittedOrUnreadyIndexesNeverReadCatalogPrices(): void
    {
        $collections = $this->createMock(CollectionFactory::class);
        $collections->expects(self::never())->method('create');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::never())->method('lock');

        $db = $this->createStub(Mysql::class);
        $db->method('getTransactionLevel')->willReturn(2);
        $this->sampler($db, $collections, $locks)->observePublishedGroup('default', 4, [11]);

        $db = $this->createStub(Mysql::class);
        $db->method('getTransactionLevel')->willReturn(0);
        $this->sampler($db, $collections, $locks, ready: false)->observePublishedGroup('default', 4, [11]);
    }

    public function testUnavailableGroupsNeverReadCatalogPrices(): void
    {
        $db = $this->createStub(Mysql::class);
        $db->method('getTransactionLevel')->willReturn(0);
        $collections = $this->createMock(CollectionFactory::class);
        $collections->expects(self::never())->method('create');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::never())->method('lock');
        $this->expectException(LocalizedException::class);
        $this->sampler($db, $collections, $locks, allowed: false)->observePublishedGroup('default', 4, [11]);
    }

    private function sampler(
        Mysql $db,
        CollectionFactory $collections,
        LockManagerInterface $locks,
        bool $ready = true,
        bool $allowed = true
    ): Sampler {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn(History::SAMPLES);
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('store')->willReturnMap([['default', self::STORE]]);
        $ledger = $this->createStub(Ledger::class);
        $ledger->method('now')->willReturn(self::AT);
        $audience = $this->createStub(Audience::class);
        $audience->method('allowed')->willReturnMap([[2, 4, null, $allowed]]);
        $indexes = $this->createStub(IndexStatus::class);
        $indexes->method('ready')->willReturn($ready);
        return new Sampler(
            $resource,
            $catalog,
            $collections,
            $this->createStub(Coordinator::class),
            $this->createStub(Recorder::class),
            $ledger,
            $audience,
            $indexes,
            $locks
        );
    }
}
