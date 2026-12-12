<?php
/**
 * Seeds the Kernfield Type Foundry store in WordPress Playground.
 *
 * Runs once from the blueprint, after WooCommerce and the gateway are active:
 * store settings, the gateway in test mode, two font families with a desktop and a
 * web licence each (downloadable ZIPs), a 10% coupon, a classic checkout page, a
 * customer and two pending orders. Everything the check script needs to know is
 * written to /seed/state.json.
 *
 * Every person, address and order here is fictional test data.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a value start.sh wrote into the seed folder.
 */
function kernfield_seed_value( string $file, string $fallback ): string {
	$value = is_readable( '/seed/' . $file ) ? trim( (string) file_get_contents( '/seed/' . $file ) ) : '';
	return '' !== $value ? $value : $fallback;
}

$kf_password = kernfield_seed_value( 'admin-password', 'password' );
$kf_secret   = kernfield_seed_value( 'webhook-secret', 'kernfield-local-webhook-secret' );
$kf_api      = array(
	'username' => 'KFLOCALAPIUSER',
	'password' => 'kf-local-api-password',
);

wp_set_current_user( 1 );
wp_set_password( $kf_password, 1 );
wp_update_user(
	array(
		'ID'           => 1,
		'user_email'   => 'manager@kernfield.test',
		'first_name'   => 'Test',
		'last_name'    => 'Manager',
		'display_name' => 'Test Manager',
	)
);

// Store: US dollars, no WooCommerce tax (FastSpring is the merchant of record), open to visitors.
$kf_options = array(
	'woocommerce_currency'                  => 'USD',
	'woocommerce_default_country'           => 'US:CA',
	'woocommerce_store_address'             => '1 Test Street',
	'woocommerce_store_city'                => 'Testville',
	'woocommerce_store_postcode'            => '94016',
	'woocommerce_calc_taxes'                => 'no',
	'woocommerce_enable_guest_checkout'     => 'yes',
	'woocommerce_coming_soon'               => 'no',
	'woocommerce_store_pages_only'          => 'no',
	'woocommerce_downloads_require_login'   => 'no',
	'woocommerce_file_download_method'      => 'force',
	'woocommerce_allow_tracking'            => 'no',
	'woocommerce_show_marketplace_suggestions' => 'no',
	'woocommerce_task_list_hidden'          => 'yes',
	'woocommerce_onboarding_profile'        => array( 'skipped' => true ),
);
foreach ( $kf_options as $kf_name => $kf_value ) {
	update_option( $kf_name, $kf_value );
}

update_option(
	'woocommerce_fastspring_settings',
	array(
		'enabled'         => 'yes',
		'title'           => 'Card and other payment methods',
		'description'     => 'Pay in a secure FastSpring window without leaving this page.',
		'testmode'        => 'yes',
		'storefront'      => 'kernfield.onfastspring.com/popup-kernfield',
		'api_username'    => $kf_api['username'],
		'api_password'    => $kf_api['password'],
		'webhook_secret'  => $kf_secret,
		'carrier_product' => 'font-licence',
		'debug'           => 'yes',
	)
);

// The API stand-in answers the gateway's FastSpring calls; this site has no FastSpring account.
wp_mkdir_p( WPMU_PLUGIN_DIR );
copy( '/seed/fastspring-api-stand-in.php', WPMU_PLUGIN_DIR . '/fastspring-api-stand-in.php' );
wp_mkdir_p( '/seed/api-log' );
wp_mkdir_p( '/seed/api-orders' );

/**
 * Writes a font ZIP into the WooCommerce uploads folder (an approved download
 * directory) and returns its URL.
 */
function kernfield_font_zip( string $slug, string $family, string $licence ): string {
	$uploads = wp_upload_dir();
	$folder  = $uploads['basedir'] . '/woocommerce_uploads/kernfield';
	wp_mkdir_p( $folder );
	$path = $folder . '/' . $slug . '.zip';
	if ( class_exists( 'ZipArchive' ) ) {
		$zip = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( $slug . '/LICENCE.txt', $family . ', ' . $licence . ". Kernfield Type Foundry test download.\n" );
		$zip->close();
	} else {
		// An empty archive: the end-of-central-directory record alone.
		file_put_contents( $path, "PK\x05\x06" . str_repeat( "\0", 18 ) );
	}
	return $uploads['baseurl'] . '/woocommerce_uploads/kernfield/' . $slug . '.zip';
}

