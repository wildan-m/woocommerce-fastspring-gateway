<?php
/**
 * Handles the events in a FastSpring webhook delivery.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Webhook;

use Kernfield\FastSpringGateway\Logger;
use Kernfield\FastSpringGateway\Orders\OrderLocator;
use Kernfield\FastSpringGateway\Orders\OrderLock;
use Kernfield\FastSpringGateway\Orders\PaymentRecorder;
use Kernfield\FastSpringGateway\Orders\RefundRecorder;
use Kernfield\FastSpringGateway\Support\Arr;
use Throwable;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * One delivery can carry several events. Each is handled on its own: claimed in the
 * event log (a redelivered event is skipped), matched to its order, and applied under
 * the order lock. The result for each event says whether FastSpring may stop
 * delivering it.
 *
 * Events nobody can act on (an unknown order, an event type the shop did not ask
 * for) are acknowledged and logged, because retrying them for a week would change
 * nothing. Only failures that a later attempt could fix are left for redelivery.
 */
final class EventProcessor {

	public const ORDER_COMPLETED = 'order.completed';
	public const RETURN_CREATED  = 'return.created';

	public function __construct(
		private EventStore $events,
		private OrderLocator $locator,
		private PaymentRecorder $payments,
		private RefundRecorder $refunds,
		private OrderLock $locks,
		private Logger $logger
	) {}

	/**
	 * Handles a delivery's events, oldest first.
	 *
	 * @param list<array<mixed>> $events The "events" array of the delivery.
	 * @return list<EventResult>
	 */
	public function process( array $events ): array {
		// FastSpring does not promise order, and a refund handled before its payment
		// would be deferred needlessly; the creation time puts them back in sequence.
		usort(
			$events,
			static fn ( array $a, array $b ): int => ( Arr::number( $a, 'created' ) ?? 0 ) <=> ( Arr::number( $b, 'created' ) ?? 0 )
		);

		$results = array();
		foreach ( $events as $event ) {
			$results[] = $this->process_event( $event );
		}
		return $results;
	}

	/**
	 * @param array<mixed> $event One event: id, type, live, created, data.
	 */
	private function process_event( array $event ): EventResult {
		$event_id = Arr::string( $event, 'id' );
		$type     = Arr::string( $event, 'type' );

		if ( '' === $event_id ) {
			$this->logger->warning( 'Skipped a webhook event without an id.', array( 'type' => $type ) );
			return EventResult::acknowledged( '', EventStore::STATUS_IGNORED, 'Event without an id.' );
		}

		$claim = $this->events->claim( $event_id, $type, Arr::bool( $event, 'live' ) );
		if ( EventStore::DUPLICATE === $claim ) {
			$this->logger->debug( 'Skipped a webhook event that was already handled.', array( 'event' => $event_id ) );
			return EventResult::acknowledged( $event_id, EventStore::STATUS_PROCESSED, 'Already handled.' );
		}
		if ( EventStore::BUSY === $claim ) {
			return EventResult::retry( $event_id, 'Another request is handling this event.' );
		}

		$data = Arr::array( $event, 'data' );
		try {
			[ $status, $order_id, $resource_id, $message ] = match ( $type ) {
				self::ORDER_COMPLETED => $this->order_completed( $data ),
				self::RETURN_CREATED  => $this->return_created( $data ),
				default               => array( EventStore::STATUS_IGNORED, 0, '', 'Event type not handled by this shop.' ),
			};
		} catch ( Throwable $e ) {
			$this->events->finish( $event_id, EventStore::STATUS_FAILED, 0, '', $e->getMessage() );
			$this->logger->error( 'A webhook event failed and will be retried by FastSpring.', array( 'event' => $event_id, 'type' => $type, 'error' => $e->getMessage() ) );
			return EventResult::retry( $event_id, $e->getMessage() );
		}

		$this->events->finish( $event_id, $status, $order_id, $resource_id, $message );
		$this->logger->info( 'Handled a webhook event.', array( 'event' => $event_id, 'type' => $type, 'status' => $status, 'order' => $order_id, 'message' => $message ) );

		return EventStore::STATUS_FAILED === $status
			? EventResult::retry( $event_id, $message )
			: EventResult::acknowledged( $event_id, $status, $message );
	}

