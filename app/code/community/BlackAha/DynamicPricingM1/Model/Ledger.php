<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Persistence: result ledger, nonce registry and per-update locks.
 *
 * Database access for the module's own tables. A database failure is never turned
 * into a result: it is thrown, so that the request is answered with a server error
 * instead.
 */
class BlackAha_DynamicPricingM1_Model_Ledger implements BlackAha_DynamicPricingM1_Model_NonceRegistryInterface
{
    const LEDGER_ENTITY = 'blackaha_dynamicpricingm1/ledger';
    const NONCE_ENTITY = 'blackaha_dynamicpricingm1/nonce';

    /** Seconds a nonce is kept, comfortably above the required minimum. */
    const NONCE_RETENTION = 3600;

    /**
     * The recorded result of an update, or null when it was never concluded.
     *
     * @param string $updateId
     * @return array|null
     * @throws BlackAha_DynamicPricingM1_Exception_Http On database failure.
     */
    public function getResult($updateId)
    {
        try {
            $connection = $this->connection();
            $row = $connection->fetchRow(
                $connection->select()
                    ->from(
                        $this->table(self::LEDGER_ENTITY),
                        array('update_id', 'status', 'applied_price', 'reference', 'message')
                    )
                    ->where('update_id = ?', $updateId)
            );
        } catch (Throwable $e) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                503,
                'storage_unavailable',
                'The result ledger could not be read.'
            );
        }

        if (!$row) {
            return null;
        }

        $result = BlackAha_DynamicPricingM1_Model_Protocol::STATUS_APPLIED === $row['status']
            ? BlackAha_DynamicPricingM1_Model_Protocol::applied((float) $row['applied_price'], $row['reference'])
            : BlackAha_DynamicPricingM1_Model_Protocol::failed((string) $row['message'], $row['reference']);

        return array_merge(array('update_id' => $row['update_id']), $result);
    }

    /**
     * Records the final result of an update.
     *
     * @param string $updateId
     * @param string $batchId
     * @param string $sku
     * @param array $result Result, as built by Protocol::applied() or Protocol::failed().
     * @return void
     * @throws BlackAha_DynamicPricingM1_Exception_Http On database failure.
     */
    public function saveResult($updateId, $batchId, $sku, array $result)
    {
        $applied = BlackAha_DynamicPricingM1_Model_Protocol::STATUS_APPLIED === $result['status'];

        try {
            $this->connection()->insert(
                $this->table(self::LEDGER_ENTITY),
                array(
                    'update_id' => $updateId,
                    'batch_id' => $batchId,
                    'sku' => Mage::helper('blackaha_dynamicpricingm1')->truncate($sku, 191),
                    'status' => $result['status'],
                    'applied_price' => $applied
                        ? BlackAha_DynamicPricingM1_Model_Protocol::numberToString($result['applied_price'])
                        : null,
                    'reference' => isset($result['reference']) ? $result['reference'] : null,
                    'message' => isset($result['message']) ? $result['message'] : null,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                )
            );
        } catch (Throwable $e) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                500,
                'storage_unavailable',
                'The result could not be recorded.'
            );
        }
    }

    /**
     * Records a nonce.
     *
     * The primary key makes this atomic: of two identical requests, only one inserts.
     *
     * @param string $nonce
     * @param int $now
     * @return bool
     * @throws BlackAha_DynamicPricingM1_Exception_Http On database failure.
     */
    public function rememberNonce($nonce, $now)
    {
        try {
            $connection = $this->connection();
            $statement = $connection->query(
                // phpcs:ignore Magento2.SQL.RawQuery -- INSERT IGNORE has no query builder equivalent in Magento 1
                'INSERT IGNORE INTO ' . $connection->quoteIdentifier($this->table(self::NONCE_ENTITY))
                . ' (' . $connection->quoteIdentifier('nonce') . ', ' . $connection->quoteIdentifier('seen_at') . ')'
                . ' VALUES (?, ?)',
                array($nonce, (int) $now)
            );
            $inserted = $statement->rowCount();
        } catch (Throwable $e) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                503,
                'storage_unavailable',
                'The nonce could not be recorded.'
            );
        }

        return 1 === (int) $inserted;
    }

    /**
     * Takes the lock of an update without waiting.
     *
     * Returns false when another request holds it. A MySQL named lock: it is released
     * when the connection ends, even if the request dies half way.
     *
     * @param string $updateId
     * @return bool
     */
    public function acquireLock($updateId)
    {
        try {
            return 1 === (int) $this->connection()->fetchOne(
                'SELECT GET_LOCK(?, 0)',
                array($this->lockName($updateId))
            );
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Releases the lock of an update.
     *
     * @param string $updateId
     * @return void
     */
    public function releaseLock($updateId)
    {
        try {
            $this->connection()->fetchOne('SELECT RELEASE_LOCK(?)', array($this->lockName($updateId)));
        // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- the lock ends with the connection anyway
        } catch (Throwable $e) {
            // The lock ends with the connection anyway.
        }
    }

    /**
     * Lock name: unique to the installation and to the update, at most 64 characters.
     *
     * @param string $updateId
     * @return string
     */
    private function lockName($updateId)
    {
        $installation = (string) Mage::getConfig()->getNode('global/resources/default_setup/connection/dbname')
            . '|' . (string) Mage::getConfig()->getTablePrefix();

        return 'bdp_' . substr(hash('sha256', $installation), 0, 12)
            . '_' . substr(hash('sha256', (string) $updateId), 0, 40);
    }

    /**
     * The most recent recorded results, newest first.
     *
     * @param int $limit
     * @return array[]
     */
    public function recent($limit)
    {
        $connection = $this->connection();

        return $connection->fetchAll(
            $connection->select()
                ->from(
                    $this->table(self::LEDGER_ENTITY),
                    array('update_id', 'sku', 'status', 'applied_price', 'reference', 'message', 'created_at')
                )
                ->order('created_at DESC')
                ->limit((int) $limit)
        );
    }

    /**
     * Deletes results and nonces that are no longer needed.
     *
     * @param int $days Days recorded results are kept, at least 1.
     * @return void
     */
    public function cleanup($days)
    {
        $connection = $this->connection();

        $connection->delete(
            $this->table(self::LEDGER_ENTITY),
            array('created_at < ?' => gmdate('Y-m-d H:i:s', time() - max(1, (int) $days) * 86400))
        );

        $connection->delete(
            $this->table(self::NONCE_ENTITY),
            array('seen_at < ?' => time() - self::NONCE_RETENTION)
        );
    }

    /**
     * Real name of a table entity, with the table prefix.
     *
     * @param string $entity
     * @return string
     */
    private function table($entity)
    {
        return Mage::getSingleton('core/resource')->getTableName($entity);
    }

    /**
     * The write connection.
     *
     * @return Varien_Db_Adapter_Interface
     */
    private function connection()
    {
        return Mage::getSingleton('core/resource')->getConnection('core_write');
    }
}
