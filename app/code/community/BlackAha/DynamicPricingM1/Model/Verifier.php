<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Request verification: runs the checks in their mandatory order and stops at the
 * first failure.
 *
 * Pure PHP apart from the nonce registry, so that it runs in the protocol tests.
 */
class BlackAha_DynamicPricingM1_Model_Verifier
{
    /** @var BlackAha_DynamicPricingM1_Model_NonceRegistryInterface */
    private $nonces;

    /**
     * @param BlackAha_DynamicPricingM1_Model_NonceRegistryInterface $nonces
     */
    public function __construct(BlackAha_DynamicPricingM1_Model_NonceRegistryInterface $nonces)
    {
        $this->nonces = $nonces;
    }

    /**
     * Verifies a request and returns its validated content.
     *
     * The order matters. The timestamp is checked before the signature so that stale
     * requests cost nothing, and a clock problem is answered with 400, not 401, as it
     * is not an authentication failure. The nonce is recorded last, only once the
     * request is known to be genuine.
     *
     * @param string $method HTTP method.
     * @param array $headers Keys batch_id, nonce, timestamp, signature; null when absent.
     * @param string $body Raw request body.
     * @param string $secret Stored signing secret, '' when none.
     * @param string $workspaceId Workspace this store is bound to, '' when not bound yet.
     * @param int $now Current Unix time on the sender's clock.
     * @return array Keys type, batch_id, nonce, timestamp, workspace_id, items.
     * @throws BlackAha_DynamicPricingM1_Exception_Http When a check fails.
     */
    public function verify($method, array $headers, $body, $secret, $workspaceId, $now)
    {
        // 1. Method.
        if ('POST' !== $method) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(405, 'method_not_allowed', 'Only POST is accepted.');
        }

