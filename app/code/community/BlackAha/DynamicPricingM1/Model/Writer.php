<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Sets a product's price and confirms what customers now pay.
 *
 * "Applied" means the price a guest pays (before tax, for one unit) is the
 * requested price at the time of answering. The writer never converts currencies,
 * never rounds, and never reports success on anything but a price read back from
 * the store.
 *
 * A product without a running special price gets the new price as its price. A
 * product with one keeps its price and gets the new price as its special price
 * when it is below the price; a new price at or above the price replaces the
 * price and ends the special price.
 */
class BlackAha_DynamicPricingM1_Model_Writer
{
    /** Decimals a Magento 1 price is kept with. */
    const PRICE_PRECISION = 2;

    /** Registry key of the catalog price rule observer, which caches rule prices for the request. */
    const CATALOGRULE_OBSERVER_KEY = '_singleton/catalogrule/observer';

    /**
     * Applies a price.
     *
     * @param Mage_Catalog_Model_Product $product Product loaded in the scope's read store.
     * @param array $item Validated item: update_id, sku, target_price, currency.
     * @param array $scope Price scope, see PriceScope::resolve().
     * @return array Applied or failed result.
     * @throws BlackAha_DynamicPricingM1_Exception_Http When the outcome is unknown and must not be recorded.
     */
    public function apply(Mage_Catalog_Model_Product $product, array $item, array $scope)
    {
        $helper = Mage::helper('blackaha_dynamicpricingm1');
        $productId = (int) $product->getId();
        $reference = 'm1:' . $productId;
        $target = $item['target_price'];
        $price = BlackAha_DynamicPricingM1_Model_Protocol::numberToString($target);

        if (null !== $scope['error']) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed($scope['error'], $reference);
        }

        $storeCurrency = $scope['currency'];
        $currency = null === $item['currency'] ? '' : strtoupper(trim($item['currency']));

