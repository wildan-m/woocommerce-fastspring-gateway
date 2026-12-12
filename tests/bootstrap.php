<?php
/**
 * PHPUnit bootstrap. The tests run without WordPress or WooCommerce: Brain Monkey
 * stands in for the functions a test needs, and small in-memory doubles stand in for
 * the WooCommerce order and REST classes.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/wordpress/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'FSG_PLUGIN_FILE', dirname( __DIR__ ) . '/woocommerce-fastspring-gateway.php' );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/doubles.php';
