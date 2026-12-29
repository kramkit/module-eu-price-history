<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Capture;

use KramKit\EuPriceHistory\Cron\Capture;
use KramKit\EuPriceHistory\Model\Sampler;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class GroupObservationTest extends TestCase
{
    public function testDisabledStoresAndUnselectedGroupsCauseNoWork(): void
    {
        $sampler = $this->createMock(Sampler::class);
        $sampler->expects(self::never())->method('observeGroup');
        $sampler->expects(self::never())->method('capture');
        $sampler->expects(self::never())->method('reconcile');
        $this->job($sampler, null, 0)->observeGroups();
    }

    public function testOneFailureDoesNotSkipOtherGroupsOrRunGuestCapture(): void
    {
        $sampler = $this->createMock(Sampler::class);
        $sampler->expects(self::never())->method('capture');
        $sampler->expects(self::never())->method('reconcile');
        $seen = [];
        $sampler->expects(self::exactly(2))->method('observeGroup')->willReturnCallback(
            static function (string $store, int $group) use (&$seen): array {
                $seen[] = [$store, $group];
                if ($group === 2) {
                    throw new \RuntimeException('Group unavailable');
                }
                return [];
            }
        );
        try {
            $this->job($sampler, '2,2,03,1', 2)->observeGroups();
            self::fail('The job must report a partial failure.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('observations failed', $error->getMessage());
        }
        self::assertSame([['default', 2], ['default', 1]], $seen);
    }

    private function job(Sampler $sampler, ?string $selection, int $errors): Capture
    {
        $disabled = $this->createStub(Store::class);
        $disabled->method('getIsActive')->willReturn(false);
        $active = $this->createStub(Store::class);
        $active->method('getIsActive')->willReturn(true);
        $active->method('getId')->willReturn(1);
        $active->method('getCode')->willReturn('default');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([$disabled, $active]);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('getValue')
            ->with('kramkit_eu_price_history/general/observe_groups', 'store', 1)->willReturn($selection);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($errors))->method('error');
        return new Capture($stores, $config, $sampler, $logger);
    }
}
