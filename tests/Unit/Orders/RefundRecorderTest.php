<?php
/**
 * FastSpring returns recorded as WooCommerce refunds.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Orders;

use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Orders\RefundRecorder;
use Kernfield\FastSpringGateway\Tests\Support\FakeDownloadAccess;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;
use RuntimeException;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Refund;

final class RefundRecorderTest extends TestCase {

	private const RETURN_ID = 'KFret9Lb4Wc7Nq2Ty5Zx8a';

	private function recorder(): RefundRecorder {
		return new RefundRecorder( $this->logger() );
	}

	/**
	 * The fixture order, paid by FastSpring: 138.00 before tax, 149.04 charged.
	 */
	private function paid_order(): WC_Order {
		$order         = $this->order();
		$order->status = 'completed';
		$order->update_meta_data( OrderMeta::FS_ORDER_ID, 'KFq7Tm2xNc4RbW9sLe6vYd' );
		$order->update_meta_data( OrderMeta::FS_REFERENCE, 'KER261212-4410-62193' );
		$order->update_meta_data( OrderMeta::FS_CURRENCY, 'USD' );
		$order->update_meta_data( OrderMeta::FS_TOTAL, '149.04' );
		$order->update_meta_data( OrderMeta::FS_TAX, '11.04' );
		return $order;
	}

	/**
	 * The return.created fixture with changes.
	 *
	 * @param array<string, mixed> $data Data fields to replace.
	 * @return array<string, mixed>
	 */
	private function fs_return( WC_Order $order, array $data = array() ): array {
		return array_merge( $this->fixture_data( 'return-created.json', $order ), $data );
	}

	public function test_partial_return_refunds_the_same_share_of_the_order(): void {
		$order = $this->paid_order();

		$result = $this->recorder()->record( $order, $this->fs_return( $order ) );

		$this->assertSame( RefundRecorder::REFUNDED, $result );
		$this->assertCount( 1, $order->refunds );
		$refund = $order->refunds[0];
		// 96.12 of 149.04 charged, applied to the 138.00 order total.
		$this->assertSame( '89.00', $refund->get_amount() );
		$this->assertSame( self::RETURN_ID, $refund->get_meta( OrderMeta::REFUND_RETURN_ID ) );
		$this->assertSame( 'FastSpring return KER261212-4410-71027R: Wrong licence type', $refund->get_reason() );
		$this->assertSame( array( self::ITEM_2 ), $order->revoked_downloads );
		$this->assertSame( 'completed', $order->status );
		$this->assertFalse( $this->store->refund_calls[0]['refund_payment'] );
		$this->assertTrue( $this->notes_contain( $order, 'FastSpring refunded 96.12 USD including 7.12 tax; WooCommerce refund of 89.00 USD created.' ) );
	}

	public function test_same_return_is_recorded_once(): void {
		$order  = $this->paid_order();
		$return = $this->fs_return( $order );
		$this->recorder()->record( $order, $return );

		$again = $this->recorder()->record( $order, $return );

		$this->assertSame( RefundRecorder::ALREADY_RECORDED, $again );
		$this->assertCount( 1, $order->refunds );
		$this->assertCount( 1, $this->store->refund_calls );
	}

	public function test_refund_saved_before_a_crash_is_not_created_again(): void {
		// The refund exists, but the request died before the order meta was saved.
		$order    = $this->paid_order();
		$existing = new WC_Order_Refund( 8001, '89.00', 'FastSpring return' );
		$existing->update_meta_data( OrderMeta::REFUND_RETURN_ID, self::RETURN_ID );
		$order->refunds[] = $existing;

		$result = $this->recorder()->record( $order, $this->fs_return( $order ) );

		$this->assertSame( RefundRecorder::ALREADY_RECORDED, $result );
		$this->assertSame( array(), $this->store->refund_calls );
	}

	public function test_full_return_refunds_everything_left(): void {
		$order = $this->paid_order();

		$this->recorder()->record(
			$order,
			$this->fs_return(
				$order,
				array(
					'totalReturn' => 149.04,
					'tax'         => 11.04,
					'subtotal'    => 138.0,
					'items'       => array(),
				)
			)
		);

		$this->assertSame( '138.00', $order->refunds[0]->get_amount() );
		$this->assertSame( 'refunded', $order->status );
	}

	public function test_partial_returns_that_add_up_to_everything_leave_nothing_behind(): void {
		$order = $this->paid_order();
		$first = array(
			'return'      => 'KFretA1',
			'totalReturn' => 49.68,
			'tax'         => 3.68,
			'items'       => array(),
		);
		$second = array(
			'return'      => 'KFretB2',
			'totalReturn' => 49.68,
			'tax'         => 3.68,
			'items'       => array(),
		);
		$third = array(
			'return'      => 'KFretC3',
			'totalReturn' => 49.68,
			'tax'         => 3.68,
			'items'       => array(),
		);

		$this->recorder()->record( $order, $this->fs_return( $order, $first ) );
		$this->recorder()->record( $order, $this->fs_return( $order, $second ) );
		$this->recorder()->record( $order, $this->fs_return( $order, $third ) );

		$amounts = array_map( static fn ( WC_Order_Refund $refund ): string => $refund->get_amount(), $order->refunds );
		$this->assertSame( array( '46.00', '46.00', '46.00' ), $amounts );
		$this->assertSame( '0.00', $order->get_remaining_refund_amount() );
		$this->assertSame( 'refunded', $order->status );
	}

	public function test_rounding_is_worked_out_on_running_totals(): void {
		// Thirds of an odd amount: 33.33, 33.34, 33.33 sum to exactly 100.00.
		$order        = $this->paid_order();
		$order->total = '100.00';
		$order->update_meta_data( OrderMeta::FS_TOTAL, '108.00' );

		foreach ( array( 'KFretA1', 'KFretB2' ) as $return_id ) {
			$this->recorder()->record(
				$order,
				$this->fs_return(
					$order,
					array(
						'return'      => $return_id,
						'totalReturn' => 36.0,
						'items'       => array(),
					)
				)
			);
		}

		$amounts = array_map( static fn ( WC_Order_Refund $refund ): string => $refund->get_amount(), $order->refunds );
		$this->assertSame( array( '33.33', '33.34' ), $amounts );
	}

	public function test_refunded_licence_variation_loses_its_downloads(): void {
		// WooCommerce revokes by parent product id, which misses variation permissions.
		$order = $this->paid_order();
		$order->items['line_item'] = array();
		$order->add_item( new WC_Order_Item_Product( self::ITEM_1, 'Orlen Sans - Desktop licence', 1, '49.00', 211 ) );
		$order->add_item( new WC_Order_Item_Product( self::ITEM_2, 'Tessary Serif - Web licence', 1, '89.00', 222 ) );
		$downloads = new FakeDownloadAccess();

		( new RefundRecorder( $this->logger(), $downloads ) )->record( $order, $this->fs_return( $order ) );

		$this->assertSame( array( array( 'order' => self::ORDER_ID, 'product' => 222 ) ), $downloads->revoked );
	}

	public function test_partly_refunded_variation_keeps_its_downloads(): void {
		$order = $this->paid_order();
		$order->items['line_item'] = array();
		$order->add_item( new WC_Order_Item_Product( self::ITEM_2, 'Tessary Serif - Web licence', 1, '138.00', 222 ) );
		$downloads = new FakeDownloadAccess();
		$data      = $this->fs_return( $order );

		$data['items'][0]['refundType'] = 'Partial Refund';
		( new RefundRecorder( $this->logger(), $downloads ) )->record( $order, $data );

		$this->assertSame( array(), $downloads->revoked );
	}

	public function test_partly_refunded_item_keeps_its_downloads(): void {
		$order = $this->paid_order();
		$data  = $this->fs_return( $order, array( 'totalReturn' => 48.06 ) );

		$data['items'][0]['refundType'] = 'Partial Refund';
		$this->recorder()->record( $order, $data );

		$this->assertSame( '44.50', $order->refunds[0]->get_amount() );
		$this->assertSame( array(), $order->revoked_downloads );
	}

	public function test_return_with_nothing_left_to_refund_is_noted(): void {
		$order = $this->paid_order();
		$order->refunds[] = new WC_Order_Refund( 8001, '138.00', 'Refunded by hand' );

		$result = $this->recorder()->record( $order, $this->fs_return( $order ) );

		$this->assertSame( RefundRecorder::NOTHING_TO_REFUND, $result );
		$this->assertCount( 1, $order->refunds );
		$this->assertArrayHasKey( self::RETURN_ID, $order->get_meta( OrderMeta::REFUNDS ) );
	}

	public function test_refund_of_a_second_payment_leaves_the_order_alone(): void {
		$order = $this->paid_order();
		$order->update_meta_data( OrderMeta::DUPLICATE_ORDERS, array( 'KFsecond8Hq3Wz5Nc2Lt7' => 'KER261212-4410-62207' ) );
		$data             = $this->fs_return( $order );
		$data['original'] = array_merge(
			$data['original'],
			array(
				'id'    => 'KFsecond8Hq3Wz5Nc2Lt7',
				'order' => 'KFsecond8Hq3Wz5Nc2Lt7',
			)
		);

		$result = $this->recorder()->record( $order, $data );

		$this->assertSame( RefundRecorder::DUPLICATE_ORDER, $result );
		$this->assertSame( array(), $order->refunds );
		$this->assertSame( 'completed', $order->status );
		$this->assertTrue( $this->notes_contain( $order, 'refunded the second payment KER261212-4410-62207' ) );
	}

	public function test_return_of_an_unrelated_fastspring_order_is_ignored(): void {
		$order            = $this->paid_order();
		$data             = $this->fs_return( $order );
		$data['original'] = array_merge(
			$data['original'],
			array(
				'id'    => 'KFunrelated',
				'order' => 'KFunrelated',
			)
		);

		$this->assertSame( RefundRecorder::NOT_THIS_ORDER, $this->recorder()->record( $order, $data ) );
		$this->assertSame( array(), $order->refunds );
	}

	public function test_return_in_another_currency_is_left_for_a_person(): void {
		$order = $this->paid_order();

		$result = $this->recorder()->record( $order, $this->fs_return( $order, array( 'currency' => 'EUR' ) ) );

		$this->assertSame( RefundRecorder::NEEDS_REVIEW, $result );
		$this->assertSame( array(), $order->refunds );
		$this->assertTrue( $this->notes_contain( $order, 'Record the refund by hand' ) );
	}

	public function test_return_on_a_converted_payment_refunds_the_same_share(): void {
		$order = $this->paid_order();
		$order->update_meta_data( OrderMeta::FS_CURRENCY, 'EUR' );
		$order->update_meta_data( OrderMeta::FS_TOTAL, '145.66' );

		$this->recorder()->record(
			$order,
			$this->fs_return(
				$order,
				array(
					'currency'    => 'EUR',
					'totalReturn' => 72.83,
					'items'       => array(),
				)
			)
		);

		$this->assertSame( '69.00', $order->refunds[0]->get_amount() );
	}

	public function test_chargeback_is_recorded_as_a_refund(): void {
		$order = $this->paid_order();

		$this->recorder()->record(
			$order,
			$this->fs_return(
				$order,
				array(
					'type'        => 'CHARGEBACK',
					'reason'      => 'Card dispute',
					'totalReturn' => 149.04,
				)
			)
		);

		$this->assertSame( 'FastSpring chargeback KER261212-4410-71027R: Card dispute', $order->refunds[0]->get_reason() );
		$this->assertSame( 'refunded', $order->status );
	}

	public function test_refused_refund_raises_so_the_event_is_retried(): void {
		$order                       = $this->paid_order();
		$this->store->refuse_refunds = 'Database went away';

		$this->expectException( RuntimeException::class );
		$this->recorder()->record( $order, $this->fs_return( $order ) );
	}

	public function test_return_for_an_unpaid_order_waits_for_the_payment(): void {
		$order = $this->order();

		$first  = $this->recorder()->record( $order, $this->fs_return( $order ) );
		$second = $this->recorder()->record( $order, $this->fs_return( $order ) );

		$this->assertSame( RefundRecorder::DEFERRED, $first );
		$this->assertSame( RefundRecorder::DEFERRED, $second );
		$this->assertCount( 1, $order->get_meta( OrderMeta::DEFERRED_RETURNS ) );
		$deferred = $order->get_meta( OrderMeta::DEFERRED_RETURNS )[ self::RETURN_ID ];
		$this->assertArrayNotHasKey( 'customer', $deferred );
		$this->assertSame( 96.12, $deferred['totalReturn'] );
	}
}
