<?php
/**
 * "Check with FastSpring": recovering a missed webhook through the API.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Orders;

use Kernfield\FastSpringGateway\FastSpring\ApiClient;
use Kernfield\FastSpringGateway\Orders\OrderLocator;
use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Orders\PaymentRecorder;
use Kernfield\FastSpringGateway\Orders\Reconciler;
use Kernfield\FastSpringGateway\Orders\RefundRecorder;
use Kernfield\FastSpringGateway\Tests\Support\FakeOrderLock;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;
use WC_Order;

final class ReconcilerTest extends TestCase {

	private const FS_ORDER = 'KFq7Tm2xNc4RbW9sLe6vYd';

	private FakeOrderLock $locks;

	protected function setUp(): void {
		parent::setUp();
		$this->locks = new FakeOrderLock();
	}

	private function reconciler(): Reconciler {
		return new Reconciler(
			new ApiClient( 'KFAPIUSER', 'kf-api-password', $this->logger() ),
			new OrderLocator(),
			new PaymentRecorder( true, new RefundRecorder( $this->logger() ), $this->logger() ),
			$this->locks,
			$this->logger()
		);
	}

	/**
	 * The fixture order as GET /orders/{id} returns it.
	 *
	 * @return array<string, mixed>
	 */
	private function api_order( WC_Order $order, bool $with_tags = true ): array {
		$data           = $this->fixture_data( 'order-completed.json', $order );
		$data['action'] = 'order.get';
		$data['result'] = 'success';
		if ( ! $with_tags ) {
			unset( $data['tags'] );
			foreach ( $data['items'] as $index => $item ) {
				unset( $data['items'][ $index ]['attributes'] );
			}
		}
		return $data;
	}

	public function test_confirmed_payment_is_recorded(): void {
		$order = $this->order();
		$this->respond( 200, $this->api_order( $order ) );

		$result = $this->reconciler()->reconcile( $order, self::FS_ORDER, false );

		$this->assertSame( PaymentRecorder::PAID, $result['result'] );
		$this->assertSame( 'completed', $order->status );
		$this->assertSame( 'https://api.fastspring.com/orders/' . self::FS_ORDER, $this->http_log[0]['url'] );
		$this->assertSame( 'GET', $this->http_log[0]['args']['method'] );
		$this->assertTrue( $this->notes_contain( $order, 'via FastSpring API lookup' ) );
	}

	public function test_id_from_the_browser_is_not_trusted_without_order_tags(): void {
		$order = $this->order();
		$this->respond( 200, $this->api_order( $order, false ) );

		$result = $this->reconciler()->reconcile( $order, self::FS_ORDER, false );

		$this->assertSame( Reconciler::UNVERIFIED, $result['result'] );
		$this->assertSame( 'pending', $order->status );
	}

	public function test_administrator_can_vouch_for_an_order_without_tags(): void {
		$order = $this->order();
		$this->respond( 200, $this->api_order( $order, false ) );

		$result = $this->reconciler()->reconcile( $order, self::FS_ORDER, true );

		$this->assertSame( PaymentRecorder::PAID, $result['result'] );
	}

	public function test_fastspring_order_of_another_woocommerce_order_is_refused(): void {
		$order = $this->order();
		$data  = $this->api_order( $order );
		$data['tags']['wc_order_id'] = '999';
		$this->respond( 200, $data );

		$result = $this->reconciler()->reconcile( $order, self::FS_ORDER, true );

		$this->assertSame( Reconciler::NOT_THIS_ORDER, $result['result'] );
		$this->assertSame( 'pending', $order->status );
	}

	public function test_fastspring_order_already_recorded_elsewhere_is_refused(): void {
		$order = $this->order();
		$other = $this->store->add( new WC_Order( 1004, 'wc_order_kfOther4' ) );
		$other->update_meta_data( OrderMeta::FS_ORDER_ID, self::FS_ORDER );
		$this->respond( 200, $this->api_order( $order, false ) );

		$result = $this->reconciler()->reconcile( $order, self::FS_ORDER, true );

		$this->assertSame( Reconciler::IN_USE, $result['result'] );
		$this->assertStringContainsString( '#1004', $result['message'] );
	}

	public function test_unknown_fastspring_order_is_reported(): void {
		$order = $this->order();
		$this->respond(
			400,
			array(
				'orders' => array(
					array(
						'action' => 'order.get',
						'order'  => self::FS_ORDER,
						'result' => 'error',
						'error'  => array( 'order' => 'Not found' ),
					),
				),
			)
		);

		$result = $this->reconciler()->reconcile( $order, self::FS_ORDER, true );

		$this->assertSame( Reconciler::NOT_FOUND, $result['result'] );
	}

	public function test_incomplete_fastspring_order_is_not_recorded(): void {
		$order             = $this->order();
		$data              = $this->api_order( $order );
		$data['completed'] = false;
		$this->respond( 200, $data );

		$this->assertSame( Reconciler::NOT_COMPLETED, $this->reconciler()->reconcile( $order, self::FS_ORDER, true )['result'] );
	}

	public function test_known_fastspring_id_is_used_when_none_is_given(): void {
		$order = $this->order();
		$order->update_meta_data( OrderMeta::POPUP_ORDER_ID, self::FS_ORDER );
		$this->respond( 200, $this->api_order( $order ) );

		$this->assertSame( PaymentRecorder::PAID, $this->reconciler()->reconcile( $order, '', true )['result'] );
	}

	public function test_without_any_fastspring_id_nothing_is_asked(): void {
		$order = $this->order();

		$this->assertSame( Reconciler::NO_ORDER_ID, $this->reconciler()->reconcile( $order, '', true )['result'] );
		$this->assertSame( Reconciler::NOT_FOUND, $this->reconciler()->reconcile( $order, 'bad id!', true )['result'] );
		$this->assertSame( array(), $this->http_log );
	}

	public function test_api_failure_is_reported(): void {
		$order = $this->order();
		$this->respond( 401, array( 'message' => 'Unauthorized' ) );

		$result = $this->reconciler()->reconcile( $order, self::FS_ORDER, true );

		$this->assertSame( Reconciler::API_ERROR, $result['result'] );
		$this->assertStringContainsString( 'Unauthorized', $result['message'] );
	}

	public function test_order_locked_by_a_webhook_is_not_touched(): void {
		$order                             = $this->order();
		$this->locks->held_elsewhere[1001] = true;
		$this->respond( 200, $this->api_order( $order ) );

		$this->assertSame( Reconciler::BUSY, $this->reconciler()->reconcile( $order, self::FS_ORDER, true )['result'] );
		$this->assertSame( 'pending', $order->status );
	}
}
