<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Policy;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Reduction;
use Magento\Framework\Exception\LocalizedException;

/** Resolve the evidence window and assess a versioned national policy. */
class Rules
{
    private const UTC = 'Y-m-d H:i:s';
    private const ISO = 'Y-m-d\TH:i:s\Z';
    private const REFERENCES = [
        'recommended_retail_price' => 'Recommended retail price',
        'competitor_price' => 'Competitor price',
    ];

    /**
     * @param Input $input
     * @param Reduction $reduction
     * @param Profiles $profiles
     */
    public function __construct(
        private readonly Input $input,
        private readonly Reduction $reduction,
        private readonly Profiles $profiles
    ) {
    }

    /**
     * Get the half-open evidence query window. Exceptions can narrow the reference inside it.
     *
     * @param string $start
     * @param array $policy
     * @return array{from_utc: string, until_utc: string}
     */
    public function window(string $start, array $policy): array
    {
        return $policy === [] ? $this->reduction->window($start) : $this->resolve($start, $policy)['window'];
    }

    /**
     * Report the verified applicable reference, or hold the decision for market review.
     *
     * The ordered rows must include all evidence intersecting window().
     *
     * @param array $decision
     * @param array $policy
     * @param array[] $rows
     * @return array
     */
    public function apply(array $decision, array $policy, array $rows): array
    {
        if ($policy === []) {
            return $decision;
        }

        $start = $this->utc($decision['until_utc'])->format(self::ISO);
        $resolved = $this->resolve($start, $policy);
        $market = $resolved['market'];
        $profile = $resolved['profile'];
        $rule = $resolved['rule'];
        $window = $resolved['window'];
        $metadata = [
            'policy_market' => $market,
            'policy_version' => $resolved['version'],
            'policy_timezone' => $profile['timezone'] ?? null,
            'policy_effective_from' => $profile['effective_from'] ?? null,
            'policy_rule' => $rule,
            'policy_sources' => $profile['sources'] ?? [],
            'policy_approval' => $resolved['approval'],
        ];
        $offer = $decision['offer'];
        $claim = $decision['claimed_percent'];
        $base = $window + ['offer' => $offer, 'claimed_percent' => $claim] + $metadata;
        if (isset($resolved['reason'])) {
            return $this->review($base, $resolved['reason']);
        }

        if ($rule === 'new_goods_lowest') {
            $listed = $resolved['first_offered_at'];
            foreach ($rows as $row) {
                if ($row['from_utc'] < $listed) {
                    return $this->review($base, 'earlier_offer_evidence');
                }
            }
            $decision = $this->reduction->assess(['from_utc' => $listed] + $window, $rows, $offer, $claim);
        } elseif ($rule !== 'lowest_30_days') {
            $decision = $this->sequence($resolved, $base, $rows);
        } elseif ($decision['from_utc'] !== $window['from_utc']) {
            $decision = $this->reduction->assess($window, $rows, $offer, $claim);
        }

        if (isset($resolved['unit']) && $decision['status'] !== 'policy_review') {
            $unit = $resolved['unit'];
            $unit['offer'] = $this->unitPrice($offer, $unit['quantity']);
            if (isset($decision['prior_price'])) {
                $unit['prior_price'] = $this->unitPrice($decision['prior_price'], $unit['quantity']);
            }
            $decision['unit_prices'] = $unit;
        }
        if (isset($resolved['other_reference'], $decision['prior_price'])) {
            $decision['other_reference'] = $resolved['other_reference'];
        }

        return $decision + $metadata;
    }

