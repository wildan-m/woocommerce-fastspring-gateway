<?php
/**
 * Download permissions through the WooCommerce customer download data store.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

use WC_Customer_Download;
use WC_Customer_Download_Data_Store;
use WC_Data_Store;

defined( 'ABSPATH' ) || exit;

final class WcDownloadAccess implements DownloadAccess {

	public function revoke( int $order_id, int $product_id ): int {
		/**
		 * The data store forwards these calls to the customer download store.
		 *
		 * @var WC_Customer_Download_Data_Store $store
		 */
		$store     = WC_Data_Store::load( 'customer-download' );
		$downloads = $store->get_downloads(
			array(
				'order_id'   => $order_id,
				'product_id' => $product_id,
			)
		);

		$removed = 0;
		foreach ( $downloads as $download ) {
			if ( $download instanceof WC_Customer_Download ) {
				$store->delete_by_id( $download->get_id() );
				++$removed;
			}
		}
		return $removed;
	}
}
