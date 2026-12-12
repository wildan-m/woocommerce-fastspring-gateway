<?php
/**
 * Mutual exclusion per order.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

/**
 * A payment webhook, a refund webhook and a "Check with FastSpring" lookup for the
 * same order can arrive at the same moment. Each reads the order, decides, and writes;
 * without a lock two of them could both pay the order or both count one refund.
 */
interface OrderLock {

	/**
	 * Takes the lock; false when another request holds it.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public function acquire( int $order_id ): bool;

	/**
	 * Releases a lock taken by acquire().
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public function release( int $order_id ): void;
}
