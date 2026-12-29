<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Monitor;

use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\Capture\IndexStatus;
use KramKit\EuPriceHistory\Model\Monitor\Archive;
use KramKit\EuPriceHistory\Model\Monitor\Campaigns;
use KramKit\EuPriceHistory\Model\Monitor\Scanner;
use KramKit\EuPriceHistory\Model\Surface\Scope;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ScannerTest extends TestCase
{
    private const NOW = '2026-12-29 12:00:00';
    private const RECORD = [
        'website_id' => '2', 'sku' => 'Merchandise', 'selection' => '', 'live_sku' => 'Merchandise',
        'live_type' => 'simple', 'live_has_options' => '0', 'assigned_website' => '2',
        'approval_valid' => '1', 'approved_at' => '2026-12-27 12:00:00', 'country' => 'DE',
        'currency' => 'EUR', 'snapshot' => 'private-review-reference',
    ];
    private const PROJECTION = ['country' => 'DE', 'code' => 'PUBLIC_COUPON', 'offer' => '75.0000'];

    /** @var Campaigns&MockObject */
    private Campaigns $campaigns;

    /** @var IndexStatus&MockObject */
    private IndexStatus $indexes;

    /** @var QuoteVerifier&MockObject */
    private QuoteVerifier $quotes;

    /** @var Scope */
    private Scope $scope;

    /** @var Scanner */
    private Scanner $scanner;

    protected function setUp(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn('4');
        $store->method('getCode')->willReturn('example_de');
        $store->method('getWebsiteId')->willReturn('2');
        $store->method('isActive')->willReturn(true);

        $previousStore = $this->createStub(Store::class);
        $previousStore->method('getId')->willReturn('1');
        $manager = $this->createMock(StoreManagerInterface::class);
        $manager->method('getStore')->willReturn($previousStore);
        $changes = [];
        $manager->expects(self::exactly(2))->method('setCurrentStore')->willReturnCallback(
            static function (string $id) use (&$changes): void {
                $changes[] = $id;
                self::assertSame(count($changes) === 1 ? '4' : '1', $id);
            }
        );
        $repository = $this->createMock(StoreRepositoryInterface::class);
        $repository->expects(self::once())->method('get')->with('example_de')->willReturn($store);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        $config->method('getValue')->willReturn(TaxConfig::DISPLAY_TYPE_BOTH);
        $this->campaigns = $this->createMock(Campaigns::class);
        $archive = $this->createStub(Archive::class);
        $archive->method('inspect')->willReturn(['projection' => self::PROJECTION, 'code' => null]);
        $this->indexes = $this->createMock(IndexStatus::class);
        $this->quotes = $this->createMock(QuoteVerifier::class);
        $this->scope = $this->createStub(Scope::class);
        $this->scope->method('supports')->willReturn(true);
        $this->scanner = new Scanner(
            $repository,
            $manager,
            $this->campaigns,
            $archive,
            $this->scope,
            $this->indexes,
            $this->quotes,
            $config
        );
    }

    public function testPartialPageReportsOnlyTheAffectedIdAndSafeDiagnosticCode(): void
    {
        $this->campaigns->expects(self::once())->method('page')
            ->with(4, self::NOW, 2, null, '10')
            ->willReturn([
                'ids' => ['11', '18446744073709551614'], 'candidates' => 3, 'next' => '18446744073709551614',
            ]);
        $this->campaigns->expects(self::exactly(2))->method('read')->willReturn(self::RECORD);
        $this->indexes->expects(self::exactly(2))->method('ready')->willReturn(true);
        $this->scope->method('market')->willReturn('DE');
        $this->scope->method('currencyVerified')->willReturn(true);
        $this->scope->method('catalogGrossDisplay')
            ->willThrowException(new RuntimeException('Unexpected catalog check.'));
        $this->quotes->expects(self::exactly(2))->method('verify')->with(self::PROJECTION, 'example_de')
            ->willReturnOnConsecutiveCalls(QuoteVerifier::MATCHED, QuoteVerifier::AMOUNT_CHANGED);

        $report = $this->scanner->scan('example_de', self::NOW, 2, null, '10');
        self::assertFalse($report['complete']);
        self::assertSame(2, $report['scanned']);
        self::assertSame(3, $report['candidates_examined']);
        self::assertSame(1, $report['affected']);
        self::assertSame(0, $report['incomplete_campaigns']);
        self::assertSame('18446744073709551614', $report['next_after_id']);
        self::assertSame([
            ['campaign_id' => '18446744073709551614', 'codes' => [QuoteVerifier::AMOUNT_CHANGED]],
        ], $report['findings']);
        $json = json_encode($report, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('PUBLIC_COUPON', $json);
        self::assertStringNotContainsString('private-review-reference', $json);
    }

    public function testIndexHoldDoesNotMaskDeletionMarketOrCurrencyDrift(): void
    {
        $this->campaigns->expects(self::once())->method('page')
            ->with(4, self::NOW, 1, '11', null)
            ->willReturn(['ids' => ['11'], 'candidates' => 1, 'next' => null]);
        $this->campaigns->method('read')->willReturn(['live_sku' => null] + self::RECORD);
        $this->indexes->expects(self::once())->method('ready')->willReturn(false);
        $this->scope->method('market')->willReturn('PL');
        $this->scope->method('currencyVerified')->willReturn(false);
        $this->quotes->expects(self::never())->method('verify');

        $report = $this->scanner->scan('example_de', self::NOW, 1, '11', null);
        self::assertTrue($report['complete']);
        self::assertSame(0, $report['incomplete_campaigns']);
        self::assertSame([
            [
                'campaign_id' => '11',
                'codes' => ['product_missing', 'market_changed', 'currency_unavailable', 'index_hold'],
            ],
        ], $report['findings']);
    }

    public function testFailureDetailsStayPrivateAndMakeThePageIncomplete(): void
    {
        $this->campaigns->method('page')->willReturn(['ids' => ['11', '12'], 'candidates' => 2, 'next' => null]);
        $this->campaigns->expects(self::exactly(2))->method('read')->willReturnOnConsecutiveCalls(self::RECORD, false);
        $this->indexes->expects(self::exactly(2))->method('ready')->willReturnOnConsecutiveCalls(true, false);
        $this->scope->method('market')->willReturn('DE');
        $this->scope->method('currencyVerified')->willReturn(true);
        $this->quotes->expects(self::once())->method('verify')
            ->willThrowException(new RuntimeException('private-data'));

        $report = $this->scanner->scan('example_de', self::NOW, 2, null, null);
        self::assertFalse($report['complete']);
        self::assertSame(2, $report['incomplete_campaigns']);
        self::assertSame(['index_state_changed'], $report['errors']);
        self::assertSame([
            ['campaign_id' => '11', 'codes' => ['guest_quote_error']],
            ['campaign_id' => '12', 'codes' => ['campaign_changed_during_scan']],
        ], $report['findings']);
        self::assertStringNotContainsString('private-data', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testExplicitCampaignMustBeLive(): void
    {
        $this->campaigns->method('page')->willReturn(['ids' => [], 'candidates' => 1, 'next' => null]);
        $this->campaigns->expects(self::never())->method('read');
        $this->indexes->expects(self::never())->method('ready');
        $this->quotes->expects(self::never())->method('verify');

        $report = $this->scanner->scan('example_de', self::NOW, 1, '11', null);
        self::assertFalse($report['complete']);
        self::assertSame(0, $report['scanned']);
        self::assertSame(['campaign_not_live'], $report['errors']);
    }
}
