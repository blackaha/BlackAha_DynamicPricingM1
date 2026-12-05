<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * One-click connection to the pricing service.
 *
 * Connects the store without copying anything by hand. The administrator clicks
 * Connect, approves the connection in their account on the pricing service and is
 * brought back here. Behind that, this class opens a connection attempt with the
 * service, proves to it that this site is the one asking, and exchanges the
 * approval for the signing secret used by the webhook. Everything secret about an
 * attempt is created at runtime, kept on the server only, and lives at most
 * fifteen minutes; nothing is shared between installations of the module.
 */
class BlackAha_DynamicPricingM1_Model_Connector
{
    const CLIENT_ID = 'magento1';

    const CACHE_ATTEMPT = 'blackaha_dp_ca_';
    const CACHE_USER = 'blackaha_dp_cu_';
    const CACHE_ERROR = 'blackaha_dp_ce_';
    const CACHE_TAG = 'BLACKAHA_DYNAMIC_PRICING';
    const ATTEMPT_TTL = 900;
    const ERROR_TTL = 600;
    const HTTP_TIMEOUT = 15;

    /** Largest answer accepted from the pricing service, in bytes. */
    const MAX_RESPONSE_BYTES = 65536;

    /**
     * The pricing service base URL as an origin: https, host, optional port, no path.
     *
     * @return string
     * @throws BlackAha_DynamicPricingM1_Exception_Connect When the configured address is not one.
     */
    public function serviceOrigin()
    {
        $url = $this->settings()->getServiceUrl();
        $origin = $this->urls()->origin($url);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- only reads the path of the configured service URL
        $parts = parse_url($url);
        $path = is_array($parts) && isset($parts['path']) ? $parts['path'] : '';

        if (null === $origin
            || '' !== $path
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['user'])
            || ('https' !== strtolower($parts['scheme']) && !$this->urls()->isLocalEnvironment())
        ) {
            throw new BlackAha_DynamicPricingM1_Exception_Connect(
                'bad_service_url',
                $this->__('The module is not configured with a valid pricing service address.')
            );
        }

