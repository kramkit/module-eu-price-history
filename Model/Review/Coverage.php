<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Review;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\EuPriceHistory\Model\Audience;
use KramKit\EuPriceHistory\Model\Capture\IndexStatus;
use KramKit\EuPriceHistory\Model\Capture\Ledger;
use KramKit\EuPriceHistory\Model\Catalog;
use KramKit\EuPriceHistory\Model\GroupId;
use Magento\Framework\Exception\LocalizedException;

class Coverage
{
    public const LIMIT = 100;
    public const GROUPS = 6;

    /**
     * @param Catalog $catalog
     * @param Audience $audience
     * @param IndexStatus $indexes
     * @param Ledger $clock
     * @param IndexReadings $readings
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly Audience $audience,
        private readonly IndexStatus $indexes,
        private readonly Ledger $clock,
        private readonly IndexReadings $readings
    ) {
    }

    /**
     * Inspect a page of products or an explicit list. A missing group never defaults to guests.
     *
     * @param string $code
     * @param array $groups
     * @param array $skus
     * @param string $after
     * @return array
     */
    public function inspect(string $code, array $groups, array $skus = [], string $after = '0'): array
    {
        if (!$groups || count($groups) > self::GROUPS) {
            throw new LocalizedException(__('Select between one and six customer groups.'));
        }
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $after) || (int)$after > 4294967295
            || ($skus && $after !== '0')
        ) {
            throw new LocalizedException(__('Use a valid product cursor only when browsing the catalog.'));
        }
        if (count($skus) > self::LIMIT) {
            throw new LocalizedException(__('Enter up to 100 SKUs.'));
        }
        foreach ($skus as $sku) {
            if (!is_string($sku) || trim($sku) === '' || mb_strlen($sku) > 64 || preg_match('/[\x00-\x1f]/', $sku)) {
                throw new LocalizedException(__('Use one exact SKU per line, up to 64 characters.'));
            }
        }
        $groups = array_values(array_unique(array_map(static fn($g) => (new GroupId($g))->value, $groups)));
        $store = $this->catalog->store($code);
        foreach ($groups as $group) {
            if (!$this->audience->allowed($store['website_id'], $group)) {
                throw new LocalizedException(__('Choose only customer groups available on this website.'));
            }
        }
        $next = null;
        if ($skus) {
            $skus = array_values(array_unique($skus));
            $products = $this->catalog->products($store, $skus);
        } else {
            $page = $this->readings->page($store, (int)$after, self::LIMIT);
            if (count($page) > self::LIMIT) {
                array_pop($page);
                $next = (int)end($page)['product_id'];
            }
            $skus = array_column($page, 'sku');
            $products = array_column($page, null, 'sku');
        }
        $ids = [];
        foreach ($skus as $sku) {
            $product = $products[$sku] ?? null;
            if ($product && $product['sku'] === $sku && $product['type_id'] === 'simple' && !$product['has_options']) {
                $ids[$sku] = (int)$product['product_id'];
            }
        }
        $now = $this->clock->now();
        $first = (new DateTimeImmutable($now, new DateTimeZone('UTC')))->modify('-29 days')->format('Y-m-d');
        $current = [];
        $ready = $this->indexes->ready();
        $history = [];
        if ($ids) {
            if ($ready) {
                foreach ($groups as $group) {
                    $current[$group] = $this->readings->current($store, $group, array_values($ids));
                }
                $ready = $this->indexes->ready();
            }
            $history = $this->readings->history($store, $groups, array_values($ids), $first . ' 00:00:00', $now);
        }
        $rows = [];
        $counts = [];
        foreach ($skus as $sku) {
            $id = $ids[$sku] ?? null;
            foreach ($groups as $group) {
                $sample = $id !== null ? ($history[$group][$id] ?? null) : null;
                $live = $ready && $id !== null ? ($current[$group][$id] ?? null) : null;
                $price = ($live['sku'] ?? null) === $sku ? $live['price'] : null;
                if (($sample['sku'] ?? null) !== $sku) {
                    $sample = null;
                }
                $status = $this->status($id, $ready, $price, $sample, $now);
                $counts[$status] = ($counts[$status] ?? 0) + 1;
                $rows[] = [
                    'sku' => $sku, 'product_id' => $id, 'customer_group_id' => $group, 'status' => $status,
                    'indexed_price' => $price, 'last_price' => $sample['last_price'] ?? null,
                    'last_at' => $sample['last_at'] ?? null, 'readings' => (int)($sample['readings'] ?? 0),
                    'low' => $sample['low'] ?? null, 'high' => $sample['high'] ?? null,
                ];
            }
        }
        return $store + [
            'store' => $code, 'as_of_utc' => $now, 'from_utc' => $first, 'indexes_ready' => $ready,
            'next_after_id' => $next, 'products' => count($skus), 'counts' => $counts,
            'attention' => count($rows) - ($counts['current'] ?? 0), 'rows' => $rows,
        ];
    }

    /**
     * Use exact six-place decimals. A changed amount takes precedence over a missing reading today.
     *
     * @param int|null $id
     * @param bool $ready
     * @param string|null $price
     * @param array|null $sample
     * @param string $now
     * @return string
     */
    private function status(?int $id, bool $ready, ?string $price, ?array $sample, string $now): string
    {
        return match (true) {
            !$id => 'sku_unavailable',
            !$ready => 'index_pending',
            $price === null => 'price_unavailable',
            !$sample => 'no_readings',
            bccomp($price, $sample['last_price'], 6) < 0 => 'decreased',
            bccomp($price, $sample['last_price'], 6) > 0 => 'increased',
            substr($sample['last_at'], 0, 10) !== substr($now, 0, 10) => 'not_seen_today',
            default => 'current',
        };
    }
}
