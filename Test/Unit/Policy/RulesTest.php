<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Policy;

use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Policy\Profiles;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use KramKit\EuPriceHistory\Model\Reduction;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    private const START = '2026-11-27T09:00:00Z';
    private const UNTIL = '2026-11-27 09:00:00';
    private const FIRST_STEP = '2026-11-23 09:00:00';
    private const APPROVAL = [
        'reviewer' => 'reviewer/17',
        'reviewed_at' => '2026-11-26T10:00:00Z',
        'reference' => 'merchant-audit/merchandising-17',
    ];

    private Reduction $reduction;
    private Rules $rules;

    protected function setUp(): void
    {
        $input = new Input();
        $this->reduction = new Reduction($input);
        $this->rules = new Rules($input, $this->reduction, new Profiles());
    }

    public function testUnconfiguredPolicyPreservesTechnicalProfile(): void
    {
        $start = '2026-04-10T12:00:00Z';
        $window = $this->reduction->window($start);
        $rows = [$this->row('2026-03-01 00:00:00', '2026-05-01 00:00:00', '100')];
        self::assertSame($window, $this->rules->window($start, []));
        self::assertSame(
            $this->reduction->assess($window, $rows, '80', '20'),
            $this->assess([], $rows, '80', '20', $start)
        );
    }

    public static function civilWindows(): iterable
    {
        yield 'spring transition' => ['DE', '2026-04-10T12:00:00Z', '2026-03-11 13:00:00'];
        yield 'autumn transition' => ['PL', '2026-11-10T12:00:00Z', '2026-10-11 11:00:00'];
        yield 'first occurrence of repeated wall time' => ['FR', '2026-11-24T01:30:00Z', '2026-10-25 00:30:00'];
        yield 'first instant after skipped wall time' => ['DE', '2026-04-28T00:30:00Z', '2026-03-29 01:00:00'];
        yield 'leap year' => ['PL', '2024-03-20T12:30:00Z', '2024-02-19 12:30:00'];
    }

    #[DataProvider('civilWindows')]
    public function testCivilWindows(string $market, string $start, string $expected): void
    {
        $window = $this->rules->window($start, ['market' => $market, 'version' => '1']);
        self::assertSame($expected, $window['from_utc']);
        self::assertSame((new Input())->time($start), $window['until_utc']);
    }

    public function testLocalWindowFeedsTheActualLowestEvidence(): void
    {
        $rows = [
            $this->row('2026-10-11 10:00:00', '2026-10-11 11:15:00', '75'),
            $this->row('2026-10-11 11:15:00', '2026-11-10 12:00:00', '100'),
        ];
        $decision = $this->assess(['market' => 'PL', 'version' => '1'], $rows, '70', '30', '2026-11-10T12:00:00Z');
        self::assertSame('overstated', $decision['status']);
        self::assertSame('75.0000', $decision['prior_price']);
        self::assertSame('Europe/Warsaw', $decision['policy_timezone']);
        self::assertSame('6.66', $decision['percent_floor']);
    }

    public function testVersionsTakeEffectAtLocalMidnight(): void
    {
        $policy = ['market' => 'PL', 'version' => '1'];
        $rows = [$this->row('2022-11-10 00:00:00', '2023-01-01 00:00:00', '100')];
        $before = $this->assess($policy, $rows, '80', '20', '2022-12-31T22:59:59Z');
        self::assertSame('policy_review', $before['status']);
        self::assertSame('profile_not_effective', $before['policy_reason']);
        self::assertArrayNotHasKey('prior_price', $before);
        $on = $this->assess($policy, $rows, '80', '20', '2022-12-31T23:00:00Z');
        self::assertSame('supported', $on['status']);
        self::assertSame('2023-01-01', $on['policy_effective_from']);
        self::assertSame('1', $on['policy_version']);
        self::assertNotEmpty($on['policy_sources']);
    }

    public function testNewGoodsUseEvidenceSinceFirstPublicOffer(): void
    {
        $policy = $this->policy('PL', 'new_goods') + ['first_offered_at' => '2026-11-20T09:00:00Z'];
        $rows = [
            $this->row('2026-11-20 09:00:00', '2026-11-21 09:00:00', '80'),
            $this->row('2026-11-21 09:00:00', self::UNTIL, '100'),
        ];
        $decision = $this->assess($policy, $rows, '75', '6.25');
        self::assertSame('supported', $decision['status']);
        self::assertSame('2026-11-20 09:00:00', $decision['from_utc']);
        self::assertSame('80.0000', $decision['prior_price']);
        self::assertSame(self::APPROVAL, $decision['policy_approval']);
        self::assertSame($rows[0], $decision['evidence']);

        $gap = $this->assess($policy, [$rows[1]], '75');
        self::assertSame('incomplete', $gap['status']);
        self::assertSame('2026-11-20 09:00:00', $gap['gap_from_utc']);
        self::assertArrayNotHasKey('prior_price', $gap);

        $relisted = $this->assess($policy, [
            $this->row('2026-10-28 09:00:00', '2026-10-28 09:00:01', '50'),
            ...$rows,
        ], '75');
        self::assertSame('earlier_offer_evidence', $relisted['policy_reason']);
        self::assertArrayNotHasKey('max_possible_percent', $relisted);
    }

    public function testPolishPerishableUsesImmediatePriceBeforeFirstMarkdown(): void
    {
        $policy = $this->policy('PL', 'perishable') + ['sequence_started_at' => '2026-11-23T09:00:00Z'];
        $rows = [
            $this->row('2026-11-20 08:00:00', '2026-11-23 08:30:00', '45'),
            $this->row('2026-11-23 08:30:00', self::FIRST_STEP, '100'),
            $this->row(self::FIRST_STEP, self::UNTIL, '80'),
        ];
        $decision = $this->assess($policy, $rows, '70', '30');
        self::assertSame('supported', $decision['status']);
        self::assertSame('100.0000', $decision['prior_price']);
        self::assertSame('2026-11-23 08:59:59', $decision['policy_reference_from_utc']);
        self::assertSame(self::FIRST_STEP, $decision['policy_reference_until_utc']);

        $first = $this->policy('PL', 'perishable') + ['sequence_started_at' => self::START];
        $decision = $this->assess($first, [$rows[2]], '70', '12.50');
        self::assertSame('supported', $decision['status']);
        self::assertSame('80.0000', $decision['prior_price']);
    }

    public function testReviewedPerishableExemptionHasNoSavingOrReference(): void
    {
        $policy = $this->policy('DE', 'perishable') + [
            'perishable_basis' => 'imminent_expiry',
            'disclosure_reference' => 'label/expiry-disclosure-44',
            'unit' => ['quantity' => '0.5000', 'basis' => 'kg'],
        ];
        $rows = [$this->row('2026-11-25 00:00:00', self::UNTIL, '10')];
        $decision = $this->assess($policy, $rows, '4');
        self::assertSame('policy_exempt', $decision['status']);
        self::assertArrayNotHasKey('prior_price', $decision);
        self::assertArrayNotHasKey('percent_floor', $decision);
        self::assertSame('8.0000', $decision['unit_prices']['offer']);
        self::assertArrayNotHasKey('prior_price', $decision['unit_prices']);
        self::assertSame('perishable_claim_requires_review', $this->assess($policy, $rows, '4', '60')['policy_reason']);

        unset($policy['disclosure_reference']);
        self::assertSame('perishable_exemption_unverified', $this->assess($policy, $rows, '4')['policy_reason']);
        $policy['market'] = 'FR';
        self::assertSame('perishable_exemption_unverified', $this->assess($policy, $rows, '4')['policy_reason']);
        $policy['perishable_basis'] = 'imminent_spoilage';
        self::assertSame('policy_exempt', $this->assess($policy, $rows, '4')['status']);
    }

    public function testGermanProgressiveDiscountPinsOriginalLow(): void
    {
        $policy = $this->policy('DE', 'progressive') + ['sequence_started_at' => '2026-11-23T09:00:00Z'];
        $rows = $this->steps();
        $decision = $this->assess($policy, $rows, '72', '20');
        self::assertSame('supported', $decision['status']);
        self::assertSame('90.0000', $decision['prior_price']);
        self::assertSame($rows[0], $decision['evidence']);
        self::assertSame(self::FIRST_STEP, $decision['policy_reference_until_utc']);
        self::assertSame(self::UNTIL, $decision['until_utc']);

        self::assertSame('sequence_price_not_decreasing', $this->assess($policy, $rows, '80')['policy_reason']);
        self::assertSame('sequence_price_not_decreasing', $this->assess($policy, $rows, '81')['policy_reason']);

        $repeatedPrice = [
            ...array_slice($rows, 0, 2),
            $this->row(self::FIRST_STEP, '2026-11-26 00:00:00', '80'),
            $this->row('2026-11-26 00:00:00', self::UNTIL, '80'),
        ];
        self::assertSame('supported', $this->assess($policy, $repeatedPrice, '72', '20')['status']);
        $gap = $repeatedPrice;
        $gap[3]['from_utc'] = '2026-11-26 00:00:01';
        self::assertSame('sequence_interrupted', $this->assess($policy, $gap, '72')['policy_reason']);
        $rise = $repeatedPrice;
        $rise[3]['gross_price'] = '81.0000';
        self::assertSame('sequence_price_not_decreasing', $this->assess($policy, $rise, '72')['policy_reason']);
        $missing = $this->assess($policy, array_slice($rows, 1), '72');
        self::assertSame('sequence_reference_missing', $missing['policy_reason']);
    }

    public function testFrenchProgressiveRequiresDefinedPeriodAndCorroboratedOriginalPrice(): void
    {
        $policy = $this->policy('FR', 'progressive') + ['sequence_started_at' => '2026-11-23T09:00:00Z'];
        $rows = $this->steps();
        self::assertSame('invalid_sequence_period', $this->assess($policy, $rows, '72')['policy_reason']);
        $policy['sequence_ends_at'] = '2026-11-30T09:00:00Z';
        $conflict = $this->assess($policy, $rows, '72');
        self::assertSame('sequence_reference_conflicts_with_lowest', $conflict['policy_reason']);
        $rows[1]['gross_price'] = '90.0000';
        $decision = $this->assess($policy, $rows, '72', '20');
        self::assertSame('supported', $decision['status']);
        self::assertSame($rows[1], $decision['evidence']);
        self::assertSame('2026-11-30 09:00:00', $decision['policy_sequence_ends_at']);
        $policy['sequence_ends_at'] = self::START;
        self::assertSame('invalid_sequence_period', $this->assess($policy, $rows, '72')['policy_reason']);
    }

    public function testUnitPriceAndComparisonKeepStatutoryBasis(): void
    {
        $policy = [
            'market' => 'PL',
            'version' => '1',
            'approval' => self::APPROVAL,
            'unit' => ['basis' => 'item', 'quantity' => '3'],
            'other_reference' => [
                'kind' => 'recommended_retail_price',
                'price' => '16',
                'source' => 'manufacturer/RRP-17',
            ],
        ];
        $rows = [$this->row('2026-10-01 00:00:00', self::UNTIL, '10')];
        $decision = $this->assess($policy, $rows, '8', '50');
        self::assertSame('overstated', $decision['status']);
        self::assertSame('20.00', $decision['percent_floor']);
        self::assertSame('16.0000', $decision['other_reference']['price']);
        self::assertTrue($decision['other_reference']['audit_only']);
        self::assertSame([
            'basis' => 'item', 'quantity' => '3.0000', 'offer' => '2.6667', 'prior_price' => '3.3333',
        ], $decision['unit_prices']);

        $policy['market'] = 'DE';
        self::assertSame('unsupported_unit_basis', $this->assess($policy, $rows, '8')['policy_reason']);
    }

    public static function unverifiedPolicies(): iterable
    {
        yield 'unknown country' => [['market' => 'IE', 'version' => '1'], 'unknown_profile'];
        yield 'unknown version' => [['market' => 'DE', 'version' => '2'], 'unknown_profile'];
        yield 'unsupported new product rule' => [self::policy('DE', 'new_goods'), 'unverified_exception'];
        yield 'unsupported progressive rule' => [self::policy('PL', 'progressive'), 'unverified_exception'];
        yield 'missing reviewer' => [
            ['market' => 'PL', 'version' => '1', 'exception' => 'new_goods'], 'approval_required',
        ];
        yield 'no first-offer date' => [self::policy('PL', 'new_goods'), 'first_offer_outside_short_window'];
        yield '30-day listing' => [
            self::policy('PL', 'new_goods') + ['first_offered_at' => '2026-10-28T09:00:00Z'],
            'first_offer_outside_short_window',
        ];
        yield 'future first-offer date' => [
            self::policy('PL', 'new_goods') + ['first_offered_at' => '2026-11-28T09:00:00Z'],
            'first_offer_outside_short_window',
        ];
        yield 'not yet approved' => [array_replace_recursive(self::policy('PL', 'new_goods'), [
            'approval' => ['reviewed_at' => '2026-11-27T09:00:01Z'],
        ]), 'approval_required'];
        yield 'exception evidence on ordinary decision' => [
            ['market' => 'PL', 'version' => '1', 'first_offered_at' => self::START], 'unexpected_exception_evidence',
        ];
    }

    #[DataProvider('unverifiedPolicies')]
    public function testUnknownCasesNeverRetainAPositiveDecision(array $policy, string $reason): void
    {
        $rows = [$this->row('2026-10-01 00:00:00', self::UNTIL, '100')];
        $decision = $this->assess($policy, $rows, '75', '25');
        self::assertSame('policy_review', $decision['status']);
        self::assertSame($reason, $decision['policy_reason']);
        self::assertArrayNotHasKey('prior_price', $decision);
        self::assertArrayNotHasKey('percent_floor', $decision);
    }

    public static function invalidPolicies(): iterable
    {
        yield 'unexpected field' => [['time_zone' => 'Europe/Warsaw']];
        yield 'numeric version' => [['version' => 1]];
        yield 'non-UTC timestamp' => [['first_offered_at' => '2026-11-15T09:00:00+01:00']];
        yield 'invalid quantity' => [['unit' => ['quantity' => '0', 'basis' => 'kg']]];
        yield 'non-integer item quantity' => [['unit' => ['quantity' => '1.5', 'basis' => 'item']]];
        yield 'confusing comparison label' => [['other_reference' => [
            'kind' => 'competitor_price', 'label' => 'Previous price', 'price' => '100', 'source' => 'audit/18',
        ]]];
    }

    #[DataProvider('invalidPolicies')]
    public function testRejectMalformedValues(array $overrides): void
    {
        $this->expectException(LocalizedException::class);
        $this->rules->window(self::START, $overrides + ['market' => 'PL', 'version' => '1']);
    }

    private function assess(
        array $policy,
        array $rows,
        string $offer,
        ?string $claim = null,
        string $start = self::START
    ): array {
        $window = $this->rules->window($start, $policy);
        $rows = array_values(array_filter($rows, static fn(array $row): bool =>
            $row['from_utc'] < $window['until_utc'] && $row['until_utc'] > $window['from_utc']));
        $decision = $this->reduction->assess($window, $rows, $offer, $claim);
        return $this->rules->apply($decision, $policy, $rows);
    }

    private static function policy(string $market, string $exception): array
    {
        return ['market' => $market, 'version' => '1', 'exception' => $exception, 'approval' => self::APPROVAL];
    }

    private function row(string $from, string $until, string $price): array
    {
        return [
            'from_utc' => $from, 'until_utc' => $until, 'gross_price' => bcadd($price, '0', 4), 'source' => 'ERP/1',
        ];
    }

    private function steps(): array
    {
        return [
            $this->row('2026-10-01 00:00:00', '2026-11-10 00:00:00', '90'),
            $this->row('2026-11-10 00:00:00', self::FIRST_STEP, '100'),
            $this->row(self::FIRST_STEP, self::UNTIL, '80'),
        ];
    }
}