    /**
     * Validate the policy and resolve its evidence bounds without inspecting price history.
     *
     * @param string $start
     * @param array $policy
     * @return array
     */
    private function resolve(string $start, array $policy): array
    {
        $this->requireKeys($policy, [
            'market', 'version', 'exception', 'approval', 'first_offered_at', 'sequence_started_at',
            'sequence_ends_at', 'perishable_basis', 'disclosure_reference', 'unit', 'other_reference',
        ]);
        $market = $this->field($policy, 'market');
        $version = $this->field($policy, 'version');
        $profile = $this->profiles->find($market, $version);
        $exception = array_key_exists('exception', $policy) ? $this->field($policy, 'exception') : null;
        $rule = $exception === null ? 'lowest_30_days' : $profile['exceptions'][$exception] ?? 'unverified';
        $window = $this->reduction->window($start);
        $until = $window['until_utc'];
        $approval = $this->approval($policy);
        $resolved = compact('market', 'version', 'profile', 'rule', 'window', 'approval') + [
            'first_offered_at' => $this->optionalTime($policy, 'first_offered_at'),
            'sequence_started_at' => $this->optionalTime($policy, 'sequence_started_at'),
            'sequence_ends_at' => $this->optionalTime($policy, 'sequence_ends_at'),
            'unit' => $this->unit($policy),
            'other_reference' => $this->otherReference($policy),
        ];
        if ($profile === null) {
            return $resolved + ['reason' => 'unknown_profile'];
        }
        $zone = new DateTimeZone($profile['timezone']);
        if ($this->utc($until)->setTimezone($zone)->format('Y-m-d') < $profile['effective_from']) {
            return $resolved + ['reason' => 'profile_not_effective'];
        }
        $resolved['window']['from_utc'] = $this->civilStart($until, $zone);
        if ($rule === 'unverified') {
            return $resolved + ['reason' => 'unverified_exception'];
        }
        if (($exception !== null || isset($resolved['unit']) || isset($resolved['other_reference']))
            && ($approval === null || $this->input->time($approval['reviewed_at']) > $until)
        ) {
            return $resolved + ['reason' => 'approval_required'];
        }
        if (isset($resolved['unit']) && !in_array($resolved['unit']['basis'], $profile['bases'], true)) {
            return $resolved + ['reason' => 'unsupported_unit_basis'];
        }
        return $this->exceptionWindow($resolved, $policy, $zone);
    }

    /**
     * Require meaningful dates and contextual evidence before activating an exception.
     *
     * @param array $resolved
     * @param array $policy
     * @param DateTimeZone $zone
     * @return array
     */
    private function exceptionWindow(array $resolved, array $policy, DateTimeZone $zone): array
    {
        $rule = $resolved['rule'];
        $window = $resolved['window'];
        $sequence = $resolved['sequence_started_at'];
        $ends = $resolved['sequence_ends_at'];
        $listed = $resolved['first_offered_at'];
        if (($listed !== null && $rule !== 'new_goods_lowest')
            || ($sequence !== null && in_array($rule, ['new_goods_lowest', 'lowest_30_days'], true))
            || ($ends !== null && !str_starts_with($rule, 'progressive_'))
            || ($rule !== 'perishable_exemption'
                && array_intersect(['perishable_basis', 'disclosure_reference'], array_keys($policy)))
        ) {
            return $resolved + ['reason' => 'unexpected_exception_evidence'];
        }
        if ($rule === 'lowest_30_days') {
            return $resolved;
        }
        if ($rule === 'new_goods_lowest') {
            return $listed !== null && $listed > $window['from_utc'] && $listed < $window['until_utc']
                ? $resolved : $resolved + ['reason' => 'first_offer_outside_short_window'];
        }
        if ($rule === 'perishable_exemption') {
            $basis = array_key_exists('perishable_basis', $policy) ? $this->field($policy, 'perishable_basis') : null;
            $market = $resolved['market'];
            $disclosure = array_key_exists('disclosure_reference', $policy)
                ? $this->field($policy, 'disclosure_reference') : null;
            if (($basis !== 'imminent_spoilage' && !($market === 'DE' && $basis === 'imminent_expiry'))
                || ($market === 'DE' && $disclosure === null)
                || ($sequence !== null && $sequence !== $window['until_utc'])
            ) {
                return $resolved + ['reason' => 'perishable_exemption_unverified'];
            }
            $sequence = $window['until_utc'];
        }
        $progressive = str_starts_with($rule, 'progressive_');
        if ($sequence === null || $sequence > $window['until_utc']
            || ($progressive && $sequence === $window['until_utc'])
            || $this->utc($sequence)->setTimezone($zone)->format('Y-m-d') < $resolved['profile']['effective_from']
            || ($rule === 'progressive_immediate' && $ends === null)
            || ($ends !== null && $ends <= $window['until_utc'])
        ) {
            return $resolved + ['reason' => 'invalid_sequence_period'];
        }
        $resolved['sequence_started_at'] = $sequence;
        $resolved['window']['from_utc'] = $progressive
            ? $this->civilStart($sequence, $zone)
            : $this->utc($sequence)->modify('-1 second')->format(self::UTC);

        return $resolved;
    }

