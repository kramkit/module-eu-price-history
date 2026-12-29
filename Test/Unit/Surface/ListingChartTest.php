<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Surface;

use KramKit\EuPriceHistory\Controller\Offer\Index;
use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Policy\Profiles;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use KramKit\EuPriceHistory\Model\Reduction;
use KramKit\EuPriceHistory\Model\Surface\CartOffers;
use KramKit\EuPriceHistory\Model\Surface\CatalogOffers;
use KramKit\EuPriceHistory\Model\Surface\PriceChart;
use KramKit\EuPriceHistory\Model\Surface\PublicOffer;
use KramKit\EuPriceHistory\Model\Surface\Scope;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ListingChartTest extends TestCase
{
    public function testProductBatchAdvertisesChartWithoutReturningPeriods(): void
    {
        $row = $this->offer(0);
        $chart = $this->chart();
        $response = $this->lookup(['products' => '27', 'listing_chart' => '1'], $chart, $row, 0);

        self::assertSame($chart->listingKey($row), $response[27]['price_chart_key']);
        self::assertArrayNotHasKey('price_chart', $response[27]);
    }

    public function testListingOptInDoesNotChangeProductPageHistory(): void
    {
        $row = $this->offer(0);
        $chart = $this->chart(listingEnabled: false);
        $response = $this->lookup(['products' => '27', 'listing_chart' => '1'], $chart, $row, 0);
        self::assertArrayNotHasKey('price_chart_key', $response[27]);
        self::assertArrayNotHasKey('price_chart', $response[27]);

        $response = $this->lookup(['products' => '27', 'history' => '1', 'history_ids' => '27'], $chart, $row, 0);
        self::assertSame($chart->display($row), $response[27]['price_chart']);
    }

    #[DataProvider('audiences')]
    public function testOpeningOneCardUsesTheCurrentAudienceAndReturnsTheVerifiedChart(int $groupId): void
    {
        $row = $this->offer($groupId);
        $chart = $this->chart();
        $params = ['listing_history' => '27', 'chart_key' => $chart->listingKey($row)];
        $response = $this->lookup($params, $chart, $row, $groupId);

        self::assertSame($chart->display($row), $response[27]['price_chart']);
        self::assertArrayNotHasKey('price_chart_key', $response[27]);
    }

    public static function audiences(): array
    {
        return ['guest' => [0], 'verified group' => [4]];
    }

    #[DataProvider('unverifiedCharts')]
    public function testUnavailableOrChangedChartsNeverReturnPeriods(string $change): void
    {
        $row = $this->offer(0);
        $chart = $this->chart(listingEnabled: $change !== 'listing off', productEnabled: $change !== 'product off');
        $params = ['listing_history' => '27', 'chart_key' => $chart->listingKey($row)];
        $group = 0;
        $calls = 0;
        switch ($change) {
            case 'cart':
                $params['cart'] = '19';
                break;
            case 'selection':
                $params['product'] = '19';
                $params['kind'] = 'configurable';
                break;
            case 'duplicate id':
                $params['listing_history'] = '27,27';
                break;
            case 'unknown audience':
                $group = null;
                break;
            case 'group changed':
                $group = 4;
                $row = $this->offer($group);
                $calls = 1;
                break;
            case 'chart changed':
                $row['price_chart']['steps'][] = [$row['price_chart']['steps'][0][0] + 1, '65.0000'];
                $calls = 1;
                break;
            case 'offer withdrawn':
                $row = [];
                $calls = 1;
                break;
        }
        self::assertSame([], $this->lookup($params, $chart, $row, $group, $calls));
    }

    public static function unverifiedCharts(): array
    {
        return array_map(static fn(string $change): array => [$change], [
            'listing off', 'product off', 'cart', 'selection', 'duplicate id', 'unknown audience',
            'group changed', 'chart changed', 'offer withdrawn',
        ]);
    }

    private function lookup(array $params, PriceChart $chart, array $row, ?int $group, int $calls = 1): array
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static fn(string $name) => $params[$name] ?? null);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getCode')->willReturn('fr');
        $store->method('getCurrentCurrencyCode')->willReturn('EUR');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $scope = $this->createStub(Scope::class);
        $scope->method('supports')->willReturn(true);
        $scope->method('audience')->willReturn($group);
        $catalog = $this->createMock(CatalogOffers::class);
        $lookup = $catalog->expects(self::exactly($calls))->method('lookup');
        if ($calls > 0) {
            $lookup->with($store, [27 => ['product_id' => 27]], $group)->willReturn($row ? [27 => $row] : []);
        }
        $prices = $this->createStub(PriceCurrencyInterface::class);
        $prices->method('format')->willReturnCallback(static fn(float $price) => sprintf('%.2f €', $price));
        $locale = $this->createStub(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('fr_FR');
        $response = [];
        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->willReturnCallback(static function (array $data) use (
            $result,
            &$response
        ): Json {
            $response = (array)$data['offers'];
            return $result;
        });
        $results = $this->createStub(JsonFactory::class);
        $results->method('create')->willReturn($result);

        $controller = new Index(
            $request,
            $results,
            $stores,
            $this->createStub(Session::class),
            $this->createStub(CartRepositoryInterface::class),
            $scope,
            $catalog,
            $this->createStub(CartOffers::class),
            new PublicOffer($prices, $locale, $chart),
            $chart,
            new NullLogger()
        );
        $controller->execute();
        return $response;
    }

    private function chart(bool $listingEnabled = true, bool $productEnabled = true): PriceChart
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnMap([
            [PriceChart::CONFIG_PATH, ScopeInterface::SCOPE_STORE, 3, $productEnabled],
            [PriceChart::LISTING_CONFIG_PATH, ScopeInterface::SCOPE_STORE, 3, $listingEnabled],
        ]);
        $input = new Input();
        $profiles = new Profiles();
        return new PriceChart($config, $profiles, new Rules($input, new Reduction($input), $profiles));
    }

    private function offer(int $groupId): array
    {
        return [
            'product_id' => 27, 'sku' => 'TEA-27', 'customer_group_id' => $groupId, 'currency' => 'EUR',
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
