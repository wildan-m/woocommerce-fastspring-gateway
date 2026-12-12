<?php
/**
 * Order meta keys written by the gateway.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

use WC_Order;

/**
 * All meta goes through the WC_Order API, so it works with both order storage
 * back ends (posts and HPOS custom order tables).
 */
final class OrderMeta {

	public const SESSION_ID       = '_fsg_session_id';
	public const SESSION_EXPIRES  = '_fsg_session_expires';
	public const SESSION_MODE     = '_fsg_session_mode';
	public const EXPECTED_MINOR   = '_fsg_expected_minor';
	public const QUOTE            = '_fsg_quote';
	public const FS_ORDER_ID      = '_fsg_order_id';
	public const FS_REFERENCE     = '_fsg_reference';
	public const FS_CURRENCY      = '_fsg_currency';
	public const FS_TOTAL         = '_fsg_total';
	public const FS_TAX           = '_fsg_tax';
	public const FS_LIVE          = '_fsg_live';
	public const FS_INVOICE_URL   = '_fsg_invoice_url';
	public const PAYMENT_STATE    = '_fsg_payment_state';
	public const POPUP_ORDER_ID   = '_fsg_popup_order_id';
	public const DUPLICATE_ORDERS = '_fsg_duplicate_order_ids';
	public const REFUNDS          = '_fsg_refunds';
	public const DEFERRED_RETURNS = '_fsg_deferred_returns';
	public const LAST_RECONCILE   = '_fsg_last_reconcile';
	public const REFUND_RETURN_ID = '_fsg_return_id';

	public const STATE_PAID = 'paid';
	public const STATE_HELD = 'held';

	/**
	 * String meta value.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Meta key.
	 */
	public static function text( WC_Order $order, string $key ): string {
		$value = $order->get_meta( $key );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Array meta value keyed by string.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Meta key.
	 * @return array<string, mixed>
	 */
	public static function map( WC_Order $order, string $key ): array {
		$value = $order->get_meta( $key );
		if ( ! is_array( $value ) ) {
			return array();
		}
		$map = array();
		foreach ( $value as $index => $entry ) {
			$map[ (string) $index ] = $entry;
		}
		return $map;
	}

	/**
	 * Whether FastSpring has reported a payment for this order, accepted or held.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function has_fastspring_payment( WC_Order $order ): bool {
		return '' !== self::text( $order, self::FS_ORDER_ID );
	}
}
