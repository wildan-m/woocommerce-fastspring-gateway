<?php
/**
 * Turns a WooCommerce order into a FastSpring session request.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Checkout;

use Kernfield\FastSpringGateway\Support\Money;
use WC_Order;
use WC_Order_Item;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the body of POST /v2/checkouts/{checkoutPath}/sessions.
 *
 * Prices live in WooCommerce, not in the FastSpring catalog. Every cart line goes to
 * FastSpring on one catalog "carrier" product, with the line's price overridden
 * (customPrice.unitPrice, which needs an authenticated request) and its name
 * overridden (descriptions.display). Prices are the WooCommerce line totals after
 * coupons and without WooCommerce tax: FastSpring, as merchant of record, works out
 * the tax itself.
 *
 * The amounts must add up to exactly what WooCommerce charges. When they cannot be
 * expressed line by line (a negative fee, a plugin that changes the order total, a
 * shipping line), the whole order goes as one line instead.
 */
final class SessionPayloadBuilder {

	public const MODE_LINES    = 'lines';
	public const MODE_COMBINED = 'combined';

	/**
	 * Keys FastSpring accepts in a localized text map (ISO 639-1, "iw" for Hebrew).
	 */
	private const LANGUAGES = array( 'ar', 'cs', 'da', 'de', 'en', 'es', 'fi', 'fr', 'hr', 'it', 'iw', 'ja', 'ko', 'nl', 'no', 'pl', 'pt', 'ru', 'sk', 'sv', 'tr', 'zh' );

	/**
	 * WordPress locales whose language FastSpring spells differently.
	 */
	private const LANGUAGE_ALIASES = array(
		'he' => 'iw',
		'nb' => 'no',
		'nn' => 'no',
	);

	private const TEXT_LIMIT = 512;

	/**
	 * @param string $carrier_product FastSpring product path every line is sold on.
	 * @param bool   $live            False to create the session in test mode.
	 * @param string $locale          WordPress locale, such as "en_GB".
	 * @param string $site            Host name tagged on the order, so the FastSpring app shows which shop sold it.
	 */
	public function __construct(
		private string $carrier_product,
		private bool $live,
		private string $locale,
		private string $site
	) {}

	/**
	 * Session request for an order.
	 *
	 * @param WC_Order $order Order awaiting payment.
	 * @param string   $mode  MODE_LINES for one session line per order line where possible, MODE_COMBINED for one line.
	 * @throws CheckoutException When the order cannot be paid through FastSpring.
	 */
	public function build( WC_Order $order, string $mode = self::MODE_LINES ): SessionPayload {
		$currency = strtoupper( $order->get_currency() );
		if ( ! Money::is_supported( $currency ) ) {
			throw new CheckoutException(
				/* translators: %s: ISO currency code, such as USD. */
				sprintf( __( 'Payments in %s cannot be taken through FastSpring.', 'woocommerce-fastspring-gateway' ), $currency )
			);
		}

		$decimals = Money::decimals( $currency );
		$expected = Money::to_minor( (float) $order->get_total() - (float) $order->get_total_tax(), $decimals );
		if ( $expected <= 0 ) {
			throw new CheckoutException( __( 'This order has nothing to pay.', 'woocommerce-fastspring-gateway' ) );
		}
		if ( ! is_email( $order->get_billing_email() ) ) {
			// FastSpring needs a purchaser on every session: an account id or a contact email.
			throw new CheckoutException( __( 'Please enter a valid email address.', 'woocommerce-fastspring-gateway' ) );
		}

		$lines = null;
		if ( self::MODE_LINES === $mode ) {
			$lines = $this->order_lines( $order, $decimals );
			if ( null !== $lines && self::sum( $lines ) !== $expected ) {
				$lines = null;
			}
		}
		if ( null === $lines ) {
			$mode  = self::MODE_COMBINED;
			$lines = array( $this->combined_line( $order, $expected ) );
		}

		$items = array();
		foreach ( $lines as $line ) {
			$items[] = $this->line_item( $order, $line, $currency, $decimals );
		}

		$body = array(
			'live'      => $this->live,
			'locale'    => $this->language(),
			'customer'  => $this->customer( $order ),
			'orderTags' => $this->order_tags( $order ),
			'cart'      => array( 'lineItems' => $items ),
		);

		$country = strtoupper( $order->get_billing_country() );
		if ( 1 === preg_match( '/^[A-Z]{2}$/', $country ) ) {
			$body['country'] = $country;
		}

		// On an authenticated request the buyer's IP overrides FastSpring's own guess,
		// which would otherwise be based on this server's address.
		$ip = $order->get_customer_ip_address();
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			$body['buyerIp'] = $ip;
		}

