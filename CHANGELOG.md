# Changelog

## 1.0.1 (2026-12-28)

- Configuration moved to its own tab: System → Configuration → BlackAha → Dynamic Pricing.
- Admin menu and page renamed to Catalog → Dynamic Pricing.
- PDF documentation: installation guide, user guide and reference manual.
- Fixed a fatal error on the Catalog → Dynamic Pricing page with OpenMage LTS 20.19.
- Code documented and brought in line with the portable Magento coding-standard rules; no change in behaviour.

## 1.0.0 (2026-11-26)

First release, for Magento Open Source 1.9.4 and OpenMage LTS 19 / 20, on PHP 7.2 to 8.5.

- Applies the prices sent by BlackAha, matched to products by SKU, with a result for every update.
- One-click connection to BlackAha, and manual connection with a webhook URL and a signing secret.
- Global and per-website price scope; special prices, tier prices and catalog price rules taken into account.
- Recent price updates listed in the admin, with the reason of every update not applied.
- English.
