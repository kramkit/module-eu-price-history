<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\StoreRepositoryInterface;

class Catalog
{
    /**
     * @param StoreRepositoryInterface $stores
     * @param ResourceConnection $resource
     * @param Selection $selection
     * @param Audience $audience
     */
    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly ResourceConnection $resource,
        private readonly Selection $selection,
        private readonly Audience $audience
    ) {
    }

    /**
     * Resolve the exact active storefront and its base currency.
     *
     * @param string $code
     * @return array
     */
    public function store(string $code): array
    {
        $store = $this->stores->getActiveStoreByCode($code);
        if (!$store->getId() || $store->getCode() !== $code) {
            throw new LocalizedException(__('Select an active storefront by its exact store view code.'));
        }
        return [
            'website_id' => (int)$store->getWebsiteId(),
            'store_id' => (int)$store->getId(),
            'currency' => $store->getBaseCurrencyCode(),
        ];
    }

    /**
     * Resolve the catalog identity and selling context for price evidence.
     *
     * @param string $code
     * @param string $sku
     * @param bool $lock Lock the product row in the caller's transaction.
     * @param array $context Optional market, currency and bundle selection.
     * @return array
     */
    public function scope(string $code, string $sku, bool $lock = false, array $context = []): array
    {
        $store = $this->store($code);
        $currency = $context['currency'] ?? '';
        $context = [
            'customer_group_id' => $context['customer_group_id'] ?? 0,
            'country' => $context['country'] ?? '',
            'selection' => $context['selection'] ?? '',
            'currency' => $currency === '' ? $store['currency'] : $currency,
        ];
        $currencies = $context['currency'] === $store['currency']
            ? [$store['currency']]
            : $this->currencies($code, $store['currency']);
        $this->validateContext($context, $currencies);
        $this->validateGroup($context, $store);
        $products = $this->products($store, [$sku], $lock);
        return $this->productScope($store, $sku, $context, $products[$sku] ?? []);
    }

    /**
     * Return the base and configured storefront currencies.
     *
     * @param string $code
     * @param string $base
     * @return string[]
     */
    public function currencies(string $code, string $base): array
    {
        return [$base, ...$this->stores->get($code)->getAvailableCurrencyCodes(true)];
    }

    /**
     * Validate the selling context independently of the product lookup.
     *
     * @param array $context
     * @param string[] $currencies
     * @return void
     */
    public function validateContext(array $context, array $currencies): void
    {
        $country = $context['country'];
        if (!in_array($country, ['', 'DE', 'PL', 'FR'], true)) {
            throw new LocalizedException(__('Select a supported destination.'));
        }
        if (!in_array($context['currency'], $currencies, true)) {
            throw new LocalizedException(__('Choose a currency available in this store.'));
        }
        $this->selection->options($context['selection']);
    }

    /**
     * Validate one audience for a shared store and selling context.
     *
     * @param array $context
     * @param array $store
     * @return void
     */
    public function validateGroup(array $context, array $store): void
    {
        $group = (new GroupId($context['customer_group_id'] ?? 0))->value;
        if ($group && (!$context['country'] || $context['selection'] !== ''
            || !$this->audience->allowed($store['website_id'], $group))
        ) {
            throw new LocalizedException(__('Choose a group available on this website, a market and a simple SKU.'));
        }
    }

    /**
     * Resolve a batch of website assignments, retaining the stored SKU as an exact key.
     *
     * @param array $store
     * @param string[] $skus Requested SKUs when no product IDs are supplied.
     * @param bool $lock
     * @param int[] $ids Previously resolved IDs to recheck and lock in product order.
     * @return array[]
     */
    public function products(array $store, array $skus, bool $lock = false, array $ids = []): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(['p' => $this->resource->getTableName('catalog_product_entity')], [
            'product_id' => 'p.entity_id',
            'sku' => 'p.sku',
            'type_id' => 'p.type_id',
            'has_options' => 'p.has_options',
        ])->joinInner(
            ['w' => $this->resource->getTableName('catalog_product_website')],
            'p.entity_id = w.product_id',
            []
        )->where('w.website_id = ?', $store['website_id'])
            ->order('p.entity_id ASC')
            ->forUpdate($lock);
        if ($ids) {
            $select->where('p.entity_id IN (?)', $ids);
        } else {
            $select->where('p.sku IN (?)', $skus);
        }
        return array_column($db->fetchAll($select), null, 'sku');
    }

    /**
     * Qualify a product and form the matching ledger scope.
     *
     * @param array $store
     * @param string $sku
     * @param array $context
     * @param array $product Assigned catalog product data.
     * @return array
     */
    public function productScope(array $store, string $sku, array $context, array $product): array
    {
        $bundle = $context['selection'] !== '';
        if (!$product || $product['sku'] !== $sku || $product['type_id'] !== ($bundle ? 'bundle' : 'simple')
            || (!$bundle && (int)$product['has_options'] !== 0)
        ) {
            throw new LocalizedException(__('Check the website, exact child or simple SKU, or bundle selection.'));
        }
        $store['currency'] = $context['currency'];
        if ($group = (new GroupId($context['customer_group_id'] ?? 0))->value) {
            $store['customer_group_id'] = $group;
        }
        return $store + [
            'product_id' => (int)$product['product_id'],
            'sku' => $sku,
            'country' => $context['country'],
            'selection' => $context['selection'],
        ];
    }
}
