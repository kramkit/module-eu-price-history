<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Review;

use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Reduction;
use KramKit\EuPriceHistory\Model\Review\Guidance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GuidanceTest extends TestCase
{
    private const WINDOW = ['from_utc' => '2026-11-01 00:00:00', 'until_utc' => '2026-12-01 00:00:00'];

    public static function prices(): iterable
    {
        yield 'ordinary percentage' => ['100.0000', '75', '30', '70.0000', '25.00'];
        yield 'round downward to four places' => ['19.9900', '18', '12.34', '17.5232', '9.95'];
        yield 'offer currently equals reference' => ['1.0000', '1', '10', '0.9000', null];
        yield 'full discount' => ['2.5000', '1', '100', '0.0000', '60.00'];
        yield 'decimal precision above JS safe integer' => [
            '9989999999999999.9999', '9000000000000000', '10',
            '8990999999999999.9999', '9.90',
        ];
    }

    #[DataProvider('prices')]
    public function testHighestProposedPriceCanBeCheckedAtTheRequestedClaim(
        string $prior,
        string $offer,
        string $claim,
        string $ceiling,
        ?string $currentClaim
    ): void {
        $reduction = new Reduction(new Input());
        $rows = [self::WINDOW + ['gross_price' => $prior, 'source' => 'imports/example']];
        $result = $reduction->assess(self::WINDOW, $rows, $offer, $claim);
        $guidance = (new Guidance())->alternatives($result);

        self::assertSame($ceiling, $guidance['price_ceiling']);
        self::assertSame($currentClaim, $guidance['current_claim']);
        self::assertSame('supported', $reduction->assess(self::WINDOW, $rows, $ceiling, $claim)['status']);
        self::assertNotSame(
            'supported',
            $reduction->assess(self::WINDOW, $rows, bcadd($ceiling, '0.0001', 4), $claim)['status']
        );
    }

    public function testUnderstatementCanBeFixedAtTheSamePrice(): void
    {
        $decision = (new Reduction(new Input()))->assess(
            self::WINDOW,
            [self::WINDOW + ['gross_price' => '100.0000']],
            '70',
            '25'
        );
        $guidance = (new Guidance())->alternatives($decision);

        self::assertSame('30.00', $guidance['current_claim']);
        self::assertNull($guidance['price_ceiling']);
    }

    public function testZeroAndTinyReferencesProvideNoFalsePriceCeiling(): void
    {
        $math = new Reduction(new Input());
        $advisor = new Guidance();
        $zero = $math->assess(self::WINDOW, [self::WINDOW + ['gross_price' => '0.0000']], '1', '5');
        $tiny = $math->assess(self::WINDOW, [self::WINDOW + ['gross_price' => '0.0001']], '0.0001', '5');

        self::assertSame('zero_reference', $advisor->alternatives($zero)['reason']);
        self::assertNull($advisor->alternatives($zero)['price_ceiling']);
        self::assertSame('precision', $advisor->alternatives($tiny)['reason']);
        self::assertNull($advisor->alternatives($tiny)['price_ceiling']);
    }

    public function testIncompleteAndUnresolvedPoliciesDoNotGiveOfferAdvice(): void
    {
        $advisor = new Guidance();
        foreach (['incomplete', 'policy_review', 'policy_exempt', 'supported'] as $status) {
            self::assertSame([], $advisor->alternatives([
                'status' => $status,
                'claimed_percent' => '30.00',
                'max_possible_percent' => '22.00',
            ]));
        }
        self::assertSame([], $advisor->alternatives(['status' => 'no_reduction', 'claimed_percent' => null]));
    }
}
