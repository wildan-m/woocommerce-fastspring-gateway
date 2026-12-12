<?php
/**
 * Finds the WooCommerce order behind a FastSpring order or return.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

use Kernfield\FastSpringGateway\Support\Arr;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * The session carries the WooCommerce order id and order key as order tags and as
 * attributes on every cart line. FastSpring echoes tags on the order (and on the
 * original order inside a return) and attributes on each item, so either one leads
 * back. Both the id and the key must match: the id alone is guessable and repeats
 * across a live shop and its staging copy.
 */
final class OrderLocator {

	/**
	 * Order for an order.completed payload or an order read through the API.
	 *
	 * @param array<mixed> $fs_order FastSpring order.
	 */
	public function for_payment( array $fs_order ): ?WC_Order {
		return $this->from_reference( self::reference( $fs_order, 'tags' ) );
	}

	/**
	 * Order for a return.created payload.
	 *
	 * @param array<mixed> $fs_return FastSpring return.
	 */
	public function for_return( array $fs_return ): ?WC_Order {
		$order = $this->from_reference( self::reference( $fs_return, 'original.tags' ) );
		if ( null !== $order ) {
			return $order;
		}

		$original = Arr::string( $fs_return, 'original.id' );
		if ( '' === $original ) {
			$original = Arr::string( $fs_return, 'original.order' );
		}
		return '' === $original ? null : $this->by_fastspring_order_id( $original );
	}

	/**
	 * Order a FastSpring order was recorded on.
	 *
	 * @param string $fs_order_id FastSpring order id.
	 */
	public function by_fastspring_order_id( string $fs_order_id ): ?WC_Order {
		// meta_key and meta_value work with both order storage back ends; a meta_query
		// array is ignored by the posts back end.
		$orders = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 1,
				'return'     => 'objects',
				'meta_key'   => OrderMeta::FS_ORDER_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $fs_order_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$order = is_array( $orders ) ? reset( $orders ) : null;
		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Order named by an id and key pair, when both match.
	 *
	 * @param array{id: int, key: string} $reference Order id and key.
	 */
	public function from_reference( array $reference ): ?WC_Order {
		if ( $reference['id'] <= 0 || '' === $reference['key'] ) {
			return null;
		}
		$order = wc_get_order( $reference['id'] );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		return hash_equals( $order->get_order_key(), $reference['key'] ) ? $order : null;
	}

	/**
	 * Order id and key from the tags at a path, or from the first item that carries
	 * them as attributes.
	 *
	 * @param array<mixed> $payload FastSpring order or return.
	 * @param string       $path    Where the tags sit.
	 * @return array{id: int, key: string}
	 */
	public static function reference( array $payload, string $path ): array {
		$tags = Arr::array( $payload, $path );
		if ( '' !== Arr::string( $tags, 'wc_order_id' ) && '' !== Arr::string( $tags, 'wc_order_key' ) ) {
			return self::pair( $tags );
		}
		foreach ( Arr::list_of_arrays( $payload, 'items' ) as $item ) {
			$attributes = Arr::array( $item, 'attributes' );
			if ( '' !== Arr::string( $attributes, 'wc_order_id' ) && '' !== Arr::string( $attributes, 'wc_order_key' ) ) {
				return self::pair( $attributes );
			}
		}
		return array(
			'id'  => 0,
			'key' => '',
		);
	}

	/**
	 * @param array<mixed> $values Tags or attributes.
	 * @return array{id: int, key: string}
	 */
	private static function pair( array $values ): array {
		$id = Arr::string( $values, 'wc_order_id' );
		return array(
			'id'  => ctype_digit( $id ) ? (int) $id : 0,
			'key' => Arr::string( $values, 'wc_order_key' ),
		);
	}
}
