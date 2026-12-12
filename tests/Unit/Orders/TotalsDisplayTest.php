<?php
/**
 * FastSpring tax and total in the order totals.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Orders;

use Brain\Monkey\Functions;
use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Orders\TotalsDisplay;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;

final class TotalsDisplayTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wc_price' )->alias( static fn ( float $amount, array $args = array() ): string => $args['currency'] . ' ' . number_format( $amount, 2 ) );
	}

	public function test_rows_are_added_once_fastspring_reported_the_payment(): void {
		$order = $this->order();
		$rows  = array(
			'order_total' => array(
				'label' => 'Total:',
				'value' => '$138.00',
			),
		);
		$this->assertSame( $rows, TotalsDisplay::add_rows( $rows, $order ) );

		$order->update_meta_data( OrderMeta::FS_CURRENCY, 'EUR' );
		$order->update_meta_data( OrderMeta::FS_TOTAL, '145.66' );
		$order->update_meta_data( OrderMeta::FS_TAX, '23.26' );
		$rows = TotalsDisplay::add_rows( $rows, $order );

		$this->assertSame( array( 'order_total', 'fsg_tax', 'fsg_total' ), array_keys( $rows ) );
		$this->assertSame( 'EUR 23.26', $rows['fsg_tax']['value'] );
		$this->assertSame( 'EUR 145.66', $rows['fsg_total']['value'] );
	}
}