	/**
	 * @param array<mixed> $data order.completed data.
	 * @return array{0: string, 1: int, 2: string, 3: string} Status, order id, FastSpring id, message.
	 */
	private function order_completed( array $data ): array {
		$fs_id = PaymentRecorder::fastspring_id( $data );
		$order = $this->locator->for_payment( $data );
		if ( null === $order ) {
			$this->logger->warning( 'order.completed does not match a WooCommerce order.', array( 'fs_order' => $fs_id, 'reference' => Arr::string( $data, 'reference' ) ) );
			return array( EventStore::STATUS_IGNORED, 0, $fs_id, 'No matching WooCommerce order.' );
		}

		return $this->locked(
			$order,
			$fs_id,
			function ( WC_Order $locked ) use ( $data, $fs_id ): array {
				$result   = $this->payments->record( $locked, $data, 'webhook' );
				$messages = array(
					PaymentRecorder::PAID             => 'Payment recorded; order paid.',
					PaymentRecorder::HELD             => 'Payment does not match the order; order on hold.',
					PaymentRecorder::ALREADY_RECORDED => 'Payment was already recorded.',
					PaymentRecorder::DUPLICATE        => 'Second payment for a paid order; refund it in FastSpring.',
					PaymentRecorder::TEST_IGNORED     => 'Test order ignored in live mode.',
				);
				$status   = PaymentRecorder::TEST_IGNORED === $result ? EventStore::STATUS_IGNORED : EventStore::STATUS_PROCESSED;
				return array( $status, $locked->get_id(), $fs_id, $messages[ $result ] ?? $result );
			}
		);
	}

	/**
	 * @param array<mixed> $data return.created data.
	 * @return array{0: string, 1: int, 2: string, 3: string} Status, order id, FastSpring id, message.
	 */
	private function return_created( array $data ): array {
		$return_id = Arr::string( $data, 'return' );
		$order     = $this->locator->for_return( $data );
		if ( null === $order ) {
			$this->logger->warning( 'return.created does not match a WooCommerce order.', array( 'return' => $return_id, 'reference' => Arr::string( $data, 'reference' ) ) );
			return array( EventStore::STATUS_IGNORED, 0, $return_id, 'No matching WooCommerce order.' );
		}

		return $this->locked(
			$order,
			$return_id,
			function ( WC_Order $locked ) use ( $data, $return_id ): array {
				$result   = $this->refunds->record( $locked, $data );
				$messages = array(
					RefundRecorder::REFUNDED          => 'Refund recorded.',
					RefundRecorder::DEFERRED          => 'Return arrived before the payment; kept until the payment is recorded.',
					RefundRecorder::ALREADY_RECORDED  => 'Refund was already recorded.',
					RefundRecorder::NOTHING_TO_REFUND => 'Nothing left to refund in WooCommerce.',
					RefundRecorder::DUPLICATE_ORDER   => 'Refund of a second payment; order unchanged.',
					RefundRecorder::NOT_THIS_ORDER    => 'Return refers to a FastSpring order that did not pay this order.',
					RefundRecorder::NEEDS_REVIEW      => 'Return needs a manual refund; see the order notes.',
				);
				$status   = RefundRecorder::NOT_THIS_ORDER === $result ? EventStore::STATUS_IGNORED : EventStore::STATUS_PROCESSED;
				return array( $status, $locked->get_id(), $return_id, $messages[ $result ] ?? $result );
			}
		);
	}

	/**
	 * Runs a change under the order lock, on a copy of the order read after the lock
	 * was taken so it reflects whatever the previous holder saved.
	 *
	 * @param WC_Order                                              $order       Matched order.
	 * @param string                                                $resource_id FastSpring id, for the result.
	 * @param callable(WC_Order): array{0: string, 1: int, 2: string, 3: string} $change      The change.
	 * @return array{0: string, 1: int, 2: string, 3: string}
	 */
	private function locked( WC_Order $order, string $resource_id, callable $change ): array {
		if ( ! $this->locks->acquire( $order->get_id() ) ) {
			return array( EventStore::STATUS_FAILED, $order->get_id(), $resource_id, 'The order is being updated by another request.' );
		}
		try {
			$fresh = wc_get_order( $order->get_id() );
			return $change( $fresh instanceof WC_Order ? $fresh : $order );
		} finally {
			$this->locks->release( $order->get_id() );
		}
	}
}
