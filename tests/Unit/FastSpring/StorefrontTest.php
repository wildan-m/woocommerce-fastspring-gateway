<?php
/**
 * Popup storefront parsing.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\FastSpring;

use Kernfield\FastSpringGateway\FastSpring\Storefront;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorefrontTest extends TestCase {

	/**
	 * @return array<string, array{string}>
	 */
	public static function accepted(): array {
		return array(
			'host form'      => array( 'kernfield.onfastspring.com/popup-kernfield' ),
			'test host form' => array( 'kernfield.test.onfastspring.com/popup-kernfield' ),
			'pasted url'     => array( 'https://kernfield.test.onfastspring.com/popup-kernfield/' ),
			'api path'       => array( 'kernfield/popup-kernfield' ),
			'test api path'  => array( 'kernfield.test/popup-kernfield' ),
			'upper case'     => array( ' Kernfield.OnFastSpring.com/Popup-Kernfield ' ),
		);
	}

	#[DataProvider( 'accepted' )]
	public function test_merchant_input_is_normalised( string $input ): void {
		$storefront = Storefront::parse( $input );

		$this->assertNotNull( $storefront );
		$this->assertSame( 'kernfield.onfastspring.com/popup-kernfield', $storefront->canonical() );
	}

	public function test_addresses_for_the_library_and_the_api(): void {
		$storefront = Storefront::parse( 'kernfield.onfastspring.com/popup-kernfield' );
		$this->assertNotNull( $storefront );

		$this->assertSame( 'kernfield.test.onfastspring.com/popup-kernfield', $storefront->sbl_storefront( true ) );
		$this->assertSame( 'kernfield.onfastspring.com/popup-kernfield', $storefront->sbl_storefront( false ) );
		$this->assertSame( 'kernfield.test/popup-kernfield', $storefront->api_checkout_path( true ) );
		$this->assertSame( 'kernfield/popup-kernfield', $storefront->api_checkout_path( false ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function refused(): array {
		return array(
			'empty'           => array( '' ),
			'no checkout'     => array( 'kernfield.onfastspring.com' ),
			'web checkout'    => array( 'kernfield.onfastspring.com/web-checkout' ),
			'other host'      => array( 'kernfield.test/popup-kernfield/extra' ),
			'script injected' => array( 'kernfield.onfastspring.com/popup-x"><script>' ),
		);
	}

	#[DataProvider( 'refused' )]
	public function test_other_input_is_refused( string $input ): void {
		$this->assertNull( Storefront::parse( $input ) );
	}
}
