<?php
/**
 * The endpoint the checkout page polls after the popup closes.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Rest;

use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Orders\Reconciler;
use Kernfield\FastSpringGateway\Plugin;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/wc-fastspring/v1/orders/{id}/status with the order key.
 *
 * Tells the page whether the webhook has paid the order yet, so it can move on to the
 * order-received page as soon as it has. Guests can call it, so the order key is the
 * credential: a wrong key gets the same 404 as a missing order and reveals nothing.
 *
 * When the popup reported its FastSpring order id and no webhook has arrived, the
 * order is looked up through the API, at most once every 15 seconds per order. A
 * delayed or misconfigured webhook then costs the shopper a few seconds, not a
 * "your order is pending" page.
 */
final class OrderStatusController {

	private const RECONCILE_INTERVAL = 15;

	/**
	 * @param callable(): ?Reconciler $reconciler Builds the reconciler; null without API credentials.
	 */
	public function __construct( private $reconciler ) {}

	public static function register(): void {
		register_rest_route(
			Plugin::REST_NAMESPACE,
			'/orders/(?P<id>\d+)/status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static fn ( WP_REST_Request $request ): WP_REST_Response => Plugin::order_status_controller()->handle( $request ),
				'permission_callback' => array( self::class, 'can_read' ),
				'args'                => array(
					'id'       => array(
						'type'     => 'integer',
						'required' => true,
					),
					'key'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'fs_order' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_read( WP_REST_Request $request ) {
		return null !== self::order( $request )
			? true
			: new WP_Error( 'fsg_order_not_found', __( 'Order not found.', 'woocommerce-fastspring-gateway' ), array( 'status' => 404 ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$order = self::order( $request );
		if ( null === $order ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		$fs_order = self::text_param( $request, 'fs_order' );
		if ( '' !== $fs_order && Reconciler::is_order_id( $fs_order ) && Plugin::GATEWAY_ID === $order->get_payment_method() && ! OrderMeta::has_fastspring_payment( $order ) ) {
			$order = $this->maybe_reconcile( $order, $fs_order );
		}

		$response = new WP_REST_Response(
			array(
				'state'    => self::state( $order ),
				'redirect' => $order->get_checkout_order_received_url(),
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * What the page should do: "paid" and "held" go to the order-received page now,
	 * "pending" keeps polling.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function state( WC_Order $order ): string {
		if ( $order->is_paid() ) {
			return 'paid';
		}
		if ( OrderMeta::STATE_HELD === OrderMeta::text( $order, OrderMeta::PAYMENT_STATE ) ) {
			return 'held';
		}
		return 'pending';
	}

	/**
	 * @param WC_Order $order    Unpaid order.
	 * @param string   $fs_order FastSpring order id reported by the popup.
	 */
	private function maybe_reconcile( WC_Order $order, string $fs_order ): WC_Order {
		if ( OrderMeta::text( $order, OrderMeta::POPUP_ORDER_ID ) !== $fs_order ) {
			$order->update_meta_data( OrderMeta::POPUP_ORDER_ID, $fs_order );
			$order->save();
		}

		$last = (int) OrderMeta::text( $order, OrderMeta::LAST_RECONCILE );
		if ( time() - $last < self::RECONCILE_INTERVAL ) {
			return $order;
		}
		$reconciler = ( $this->reconciler )();
		if ( null === $reconciler ) {
			return $order;
		}

		$order->update_meta_data( OrderMeta::LAST_RECONCILE, (string) time() );
		$order->save();
		$reconciler->reconcile( $order, $fs_order, false );

		$fresh = wc_get_order( $order->get_id() );
		return $fresh instanceof WC_Order ? $fresh : $order;
	}

	/**
	 * A text parameter, sanitised; empty when missing or not text.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Parameter name.
	 */
	private static function text_param( WP_REST_Request $request, string $name ): string {
		$value = $request->get_param( $name );
		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	/**
	 * The order named in the request, when the key matches.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function order( WP_REST_Request $request ): ?WC_Order {
		$id    = $request->get_param( 'id' );
		$order = is_numeric( $id ) ? wc_get_order( absint( $id ) ) : false;
		$key   = self::text_param( $request, 'key' );
		if ( ! $order instanceof WC_Order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return null;
		}
		return $order;
	}
}
