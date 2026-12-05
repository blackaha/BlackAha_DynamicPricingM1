<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/** @var Mage_Core_Model_Resource_Setup $installer */
$installer = $this;
$installer->startSetup();
$connection = $installer->getConnection();

$ledgerTable = $installer->getTable('blackaha_dynamicpricingm1/ledger');
if (!$connection->isTableExists($ledgerTable)) {
    $table = $connection->newTable($ledgerTable)
        ->addColumn('update_id', Varien_Db_Ddl_Table::TYPE_TEXT, 64, array(
            'nullable' => false,
            'primary' => true,
        ), 'Update id sent by the pricing service')
        ->addColumn('batch_id', Varien_Db_Ddl_Table::TYPE_TEXT, 64, array(
            'nullable' => false,
            'default' => '',
        ), 'Batch that concluded the update')
        ->addColumn('sku', Varien_Db_Ddl_Table::TYPE_TEXT, 191, array(
            'nullable' => false,
            'default' => '',
        ), 'SKU')
        ->addColumn('status', Varien_Db_Ddl_Table::TYPE_TEXT, 16, array(
            'nullable' => false,
        ), 'applied or failed')
        ->addColumn('applied_price', Varien_Db_Ddl_Table::TYPE_DECIMAL, '26,8', array(
            'nullable' => true,
        ), 'Price now in effect')
        ->addColumn('reference', Varien_Db_Ddl_Table::TYPE_TEXT, 200, array(
            'nullable' => true,
        ), 'Store reference')
        ->addColumn('message', Varien_Db_Ddl_Table::TYPE_TEXT, '64k', array(
            'nullable' => true,
        ), 'Reason of a failure')
        ->addColumn('created_at', Varien_Db_Ddl_Table::TYPE_DATETIME, null, array(
            'nullable' => false,
        ), 'Concluded at, UTC')
        ->addIndex($installer->getIdxName($ledgerTable, array('created_at')), array('created_at'))
        ->setComment('BlackAha Dynamic Pricing: final result of each update');
    $connection->createTable($table);
}

$nonceTable = $installer->getTable('blackaha_dynamicpricingm1/nonce');
if (!$connection->isTableExists($nonceTable)) {
    $table = $connection->newTable($nonceTable)
        ->addColumn('nonce', Varien_Db_Ddl_Table::TYPE_TEXT, 32, array(
            'nullable' => false,
            'primary' => true,
        ), 'Nonce')
        ->addColumn('seen_at', Varien_Db_Ddl_Table::TYPE_INTEGER, null, array(
            'unsigned' => true,
            'nullable' => false,
        ), 'Unix time')
        ->addIndex($installer->getIdxName($nonceTable, array('seen_at')), array('seen_at'))
        ->setComment('BlackAha Dynamic Pricing: nonces already received');
    $connection->createTable($table);
}

$installer->endSetup();
