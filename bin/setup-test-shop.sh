#!/usr/bin/env bash
#
# Sets up a WooCommerce test shop: store settings, selling locations, shipping,
# payment, sample products, a classic checkout page, and the Postcode.eu plugin.
#
# Run inside the tests container from the plugin checkout (the stack must be running):
#   docker compose run --rm -i tests bash bin/setup-test-shop.sh
#
# Or from the host:
#   npm run env:setup-shop
#
# bin/provision.sh offers this step at the end. Assumes WordPress, WooCommerce, and
# Storefront are installed. Safe to run repeatedly.
#
set -eu

ADMIN_USER="${ADMIN_USER:-admin}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-password}"

STORE_ADDRESS="${STORE_ADDRESS:-Teststraat 1}"
STORE_CITY="${STORE_CITY:-Amsterdam}"
STORE_POSTCODE="${STORE_POSTCODE:-1011AB}"

if ! wp core is-installed >/dev/null 2>&1; then
	echo "WordPress is not installed. Run bin/provision.sh first." >&2
	exit 1
fi

if ! wp plugin is-active woocommerce >/dev/null 2>&1; then
	echo "WooCommerce is not active. Run bin/provision.sh first." >&2
	exit 1
fi

# API credentials. Environment values skip the prompts; empty input keeps the
# currently stored values (or leaves them unset on a fresh install).
if [ -z "${POSTCODE_API_KEY+x}" ] && [ -t 0 ]; then
	printf 'Postcode.eu API key (Enter keeps the current value): ' >&2
	read -r -s POSTCODE_API_KEY || POSTCODE_API_KEY=""
	printf '\n' >&2
fi
if [ -z "${POSTCODE_API_SECRET+x}" ] && [ -t 0 ]; then
	printf 'Postcode.eu API secret (Enter keeps the current value): ' >&2
	read -r -s POSTCODE_API_SECRET || POSTCODE_API_SECRET=""
	printf '\n' >&2
fi
POSTCODE_API_KEY="${POSTCODE_API_KEY:-}"
POSTCODE_API_SECRET="${POSTCODE_API_SECRET:-}"

echo "Activating the Postcode.eu plugin..."
wp plugin is-active postcode-eu-address-validation >/dev/null 2>&1 \
	|| wp plugin activate postcode-eu-address-validation >/dev/null

echo "Configuring store settings..."
wp option update woocommerce_store_address "$STORE_ADDRESS" >/dev/null
wp option update woocommerce_store_city "$STORE_CITY" >/dev/null
wp option update woocommerce_store_postcode "$STORE_POSTCODE" >/dev/null
wp option update woocommerce_default_country "NL" >/dev/null
wp option update woocommerce_currency "EUR" >/dev/null
wp option update woocommerce_price_decimal_sep "," >/dev/null
wp option update woocommerce_price_thousand_sep "." >/dev/null
wp option update woocommerce_calc_taxes "no" >/dev/null
wp option update woocommerce_enable_guest_checkout "yes" >/dev/null
wp option update woocommerce_weight_unit "kg" >/dev/null
wp option update woocommerce_dimension_unit "cm" >/dev/null

echo "Configuring selling locations..."
wp option update woocommerce_allowed_countries "specific" >/dev/null
wp eval '
update_option("woocommerce_specific_allowed_countries", [
	"AT", "BE", "DK", "FI", "FR", "DE", "IT", "LU",
	"NL", "NO", "ES", "SE", "CH", "GB",
	// KZ is deliberately unsupported by the API; keep it for testing.
	"KZ",
]);
'
wp option update woocommerce_ship_to_countries "" >/dev/null

echo "Disabling tracking, marketplace suggestions, and coming-soon mode..."
wp option update woocommerce_allow_tracking "no" >/dev/null
wp option update woocommerce_show_marketplace_suggestions "no" >/dev/null
wp option update woocommerce_coming_soon "no" >/dev/null

echo "Configuring shipping zones..."
wp eval '
$nl = null;
foreach (WC_Shipping_Zones::get_zones() as $zoneData)
{
	if ("NL" === $zoneData["zone_name"])
	{
		$nl = new WC_Shipping_Zone($zoneData["id"]);
		break;
	}
}
if (!$nl)
{
	$nl = new WC_Shipping_Zone();
	$nl->set_zone_name("NL");
	$nl->add_location("NL", "country");
	$nl->save();
}
if (!$nl->get_shipping_methods())
{
	$nl->add_shipping_method("flat_rate");
}

$rest = new WC_Shipping_Zone(0); // Locations not covered by your other zones
if (!$rest->get_shipping_methods())
{
	$rest->add_shipping_method("flat_rate");
}
'

