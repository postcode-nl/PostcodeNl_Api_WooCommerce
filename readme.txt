=== Postcode.eu Address Validation ===
Contributors: postcodenl
Tags: address validation, address autocomplete, postcode api, address api, postcode check
Stable tag: 2.10.0
Tested up to: 7.2
License: BSD-2-Clause-FreeBSD
License URI: https://directory.fsf.org/wiki/License:BSD-2-Clause-FreeBSD

Address autocomplete and validation using the Postcode.eu API. Supports both Dutch and international addresses.

== Description ==

Postcode.eu Address validation provides address autocomplete and validation with an easy to implement API. The API offers addresses from several European countries, and more countries are constantly being added. We only work with official sources such as postal companies and governments to ensure high quality and accurate data that is up to date.

The Postcode.eu Address Validation plugin uses the Dutch Postcode API and International Address API to streamline the checkout process. By offering autocomplete suggestions for both Dutch and international addresses, it simplifies address input for customers. This functionality helps improve the accuracy of deliveries, reduce return rates due to incorrect addresses, and increase overall customer satisfaction. The result is a more efficient e-commerce operation with a higher conversion rate.

= Features =
* **Address Autocompletion**: This feature drastically reduces the time and effort required to enter addresses, offering autofill suggestions as your customer types, applicable for both Dutch and international addresses.
* **Flexible Dutch Address Completion**: Choose to autocomplete Dutch addresses based on postcode and house number, or utilize the single field input feature for an even smoother process.
* **Europe-Wide Coverage**: Enjoy access to all supported countries within Europe with a single subscription, expanding the reach of your e-commerce business. [View a full list of supported countries here](https://www.postcode.eu/products/address-api/international).
* **Data Accuracy**: Our plugin draws on official, up-to-date sources such as national cadastre and postal companies, ensuring all address data is precise and accurate.
* **Risk-Free Testing**: Try out our API for free and without obligations, enabling you to see firsthand the benefits it can bring to your WooCommerce platform.
* **Typo Recognition**: The plugin uses smart technology to detect and correct spelling errors, preventing wrong entries from being saved in your system.
* **Formatted Address Output**: Choose to display an easy-to-read address for your customers, offering a clear and streamlined look instead of the standard address fields.
* **Manual Input Option**: Gives customers the freedom to bypass autocomplete and manually enter their address if they prefer, ensuring the checkout process is tailored to everyone's comfort level.
* **Privacy Protection**: There are no hidden tracking elements and your data is never resold.
* **Regular Updates**: Our system stays current with regular updates to supported countries, ensuring your business remains global without any extra effort.

= Account and Pricing =

To use the Postcode.eu Address Validation plugin, a separate account is required. Register your account at [account.postcode.eu](https://account.postcode.eu). You can test our service for free. After testing and implementing, you indicate that the subscription can start and you make the choice for a subscription. For information on pricing, [visit our website](https://www.postcode.eu/products/address-api/prices).

== Screenshots ==

1. A single field for address entry
2. To allow users to skip the autocomplete field and manually enter an address, there's an option to add a link to manual address entry
3. Get a Dutch address by postcode and house number. In this example asking the user to select from valid house number additions
4. A formatted address is shown when the postcode and house number combination is valid

== Installation ==

= Limiting orders from regions of a country =

Shipping can be limited by setting up [Shipping Zones in WooCommerce](https://woocommerce.com/document/setting-up-shipping-zones/).

For example, limiting shipping to French overseas territories, set up a shipping zone for France and add a postcode range of 97000...99000. Add specific shipping options, or only local pick up. Make sure the shipping zone is near the top of the list, shipping zones are matched from top to bottom.

= Address form field mapping =

We provide a filter to map WooCommerce address fields to address parts returned by the Postcode.eu API.

For more information and usage see our [GitHub page](https://github.com/postcode-nl/PostcodeNl_Api_WooCommerce#address-form-field-mapping).

= Limiting where scripts are loaded =

Scripts and styles load on every frontend page by default. The `postcodenl_enqueue_assets` filter limits this, for example to checkout and account pages. Autocomplete won't work on pages where the filter returns false.

For more information and usage see our [GitHub page](https://github.com/postcode-nl/PostcodeNl_Api_WooCommerce#limiting-where-scripts-are-loaded).

== Third-Party Service Usage ==

This plugin relies on the Postcode.eu API, a third-party service, for address autocompletion and validation. The use of this service is essential for the plugin's functionality, enabling it to provide accurate address suggestions and validations across multiple countries using official postal data.

- [Terms and Conditions](https://www.postcode.eu/documents/termsandconditions.pdf)
- [Privacy policy](https://www.postcode.eu/privacy)

=== API Usage Context ===

- The service is used during the checkout process to offer address autocompletion suggestions to the user.
- The plugin communicates with the Postcode.eu API servers to retrieve address data based on the input provided by the user.
- A valid Postcode.eu account is required to access the API services.

For more details on the Postcode.eu API and how to obtain an account, please visit [Postcode.eu](https://postcode.eu).

== Frequently Asked Questions ==

* View Frequently Asked Questions at https://www.postcode.eu/#faq.
* For more questions and answers, see https://kb.postcode.nl/help.
* If the above didn't answer your question, [contact us](https://www.postcode.eu/contact).

== Changelog ==

= 2.10.0 =
* Require WordPress 6.3 or higher.
* Add `postcodenl_enqueue_assets` filter to limit where frontend assets load.
* Make classic checkout script compatible with jQuery 4.
* Improve browser autofill prevention.
* Use minified autocomplete library.
* Improve handling of API errors and outages, including in blocks checkout.
* Fix province/state handling in classic checkout.
* Fix account status refresh on the settings page.
* Update street and building line when selecting a house number addition.
* Hide "unknown addition" option when no house number addition was entered.
* Fix missing text domain for "Enter an address" link.

= 2.9.3 =
* Show postcode and house number errors on checkout submit.
* Fix autocomplete in account address fields.

= 2.9.2 =
* Fix house number addition not updated in formatted output.

= 2.9.1 =
* Set address properties on valid address only.

= 2.9.0 =
* Support field mapping via filter.
* Support field mapping in blocks checkout.
* Set province/state in blocks checkout.
* Handle 503 response in Validate API calls
* Bugfixes and maintenance.

= 2.8.2 =
* Autofill Italian province field.
* Bugfixes and maintenance for blocks checkout.

= 2.8.1 =
* Fix repeated calls to account info.

= 2.8.0 =
* Handle API outage gracefully.
* Add nonce check to autocomplete requests.
* Allow selecting unknown house numbers in Dutch address.
* Improve theme compatibility.
* Clarify manual entry link only applies to full lookup method.

= 2.7.3 =
* Fix MyParcel compatibility by using native change event on address fields.
* Blocks checkout: fix validation not triggered on blur.
* Blocks checkout: fix autocomplete menu not updating.
* Fix checkout type detection.

= 2.7.2 =
* Fix notice about unregistered dependency in blocks checkout.

= 2.7.1 =
* Fix autocomplete missing from billing address when using pickup delivery.

= 2.7.0 =
* Add option to disallow PO boxes.
* Add debug information viewer to admin page.
* Add remove-button to formatted address.

= 2.6.4 =
* Fix NL disabled after changing lookup method.

= 2.6.3 =
* Fix compatibility with Divi checkout.

= 2.6.2 =
* Fix usage of potentially uninitialized shipping address.

= 2.6.1 =
* Fix compatibility with single billing and shipping form.

= 2.6.0 =
* Use Validate API for initial address values.
* Bugfixes and maintenance.

= 2.5.0 =
* Support Dutch Address API in blocks checkout.
* Bugfixes and maintenance.

= 2.4.3 =
* Fix compatibility with Twenty Twenty-* themes.
* Fix block editor compatibility.

= 2.4.2 =
* Fixed CartCheckoutUtils class potentially not found.
* Add dependency on autocomplete Javascript library in blocks integration.

= 2.4.1 =
* Fixed billing address values not synced from shipping address with use-shipping-as-billing option enabled.

= 2.4.0 =
* Add support for blocks checkout. Note that this currently only works with the single address input field. Autocomplete based on Dutch postcode and house number will be supported in a future version.

= 2.3.2 =
* Fixed issue with autocompleting from a prefilled address having multiple matches.

= 2.3.1 =
* Fix wrong number of parameters to vprintf.
* Fix nonce verification.
* Rename text domain to match plugin slug.

= 2.3.0 =
* Clarify licensing and third-party service usage.
* Security enhancements such as input sanitization and output escaping.
* Updated translations (see upgrade notice).

= 2.2.0 =
* Update autocomplete library to version 1.4.0.
* Replace curl with WP native methods.
* Other minor fixes.

== Upgrade Notice ==

= 2.3.1 =
* The text domain is renamed to match the plugin slug. This may require activating the plugin again. If you have added or customized translations for this plugin, then these will have to use the new text domain as well.

= 2.3.0 =
* This update includes changes to translatable strings due to enhancements in output escaping for improved security and code standards compliance. If you have customized or translated these strings, please review and update them accordingly.