        return $origin;
    }

    /**
     * The pricing service origin, or '' when it is misconfigured.
     *
     * @return string
     */
    public function serviceOriginOrEmpty()
    {
        try {
            return $this->serviceOrigin();
        } catch (BlackAha_DynamicPricingM1_Exception_Connect $e) {
            return '';
        }
    }

    /**
     * Checks, before contacting the pricing service, that this site can be connected.
     *
     * @return string|null The problem to show, or null when there is none.
     */
    public function siteProblem()
    {
        $problem = $this->urls()->siteProblem();

        if (null === $problem) {
            return null;
        }

        if ('site_hosts_differ' === $problem) {
            return $this->__(
                // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                'The base URL and the base link URL of the default store view use different domains or protocols. Set both secure URLs to the same HTTPS address, then try again.'
            );
        }

        return $this->siteNotPublicMessage();
    }

    /**
     * Opens a connection attempt.
     *
     * Returns the URL the administrator must be sent to in order to approve it.
     *
     * @param int $userId Administrator starting the attempt.
     * @param string $returnUrl Admin page the browser comes back to.
     * @return string
     * @throws BlackAha_DynamicPricingM1_Exception_Connect When the attempt cannot be opened.
     */
    public function start($userId, $returnUrl)
    {
        $userId = (int) $userId;
        $service = $this->serviceOrigin();

        $problem = $this->siteProblem();
        if (null !== $problem) {
            throw new BlackAha_DynamicPricingM1_Exception_Connect('site_not_public', $problem);
        }

        $this->cancel($userId);

        list($status, $data) = $this->post(
            $service,
            'init',
            '/api/pricing-connect/init',
            array(
                'client_id' => self::CLIENT_ID,
                'site_url' => $this->urls()->siteUrl(),
                'callback_url' => $this->urls()->callbackUrl(),
                'verify_url' => $this->urls()->verifyUrl(),
                // Lets the service allow for this server's clock being off.
                'client_time' => time(),
            )
        );

        if (201 !== $status) {
            throw $this->serviceError('init', $status, $data);
        }

        $connectId = isset($data['connect_id']) ? $data['connect_id'] : null;
        $connectSecret = isset($data['connect_secret']) ? $data['connect_secret'] : null;
        $consentUrl = isset($data['consent_url']) ? $data['consent_url'] : null;

        if (!BlackAha_DynamicPricingM1_Model_Protocol::isConnectId($connectId)
            || !is_string($connectSecret) || 1 !== preg_match('/\Apcs_[\x21-\x7E]{16,252}\z/', $connectSecret)
            || !is_string($consentUrl) || strlen($consentUrl) > 2000
        ) {
            throw $this->unexpectedAnswer('init');
        }

        // The approval link must open on the same service the attempt was opened on.
        if ($this->urls()->origin($consentUrl) !== $service) {
            $this->log('init: approval link on another origin');
            throw new BlackAha_DynamicPricingM1_Exception_Connect(
                'origin_mismatch',
                $this->__('The pricing service answered from an unexpected address. Please contact support.')
            );
        }

        $attempt = array(
            'connect_id' => $connectId,
            'connect_secret' => $connectSecret,
            'consent_url' => $consentUrl,
            'state' => $this->settings()->randomToken(32),
            'user_id' => $userId,
            'service' => $service,
            'return_url' => (string) $returnUrl,
        );

        $this->save($this->attemptKey($connectId), $attempt, self::ATTEMPT_TTL);
        $this->save(self::CACHE_USER . $userId, $connectId, self::ATTEMPT_TTL);

        return $this->consentLink($attempt);
    }

    /**
     * Finishes an approved attempt.
     *
     * Exchanges the approval for the signing secret and stores the new connection,
     * under a new webhook URL.
     *
     * @param string $connectId
     * @param string $state
     * @param string $code
     * @return void
     * @throws BlackAha_DynamicPricingM1_Exception_Connect When the connection cannot be completed.
     */
    public function complete($connectId, $state, $code)
    {
        $attempt = $this->ownedAttempt($connectId, $state);

        // From here on the attempt ends, whatever the outcome.
        $this->end($attempt);

        if ($this->serviceOriginOrEmpty() !== $attempt['service']) {
            throw new BlackAha_DynamicPricingM1_Exception_Connect(
                'service_changed',
                $this->__('The pricing service address changed during the connection. Please start again.')
            );
        }

        if (!BlackAha_DynamicPricingM1_Model_Protocol::isConnectCode($code)) {
            throw new BlackAha_DynamicPricingM1_Exception_Connect(
                'bad_code',
                $this->__('The approval received is not valid. Please start again.')
            );
        }

        $slug = $this->settings()->generateSlug();
        $result = $this->exchange($attempt, $code, $this->urls()->webhookUrl($slug));

        $this->settings()->saveConnection(
            $slug,
            $result['signing_secret'],
            $result['workspace_id'],
            $attempt['service'],
            $result['clock_offset'],
            time()
        );
    }

    /**
     * Ends an attempt the administrator declined on the pricing service.
     *
     * The request must carry the attempt's state, so that nobody else can cancel it.
     *
     * @param string $connectId
     * @param string $state
     * @return void
     * @throws BlackAha_DynamicPricingM1_Exception_Connect When the attempt is unknown or not this browser's.
     */
    public function decline($connectId, $state)
    {
        $this->end($this->ownedAttempt($connectId, $state));
    }

    /**
     * Forgets the administrator's pending attempt, if any.
     *
     * @param int $userId
     * @return void
     */
    public function cancel($userId)
    {
        $userId = (int) $userId;
        $connectId = $this->load(self::CACHE_USER . $userId);
        $attempt = is_string($connectId) ? $this->attempt($connectId) : null;

        if (null !== $attempt && (int) $attempt['user_id'] === $userId) {
            $this->end($attempt);
        }

        Mage::app()->removeCache(self::CACHE_USER . $userId);
    }

    /**
     * The admin page an attempt returns to, '' when the attempt is unknown.
     *
     * @param string $connectId
     * @return string
     */
    public function returnUrl($connectId)
    {
        $attempt = $this->attempt($connectId);

        return null !== $attempt && isset($attempt['return_url']) && is_string($attempt['return_url'])
            ? $attempt['return_url']
            : '';
    }

    /**
     * The proof answering the pricing service's check.
     *
     * Null when no attempt with this id is pending.
     *
     * @param string $connectId
     * @param string $challenge
     * @return string|null
     */
    public function proof($connectId, $challenge)
    {
        $attempt = $this->attempt($connectId);

        if (null === $attempt || !BlackAha_DynamicPricingM1_Model_Protocol::isChallenge($challenge)) {
            return null;
        }

        return BlackAha_DynamicPricingM1_Model_Protocol::signVerify($attempt['connect_secret'], $connectId, $challenge);
    }

    /**
     * Keeps an error message for the settings page and returns the id that points
     * to it. The message is stored under a random id, as the browser may not be
     * logged in when the error happens.
     *
     * @param string $message
     * @return string
     */
    public function rememberError($message)
    {
        $id = $this->settings()->randomToken(20);
        $this->save(self::CACHE_ERROR . $id, (string) $message, self::ERROR_TTL);

        return $id;
    }

    /**
     * Returns and forgets a kept error message, '' when there is none.
     *
     * @param string $id
     * @return string
     */
    public function takeError($id)
    {
        if (1 !== preg_match('/\A[A-Za-z0-9]{20}\z/', (string) $id)) {
            return '';
        }

        $message = $this->load(self::CACHE_ERROR . $id);
        Mage::app()->removeCache(self::CACHE_ERROR . $id);

        return is_string($message) ? $message : '';
    }

    /**
     * Whether the URL is on the pricing service.
     *
     * @param string $url
     * @return bool
     */
    public function isServiceUrl($url)
    {
        $service = $this->serviceOriginOrEmpty();

        return '' !== $service && $this->urls()->origin($url) === $service;
    }

    /**
     * The approval link.
     *
     * The address given by the service, unchanged, followed by a fresh timestamp,
     * the attempt's state and their signature.
     *
     * @param array $attempt
     * @return string
     */
    private function consentLink(array $attempt)
    {
        $ts = (string) time();
        $sig = BlackAha_DynamicPricingM1_Model_Protocol::signConsent(
            $attempt['connect_secret'],
            $attempt['connect_id'],
            $ts,
            $attempt['state']
        );

        return $attempt['consent_url']
            . (false !== strpos($attempt['consent_url'], '?') ? '&' : '?')
            . 'ts=' . rawurlencode($ts)
            . '&state=' . rawurlencode($attempt['state'])
            . '&sig=' . rawurlencode($sig);
    }

    /**
     * The pending attempt with this id, or null.
     *
     * @param string $connectId
     * @return array|null
     */
    private function attempt($connectId)
    {
        if (!BlackAha_DynamicPricingM1_Model_Protocol::isConnectId($connectId)) {
            return null;
        }

        $attempt = $this->load($this->attemptKey($connectId));

        if (!is_array($attempt)
            || !isset(
                $attempt['connect_id'],
                $attempt['connect_secret'],
                $attempt['consent_url'],
                $attempt['state'],
                $attempt['user_id'],
                $attempt['service']
            )
            || !is_string($attempt['connect_id'])
            || !hash_equals($attempt['connect_id'], $connectId)
        ) {
            return null;
        }

        return $attempt;
    }

    /**
     * The pending attempt, provided the request carries its state.
     *
     * @param string $connectId
     * @param string $state
     * @return array
     * @throws BlackAha_DynamicPricingM1_Exception_Connect When the attempt is unknown or the state differs.
     */
    private function ownedAttempt($connectId, $state)
    {
        $attempt = $this->attempt($connectId);

        if (null === $attempt) {
            throw new BlackAha_DynamicPricingM1_Exception_Connect(
                'expired',
                $this->__('The connection request expired. Please start again.')
            );
        }

        if (!is_string($attempt['state']) || !hash_equals($attempt['state'], (string) $state)) {
            throw new BlackAha_DynamicPricingM1_Exception_Connect(
                'state_mismatch',
                // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                $this->__('This approval does not belong to the connection request started from this store. Please start again.')
            );
        }

        return $attempt;
    }

    /**
     * Deletes an attempt and the pointer of its administrator.
     *
     * @param array $attempt
     * @return void
     */
    private function end(array $attempt)
    {
        Mage::app()->removeCache($this->attemptKey($attempt['connect_id']));

        $userKey = self::CACHE_USER . (int) $attempt['user_id'];
        if ($this->load($userKey) === $attempt['connect_id']) {
            Mage::app()->removeCache($userKey);
        }
    }

    /**
     * Cache key of an attempt.
     *
     * @param string $connectId
     * @return string
     */
    private function attemptKey($connectId)
    {
        return self::CACHE_ATTEMPT . hash('sha256', $connectId);
    }

    /**
     * Exchanges the approval for the connection's signing secret.
     *
     * @param array $attempt
     * @param string $code
     * @param string $webhookUrl
     * @return array Keys signing_secret, workspace_id, clock_offset.
     * @throws BlackAha_DynamicPricingM1_Exception_Connect When the exchange fails.
     */
    private function exchange(array $attempt, $code, $webhookUrl)
    {
        for ($try = 1; $try <= 2; $try++) {
            $timestamp = (string) time();

            list($status, $data) = $this->post(
                $attempt['service'],
                'token',
                '/api/pricing-connect/token',
                array(
                    'connect_id' => $attempt['connect_id'],
                    'code' => $code,
                    'webhook_url' => $webhookUrl,
                ),
                array(
                    'X-Pricing-Connect-Timestamp' => $timestamp,
                    'X-Pricing-Connect-Signature' => BlackAha_DynamicPricingM1_Model_Protocol::signToken(
                        $attempt['connect_secret'],
                        $attempt['connect_id'],
                        $timestamp,
                        $code,
                        $webhookUrl
                    ),
                )
            );

            if (200 === $status) {
                $secret = isset($data['signing_secret']) ? $data['signing_secret'] : null;
                $workspaceId = isset($data['workspace_id']) ? $data['workspace_id'] : null;

                if (!is_string($secret) || !$this->settings()->isValidSecret($secret)
                    || !is_string($workspaceId) || 1 !== preg_match('/\A[\x21-\x7E]{1,128}\z/', $workspaceId)
                ) {
                    throw $this->unexpectedAnswer('token');
                }

                // How far this server's clock is from the service's, so webhook timestamps
                // can be read on the service's clock.
                $serverTime = isset($data['server_time']) && is_int($data['server_time']) ? $data['server_time'] : null;

                return array(
                    'signing_secret' => $secret,
                    'workspace_id' => $workspaceId,
                    'clock_offset' => $this->settings()->boundClockOffset(
                        null === $serverTime ? 0 : time() - $serverTime
                    ),
                );
            }

            // The only automatic repeat: a conflict the service asks to try once more.
            if (409 === $status && 1 === $try && isset($data['error']) && 'retry' === $data['error']) {
                continue;
            }

            throw $this->serviceError('token', $status, $data, $attempt['connect_id']);
        }

        throw $this->unexpectedAnswer('token');
    }

    /**
     * Sends JSON to the pricing service, from the server.
     *
     * @param string $service
     * @param string $call
     * @param string $path
     * @param array $body
     * @param array $headers
     * @return array Status, then the decoded answer ([] when it is not a JSON object).
     * @throws BlackAha_DynamicPricingM1_Exception_Connect When the service cannot be reached.
     */
    private function post($service, $call, $path, array $body, array $headers = array())
    {
        $lines = array('Content-Type: application/json', 'Accept: application/json', 'Expect:');
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        // Magento 1 has no HTTP client that sets these options reliably on every version: plain cURL.
        // phpcs:disable Magento2.Functions.DiscouragedFunction
        $responseHeaders = array();
        $handle = curl_init($service . $path);
        curl_setopt_array(
            $handle,
            array(
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => (string) json_encode($body, JSON_UNESCAPED_SLASHES),
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => self::HTTP_TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::HTTP_TIMEOUT,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$responseHeaders) {
                    $parts = explode(':', $line, 2);
                    if (2 === count($parts)) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }

                    return strlen($line);
                },
            )
        );

        $raw = curl_exec($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            curl_close($handle);
        }
        // phpcs:enable Magento2.Functions.DiscouragedFunction

        if (false === $raw || 0 === $status) {
            $this->log($call . ': ' . ('' !== $error ? $error : 'no answer'));
            throw new BlackAha_DynamicPricingM1_Exception_Connect(
                'unreachable',
                $this->__('The pricing service could not be reached from this store. Please try again in a moment.')
            );
        }

        $raw = (string) $raw;
        $data = strlen($raw) <= self::MAX_RESPONSE_BYTES ? json_decode($raw, true) : null;
        $data = is_array($data) ? $data : array();

        if (429 === $status) {
            $retry = isset($responseHeaders['retry-after']) ? (int) $responseHeaders['retry-after'] : 60;
            $data['error'] = 'rate_limited';
            $data['retry'] = max(1, min(3600, $retry));
        }

        return array($status, $data);
    }

    /**
     * Turns an error answer into a message the administrator can act on.
     *
     * Logs the error code (never a secret) for support.
     *
     * @param string $call
     * @param int $status
     * @param array $data
     * @param string $connectId
     * @return BlackAha_DynamicPricingM1_Exception_Connect
     */
    private function serviceError($call, $status, array $data, $connectId = '')
    {
        $code = isset($data['error']) && is_string($data['error'])
            ? substr((string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($data['error'])), 0, 40)
            : '';
        $code = '' !== $code ? $code : 'http_' . $status;

        $this->log(sprintf('%s: HTTP %d, %s%s', $call, $status, $code, '' !== $connectId ? ', ' . $connectId : ''));

        switch ($code) {
            case 'clock_out_of_range':
                $message = $this->__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                    'Your server clock is more than a day off, so the connection was refused. Ask your host to correct the server clock, or connect manually.'
                );
                break;
            case 'url_not_on_site':
            case 'webhook_not_on_site':
                $message = $this->__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                    'This store\'s addresses were not accepted (%s). Set the secure base URL and base link URL of the default store view to the same HTTPS address, then try again.',
                    $code
                );
                break;
            case 'invalid_signature':
            case 'invalid_timestamp':
                $message = $this->__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole for the translation CSV
                    'The connection request did not pass a security check (%s). Please start again; if it keeps happening, connect manually and contact support.',
                    $code
                );
                break;
            case 'invalid_request':
            case 'browser_not_allowed':
                $message = $this->__(
                    'The connection could not be started (%s). Please update the module, or connect manually.',
                    $code
                );
                break;
            case 'invalid_site_url':
                $message = $this->siteNotPublicMessage();
                break;
            case 'rate_limited':
            case 'too_many_pending':
                $message = $this->__(
                    'Too many connection attempts. Please try again in %d seconds.',
                    isset($data['retry']) ? (int) $data['retry'] : 60
                );
                break;
            case 'invalid_grant':
                $message = $this->__('The approval expired or was already used. Please start again.');
                break;
            case 'plan_not_included':
                $message = $this->__('Your plan does not include automatic price updates.');
                break;
            default:
                $message = $this->__(
                    'The connection could not be completed (%s). Please start again, or connect manually.',
                    $code
                );
        }

        return new BlackAha_DynamicPricingM1_Exception_Connect($code, $message);
    }

    /**
     * An answer of the right status but the wrong shape.
     *
     * @param string $call
     * @return BlackAha_DynamicPricingM1_Exception_Connect
     */
    private function unexpectedAnswer($call)
    {
        $this->log($call . ': unexpected answer');

        return new BlackAha_DynamicPricingM1_Exception_Connect(
            'bad_answer',
            $this->__('The pricing service gave an unexpected answer. Please try again.')
        );
    }

    /**
     * Message shown when the site cannot be connected.
     *
     * @return string
     */
    private function siteNotPublicMessage()
    {
        return $this->__('Your store must use HTTPS on a public domain to connect.');
    }

    /**
     * Stores a value in the cache.
     *
     * @param string $key
     * @param mixed $value
     * @param int $lifetime
     * @return void
     */
    private function save($key, $value, $lifetime)
    {
        Mage::app()->saveCache((string) json_encode($value), $key, array(self::CACHE_TAG), $lifetime);
    }

    /**
     * Reads a value from the cache.
     *
     * @param string $key
     * @return mixed
     */
    private function load($key)
    {
        $raw = Mage::app()->loadCache($key);

        return is_string($raw) && '' !== $raw ? json_decode($raw, true) : null;
    }

    /**
     * Writes to the module log. Never a secret.
     *
     * @param string $message
     * @return void
     */
    private function log($message)
    {
        Mage::helper('blackaha_dynamicpricingm1')->log('connect ' . $message);
    }

    /**
     * Translates a message, sprintf-style.
     *
     * @return string
     */
    private function __()
    {
        $args = func_get_args();

        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- forwards a variable argument list to the helper
        return (string) call_user_func_array(array(Mage::helper('blackaha_dynamicpricingm1'), '__'), $args);
    }

    /**
     * The settings model.
     *
     * @return BlackAha_DynamicPricingM1_Model_Settings
     */
    private function settings()
    {
        return Mage::getSingleton('blackaha_dynamicpricingm1/settings');
    }

    /**
     * The URLs model.
     *
     * @return BlackAha_DynamicPricingM1_Model_Urls
     */
    private function urls()
    {
        return Mage::getSingleton('blackaha_dynamicpricingm1/urls');
    }
}
