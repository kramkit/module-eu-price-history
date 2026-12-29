<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Surface;

use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Policy\Profiles;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use KramKit\EuPriceHistory\Model\Reduction;
use KramKit\EuPriceHistory\Model\Surface\PriceChart;
use KramKit\EuPriceHistory\Model\Surface\PublicOffer;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use PHPUnit\Framework\TestCase;

class PublicOfferTest extends TestCase
{
    public function testStorefrontChartRequiresAPublishedSeriesAndExplicitStoreOptIn(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::exactly(2))->method('isSetFlag')
            ->with(PriceChart::CONFIG_PATH, ScopeInterface::SCOPE_STORE, 3)
            ->willReturnOnConsecutiveCalls(false, true);
        $prices = $this->createStub(PriceCurrencyInterface::class);
        $prices->method('format')->willReturnCallback(static fn(float $price) => sprintf('%.2f €', $price));
        $locale = $this->createStub(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('fr_FR');
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $input = new Input();
        $profiles = new Profiles();
        $chart = new PriceChart($config, $profiles, new Rules($input, new Reduction($input), $profiles));
        $offers = new PublicOffer($prices, $locale, $chart);
        $row = $this->offer();

        self::assertArrayNotHasKey('price_chart', $offers->data($row));
        self::assertArrayNotHasKey('price_chart', $offers->presentation($store, $row));
        self::assertArrayNotHasKey('price_chart', $offers->presentation($store, $row, true));
        self::assertArrayHasKey('price_chart', $offers->presentation($store, $row, true));

        unset($row['price_chart']);
        self::assertArrayNotHasKey('price_chart', $offers->presentation($store, $row, true));
    }

    private function offer(): array
    {
        return [
            'product_id' => 27, 'sku' => 'TEA-27', 'currency' => 'EUR',
            'offer' => '50.0000', 'prior_price' => '60.0000', 'saving' => '10.0000', 'percent_floor' => '16.66',
            'from_utc' => '2026-10-04 08:00:00', 'until_utc' => '2026-11-03 09:00:00',
            'ends_at' => '2026-11-23 09:00:00', 'days' => 30, 'rule' => 'lowest_30_days', 'selection' => '',
            'unit' => '', 'unit_prior' => null, 'unit_offer' => null, 'code' => '',
            'price_chart' => [
                'timezone' => 'Europe/Paris',
                'steps' => [[strtotime('2026-10-04 08:00:00 UTC'), '60.0000']],
            ],
        ];
    }
}
