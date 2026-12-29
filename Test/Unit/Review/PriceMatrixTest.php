<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Review;

use InvalidArgumentException;
use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\Catalog;
use KramKit\EuPriceHistory\Model\Review\PriceMatrix;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PriceMatrixTest extends TestCase
{
    private const SCOPE = [
        'store_id' => 1, 'website_id' => 2, 'country' => 'DE', 'currency' => 'EUR',
        'product_id' => 3, 'sku' => 'ALPINE-1', 'selection' => '',
    ];
    private const COUPON = 'ALPINE-DEMO';

    public function testQuotesCompareEachDistinctQuantityAndCouponVariant(): void
    {
        $contexts = [];
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(2))->method('scope')->with('default', 'ALPINE-1', false, self::isArray())
            ->willReturnCallback(
                static function (string $store, string $sku, bool $lock, array $context) use (&$contexts): array {
                    $contexts[] = $context;
                    return self::SCOPE;
                }
            );
        $requests = [];
        $quotes = $this->createMock(QuoteVerifier::class);
        $quotes->expects(self::exactly(8))->method('measure')->willReturnCallback(
            static function (array $row, string $store, int $group, int $quantity) use (&$requests): array {
                self::assertSame('default', $store);
                self::assertSame(self::SCOPE, array_diff_key($row, ['code' => true]));
                $requests[] = [$group, $quantity, $row['code']];
                return [
                    'status' => 'matched',
                    'gross_price' => $row['code'] === '' ? '15.0000' : '10.0001',
                    'discount_amount' => $row['code'] === '' ? '0.0000' : '4.9999',
                    'rule_ids' => $row['code'] === '' ? [] : [7, 9],
                ];
            }
        );

        $rows = (new PriceMatrix($catalog, $quotes))->compare(
            'default',
            'ALPINE-1',
            '0,1,0',
            '1,3,1',
            'DE',
            '',
            self::COUPON
        );

        self::assertSame([
            ['customer_group_id' => 0, 'country' => 'DE', 'currency' => '', 'selection' => ''],
            ['customer_group_id' => 1, 'country' => 'DE', 'currency' => '', 'selection' => ''],
        ], $contexts);
        self::assertSame([
            [0, 1, ''], [0, 1, self::COUPON], [0, 3, ''], [0, 3, self::COUPON],
            [1, 1, ''], [1, 1, self::COUPON], [1, 3, ''], [1, 3, self::COUPON],
        ], $requests);
        self::assertSame([
            'customer_group_id' => 0, 'quantity' => 1, 'coupon_requested' => false, 'coupon_applied' => false,
            'currency' => 'EUR', 'gross_line_total' => '15.0000', 'gross_unit_price' => '15.0000',
            'discount_amount' => '0.0000', 'rule_ids' => [], 'status' => 'matched',
        ], $rows[0]);
        self::assertSame([
            'customer_group_id' => 1, 'quantity' => 3, 'coupon_requested' => true, 'coupon_applied' => true,
            'currency' => 'EUR', 'gross_line_total' => '10.0001', 'gross_unit_price' => '3.3334',
            'discount_amount' => '4.9999', 'rule_ids' => [7, 9], 'status' => 'matched',
        ], $rows[7]);
        self::assertStringNotContainsString(self::COUPON, json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function testFailedScopeAndCouponStillProduceRowsWithoutSensitiveDetails(): void
    {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::exactly(2))->method('scope')->willReturnCallback(
            static function (string $store, string $sku, bool $lock, array $context): array {
                self::assertSame('PLN', $context['currency']);
                if ($context['customer_group_id'] === 7) {
                    throw new LocalizedException(new Phrase('Internal customer data'));
                }
                return array_replace(self::SCOPE, ['currency' => $context['currency']]);
            }
        );
        $quotes = $this->createMock(QuoteVerifier::class);
        $quotes->expects(self::exactly(2))->method('measure')->willReturnCallback(static function (array $row): array {
            return $row['code'] !== ''
                ? ['status' => QuoteVerifier::COUPON_UNAVAILABLE, 'message' => self::COUPON]
                : ['status' => 'matched', 'gross_price' => '75.0000', 'discount_amount' => '0.0000', 'rule_ids' => []];
        });
        $rows = (new PriceMatrix($catalog, $quotes))->compare('default', 'ALPINE-1', '0,7', '1', 'DE', 'PLN', self::COUPON);

        self::assertSame(['matched', 'guest_coupon_unavailable', 'scope_unavailable', 'scope_unavailable'], array_column(
            $rows,
            'status'
        ));
        self::assertSame([false, true, false, true], array_column($rows, 'coupon_requested'));
        self::assertSame([false, false, false, false], array_column($rows, 'coupon_applied'));
        self::assertSame(['75.0000', null, null, null], array_column($rows, 'gross_line_total'));
        self::assertSame(['PLN', 'PLN', null, null], array_column($rows, 'currency'));
        $output = json_encode($rows, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::COUPON, $output);
        self::assertStringNotContainsString('Internal customer data', $output);
        self::assertStringNotContainsString('ALPINE-1', $output);
    }

    public function testUnexpectedQuoteFailuresReportOnlyStatusAndKeepMeasuring(): void
    {
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('scope')->willReturn(self::SCOPE);
        $quotes = $this->createMock(QuoteVerifier::class);
        $quotes->expects(self::exactly(3))->method('measure')->willReturnCallback(
            static function (array $row, string $store, int $group, int $quantity): array {
                self::assertSame('', $row['code']);
                if ($quantity === 1) {
                    throw new RuntimeException('Customer address');
                }
                return $quantity === 2
                    ? ['status' => 'Internal diagnostics']
                    : ['status' => 'matched', 'gross_price' => '75.0000', 'discount_amount' => '0.0000', 'rule_ids' => []];
            }
        );
        $rows = (new PriceMatrix($catalog, $quotes))->compare('default', 'ALPINE-1', '0', '1,2,3', 'DE');
        self::assertSame(['guest_quote_error', 'guest_quote_error', 'matched'], array_column($rows, 'status'));
        self::assertSame([null, null, '25.0000'], array_column($rows, 'gross_unit_price'));
    }

    #[DataProvider('invalidOptions')]
    public function testInvalidOptionsFailBeforeResolvingCatalogOrQuotes(
        string $groups,
        string $quantities,
        string $country = 'DE',
        ?string $code = null
    ): void {
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('scope');
        $quotes = $this->createMock(QuoteVerifier::class);
        $quotes->expects(self::never())->method('measure');
        $this->expectException(InvalidArgumentException::class);
        (new PriceMatrix($catalog, $quotes))->compare('default', 'ALPINE-1', $groups, $quantities, $country, '', $code);
    }

    public static function invalidOptions(): iterable
    {
        yield 'empty audience' => ['', '1'];
        yield 'implicit audience coercion' => ['01', '1'];
        yield 'audience sentinel' => ['32000', '1'];
        yield 'empty quantity' => ['0', '1,'];
        yield 'fractional quantity' => ['0', '1.0'];
        yield 'zero quantity' => ['0', '0'];
        yield 'oversized quantity' => ['0', '1001'];
        yield 'missing country' => ['0', '1', ''];
        yield 'unsupported country' => ['0', '1', 'US'];
        yield 'empty supplied coupon' => ['0', '1', 'DE', ''];
        yield 'oversized comparison including coupon variants' => ['0,1,2', '1,2,3,4,5,6,7,8,9', 'DE', self::COUPON];
    }
}
