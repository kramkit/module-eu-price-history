<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Surface;

use KramKit\EuPriceHistory\Model\Audience;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Model\Context;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Tax\Model\Config as TaxConfig;

class Scope
{
    public const GROUP_DISPLAY = 'kramkit_eu_price_history/general/group_display';
    public const DISPLAY_PATH = 'kramkit_eu_price_history/general/display';
    public const MARKET_PATH = 'kramkit_eu_price_history/general/market';
    /**
     * Provide storefront configuration and the current shopper context.
     *
     * @param ScopeConfigInterface $config
     * @param Manager $modules
     * @param HttpContext $context
     * @param Session $customer
     * @param Audience $audience
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly Manager $modules,
        private readonly HttpContext $context,
        private readonly Session $customer,
        private readonly Audience $audience
    ) {
    }

    /**
     * Check that the store opted in and uses an eligible catalog context.
     *
     * @param Store $store
     * @return bool
     */
    public function supports(Store $store): bool
    {
        return $store->getId() > 0 && $store->isActive()
            && $this->config->isSetFlag(self::DISPLAY_PATH, ScopeInterface::SCOPE_STORE, $store->getId())
            && !$this->config->isSetFlag('tax/weee/enable', ScopeInterface::SCOPE_STORE, $store->getId())
            && !$this->modules->isEnabled('Magento_CatalogStaging')
            && !$this->modules->isEnabled('Magento_CatalogPermissions')
            && !$this->modules->isEnabled('Magento_SharedCatalog');
    }

    /**
     * Check the Magento HTTP context that varies full-page cache by shopper group.
     *
     * @return bool
     */
    public function guestContext(): bool
    {
        return !$this->context->getValue(Context::CONTEXT_AUTH)
            && (int)$this->context->getValue(Context::CONTEXT_GROUP) === GroupInterface::NOT_LOGGED_IN_ID;
    }

    /**
     * Limit cached placeholders to enabled contexts without consulting a customer session.
     *
     * @param Store $store
     * @return bool
     */
    public function canMark(Store $store): bool
    {
        return $this->supports($store) && ($this->guestContext()
            || $this->config->isSetFlag(self::GROUP_DISPLAY, ScopeInterface::SCOPE_STORE, $store->getId()));
    }

    /**
     * Verify guest access again against the live customer session.
     *
     * @return bool
     */
    public function guest(): bool
    {
        return $this->guestContext() && !$this->customer->isLoggedIn()
            && (int)$this->customer->getCustomerGroupId() === GroupInterface::NOT_LOGGED_IN_ID;
    }

    /**
     * Resolve the live audience independently of any group or customer ID supplied in a request.
     *
     * @param Store $store
     * @return int|null
     */
    public function audience(Store $store): ?int
    {
        if ($this->guest()) {
            return 0;
        }
        if (!$this->config->isSetFlag(self::GROUP_DISPLAY, ScopeInterface::SCOPE_STORE, $store->getId())
            || !$this->context->getValue(Context::CONTEXT_AUTH) || !$this->customer->isLoggedIn()
        ) {
            return null;
        }
        $id = (int)$this->customer->getCustomerId();
        $group = (int)$this->customer->getCustomerGroupId();
        return $id > 0 && $group > 0 && (int)$this->context->getValue(Context::CONTEXT_GROUP) === $group
            && $this->audience->allowed((int)$store->getWebsiteId(), $group, $id) ? $group : null;
    }

    /**
     * Reject cross-session and anonymous carts in an authenticated request.
     *
     * @param int $customerId
     * @return bool
     */
    public function ownsCart(int $customerId): bool
    {
        return $customerId > 0 && $this->customer->isLoggedIn()
            && $customerId === (int)$this->customer->getCustomerId();
    }

    /**
     * Allow only an anonymous GraphQL context in the guest session.
     *
     * @param int|null $type
     * @param int|null $id
     * @return bool
     */
    public function guestApi(?int $type, ?int $id): bool
    {
        return $type === UserContextInterface::USER_TYPE_GUEST && !$id && $this->guest();
    }

    /**
     * Require each known tax destination to agree with the dedicated catalog country.
     *
     * @param Store $store
     * @return string
     */
    public function catalogCountry(Store $store): string
    {
        $country = (string)$this->config->getValue(
            TaxConfig::CONFIG_XML_PATH_DEFAULT_COUNTRY,
            ScopeInterface::SCOPE_STORE,
            $store->getId()
        );
        $billing = $this->customer->getDefaultTaxBillingAddress();
        $shipping = $this->customer->getDefaultTaxShippingAddress();
        foreach ([$billing, $shipping] as $address) {
            if ($address && (!is_array($address) || ($address['country_id'] ?? null) !== $country)) {
                return '';
            }
        }
        return $country;
    }

    /**
     * Require an allowed currency with an available current exchange rate.
     *
     * @param Store $store
     * @param string $currency
     * @return bool
     */
    public function currencyVerified(Store $store, string $currency): bool
    {
        return in_array($currency, $store->getAvailableCurrencyCodes(true), true)
            && ($currency === $store->getBaseCurrencyCode()
                || (float)$store->getBaseCurrency()->getRate($currency) > 0);
    }

    /**
     * Read the configured offer market for this store view.
     *
     * @param Store $store
     * @return string
     */
    public function market(Store $store): string
    {
        return (string)$this->config->getValue(self::MARKET_PATH, ScopeInterface::SCOPE_STORE, $store->getId());
    }

    /**
     * Check whether the store exposes its gross catalog amount to the shopper.
     *
     * @param Store $store
     * @return bool
     */
    public function catalogGrossDisplay(Store $store): bool
    {
        return in_array(
            (int)$this->config->getValue('tax/display/type', ScopeInterface::SCOPE_STORE, $store->getId()),
            [TaxConfig::DISPLAY_TYPE_INCLUDING_TAX, TaxConfig::DISPLAY_TYPE_BOTH],
            true
        );
    }
}
