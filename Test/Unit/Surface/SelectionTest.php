<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Surface;

use KramKit\EuPriceHistory\Model\Surface\Selection;
use Magento\Bundle\Model\Product\Type as Bundle;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable\Product\Collection;
use Magento\Framework\DataObject;
use Magento\GroupedProduct\Model\Product\Type\Grouped;
use PHPUnit\Framework\TestCase;

class SelectionTest extends TestCase
{
    public function testSimpleOfferRequiresOneUnitAndNoSelection(): void
    {
        $subject = new Selection();
        $product = $this->product(17, 'simple');
        self::assertSame([17, ''], $subject->resolve($product, []));
        self::assertNull($subject->resolve($product, ['quantity' => 2]));
        self::assertNull($subject->resolve($product, ['grouped_item_id' => 9]));
    }

    public function testConfigurableOfferRequiresAllAndOnlyParentAttributes(): void
    {
        $subject = new Selection();
        $selected = ['attribute_id' => '7', 'value_id' => '32'];
        $product = $this->product(17, 'configurable');
        $child = $this->product(19, 'simple');
        $this->configurable($product, [19 => $child]);

        self::assertNull($subject->resolve($product, ['attributes' => []]));
        self::assertNull($subject->resolve($product, ['attributes' => [$selected, $selected]]));
        self::assertNull($subject->resolve($product, ['attributes' => [['attribute_id' => 8, 'value_id' => 32]]]));
        self::assertNull($subject->resolve($product, ['attributes' => [['attribute_id' => 7, 'value_id' => '32x']]]));
        self::assertNull($subject->resolve($product, ['attributes' => [['attribute_id' => 7, 'value_id' => 4294967296]]]));
        self::assertSame([19, ''], $subject->resolve($product, ['attributes' => [$selected]]));
    }

    public function testConfigurableOfferRejectsAmbiguousOrMissingChild(): void
    {
        $subject = new Selection();
        $request = ['attributes' => [['attribute_id' => 7, 'value_id' => 32]]];
        $ambiguous = $this->product(17, 'configurable');
        $this->configurable($ambiguous, [19 => $this->product(19, 'simple'), 20 => $this->product(20, 'simple')]);
        $unlinked = $this->product(18, 'configurable');
        $this->configurable($unlinked, []);
        self::assertNull($subject->resolve($ambiguous, $request));
        self::assertNull($subject->resolve($unlinked, $request));
    }

    public function testGroupedOfferCannotBorrowFromOutsideItsParent(): void
    {
        $subject = new Selection();
        $product = $this->product(17, 'grouped');
        $type = $this->createMock(Grouped::class);
        $type->expects(self::exactly(2))
            ->method('getAssociatedProducts')
            ->with($product)
            ->willReturn([$this->product(19, 'simple')]);
        $product->method('getTypeInstance')->willReturn($type);

        self::assertNull($subject->resolve($product, ['grouped_item_id' => 20]));
        self::assertNull($subject->resolve($product, ['grouped_item_id' => 19, 'quantity' => 2]));
        self::assertSame([19, ''], $subject->resolve($product, ['grouped_item_id' => 19, 'quantity' => 1]));
    }

    public function testBundleIdentitySortsBothOptionAndSelectionNumerically(): void
    {
        self::assertSame('3=2*1,3=11*1,12=2*9', (new Selection())->key([12 => [2 => 9], 3 => [11 => 1, 2 => 1]]));
    }

    public function testBundleRequiresActualSelectionAndQuantity(): void
    {
        $subject = new Selection();
        $parent = $this->product(17, 'bundle');
        $option = new DataObject(['option_id' => 3, 'required' => 1, 'type' => 'select']);
        $child = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isSalable'])
            ->getMock();
        $child->addData(['option_id' => 3, 'selection_id' => 8, 'selection_qty' => 2]);
        $child->expects(self::exactly(2))->method('isSalable')->willReturn(true);
        $type = $this->createMock(Bundle::class);
        $type->expects(self::exactly(3))->method('getOptionsCollection')->with($parent)->willReturn([$option]);
        $type->expects(self::exactly(3))->method('getSelectionsCollection')->with([3], $parent)->willReturn([$child]);
        $parent->method('getTypeInstance')->willReturn($type);
        $selection = ['option_id' => 3, 'selection_id' => 8];

        self::assertSame([17, '3=8*2'], $subject->resolve($parent, ['bundle' => [$selection]]));
        self::assertNull($subject->resolve($parent, ['bundle' => [$selection + ['quantity' => 1]]]));
        self::assertNull($subject->resolve($parent, ['bundle' => [['option_id' => 4, 'selection_id' => 8]]]));
    }

    private function configurable(Product $parent, array $matches): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('addStoreFilter')->with(3);
        $collection->expects(self::once())->method('addAttributeToFilter')->with(7, 32);
        $collection->expects(self::once())->method('setPageSize')->with(2)->willReturnSelf();
        $collection->method('getItems')->willReturn($matches);
        $type = $this->createMock(Configurable::class);
        $type->method('getConfigurableAttributes')->with($parent)->willReturn([new DataObject(['attribute_id' => 7])]);
        $type->expects(self::once())->method('getUsedProductCollection')->with($parent)->willReturn($collection);
        $parent->method('getTypeInstance')->willReturn($type);
    }

    private function product(int $id, string $type): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getStoreId')->willReturn(3);
        $product->method('getTypeId')->willReturn($type);
        return $product;
    }
}
