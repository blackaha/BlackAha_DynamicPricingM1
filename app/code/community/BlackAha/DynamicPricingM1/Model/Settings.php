<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Stored settings: the signing secret, the webhook slug and the state of the connection.
 *
 * The connection lives in the core_flag table rather than core_config_data: it
 * changes at runtime (every genuine request updates it) and must be read fresh by
 * the webhook, without waiting for the configuration cache to be cleaned. The
 * secret is encrypted with the installation's key. Flags hold strings only (arrays
 * are stored as JSON), so that nothing but a string is ever unserialized.
 */
class BlackAha_DynamicPricingM1_Model_Settings
{
    const FLAG_SECRET = 'blackaha_dynamic_pricing_secret';
    const FLAG_SLUG = 'blackaha_dynamic_pricing_webhook_slug';
    const FLAG_CONNECTION = 'blackaha_dynamic_pricing_connection';
    const FLAG_ADMIN_URL = 'blackaha_dynamic_pricing_admin_url';

    const XML_PATH_WEBSITE_ID = 'blackaha_dynamic_pricing/general/website_id';
    const XML_PATH_RETENTION_DAYS = 'blackaha_dynamic_pricing/general/ledger_retention_days';

    /** app/etc/local.xml node that overrides the pricing service address, for staging and development. */
    const XML_PATH_SERVICE_URL = 'global/blackaha_dynamic_pricing/service_url';

    const DEFAULT_SERVICE_URL = 'https://app.blackaha.com';
    const SERVICE_NAME = 'BlackAha';

    /** Largest clock difference with the pricing service that is accepted, in seconds. */
    const MAX_CLOCK_OFFSET = 86400;

    /** Length of the random part of the webhook URL. */
    const SLUG_LENGTH = 32;

    const ALPHANUMERIC = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    /**
     * The signing secret, '' when none is saved.
     *
     * @return string
     */
    public function getSecret()
    {
        $stored = $this->getFlag(self::FLAG_SECRET);

        if ('' === $stored) {
            return '';
        }

        $secret = Mage::helper('core')->decrypt($stored);

        return is_string($secret) && $this->isValidSecret($secret) ? $secret : '';
    }

    /**
     * Whether the value can be a signing secret: printable, no spaces, long enough.
     *
     * @param string $secret
     * @return bool
     */
    public function isValidSecret($secret)
    {
        return is_string($secret) && 1 === preg_match('/\A[\x21-\x7E]{16,255}\z/', $secret);
    }

    /**
     * Saves a secret entered by hand.
     *
     * A new secret is a new connection, so what was known about the previous one is forgotten.
     *
     * @param string $secret
     * @return void
     */
    public function saveSecret($secret)
    {
        $this->saveFlag(self::FLAG_SECRET, Mage::helper('core')->encrypt($secret));
        $this->deleteFlag(self::FLAG_CONNECTION);
    }

    /**
     * Saves a connection established through the pricing service.
     *
     * The slug changes with every connection, so the previous webhook URL stops answering at once.
     *
     * @param string $slug
     * @param string $secret
     * @param string $workspaceId
     * @param string $service
     * @param int $clockOffset
     * @param int $now
     * @return void
     */
    public function saveConnection($slug, $secret, $workspaceId, $service, $clockOffset, $now)
    {
        $this->saveFlag(self::FLAG_SLUG, $slug);
        $this->saveFlag(self::FLAG_SECRET, Mage::helper('core')->encrypt($secret));
        $this->saveConnectionState(
            array(
                'workspace_id' => (string) $workspaceId,
                'service_url' => (string) $service,
                'clock_offset' => $this->boundClockOffset($clockOffset),
                'connected_at' => (int) $now,
                'last_test_at' => 0,
                'last_update_at' => 0,
            )
        );
    }

    /**
     * Removes the secret; every request is refused until a new connection is made.
     *
     * @return void
     */
    public function deleteSecret()
    {
        $this->deleteFlag(self::FLAG_SECRET);
        $this->deleteFlag(self::FLAG_CONNECTION);
    }

    /**
     * The stored webhook slug, '' when there is none yet.
     *
     * Never creates one: the webhook must not invent the URL it is called on.
     *
     * @return string
     */
    public function getStoredSlug()
    {
        $slug = $this->getFlag(self::FLAG_SLUG);

        return $this->isValidSlug($slug) ? $slug : '';
    }

    /**
     * The webhook slug, created on first use.
     *
     * @return string
     */
    public function getWebhookSlug()
    {
        $slug = $this->getStoredSlug();

        if ('' === $slug) {
            $slug = $this->generateSlug();
            $this->saveFlag(self::FLAG_SLUG, $slug);
        }

        return $slug;
    }

    /**
     * A new random webhook slug.
     *
     * @return string
     */
    public function generateSlug()
    {
        return $this->randomToken(self::SLUG_LENGTH);
    }

    /**
     * A random alphanumeric string, for states and ids. Cryptographically secure.
     *
     * @param int $length
     * @return string
     */
    public function randomToken($length)
    {
        $max = strlen(self::ALPHANUMERIC) - 1;
        $token = '';

        for ($i = 0; $i < $length; $i++) {
            $token .= substr(self::ALPHANUMERIC, random_int(0, $max), 1);
        }

        return $token;
    }