        if ('' === $currency) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__('The update did not say which currency the price is in, so the price was not changed.'),
                $reference
            );
        }

        if ($currency !== $storeCurrency) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                    'The price is in %s but the store\'s base currency is %s. Prices are never converted automatically, so the price was not changed.',
                    $currency,
                    $storeCurrency
                ),
                $reference
            );
        }

        if ($target < 0) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__('A price cannot be negative, so the price was not changed.'),
                $reference
            );
        }

        if (abs(round($target, self::PRICE_PRECISION) - $target) > 0.0000001) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                    'The price %s has more decimals than the store shows (%d). Prices are never rounded automatically, so the price was not changed.',
                    $price,
                    self::PRICE_PRECISION
                ),
                $reference
            );
        }

        // Lets another module protect a product: set "allowed" to false, and "reason" to say why.
        $transport = new Varien_Object(array('allowed' => true, 'reason' => ''));
        Mage::dispatchEvent(
            'blackaha_dynamic_pricing_allow_price_update',
            array('transport' => $transport, 'product' => $product, 'item' => $item)
        );

        if (true !== $transport->getData('allowed')) {
            $reason = (string) $transport->getData('reason');

            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                '' !== $reason
                    ? $reason
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                    : $helper->__('This product is protected from automatic price updates by the store, so the price was not changed.'),
                $reference
            );
        }

        if ($this->sellsAt($product, $target)) {
            return BlackAha_DynamicPricingM1_Model_Protocol::applied($target, $reference);
        }

        $specialActive = $this->hasActiveSpecialPrice($product, $scope['read_store_id']);

        if ($specialActive && $target < (float) $product->getData('price')) {
            // A running special price and a price below the regular one: the special price becomes
            // the new price, the regular price stays, so the product still shows as discounted.
            $data = array('special_price' => $price);
        } else {
            // A price at or above the regular one ends a running special price: customers must see exactly this price.
            $data = array('price' => $price);
            if ($specialActive) {
                $data['special_price'] = null;
            }
        }

        try {
            // The admin's "Update attributes" path: spreads to every store view of the website when
            // prices are set per website, and refreshes the indexes that run on save.
            Mage::getSingleton('catalog/product_action')->updateAttributes(
                array($productId),
                $data,
                $scope['write_store_id']
            );
        } catch (Throwable $e) {
            // The write is rolled back or unknown: answered with a server error, never recorded.
            $helper->log('Price write failed for product ' . $productId . ': ' . $e->getMessage(), Zend_Log::ERR);
            throw new BlackAha_DynamicPricingM1_Exception_Http(500, 'write_failed', 'The price could not be saved.');
        }

        $this->refresh($product);

        try {
            /** @var Mage_Catalog_Model_Product $saved */
            $saved = Mage::getModel('catalog/product')->setStoreId((int) $scope['read_store_id'])->load($productId);
        } catch (Throwable $e) {
            $saved = null;
        }

        if (!$saved || !$saved->getId()) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                500,
                'write_unconfirmed',
                'The price could not be confirmed after saving.'
            );
        }

        if ($this->sellsAt($saved, $target)) {
            Mage::dispatchEvent(
                'blackaha_dynamic_pricing_price_applied',
                array('product' => $saved, 'price' => $target, 'item' => $item)
            );

            return BlackAha_DynamicPricingM1_Model_Protocol::applied($target, $reference);
        }

        $effective = $this->effectivePrice($saved);

        return BlackAha_DynamicPricingM1_Model_Protocol::failed(
            $helper->__(
                // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                'The store did not keep the new price: %s was saved but the product sells at %s. A catalog price rule, a tier price or another extension may be changing it.',
                $price,
                null === $effective
                    ? '-'
                    : BlackAha_DynamicPricingM1_Model_Protocol::numberToString(
                        BlackAha_DynamicPricingM1_Model_Protocol::normalizeNumber($effective)
                    )
            ),
            $reference
        );
    }

    /**
     * Whether the price a guest pays for one unit is the given amount.
     *
     * @param Mage_Catalog_Model_Product $product
     * @param int|float $amount
     * @return bool
     */
    private function sellsAt(Mage_Catalog_Model_Product $product, $amount)
    {
        $effective = $this->effectivePrice($product);

        return null !== $effective && BlackAha_DynamicPricingM1_Model_Protocol::samePrice($effective, $amount);
    }

    /**
     * The price a guest pays for one unit, in base currency, before tax: the lowest of
     * price, special price and tier price, after catalog price rules. Null when the
     * product has no price.
     *
     * @param Mage_Catalog_Model_Product $product
     * @return float|null
     */
    private function effectivePrice(Mage_Catalog_Model_Product $product)
    {
        $price = $product->getData('price');
        if (null === $price || '' === $price) {
            return null;
        }

        $product->setCustomerGroupId(Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);

        return (float) $product->getPriceModel()->getFinalPrice(1, $product);
    }

    /**
     * Whether a special price is set and its dates include today.
     *
     * @param Mage_Catalog_Model_Product $product
     * @param int $storeId
     * @return bool
     */
    private function hasActiveSpecialPrice(Mage_Catalog_Model_Product $product, $storeId)
    {
        $special = $product->getData('special_price');

        if (null === $special || '' === $special) {
            return false;
        }

        return (bool) Mage::app()->getLocale()->isStoreDateInInterval(
            (int) $storeId,
            $product->getData('special_from_date'),
            $product->getData('special_to_date')
        );
    }

    /**
     * Brings catalog price rules, the price index and the page caches up to date.
     *
     * Saving through "Update attributes" already reindexes when the indexes are set
     * to "Update on Save"; with "Manual Update" they follow on the next reindex.
     *
     * @param Mage_Catalog_Model_Product $product
     * @return void
     */
    private function refresh(Mage_Catalog_Model_Product $product)
    {
        $helper = Mage::helper('blackaha_dynamicpricingm1');
        $productId = (int) $product->getId();

        // Catalog price rules keep their own prices, computed from the product price:
        // recompute them for this product, as saving it in the admin does.
        try {
            if ($this->hasActiveCatalogRules()) {
                Mage::getModel('catalogrule/rule')->applyAllRulesToProduct($product);
            }
        } catch (Throwable $e) {
            $helper->log('Catalog price rules could not be applied to product ' . $productId . ': ' . $e->getMessage());
        }

        // The rule observer remembers the rule prices it read during this request; forget them,
        // so that the price read back is the one customers now pay.
        Mage::unregister(self::CATALOGRULE_OBSERVER_KEY);

        try {
            Mage::app()->cleanCache(array(Mage_Catalog_Model_Product::CACHE_TAG . '_' . $productId));
        } catch (Throwable $e) {
            // The price is saved; the cache expires on its own.
            $helper->log('Cache could not be cleaned for product ' . $productId . ': ' . $e->getMessage());
        }
    }

    /**
     * Whether any catalog price rule is active.
     *
     * Stores without rules then skip recomputing them.
     *
     * @return bool
     */
    private function hasActiveCatalogRules()
    {
        return Mage::getResourceModel('catalogrule/rule_collection')
            ->addFieldToFilter('is_active', 1)
            ->getSize() > 0;
    }
}
