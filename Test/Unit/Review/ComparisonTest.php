<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Review;

use InvalidArgumentException;
use KramKit\EuPriceHistory\Model\History;
use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Review\Comparison;
use KramKit\EuPriceHistory\Model\Review\Observations;
use KramKit\EuPriceHistory\Model\Review\PriceMatrix;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class ComparisonTest extends TestCase
{
    private const FORM = [
        'scope_code' => 'default', 'sku' => 'Jacket', 'country' => 'DE', 'currency' => 'USD',
        'start' => '2026-10-30T00:00:00Z', 'groups' => ['0', '2', '2'], 'quantities' => '1, 2, 1',
    ];

    private function quote(int $group, int $quantity, string $unit, bool $coupon = false): array
    {
        return [
            'customer_group_id' => $group, 'quantity' => $quantity, 'coupon_requested' => $coupon,
            'gross_unit_price' => $unit, 'currency' => 'USD', 'status' => 'matched',
        ];
    }

    public function testReadsEvidenceOncePerGroupAndOnlyForVerifiedSingleUnits(): void
    {
        $matrix = $this->createMock(PriceMatrix::class);
        $matrix->expects(self::once())->method('compare')
            ->with('default', 'Jacket', '0,2', '1,2', 'DE', 'USD', 'SENSITIVE')
            ->willReturn([
                $this->quote(0, 1, '84.0000'), ['status' => 'guest_coupon_unavailable'],
                $this->quote(0, 2, '75.0000'), $this->quote(2, 1, '60.0000'),
                $this->quote(2, 1, '54.0000', true),
            ]);
        $history = $this->createMock(History::class);
        $history->expects(self::exactly(2))->method('planBatch')->willReturnCallback(
            static function (string $store, array $plans): array {
                self::assertSame('default', $store);
                $groups = array_values(array_unique(array_column($plans, 'customer_group_id')));
                self::assertCount(1, $groups);
                self::assertSame(
                    $groups === [0] ? ['84.0000'] : ['60.0000', '54.0000'],
                    array_column($plans, 'offer')
                );
                self::assertStringNotContainsString('SENSITIVE', json_encode($plans));
                return array_map(static fn(array $p) => [
                    'prior_price' => $groups === [0] ? '120.0000' : '75.0000',
                    'status' => 'ready', 'evidence' => ['source' => 'internal'],
                ], $plans);
            }
        );
        $history->expects(self::never())->method('check');
        $observations = $this->createMock(Observations::class);
        $observations->expects(self::once())->method('read')->with('default', 'Jacket', [0, 2])
            ->willReturn(['currency' => 'EUR']);
        $result = (new Comparison($matrix, $history, new Input(), $observations))->run(self::FORM, 'SENSITIVE');
        self::assertSame(4, $result['matched']);
        self::assertSame('USD', $result['currency']);
        self::assertSame('EUR', $result['observations']['currency']);
        self::assertSame(['120.0000', '75.0000', '75.0000'], array_column(array_column(
            $result['rows'],
            'check'
        ), 'prior_price'));
        self::assertArrayNotHasKey('check', $result['rows'][1]);
        self::assertArrayNotHasKey('check', $result['rows'][2]);
        self::assertStringNotContainsString('SENSITIVE', json_encode($result));
        self::assertStringNotContainsString('internal', json_encode($result));
    }

    public function testDenseHistoryRetainsTheOriginalRowAndGroup(): void
    {
        $matrix = $this->createMock(PriceMatrix::class);
        $matrix->expects(self::once())->method('compare')->willReturn([['status' => 'scope_unavailable'], $this->quote(2, 1, '70')]);
        $history = $this->createMock(History::class);
        $history->expects(self::once())->method('planBatch')->willReturn(null);
        $history->expects(self::once())->method('check')
            ->with('default', 'Jacket', self::FORM['start'], '70', null, ['market' => 'DE', 'version' => '1'],
                self::callback(static fn($p) => $p['customer_group_id'] === 2 && $p['currency'] === 'USD'), false)
            ->willReturn(['status' => 'gap', 'gap_from_utc' => '2026-10-01']);
        $observations = $this->createMock(Observations::class);
        $observations->expects(self::once())->method('read')->with('default', 'Jacket', [2])->willReturn([]);
        $result = (new Comparison($matrix, $history, new Input(), $observations))->run(self::FORM, '');
        self::assertSame('2026-10-01', $result['rows'][1]['check']['gap_from_utc']);
        self::assertArrayNotHasKey('check', $result['rows'][0]);
    }

    public function testNoDateOrNoValidPriceDoesNotReadEvidence(): void
    {
        $matrix = $this->createMock(PriceMatrix::class);
        $matrix->expects(self::exactly(2))->method('compare')->with('default', 'Jacket', '0,2', '1,2', 'DE', 'USD', null)
            ->willReturn([$this->quote(2, 1, '70')], [['status' => 'scope_unavailable']]);
        $history = $this->createMock(History::class);
        $history->expects(self::never())->method('planBatch');
        $observations = $this->createMock(Observations::class);
        $observations->expects(self::once())->method('read')->with('default', 'Jacket', [2])->willReturn([]);
        $comparison = new Comparison($matrix, $history, new Input(), $observations);
        self::assertArrayNotHasKey('check', $comparison->run(['start' => ''] + self::FORM, '')['rows'][0]);
        self::assertSame(0, $comparison->run(self::FORM, '')['matched']);
    }

    public function testLimitsAndDateAreCheckedBeforeAnyQuotes(): void
    {
        $matrix = $this->createMock(PriceMatrix::class);
        $matrix->expects(self::never())->method('compare');
        $comparison = new Comparison(
            $matrix,
            $this->createStub(History::class),
            new Input(),
            $this->createStub(Observations::class)
        );
        foreach ([
            ['groups' => []], ['groups' => ['01']], ['groups' => [32000]], ['groups' => range(0, 6)],
            ['groups' => range(0, 4), 'quantities' => '1,2,3'], ['quantities' => '1,2,3,4,5'],
            ['start' => '2026-04-31T00:00:00Z'],
        ] as $change) {
            try {
                $comparison->run($change + self::FORM, 'SALE');
                self::fail('Invalid form accepted');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testInvalidQuoteRequestHasASafeMessage(): void
    {
        $matrix = $this->createMock(PriceMatrix::class);
        $matrix->expects(self::once())->method('compare')->willThrowException(new InvalidArgumentException('private'));
        $comparison = new Comparison(
            $matrix,
            $this->createStub(History::class),
            new Input(),
            $this->createStub(Observations::class)
        );
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Check the SKU');
        $comparison->run(self::FORM, '');
    }
}
