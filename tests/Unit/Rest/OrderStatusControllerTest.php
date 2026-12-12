<?php
/**
 * Order status endpoint polled after the popup closes.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Rest;

use Kernfield\FastSpringGateway\FastSpring\ApiClient;
use Kernfield\FastSpringGateway\Orders\OrderLocator;
use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Orders\PaymentRecorder;
use Kernfield\FastSpringGateway\Orders\Reconciler;
use Kernfield\FastSpringGateway\Orders\RefundRecorder;
use Kernfield\FastSpringGateway\Rest\OrderStatusController;
use Kernfield\FastSpringGateway\Tests\Support\FakeOrderLock;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;
use WP_Error;
use WP_REST_Request;

final class OrderStatusControllerTest extends TestCase {

	private const FS_ORDER = 'KFq7Tm2xNc4RbW9sLe6vYd';

	private function controller( bool $with_api = true ): OrderStatusController {
		return new OrderStatusController(
			fn (): ?Reconciler => $with_api
				? new Reconciler(
					new ApiClient( 'KFAPIUSER', 'kf-api-password', $this->logger() ),
					new OrderLocator(),
					new PaymentRecorder( true, new RefundRecorder( $this->logger() ), $this->logger() ),
					new FakeOrderLock(),
					$this->logger()
				)
				: null
		);
	}

	private function request( string $key = self::ORDER_KEY, string $fs_order = '' ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/wc-fastspring/v1/orders/1001/status' );
		$request->set_param( 'id', '1001' );
		$request->set_param( 'key', $key );
		$request->set_param( 'fs_order', $fs_order );
		return $request;
	}

	public function test_wrong_key_looks_like_a_missing_order(): void {
		$this->order();

		$result = OrderStatusController::can_read( $this->request( 'wc_order_guessed' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array( 'status' => 404 ), $result->data );
		$this->assertTrue( OrderStatusController::can_read( $this->request() ) );
	}

	public function test_reports_paid_held_and_pending_orders(): void {
		$order = $this->order();
		$this->assertSame( 'pending', $this->controller()->handle( $this->request() )->get_data()['state'] );

		$order->status = 'on-hold';
		$order->update_meta_data( OrderMeta::PAYMENT_STATE, OrderMeta::STATE_HELD );
		$this->assertSame( 'held', $this->controller()->handle( $this->request() )->get_data()['state'] );

		$order->status = 'completed';
		$response      = $this->controller()->handle( $this->request() );
		$this->assertSame( 'paid', $response->get_data()['state'] );
		$this->assertSame( $order->get_checkout_order_received_url(), $response->get_data()['redirect'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
	}

	public function test_late_webhook_is_covered_by_an_api_lookup(): void {
		$order          = $this->order();
		$data           = $this->fixture_data( 'order-completed.json', $order );
		$data['action'] = 'order.get';
		$this->respond( 200, $data );

		$response = $this->controller()->handle( $this->request( self::ORDER_KEY, self::FS_ORDER ) );

		$this->assertSame( 'paid', $response->get_data()['state'] );
		$this->assertSame( 'completed', $order->status );
		$this->assertSame( self::FS_ORDER, $order->get_meta( OrderMeta::POPUP_ORDER_ID ) );
	}

	public function test_api_lookups_are_spaced_out(): void {
		$order          = $this->order();
		$data           = $this->fixture_data( 'order-completed.json', $order );
		$data['completed'] = false;
		$this->respond( 200, $data );

		$this->controller()->handle( $this->request( self::ORDER_KEY, self::FS_ORDER ) );
		$second = $this->controller()->handle( $this->request( self::ORDER_KEY, self::FS_ORDER ) );

		$this->assertCount( 1, $this->http_log );
		$this->assertSame( 'pending', $second->get_data()['state'] );
	}

	public function test_without_api_credentials_only_the_status_is_reported(): void {
		$order = $this->order();

		$response = $this->controller( false )->handle( $this->request( self::ORDER_KEY, self::FS_ORDER ) );

		$this->assertSame( 'pending', $response->get_data()['state'] );
		$this->assertSame( array(), $this->http_log );
		$this->assertSame( self::FS_ORDER, $order->get_meta( OrderMeta::POPUP_ORDER_ID ) );
	}

	public function test_orders_paid_another_way_are_not_looked_up(): void {
		$order                 = $this->order();
		$order->payment_method = 'bacs';

		$this->controller()->handle( $this->request( self::ORDER_KEY, self::FS_ORDER ) );

		$this->assertSame( array(), $this->http_log );
		$this->assertSame( '', $order->get_meta( OrderMeta::POPUP_ORDER_ID ) );
	}
}
