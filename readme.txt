=== lessthanweb VAT ID Checker ===
Contributors: lessthanweb
Tags: vat, eu vat, vies, woocommerce, vat number
Requires at least: 6.8
Tested up to: 7.1
Requires PHP: 8.3
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Validate EU VAT IDs at checkout with the official VIES service. Supports Classic Checkout, Checkout Block, and My Account.

== Description ==

**lessthanweb VAT ID Checker** adds optional VAT country and VAT ID fields to Classic Checkout or Checkout Block and lets customers manage their VAT ID in My Account. Submitted VAT IDs are checked in real time against the European Commission's official VIES service.

### Key Features

* Live VIES validation of EU VAT IDs
* Support for Classic Checkout and Checkout Block
* Customers can view and update their VAT ID in My Account
* Configurable checkout behaviour when VIES is unavailable
* Clear distinction between valid, invalid, and unverified results
* A confirmed-invalid VAT ID never removes tax
* Optional display of the company name and address returned by VIES
* Optional integrations with popular PDF invoice plugins
* Optional display of a zero-value Tax/VAT line in checkout, order totals, and emails
* Privacy-friendly: only the VAT country prefix and number are sent to VIES
* WordPress personal-data export and erasure for current customer VAT data; order snapshots follow WooCommerce privacy and retention settings

Tax removal depends on your store's tax settings and the customer's tax destination. By default, domestic customers (whose WooCommerce taxable country matches your store's base country) keep normal tax, even with a valid VAT ID. You can turn off this domestic safeguard. Tax can also be removed for an unverified ID only if you enable the separate setting; it is off by default, and the domestic safeguard still applies. For eligible cross-border sales, a VAT-country / billing-country mismatch requires customer confirmation before tax can be removed.

Store owners and staff who can edit an order can review its verification history, including the submitted ID, result, check time, and billing country. When available, the customer's IP address and country are also shown to authorized staff. Troubleshooting logs keep up to 100 entries for 30 days and never store full VAT IDs or customer IP addresses.

Only the VAT country prefix and number are sent to VIES. The customer's IP address is not transmitted. See the [VIES information](https://ec.europa.eu/taxation_customs/vies/) and its [privacy notice](https://ec.europa.eu/taxation_customs/vies/#/disclaimer).

This free edition includes VAT ID checking and tax handling. The optional Pro edition adds reporting, scheduled rechecks, bulk tools, and advanced workflow features for stores that process higher volumes of checks.

### Upgrade to Pro

VAT ID Checker Pro adds tools designed for stores that need more control over verification work:

* Scheduled rechecks and retry controls for unresolved results
* Filterable recheck queue with bulk actions
* Filtered reports and CSV exports
* VIES failure threshold alerts
* Country-specific tax retention rules
* Cross-country risk review signals for staff, comparing the VAT country, billing country, and locally available IP geolocation country. These are review signals only; they do not show the customer's IP address or change VAT validity, checkout, or tax decisions.

Pro is a separate add-on and requires the free plugin to remain active.

### Requirements

* WordPress 6.8 or later
* PHP 8.3 or later
* WooCommerce 8.9 or later
* Tested with WooCommerce 11.2

== Installation ==

1. Upload the `lessthanweb-vat-id-checker` folder to the `/wp-content/plugins/` directory, or install the plugin through the WordPress Plugins screen.
2. Activate lessthanweb VAT ID Checker and WooCommerce.
3. Go to **WooCommerce → Vat ID** and choose how checkout should behave when VIES is unavailable.
4. Test your store's tax configuration with a qualified tax advisor before relying on tax removal.

== Frequently Asked Questions ==

= What happens when VIES is unavailable? =

You choose whether checkout may continue with the VAT ID marked as unverified, or whether the customer must wait until VIES responds. An outage is never treated as proof that an ID is invalid. Tax is retained for unverified IDs by default. A separate setting can allow tax removal for unverified IDs, but it is off by default, and the domestic tax safeguard still applies when enabled.

= Does a valid VAT ID always remove tax? =

No. Tax removal depends on your store's tax settings and eligibility rules. By default, domestic customers whose WooCommerce taxable country matches the store's base country keep normal tax, but you can turn off the **Keep tax for domestic VAT IDs** setting. For eligible cross-border sales, a VAT-country / billing-country mismatch also requires customer confirmation. A confirmed-invalid ID never removes tax.

= Which checkout types are supported? =

Both Classic Checkout and Checkout Block are supported. Customers can also view and update their VAT ID from My Account.

= Where can I review verification results? =

Go to **WooCommerce → Vat ID**. The Overview page shows configuration and verification counts. Verification history lists the latest result for each order. Individual orders have a VAT ID panel with the full history of checks. Users who can edit an order can re-check its saved VAT ID from that order screen; this adds a new result but does not change the order's taxes. **Overview → Logs** lists diagnostic reasons and keeps up to 100 entries for 30 days.

= Can I change where the VAT fields appear at checkout? =

Yes. Choose whether the VAT country and VAT ID fields appear in the billing address or order details section. The mismatch confirmation field is always placed in the order details section. In Checkout Block, billing address fields appear in both the billing and shipping address sections.

= Can I show the company details returned by VIES? =

Yes. Enable the option to display the available company name and address after a successful validation. These details are shown only during checkout and are never saved to the customer or order record. Some member states do not return this information.

= Which invoice plugins are supported? =

Optional integrations are available for:
* PDF Invoices & Packing Slips for WooCommerce (WP Overnight)
* YITH WooCommerce PDF Invoice & Shipping List

Both are disabled by default. You can customize the label that appears on the invoice.

= What data is sent to VIES? =

Only the VAT country prefix and VAT number are sent to the European Commission's VIES service. The customer's IP address is not transmitted. See the [VIES information](https://ec.europa.eu/taxation_customs/vies/) and [privacy notice](https://ec.europa.eu/taxation_customs/vies/#/disclaimer).

= How are VAT details handled for privacy / GDPR? =

Current customer VAT data is included in WordPress personal-data exports and is removed by the plugin's account-data eraser. Order verification snapshots are included in exports and are removed through WooCommerce's order privacy tools when WooCommerce erases order personal data; otherwise, they follow your store's normal order-retention and erasure policy. The plugin adds suggested text to WordPress's Privacy Policy Guide for you to review and edit.

= Does this plugin give tax or legal advice? =

No. Always review your tax settings and VAT treatment with a qualified tax advisor or accountant.

== Screenshots ==

1. VAT ID fields on the Checkout Block
2. My Account
3. Order screen – verification results panel
4. Plugin general settings
5. Plugin VIES behaviour settings

== Changelog ==

= 1.1.0 =
[BUG] Fixed tax not being removed for valid cross-border VAT IDs when WooCommerce could not determine the customer's tax destination.
[FEATURE] Added a setting to show concise or detailed VAT ID checkout messages. Concise messages are the default.

= 1.0.1 =
* Add an order verification details hook after the IP country for each attempt.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.1.0 =
[BUG] Fixed tax not being removed for valid cross-border VAT IDs when WooCommerce could not determine the customer's tax destination.
[FEATURE] Added a setting to show concise or detailed VAT ID checkout messages. Concise messages are the default.

= 1.0.1 =
Adds a public order verification details hook for developers.

= 1.0.0 =
Initial release.