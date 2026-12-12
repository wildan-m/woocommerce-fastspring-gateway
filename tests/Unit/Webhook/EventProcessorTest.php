<?php
/**
 * Webhook events applied to orders.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Webhook;

use Kernfield\FastSpringGateway\Orders\OrderLocator;
use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Orders\PaymentRecorder;
use Kernfield\FastSpringGateway\Orders\RefundRecorder;
use Kernfield\FastSpringGateway\Tests\Support\FakeOrderLock;
use Kernfield\FastSpringGateway\Tests\Support\InMemoryEventStore;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;
use Kernfield\FastSpringGateway\Webhook\EventProcessor;
use Kernfield\FastSpringGateway\Webhook\EventResult;
use Kernfield\FastSpringGateway\Webhook\EventStore;
use WC_Order;

final class EventProcessorTest extends TestCase {

	private const COMPLETED_EVENT = 'Kf3vR8tYq2LmN6wXc1BzDa';
	private const RETURN_EVENT    = 'Kf8pW2sNe5QaT7yLc3HmVb';
	private const FS_ORDER        = 'KFq7Tm2xNc4RbW9sLe6vYd';

	private InMemoryEventStore $events;

	private FakeOrderLock $locks;

	protected function setUp(): void {
		parent::setUp();
		$this->events = new InMemoryEventStore();
		$this->locks  = new FakeOrderLock();
	}

	private function processor( bool $test_mode = true ): EventProcessor {
		$refunds = new RefundRecorder( $this->logger() );
		return new EventProcessor(
			$this->events,
			new OrderLocator(),
			new PaymentRecorder( $test_mode, $refunds, $this->logger() ),
			$refunds,
			$this->locks,
			$this->logger()
		);
	}

	/**
	 * Handles one event and returns its result.
	 *
	 * @param array<string, mixed> $event Event.
	 */
	private function handle( array $event, bool $test_mode = true ): EventResult {
		$results = $this->processor( $test_mode )->process( array( $event ) );
		$this->assertCount( 1, $results );
		return $results[0];
	}

	/**
	 * The order.completed fixture with changes to its data.
	 *
	 * @param WC_Order             $order Order.
	 * @param array<string, mixed> $data  Data fields to replace.
	 * @return array<string, mixed>
	 */
	private function completed( WC_Order $order, array $data = array(), string $event_id = self::COMPLETED_EVENT ): array {
		$event         = $this->fixture_events( 'order-completed.json', $order )[0];
		$event['id']   = $event_id;
		$event['data'] = array_merge( $event['data'], $data );
		return $event;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function returned( WC_Order $order ): array {
		return $this->fixture_events( 'return-created.json', $order )[0];
	}

	public function test_completed_order_is_paid_and_gets_its_downloads(): void {
		$order = $this->order();

		$result = $this->handle( $this->completed( $order ) );

		$this->assertTrue( $result->acknowledged );
		$this->assertSame( EventStore::STATUS_PROCESSED, $result->status );
		$this->assertSame( array( self::FS_ORDER ), $order->payments );
		$this->assertSame( 'completed', $order->status );
		$this->assertTrue( $order->downloads_granted );
		$this->assertSame( self::FS_ORDER, $order->get_meta( OrderMeta::FS_ORDER_ID ) );
		$this->assertSame( 'KER261212-4410-62193', $order->get_meta( OrderMeta::FS_REFERENCE ) );
		$this->assertSame( '11.04', $order->get_meta( OrderMeta::FS_TAX ) );
		$this->assertSame( '149.04', $order->get_meta( OrderMeta::FS_TOTAL ) );
		$this->assertSame( 'USD', $order->get_meta( OrderMeta::FS_CURRENCY ) );
		$this->assertSame( OrderMeta::STATE_PAID, $order->get_meta( OrderMeta::PAYMENT_STATE ) );
		$this->assertTrue( $this->notes_contain( $order, '149.04 USD including 11.04 tax' ) );
		$this->assertSame( self::ORDER_ID, $this->events->rows[ self::COMPLETED_EVENT ]['order_id'] );
		$this->assertSame( 1, $this->locks->releases );
	}

	public function test_redelivered_event_changes_nothing(): void {
		$order = $this->order();
		$event = $this->completed( $order );
		$this->handle( $event );
		$notes = $order->notes;

		$result = $this->handle( $event );

		$this->assertTrue( $result->acknowledged );
		$this->assertSame( array( self::FS_ORDER ), $order->payments );
		$this->assertSame( $notes, $order->notes );
	}

	public function test_resent_event_with_a_new_id_does_not_pay_twice(): void {
		$order = $this->order();
		$this->handle( $this->completed( $order ) );

		$result = $this->handle( $this->completed( $order, array(), 'KfNewIdFromManualResend1' ) );

		$this->assertTrue( $result->acknowledged );
		$this->assertSame( 'Payment was already recorded.', $result->message );
		$this->assertSame( array( self::FS_ORDER ), $order->payments );
	}

	public function test_amount_mismatch_puts_the_order_on_hold(): void {
		$order = $this->order();

		$result = $this->handle(
			$this->completed(
				$order,
				array(
					'total'    => 107.28,
					'tax'      => 7.95,
					'subtotal' => 99.33,
				)
			)
		);

		$this->assertTrue( $result->acknowledged );
		$this->assertSame( 'on-hold', $order->status );
		$this->assertSame( array(), $order->payments );
		$this->assertFalse( $order->downloads_granted );
		$this->assertSame( self::FS_ORDER, $order->get_transaction_id() );
		$this->assertSame( OrderMeta::STATE_HELD, $order->get_meta( OrderMeta::PAYMENT_STATE ) );
		$this->assertTrue( $this->notes_contain( $order, 'expected 138.00 USD before tax, FastSpring charged 107.28 USD including 7.95 tax' ) );
		$this->assertTrue( $this->wc_logger->has( 'warning', 'does not match the order' ) );
	}

	public function test_charge_in_an_unquoted_currency_puts_the_order_on_hold(): void {
		$order = $this->order();

		$this->handle( $this->completed( $order, array( 'currency' => 'EUR' ) ) );

		$this->assertSame( 'on-hold', $order->status );
		$this->assertTrue( $this->notes_contain( $order, 'FastSpring charged in EUR, but the order is in USD' ) );
	}

	public function test_charge_matching_the_quoted_conversion_is_accepted(): void {
		$order = $this->order();
		$order->update_meta_data(
			OrderMeta::QUOTE,
			array(
				'currency' => 'EUR',
				'net'      => 12240,
				'gross'    => 14566,
			)
		);

		$this->handle(
			$this->completed(
				$order,
				array(
					'currency' => 'EUR',
					'total'    => 145.66,
					'tax'      => 23.26,
				)
			)
		);

		$this->assertSame( 'completed', $order->status );
		$this->assertSame( 'EUR', $order->get_meta( OrderMeta::FS_CURRENCY ) );
	}

	public function test_tax_inclusive_charge_matching_the_order_total_is_accepted(): void {
		$order = $this->order();

		$this->handle(
			$this->completed(
				$order,
				array(
					'total'    => 138.0,
					'tax'      => 23.0,
					'subtotal' => 138.0,
				)
			)
		);

		$this->assertSame( 'completed', $order->status );
	}

	public function test_coupon_discounted_order_is_checked_against_the_discounted_total(): void {
		$order        = $this->order();
		$order->total = '124.20';

		$this->handle(
			$this->completed(
				$order,
				array(
					'total'    => 134.14,
					'tax'      => 9.94,
					'subtotal' => 124.2,
				)
			)
		);

		$this->assertSame( 'completed', $order->status );
	}

	public function test_event_without_a_matching_order_is_acknowledged_and_logged(): void {
		$order = $this->order();
		$event = $this->completed( $order );
		unset( $event['data']['tags'] );
		$event['data']['items'] = array();

		$result = $this->handle( $event );

		$this->assertTrue( $result->acknowledged );
		$this->assertSame( EventStore::STATUS_IGNORED, $result->status );
		$this->assertSame( array(), $order->payments );
		$this->assertSame( 'pending', $order->status );
		$this->assertTrue( $this->wc_logger->has( 'warning', 'does not match a WooCommerce order' ) );
	}

	public function test_order_is_found_through_item_attributes_when_tags_are_missing(): void {
		$order = $this->order();
		$event = $this->completed( $order );
		unset( $event['data']['tags'] );

		$this->handle( $event );

		$this->assertSame( 'completed', $order->status );
	}

	public function test_wrong_order_key_is_treated_as_an_unknown_order(): void {
		$order = $this->order();
		$event = $this->completed( $order );
		$event['data']['tags']['wc_order_key'] = 'wc_order_guessed';
		$event['data']['items']                = array();

		$result = $this->handle( $event );

		$this->assertSame( EventStore::STATUS_IGNORED, $result->status );
		$this->assertSame( 'pending', $order->status );
	}

	public function test_test_order_is_ignored_in_live_mode(): void {
		$order = $this->order();

		$result = $this->handle( $this->completed( $order ), false );

		$this->assertTrue( $result->acknowledged );
		$this->assertSame( EventStore::STATUS_IGNORED, $result->status );
		$this->assertSame( 'pending', $order->status );
		$this->assertTrue( $this->notes_contain( $order, 'was ignored because the gateway is in live mode' ) );
	}

	public function test_second_payment_for_a_paid_order_is_flagged_for_refund(): void {
		$order = $this->order();
		$this->handle( $this->completed( $order ) );

		$this->handle(
			$this->completed(
				$order,
				array(
					'id'        => 'KFsecond8Hq3Wz5Nc2Lt7',
					'order'     => 'KFsecond8Hq3Wz5Nc2Lt7',
					'reference' => 'KER261212-4410-62207',
				),
				'KfSecondPaymentEvent0001'
			)
		);

		$this->assertSame( array( self::FS_ORDER ), $order->payments );
		$this->assertSame( array( 'KFsecond8Hq3Wz5Nc2Lt7' => 'KER261212-4410-62207' ), $order->get_meta( OrderMeta::DUPLICATE_ORDERS ) );
		$this->assertTrue( $this->notes_contain( $order, 'is a second payment for this order' ) );
	}

	public function test_return_that_arrives_before_its_payment_is_applied_after_it(): void {
		$order = $this->order();

		$early = $this->handle( $this->returned( $order ) );

		$this->assertTrue( $early->acknowledged );
		$this->assertSame( 'Return arrived before the payment; kept until the payment is recorded.', $early->message );
		$this->assertSame( array(), $order->refunds );
		$this->assertArrayHasKey( 'KFret9Lb4Wc7Nq2Ty5Zx8a', $order->get_meta( OrderMeta::DEFERRED_RETURNS ) );

		$this->handle( $this->completed( $order ) );

		$this->assertCount( 1, $order->refunds );
		$this->assertSame( '89.00', $order->refunds[0]->get_amount() );
		$this->assertSame( array( self::ITEM_2 ), $order->revoked_downloads );
		$this->assertSame( '', $order->get_meta( OrderMeta::DEFERRED_RETURNS ) );
	}

	public function test_events_in_one_delivery_are_handled_oldest_first(): void {
		$order = $this->order();

		// The return is listed first but was created after the payment.
		$results = $this->processor()->process( array( $this->returned( $order ), $this->completed( $order ) ) );

		$this->assertSame( array( self::COMPLETED_EVENT, self::RETURN_EVENT ), array_map( static fn ( EventResult $r ): string => $r->event_id, $results ) );
		$this->assertSame( 'Refund recorded.', $results[1]->message );
		$this->assertCount( 1, $order->refunds );
	}

	public function test_order_locked_by_another_request_is_left_for_redelivery(): void {
		$order                                         = $this->order();
		$this->locks->held_elsewhere[ self::ORDER_ID ] = true;

		$busy = $this->handle( $this->completed( $order ) );

		$this->assertFalse( $busy->acknowledged );
		$this->assertSame( 'pending', $order->status );
		$this->assertSame( EventStore::STATUS_FAILED, $this->events->status( self::COMPLETED_EVENT ) );

		unset( $this->locks->held_elsewhere[ self::ORDER_ID ] );
		$retry = $this->handle( $this->completed( $order ) );

		$this->assertTrue( $retry->acknowledged );
		$this->assertSame( 'completed', $order->status );
	}

	public function test_failure_is_left_for_redelivery_and_succeeds_later(): void {
		$order = $this->order();
		$this->handle( $this->completed( $order ) );
		$this->store->refuse_refunds = 'Database went away';

		$failed = $this->handle( $this->returned( $order ) );

		$this->assertFalse( $failed->acknowledged );
		$this->assertStringContainsString( 'Database went away', $failed->message );
		$this->assertTrue( $this->wc_logger->has( 'error', 'will be retried by FastSpring' ) );

		$this->store->refuse_refunds = null;
		$retry                       = $this->handle( $this->returned( $order ) );

		$this->assertTrue( $retry->acknowledged );
		$this->assertCount( 1, $order->refunds );
	}

	public function test_event_being_handled_by_another_request_is_not_acknowledged(): void {
		$order = $this->order();
		$this->events->claim( self::COMPLETED_EVENT, 'order.completed', false );

		$result = $this->handle( $this->completed( $order ) );

		$this->assertFalse( $result->acknowledged );
		$this->assertSame( 'pending', $order->status );
	}

	public function test_event_types_the_shop_does_not_handle_are_acknowledged(): void {
		$result = $this->handle(
			array(
				'id'      => 'KfSubscriptionEvent00001',
				'type'    => 'subscription.activated',
				'live'    => false,
				'created' => 1797066432150,
				'data'    => array( 'id' => 'KFsub1' ),
			)
		);

		$this->assertTrue( $result->acknowledged );
		$this->assertSame( EventStore::STATUS_IGNORED, $result->status );
	}

	public function test_payment_reported_for_an_order_placed_with_another_method_switches_the_method(): void {
		$order                 = $this->order();
		$order->payment_method = 'bacs';

		$this->handle( $this->completed( $order ) );

		$this->assertSame( 'fastspring', $order->get_payment_method() );
		$this->assertSame( 'completed', $order->status );
		$this->assertTrue( $this->notes_contain( $order, 'Payment method changed' ) );
	}

	public function test_order_already_marked_paid_keeps_its_status(): void {
		$order         = $this->order();
		$order->status = 'processing';

		$this->handle( $this->completed( $order ) );

		$this->assertSame( 'processing', $order->status );
		$this->assertSame( array(), $order->payments );
		$this->assertSame( self::FS_ORDER, $order->get_meta( OrderMeta::FS_ORDER_ID ) );
		$this->assertTrue( $this->notes_contain( $order, 'already marked as paid' ) );
	}
}
