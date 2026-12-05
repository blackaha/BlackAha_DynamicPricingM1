<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Addresses of this store, as the pricing service sees them.
 *
 * Builds the public endpoints of the module on the default store view and checks
 * that the pricing service can reach them. Every URL is built from the default
 * store view's secure link URL, so that it carries the store code and index.php
 * exactly when the storefront does, and is the final address: the pricing service
 * never follows a redirect.
 */
class BlackAha_DynamicPricingM1_Model_Urls
{
    const ROUTE_WEBHOOK = 'dynamicpricing/webhook/index/slug/';
    const ROUTE_VERIFY = 'dynamicpricing/connect/verify';
    const ROUTE_CALLBACK = 'dynamicpricing/connect/callback';

    /**
     * Host suffixes that never denote a public site.
     *
     * @var string[]
     */
    private static $internalSuffixes = array(
        '.localhost', '.local', '.internal', '.lan', '.home.arpa', '.test', '.invalid', '.example',
    );

    /**
     * The address the site is served on, without a trailing slash.
     *
     * @return string
     */
    public function siteUrl()
    {
        return rtrim((string) $this->defaultStore()->getBaseUrl(Mage_Core_Model_Store::URL_TYPE_WEB, true), '/');
    }

    /**
     * The webhook URL for a slug.
     *
     * @param string $slug
     * @return string
     */
    public function webhookUrl($slug)
    {
        return $this->linkBase() . self::ROUTE_WEBHOOK . $slug;
    }

    /**
     * The URL the pricing service checks during a connection.
     *
     * @return string
     */
    public function verifyUrl()
    {
        return $this->linkBase() . self::ROUTE_VERIFY;
    }

    /**
     * The URL the browser returns to after the approval.
     *
     * @return string
     */
    public function callbackUrl()
    {
        return $this->linkBase() . self::ROUTE_CALLBACK;
    }

    /**
     * Whether the site can be connected.
     *
     * A public HTTPS address, with every endpoint on that same host. Returns the problem,
     * or null when there is none.
     *
     * @return string|null 'site_not_public', 'site_hosts_differ' or null.
     */
    public function siteProblem()
    {
        $site = $this->origin($this->siteUrl());

        if (null === $site) {
            return 'site_not_public';
        }

        if (!$this->isLocalEnvironment()) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- splits a URL into parts; every part is checked below
            $parts = parse_url($site);

            if ('https' !== $parts['scheme'] || !$this->isPublicHost($parts['host'])) {
                return 'site_not_public';
            }
        }

        $endpoints = array(
            $this->callbackUrl(),
            $this->verifyUrl(),
            $this->webhookUrl(str_repeat('x', BlackAha_DynamicPricingM1_Model_Settings::SLUG_LENGTH)),
        );
        foreach ($endpoints as $url) {
            if ($this->origin($url) !== $site) {
                return 'site_hosts_differ';
            }
        }

        return null;
    }

    /**
     * Scheme, lowercase host and port of a URL, or null when it has none.
     *
     * @param string $url
     * @return string|null
     */
    public function origin($url)
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- splits a URL into parts; every part is checked below
        $parts = parse_url((string) $url);

        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), array('https', 'http'), true)
        ) {
            return null;
        }

        return strtolower($parts['scheme']) . '://' . strtolower($parts['host'])
            . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
    }

    /**
     * Whether the host is a public domain name.
     *
     * No IP address, no single-label or reserved internal name.
     *
     * @param string $host
     * @return bool
     */
    public function isPublicHost($host)
    {
        $host = strtolower(trim((string) $host, '[]'));

        if (false !== filter_var($host, FILTER_VALIDATE_IP) || false === strpos($host, '.') || 'localhost' === $host) {
            return false;
        }

        foreach (self::$internalSuffixes as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether Magento runs in developer mode.
     *
     * Plain HTTP and internal addresses are then allowed for testing.
     *
     * @return bool
     */
    public function isLocalEnvironment()
    {
        return Mage::getIsDeveloperMode();
    }

    /**
     * Secure base link URL of the default store view.
     *
     * @return string
     */
    private function linkBase()
    {
        return rtrim((string) $this->defaultStore()->getBaseUrl(Mage_Core_Model_Store::URL_TYPE_LINK, true), '/') . '/';
    }

    /**
     * The default store view.
     *
     * @return Mage_Core_Model_Store
     */
    private function defaultStore()
    {
        $store = Mage::app()->getDefaultStoreView();

        return $store ? $store : Mage::app()->getStore();
    }
}
