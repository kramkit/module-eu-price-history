<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Surface;

use Magento\Store\Model\Store;

/** Adapter for current guest catalog feeds with an independently calculated gross current amount. */
class FeedOffers
{
    /**
     * Use the same guest validation and projection for outbound feeds.
     *
     * @param CatalogOffers $catalog
     * @param Money $money
     * @param PublicOffer $publicOffer
     */
    public function __construct(
        private readonly CatalogOffers $catalog,
        private readonly Money $money,
        private readonly PublicOffer $publicOffer
    ) {
    }

    /**
     * Return optional reference fields for feed products that match the live guest offer.
     *
     * @param Store $store Current public origin store
     * @param array $grossByProductId Current payable prices in the feed currency, by Magento product ID
     * @return array<int, array> Current optional feed fields, by product ID
     */
    public function fields(Store $store, array $grossByProductId): array
    {
        $fields = [];
        foreach (array_chunk($grossByProductId, CatalogOffers::MAX_BATCH, true) as $batch) {
            $requests = [];
            foreach ($batch as $id => $amount) {
                $requests[$id] = ['product_id' => $id];
            }
            foreach ($this->catalog->lookup($store, $requests) as $id => $row) {
                if ($this->money->matches($batch[$id], $row['offer'])) {
                    $fields[$id] = $this->publicOffer->data($row);
                }
            }
        }
        return $fields;
    }
}
