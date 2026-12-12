<?php
/**
 * Plugin metadata stays consistent across files.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit;

use Kernfield\FastSpringGateway\Plugin;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

final class PluginHeaderTest extends PHPUnitTestCase {

	/**
	 * @return array<string, string>
	 */
	private static function header(): array {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/woocommerce-fastspring-gateway.php' );
		preg_match_all( '/^\s*\*\s*([A-Za-z ]+):\s*(.+)$/m', $source, $matches, PREG_SET_ORDER );
		$header = array();
		foreach ( $matches as $match ) {
			$header[ trim( $match[1] ) ] = trim( $match[2] );
		}
		return $header;
	}

	public function test_header_declares_the_plugin(): void {
		$header = self::header();

		$this->assertSame( 'FastSpring Gateway for WooCommerce', $header['Plugin Name'] );
		$this->assertSame( Plugin::VERSION, $header['Version'] );
		$this->assertSame( '8.1', $header['Requires PHP'] );
		$this->assertSame( 'woocommerce', $header['Requires Plugins'] );
		$this->assertSame( 'Proprietary', $header['License'] );
		$this->assertSame( 'woocommerce-fastspring-gateway', $header['Text Domain'] );
	}

	public function test_composer_metadata_matches(): void {
		$composer = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/composer.json' ), true );

		$this->assertIsArray( $composer );
		$this->assertSame( 'proprietary', $composer['license'] );
		$this->assertArrayNotHasKey( 'authors', $composer );
		$this->assertSame( '>=8.1', $composer['require']['php'] );
	}
}
