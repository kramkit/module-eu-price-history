<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit;

use KramKit\EuPriceHistory\Model\Selection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SelectionTest extends TestCase
{
    public function testCanonicalIdentityBuildsTheMagentoBuyRequest(): void
    {
        $selection = new Selection();
        self::assertSame([], $selection->options(''));
        self::assertSame([
            'bundle_option' => [2 => [9, 10], 12 => [6]],
            'bundle_option_qty' => [2 => 3, 12 => 1],
        ], $selection->options('2=9*3,2=10*3,12=6*1'));
    }

    public static function invalidIdentities(): iterable
    {
        yield 'malformed component' => ['1:21*1'];
        yield 'leading zero' => ['01=21*1'];
        yield 'fractional quantity' => ['1=21*1.25'];
        yield 'zero quantity' => ['1=21*0'];
        yield 'duplicate component' => ['1=21*1,1=21*1'];
        yield 'shared selection between options' => ['1=21*1,2=21*1'];
        yield 'different quantities for one option' => ['1=21*1,1=22*2'];
        yield 'unordered options' => ['10=21*1,2=22*1'];
        yield 'unordered selections' => ['1=10*1,1=9*1'];
        yield 'trailing separator' => ['1=21*1,'];
        yield 'oversized input' => [implode(',', array_map(static fn(int $i) => "$i=$i*1", range(1, 80)))];
    }

    #[DataProvider('invalidIdentities')]
    public function testRejectInvalidIdentities(string $value): void
    {
        $this->expectException(LocalizedException::class);
        (new Selection())->options($value);
    }
}
