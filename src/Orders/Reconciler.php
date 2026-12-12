<?php
/**
 * Recovers a payment whose webhook never arrived.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

use Kernfield\FastSpringGateway\FastSpring\ApiClient;
use Kernfield\FastSpringGateway\FastSpring\ApiException;
use Kernfield\FastSpringGateway\Logger;
use Kernfield\FastSpringGateway\Support\Arr;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the FastSpring order through the API and records it like the webhook would.
 *
 * The FastSpring order id comes either from an administrator ("Check with
 * FastSpring" on the order screen) or from the popup, which reports it to the
 * shopper's browser when the purchase completes. An id from the browser is not
 * trusted: the order is only paid when FastSpring confirms it carries this order's
 * id and key, so nobody can pay one order with the receipt of another.
 */
final class Reconciler {

	public const NO_ORDER_ID    = 'no_order_id';
	public const NOT_FOUND      = 'not_found';
	public const NOT_COMPLETED  = 'not_completed';
	public const NOT_THIS_ORDER = 'not_this_order';
	public const UNVERIFIED     = 'unverified';
	public const IN_USE         = 'in_use';
	public const BUSY           = 'busy';
	public const API_ERROR      = 'api_error';

	public function __construct(
		private ApiClient $api,
		private OrderLocator $locator,
		private PaymentRecorder $payments,
		private OrderLock $locks,
		private Logger $logger
	) {}

	/**
	 * Looks the order up in FastSpring and records the payment when it checks out.
	 *
	 * @param WC_Order $order       WooCommerce order.
	 * @param string   $fs_order_id FastSpring order id; empty to use the one already known.
	 * @param bool     $trusted     True when an administrator supplied the id.
	 * @return array{result: string, message: string} Result is a class or PaymentRecorder constant.
	 */
	public function reconcile( WC_Order $order, string $fs_order_id, bool $trusted ): array {
		$fs_order_id = trim( $fs_order_id );
		if ( '' === $fs_order_id ) {
			$fs_order_id = OrderMeta::text( $order, OrderMeta::FS_ORDER_ID );
		}
		if ( '' === $fs_order_id ) {
			$fs_order_id = OrderMeta::text( $order, OrderMeta::POPUP_ORDER_ID );
		}
		if ( '' === $fs_order_id ) {
			return self::result( self::NO_ORDER_ID, __( 'No FastSpring order is known for this order yet. Enter the order ID shown in the FastSpring app.', 'woocommerce-fastspring-gateway' ) );
		}
		if ( ! self::is_order_id( $fs_order_id ) ) {
			return self::result( self::NOT_FOUND, __( 'That is not a FastSpring order ID.', 'woocommerce-fastspring-gateway' ) );
		}

		try {
			$fs_order = $this->api->get_order( $fs_order_id );
		} catch ( ApiException $e ) {
			/* translators: %s: error message from FastSpring. */
			return self::result( self::API_ERROR, sprintf( __( 'FastSpring could not be asked about the order: %s', 'woocommerce-fastspring-gateway' ), $e->getMessage() ) );
		}
		if ( null === $fs_order ) {
			/* translators: %s: FastSpring order id. */
			return self::result( self::NOT_FOUND, sprintf( __( 'FastSpring has no order %s.', 'woocommerce-fastspring-gateway' ), $fs_order_id ) );
		}

		$reference = OrderLocator::reference( $fs_order, 'tags' );
		if ( $reference['id'] > 0 ) {
			if ( $reference['id'] !== $order->get_id() || ! hash_equals( $order->get_order_key(), $reference['key'] ) ) {
				/* translators: %s: FastSpring order id. */
				return self::result( self::NOT_THIS_ORDER, sprintf( __( 'FastSpring order %s belongs to a different WooCommerce order.', 'woocommerce-fastspring-gateway' ), $fs_order_id ) );
			}
		} elseif ( ! $trusted ) {
			// FastSpring's order lookup does not document order tags, so without them an
			// id reported by the browser cannot be tied to this order. The webhook will be.
			return self::result( self::UNVERIFIED, __( 'FastSpring did not confirm which order this payment belongs to.', 'woocommerce-fastspring-gateway' ) );
		}

		$other = $this->locator->by_fastspring_order_id( PaymentRecorder::fastspring_id( $fs_order ) );
		if ( null !== $other && $other->get_id() !== $order->get_id() ) {
			/* translators: 1: FastSpring order id, 2: WooCommerce order number. */
			return self::result( self::IN_USE, sprintf( __( 'FastSpring order %1$s is already recorded on order #%2$s.', 'woocommerce-fastspring-gateway' ), $fs_order_id, $other->get_order_number() ) );
		}

		if ( ! Arr::bool( $fs_order, 'completed' ) ) {
			/* translators: %s: FastSpring order id. */
			return self::result( self::NOT_COMPLETED, sprintf( __( 'FastSpring order %s is not completed yet.', 'woocommerce-fastspring-gateway' ), $fs_order_id ) );
		}

		if ( ! $this->locks->acquire( $order->get_id() ) ) {
			return self::result( self::BUSY, __( 'The order is being updated by another request. Try again in a minute.', 'woocommerce-fastspring-gateway' ) );
		}
		try {
			$fresh  = wc_get_order( $order->get_id() );
			$result = $this->payments->record( $fresh instanceof WC_Order ? $fresh : $order, $fs_order, 'api' );
		} finally {
			$this->locks->release( $order->get_id() );
		}

		$this->logger->info( 'Checked an order with FastSpring.', array( 'order' => $order->get_id(), 'fs_order' => $fs_order_id, 'result' => $result ) );

		$messages = array(
			PaymentRecorder::PAID             => __( 'FastSpring confirmed the payment and the order is now paid.', 'woocommerce-fastspring-gateway' ),
			PaymentRecorder::HELD             => __( 'FastSpring reports a payment that does not match the order. The order is on hold; see the order notes.', 'woocommerce-fastspring-gateway' ),
			PaymentRecorder::ALREADY_RECORDED => __( 'The FastSpring payment was already recorded on this order.', 'woocommerce-fastspring-gateway' ),
			PaymentRecorder::DUPLICATE        => __( 'This FastSpring order is a second payment for an order that is already paid. See the order notes.', 'woocommerce-fastspring-gateway' ),
			PaymentRecorder::TEST_IGNORED     => __( 'This is a FastSpring test order and the gateway is in live mode, so it was not recorded.', 'woocommerce-fastspring-gateway' ),
		);
		return self::result( $result, $messages[ $result ] ?? $result );
	}

	/**
	 * FastSpring order ids are URL-safe tokens, such as "nlDMs8sNTqWD-Qp3L3EhCw".
	 *
	 * @param string $value Candidate id.
	 */
	public static function is_order_id( string $value ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{6,64}$/', $value );
	}

	/**
	 * @return array{result: string, message: string}
	 */
	private static function result( string $result, string $message ): array {
		return array(
			'result'  => $result,
			'message' => $message,
		);
	}
}
