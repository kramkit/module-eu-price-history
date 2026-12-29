<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Review;

use InvalidArgumentException;
use KramKit\EuPriceHistory\Model\GroupId;
use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\Capture\ScopePolicy;
use KramKit\EuPriceHistory\Model\Catalog;
use Magento\Framework\Exception\LocalizedException;
use Throwable;

/** Compare unsaved single-line quotes at one destination. */
class PriceMatrix
{
    private const MAX_ROWS = 48;
    private const MAX_QUANTITY = 1000;
    private const SCOPE_UNAVAILABLE = 'scope_unavailable';
    private const QUOTE_FAILURES = [
        QuoteVerifier::CURRENCY_UNAVAILABLE,
        QuoteVerifier::COUPON_UNAVAILABLE,
        QuoteVerifier::QUOTE_UNAVAILABLE,
        QuoteVerifier::QUOTE_ERROR,
    ];

    /**
     * @param Catalog $catalog
     * @param QuoteVerifier $quotes
     */
    public function __construct(private readonly Catalog $catalog, private readonly QuoteVerifier $quotes)
    {
    }

    /**
     * Resolve each audience once and compare its requested quantities and coupon variants.
     *
     * @param string $store
     * @param string $sku
     * @param string $groups
     * @param string $quantities
     * @param string $country
     * @param string $currency
     * @param string|null $code
     * @return array[]
     */
    public function compare(
        string $store,
        string $sku,
        string $groups,
        string $quantities,
        string $country,
        string $currency = '',
        ?string $code = null
    ): array {
        if ($store === '' || $sku === '' || !in_array($country, ScopePolicy::MARKETS, true)
            || ($code !== null && ($code === '' || mb_strlen($code, 'UTF-8') > 255))
        ) {
            throw new InvalidArgumentException();
        }
        $groupIds = $this->groupIds($groups);
        $units = $this->quantities($quantities);
        $codes = $code === null ? [''] : ['', $code];
        if (count($groupIds) * count($units) * count($codes) > self::MAX_ROWS) {
            throw new InvalidArgumentException();
        }

        $rows = [];
        $context = ['country' => $country, 'currency' => $currency, 'selection' => ''];
        foreach ($groupIds as $group) {
            try {
                $scope = $this->catalog->scope($store, $sku, false, ['customer_group_id' => $group] + $context);
            } catch (LocalizedException) {
                $scope = null;
            }
            foreach ($units as $quantity) {
                foreach ($codes as $coupon) {
                    $rows[] = $this->row($scope, $store, $group, $quantity, $coupon);
                }
            }
        }
        return $rows;
    }

    /**
     * Parse distinct canonical Magento group IDs in request order.
     *
     * @param string $list
     * @return int[]
     */
    private function groupIds(string $list): array
    {
        try {
            $values = explode(',', $list, self::MAX_ROWS + 1);
            return array_unique(array_map(static fn(string $value) => (new GroupId($value))->value, $values));
        } catch (LocalizedException) {
            throw new InvalidArgumentException();
        }
    }

    /**
     * Parse distinct positive whole-unit quantities in request order.
     *
     * @param string $list
     * @return int[]
     */
    private function quantities(string $list): array
    {
        $values = [];
        foreach (explode(',', $list, self::MAX_ROWS + 1) as $entry) {
            if (!preg_match('/\A[1-9][0-9]{0,3}\z/', $entry) || (int)$entry > self::MAX_QUANTITY) {
                throw new InvalidArgumentException();
            }
            $values[] = (int)$entry;
        }
        return array_unique($values);
    }

    /**
     * Report only quote amounts, numeric rule IDs and stable status codes.
     *
     * @param array|null $scope
     * @param string $store
     * @param int $group
     * @param int $quantity
     * @param string $coupon
     * @return array
     */
    private function row(?array $scope, string $store, int $group, int $quantity, string $coupon): array
    {
        $row = [
            'customer_group_id' => $group,
            'quantity' => $quantity,
            'coupon_requested' => $coupon !== '',
            'coupon_applied' => false,
            'currency' => $scope['currency'] ?? null,
            'gross_line_total' => null,
            'gross_unit_price' => null,
            'discount_amount' => null,
            'rule_ids' => [],
        ];
        if ($scope === null) {
            return $row + ['status' => self::SCOPE_UNAVAILABLE];
        }
        try {
            $measurement = $this->quotes->measure(['code' => $coupon] + $scope, $store, $group, $quantity);
        } catch (Throwable) {
            $measurement = ['status' => QuoteVerifier::QUOTE_ERROR];
        }
        $status = $measurement['status'] ?? '';
        if (in_array($status, self::QUOTE_FAILURES, true)) {
            return $row + ['status' => $status];
        }
        $gross = $measurement['gross_price'] ?? '';
        $discount = $measurement['discount_amount'] ?? '';
        if ($status !== QuoteVerifier::MATCHED || !is_string($gross) || !is_string($discount)
            || !preg_match('/\A[0-9]+\.[0-9]{4}\z/', $gross) || !preg_match('/\A[0-9]+\.[0-9]{4}\z/', $discount)
            || !is_array($measurement['rule_ids'] ?? null)
        ) {
            return $row + ['status' => QuoteVerifier::QUOTE_ERROR];
        }

        return array_replace($row, [
            'coupon_applied' => $coupon !== '',
            'gross_line_total' => $gross,
            'gross_unit_price' => bcadd(bcdiv($gross, (string)$quantity, 5), '0.00005', 4),
            'discount_amount' => $discount,
            'rule_ids' => array_values(array_filter(
                $measurement['rule_ids'],
                static fn(mixed $id): bool => is_int($id) && $id > 0
            )),
            'status' => $status,
        ]);
    }
}
