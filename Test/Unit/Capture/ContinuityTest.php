<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Capture;

use KramKit\EuPriceHistory\Model\Capture\Continuity;
use PHPUnit\Framework\TestCase;

final class ContinuityTest extends TestCase
{
    private const OFFER = [
        'store_id' => 1,
        'website_id' => 1,
        'product_id' => 10,
        'sku' => 'München-折',
        'country' => 'DE',
        'currency' => 'EUR',
        'gross_price' => '100.0000',
    ];

    public function testFreshMatchingHeartbeatClosesOnlyTheObservedPrefix(): void
    {
        $continuity = new Continuity();
        $first = $continuity->advance(null, self::OFFER, '2026-11-27 09:00:00', 'cron');
        self::assertSame('2026-11-27 09:00:01', $first['from_utc']);
        self::assertSame($first['from_utc'], $first['until_utc']);

        $next = $continuity->advance($first, self::OFFER, '2026-11-27 09:01:00', 'cron');
        self::assertSame($first['from_utc'], $next['from_utc']);
        self::assertSame('2026-11-27 09:01:00', $next['until_utc']);
        self::assertSame($next['until_utc'], $next['seen_at']);
        self::assertSame('automatic/cron', $next['source']);
    }

    public function testMinuteSaleBetweenReconciliationsRemainsEvidence(): void
    {
        $continuity = new Continuity();
        $sale = array_replace(self::OFFER, ['gross_price' => '80.0000']);
        $baseline = $continuity->advance(null, self::OFFER, '2026-11-27 09:00:00', 'cron');
        $baseline = $continuity->advance($baseline, self::OFFER, '2026-11-27 09:00:05', 'before_product_save');
        $dip = $continuity->advance(null, $sale, '2026-11-27 09:00:05', 'product_save');
        $dip = $continuity->advance($dip, $sale, '2026-11-27 09:01:05', 'before_product_save');
        $restored = $continuity->advance(null, self::OFFER, '2026-11-27 09:01:05', 'product_save');

        self::assertSame('2026-11-27 09:00:05', $baseline['until_utc']);
        self::assertSame('2026-11-27 09:00:06', $dip['from_utc']);
        self::assertSame('2026-11-27 09:01:05', $dip['until_utc']);
        self::assertSame('80.0000', $dip['gross_price']);
        self::assertSame('2026-11-27 09:01:06', $restored['from_utc']);
    }

    public function testSameSecondChangesHaveNoClaimedCoverageInTheSecond(): void
    {
        $continuity = new Continuity();
        $at = '2026-11-27 09:00:05';
        $lower = array_replace(self::OFFER, ['gross_price' => '50.0000']);
        $first = $continuity->advance(null, self::OFFER, $at, 'product_save');
        $dip = $continuity->advance($first, $lower, $at, 'product_save');
        $recovered = $continuity->advance($dip, self::OFFER, $at, 'product_save');
        foreach ([$first, $dip, $recovered] as $row) {
            self::assertSame('2026-11-27 09:00:06', $row['from_utc']);
            self::assertSame($row['from_utc'], $row['until_utc']);
        }

        $next = $continuity->advance($recovered, self::OFFER, '2026-11-27 09:00:07', 'cron');
        self::assertSame('2026-11-27 09:00:06', $next['from_utc']);
        self::assertSame('2026-11-27 09:00:07', $next['until_utc']);
    }

    public function testOutageUnannouncedChangeAndRescopingStartFreshIntervals(): void
    {
        $continuity = new Continuity();
        $first = $continuity->advance(null, self::OFFER, '2026-11-27 09:00:00', 'cron');
        $first = $continuity->advance($first, self::OFFER, '2026-11-27 09:01:00', 'cron');
        $resumed = $continuity->advance($first, self::OFFER, '2026-11-27 09:04:01', 'cron');
        self::assertSame('2026-11-27 09:04:02', $resumed['from_utc']);
        self::assertSame($resumed['from_utc'], $resumed['until_utc']);

        foreach (['gross_price' => '78.0000', 'country' => 'FR', 'sku' => 'Munich-折'] as $key => $value) {
            $offer = array_replace(self::OFFER, [$key => $value]);
            $changed = $continuity->advance($first, $offer, '2026-11-27 09:01:05', 'cron');
            self::assertSame('2026-11-27 09:01:06', $changed['from_utc']);
            self::assertSame($changed['from_utc'], $changed['until_utc']);
        }
    }
}
