<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Monitor;

use KramKit\EuPriceHistory\Model\Monitor\Campaigns;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class CampaignsTest extends TestCase
{
    private const NOW = '2026-12-29 12:00:00';

    public function testLiveLimitKeepsTheNextCandidateAvailableAndIncludesTheExactStart(): void
    {
        $rows = [
            ['campaign_id' => 10, 'starts_at' => '2026-12-26 12:00:00', 'ends_at' => self::NOW],
            ['campaign_id' => 11, 'starts_at' => self::NOW, 'ends_at' => '2026-12-29 12:00:01'],
            ['campaign_id' => 12, 'starts_at' => self::NOW, 'ends_at' => '2026-12-29 12:01:00'],
        ];
        $campaigns = $this->campaigns($rows, 5);

        self::assertSame(
            ['ids' => ['11'], 'candidates' => 2, 'next' => '11'],
            $campaigns->page(3, self::NOW, 1, null, '9')
        );
    }

    public function testEmptyLivePageContinuesFromTheLastExaminedCandidateWhenBudgetIsReached(): void
    {
        $rows = [];
        foreach (range(1, 5) as $id) {
            $rows[] = ['campaign_id' => $id, 'starts_at' => '2027-01-01 10:00:00', 'ends_at' => '2027-02-01 10:00:00'];
        }
        $campaigns = $this->campaigns($rows, 5);

        self::assertSame(
            ['ids' => [], 'candidates' => 4, 'next' => '4'],
            $campaigns->page(3, self::NOW, 1, null, null)
        );
    }

    public function testExactCampaignFilterPreservesAnUnsignedIdLargerThanThePhpIntegerRange(): void
    {
        $id = '18446744073709551615';
        $campaigns = $this->campaigns(
            [['campaign_id' => $id, 'starts_at' => self::NOW, 'ends_at' => '2027-01-01 10:00:00']],
            2
        );

        self::assertSame(
            ['ids' => [$id], 'candidates' => 1, 'next' => null],
            $campaigns->page(3, self::NOW, 25, $id, null)
        );
    }

    private function campaigns(array $rows, int $candidateLimit): Campaigns
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->expects(self::once())->method('order')->with('c.campaign_id ASC')->willReturnSelf();
        $select->expects(self::once())->method('limit')->with($candidateLimit)->willReturnSelf();
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->expects(self::once())->method('fetchAll')->with($select)->willReturn($rows);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);

        return new Campaigns($resource);
    }
}
