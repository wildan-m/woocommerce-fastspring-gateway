<?php
/**
 * Order lock stored as a row in the options table.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * add_option() checks and then writes, which two requests can both pass, so the lock
 * row is written with INSERT IGNORE against the unique option_name key instead. The
 * row holds an expiry time, so a request that dies while holding the lock blocks the
 * order for at most a minute.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- The lock must bypass the options cache.
 */
final class WpdbOrderLock implements OrderLock {

	private const TTL = 60;

	public function acquire( int $order_id ): bool {
		global $wpdb;
		$name    = self::name( $order_id );
		$expires = time() + self::TTL;

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name,
				(string) $expires
			)
		);
		if ( 1 === $inserted ) {
			return true;
		}

		// Take over an expired lock, guarded by the old value so only one request wins.
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null === $current || (int) $current >= time() ) {
			return false;
		}
		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				(string) $expires,
				$name,
				$current
			)
		);
		return 1 === $taken;
	}

	public function release( int $order_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::name( $order_id ) ) );
	}

	private static function name( int $order_id ): string {
		return 'fsg_order_lock_' . $order_id;
	}
}