    /**
     * Whether the value has the form of a webhook slug.
     *
     * @param string $slug
     * @return bool
     */
    public function isValidSlug($slug)
    {
        return is_string($slug) && 1 === preg_match('/\A[A-Za-z0-9]{' . self::SLUG_LENGTH . '}\z/', $slug);
    }

    /**
     * State of the connection.
     *
     * Keys: workspace_id, service_url, clock_offset, connected_at, last_test_at, last_update_at.
     *
     * @return array
     */
    public function getConnection()
    {
        $connection = json_decode($this->getFlag(self::FLAG_CONNECTION), true);

        return array_merge(
            array(
                'workspace_id' => '',
                'service_url' => '',
                'clock_offset' => 0,
                'connected_at' => 0,
                'last_test_at' => 0,
                'last_update_at' => 0,
            ),
            is_array($connection) ? $connection : array()
        );
    }

    /**
     * This server's time read on the pricing service's clock.
     *
     * @return int
     */
    public function serviceTime()
    {
        $connection = $this->getConnection();

        return time() - $this->boundClockOffset($connection['clock_offset']);
    }

    /**
     * A clock offset within the accepted range; anything else counts as none.
     *
     * @param mixed $offset
     * @return int
     */
    public function boundClockOffset($offset)
    {
        return is_int($offset) && abs($offset) <= self::MAX_CLOCK_OFFSET ? $offset : 0;
    }

    /**
     * Whether the connection has been confirmed by at least one genuine request.
     *
     * @return bool
     */
    public function isVerified()
    {
        $connection = $this->getConnection();

        return '' !== $this->getSecret() && ($connection['last_test_at'] || $connection['last_update_at']);
    }

    /**
     * Records a genuine request.
     *
     * Keeps the workspace_id of the first one, so that later requests must carry the same,
     * and remembers when it came in.
     *
     * @param string $workspaceId
     * @param string $type
     * @param int $now
     * @return void
     */
    public function recordRequest($workspaceId, $type, $now)
    {
        $connection = $this->getConnection();

        if ('' === (string) $connection['workspace_id']) {
            $connection['workspace_id'] = (string) $workspaceId;
        }

        if (BlackAha_DynamicPricingM1_Model_Protocol::TYPE_TEST === $type) {
            $connection['last_test_at'] = (int) $now;
        } else {
            $connection['last_update_at'] = (int) $now;
        }

        $this->saveConnectionState($connection);
    }

    /**
     * The admin page the browser returns to after the pricing service.
     *
     * Remembered for when a callback arrives without a known attempt.
     *
     * @return string
     */
    public function getAdminPageUrl()
    {
        return $this->getFlag(self::FLAG_ADMIN_URL);
    }

    /**
     * Remembers the admin page the browser returns to.
     *
     * @param string $url
     * @return void
     */
    public function saveAdminPageUrl($url)
    {
        if ($url !== $this->getAdminPageUrl()) {
            $this->saveFlag(self::FLAG_ADMIN_URL, $url);
        }
    }

    /**
     * Website whose prices are updated when prices are set per website; 0 when none is chosen.
     *
     * @return int
     */
    public function getWebsiteId()
    {
        return (int) Mage::getStoreConfig(self::XML_PATH_WEBSITE_ID, Mage_Core_Model_App::ADMIN_STORE_ID);
    }

    /**
     * Days recorded results are kept, at least 1.
     *
     * @return int
     */
    public function getRetentionDays()
    {
        $days = (int) Mage::getStoreConfig(self::XML_PATH_RETENTION_DAYS, Mage_Core_Model_App::ADMIN_STORE_ID);

        return max(1, $days ? $days : 30);
    }

    /**
     * The pricing service base URL as configured, unvalidated.
     *
     * @return string
     */
    public function getServiceUrl()
    {
        $node = Mage::getConfig()->getNode(self::XML_PATH_SERVICE_URL);
        $url = $node ? trim((string) $node) : '';

        return '' !== $url ? $url : self::DEFAULT_SERVICE_URL;
    }

    /**
     * Stores the connection state.
     *
     * @param array $connection
     * @return void
     */
    private function saveConnectionState(array $connection)
    {
        $this->saveFlag(self::FLAG_CONNECTION, (string) json_encode($connection, JSON_UNESCAPED_SLASHES));
    }

    /**
     * The string stored under a flag code, '' when there is none.
     *
     * @param string $code
     * @return string
     */
    private function getFlag($code)
    {
        $value = $this->loadFlag($code)->getFlagData();

        return is_string($value) ? $value : '';
    }

    /**
     * Stores a string under a flag code.
     *
     * @param string $code
     * @param string $value
     * @return void
     */
    private function saveFlag($code, $value)
    {
        $this->loadFlag($code)->setFlagData((string) $value)->save();
    }

    /**
     * Deletes a flag, if it exists.
     *
     * @param string $code
     * @return void
     */
    private function deleteFlag($code)
    {
        $flag = $this->loadFlag($code);

        if ($flag->getId()) {
            $flag->delete();
        }
    }

    /**
     * A fresh read of the flag, never a cached copy.
     *
     * @param string $code
     * @return Mage_Core_Model_Flag
     */
    private function loadFlag($code)
    {
        return Mage::getModel('core/flag', array('flag_code' => $code))->loadSelf();
    }
}