echo "Enabling cash on delivery..."
wp wc payment_gateway update cod --enabled=true --user="$ADMIN_USER" >/dev/null

echo "Creating sample products..."
wp eval '
// SKU-based so re-running does not create duplicates.
for ($i = 1; $i <= 3; $i++)
{
	$sku = "test-product-" . $i;
	if (wc_get_product_id_by_sku($sku))
	{
		continue;
	}
	$product = new WC_Product_Simple();
	$product->set_name("Test product " . $i);
	$product->set_regular_price(($i * 5) . ".95");
	$product->set_status("publish");
	$product->set_sku($sku);
	$product->save();
}
'

echo "Creating the classic checkout page..."
wp eval '
$page = get_page_by_path("classic-checkout");
if (!$page)
{
	$pageId = wp_insert_post([
		"post_type" => "page",
		"post_status" => "publish",
		"post_title" => "Classic checkout",
		"post_name" => "classic-checkout",
		"post_content" => "[woocommerce_checkout]",
	]);
	$page = get_post($pageId);
}
if ($page)
{
	echo "Classic checkout: " . get_permalink($page) . PHP_EOL;
}
'

echo "Configuring the Postcode.eu plugin..."
# The option is a serialized PHP array, so use eval. Merge with existing values:
# empty credentials keep the current key/secret, and other settings are preserved.
# The country cache is deliberately stale so the settings page refetches the real
# list when the credentials are valid; the stored list keeps the page renderable
# when they are empty or invalid.
POSTCODE_API_KEY="$POSTCODE_API_KEY" POSTCODE_API_SECRET="$POSTCODE_API_SECRET" \
wp eval '
$options = get_option("_postcodenl_address_autocomplete_options", []);
if (!is_array($options))
{
	$options = [];
}

$apiKey = (string) getenv("POSTCODE_API_KEY");
$apiSecret = (string) getenv("POSTCODE_API_SECRET");

if ("" !== $apiKey)
{
	$options["apiKey"] = $apiKey;
}
elseif (!array_key_exists("apiKey", $options))
{
	$options["apiKey"] = "";
}

if ("" !== $apiSecret)
{
	$options["apiSecret"] = $apiSecret;
}
elseif (!array_key_exists("apiSecret", $options))
{
	$options["apiSecret"] = "";
}

$supportedCountries = [
	[ "iso2" => "AT", "iso3" => "AUT", "name" => "Austria" ],
	[ "iso2" => "BE", "iso3" => "BEL", "name" => "Belgium" ],
	[ "iso2" => "DK", "iso3" => "DNK", "name" => "Denmark" ],
	[ "iso2" => "FI", "iso3" => "FIN", "name" => "Finland" ],
	[ "iso2" => "FR", "iso3" => "FRA", "name" => "France" ],
	[ "iso2" => "DE", "iso3" => "DEU", "name" => "Germany" ],
	[ "iso2" => "IT", "iso3" => "ITA", "name" => "Italy" ],
	[ "iso2" => "LU", "iso3" => "LUX", "name" => "Luxembourg" ],
	[ "iso2" => "NL", "iso3" => "NLD", "name" => "Netherlands" ],
	[ "iso2" => "NO", "iso3" => "NOR", "name" => "Norway" ],
	[ "iso2" => "ES", "iso3" => "ESP", "name" => "Spain" ],
	[ "iso2" => "SE", "iso3" => "SWE", "name" => "Sweden" ],
	[ "iso2" => "CH", "iso3" => "CHE", "name" => "Switzerland" ],
	[ "iso2" => "GB", "iso3" => "GBR", "name" => "United Kingdom" ],
];
$options["supportedCountries"] = wp_json_encode($supportedCountries);
$options["apiAccountInfoDateTime"] = gmdate("Y-m-d H:i:s", strtotime("-2 days"));

update_option("_postcodenl_address_autocomplete_options", $options);
'

# Separate eval, so the plugin loads the credentials stored above. Countries first,
# like the settings form: an active account refresh marks the country list as fresh.
wp eval '
$options = PostcodeNl\AddressAutocomplete\Main::getInstance()->getOptions();
if (!$options->hasKeyAndSecret())
{
	echo "Postcode.eu API credentials not set: add them on the plugin settings page." . PHP_EOL;
	return;
}
$options->getSupportedCountries();
$options->updateAccountInformation();
echo "Postcode.eu API account status: " . $options->getApiStatusDescription() . PHP_EOL;
'

echo "Test shop ready: $(wp option get home) (admin: $ADMIN_USER / $ADMIN_PASSWORD)"
echo "Store address: $STORE_ADDRESS, $STORE_POSTCODE $STORE_CITY"
