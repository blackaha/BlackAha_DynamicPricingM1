<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Finds the one product an update is for: SKU to exactly one product that has a
 * price of its own.
 */
class BlackAha_DynamicPricingM1_Model_Resolver
{
    /**
     * Product types whose price is their own: simple, virtual, downloadable.
     *
     * @var string[]
     */
    private static $pricedTypes = array('simple', 'virtual', 'downloadable');

    /**
     * Product types whose price is that of their children.
     *
     * @var string[]
     */
    private static $compositeTypes = array('configurable', 'bundle', 'grouped');

    /**
     * Resolves a SKU.
     *
     * Never picks one of several matches, and never targets a configurable, bundle
     * or grouped product: their price is that of their children.
     *
     * @param string $sku SKU to look for.
     * @param int $storeId Store view the product is loaded in.
     * @return Mage_Catalog_Model_Product|array The product, or a failed result explaining why there is none.
     * @throws BlackAha_DynamicPricingM1_Exception_Http On database failure.
     */
    public function resolve($sku, $storeId)
    {
        $helper = Mage::helper('blackaha_dynamicpricingm1');

        // Magento keeps SKUs unique on save only; an import can still leave duplicates,
        // which must be reported rather than resolved by picking one.
        try {
            $resource = Mage::getSingleton('core/resource');
            $connection = $resource->getConnection('core_read');
            $ids = $connection->fetchCol(
                $connection->select()
                    ->distinct()
                    ->from($resource->getTableName('catalog/product'), array('entity_id'))
                    ->where('sku = ?', $sku)
                    ->limit(100)
            );
        } catch (Throwable $e) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                503,
                'storage_unavailable',
                'The product catalog could not be read.'
            );
        }

        $count = count($ids);

        if (0 === $count) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__('No product with SKU "%s" was found in the store.', $sku)
            );
        }

        if ($count > 1) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                    'SKU "%s" is used by %d products in the store. It must identify exactly one, so the price was not changed.',
                    $sku,
                    $count
                )
            );
        }

        $productId = (int) reset($ids);
        $reference = 'm1:' . $productId;

        /** @var Mage_Catalog_Model_Product $product */
        $product = Mage::getModel('catalog/product')->setStoreId((int) $storeId)->load($productId);

        if (!$product->getId()) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__('The product with SKU "%s" could not be loaded.', $sku),
                $reference
            );
        }

        $type = (string) $product->getTypeId();

        if (in_array($type, self::$compositeTypes, true)) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                    'SKU "%s" belongs to a %s product, which has no price of its own. Use the SKU of one of its simple products.',
                    $sku,
                    $type
                ),
                $reference
            );
        }

        if (!in_array($type, self::$pricedTypes, true)) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                    'The product with SKU "%s" is of type "%s". Only simple, virtual and downloadable products can be updated.',
                    $sku,
                    $type
                ),
                $reference
            );
        }

        return $product;
    }
}
