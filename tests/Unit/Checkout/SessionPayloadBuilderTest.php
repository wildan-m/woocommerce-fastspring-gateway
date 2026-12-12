<?php
/**
 * Session request built from an order.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Checkout;

use Kernfield\FastSpringGateway\Checkout\CheckoutException;
use Kernfield\FastSpringGateway\Checkout\SessionPayload;
use Kernfield\FastSpringGateway\Checkout\SessionPayloadBuilder;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;

final class SessionPayloadBuilderTest extends TestCase {

	private function builder( string $locale = 'en_US', bool $live = false ): SessionPayloadBuilder {
		return new SessionPayloadBuilder( 'font-licence', $live, $locale, 'kernfield.test' );
	}

	private function empty_order( string $total, string $currency = 'USD' ): WC_Order {
		$order           = new WC_Order( 1002, 'wc_order_kfB8nW3qZ' );
		$order->total    = $total;
		$order->currency = $currency;
		return $this->store->add( $order );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function lines( SessionPayload $payload ): array {
		$cart = $payload->body['cart'];
		self::assertIsArray( $cart );
		self::assertIsArray( $cart['lineItems'] );
		return array_values( $cart['lineItems'] );
	}

	public function test_each_order_line_becomes_a_priced_carrier_line(): void {
		$order = $this->empty_order( '187.00' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans &#8211; Desktop licence', 2, '98.00' ) );
		$order->add_item( new WC_Order_Item_Product( 22, 'Tessary Serif &#8211; Web licence', 1, '89.00' ) );

		$payload = $this->builder()->build( $order );
		$lines   = self::lines( $payload );

		$this->assertSame( SessionPayloadBuilder::MODE_LINES, $payload->mode );
		$this->assertSame( 18700, $payload->expected_minor );
		$this->assertCount( 2, $lines );
		$this->assertSame(
			array(
				'productPath'  => 'font-licence',
				'quantity'     => 2,
				'customPrice'  => array( 'unitPrice' => array( 'USD' => 49.0 ) ),
				'descriptions' => array( 'display' => array( 'en' => 'Orlen Sans – Desktop licence' ) ),
				'attributes'   => array(
					'wc_order_id'  => '1002',
					'wc_order_key' => 'wc_order_kfB8nW3qZ',
					'wc_item_id'   => '21',
				),
			),
			$lines[0]
		);
		$this->assertSame( 1, $lines[1]['quantity'] );
		$this->assertSame( array( 'USD' => 89.0 ), $lines[1]['customPrice']['unitPrice'] );
	}

	public function test_prices_are_line_totals_after_coupons(): void {
		// A 10% coupon: WooCommerce stores the discounted line total, 2 x 49.00 -> 88.20.
		$order = $this->empty_order( '168.30' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans – Desktop licence', 2, '88.20' ) );
		$order->add_item( new WC_Order_Item_Product( 22, 'Tessary Serif – Web licence', 1, '80.10' ) );

		$lines = self::lines( $this->builder()->build( $order ) );

		$this->assertSame( array( 'USD' => 44.1 ), $lines[0]['customPrice']['unitPrice'] );
		$this->assertSame( 2, $lines[0]['quantity'] );
		$this->assertSame( array( 'USD' => 80.1 ), $lines[1]['customPrice']['unitPrice'] );
	}

	public function test_line_that_does_not_split_into_equal_unit_prices_is_sent_as_one_unit(): void {
		// 3 seats for 100.00 after a fixed coupon: 33.33 x 3 would charge 99.99.
		$order = $this->empty_order( '100.00' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans – Desktop licence', 3, '100.00' ) );

		$payload = $this->builder()->build( $order );
		$line    = self::lines( $payload )[0];

		$this->assertSame( 1, $line['quantity'] );
		$this->assertSame( array( 'USD' => 100.0 ), $line['customPrice']['unitPrice'] );
		$this->assertSame( 'Orlen Sans – Desktop licence × 3', $line['descriptions']['display']['en'] );
		$this->assertSame( 10000, $payload->expected_minor );
	}

	public function test_amounts_round_to_the_currency_without_float_drift(): void {
		$order = $this->empty_order( '0.30' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Specimen PDF', 1, '0.1' ) );
		$order->add_item( new WC_Order_Item_Product( 22, 'Specimen print file', 1, '0.2' ) );

		$payload = $this->builder()->build( $order );

		$this->assertSame( SessionPayloadBuilder::MODE_LINES, $payload->mode );
		$this->assertSame( 30, $payload->expected_minor );
	}

	public function test_zero_decimal_currency_is_sent_in_whole_units(): void {
		$order = $this->empty_order( '13800', 'JPY' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans – Desktop licence', 2, '9200' ) );
		$order->add_item( new WC_Order_Item_Product( 22, 'Tessary Serif – Web licence', 1, '4600' ) );

		$payload = $this->builder()->build( $order );
		$lines   = self::lines( $payload );

		$this->assertSame( 'JPY', $payload->currency );
		$this->assertSame( 0, $payload->decimals );
		$this->assertSame( array( 'JPY' => 4600 ), $lines[0]['customPrice']['unitPrice'] );
		$this->assertSame( array( 'JPY' => 4600 ), $lines[1]['customPrice']['unitPrice'] );
	}

	public function test_store_currency_is_used_for_every_price(): void {
		$order = $this->empty_order( '138.00', 'EUR' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans – Desktop licence', 1, '138.00' ) );

		$line = self::lines( $this->builder()->build( $order ) )[0];

		$this->assertSame( array( 'EUR' => 138.0 ), $line['customPrice']['unitPrice'] );
	}

	public function test_currency_fastspring_cannot_price_is_refused(): void {
		$order = $this->empty_order( '138.00', 'XAF' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans – Desktop licence', 1, '138.00' ) );

		$this->expectException( CheckoutException::class );
		$this->builder()->build( $order );
	}

	public function test_positive_fee_becomes_a_line(): void {
		$order = $this->empty_order( '143.00' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans – Desktop licence', 1, '138.00' ) );
		$order->add_item( new WC_Order_Item_Fee( 31, 'Extended licence review', '5.00' ) );

		$lines = self::lines( $this->builder()->build( $order ) );

		$this->assertCount( 2, $lines );
		$this->assertSame( 'Extended licence review', $lines[1]['descriptions']['display']['en'] );
		$this->assertSame( array( 'USD' => 5.0 ), $lines[1]['customPrice']['unitPrice'] );
	}

	public function test_order_that_cannot_be_itemised_is_sent_as_one_line(): void {
		// A negative fee (a manual discount) cannot be a FastSpring price.
		$order = $this->empty_order( '128.00' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans – Desktop licence', 1, '49.00' ) );
		$order->add_item( new WC_Order_Item_Product( 22, 'Tessary Serif – Web licence', 1, '89.00' ) );
		$order->add_item( new WC_Order_Item_Fee( 31, 'Loyalty discount', '-10.00' ) );

		$payload = $this->builder()->build( $order );
		$lines   = self::lines( $payload );

		$this->assertSame( SessionPayloadBuilder::MODE_COMBINED, $payload->mode );
		$this->assertCount( 1, $lines );
		$this->assertSame( array( 'USD' => 128.0 ), $lines[0]['customPrice']['unitPrice'] );
		$this->assertSame( 'Order 1002', $lines[0]['descriptions']['display']['en'] );
		$this->assertSame( '1 × Orlen Sans – Desktop licence, 1 × Tessary Serif – Web licence', $lines[0]['descriptions']['summary']['en'] );
		$this->assertArrayNotHasKey( 'wc_item_id', $lines[0]['attributes'] );
	}

	public function test_lines_that_do_not_add_up_to_the_order_total_fall_back_to_one_line(): void {
		// Something outside the items (here a shipping charge) is part of the total.
		$order = $this->empty_order( '143.00' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans – Desktop licence', 1, '138.00' ) );

		$payload = $this->builder()->build( $order );

		$this->assertSame( SessionPayloadBuilder::MODE_COMBINED, $payload->mode );
		$this->assertSame( array( 'USD' => 143.0 ), self::lines( $payload )[0]['customPrice']['unitPrice'] );
	}

	public function test_woocommerce_tax_is_left_out_of_the_prices(): void {
		$order            = $this->empty_order( '149.04' );
		$order->total_tax = '11.04';
		$order->add_item( new WC_Order_Item_Product( 21, 'Orlen Sans – Desktop licence', 1, '138.00' ) );

		$payload = $this->builder()->build( $order );

		$this->assertSame( SessionPayloadBuilder::MODE_LINES, $payload->mode );
		$this->assertSame( 13800, $payload->expected_minor );
	}

	public function test_order_reference_customer_and_location_are_sent(): void {
		$order = $this->order();

		$body = $this->builder( 'en_US', true )->build( $order )->body;

		$this->assertTrue( $body['live'] );
		$this->assertSame( 'en', $body['locale'] );
		$this->assertSame( 'US', $body['country'] );
		$this->assertSame( '192.0.2.10', $body['buyerIp'] );
		$this->assertSame(
			array(
				'wc_order_id'  => (string) self::ORDER_ID,
				'wc_order_key' => self::ORDER_KEY,
				'wc_site'      => 'kernfield.test',
			),
			$body['orderTags']
		);
		$this->assertSame(
			array(
				'email'     => 'customer1@kernfield.test',
				'firstName' => 'Test',
				'lastName'  => 'Customer 1',
			),
			$body['customer']['billToContact']
		);
		$this->assertSame( 'CA', $body['customer']['billToAddress']['region'] );
		$this->assertSame( '94016', $body['customer']['billToAddress']['postalCode'] );
	}

	public function test_private_buyer_ip_is_not_sent(): void {
		$order              = $this->order();
		$order->customer_ip = '10.0.0.7';

		$this->assertArrayNotHasKey( 'buyerIp', $this->builder()->build( $order )->body );
	}

	public function test_region_is_sent_only_where_fastspring_expects_a_code(): void {
		$order                       = $this->order();
		$order->billing['country']   = 'DE';
		$order->billing['state']     = 'BE';
		$order->billing['postcode']  = '10115';

		$body = $this->builder()->build( $order )->body;

		$this->assertSame( 'DE', $body['country'] );
		$this->assertArrayNotHasKey( 'region', $body['customer']['billToAddress'] );
	}

	public function test_shop_language_is_added_to_the_display_names(): void {
		$body  = $this->builder( 'de_DE' )->build( $this->order() )->body;
		$names = $body['cart']['lineItems'][0]['descriptions']['display'];

		$this->assertSame( 'de', $body['locale'] );
		$this->assertSame( array( 'en', 'de' ), array_keys( $names ) );
	}

	public function test_language_codes_follow_fastspring_spelling(): void {
		$this->assertSame( 'iw', $this->builder( 'he_IL' )->build( $this->order() )->body['locale'] );
		$this->assertSame( 'no', $this->builder( 'nb_NO' )->build( $this->order() )->body['locale'] );
		$this->assertSame( 'en', $this->builder( 'eo' )->build( $this->order() )->body['locale'] );
	}

	public function test_long_names_are_cut_to_the_fastspring_limit(): void {
		$order = $this->empty_order( '10.00' );
		$order->add_item( new WC_Order_Item_Product( 21, str_repeat( 'Ö', 600 ), 1, '10.00' ) );

		$name = self::lines( $this->builder()->build( $order ) )[0]['descriptions']['display']['en'];

		$this->assertSame( 512, mb_strlen( $name ) );
	}

	public function test_invalid_email_is_refused_before_calling_fastspring(): void {
		$order                    = $this->order();
		$order->billing['email']  = 'not-an-email';

		$this->expectException( CheckoutException::class );
		$this->builder()->build( $order );
	}

	public function test_free_order_is_refused(): void {
		$order = $this->empty_order( '0.00' );
		$order->add_item( new WC_Order_Item_Product( 21, 'Specimen PDF', 1, '0.00' ) );

		$this->expectException( CheckoutException::class );
		$this->builder()->build( $order );
	}
}
