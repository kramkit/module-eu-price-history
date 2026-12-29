<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Surface;

use KramKit\EuPriceHistory\Model\Campaign\Published;
use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\Surface\CartOffers;
use KramKit\EuPriceHistory\Model\Surface\Money;
use KramKit\EuPriceHistory\Model\Surface\Scope;
use KramKit\EuPriceHistory\Model\Surface\Selection;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\Option;
use Magento\Store\Model\Store;
use Magento\Tax\Helper\Data as TaxHelper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class CartOffersTest extends TestCase
{
    private const OFFER = [
        'product_id' => 19,
        'sku' => 'ALPINE-RUST',
        'customer_group_id' => 2,
        'selection' => '',
        'code' => '',
        'country' => 'DE',
        'currency' => 'EUR',
        'offer' => '109.0000',
    ];

    #[DataProvider('cartStates')]
    public function testSignedInCartRequiresTheCurrentSelectedChildAndGroupPrice(
        int $quoteGroup,
        int $customer,
        int $purchasedChild,
        ?array $currentSelection,
        bool $nativeAmountMatches,
        bool $expected
    ): void {
        $parentProduct = $this->product(17, 'configurable', 'ALPINE');
        $childProduct = $this->product(19, 'simple', 'ALPINE-RUST');
        $item = $this->item($parentProduct, 40, [
            'attributes' => '{"7":"32"}',
            'simple_product' => $purchasedChild,
            'product_qty_19' => 1,
        ]);
        $child = $this->item($childProduct, 41, ['parent_product_id' => 17]);
        $child->setParentItemId(40)->setParentItem($item);
        $item->addData(['row_total' => 100, 'row_total_incl_tax' => 109, 'tax_amount' => 9]);

        $isCandidate = $quoteGroup === 2 && $customer === 31 && $purchasedChild === 19;
        $selections = $this->createMock(Selection::class);
        $selections->expects($isCandidate ? self::once() : self::never())->method('resolve')
            ->with($parentProduct, ['attributes' => [['attribute_id' => 7, 'value_id' => '32']]])
            ->willReturn($currentSelection);
        $published = $this->createMock(Published::class);
        $published->expects($isCandidate ? self::once() : self::never())->method('lookup')
            ->with('eu', 'EUR', [19], [], '', 2)->willReturn([19 => self::OFFER]);
        $matches = $this->createMock(QuoteVerifier::class);
        $matches->expects($isCandidate && $currentSelection === [19, ''] ? self::once() : self::never())
            ->method('matches')->with(self::OFFER, 'eu')->willReturn($nativeAmountMatches);
        [$offers, $store] = $this->offers($published, $matches, $selections);

        self::assertSame(
            $expected ? [40 => ['cart_discount' => false] + self::OFFER] : [],
            $offers->lookup($store, $this->quote($item, $quoteGroup, $customer), [40], 2)
        );
    }

    public static function cartStates(): iterable
    {
        yield 'matching verified variant' => [2, 31, 19, [19, ''], true, true];
        yield 'group changed' => [3, 31, 19, [19, ''], true, false];
        yield 'different customer' => [2, 41, 19, [19, ''], true, false];
        yield 'child option disagrees with quote line' => [2, 31, 18, [19, ''], true, false];
        yield 'child no longer linked' => [2, 31, 19, null, true, false];
        yield 'selection now points to a different child' => [2, 31, 19, [21, ''], true, false];
        yield 'amount fails fresh group quote' => [2, 31, 19, [19, ''], false, false];
    }

    public function testSignedInGroupedParentCannotUseItsSimpleQuoteItem(): void
    {
        $item = $this->item($this->product(19, 'simple', 'ALPINE-RUST'), 40, ['product_type' => 'grouped']);
        $published = $this->createMock(Published::class);
        $published->expects(self::never())->method('lookup');
        [$offers, $store] = $this->offers(
            $published,
            $this->createStub(QuoteVerifier::class),
            $this->createStub(Selection::class)
        );
        self::assertSame([], $offers->lookup($store, $this->quote($item, 2, 31), [40], 2));
    }

    private function offers(Published $published, QuoteVerifier $quotes, Selection $selections): array
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getCode')->willReturn('eu');
        $store->method('getCurrentCurrencyCode')->willReturn('EUR');
        $scope = $this->createStub(Scope::class);
        $scope->method('supports')->willReturn(true);
        $scope->method('currencyVerified')->willReturn(true);
        $scope->method('market')->willReturn('DE');
        $scope->method('ownsCart')->willReturnMap([[31, true], [41, false]]);
        $tax = $this->createStub(TaxHelper::class);
        $tax->method('displayCartPriceInclTax')->willReturn(true);
        return [
            new CartOffers(
                $published,
                $quotes,
                $selections,
                $scope,
                $tax,
                new Money(),
                new Json(),
                $this->createStub(ScopeConfigInterface::class)
            ),
            $store,
        ];
    }

    private function product(int $id, string $type, string $sku): Product
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getTypeId', 'getStoreId', 'getStatus', 'isVisibleInSiteVisibility', 'isSalable'])
            ->getMock();
        $product->method('getId')->willReturn($id);
        $product->method('getTypeId')->willReturn($type);
        $product->method('getStoreId')->willReturn(3);
        $product->method('getStatus')->willReturn(1);
        $product->method('isVisibleInSiteVisibility')->willReturn($type !== 'simple');
        $product->method('isSalable')->willReturn(true);
        $product->setData('sku', $sku);
        return $product;
    }

    private function item(Product $product, int $id, array $options): Item
    {
        $item = $this->getMockBuilder(Item::class)->disableOriginalConstructor()
            ->onlyMethods(['getProduct', 'getOptionByCode', 'isChildrenCalculated'])->getMock();
        $item->method('getProduct')->willReturn($product);
        $item->method('isChildrenCalculated')->willReturn(false);
        $optionsByCode = [];
        foreach ($options as $code => $value) {
            $option = $this->createStub(Option::class);
            $option->method('getValue')->willReturn($value);
            $optionsByCode[$code] = $option;
        }
        $item->method('getOptionByCode')->willReturnCallback(static fn ($code) => $optionsByCode[$code] ?? null);
        $item->addData(['id' => $id, 'qty' => 1, 'product_id' => $product->getId()]);
        return $item;
    }

    private function quote(Item $item, int $group, int $customer): Quote
    {
        $address = $this->createStub(Address::class);
        $address->method('getCountryId')->willReturn('DE');
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods([
            'getIsActive', 'getCustomerGroupId', 'getCustomerIsGuest', 'getStoreId', 'getShippingAddress',
            'getBillingAddress', 'getAllVisibleItems', 'collectTotals',
        ])->getMock();
        $quote->method('getIsActive')->willReturn(true);
        $quote->method('getCustomerGroupId')->willReturn($group);
        $quote->method('getCustomerIsGuest')->willReturn(false);
        $quote->method('getStoreId')->willReturn(3);
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('getBillingAddress')->willReturn($address);
        $quote->method('getAllVisibleItems')->willReturn([$item]);
        $quote->addData(['customer_id' => $customer, 'quote_currency_code' => 'EUR']);
        return $quote;
    }
}
