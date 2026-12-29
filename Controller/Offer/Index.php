<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Controller\Offer;

use KramKit\EuPriceHistory\Model\Surface\CartOffers;
use KramKit\EuPriceHistory\Model\Surface\CatalogOffers;
use KramKit\EuPriceHistory\Model\Surface\PriceChart;
use KramKit\EuPriceHistory\Model\Surface\PublicOffer;
use KramKit\EuPriceHistory\Model\Surface\Scope;
use KramKit\EuPriceHistory\Model\Surface\Selection;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Index implements HttpGetActionInterface
{
    /**
     * Connect the storefront offer endpoint to the current request and quote.
     *
     * @param RequestInterface $request
     * @param JsonFactory $results
     * @param StoreManagerInterface $stores
     * @param Session $checkout
     * @param CartRepositoryInterface $quotes
     * @param Scope $scope
     * @param CatalogOffers $catalog
     * @param CartOffers $cart
     * @param PublicOffer $publicOffer
     * @param PriceChart $chart
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $results,
        private readonly StoreManagerInterface $stores,
        private readonly Session $checkout,
        private readonly CartRepositoryInterface $quotes,
        private readonly Scope $scope,
        private readonly CatalogOffers $catalog,
        private readonly CartOffers $cart,
        private readonly PublicOffer $publicOffer,
        private readonly PriceChart $chart,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Return a live shopper lookup in a private, non-cacheable JSON response.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        $response = [
            'offers' => new \stdClass(),
            'store' => '',
            'currency' => '',
            'now' => (int)floor(microtime(true) * 1000),
        ];
        try {
            $store = $this->stores->getStore();
            if ($store instanceof Store && $this->scope->supports($store)) {
                $listingId = $this->request->getParam('listing_history');
                $offers = $listingId === null ? $this->presentations($store) : $this->listingChart($store, $listingId);
                $response = [
                    'offers' => (object)array_filter($offers),
                    'store' => $store->getCode(),
                    'currency' => $store->getCurrentCurrencyCode(),
                    'now' => (int)floor(microtime(true) * 1000),
                ];
            }
        } catch (\Magento\Framework\Exception\NoSuchEntityException) {
            // A quote can be checked out or expire while the cart page remains open.
            return $result->setData($response);
        } catch (\Exception $exception) {
            $this->logger->warning('EU Price History storefront offer lookup failed.', ['exception' => $exception]);
        }
        return $result->setData($response);
    }

    /**
     * Present standard verified offers and advertise eligible listing charts without their periods.
     *
     * @param Store $store
     * @return array
     */
    private function presentations(Store $store): array
    {
        $history = $this->request->getParam('history') === '1' && !$this->request->getParam('cart');
        $chartIds = $history ? $this->request->getParam('history_ids') : null;
        $chartKeys = $chartIds === null ? null : array_fill_keys($this->ids($chartIds), true);
        $listing = $this->request->getParam('listing_chart') === '1'
            && $this->request->getParam('cart') === null && $this->request->getParam('product') === null
            && $this->chart->listingEnabled((int)$store->getId());
        $offers = [];
        foreach ($this->offers($store) as $key => $row) {
            $includeChart = $history && ($chartKeys === null || isset($chartKeys[$key]));
            $offer = $this->publicOffer->presentation($store, $row, $includeChart);
            if ($offer !== null && $listing && ($chartKey = $this->chart->listingKey($row)) !== null) {
                $offer['price_chart_key'] = $chartKey;
            }
            $offers[$key] = $offer;
        }
        return $offers;
    }

    /**
     * Check one requested listing chart against the current audience and the exact verified offer.
     *
     * @param Store $store
     * @param mixed $value
     * @return array
     */
    private function listingChart(Store $store, mixed $value): array
    {
        $ids = $this->ids($value);
        $key = $this->request->getParam('chart_key');
        if (count($ids) !== 1 || (string)$ids[0] !== $value || !is_string($key)
            || !preg_match('/\A[0-9a-f]{64}\z/', $key)
            || !$this->chart->listingEnabled((int)$store->getId())
        ) {
            return [];
        }
        foreach (['cart', 'product', 'products', 'kind', 'selection', 'history', 'history_ids'] as $parameter) {
            if ($this->request->getParam($parameter) !== null) {
                return [];
            }
        }
        $group = $this->scope->audience($store);
        if ($group === null) {
            return [];
        }
        $id = $ids[0];
        $row = $this->catalog->lookup($store, [$id => ['product_id' => $id]], $group)[$id] ?? null;
        if (!$row || $this->chart->listingKey($row) !== $key) {
            return [];
        }
        $offer = $this->publicOffer->presentation($store, $row, true);
        return isset($offer['price_chart']) ? [$id => $offer] : [];
    }

    /**
     * Route the validated request to a catalog selection, product list or current cart.
     *
     * @param Store $store
     * @return array
     */
    private function offers(Store $store): array
    {
        $group = $this->scope->audience($store);
        if ($group === null) {
            return [];
        }
        $cartIds = $this->ids($this->request->getParam('cart'));
        if ($cartIds) {
            $quoteId = (int)$this->checkout->getQuoteId();
            $quote = $quoteId ? $this->quotes->getActive($quoteId) : null;
            return $quote instanceof Quote ? $this->cart->lookup($store, $quote, $cartIds, $group) : [];
        }
        $parent = $this->ids($this->request->getParam('product'));
        if (count($parent) === 1) {
            return $this->selection($store, reset($parent), $group);
        }
        $requests = [];
        foreach ($this->ids($this->request->getParam('products')) as $id) {
            $requests[$id] = ['product_id' => $id];
        }
        return $this->catalog->lookup($store, $requests, $group);
    }

    /**
     * Resolve a storefront selection without accepting a shopper-supplied price.
     *
     * @param Store $store
     * @param int $id The public parent product ID
     * @param int $groupId The authenticated storefront audience
     * @return array
     */
    private function selection(Store $store, int $id, int $groupId): array
    {
        $kind = $this->request->getParam('kind');
        $value = $this->request->getParam('selection');
        if (($groupId > 0 && $kind !== 'configurable')
            || !is_string($value) || strlen($value) > 800 || !preg_match('/\A[0-9:,]+\z/', $value)
        ) {
            return [];
        }
        $parts = explode(',', $value);
        if (count($parts) > Selection::MAX_COMPONENTS) {
            return [];
        }
        $requests = [];
        switch ($kind) {
            case 'grouped':
                foreach ($this->ids($value) as $child) {
                    $requests[$child] = ['product_id' => $id, 'grouped_item_id' => $child];
                }
                break;
            case 'configurable':
                $requests[$id] = ['product_id' => $id, 'attributes' => []];
                foreach ($parts as $part) {
                    $pair = explode(':', $part);
                    if (count($pair) !== 2) {
                        return [];
                    }
                    $requests[$id]['attributes'][] = ['attribute_id' => $pair[0], 'value_id' => $pair[1]];
                }
                break;
            case 'bundle':
                $requests[$id] = ['product_id' => $id, 'bundle' => []];
                foreach ($parts as $part) {
                    $pair = explode(':', $part);
                    if (!in_array(count($pair), [2, 3], true)) {
                        return [];
                    }
                    $requests[$id]['bundle'][] = [
                        'option_id' => (int)$pair[0],
                        'selection_id' => (int)$pair[1],
                        'quantity' => isset($pair[2]) ? (int)$pair[2] : null,
                    ];
                }
                break;
        }
        return $this->catalog->lookup($store, $requests, $groupId);
    }

    /**
     * Parse a bounded list of positive entity IDs from a query parameter.
     *
     * @param mixed $value
     * @return int[]
     */
    private function ids(mixed $value): array
    {
        if (!is_string($value) || strlen($value) > CatalogOffers::MAX_BATCH * 11
            || !preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*\z/', $value)
        ) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', explode(',', $value))));
        return count($ids) > CatalogOffers::MAX_BATCH ? [] : $ids;
    }
}
