<?php
/**
 * Download permissions of an order.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

/**
 * Removes the download permissions WooCommerce granted for one product of an order.
 */
interface DownloadAccess {

	/**
	 * @param int $order_id   Order.
	 * @param int $product_id Product or variation the permissions were granted for.
	 * @return int Number of permissions removed.
	 */
	public function revoke( int $order_id, int $product_id ): int;
}
