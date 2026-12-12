<?php
/**
 * Placeholder filling for webhook replays.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Cli;

use Kernfield\FastSpringGateway\Cli\ReplayCommand;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;
use Kernfield\FastSpringGateway\Webhook\SignatureVerifier;

final class ReplayCommandTest extends TestCase {

	public function test_fixture_placeholders_are_filled_from_the_order(): void {
		$order = $this->order();
		$body  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/return-created.json' );

		$filled = ReplayCommand::fill( $body, $order );
		$data   = json_decode( $filled, true );

		$this->assertIsArray( $data );
		$this->assertStringNotContainsString( '{{', $filled );
		$this->assertSame( (string) self::ORDER_ID, $data['events'][0]['data']['original']['tags']['wc_order_id'] );
		$this->assertSame( self::ORDER_KEY, $data['events'][0]['data']['original']['tags']['wc_order_key'] );
		$this->assertSame( (string) self::ITEM_2, $data['events'][0]['data']['items'][0]['attributes']['wc_item_id'] );
	}

	public function test_filled_fixtures_are_valid_signed_deliveries(): void {
		$order = $this->order();
		foreach ( array( 'order-completed.json', 'return-created.json' ) as $name ) {
			$body = ReplayCommand::fill( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/' . $name ), $order );

			$this->assertTrue( SignatureVerifier::verify( $body, SignatureVerifier::sign( $body, 'kf-webhook-secret' ), 'kf-webhook-secret' ), $name );
			$this->assertIsArray( json_decode( $body, true )['events'] ?? null, $name );
		}
	}
}