		return new SessionPayload( $body, $mode, $currency, $decimals, $expected );
	}

	/**
	 * One line per product line and positive fee, or null when the order cannot be
	 * represented that way.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $decimals Currency decimals.
	 * @return list<array{name: string, quantity: int, unit_minor: int, item_id: int, summary: string}>|null
	 */
	private function order_lines( WC_Order $order, int $decimals ): ?array {
		$lines = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$quantity = (int) $item->get_quantity();
			$total    = Money::to_minor( self::item_total( $item ), $decimals );
			if ( $quantity <= 0 || $total < 0 ) {
				return null;
			}
			$lines[] = self::line( $item->get_name(), $quantity, $total, $item->get_id() );
		}

		foreach ( $order->get_items( 'fee' ) as $fee ) {
			$total = Money::to_minor( self::item_total( $fee ), $decimals );
			if ( $total < 0 ) {
				// A discount entered as a negative fee cannot be a FastSpring price.
				return null;
			}
			if ( $total > 0 ) {
				$lines[] = self::line( $fee->get_name(), 1, $total, $fee->get_id() );
			}
		}

		return array() === $lines ? null : $lines;
	}

	/**
	 * A cart line priced per unit, or as one unit when the line total does not split
	 * into equal unit prices in this currency (10.00 for 3 would be 3.33 each).
	 *
	 * @param string $name        Line name.
	 * @param int    $quantity    Quantity, at least 1.
	 * @param int    $total_minor Line total in minor units.
	 * @param int    $item_id     WooCommerce order item id.
	 * @return array{name: string, quantity: int, unit_minor: int, item_id: int, summary: string}
	 */
	private static function line( string $name, int $quantity, int $total_minor, int $item_id ): array {
		if ( $quantity > 1 && 0 !== $total_minor % $quantity ) {
			return array(
				/* translators: 1: product name, 2: quantity. */
				'name'       => sprintf( _x( '%1$s × %2$d', 'cart line charged as one unit', 'woocommerce-fastspring-gateway' ), $name, $quantity ),
				'quantity'   => 1,
				'unit_minor' => $total_minor,
				'item_id'    => $item_id,
				'summary'    => '',
			);
		}

		return array(
			'name'       => $name,
			'quantity'   => $quantity,
			'unit_minor' => intdiv( $total_minor, $quantity ),
			'item_id'    => $item_id,
			'summary'    => '',
		);
	}

	/**
	 * The whole order as one line, its name listing what was bought.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $expected Order total without tax, in minor units.
	 * @return array{name: string, quantity: int, unit_minor: int, item_id: int, summary: string}
	 */
	private function combined_line( WC_Order $order, int $expected ): array {
		$contents = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$contents[] = sprintf( '%d × %s', (int) $item->get_quantity(), self::plain( $item->get_name() ) );
		}

		return array(
			/* translators: %s: order number. */
			'name'       => sprintf( __( 'Order %s', 'woocommerce-fastspring-gateway' ), $order->get_order_number() ),
			'quantity'   => 1,
			'unit_minor' => $expected,
			'item_id'    => 0,
			'summary'    => implode( ', ', $contents ),
		);
	}

	/**
	 * A session cart line.
	 *
	 * @param WC_Order                                                                         $order    Order.
	 * @param array{name: string, quantity: int, unit_minor: int, item_id: int, summary: string} $line     Line.
	 * @param string                                                                           $currency ISO currency code.
	 * @param int                                                                              $decimals Currency decimals.
	 * @return array<string, mixed>
	 */
	private function line_item( WC_Order $order, array $line, string $currency, int $decimals ): array {
		$descriptions = array( 'display' => $this->localized( $line['name'] ) );
		if ( '' !== $line['summary'] ) {
			$descriptions['summary'] = $this->localized( $line['summary'] );
		}

		// The order id and key ride on every line as well as on the order tags, so a
		// return can still be matched when FastSpring only echoes item attributes.
		$attributes = array(
			'wc_order_id'  => (string) $order->get_id(),
			'wc_order_key' => $order->get_order_key(),
		);
		if ( $line['item_id'] > 0 ) {
			$attributes['wc_item_id'] = (string) $line['item_id'];
		}

		return array(
			'productPath'  => $this->carrier_product,
			'quantity'     => $line['quantity'],
			'customPrice'  => array(
				'unitPrice' => array( $currency => Money::from_minor( $line['unit_minor'], $decimals ) ),
			),
			'descriptions' => $descriptions,
			'attributes'   => $attributes,
		);
	}

	/**
	 * Billing contact and address. FastSpring calculates tax from the country (and,
	 * in the US and Canada, the region and postal code).
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, array<string, string>>
	 */
	private function customer( WC_Order $order ): array {
		$contact = array_filter(
			array(
				'email'       => self::limit( $order->get_billing_email(), 255 ),
				'firstName'   => self::limit( $order->get_billing_first_name(), 50 ),
				'lastName'    => self::limit( $order->get_billing_last_name(), 50 ),
				'company'     => self::limit( $order->get_billing_company(), 255 ),
				'phoneNumber' => self::limit( $order->get_billing_phone(), 64 ),
			),
			static fn ( string $value ): bool => '' !== $value
		);

		$country = strtoupper( $order->get_billing_country() );
		$address = array_filter(
			array(
				'addressLine1' => self::limit( $order->get_billing_address_1(), 256 ),
				'addressLine2' => self::limit( $order->get_billing_address_2(), 256 ),
				'city'         => self::limit( $order->get_billing_city(), 256 ),
				// FastSpring wants two-letter codes for the US and Canada and full region
				// names elsewhere; WooCommerce stores codes, so only those two are sent.
				'region'       => in_array( $country, array( 'US', 'CA' ), true ) ? self::limit( $order->get_billing_state(), 256 ) : '',
				'postalCode'   => self::limit( $order->get_billing_postcode(), 50 ),
			),
			static fn ( string $value ): bool => '' !== $value
		);

		$customer = array( 'billToContact' => $contact );
		if ( array() !== $address ) {
			$customer['billToAddress'] = $address;
		}
		return $customer;
	}

	/**
	 * Order tags come back on the order.completed webhook and on returns, and are the
	 * main way back to the WooCommerce order. The key stops a webhook for another
	 * shop's order 123 (a staging copy on the same FastSpring store) from paying this
	 * shop's order 123.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, string>
	 */
	private function order_tags( WC_Order $order ): array {
		return array(
			'wc_order_id'  => (string) $order->get_id(),
			'wc_order_key' => $order->get_order_key(),
			'wc_site'      => self::limit( $this->site, 255 ),
		);
	}

	/**
	 * Text in English plus the shop's language, which FastSpring shows depending on
	 * the buyer's language.
	 *
	 * @param string $text Plain text.
	 * @return array<string, string>
	 */
	private function localized( string $text ): array {
		$text = self::limit( self::plain( $text ), self::TEXT_LIMIT );
		$map  = array( 'en' => $text );

		$language = $this->language();
		if ( 'en' !== $language ) {
			$map[ $language ] = $text;
		}
		return $map;
	}

	/**
	 * FastSpring language code for the shop's locale; English when it has none.
	 */
	private function language(): string {
		$language = strtolower( substr( $this->locale, 0, 2 ) );
		$language = self::LANGUAGE_ALIASES[ $language ] ?? $language;
		return in_array( $language, self::LANGUAGES, true ) ? $language : 'en';
	}

	/**
	 * @param WC_Order_Item $item Order item.
	 */
	private static function item_total( WC_Order_Item $item ): float {
		return is_callable( array( $item, 'get_total' ) ) ? (float) $item->get_total() : 0.0;
	}

	/**
	 * @param list<array{unit_minor: int, quantity: int}> $lines Lines.
	 */
	private static function sum( array $lines ): int {
		$sum = 0;
		foreach ( $lines as $line ) {
			$sum += $line['unit_minor'] * $line['quantity'];
		}
		return $sum;
	}

	/**
	 * Item names can hold markup and entities (WooCommerce stores "&#8211;" for a dash).
	 *
	 * @param string $text Text from WooCommerce.
	 */
	private static function plain( string $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Trims text to FastSpring's field length.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Maximum characters.
	 */
	private static function limit( string $text, int $limit ): string {
		$text = trim( $text );
		return mb_strlen( $text ) > $limit ? mb_substr( $text, 0, $limit ) : $text;
	}
}
