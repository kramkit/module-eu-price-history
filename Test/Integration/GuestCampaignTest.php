<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Integration;

use KramKit\EuPriceHistory\Model\Campaign\Proof;
use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\Campaign\Records;
use KramKit\EuPriceHistory\Model\Monitor\Scanner;
use KramKit\EuPriceHistory\Model\Surface\CatalogOffers;
use KramKit\EuPriceHistory\Model\Surface\FeedOffers;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/** Opt-in, read-only checks against an isolated installation with an approved public simple product. */
final class GuestCampaignTest extends TestCase
{
    public function testApprovedPriceMatchesGuestQuoteCatalogFeedAndReplay(): void
    {
        $id = (int)getenv('KRAMKIT_TEST_CAMPAIGN_ID');
        if (!$id) {
            self::markTestSkipped('Select a live simple-product test campaign on an isolated Magento installation.');
        }
        $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
        $om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_FRONTEND));

        $record = $om->get(Records::class)->load($id);
        self::assertSame('active', $record['status']);
        $result = $om->get(Proof::class)->replay($record);
        $row = json_decode($record['display_data'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('', $row['selection']);
        self::assertSame('', $row['code']);
        foreach (['offer', 'prior_price', 'saving', 'percent_floor'] as $field) {
            self::assertSame($result[$field], $row[$field]);
        }

        $store = $om->get(StoreManagerInterface::class)->getStore((int)$record['store_id']);
        $skuId = (int)$record['product_id'];
        $currency = $store->getCurrentCurrencyCode();
        self::assertSame($row['currency'], $currency);
        $verifier = $om->get(QuoteVerifier::class);
        $alternate = getenv('KRAMKIT_TEST_CURRENCY');
        if ($alternate !== false && $alternate !== '') {
            $amount = getenv('KRAMKIT_TEST_CONVERTED_OFFER');
            self::assertIsString($amount);
            self::assertNotSame($currency, $alternate);
            self::assertNotSame(0, bccomp($amount, $row['offer'], 4));
            $converted = ['currency' => $alternate, 'offer' => $amount] + $row;
            self::assertTrue($verifier->matches($converted, $store->getCode()));
            self::assertFalse($verifier->matches(['currency' => $alternate] + $row, $store->getCode()));
            self::assertSame($currency, $store->getCurrentCurrencyCode());
        }
        self::assertTrue($verifier->matches($row, $store->getCode()));
        self::assertFalse($verifier->matches(['offer' => $row['prior_price']] + $row, $store->getCode()));

        $offers = $om->get(CatalogOffers::class)->lookup($store, [
            ['product_id' => $skuId],
            ['product_id' => $skuId, 'quantity' => 2],
        ]);
        self::assertSame([0], array_keys($offers));
        self::assertSame($row['prior_price'], $offers[0]['prior_price']);
        $monitor = $om->get(Scanner::class)->scan($store->getCode(), gmdate('Y-m-d H:i:s'), 1, (string)$id, null);
        self::assertTrue($monitor['complete']);
        self::assertSame(1, $monitor['scanned']);
        self::assertSame([], $monitor['findings']);
        self::assertSame($currency, $store->getCurrentCurrencyCode());

        $feed = $om->get(FeedOffers::class);
        $fields = $feed->fields($store, [$skuId => $row['offer']]);
        self::assertSame($row['percent_floor'], $fields[$skuId]['saving_percent']);
        self::assertSame([], $feed->fields($store, [$skuId => $row['prior_price']]));
        foreach (['snapshot', 'fingerprint', 'author_id', 'source', 'intervals', 'code'] as $private) {
            self::assertArrayNotHasKey($private, $fields[$skuId]);
        }
    }
}