    /**
     * Assess the original reference and verify that the proposed step continues the approved sequence.
     *
     * @param array $resolved
     * @param array $base
     * @param array[] $rows
     * @return array
     */
    private function sequence(array $resolved, array $base, array $rows): array
    {
        $rule = $resolved['rule'];
        $start = $resolved['sequence_started_at'];
        $offer = $base['offer'];
        $claim = $base['claimed_percent'];
        $base['policy_sequence_started_at'] = $start;
        $base['policy_sequence_ends_at'] = $resolved['sequence_ends_at'];
        $immediateWindow = [
            'from_utc' => $this->utc($start)->modify('-1 second')->format(self::UTC),
            'until_utc' => $start,
        ];
        $immediate = $this->reduction->assess($immediateWindow, $rows, $offer, $claim);
        if (!isset($immediate['prior_price'])) {
            return $this->review($base, 'sequence_reference_missing');
        }
        if ($rule === 'perishable_exemption') {
            if ($claim !== null || $immediate['status'] !== 'supported') {
                return $this->review($base, 'perishable_claim_requires_review');
            }
            return $base + ['status' => 'policy_exempt'];
        }

        $reference = $immediate;
        $initialLimit = $immediate['prior_price'];
        if (str_starts_with($rule, 'progressive_')) {
            $lowest = $this->reduction->assess(
                ['from_utc' => $base['from_utc'], 'until_utc' => $start],
                $rows,
                $offer,
                $claim
            );
            if (!isset($lowest['prior_price'])) {
                return $this->review($base, 'sequence_reference_missing');
            }
            $initialLimit = $lowest['prior_price'];
            if ($rule === 'progressive_lowest') {
                $reference = $lowest;
            } elseif (bccomp($reference['prior_price'], $initialLimit, 4) !== 0) {
                return $this->review($base, 'sequence_reference_conflicts_with_lowest');
            }
        }

        $issue = $this->verifySteps($rows, $start, $base['until_utc'], $initialLimit, $offer);
        if ($issue !== null) {
            return $this->review($base, $issue);
        }

        $base['policy_reference_from_utc'] = $reference['from_utc'];
        $base['policy_reference_until_utc'] = $reference['until_utc'];
        return $base + $reference;
    }

    /**
     * Accept contiguous price evidence, a real first decrease and a lower proposed step.
     *
     * @param array[] $rows
     * @param string $start
     * @param string $until
     * @param string $previous
     * @param string $offer
     * @return string|null
     */
    private function verifySteps(array $rows, string $start, string $until, string $previous, string $offer): ?string
    {
        $cursor = $start;
        foreach ($rows as $row) {
            if ($row['until_utc'] <= $start || $row['from_utc'] >= $until) {
                continue;
            }
            if ($row['from_utc'] !== $cursor) {
                return 'sequence_interrupted';
            }
            $comparison = bccomp($row['gross_price'], $previous, 4);
            if ($comparison > 0 || ($cursor === $start && $comparison === 0)) {
                return 'sequence_price_not_decreasing';
            }
            $cursor = min($until, $row['until_utc']);
            $previous = $row['gross_price'];
        }
        if ($cursor < $until) {
            return 'sequence_interrupted';
        }

        return bccomp($offer, $previous, 4) >= 0 ? 'sequence_price_not_decreasing' : null;
    }

    /**
     * Subtract local calendar days and resolve a repeated or skipped target wall time.
     *
     * @param string $end
     * @param DateTimeZone $zone
     * @return string
     */
    private function civilStart(string $end, DateTimeZone $zone): string
    {
        $local = $this->utc($end)->setTimezone($zone);
        $wall = $this->utc($local->format(self::UTC))->modify('-30 days')->getTimestamp();
        $transitions = $zone->getTransitions($wall - 86400, $wall + 86400);
        $offset = $transitions[0]['offset'];
        foreach (array_slice($transitions, 1) as $transition) {
            $candidate = $wall - $offset;
            if ($candidate < $transition['ts']) {
                return gmdate(self::UTC, $candidate);
            }
            $offset = $transition['offset'];
            if ($wall - $offset < $transition['ts']) {
                return gmdate(self::UTC, $transition['ts']);
            }
        }
        return gmdate(self::UTC, $wall - $offset);
    }

