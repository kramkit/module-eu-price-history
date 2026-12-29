<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Resolver;

use KramKit\EuPriceHistory\Model\Surface\CatalogOffers;
use KramKit\EuPriceHistory\Model\Surface\PublicOffer;
use KramKit\EuPriceHistory\Model\Surface\Scope;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Model\Store;
use Psr\Log\LoggerInterface;

class PriceHistory implements ResolverInterface
{
    /**
     * Connect the guest GraphQL field to the storefront decision and public projection.
     *
     * @param Scope $scope
     * @param CatalogOffers $catalog
     * @param PublicOffer $publicOffer
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Scope $scope,
        private readonly CatalogOffers $catalog,
        private readonly PublicOffer $publicOffer,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Resolve verified offers in input order and use null for unavailable offers.
     *
     * @param Field $field
     * @param mixed $context
     * @param ResolveInfo $info
     * @param array|null $value
     * @param array|null $args
     * @return array
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        $requests = $args['offers'] ?? [];
        $count = count($requests);
        if ($count > CatalogOffers::MAX_BATCH) {
            throw new GraphQlInputException(__('Request up to %1 offers at a time.', CatalogOffers::MAX_BATCH));
        }
        $output = array_fill(0, $count, null);
        if (!$context instanceof ContextInterface
            || !$this->scope->guestApi($context->getUserType(), $context->getUserId())
        ) {
            return $output;
        }
        $store = $context->getExtensionAttributes()->getStore();
        if (!$store instanceof Store) {
            return $output;
        }
        try {
            foreach ($this->catalog->lookup($store, $requests) as $index => $row) {
                $output[$index] = $this->publicOffer->data($row);
            }
        } catch (\Exception $exception) {
            $this->logger->warning('EU Price History GraphQL offer lookup failed.', ['exception' => $exception]);
        }
        return $output;
    }
}
