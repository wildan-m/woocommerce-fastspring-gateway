<?php
/**
 * Shows FastSpring's tax and total wherever WooCommerce lists order totals.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce total is the price before tax; the buyer was charged FastSpring's
 * total with tax, possibly in their own currency. Showing both on the order-received
 * page, in My Account and in the order emails avoids "why was I charged more?"
 * questions.
 */
final class TotalsDisplay {

	public static function register(): void {
		add_filter( 'woocommerce_get_order_item_totals', array( self::class, 'add_rows' ), 10, 2 );
	}

	/**
	 * @param array<string, array{label: string, value: string}> $rows  Totals rows.
	 * @param WC_Order                                           $order Order.
	 * @return array<string, array{label: string, value: string}>
	 */
	public static function add_rows( array $rows, WC_Order $order ): array {
		$currency = OrderMeta::text( $order, OrderMeta::FS_CURRENCY );
		$total    = OrderMeta::text( $order, OrderMeta::FS_TOTAL );
		if ( '' === $currency || '' === $total ) {
			return $rows;
		}

		$rows['fsg_tax']   = array(
			'label' => __( 'Tax collected by FastSpring:', 'woocommerce-fastspring-gateway' ),
			'value' => wc_price( (float) OrderMeta::text( $order, OrderMeta::FS_TAX ), array( 'currency' => $currency ) ),
		);
		$rows['fsg_total'] = array(
			'label' => __( 'Total charged by FastSpring:', 'woocommerce-fastspring-gateway' ),
			'value' => wc_price( (float) $total, array( 'currency' => $currency ) ),
		);
		return $rows;
	}
}
