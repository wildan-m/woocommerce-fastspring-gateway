<?php
/**
 * Order lock that can be held by an imaginary other request.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Support;

use Kernfield\FastSpringGateway\Orders\OrderLock;

final class FakeOrderLock implements OrderLock {

	/** @var array<int, true> Orders locked by someone else. */
	public array $held_elsewhere = array();

	/** @var array<int, true> */
	private array $held = array();

	public int $releases = 0;

	public function acquire( int $order_id ): bool {
		if ( isset( $this->held_elsewhere[ $order_id ] ) || isset( $this->held[ $order_id ] ) ) {
			return false;
		}
		$this->held[ $order_id ] = true;
		return true;
	}

	public function release( int $order_id ): void {
		unset( $this->held[ $order_id ] );
		++$this->releases;
	}
}
