<?php
/**
 * What happened to one webhook event.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Webhook;

/**
 * Acknowledged events are reported back to FastSpring as processed; the others are
 * left for FastSpring to deliver again.
 */
final class EventResult {

	private function __construct(
		public readonly string $event_id,
		public readonly bool $acknowledged,
		public readonly string $status,
		public readonly string $message
	) {}

	/**
	 * The event needs no further delivery: handled now, handled before, or not for us.
	 *
	 * @param string $event_id Event id.
	 * @param string $status   Stored status.
	 * @param string $message  Short description.
	 */
	public static function acknowledged( string $event_id, string $status, string $message ): self {
		return new self( $event_id, true, $status, $message );
	}

	/**
	 * The event could not be handled now and should be delivered again.
	 *
	 * @param string $event_id Event id.
	 * @param string $message  Short description.
	 */
	public static function retry( string $event_id, string $message ): self {
		return new self( $event_id, false, EventStore::STATUS_FAILED, $message );
	}
}
