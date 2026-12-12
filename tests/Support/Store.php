<?php
/**
 * Orders and refunds held in memory.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Support;

use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Refund;
use WP_Error;

/**
 * Backs wc_get_order(), wc_get_orders() and wc_create_refund() in tests, with the
 * rules of the real functions that the plugin depends on: the refund amount must
 * not exceed what is left, refunded line items of simple products lose their
 * downloads (variations keep them, as in WooCommerce), and a full refund marks the
 * order refunded.
 */
final class Store {

	/** @var array<int, WC_Order> */
	public array $orders = array();

	/** @var list<array<string, mixed>> Arguments of every wc_create_refund() call. */
	public array $refund_calls = array();

	public ?string $refuse_refunds = null;

	private int $next_refund_id = 9001;

	public function add( WC_Order $order ): WC_Order {
		$this->orders[ $order->get_id() ] = $order;
		return $order;
	}

	public function get( mixed $id ): WC_Order|false {
		return $this->orders[ (int) $id ] ?? false;
	}

	/**
	 * @param array<string, mixed> $args Query arguments; only meta_key/meta_value are supported.
	 * @return list<WC_Order>
	 */
	public function query( array $args ): array {
		$found = array();
		foreach ( $this->orders as $order ) {
			if ( isset( $args['meta_key'] ) && $order->get_meta( (string) $args['meta_key'] ) !== ( $args['meta_value'] ?? null ) ) {
				continue;
			}
			$found[] = $order;
		}
		return array_slice( $found, 0, (int) ( $args['limit'] ?? 10 ) );
	}

	/**
	 * @param array<string, mixed> $args wc_create_refund() arguments.
	 */
	public function create_refund( array $args ): WC_Order_Refund|WP_Error {
		$this->refund_calls[] = $args;
		$order                = $this->get( $args['order_id'] ?? 0 );
		if ( ! $order ) {
			return new WP_Error( 'invalid_order', 'Invalid order ID.' );
		}
		if ( null !== $this->refuse_refunds ) {
			return new WP_Error( 'refund_failed', $this->refuse_refunds );
		}

		$amount    = (float) $args['amount'];
		$remaining = (float) $order->get_remaining_refund_amount();
		if ( $amount < 0 || $amount > $remaining + 0.000001 ) {
			return new WP_Error( 'invalid_amount', 'Invalid refund amount.' );
		}

		$lines  = is_array( $args['line_items'] ?? null ) ? $args['line_items'] : array();
		$refund = new WC_Order_Refund( $this->next_refund_id++, (string) $args['amount'], (string) ( $args['reason'] ?? '' ), $lines );

		$order->refunds[] = $refund;
		foreach ( array_keys( $lines ) as $item_id ) {
			$item = $order->items['line_item'][ (int) $item_id ] ?? null;
			// WooCommerce looks the permissions up by parent product id, which misses the
			// permissions of a variation (stored under the variation id).
			if ( $item instanceof WC_Order_Item_Product && $item->get_variation_id() > 0 ) {
				continue;
			}
			$order->revoked_downloads[] = (int) $item_id;
		}
		if ( $remaining - $amount <= 0.000001 ) {
			$order->status = 'refunded';
		}
		return $refund;
	}
}
