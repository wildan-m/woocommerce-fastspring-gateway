<?php
/**
 * Session creation through the FastSpring API.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Checkout;

use Kernfield\FastSpringGateway\Checkout\CheckoutException;
use Kernfield\FastSpringGateway\Checkout\SessionPayloadBuilder;
use Kernfield\FastSpringGateway\Checkout\SessionService;
use Kernfield\FastSpringGateway\FastSpring\ApiClient;
use Kernfield\FastSpringGateway\FastSpring\Storefront;
use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;
use WP_Error;

final class SessionServiceTest extends TestCase {

	private function service( bool $test_mode = true ): SessionService {
		$storefront = Storefront::parse( 'kernfield.onfastspring.com/popup-kernfield' );
		$this->assertNotNull( $storefront );
		return new SessionService(
			new ApiClient( 'KFAPIUSER', 'kf-api-password', $this->logger() ),
			new SessionPayloadBuilder( 'font-licence', ! $test_mode, 'en_US', 'kernfield.test' ),
			$storefront,
			$test_mode,
			$this->logger()
		);
	}

	/**
	 * A session response in the documented shape.
	 *
	 * @param array<string, mixed> $overrides Top-level fields to change.
	 * @return array<string, mixed>
	 */
	private static function session( array $overrides = array(), int $lines = 2, float $net = 138.0 ): array {
		return array_merge(
			array(
				'id'       => 'KFsess4Tq8Wn2Lm6Zx9Bc3',
				'created'  => '2026-12-12T09:00:00.000Z',
				'expires'  => '2026-12-13T09:00:00.000Z',
				'status'   => 'OPEN',
				'country'  => 'US',
				'currency' => 'USD',
				'live'     => false,
				'cart'     => array(
					'lineItems'          => array_fill( 0, $lines, array( 'productPath' => 'font-licence' ) ),
					'withoutTaxNetTotal' => $net,
					'withTaxNetTotal'    => round( $net * 1.08, 2 ),
					'taxIncluded'        => 'TAXES_ADDED_TO_PRICE',
				),
				'warnings' => array(),
			),
			$overrides
		);
	}

	public function test_creates_a_session_and_remembers_it_on_the_order(): void {
		$order = $this->order();
		$this->respond( 201, self::session() );

		$session = $this->service()->create( $order );

		$this->assertSame( 'KFsess4Tq8Wn2Lm6Zx9Bc3', $session['id'] );
		$this->assertSame( strtotime( '2026-12-13T09:00:00.000Z' ), $session['expires'] );
		$this->assertSame( 'KFsess4Tq8Wn2Lm6Zx9Bc3', $order->get_meta( OrderMeta::SESSION_ID ) );
		$this->assertSame( SessionPayloadBuilder::MODE_LINES, $order->get_meta( OrderMeta::SESSION_MODE ) );
		$this->assertSame( '13800', $order->get_meta( OrderMeta::EXPECTED_MINOR ) );
		$this->assertSame( '', $order->get_meta( OrderMeta::QUOTE ) );

		$request = $this->http_log[0];
		$this->assertSame( 'https://api.fastspring.com/v2/checkouts/kernfield.test/popup-kernfield/sessions', $request['url'] );
		$this->assertSame( 'POST', $request['args']['method'] );
		$this->assertSame( 'Basic ' . base64_encode( 'KFAPIUSER:kf-api-password' ), $request['args']['headers']['Authorization'] );
		$this->assertStringStartsWith( 'FastSpringGatewayForWooCommerce/', $request['args']['headers']['User-Agent'] );
		$this->assertFalse( $this->sent_body()['live'] );
	}

	public function test_live_mode_uses_the_live_checkout_path(): void {
		$order = $this->order();
		$this->respond( 201, self::session( array( 'live' => true ) ) );

		$this->service( false )->create( $order );

		$this->assertSame( 'https://api.fastspring.com/v2/checkouts/kernfield/popup-kernfield/sessions', $this->http_log[0]['url'] );
		$this->assertTrue( $this->sent_body()['live'] );
	}

	public function test_refused_itemised_session_is_sent_again_as_one_line(): void {
		$order = $this->order();
		$this->respond(
			400,
			array(
				'status'  => 400,
				'message' => 'Validation failed',
				'errors'  => array(
					array(
						'errorCode' => 'INVALID',
						'field'     => 'cart.lineItems[1].productPath',
						'message'   => 'Duplicate product',
					),
				),
			)
		);
		$this->respond( 201, self::session( array(), 1 ) );

		$this->service()->create( $order );

		$this->assertCount( 2, $this->http_log );
		$this->assertCount( 1, $this->sent_body( 1 )['cart']['lineItems'] );
		$this->assertSame( SessionPayloadBuilder::MODE_COMBINED, $order->get_meta( OrderMeta::SESSION_MODE ) );
		$this->assertTrue( $this->wc_logger->has( 'warning', 'retrying as one line' ) );
	}

	public function test_session_priced_differently_is_sent_again_as_one_line(): void {
		$order = $this->order();
		$this->respond( 201, self::session( array(), 1, 98.0 ) );
		$this->respond( 201, self::session( array( 'id' => 'KFsess7Rb2Xc5Vn8Qm1Lk4' ), 1 ) );

		$session = $this->service()->create( $order );

		$this->assertSame( 'KFsess7Rb2Xc5Vn8Qm1Lk4', $session['id'] );
		$this->assertSame( SessionPayloadBuilder::MODE_COMBINED, $order->get_meta( OrderMeta::SESSION_MODE ) );
	}

	public function test_gross_priced_session_is_accepted(): void {
		$order = $this->order();
		$this->respond(
			201,
			self::session(
				array(
					'cart' => array(
						'lineItems'          => array_fill( 0, 2, array() ),
						'withoutTaxNetTotal' => 115.0,
						'withTaxNetTotal'    => 138.0,
						'taxIncluded'        => 'TAXES_INCLUDED_IN_PRICE',
					),
				)
			)
		);

		$this->service()->create( $order );

		$this->assertCount( 1, $this->http_log );
	}

	public function test_converted_currency_is_accepted_and_its_quote_kept(): void {
		$order = $this->order();
		$this->respond(
			201,
			self::session(
				array(
					'currency' => 'EUR',
					'cart'     => array(
						'lineItems'          => array_fill( 0, 2, array() ),
						'withoutTaxNetTotal' => 122.4,
						'withTaxNetTotal'    => 145.66,
					),
				)
			)
		);

		$this->service()->create( $order );

		$this->assertSame(
			array(
				'currency' => 'EUR',
				'net'      => 12240,
				'gross'    => 14566,
			),
			$order->get_meta( OrderMeta::QUOTE )
		);
	}

	public function test_test_session_is_refused_in_live_mode(): void {
		$order = $this->order();
		$this->respond(
			201,
			self::session(
				array(
					'live'     => false,
					'warnings' => array(
						array(
							'code'    => 'CHECKOUT_NOT_LIVE',
							'message' => 'Checkout is not live',
						),
					),
				)
			)
		);

		try {
			$this->service( false )->create( $order );
			$this->fail( 'A test session must not be used in live mode.' );
		} catch ( CheckoutException $e ) {
			$this->assertStringContainsString( 'could not be opened', $e->getMessage() );
		}
		$this->assertSame( '', $order->get_meta( OrderMeta::SESSION_ID ) );
		$this->assertTrue( $this->wc_logger->has( 'error', 'test session' ) );
	}

	public function test_unreachable_api_gives_the_shopper_a_plain_message(): void {
		$order              = $this->order();
		$this->http_queue[] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );

		$this->expectException( CheckoutException::class );
		$this->expectExceptionMessage( 'The secure FastSpring checkout could not be opened.' );
		$this->service()->create( $order );
	}

	public function test_server_error_is_not_retried_as_one_line(): void {
		$order = $this->order();
		$this->respond( 503, array( 'message' => 'Service unavailable' ) );

		try {
			$this->service()->create( $order );
			$this->fail( 'Expected the checkout to fail.' );
		} catch ( CheckoutException ) {
			$this->assertCount( 1, $this->http_log );
		}
	}
}