        // 2. A secret is configured.
        if ('' === (string) $secret) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                503,
                'not_configured',
                'The store has no signing secret yet.'
            );
        }

        // 3. The four headers, well-formed.
        $batchId = isset($headers['batch_id']) ? $headers['batch_id'] : null;
        $nonce = isset($headers['nonce']) ? $headers['nonce'] : null;
        $timestamp = isset($headers['timestamp']) ? $headers['timestamp'] : null;
        $signature = isset($headers['signature']) ? $headers['signature'] : null;

        if (!BlackAha_DynamicPricingM1_Model_Protocol::isBatchId($batchId)
            || !BlackAha_DynamicPricingM1_Model_Protocol::isNonce($nonce)
            || !BlackAha_DynamicPricingM1_Model_Protocol::isTimestamp($timestamp)
            || !BlackAha_DynamicPricingM1_Model_Protocol::isSignature($signature)
        ) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                400,
                'invalid_headers',
                'A required header is missing or malformed.'
            );
        }

        // 4. Freshness.
        if (abs((int) $now - (int) $timestamp) > BlackAha_DynamicPricingM1_Model_Protocol::MAX_CLOCK_SKEW) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                400,
                'timestamp_out_of_range',
                'The request timestamp is too far from the store clock.'
            );
        }

        // 5. Signature, over the raw body bytes.
        $expected = BlackAha_DynamicPricingM1_Model_Protocol::signRequest($secret, $batchId, $nonce, $timestamp, $body);
        if (!hash_equals($expected, $signature)) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                401,
                'invalid_signature',
                'The request signature does not match.'
            );
        }

        // 6. Body shape, and headers equal to body.
        $payload = $this->parseBody($body, $batchId, $nonce, (int) $timestamp);

        // 7. The secret is used by the workspace it belongs to.
        if ('' !== (string) $workspaceId && !hash_equals((string) $workspaceId, $payload['workspace_id'])) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                401,
                'workspace_mismatch',
                'This store is connected to a different workspace.'
            );
        }

        // 8. Replay protection.
        // Recorded on this server's own clock, which is the one the cleanup uses.
        if (!$this->nonces->rememberNonce($nonce, time())) {
            throw new BlackAha_DynamicPricingM1_Exception_Http(
                400,
                'nonce_reused',
                'This request was already received.'
            );
        }

        return $payload;
    }

    /**
     * Validates the body. Unknown fields are ignored; missing or mistyped ones are rejected.
     *
     * @param string $body
     * @param string $batchId
     * @param string $nonce
     * @param string $timestamp
     * @return array
     * @throws BlackAha_DynamicPricingM1_Exception_Http When the body is not acceptable.
     */
    private function parseBody($body, $batchId, $nonce, $timestamp)
    {
        $data = json_decode((string) $body, true);

        if (!is_array($data)) {
            throw $this->invalidBody('The body is not a JSON object.');
        }

        $type = isset($data['type']) ? $data['type'] : null;
        if (BlackAha_DynamicPricingM1_Model_Protocol::TYPE_PRICE_UPDATE !== $type
            && BlackAha_DynamicPricingM1_Model_Protocol::TYPE_TEST !== $type
        ) {
            throw $this->invalidBody('Unknown type.');
        }

        if (!isset($data['batch_id'], $data['nonce'], $data['timestamp'])
            || $data['batch_id'] !== $batchId
            || $data['nonce'] !== $nonce
            || $data['timestamp'] !== $timestamp
        ) {
            throw $this->invalidBody('batch_id, nonce and timestamp must equal the headers.');
        }

        if (!isset($data['workspace_id']) || !is_string($data['workspace_id']) || '' === $data['workspace_id']) {
            throw $this->invalidBody('workspace_id is required.');
        }

        if (!isset($data['items']) || !is_array($data['items']) || !$this->isList($data['items'])) {
            throw $this->invalidBody('items must be an array.');
        }

        if (count($data['items']) > BlackAha_DynamicPricingM1_Model_Protocol::MAX_ITEMS) {
            throw $this->invalidBody('Too many items.');
        }

        // A test never carries items and never writes anything.
        if (BlackAha_DynamicPricingM1_Model_Protocol::TYPE_TEST === $type && array() !== $data['items']) {
            throw $this->invalidBody('A test must not contain items.');
        }

        $items = array();
        foreach ($data['items'] as $rawItem) {
            $item = $this->parseItem($rawItem);

            if (isset($items[$item['update_id']])) {
                throw $this->invalidBody('Duplicate update_id.');
            }

            $items[$item['update_id']] = $item;
        }

        return array(
            'type' => $type,
            'batch_id' => $batchId,
            'nonce' => $nonce,
            'timestamp' => $timestamp,
            'workspace_id' => $data['workspace_id'],
            'items' => array_values($items),
        );
    }

    /**
     * Validates one item.
     *
     * @param mixed $item
     * @return array Keys update_id, sku (string|null), target_price (int|float), currency (string|null).
     * @throws BlackAha_DynamicPricingM1_Exception_Http When the item is not acceptable.
     */
    private function parseItem($item)
    {
        if (!is_array($item)) {
            throw $this->invalidBody('Each item must be an object.');
        }

        $updateId = isset($item['update_id']) ? $item['update_id'] : null;
        if (!is_string($updateId)
            || '' === $updateId
            || $this->length($updateId) > BlackAha_DynamicPricingM1_Model_Protocol::MAX_UPDATE_ID_LENGTH
        ) {
            throw $this->invalidBody('update_id must be a string of 1 to 64 characters.');
        }

        if (!isset($item['product']) || !is_array($item['product'])) {
            throw $this->invalidBody('product is required.');
        }

        $sku = isset($item['product']['sku']) ? $item['product']['sku'] : null;
        if (null !== $sku && !is_string($sku)) {
            throw $this->invalidBody('product.sku must be a string.');
        }

        $targetPrice = isset($item['target_price']) ? $item['target_price'] : null;
        if (!$this->isNumber($targetPrice)) {
            throw $this->invalidBody('target_price must be a number.');
        }

        if (isset($item['previous_price']) && !$this->isNumber($item['previous_price'])) {
            throw $this->invalidBody('previous_price must be a number or null.');
        }

        $currency = isset($item['currency']) ? $item['currency'] : null;
        if (null !== $currency && !is_string($currency)) {
            throw $this->invalidBody('currency must be a string or null.');
        }

        return array(
            'update_id' => $updateId,
            'sku' => $sku,
            'target_price' => $targetPrice,
            'currency' => $currency,
        );
    }

    /**
     * Whether the value is a finite JSON number.
     *
     * @param mixed $value
     * @return bool
     */
    private function isNumber($value)
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    /**
     * Whether the array is a JSON array: keys 0, 1, 2… in order.
     *
     * @param array $value
     * @return bool
     */
    private function isList(array $value)
    {
        return array() === $value || array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * Length in characters of a UTF-8 string.
     *
     * @param string $value
     * @return int
     */
    private function length($value)
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        return (int) preg_match_all('/./su', $value);
    }

    /**
     * A 400 invalid_body error with the given message.
     *
     * @param string $message
     * @return BlackAha_DynamicPricingM1_Exception_Http
     */
    private function invalidBody($message)
    {
        return new BlackAha_DynamicPricingM1_Exception_Http(400, 'invalid_body', $message);
    }
}
