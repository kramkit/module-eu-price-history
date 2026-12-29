<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Capture;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\EuPriceHistory\Model\Capture\Offers;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OffersTest extends TestCase
{
    private const OBSERVATION = [
        'product_id' => '23',
        'sku' => 'Zürich-01',
        'is_salable' => '1',
        'has_unsupported_tier' => '0',
        'tier_currency_verified' => '1',
        'tier_website_enabled' => '1',
        'indexed_price' => '80.000000',
        'raw_price' => '100.000000',
        'raw_special_price' => '80.000000',
        'raw_special_to_date' => null,
        'raw_special_from_date' => '2026-11-27 00:00:00',
    ];

    public function testQuantityOneGuestIndexAmountAgreesWithOpenEndedSpecial(): void
    {
        self::assertSame(
            ['product_id' => 23, 'sku' => 'Zürich-01', 'gross_price' => '80.0000'],
            $this->offers(true)->qualify(self::OBSERVATION, 1)
        );
    }

    #[DataProvider('uncertainOffers')]
    public function testUncertainOfferCannotBecomeAutomaticEvidence(array $changes, bool $active): void
    {
        self::assertNull($this->offers($active)->qualify(array_replace(self::OBSERVATION, $changes), 1));
    }

    public static function uncertainOffers(): iterable
    {
        yield 'index lag' => [['indexed_price' => '100.000000'], true];
        yield 'unindexed future special' => [[], false];
        yield 'scheduled expiration' => [['raw_special_to_date' => '2026-11-30 00:00:00'], true];
        yield 'fractional or malformed public tier prevents verification' => [['has_unsupported_tier' => '1'], true];
        yield 'out of stock' => [['is_salable' => '0'], true];
        yield 'finer than evidence precision' => [['indexed_price' => '80.000001'], true];
        yield 'absent index row' => [['indexed_price' => null], true];
    }

    #[DataProvider('catalogRuleOffers')]
    public function testCatalogRuleMatchesGuestSingleUnitPrice(array $changes, ?string $gross): void
    {
        $row = array_replace(self::OBSERVATION, [
            'raw_special_price' => null,
            'raw_special_from_date' => null,
            'indexed_catalog_rule_price' => '80.000000',
            'has_catalog_rule' => '1',
        ], $changes);
        $expected = $gross === null ? null : ['product_id' => 23, 'sku' => 'Zürich-01', 'gross_price' => $gross];
        self::assertSame($expected, $this->offers()->qualify($row, 1));
    }

    public static function catalogRuleOffers(): iterable
    {
        yield 'effective rule wins' => [[], '80.0000'];
        yield 'regular price is lower than the rule amount' => [['raw_price' => '80.000000',
            'indexed_catalog_rule_price' => '90.000000'], '80.0000'];
        yield 'unaffected product keeps its regular price' => [['indexed_catalog_rule_price' => null,
            'has_catalog_rule' => '0', 'indexed_price' => '100.000000'], '100.0000'];
        yield 'rule price is missing after the date changes' => [['indexed_catalog_rule_price' => null,
            'indexed_price' => '100.000000'], null];
        yield 'rule no longer matches but its price remains' => [['has_catalog_rule' => '0'], null];
        yield 'guest index still carries the regular amount' => [['indexed_price' => '100.000000'], null];
        yield 'rule interferes with an active special' => [['raw_special_price' => '90.000000'], null];
        yield 'rule interferes with a configured special' => [['raw_special_price' => '60.000000',
            'raw_special_to_date' => '2026-12-31 00:00:00'], null];
        yield 'rule amount exceeds evidence precision' => [['indexed_catalog_rule_price' => '80.000001'], null];
        yield 'tier below the effective rule wins' => [[
            'tier_all_global_value' => '70.000000', 'indexed_price' => '70.000000',
        ], '70.0000'];
        yield 'effective rule beats the tier' => [['tier_all_global_value' => '90.000000'], '80.0000'];
        yield 'out-of-date rule blocks even if the index agrees with the tier' => [[
            'has_catalog_rule' => '0', 'tier_all_global_value' => '70.000000', 'indexed_price' => '70.000000',
        ], null];
        yield 'tier support preserves the configured special and rule hold' => [[
            'raw_special_price' => '90.000000', 'tier_all_global_value' => '70.000000', 'indexed_price' => '70.000000',
        ], null];
    }

    #[DataProvider('tierOffers')]
    public function testTierPriceAgreesWithNativeGuestSingleUnitPrice(array $changes, ?string $gross): void
    {
        $row = array_replace(self::OBSERVATION, [
            'raw_special_price' => null,
            'raw_special_from_date' => null,
        ], $changes);
        $expected = $gross === null ? null : ['product_id' => 23, 'sku' => 'Zürich-01', 'gross_price' => $gross];
        self::assertSame($expected, $this->offers()->qualify($row, 1));
    }

    public static function tierOffers(): iterable
    {
        yield 'global all-groups fixed tier' => [['tier_all_global_value' => '80.000000'], '80.0000'];
        yield 'website all-groups fixed tier' => [['tier_all_website_value' => '80.000000'], '80.0000'];
        yield 'global guest group fixed tier' => [['tier_guest_global_value' => '80.000000'], '80.0000'];
        yield 'website guest group fixed tier' => [['tier_guest_website_value' => '80.000000'], '80.0000'];
        yield 'global all-groups percentage tier' => [['tier_all_global_percent' => '20.00'], '80.0000'];
        yield 'website guest percentage uses regular price despite a special' => [[
            'tier_guest_website_percent' => '20.00', 'tier_guest_website_value' => '0.000000',
            'raw_special_price' => '85.000000',
        ], '80.0000'];
        yield 'open-ended special beats the tier' => [[
            'tier_guest_website_percent' => '15.00', 'raw_special_price' => '80.000000',
        ], '80.0000'];
        yield 'expiring special holds even when the tier is lower' => [[
            'tier_guest_website_percent' => '20.00', 'raw_special_price' => '85.000000',
            'raw_special_to_date' => '2026-12-31 00:00:00',
        ], null];
        yield 'website tier replaces a higher global tier' => [[
            'tier_all_global_value' => '90.000000', 'tier_all_website_value' => '80.000000',
        ], '80.0000'];
        yield 'website tier replaces a lower global tier but the index uses the lower amount' => [[
            'tier_all_global_value' => '80.000000', 'tier_all_website_value' => '90.000000',
        ], null];
        yield 'stale index does not agree with its source tier rows' => [[
            'tier_all_global_value' => '70.000000', 'tier_all_website_value' => '80.000000',
        ], null];
        yield 'website-specific price is undefined in global attribute scope' => [[
            'tier_all_website_value' => '80.000000', 'tier_website_enabled' => '0',
        ], null];
        yield 'global price is available in global attribute scope' => [[
            'tier_all_global_value' => '80.000000', 'tier_website_enabled' => '0',
        ], '80.0000'];
        yield 'lower guest tier agrees regardless of precedence' => [[
            'tier_guest_global_value' => '80.000000', 'tier_all_website_value' => '90.000000',
        ], '80.0000'];
        yield 'guest tier can take precedence over a lower all-groups tier' => [[
            'tier_guest_global_value' => '90.000000', 'tier_all_website_value' => '80.000000',
        ], null];
        yield 'special makes competing tiers immaterial' => [[
            'tier_guest_global_value' => '90.000000', 'tier_all_website_value' => '85.000000',
            'raw_special_price' => '80.000000',
        ], '80.0000'];
        yield 'unverified currency conversion prevents tier proof' => [[
            'tier_all_global_value' => '80.000000', 'tier_currency_verified' => '0',
        ], null];
        yield 'no applicable tiers leaves ordinary verification in place' => [[
            'indexed_price' => '100.000000', 'tier_currency_verified' => '0',
        ], '100.0000'];
        yield 'calculated tier exceeds evidence precision' => [[
            'raw_price' => '100.000100', 'tier_all_global_percent' => '20.00', 'indexed_price' => '80.000100',
        ], null];
        yield 'fixed tier exceeds evidence precision' => [['tier_guest_global_value' => '80.000001'], null];
        yield 'invalid percentage cannot be used' => [['tier_all_global_percent' => '110.00'], null];
        yield 'full percentage discount' => [[
            'tier_guest_global_percent' => '100.00', 'indexed_price' => '0.000000',
        ], '0.0000'];
    }

    #[DataProvider('catalogRuleDates')]
    public function testCatalogRuleDateComesFromDatabaseClockInBothScopes(
        string $at,
        string $websiteTimezone,
        ?string $expected
    ): void {
        $websiteStore = $this->createStub(Store::class);
        $websiteStore->method('getId')->willReturn(2);
        $website = $this->createStub(Website::class);
        $website->method('getDefaultStore')->willReturn($websiteStore);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getWebsite')->with(7)->willReturn($website);
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('scopeDate')->willReturnCallback(
            static fn(int $id, DateTimeImmutable $at) => $at->setTimezone(
                new DateTimeZone($id === 1 ? 'Europe/Berlin' : $websiteTimezone)
            )
        );

        self::assertSame(
            $expected,
            $this->offers(stores: $stores, timezone: $timezone)->ruleDate(['store_id' => 1, 'website_id' => 7], $at)
        );
    }

    public static function catalogRuleDates(): iterable
    {
        yield 'next day in store before UTC midnight' => ['2026-12-28 23:30:00', 'Europe/Berlin', '2026-12-29'];
        yield 'store and website disagree at midnight' => ['2026-12-28 23:30:00', 'UTC', null];
        yield 'summer time adjusts the date' => ['2026-07-10 22:30:00', 'Europe/Berlin', '2026-07-11'];
    }

    private function offers(
        bool $active = true,
        ?StoreManagerInterface $stores = null,
        ?TimezoneInterface $timezone = null
    ): Offers {
        if ($timezone === null) {
            $timezone = $this->createStub(TimezoneInterface::class);
            $timezone->method('isScopeDateInInterval')->willReturn($active);
        }
        return new Offers(
            $this->createStub(ResourceConnection::class),
            $this->createStub(CollectionFactory::class),
            $this->createStub(Status::class),
            $this->createStub(StockConfigurationInterface::class),
            $stores ?? $this->createStub(StoreManagerInterface::class),
            $timezone,
            $this->createStub(ScopeConfigInterface::class)
        );
    }
}
