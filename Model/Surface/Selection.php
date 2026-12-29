<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Surface;

use Magento\Bundle\Model\Product\Type as Bundle;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\GroupedProduct\Model\Product\Type\Grouped;

class Selection
{
    public const MAX_COMPONENTS = 24;

    /**
     * Locate the sellable product and exact approved selection represented by the request.
     *
     * @param Product $product
     * @param array $request The requested attribute values, grouped item or bundle selections
     * @return array{0: int, 1: string}|null Product ID and the exact approved selection key
     */
    public function resolve(Product $product, array $request): ?array
    {
        $id = (int)$product->getId();
        $attributes = (array)($request['attributes'] ?? []);
        $groupedItem = (int)($request['grouped_item_id'] ?? 0);
        $components = (array)($request['bundle'] ?? []);
        if ((float)($request['quantity'] ?? 1) !== 1.0) {
            return null;
        }
        return match ($product->getTypeId()) {
            'simple' => !$attributes && !$groupedItem && !$components ? [$id, ''] : null,
            Configurable::TYPE_CODE => !$groupedItem && !$components
                ? $this->configurable($product, $attributes)
                : null,
            Grouped::TYPE_CODE => !$attributes && !$components ? $this->grouped($product, $groupedItem) : null,
            Bundle::TYPE_CODE => !$attributes && !$groupedItem && ($key = $this->bundle($product, $components)) !== null
                ? [$id, $key]
                : null,
            default => null,
        };
    }

    /**
     * Resolve a child using the complete, exact set of parent attributes.
     *
     * @param Product $parent
     * @param array $attributes
     * @return array|null
     */
    private function configurable(Product $parent, array $attributes): ?array
    {
        if (!$attributes || count($attributes) > self::MAX_COMPONENTS) {
            return null;
        }
        $values = [];
        foreach ($attributes as $attribute) {
            $id = $this->optionId($attribute['attribute_id'] ?? null);
            $value = $this->optionId($attribute['value_id'] ?? null);
            if (!$id || !$value || isset($values[$id])) {
                return null;
            }
            $values[$id] = $value;
        }
        /** @var Configurable $type */
        $type = $parent->getTypeInstance();
        $expected = [];
        foreach ($type->getConfigurableAttributes($parent) as $attribute) {
            $expected[(int)$attribute->getAttributeId()] = true;
        }
        if (array_diff_key($expected, $values) || array_diff_key($values, $expected)) {
            return null;
        }
        $children = $type->getUsedProductCollection($parent);
        $children->addStoreFilter((int)$parent->getStoreId());
        $children->setFlag('has_stock_status_filter', true);
        foreach ($values as $id => $value) {
            $children->addAttributeToFilter($id, $value);
        }
        $matches = $children->setPageSize(2)->getItems();
        $child = count($matches) === 1 ? reset($matches) : null;
        return $child && $child->getId() && $child->getTypeId() === 'simple' ? [(int)$child->getId(), ''] : null;
    }

    /**
     * Read a positive Magento attribute or option ID without coercing malformed values.
     *
     * @param mixed $value
     * @return int
     */
    private function optionId(mixed $value): int
    {
        return (is_int($value) || is_string($value)) && preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$value)
            && (int)$value <= 4294967295 ? (int)$value : 0;
    }

    /**
     * Confirm that a selected simple product belongs to the public grouped parent.
     *
     * @param Product $parent
     * @param int $id
     * @return array|null
     */
    private function grouped(Product $parent, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        /** @var Grouped $type */
        $type = $parent->getTypeInstance();
        foreach ($type->getAssociatedProducts($parent) as $child) {
            if ((int)$child->getId() === $id && $child->getTypeId() === 'simple') {
                return [$id, ''];
            }
        }
        return null;
    }

    /**
     * Validate bundle options and quantities against the product configuration.
     *
     * @param Product $product
     * @param array $components
     * @return string|null
     */
    private function bundle(Product $product, array $components): ?string
    {
        if (!$components || count($components) > self::MAX_COMPONENTS) {
            return null;
        }

        /** @var Bundle $type */
        $type = $product->getTypeInstance();
        $options = $type->getOptionsCollection($product);
        $optionIds = [];
        foreach ($options as $option) {
            $optionIds[] = (int)$option->getOptionId();
        }
        if (!$optionIds) {
            return null;
        }
        $selections = [];
        foreach ($type->getSelectionsCollection($optionIds, $product) as $selection) {
            $selections[(int)$selection->getOptionId()][(int)$selection->getSelectionId()] = $selection;
        }

        $quantities = [];
        foreach ($components as $component) {
            $optionId = (int)($component['option_id'] ?? 0);
            $selectionId = (int)($component['selection_id'] ?? 0);
            $selection = $selections[$optionId][$selectionId] ?? null;
            if (!$selection || !$selection->isSalable() || isset($quantities[$optionId][$selectionId])) {
                return null;
            }
            $quantity = (float)($selection->getSelectionQty() ?: 1);
            $requested = $component['quantity'] ?? null;
            if ($requested !== null) {
                if (!$selection->getSelectionCanChangeQty() && (float)$requested !== $quantity) {
                    return null;
                }
                $quantity = (float)$requested;
            }
            if ($quantity <= 0 || $quantity > 2147483647 || (int)$quantity != $quantity) {
                return null;
            }
            $quantities[$optionId][$selectionId] = (int)$quantity;
        }
        foreach ($options as $option) {
            $count = count($quantities[(int)$option->getOptionId()] ?? []);
            if (($option->getRequired() && $count === 0)
                || (in_array($option->getType(), ['select', 'radio'], true) && $count > 1)
            ) {
                return null;
            }
        }
        return $this->key($quantities);
    }

    /**
     * Canonical key of selections already validated by Magento or by the catalog option model.
     *
     * @param array $quantities Component quantities indexed by option and selection ID
     * @return string
     */
    public function key(array $quantities): string
    {
        $parts = [];
        ksort($quantities, SORT_NUMERIC);
        foreach ($quantities as $optionId => $selections) {
            ksort($selections, SORT_NUMERIC);
            foreach ($selections as $selectionId => $quantity) {
                $parts[] = $optionId . '=' . $selectionId . '*' . $quantity;
            }
        }
        return implode(',', $parts);
    }
}
