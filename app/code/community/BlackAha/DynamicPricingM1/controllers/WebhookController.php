<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * The webhook endpoint: POST <store>/dynamicpricing/webhook/index/slug/<slug>
 *
 * Receives the raw request and sends the signed answer byte for byte. No session
 * is started: authentication is the HMAC signature, so there is no form key and no
 * cookie. GET is routed here too, so that anything but POST is answered with 405
 * rather than "not found".
 */
class BlackAha_DynamicPricingM1_WebhookController extends Mage_Core_Controller_Front_Action
{
    /**
     * Runs without a storefront session: authentication is the signature.
     *
     * @return $this
     */
    public function preDispatch()
    {
        $this->setFlag('', self::FLAG_NO_START_SESSION, true);
        parent::preDispatch();

        return $this;
    }

    /**
     * Answers a price update or a connection test.
     *
     * @return void
     */
    public function indexAction()
    {
        /** @var BlackAha_DynamicPricingM1_Model_Settings $settings */
        $settings = Mage::getSingleton('blackaha_dynamicpricingm1/settings');

        // A different slug is a URL that does not exist for this store.
        $stored = $settings->getStoredSlug();
        if ('' === $stored || !hash_equals($stored, (string) $this->getRequest()->getParam('slug'))) {
            $this->error(404, 'not_found', 'No route was found matching the URL and request method.');

            return;
        }

        // Anything printed while working (notices, output of other modules) would corrupt the signed body.
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- stray output must not reach the signed body
        ob_start();
        $level = ob_get_level();

        try {
            $this->answer($settings);
        } catch (BlackAha_DynamicPricingM1_Exception_Http $e) {
            $this->error($e->getStatus(), $e->getErrorCode(), $e->getMessage());
        } catch (Throwable $e) {
            // Unknown outcome: nothing is recorded, and the answer is a plain server error.
            Mage::helper('blackaha_dynamicpricingm1')->log('webhook: ' . $e->getMessage(), Zend_Log::ERR);
            $this->error(500, 'internal_error', 'The request could not be processed.');
        } finally {
            while (ob_get_level() >= $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Verifies, processes and signs the request.
     *
     * @param BlackAha_DynamicPricingM1_Model_Settings $settings
     * @return void
     * @throws BlackAha_DynamicPricingM1_Exception_Http When the request must be answered with an HTTP error.
     */
    private function answer(BlackAha_DynamicPricingM1_Model_Settings $settings)
    {
        $request = $this->getRequest();
        $secret = $settings->getSecret();
        $connection = $settings->getConnection();

        /** @var BlackAha_DynamicPricingM1_Model_Verifier $verifier */
        $verifier = Mage::getModel(
            'blackaha_dynamicpricingm1/verifier',
            Mage::getSingleton('blackaha_dynamicpricingm1/ledger')
        );

        $verified = $verifier->verify(
            (string) $request->getMethod(),
            array(
                'batch_id' => $this->header(BlackAha_DynamicPricingM1_Model_Protocol::HEADER_BATCH_ID),
                'nonce' => $this->header(BlackAha_DynamicPricingM1_Model_Protocol::HEADER_NONCE),
                'timestamp' => $this->header(BlackAha_DynamicPricingM1_Model_Protocol::HEADER_TIMESTAMP),
                'signature' => $this->header(BlackAha_DynamicPricingM1_Model_Protocol::HEADER_SIGNATURE),
            ),
            $this->rawBody(),
            $secret,
            (string) $connection['workspace_id'],
            $settings->serviceTime()
        );

        // A test request is answered with an empty, signed result and changes nothing in the store.
        $results = BlackAha_DynamicPricingM1_Model_Protocol::TYPE_TEST === $verified['type']
            ? array()
            : Mage::getSingleton('blackaha_dynamicpricingm1/processor')->process($verified);

        $settings->recordRequest($verified['workspace_id'], $verified['type'], time());

        // Encoded exactly once: these are the bytes that get signed and the bytes that get sent.
        $body = BlackAha_DynamicPricingM1_Model_Protocol::encodeResponse(
            $verified['batch_id'],
            $verified['nonce'],
            $results
        );
        $signature = BlackAha_DynamicPricingM1_Model_Protocol::signResponse(
            $secret,
            $verified['batch_id'],
            $verified['nonce'],
            $body
        );

        $this->prepare(200)
            ->setHeader('Content-Type', 'application/json; charset=utf-8', true)
            ->setHeader(BlackAha_DynamicPricingM1_Model_Protocol::HEADER_SIGNATURE, $signature, true)
            ->setBody($body);
    }

    /**
     * A plain, unsigned HTTP error.
     *
     * @param int $status
     * @param string $code
     * @param string $message
     * @return void
     */
    private function error($status, $code, $message)
    {
        $this->prepare($status)
            ->setHeader('Content-Type', 'application/json; charset=utf-8', true)
            ->setBody((string) json_encode(array('code' => $code, 'message' => $message)));
    }

    /**
     * An answer that no cache may keep, errors included.
     *
     * @param int $status
     * @return Mage_Core_Controller_Response_Http
     */
    private function prepare($status)
    {
        $response = $this->getResponse();
        $response->clearBody();
        $response->setHttpResponseCode((int) $status);
        $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $response->setHeader('Pragma', 'no-cache', true);
        $response->setHeader('X-Robots-Tag', 'noindex', true);

        return $response;
    }

    /**
     * The request body, byte for byte.
     *
     * @return string
     */
    private function rawBody()
    {
        $body = $this->getRequest()->getRawBody();

        return is_string($body) ? $body : '';
    }

    /**
     * A request header, null when absent or empty.
     *
     * @param string $name
     * @return string|null
     */
    private function header($name)
    {
        $value = $this->getRequest()->getHeader($name);

        return is_string($value) && '' !== $value ? $value : null;
    }
}
