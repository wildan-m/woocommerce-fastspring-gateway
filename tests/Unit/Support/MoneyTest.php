<?php
/**
 * Minor-unit arithmetic.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Support;

use Kernfield\FastSpringGateway\Support\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase {

	public function test_amounts_convert_to_minor_units_without_float_noise(): void {
		$this->assertSame( 14904, Money::to_minor( 149.04, 2 ) );
		$this->assertSame( 14904, Money::to_minor( '149.04', 2 ) );
		$this->assertSame( 101, Money::to_minor( 1.005, 2 ) );
		$this->assertSame( 30, Money::to_minor( 0.1 + 0.2, 2 ) );
		$this->assertSame( -1000, Money::to_minor( -10, 2 ) );
		$this->assertSame( 13800, Money::to_minor( '13800', 0 ) );
	}

	public function test_minor_units_convert_back_for_payloads_and_notes(): void {
		$this->assertSame( 44.1, Money::from_minor( 4410, 2 ) );
		$this->assertSame( 4600, Money::from_minor( 4600, 0 ) );
		$this->assertSame( '89.00', Money::format( 8900, 2 ) );
		$this->assertSame( '13800', Money::format( 13800, 0 ) );
	}

	public function test_currency_precision_and_support(): void {
		$this->assertSame( 0, Money::decimals( 'JPY' ) );
		$this->assertSame( 0, Money::decimals( 'krw' ) );
		$this->assertSame( 2, Money::decimals( 'USD' ) );
		$this->assertTrue( Money::is_supported( 'eur' ) );
		$this->assertFalse( Money::is_supported( 'XAF' ) );
	}
}
