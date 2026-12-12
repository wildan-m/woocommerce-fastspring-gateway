<?php
/**
 * Log of received webhook events.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Webhook;

/**
 * Remembers every event id, so a redelivered event is recognised and skipped.
 *
 * FastSpring retries an event (same id) until it is acknowledged, for up to seven
 * days, and may deliver an event twice or deliver it while an earlier attempt is
 * still running. claim() decides atomically which request gets to process an event.
 */
interface EventStore {

	/** The caller now owns the event and must call finish(). */
	public const CLAIMED = 'claimed';

	/** The event was handled before; acknowledge it without doing anything. */
	public const DUPLICATE = 'duplicate';

	/** Another request is handling the event right now; let FastSpring retry later. */
	public const BUSY = 'busy';

	public const STATUS_PROCESSING = 'processing';
	public const STATUS_PROCESSED  = 'processed';
	public const STATUS_IGNORED    = 'ignored';
	public const STATUS_FAILED     = 'failed';

	/**
	 * Takes ownership of an event.
	 *
	 * @param string $event_id   FastSpring event id.
	 * @param string $event_type Such as "order.completed".
	 * @param bool   $live       Whether the event is from live mode.
	 * @return string One of CLAIMED, DUPLICATE or BUSY.
	 */
	public function claim( string $event_id, string $event_type, bool $live ): string;

	/**
	 * Records the outcome of a claimed event. A failed event can be claimed again by
	 * FastSpring's next retry.
	 *
	 * @param string $event_id    FastSpring event id.
	 * @param string $status      STATUS_PROCESSED, STATUS_IGNORED or STATUS_FAILED.
	 * @param int    $order_id    WooCommerce order id, 0 when none was matched.
	 * @param string $resource_id FastSpring order or return id.
	 * @param string $message     Short description for the order screen.
	 */
	public function finish( string $event_id, string $status, int $order_id, string $resource_id, string $message ): void;

	/**
	 * Events recorded for an order, newest first.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @param int $limit    Maximum rows.
	 * @return list<array{event_id: string, event_type: string, status: string, message: string, live: bool, received_at: string}>
	 */
	public function for_order( int $order_id, int $limit = 50 ): array;

	/**
	 * Deletes events older than a number of days.
	 *
	 * @param int $days Age in days.
	 * @return int Rows deleted.
	 */
	public function purge( int $days ): int;
}
