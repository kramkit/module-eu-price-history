<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Review;

use KramKit\EuPriceHistory\Model\Surface\Scope;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

class ComparePrefill
{
    private const CHILD_LIMIT = 200;

    /**
     * @param ProductRepositoryInterface $products
     * @param Configurable $configurable
     * @param StoreManagerInterface $stores
     */
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly Configurable $configurable,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * Resolve only saved catalog and active store records; query parameters never become form values directly.
     *
     * @param mixed $productId
     * @param mixed $storeId
     * @return array
     */
    public function resolve(mixed $productId, mixed $storeId): array
    {
        $result = ['values' => ['groups' => ['0'], 'quantities' => '1, 2'], 'children' => [], 'truncated' => false];
        $storeId = $this->positiveId($storeId);
        if ($storeId !== null) {
            try {
                $store = $this->stores->getStore($storeId);
                if ($store->getId() && $store->getIsActive()) {
                    $result['values']['scope_code'] = $store->getCode();
                    $market = (string)$store->getConfig(Scope::MARKET_PATH);
                    if (preg_match('/\A[A-Z]{2}\z/', $market)) {
                        $result['values']['country'] = $market;
                    }
                }
            } catch (NoSuchEntityException $exception) {
                $storeId = null;
            }
        }
        $productId = $this->positiveId($productId);
        if ($productId === null) {
            return $result;
        }
        try {
            $product = $this->products->getById($productId);
        } catch (NoSuchEntityException $exception) {
            return $result;
        }
        if ($product->getTypeId() === 'simple') {
            $result['values']['sku'] = $product->getSku();
        } elseif ($product->getTypeId() === 'configurable') {
            $collection = $this->configurable->getUsedProductCollection($product);
            $collection->addAttributeToSelect(['name', 'sku']);
            $collection->setOrder('entity_id', 'ASC');
            $collection->setPageSize(self::CHILD_LIMIT + 1)->setCurPage(1);
            foreach ($collection as $child) {
                if ($child->getTypeId() !== 'simple') {
                    continue;
                }
                if (count($result['children']) === self::CHILD_LIMIT) {
                    $result['truncated'] = true;
                    break;
                }
                $result['children'][] = ['sku' => $child->getSku(), 'name' => $child->getName()];
            }
        }
        return $result;
    }

    /**
     * Accept only bounded positive integer identifiers.
     *
     * @param mixed $value
     * @return int|null
     */
    private function positiveId(mixed $value): ?int
    {
        if ((!is_string($value) && !is_int($value)) || !ctype_digit((string)$value)
            || strlen((string)$value) > 10 || (int)$value < 1 || (int)$value > 2147483647
        ) {
            return null;
        }
        return (int)$value;
    }
}
