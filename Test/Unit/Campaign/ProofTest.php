<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Campaign;

use KramKit\EuPriceHistory\Model\Campaign\Proof;
use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Policy\Profiles;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use KramKit\EuPriceHistory\Model\Reduction;
use KramKit\EuPriceHistory\Model\Surface\PriceChart;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProofTest extends TestCase
{
    private Proof $proof;

    protected function setUp(): void
    {
        $input = new Input();
        $reduction = new Reduction($input);
        $this->proof = new Proof(
            new Rules($input, $reduction, new Profiles()),
            $reduction,
            $this->createStub(PriceChart::class)
        );
    }

    public function testReplayUsesTheArchivedEvidenceAndOriginalMarketReview(): void
    {
        $snapshot = $this->snapshot();
        $result = $this->proof->replay($this->record($snapshot));

        self::assertSame('supported', $result['status']);
        self::assertSame('2026-11-20 09:00:00', $result['from_utc']);
        self::assertSame('2026-11-27 09:00:00', $result['until_utc']);
        self::assertSame('80.0000', $result['prior_price']);
        self::assertSame('6.25', $result['percent_floor']);
        self::assertSame('new_goods_lowest', $result['policy_rule']);
        self::assertSame($snapshot['request']['policy']['approval'], $result['policy_approval']);
        self::assertSame($snapshot['decision']['intervals'][0], $result['evidence']);
    }

    public function testReplayRejectsAnEditedSnapshotWithTheOriginalDigest(): void
    {
        $record = $this->record($this->snapshot());
        $record['snapshot'] = str_replace('80.0000', '90.0000', $record['snapshot']);

        $this->expectException(LocalizedException::class);
        $this->proof->replay($record);
    }

    public static function invalidChanges(): iterable
    {
        yield 'future archive format' => [['format' => 99]];
        yield 'absent request' => [['request' => null]];
        yield 'absent intervals' => [['decision' => ['intervals' => null]]];
        yield 'corrupt policy type' => [['request' => ['policy' => false]]];
        yield 'different request money' => [['request' => ['offer' => '76']]];
        yield 'different reference money' => [['decision' => ['prior_price' => '81.0000']]];
        yield 'wrong reference money type' => [['decision' => ['prior_price' => 80]]];
    }

    #[DataProvider('invalidChanges')]
    public function testReplayRejectsInvalidOrInconsistentSnapshotsEvenWithMatchingDigest(array $changes): void
    {
        $record = $this->record(array_replace_recursive($this->snapshot(), $changes));

        $this->expectException(LocalizedException::class);
        $this->proof->replay($record);
    }

    private function record(array $snapshot): array
    {
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        return ['snapshot' => $json, 'fingerprint' => hash('sha256', $json), 'campaign_id' => '17'];
    }

    private function snapshot(): array
    {
        $first = '2026-11-20 09:00:00';
        $until = '2026-11-27 09:00:00';
        $approval = [
            'reviewer' => 'reviewer/17',
            'reviewed_at' => '2026-11-26T10:00:00Z',
            'reference' => 'merchant-audit/merchandising-17',
        ];
        $evidence = [
            'from_utc' => $first, 'until_utc' => $until, 'gross_price' => '80.0000', 'source' => 'ERP/17',
        ];
        return [
            'format' => 1,
            'request' => [
                'store' => 'example_pl',
                'sku' => 'TEA-01',
                'start' => '2026-11-27T09:00:00Z',
                'end' => '2027-01-26T09:00:00Z',
                'offer' => '75',
                'claim' => '6.25',
                'policy' => [
                    'market' => 'PL',
                    'version' => '1',
                    'exception' => 'new_goods',
                    'first_offered_at' => '2026-11-20T09:00:00Z',
                    'approval' => $approval,
                ],
            ],
            'decision' => [
                'product_id' => 17,
                'sku' => 'TEA-01',
                'currency' => 'PLN',
                'from_utc' => $first,
                'until_utc' => $until,
                'offer' => '75.0000',
                'claimed_percent' => '6.25',
                'prior_price' => '80.0000',
                'evidence' => $evidence,
                'status' => 'supported',
                'saving' => '5.0000',
                'percent_floor' => '6.25',
                'policy_market' => 'PL',
                'policy_version' => '1',
                'policy_timezone' => 'Europe/Warsaw',
                'policy_effective_from' => '2023-01-01',
                'policy_rule' => 'new_goods_lowest',
                'policy_sources' => (new Profiles())->find('PL', '1')['sources'],
                'policy_approval' => $approval,
                'interval_count' => 1,
                'intervals' => [$evidence],
            ],
        ];
    }
}
