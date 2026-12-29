<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Surface;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\EuPriceHistory\Model\Policy\Profiles;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/** Prepare a bounded public series from a complete standard decision. */
class PriceChart
{
    public const CONFIG_PATH = 'kramkit_eu_price_history/general/shopper_chart';
    public const LISTING_CONFIG_PATH = 'kramkit_eu_price_history/general/listing_chart';
    private const MAX_STEPS = 48;
    private const DATABASE_TIME = 'Y-m-d H:i:s';

    /**
     * @param ScopeConfigInterface $config
     * @param Profiles $profiles
     * @param Rules $rules
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly Profiles $profiles,
        private readonly Rules $rules
    ) {
    }

    /**
     * Resolve the opt-in for one public store view.
     *
     * @param int $storeId
     * @return bool
     */
    public function enabled(int $storeId): bool
    {
        return $storeId > 0 && $this->config->isSetFlag(self::CONFIG_PATH, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Require both storefront chart settings for the current store view.
     *
     * @param int $storeId
     * @return bool
     */
    public function listingEnabled(int $storeId): bool
    {
        return $this->enabled($storeId)
            && $this->config->isSetFlag(self::LISTING_CONFIG_PATH, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Identify the exact approved chart for a listing offer without publishing its periods.
     *
     * @param array $row
     * @return string|null
     */
    public function listingKey(array $row): ?string
    {
        if (empty($row['price_chart']['steps']) || ($row['rule'] ?? null) !== 'lowest_30_days'
            || ($row['selection'] ?? null) !== '' || ($row['code'] ?? null) !== '' || !empty($row['cart_discount'])
        ) {
            return null;
        }
        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }

    /**
     * Clip the verified intervals and merge adjacent equal prices without discarding changes.
     *
     * @param array $decision
     * @return array{timezone: string, steps: list<array{int, string}>}|null
     */
    public function project(array $decision): ?array
    {
        if (($decision['status'] ?? null) !== 'supported' || ($decision['policy_rule'] ?? null) !== 'lowest_30_days'
            || !is_array($decision['intervals'] ?? null)
        ) {
            return null;
        }
        $start = $this->timestamp($decision['from_utc'] ?? null);
        $end = $this->timestamp($decision['until_utc'] ?? null);
        $prior = $this->price($decision['prior_price'] ?? null);
        $market = $decision['policy_market'] ?? null;
        $version = $decision['policy_version'] ?? null;
        $profile = is_string($market) && is_string($version) ? $this->profiles->find($market, $version) : null;
        if ($start === null || $end === null || $start >= $end || $prior === null || $profile === null) {
            return null;
        }
        $window = $this->rules->window(gmdate('Y-m-d\TH:i:s\Z', $end), ['market' => $market, 'version' => $version]);
        if ($decision['from_utc'] !== $window['from_utc']) {
            return null;
        }

        $steps = [];
        $cursor = $start;
        $previous = null;
        $seenPrior = false;
        foreach ($decision['intervals'] as $row) {
            $from = $this->timestamp($row['from_utc'] ?? null);
            $until = $this->timestamp($row['until_utc'] ?? null);
            if ($from === null || $until === null || $from >= $until) {
                return null;
            }
            if ($until <= $start || $from >= $end) {
                continue;
            }
            $price = $this->price($row['gross_price'] ?? null);
            if ($price === null || max($from, $start) !== $cursor || bccomp($price, $prior, 4) < 0) {
                return null;
            }
            if ($price !== $previous) {
                if (count($steps) === self::MAX_STEPS) {
                    return null;
                }
                $steps[] = [$cursor, $price];
                $previous = $price;
            }
            $seenPrior = $seenPrior || $price === $prior;
            $cursor = min($until, $end);
        }
        return $cursor === $end && $seenPrior ? ['timezone' => $profile['timezone'], 'steps' => $steps] : null;
    }

    /**
     * Return only the supported public fields from the approved display record.
     *
     * @param array $row
     * @return array|null
     */
    public function display(array $row): ?array
    {
        $chart = $row['price_chart'] ?? null;
        if (!is_array($chart) || ($row['rule'] ?? null) !== 'lowest_30_days' || ($row['code'] ?? null) !== ''
            || !is_string($chart['timezone'] ?? null) || !is_array($chart['steps'] ?? null)
            || !array_is_list($chart['steps']) || !$chart['steps'] || count($chart['steps']) > self::MAX_STEPS
        ) {
            return null;
        }
        $start = $this->timestamp($row['from_utc'] ?? null);
        $end = $this->timestamp($row['until_utc'] ?? null);
        if ($start === null || $end === null || ($chart['steps'][0][0] ?? null) !== $start
            || !in_array($chart['timezone'], DateTimeZone::listIdentifiers(), true)
        ) {
            return null;
        }
        $previous = $start - 1;
        $steps = [];
        foreach ($chart['steps'] as $step) {
            if (!is_array($step) || !is_int($step[0] ?? null) || $step[0] <= $previous || $step[0] >= $end
                || ($price = $this->price($step[1] ?? null)) === null
            ) {
                return null;
            }
            $steps[] = [$step[0], $price];
            $previous = $step[0];
        }
        return ['timezone' => $chart['timezone'], 'steps' => $steps, 'ends' => $end];
    }

    /**
     * Read canonical UTC bounds from stored evidence.
     *
     * @param mixed $value
     * @return int|null
     */
    private function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value)
            || $value < '1001-01-01 00:00:00'
        ) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!' . self::DATABASE_TIME, $value, new DateTimeZone('UTC'));
        return $date && $date->format(self::DATABASE_TIME) === $value ? $date->getTimestamp() : null;
    }

    /**
     * Normalize four-place amounts so equal evidence prices share one step.
     *
     * @param mixed $value
     * @return string|null
     */
    private function price(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,4})?\z/', $value)
            ? bcadd($value, '0', 4) : null;
    }
}
