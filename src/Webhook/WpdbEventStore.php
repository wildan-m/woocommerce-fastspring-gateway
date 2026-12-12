<?php
/**
 * Webhook event log in its own database table.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Webhook;

use Kernfield\FastSpringGateway\Support\Arr;

defined( 'ABSPATH' ) || exit;

/**
 * A dedicated table with a unique key on the event id, so claiming an event is one
 * atomic INSERT IGNORE: of two simultaneous deliveries, exactly one inserts the row.
 * Options or order meta cannot give that guarantee, and storing ids on the order
 * would not cover events whose order is unknown.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table; caching would defeat the atomic claim.
 */
final class WpdbEventStore implements EventStore {

	/**
	 * Seconds after which a "processing" row is treated as abandoned (a request that
	 * died mid-way), so the next retry can take the event over.
	 */
	private const STALE_AFTER = 300;

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'fsg_webhook_events';
	}

	public function claim( string $event_id, string $event_type, bool $live ): string {
		global $wpdb;
		$table = self::table_name();
		$now   = gmdate( 'Y-m-d H:i:s' );

		$inserted = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix.
				"INSERT IGNORE INTO {$table} (event_id, event_type, live, status, received_at, updated_at) VALUES (%s, %s, %d, %s, %s, %s)",
				$event_id,
				substr( $event_type, 0, 64 ),
				$live ? 1 : 0,
				self::STATUS_PROCESSING,
				$now,
				$now
			)
		);
		if ( 1 === $inserted ) {
			return self::CLAIMED;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE event_id = %s", $event_id ) );
		if ( self::STATUS_PROCESSED === $status || self::STATUS_IGNORED === $status ) {
			return self::DUPLICATE;
		}

		// A failed attempt, or one abandoned long enough ago, is retried. The status
		// condition in the WHERE clause keeps the takeover atomic as well.
		$stale_before = gmdate( 'Y-m-d H:i:s', time() - self::STALE_AFTER );
		$taken        = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"UPDATE {$table} SET status = %s, updated_at = %s, message = '' WHERE event_id = %s AND ( status = %s OR ( status = %s AND updated_at < %s ) )",
				self::STATUS_PROCESSING,
				$now,
				$event_id,
				self::STATUS_FAILED,
				self::STATUS_PROCESSING,
				$stale_before
			)
		);

		return 1 === $taken ? self::CLAIMED : self::BUSY;
	}

	public function finish( string $event_id, string $status, int $order_id, string $resource_id, string $message ): void {
		global $wpdb;
		$wpdb->update(
			self::table_name(),
			array(
				'status'      => $status,
				'order_id'    => max( 0, $order_id ),
				'resource_id' => substr( $resource_id, 0, 64 ),
				'message'     => mb_substr( $message, 0, 255 ),
				'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'event_id' => $event_id ),
			array( '%s', '%d', '%s', '%s', '%s' ),
			array( '%s' )
		);
	}

	public function for_order( int $order_id, int $limit = 50 ): array {
		global $wpdb;
		$table = self::table_name();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT event_id, event_type, status, message, live, received_at FROM {$table} WHERE order_id = %d ORDER BY received_at DESC, id DESC LIMIT %d",
				$order_id,
				$limit
			),
			ARRAY_A
		);

		$events = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$events[] = array(
				'event_id'    => Arr::string( $row, 'event_id' ),
				'event_type'  => Arr::string( $row, 'event_type' ),
				'status'      => Arr::string( $row, 'status' ),
				'message'     => Arr::string( $row, 'message' ),
				'live'        => '1' === Arr::string( $row, 'live' ),
				'received_at' => Arr::string( $row, 'received_at' ),
			);
		}
		return $events;
	}

	public function purge( int $days ): int {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE received_at < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		return is_int( $deleted ) ? $deleted : 0;
	}
}
