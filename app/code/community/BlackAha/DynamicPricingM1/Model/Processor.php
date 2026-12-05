<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Applies a verified batch. For each item: recorded result, else lock, resolve,
 * write, record.
 */
class BlackAha_DynamicPricingM1_Model_Processor
{
    /**
     * Processes every item of a batch and returns one result per item, in order.
     *
     * An update id that was already concluded is answered from the ledger and never
     * written twice. There is no partial answer: anything that prevents a complete
     * one is thrown.
     *
     * @param array $request Verified request.
     * @return array[]
     * @throws BlackAha_DynamicPricingM1_Exception_Http When the batch cannot be completed now.
     */
    public function process(array $request)
    {
        /** @var BlackAha_DynamicPricingM1_Model_Ledger $ledger */
        $ledger = Mage::getSingleton('blackaha_dynamicpricingm1/ledger');
        $deadline = microtime(true) + BlackAha_DynamicPricingM1_Model_Protocol::TIME_BUDGET;
        $scope = Mage::getSingleton('blackaha_dynamicpricingm1/priceScope')->resolve();
        $results = array();

        foreach ($request['items'] as $item) {
            $updateId = $item['update_id'];

            // Out of time: what is already recorded stays recorded; the rest is left for a later request.
            if (microtime(true) >= $deadline) {
                throw new BlackAha_DynamicPricingM1_Exception_Http(
                    503,
                    'out_of_time',
                    'The batch could not be completed in time.'
                );
            }

            $result = $ledger->getResult($updateId);
            if (null !== $result) {
                $results[] = $result;
                continue;
            }

            if (!$ledger->acquireLock($updateId)) {
                throw new BlackAha_DynamicPricingM1_Exception_Http(
                    503,
                    'update_in_progress',
                    'This update is being processed by another request.'
                );
            }

            try {
                // Again, now that no other request can conclude it.
                $result = $ledger->getResult($updateId);

                if (null === $result) {
                    // phpcs:ignore Magento2.Performance.ForeachArrayMerge -- merges two small arrays per item, nothing accumulates
                    $result = array_merge(array('update_id' => $updateId), $this->limit($this->apply($item, $scope)));
                    $ledger->saveResult($updateId, $request['batch_id'], (string) $item['sku'], $result);
                }

                $results[] = $result;
            } finally {
                $ledger->releaseLock($updateId);
            }
        }

        return $results;
    }

    /**
     * Applies one item.
     *
     * @param array $item
     * @param array $scope
     * @return array Applied or failed result.
     */
    private function apply(array $item, array $scope)
    {
        $helper = Mage::helper('blackaha_dynamicpricingm1');

        if (null === $item['sku'] || '' === trim($item['sku'])) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__('The update did not include a SKU, so no product could be matched.')
            );
        }

        $product = Mage::getSingleton('blackaha_dynamicpricingm1/resolver')->resolve(
            $item['sku'],
            $scope['read_store_id']
        );

        if (is_array($product)) {
            return $product;
        }

        if (!$product instanceof Mage_Catalog_Model_Product) {
            return BlackAha_DynamicPricingM1_Model_Protocol::failed(
                $helper->__('The product with SKU "%s" could not be loaded.', $item['sku'])
            );
        }

        return Mage::getSingleton('blackaha_dynamicpricingm1/writer')->apply($product, $item, $scope);
    }

    /**
     * Keeps the free-text fields within the lengths the protocol allows.
     *
     * @param array $result
     * @return array
     */
    private function limit(array $result)
    {
        $helper = Mage::helper('blackaha_dynamicpricingm1');

        if (isset($result['reference'])) {
            $result['reference'] = $helper->truncate(
                $result['reference'],
                BlackAha_DynamicPricingM1_Model_Protocol::MAX_REFERENCE_LENGTH
            );
        }

        if (isset($result['message'])) {
            $result['message'] = $helper->truncate(
                $result['message'],
                BlackAha_DynamicPricingM1_Model_Protocol::MAX_MESSAGE_LENGTH
            );
        }

        return $result;
    }
}