    /**
     * Validate the reviewer, timestamp and merchant evidence identifier.
     *
     * @param array $policy
     * @return array|null
     */
    private function approval(array $policy): ?array
    {
        if (!array_key_exists('approval', $policy)) {
            return null;
        }
        $approval = $this->record($policy, 'approval', ['reviewer', 'reviewed_at', 'reference']);
        $reviewed = $this->field($approval, 'reviewed_at');
        $this->input->time($reviewed);
        return [
            'reviewer' => $this->field($approval, 'reviewer'),
            'reviewed_at' => $reviewed,
            'reference' => $this->field($approval, 'reference'),
        ];
    }

    /**
     * Normalize the quantity of the selected measure in one package.
     *
     * @param array $policy
     * @return array|null
     */
    private function unit(array $policy): ?array
    {
        if (!array_key_exists('unit', $policy)) {
            return null;
        }
        $unit = $this->record($policy, 'unit', ['quantity', 'basis']);
        $quantity = $this->input->price($this->field($unit, 'quantity'));
        $basis = $this->field($unit, 'basis');
        if (bccomp($quantity, '0', 4) <= 0 || ($basis === 'item' && !str_ends_with($quantity, '.0000'))) {
            throw new LocalizedException(__('Use a positive package quantity and a whole number for item counts.'));
        }
        return ['basis' => $basis, 'quantity' => $quantity];
    }

    /**
     * Keep price comparison evidence separate from the reduction calculation.
     *
     * @param array $policy
     * @return array|null
     */
    private function otherReference(array $policy): ?array
    {
        if (!array_key_exists('other_reference', $policy)) {
            return null;
        }
        $reference = $this->record($policy, 'other_reference', ['kind', 'price', 'label', 'source']);
        $kind = $this->field($reference, 'kind');
        $label = self::REFERENCES[$kind] ?? null;
        if ($label === null
            || (array_key_exists('label', $reference) && $this->field($reference, 'label') !== $label)
        ) {
            throw new LocalizedException(__('Select a recognized comparison price and use its standard label.'));
        }
        return [
            'kind' => $kind,
            'price' => $this->input->price($this->field($reference, 'price')),
            'label' => $label,
            'source' => $this->field($reference, 'source'),
            'audit_only' => true,
        ];
    }

    /**
     * Require a structured value with recognized fields.
     *
     * @param array $policy
     * @param string $name
     * @param string[] $keys
     * @return array
     */
    private function record(array $policy, string $name, array $keys): array
    {
        $record = $policy[$name];
        if (!is_array($record)) {
            throw new LocalizedException(__('Enter a policy record for "%1".', $name));
        }
        $this->requireKeys($record, $keys);
        return $record;
    }

    /**
     * Reject misspelled or unknown policy fields.
     *
     * @param array $policy
     * @param string[] $keys
     * @return void
     */
    private function requireKeys(array $policy, array $keys): void
    {
        if (array_diff(array_keys($policy), $keys)) {
            throw new LocalizedException(__('Remove unrecognized policy fields.'));
        }
    }

    /**
     * Require a short, printable string.
     *
     * @param array $policy
     * @param string $name
     * @return string
     */
    private function field(array $policy, string $name): string
    {
        $value = $policy[$name] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen($value) > 255
            || !preg_match('/\A[^\p{C}]+\z/u', $value)
        ) {
            throw new LocalizedException(__('Enter a valid policy value for "%1".', $name));
        }
        return $value;
    }

    /**
     * Convert a supplied ISO UTC instant to the evidence ledger format.
     *
     * @param array $policy
     * @param string $name
     * @return string|null
     */
    private function optionalTime(array $policy, string $name): ?string
    {
        return array_key_exists($name, $policy) ? $this->input->time($this->field($policy, $name)) : null;
    }

    /**
     * Calculate a four-place unit price using half-up rounding.
     *
     * @param string $price
     * @param string $quantity
     * @return string
     */
    private function unitPrice(string $price, string $quantity): string
    {
        return bcadd(bcdiv($price, $quantity, 5), '0.00005', 4);
    }

    /**
     * Provide a review reason without a reduction reference or saving.
     *
     * @param array $base
     * @param string $reason
     * @return array
     */
    private function review(array $base, string $reason): array
    {
        return $base + ['status' => 'policy_review', 'policy_reason' => $reason];
    }

    /**
     * Interpret a canonical ledger timestamp in UTC.
     *
     * @param string $value
     * @return DateTimeImmutable
     */
    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
