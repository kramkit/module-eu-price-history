<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Capture;

use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\Capture\CartOffers;
use KramKit\EuPriceHistory\Model\Capture\CartRules;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CartOffersTest extends TestCase
{
    private const STORE = ['store_id' => 3, 'website_id' => 7, 'currency' => 'EUR', 'country' => 'DE'];
    private const OFFER = ['product_id' => 23, 'sku' => 'Zürich-01', 'gross_price' => '100.0000'];
    private const DATE = '2026-12-29';
    private const MEASUREMENT = [
        'status' => QuoteVerifier::MATCHED, 'gross_price' => '80.0000', 'discount_amount' => '20.0000', 'rule_ids' => [7],
    ];

    public function testRecordsTheNativePayableAmountWithAnAppliedRuleFromTheStack(): void
    {
        $quotes = $this->createMock(QuoteVerifier::class);
        $quotes->expects(self::once())->method('measure')->with(self::OFFER + [
            'currency' => 'EUR', 'country' => 'DE', 'code' => '', 'selection' => '',
        ], 'eu', 0, 1)->willReturn(self::MEASUREMENT);

        self::assertSame(
            [23 => array_replace(self::OFFER, ['gross_price' => '80.0000'])],
            $this->offers($quotes)->apply(self::STORE, [23 => self::OFFER], [7, 9], self::DATE)
        );
    }

    #[DataProvider('uncertainMeasurements')]
    public function testUnverifiedCartCannotContributeEvidence(array $result): void
    {
        $quotes = $this->createStub(QuoteVerifier::class);
        $quotes->method('measure')->willReturn($result);

        self::assertSame([], $this->offers($quotes)->apply(self::STORE, [23 => self::OFFER], [7], self::DATE));
    }

    public static function uncertainMeasurements(): iterable
    {
        yield 'quote failed' => [['status' => QuoteVerifier::QUOTE_ERROR]];
        yield 'rule attribution absent' => [array_replace(self::MEASUREMENT, ['rule_ids' => []])];
        yield 'unexpected rule applied' => [array_replace(self::MEASUREMENT, ['rule_ids' => [7, 9]])];
        yield 'no reduction in the payable amount' => [array_replace(self::MEASUREMENT, ['gross_price' => '100.0000'])];
        yield 'invalid negative total' => [array_replace(self::MEASUREMENT, ['gross_price' => '-1.0000'])];
        yield 'no native merchandise discount' => [array_replace(self::MEASUREMENT, ['discount_amount' => '0.0000'])];
    }

    public function testAlreadyFreeProductCanStillQualifyAtZero(): void
    {
        $quotes = $this->createStub(QuoteVerifier::class);
        $quotes->method('measure')->willReturn(array_replace(self::MEASUREMENT, [
            'gross_price' => '0.0000', 'discount_amount' => '0.0000', 'rule_ids' => [],
        ]));
        $offer = array_replace(self::OFFER, ['gross_price' => '0.0000']);

        self::assertSame([23 => $offer], $this->offers($quotes)->apply(self::STORE, [23 => $offer], [7], self::DATE));
    }

    public function testRuleDateRolloverDiscardsTheObservation(): void
    {
        $quotes = $this->createStub(QuoteVerifier::class);
        $quotes->method('measure')->willReturn(self::MEASUREMENT);
        $rules = $this->createStub(CartRules::class);
        $rules->method('date')->willReturnOnConsecutiveCalls(self::DATE, '2026-12-30');

        self::assertNull($this->offers($quotes, $rules)->apply(self::STORE, [23 => self::OFFER], [7], self::DATE));
    }

    private function offers(QuoteVerifier $quotes, ?CartRules $rules = null): CartOffers
    {
        $store = $this->createStub(Store::class);
        $store->method('getCode')->willReturn('eu');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(3)->willReturn($store);
        if ($rules === null) {
            $rules = $this->createStub(CartRules::class);
            $rules->method('date')->willReturn(self::DATE);
        }

        return new CartOffers($quotes, $stores, $rules);
    }
}
