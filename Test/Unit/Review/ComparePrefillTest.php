<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Review;

use KramKit\EuPriceHistory\Model\Review\ComparePrefill;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class ComparePrefillTest extends TestCase
{
    public function testSimpleSkuAndActiveStoreComeFromSavedRecords(): void
    {
        $product = $this->createStub(ProductInterface::class);
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getSku')->willReturn('saved-sku');
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::once())->method('getById')->with(42)->willReturn($product);
        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getIsActive')->willReturn(true);
        $store->method('getCode')->willReturn('english');
        $store->expects(self::once())->method('getConfig')->with('kramkit_eu_price_history/general/market')->willReturn('PL');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(3)->willReturn($store);
        $result = (new ComparePrefill($products, $this->createStub(Configurable::class), $stores))
            ->resolve('42', '3');
        self::assertSame('PL', $result['values']['country']);
        self::assertSame('saved-sku', $result['values']['sku']);
        self::assertSame('english', $result['values']['scope_code']);
    }

    public function testConfigurableChildrenAreReadFromBoundedLinkedCollection(): void
    {
        $parent = $this->createStub(ProductInterface::class);
        $parent->method('getTypeId')->willReturn('configurable');
        $child = $this->createStub(\Magento\Catalog\Model\Product::class);
        $child->method('getTypeId')->willReturn('simple');
        $child->method('getSku')->willReturn('child-sku');
        $child->method('getName')->willReturn('Child');
        $collection = $this->createMock(
            \Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable\Product\Collection::class
        );
        $collection->expects(self::once())->method('addAttributeToSelect')->willReturnSelf();
        $collection->expects(self::once())->method('setOrder')->with('entity_id', 'ASC')->willReturnSelf();
        $collection->expects(self::once())->method('setPageSize')->with(201)->willReturnSelf();
        $collection->expects(self::once())->method('setCurPage')->with(1)->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$child]));
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->method('getById')->with(12)->willReturn($parent);
        $configurable = $this->createMock(Configurable::class);
        $configurable->expects(self::once())->method('getUsedProductCollection')->with($parent)->willReturn($collection);
        $service = new ComparePrefill($products, $configurable, $this->createStub(StoreManagerInterface::class));
        self::assertSame([['sku' => 'child-sku', 'name' => 'Child']], $service->resolve('12', null)['children']);
    }

    public function testMalformedAndMissingRecordsDoNotBecomeFormValues(): void
    {
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::once())->method('getById')->with(99)
            ->willThrowException(new NoSuchEntityException());
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::never())->method('getStore');
        $service = new ComparePrefill($products, $this->createStub(Configurable::class), $stores);
        foreach ([[['id' => 4], '2x'], ['99999999999999999999', 0], ['99', []]] as [$id, $store]) {
            $result = $service->resolve($id, $store);
            self::assertArrayNotHasKey('sku', $result['values']);
            self::assertArrayNotHasKey('scope_code', $result['values']);
            self::assertSame([], $result['children']);
        }
    }
}
