<?php
/**
 * Chooses the order storage before the store is seeded.
 *
 * New WooCommerce stores use HPOS, but WooCommerce installed by a Playground blueprint
 * starts on posts storage. This switches to HPOS unless start.sh was run with HPOS=no.
 * It runs as its own blueprint step because WooCommerce picks the order data store
 * when it loads, so the seed must run in a later request.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Internal\Features\FeaturesController;

defined( 'ABSPATH' ) || exit;

$kf_hpos = 'no' !== trim( (string) @file_get_contents( '/seed/hpos' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The file is optional.

// Updating the option creates the order tables when they are missing.
wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'custom_order_tables', $kf_hpos );