/**
 * Creates a font family with a desktop and a web licence and returns the variation ids.
 *
 * @param array{desktop: string, web: string} $prices Licence prices.
 * @return array{desktop: int, web: int}
 */
function kernfield_font_family( string $family, string $slug, array $prices ): array {
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Licence' );
	$attribute->set_options( array( 'Desktop licence', 'Web licence' ) );
	$attribute->set_visible( true );
	$attribute->set_variation( true );

	$product = new WC_Product_Variable();
	$product->set_name( $family );
	$product->set_slug( $slug );
	$product->set_status( 'publish' );
	$product->set_short_description( $family . ' in four weights, licensed for desktop apps or for web sites.' );
	$product->set_attributes( array( $attribute ) );
	$product->set_default_attributes( array( 'licence' => 'Desktop licence' ) );
	$parent_id = $product->save();

	$ids = array();
	foreach ( array( 'desktop' => 'Desktop licence', 'web' => 'Web licence' ) as $key => $licence ) {
		// WooCommerce generates download ids only for downloads passed as arrays.
		$download = new WC_Product_Download();
		$download->set_id( wp_generate_uuid4() );
		$download->set_name( $family . ' ' . $licence . ' (OTF and WOFF2)' );
		$download->set_file( kernfield_font_zip( $slug . '-' . $key, $family, $licence ) );

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_attributes( array( 'licence' => $licence ) );
		$variation->set_regular_price( $prices[ $key ] );
		$variation->set_sku( strtoupper( $slug . '-' . $key ) );
		$variation->set_virtual( true );
		$variation->set_downloadable( true );
		$variation->set_downloads( array( $download ) );
		$variation->set_download_limit( -1 );
		$variation->set_download_expiry( -1 );
		$ids[ $key ] = $variation->save();
	}
	WC_Product_Variable::sync( $parent_id );

	return $ids;
}

$kf_orlen   = kernfield_font_family(
	'Orlen Sans',
	'orlen-sans',
	array(
		'desktop' => '49.00',
		'web'     => '69.00',
	)
);
$kf_tessary = kernfield_font_family(
	'Tessary Serif',
	'tessary-serif',
	array(
		'desktop' => '59.00',
		'web'     => '89.00',
	)
);

$kf_coupon = new WC_Coupon();
$kf_coupon->set_code( 'kernfield10' );
$kf_coupon->set_discount_type( 'percent' );
$kf_coupon->set_amount( '10' );
$kf_coupon->set_description( '10% off every licence.' );
$kf_coupon->save();

// The default checkout page holds the Checkout block; this page holds the classic shortcode.
$kf_classic_page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Classic checkout',
		'post_name'    => 'classic-checkout',
		'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
	)
);

// WordPress installs a placeholder page that would otherwise sit in the theme's navigation.
$kf_placeholder_page = get_page_by_path( 'sample-page' );
if ( $kf_placeholder_page instanceof WP_Post ) {
	wp_trash_post( $kf_placeholder_page->ID );
}

$kf_customer_id = wp_insert_user(
	array(
		'user_login'   => 'customer1',
		'user_email'   => 'customer1@kernfield.test',
		'user_pass'    => $kf_password,
		'first_name'   => 'Test',
		'last_name'    => 'Customer 1',
		'display_name' => 'Test Customer 1',
		'role'         => 'customer',
	)
);
$kf_billing = array(
	'first_name' => 'Test',
	'last_name'  => 'Customer 1',
	'email'      => 'customer1@kernfield.test',
	'phone'      => '',
	'address_1'  => '1 Test Street',
	'city'       => 'Testville',
	'state'      => 'CA',
	'postcode'   => '94016',
	'country'    => 'US',
);
$kf_customer = new WC_Customer( (int) $kf_customer_id );
foreach ( $kf_billing as $kf_field => $kf_value ) {
	$kf_customer->{'set_billing_' . $kf_field}( $kf_value );
}
$kf_customer->save();

