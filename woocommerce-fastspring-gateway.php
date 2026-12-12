<?php
/**
 * Plugin Name:          FastSpring Gateway for WooCommerce
 * Description:          Takes WooCommerce payments through FastSpring as merchant of record: the whole cart is paid in an on-site FastSpring popup, signed webhooks mark the order paid so WooCommerce delivers the downloads, and FastSpring refunds are recorded in WooCommerce.
 * Version:              1.0.0
 * Requires at least:    6.5
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Kernfield Type Foundry
 * License:              Proprietary
 * Text Domain:          woocommerce-fastspring-gateway
 * WC requires at least: 8.6
 * WC tested up to:      11.3
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'FSG_PLUGIN_FILE', __FILE__ );

if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
} else {
	// The plugin has no runtime dependencies, so a copy without vendor/ still loads its own classes.
	spl_autoload_register(
		static function ( string $class_name ): void {
			$prefix = 'Kernfield\\FastSpringGateway\\';
			if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
				return;
			}
			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	);
}

register_activation_hook( __FILE__, array( Kernfield\FastSpringGateway\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Kernfield\FastSpringGateway\Installer::class, 'deactivate' ) );

add_action( 'before_woocommerce_init', array( Kernfield\FastSpringGateway\Installer::class, 'declare_compatibility' ) );
add_action( 'plugins_loaded', array( Kernfield\FastSpringGateway\Plugin::class, 'boot' ) );
