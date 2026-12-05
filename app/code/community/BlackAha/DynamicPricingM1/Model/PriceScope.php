<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Where prices are written and read, and in which currency.
 *
 * Settles exactly one price scope, following Catalog > Price > Catalog Price Scope.
 * Global: prices are written on the default values (store 0) and checked on the
 * default store view. Website: prices are written on one chosen website, never on
 * all of them at once, and checked on its default store view.
 */
class BlackAha_DynamicPricingM1_Model_PriceScope
{
    /**
     * The scope prices are applied in.
     *
     * @return array Keys write_store_id, read_store_id, website_id, website_name, currency, error (string|null).
     */
    public function resolve()
    {
        $scope = array(
            'write_store_id' => Mage_Core_Model_App::ADMIN_STORE_ID,
            'read_store_id' => 0,
            'website_id' => 0,
            'website_name' => '',
            'currency' => '',
            'error' => null,
        );

        if (!$this->isPerWebsite()) {
            $store = Mage::app()->getDefaultStoreView();

            $scope['read_store_id'] = $store ? (int) $store->getId() : 0;
            $scope['currency'] = strtoupper(
                (string) Mage::getStoreConfig(
                    Mage_Directory_Model_Currency::XML_PATH_CURRENCY_BASE,
                    Mage_Core_Model_App::ADMIN_STORE_ID
                )
            );

            return $scope;
        }

        $websiteId = Mage::getSingleton('blackaha_dynamicpricingm1/settings')->getWebsiteId();
        $websites = Mage::app()->getWebsites();

        // With a single website there is nothing to choose.
        if (0 === $websiteId && 1 === count($websites)) {
            $only = reset($websites);
            $websiteId = (int) $only->getId();
        }

        $website = $websiteId && isset($websites[$websiteId]) ? $websites[$websiteId] : null;
        $store = $website ? $website->getDefaultStore() : null;

        if (!$website || !$store || !$store->getId()) {
            $scope['error'] = Mage::helper('blackaha_dynamicpricingm1')->__(
                // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                'The store sets prices per website, and no website is chosen for price updates in System > Configuration > BlackAha > Dynamic Pricing, so the price was not changed.'
            );

            return $scope;
        }

        $scope['write_store_id'] = (int) $store->getId();
        $scope['read_store_id'] = (int) $store->getId();
        $scope['website_id'] = (int) $website->getId();
        $scope['website_name'] = (string) $website->getName();
        $scope['currency'] = strtoupper((string) $website->getBaseCurrencyCode());

        return $scope;
    }

    /**
     * Whether the catalog price scope is "Website".
     *
     * @return bool
     */
    public function isPerWebsite()
    {
        return Mage_Core_Model_Store::PRICE_SCOPE_WEBSITE === (int) Mage::getStoreConfig(
            Mage_Core_Model_Store::XML_PATH_PRICE_SCOPE,
            Mage_Core_Model_App::ADMIN_STORE_ID
        );
    }
}