/**
 * A pending FastSpring order for Test Customer 1: Orlen Sans desktop licence and
 * Tessary Serif web licence, 138.00 USD, as the webhook fixtures expect.
 *
 * @param int                   $customer_id Customer.
 * @param array<string, string> $billing     Billing address.
 * @param list<int>             $variations  Variation ids, in line order.
 * @return array{id: int, key: string, items: list<int>, edit_url: string}
 */
function kernfield_pending_order( int $customer_id, array $billing, array $variations ): array {
	$order = wc_create_order(
		array(
			'customer_id' => $customer_id,
			'created_via' => 'checkout',
		)
	);
	foreach ( $variations as $variation_id ) {
		$product = wc_get_product( $variation_id );
		if ( $product instanceof WC_Product ) {
			$order->add_product( $product, 1 );
		}
	}
	$order->set_address( $billing, 'billing' );
	$order->set_payment_method( 'fastspring' );
	$order->set_payment_method_title( 'Card and other payment methods' );
	$order->set_customer_ip_address( '192.0.2.10' );
	$order->set_customer_user_agent( 'Mozilla/5.0 (Kernfield test browser)' );
	$order->calculate_totals( false );
	$order->set_status( 'pending' );
	$order->save();

	return array(
		'id'       => $order->get_id(),
		'key'      => $order->get_order_key(),
		'items'    => array_values( array_map( 'intval', array_keys( $order->get_items() ) ) ),
		'edit_url' => $order->get_edit_order_url(),
	);
}

$kf_orders = array(
	'webhook' => kernfield_pending_order( (int) $kf_customer_id, $kf_billing, array( $kf_orlen['desktop'], $kf_tessary['web'] ) ),
	'cli'     => kernfield_pending_order( (int) $kf_customer_id, $kf_billing, array( $kf_orlen['desktop'], $kf_tessary['web'] ) ),
);

// The WP-CLI check replays the order.completed fixture under its own event and order ids,
// so the HTTP check of the other order still starts from an unseen event.
$kf_fixture = (string) file_get_contents( '/seed/fixtures/order-completed.json' );
file_put_contents(
	'/seed/order-completed-cli.json',
	strtr(
		$kf_fixture,
		array(
			'Kf3vR8tYq2LmN6wXc1BzDa' => 'KfCliReplay7Hq2Wn5Lx8Tz',
			'KFq7Tm2xNc4RbW9sLe6vYd' => 'KFcli4Rb8Tm2Xq6Nw9Lc3V',
			'KER261212-4410-62193'   => 'KER261212-4410-62200',
		)
	)
);

file_put_contents(
	'/seed/state.json',
	(string) wp_json_encode(
		array(
			'admin'      => array(
				'user'     => 'admin',
				'password' => $kf_password,
			),
			'customer'   => array(
				'id'    => (int) $kf_customer_id,
				'user'  => 'customer1',
				'email' => 'customer1@kernfield.test',
			),
			'secret'     => $kf_secret,
			'api'        => $kf_api,
			'hpos'       => OrderUtil::custom_orders_table_usage_is_enabled(),
			'variations' => array(
				'orlen_desktop'   => $kf_orlen['desktop'],
				'orlen_web'       => $kf_orlen['web'],
				'tessary_desktop' => $kf_tessary['desktop'],
				'tessary_web'     => $kf_tessary['web'],
			),
			'coupon'     => 'kernfield10',
			'pages'      => array(
				'checkout'         => wc_get_checkout_url(),
				'classic_checkout' => get_permalink( (int) $kf_classic_page ),
			),
			'orders'     => $kf_orders,
			'versions'   => array(
				'php'         => PHP_VERSION,
				'wordpress'   => get_bloginfo( 'version' ),
				'woocommerce' => WC()->version,
			),
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	)
);
