<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Capture;

use KramKit\EuPriceHistory\Model\Capture\Checkpoint;
use PHPUnit\Framework\TestCase;

final class CheckpointTest extends TestCase
{
    public function testFixedRangesIncludeSparseAndBoundaryIdentifiers(): void
    {
        $checkpoint = new Checkpoint();
        self::assertSame(0, $checkpoint->block(1));
        self::assertSame(0, $checkpoint->block(2047));
        self::assertSame(1, $checkpoint->block(2048));
        self::assertSame(488, $checkpoint->block(1000000));
    }

    public function testEntireQualifiedSetAndScopeMustMatch(): void
    {
        $checkpoint = new Checkpoint();
        $scope = ['country' => 'DE', 'currency' => 'EUR', 'store_id' => 2, 'website_id' => 1];
        $offer = ['product_id' => 24, 'sku' => 'Té-24', 'gross_price' => '19.9500'];
        $hash = $checkpoint->fingerprint($scope, [24 => $offer]);
        self::assertSame($hash, $checkpoint->fingerprint($scope, [24 => $offer]));
        self::assertNotSame($hash, $checkpoint->fingerprint($scope, []));
        foreach (['country' => 'FR', 'currency' => 'USD', 'store_id' => 3, 'website_id' => 2] as $key => $value) {
            self::assertNotSame($hash, $checkpoint->fingerprint([$key => $value] + $scope, [24 => $offer]));
        }
        foreach (['product_id' => 25, 'sku' => 'té-24', 'gross_price' => '19.9499'] as $key => $value) {
            self::assertNotSame($hash, $checkpoint->fingerprint($scope, [24 => [$key => $value] + $offer]));
        }
    }

    public function testInvalidationClockReversalAndLateHeartbeatForbidReuse(): void
    {
        $checkpoint = new Checkpoint();
        $row = ['fingerprint' => 'x', 'verified_at' => '2026-10-01 12:00:00'];
        self::assertTrue($checkpoint->matches($row, 'x', $row['verified_at']));
        self::assertTrue($checkpoint->matches($row, 'x', '2026-10-01 12:03:00'));
        self::assertFalse($checkpoint->matches($row, 'x', '2026-10-01 12:03:01'));
        self::assertFalse($checkpoint->matches($row, 'x', '2026-10-01 11:59:59'));
        self::assertFalse($checkpoint->matches($row, 'y', $row['verified_at']));
        self::assertFalse($checkpoint->matches(['fingerprint' => null] + $row, 'x', $row['verified_at']));
        self::assertFalse($checkpoint->matches([], 'x', $row['verified_at']));
    }

    public function testOnlyAnOpenRowCanUseANewerRangeVerification(): void
    {
        $checkpoint = new Checkpoint();
        $row = ['is_open' => 1, 'seen_at' => '2026-10-01 12:00:00', 'until_utc' => '2026-10-01 12:00:01'];
        $later = '2026-10-01 12:01:00';
        self::assertSame($row, $checkpoint->effective($row, null));
        self::assertSame($row, $checkpoint->effective($row, $row['seen_at']));
        $open = $checkpoint->effective($row, $later);
        self::assertSame($later, $open['seen_at']);
        self::assertSame($later, $open['until_utc']);
        self::assertSame($open, $checkpoint->effective($open, $row['seen_at']));
        $closed = ['is_open' => 0] + $row;
        self::assertSame($closed, $checkpoint->effective($closed, $later));
    }
}
