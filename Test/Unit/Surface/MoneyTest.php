<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Surface;

use KramKit\EuPriceHistory\Model\Surface\Money;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function testEquivalentCatalogAndQuoteMoneyMatches(): void
    {
        $money = new Money();
        self::assertTrue($money->matches('75.000000', '75.0000'));
        self::assertTrue($money->matches(75.0, '75.0000'));
        self::assertTrue($money->matches(0.1 + 0.2, '0.3000'));
        self::assertTrue($money->matches('0', '0.0000'));
    }

    public function testPriceDifferenceIsNeverHiddenByDisplayRounding(): void
    {
        $money = new Money();
        self::assertFalse($money->matches('74.99999', '75.0000'));
        self::assertFalse($money->matches(75.0001, '75.0000'));
        self::assertFalse($money->matches('75.00 EUR', '75.0000'));
        self::assertFalse($money->matches(INF, '75.0000'));
        self::assertFalse($money->matches(null, '0.0000'));
    }
}
