<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use KramKit\EuPriceHistory\Model\Capture\GroupIndex;
use KramKit\EuPriceHistory\Model\Capture\IndexStatus;
use KramKit\EuPriceHistory\Model\Sampler;
use KramKit\EuPriceHistory\Plugin\Capture\PriceIndex;
use KramKit\EuPriceHistory\Plugin\Capture\Publication;
use Magento\Catalog\Model\Indexer\Product\Price;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ExecuteCommitCallbacks;
use Magento\Framework\Mview\View;
use Magento\Indexer\Model\Indexer;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class GroupIndexTest extends TestCase
{
    public function testScheduledPublicationUsesActualBatchesAfterViewStateAdvances(): void
    {
        $sampler = $this->createMock(Sampler::class);
        $version = 0;
        $sampler->expects(self::once())->method('observePublishedGroup')->willReturnCallback(
            static function (string $store, int $group, array $ids) use (&$version): void {
                self::assertSame(17, $version);
                self::assertSame(['default', 2, [10, 40, 65]], [$store, $group, array_values($ids)]);
            }
        );
        [$publication, $actions] = $this->plugins($this->observer($sampler));
        $view = $this->createStub(View::class);
        $view->method('getId')->willReturn(IndexStatus::PRICE);
        $price = $this->createStub(Price::class);
        $result = $publication->aroundUpdate($view, static function () use ($actions, $price, &$version): string {
            $actions->aroundExecute($price, static fn(array $ids) => $ids, [10, 40]);
            $actions->aroundExecute($price, static fn(array $ids) => $ids, ['40', 65]);
            $version = 17;
            return 'processed';
        });
        self::assertSame('processed', $result);
    }

    public function testFailedPublicationDiscardsBatchesAndFullNoOpDoesNotScan(): void
    {
        $sampler = $this->createMock(Sampler::class);
        $sampler->expects(self::once())->method('observePublishedGroup')->with('default', 2, null);
        [$publication, $actions] = $this->plugins($this->observer($sampler));
        $indexer = $this->createStub(Indexer::class);
        $indexer->method('getId')->willReturn(IndexStatus::PRICE);
        $price = $this->createStub(Price::class);
        $failure = new \RuntimeException('State save failed');
        try {
            $publication->aroundReindexList($indexer, static function (array $ids) use ($actions, $price, $failure) {
                $actions->aroundExecuteList($price, static fn(array $ids) => $ids, $ids);
                throw $failure;
            }, [80]);
            self::fail('The native failure must be preserved.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
        $publication->aroundReindexAll($indexer, static fn() => null);
        $publication->aroundReindexAll(
            $indexer,
            static fn() => $actions->aroundExecuteFull($price, static fn() => null)
        );
    }

    public function testOnlySelectedSignedInGroupsAreObservedAndOneFailureDoesNotAbortNativeResult(): void
    {
        $sampler = $this->createMock(Sampler::class);
        $seen = [];
        $sampler->expects(self::exactly(2))->method('observePublishedGroup')->willReturnCallback(
            static function (string $store, int $group, array $ids) use (&$seen): void {
                $seen[] = [$store, $group, array_values($ids)];
                if ($group === 1) {
                    throw new \RuntimeException('Unavailable group');
                }
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('error')->willThrowException(new \RuntimeException('Log failed'));
        $groups = $this->observer($sampler, '0,1,1,03,2', logger: $logger);
        self::assertSame('saved', $groups->action(static fn() => 'saved', [10]));
        self::assertSame([['default', 1, [10]], ['default', 2, [10]]], $seen);
    }

    public function testEmptySelectionAndUnsuccessfulActionDoNotSample(): void
    {
        $sampler = $this->createMock(Sampler::class);
        $sampler->expects(self::never())->method('observePublishedGroup');
        self::assertSame(1, $this->observer($sampler, '')->action(static fn() => 1, [10]));
        $this->expectException(\RuntimeException::class);
        $this->observer($sampler)->action(static fn() => throw new \RuntimeException('Native failure'), [10]);
    }

    public function testOutermostCommitTriggersCaptureAndRollbackDiscardsPendingCapture(): void
    {
        $level = 2;
        $db = $this->createStub(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturnCallback(static function () use (&$level) {
            return $level;
        });
        $commits = new ExecuteCommitCallbacks(new NullLogger());
        $sampler = $this->createMock(Sampler::class);
        $seen = [];
        $sampler->expects(self::once())->method('observePublishedGroup')->willReturnCallback(
            static function (string $store, int $group, array $ids) use (&$seen): void {
                $seen[] = [$store, $group, array_values($ids)];
            }
        );
        $groups = $this->observer($sampler, db: $db);
        try {
            $groups->action(static fn() => null, [10]);
            self::assertSame([], $seen);
            $level = 1;
            $commits->afterCommit($db, $db);
            self::assertSame([], $seen);
            $level = 0;
            $commits->afterCommit($db, $db);
            self::assertSame([['default', 2, [10]]], $seen);

            $level = 2;
            $groups->action(static fn() => null, [40]);
            $level = 1;
            $commits->afterRollBack($db, $db);
            $level = 0;
            $commits->afterCommit($db, $db);
        } finally {
            $commits->afterRollBack($db, $db);
        }
    }

    private function observer(
        Sampler $sampler,
        string $selection = '2',
        ?AdapterInterface $db = null,
        ?LoggerInterface $logger = null
    ): GroupIndex {
        $active = $this->createStub(Store::class);
        $active->method('getIsActive')->willReturn(true);
        $active->method('getId')->willReturn(1);
        $active->method('getCode')->willReturn('default');
        $disabled = $this->createStub(Store::class);
        $disabled->method('getIsActive')->willReturn(false);
        $disabled->method('getId')->willReturn(2);
        $disabled->method('getCode')->willReturn('inactive');
        $optedOut = $this->createStub(Store::class);
        $optedOut->method('getIsActive')->willReturn(true);
        $optedOut->method('getId')->willReturn(3);
        $optedOut->method('getCode')->willReturn('hourly_only');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([$active, $disabled, $optedOut]);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnMap([
            ['kramkit_eu_price_history/general/observe_reindex', 'store', 1, true],
            ['kramkit_eu_price_history/general/observe_reindex', 'store', 2, true],
            ['kramkit_eu_price_history/general/observe_reindex', 'store', 3, false],
        ]);
        $config->method('getValue')->willReturnMap([
            ['kramkit_eu_price_history/general/observe_groups', 'store', 1, $selection],
            ['kramkit_eu_price_history/general/observe_groups', 'store', 2, '2'],
            ['kramkit_eu_price_history/general/observe_groups', 'store', 3, '2'],
        ]);
        $resource = $this->createStub(ResourceConnection::class);
        if ($db === null) {
            $db = $this->createStub(AdapterInterface::class);
            $db->method('getTransactionLevel')->willReturn(0);
        }
        $resource->method('getConnection')->willReturn($db);
        return new GroupIndex($resource, $stores, $config, $sampler, $logger ?? new NullLogger());
    }

    private function plugins(GroupIndex $groups): array
    {
        $capture = $this->createStub(Coordinator::class);
        $capture->method('enabled')->willReturn(false);
        $capture->method('change')->willReturnCallback(static fn(callable $run) => $run());
        return [
            new Publication($capture, $this->createStub(IndexStatus::class), $groups),
            new PriceIndex($capture, $groups),
        ];
    }
}
