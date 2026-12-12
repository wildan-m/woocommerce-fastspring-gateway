<?php
/**
 * Webhook event log held in memory.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Support;

use Kernfield\FastSpringGateway\Webhook\EventStore;

/**
 * Same claiming rules as the database store: a new id is claimed, a finished id is
 * a duplicate, a failed id can be claimed again, a running id is busy.
 */
final class InMemoryEventStore implements EventStore {

	/** @var array<string, array{event_type: string, status: string, order_id: int, resource_id: string, message: string, live: bool}> */
	public array $rows = array();

	public function claim( string $event_id, string $event_type, bool $live ): string {
		$row = $this->rows[ $event_id ] ?? null;
		if ( null === $row || self::STATUS_FAILED === $row['status'] ) {
			$this->rows[ $event_id ] = array(
				'event_type'  => $event_type,
				'status'      => self::STATUS_PROCESSING,
				'order_id'    => 0,
				'resource_id' => '',
				'message'     => '',
				'live'        => $live,
			);
			return self::CLAIMED;
		}
		return self::STATUS_PROCESSING === $row['status'] ? self::BUSY : self::DUPLICATE;
	}

	public function finish( string $event_id, string $status, int $order_id, string $resource_id, string $message ): void {
		$this->rows[ $event_id ]['status']      = $status;
		$this->rows[ $event_id ]['order_id']    = $order_id;
		$this->rows[ $event_id ]['resource_id'] = $resource_id;
		$this->rows[ $event_id ]['message']     = $message;
	}

	public function for_order( int $order_id, int $limit = 50 ): array {
		$events = array();
		foreach ( $this->rows as $event_id => $row ) {
			if ( $row['order_id'] === $order_id ) {
				$events[] = array(
					'event_id'    => $event_id,
					'event_type'  => $row['event_type'],
					'status'      => $row['status'],
					'message'     => $row['message'],
					'live'        => $row['live'],
					'received_at' => '2026-12-12 10:00:00',
				);
			}
		}
		return array_slice( array_reverse( $events ), 0, $limit );
	}

	public function purge( int $days ): int {
		return 0;
	}

	public function status( string $event_id ): string {
		return $this->rows[ $event_id ]['status'] ?? '';
	}
}
