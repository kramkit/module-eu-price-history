<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Monitor;

use KramKit\EuPriceHistory\Model\Campaign\Proof;
use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Monitor\Archive;
use KramKit\EuPriceHistory\Model\Policy\Profiles;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use KramKit\EuPriceHistory\Model\Reduction;
use KramKit\EuPriceHistory\Model\Surface\PriceChart;
use PHPUnit\Framework\TestCase;

class ArchiveTest extends TestCase
{
    /** @var Archive */
    private Archive $archive;

    /** @var array */
    private array $decision;

    /** @var array */
    private array $request;

    /** @var array */
    private array $record;

    protected function setUp(): void
    {
        $input = new Input();
        $reduction = new Reduction($input);
        $rules = new Rules($input, $reduction, new Profiles());
        $proof = new Proof($rules, $reduction, $this->createStub(PriceChart::class));
        $this->archive = new Archive($proof, $rules, $input);
        $this->request = [
            'store' => 'example_pl', 'sku' => 'Herb-Ż', 'country' => 'PL', 'currency' => '', 'selection' => '',
            'start' => '2026-11-27T09:00:00Z', 'end' => '2027-01-26T09:00:00Z', 'code' => 'PUBLIC10', 'offer' => '75',
            'claim' => '6.25',
            'policy' => [
                'market' => 'PL', 'version' => '1', 'exception' => 'new_goods',
                'first_offered_at' => '2026-11-20T09:00:00Z',
                'approval' => [
                    'reviewer' => 'reviewer/17', 'reviewed_at' => '2026-11-26T10:00:00Z', 'reference' => 'archive/17',
                ],
            ],
        ];
        $window = $rules->window($this->request['start'], $this->request['policy']);
        $rows = [[
            'from_utc' => '2026-11-20 09:00:00', 'until_utc' => $window['until_utc'],
            'gross_price' => '80.0000', 'source' => 'ERP/17',
        ]];
        $scope = [
            'store_id' => 1, 'website_id' => 2, 'product_id' => 17, 'sku' => 'Herb-Ż',
            'country' => 'PL', 'currency' => 'PLN', 'selection' => '',
        ];
        $assessment = $reduction->assess($window, $rows, '75', '6.25');
        $this->decision = $scope + $rules->apply($assessment, $this->request['policy'], $rows) + [
            'interval_count' => 1, 'intervals' => $rows,
        ];
        $end = '2027-01-26 09:00:00';
        $display = $proof->projection($this->decision, $end, 'PUBLIC10', $window['until_utc']);
        $this->record = $scope + $this->snapshot($this->request, $this->decision) + [
            'window_start' => $window['from_utc'], 'starts_at' => $window['until_utc'], 'ends_at' => $end,
            'display_data' => json_encode(array_reverse($display, true), JSON_THROW_ON_ERROR),
        ];
    }

    public function testReplaysShortPolicyAndAcceptsAnImplicitOriginalCurrency(): void
    {
        $result = $this->archive->inspect($this->record);

        self::assertNull($result['code']);
        self::assertSame('PLN', $result['projection']['currency']);
        self::assertSame('new_goods_lowest', $result['projection']['rule']);
        self::assertSame('75.0000', $result['projection']['offer']);
        self::assertSame('PUBLIC10', $result['projection']['code']);
    }

    public function testUsesCanonicalQuoteWhenPublicProjectionIsEdited(): void
    {
        $record = $this->record;
        $record['display_data'] = str_replace('75.0000', '74.0000', $record['display_data']);
        $result = $this->archive->inspect($record);

        self::assertSame('display_projection_changed', $result['code']);
        self::assertSame('75.0000', $result['projection']['offer']);
    }

    public function testRejectsAnArchiveThatNoLongerMatchesItsPolicyOrScope(): void
    {
        $invalidPolicy = $this->request;
        $invalidPolicy['policy']['version'] = '2';
        $invalidScope = $this->decision;
        $invalidScope['store_id'] = 2;
        $cases = [
            array_replace($this->record, ['fingerprint' => str_repeat('0', 64)]),
            array_replace($this->record, $this->snapshot($invalidPolicy, $this->decision)),
            array_replace($this->record, $this->snapshot($this->request, $invalidScope)),
            array_replace($this->record, ['window_start' => '2026-11-20 09:00:00']),
        ];
        foreach ($cases as $record) {
            self::assertSame(
                ['projection' => null, 'code' => 'policy_archive_invalid'],
                $this->archive->inspect($record)
            );
        }
    }

    public function testReportsAnOversizedArchiveWithoutTryingToReplayIt(): void
    {
        $record = ['snapshot' => null] + $this->record;

        self::assertSame(['projection' => null, 'code' => 'archive_size_limit'], $this->archive->inspect($record));
    }

    private function snapshot(array $request, array $decision): array
    {
        $snapshot = json_encode(['format' => 1, 'request' => $request, 'decision' => $decision], JSON_THROW_ON_ERROR);
        return ['snapshot' => $snapshot, 'fingerprint' => hash('sha256', $snapshot)];
    }
}
