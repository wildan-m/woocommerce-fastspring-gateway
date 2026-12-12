<?php
/**
 * Creates the FastSpring session an order is paid in.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Checkout;

use Kernfield\FastSpringGateway\FastSpring\ApiClient;
use Kernfield\FastSpringGateway\FastSpring\ApiException;
use Kernfield\FastSpringGateway\FastSpring\Storefront;
use Kernfield\FastSpringGateway\Logger;
use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Support\Arr;
use Kernfield\FastSpringGateway\Support\Money;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the session request and checks FastSpring's answer before the shopper sees it.
 *
 * The session is first sent line by line. If FastSpring refuses it, or prices it
 * differently from the order (it might merge lines that share the carrier
 * product), it is sent once more as a single line for the whole order, which always
 * adds up. A session in another currency is accepted: FastSpring converts prices
 * into the buyer's currency unless the checkout is limited to the store currency,
 * and the converted price it quotes is kept so the payment can be checked against it.
 */
final class SessionService {

	public function __construct(
		private ApiClient $api,
		private SessionPayloadBuilder $builder,
		private Storefront $storefront,
		private bool $test_mode,
		private Logger $logger
	) {}

	/**
	 * Creates a session for an order and remembers it on the order.
	 *
	 * @param WC_Order $order Order awaiting payment.
	 * @return array{id: string, expires: int}
	 * @throws CheckoutException When no session could be created; the message is for the shopper.
	 */
	public function create( WC_Order $order ): array {
		$payload = $this->builder->build( $order, SessionPayloadBuilder::MODE_LINES );
		$session = $this->attempt( $order, $payload );

		if ( null === $session && SessionPayloadBuilder::MODE_LINES === $payload->mode ) {
			$payload = $this->builder->build( $order, SessionPayloadBuilder::MODE_COMBINED );
			$session = $this->attempt( $order, $payload );
		}
		if ( null === $session ) {
			throw new CheckoutException( self::generic_error() );
		}

		$id      = Arr::string( $session, 'id' );
		$expires = strtotime( Arr::string( $session, 'expires' ) );
		$expires = false !== $expires ? $expires : time() + HOUR_IN_SECONDS;

		$order->update_meta_data( OrderMeta::SESSION_ID, $id );
		$order->update_meta_data( OrderMeta::SESSION_EXPIRES, (string) $expires );
		$order->update_meta_data( OrderMeta::SESSION_MODE, $payload->mode );
		$order->update_meta_data( OrderMeta::EXPECTED_MINOR, (string) $payload->expected_minor );

		$quote = self::quote( $payload, $session );
		if ( null !== $quote ) {
			$order->update_meta_data( OrderMeta::QUOTE, $quote );
			$this->logger->info(
				'FastSpring priced the session in another currency.',
				array(
					'order'    => $order->get_id(),
					'store'    => $payload->currency,
					'session'  => $quote['currency'],
					'quote'    => $quote,
					'decision' => 'The payment is checked against this quote. Limit the popup checkout to the store currency in FastSpring to charge in it.',
				)
			);
		} else {
			$order->delete_meta_data( OrderMeta::QUOTE );
		}
		$order->save();

		$this->logger->info( 'Created a FastSpring session.', array( 'order' => $order->get_id(), 'session' => $id, 'mode' => $payload->mode ) );

		return array(
			'id'      => $id,
			'expires' => $expires,
		);
	}

	/**
	 * Sends one session request.
	 *
	 * @param WC_Order       $order   Order.
	 * @param SessionPayload $payload Request.
	 * @return array<mixed>|null The session, or null when it should be sent again as one line.
	 * @throws CheckoutException When FastSpring cannot be used for this order at all.
	 */
	private function attempt( WC_Order $order, SessionPayload $payload ): ?array {
		try {
			$session = $this->api->create_session( $this->storefront->api_checkout_path( $this->test_mode ), $payload->body );
		} catch ( ApiException $e ) {
			$context = array(
				'order'  => $order->get_id(),
				'mode'   => $payload->mode,
				'status' => $e->status,
				'error'  => $e->getMessage(),
			);
			if ( $e->is_client_error() && SessionPayloadBuilder::MODE_LINES === $payload->mode && $payload->line_count() > 1 ) {
				$this->logger->warning( 'FastSpring refused the itemised session; retrying as one line.', $context );
				return null;
			}
			$this->logger->error( 'FastSpring session could not be created.', $context );
			throw new CheckoutException( self::generic_error(), 0, $e );
		}

		foreach ( Arr::list_of_arrays( $session, 'warnings' ) as $warning ) {
			$this->logger->warning( 'FastSpring session warning.', array( 'order' => $order->get_id(), 'warning' => $warning ) );
		}

		// A live shop must not hand out a test session, where test cards "pay" for real downloads.
		if ( ! $this->test_mode && false === Arr::get( $session, 'live' ) ) {
			$this->logger->error( 'FastSpring created a test session although the gateway is in live mode. Make the popup checkout live in FastSpring, or switch the gateway to test mode.', array( 'order' => $order->get_id() ) );
			throw new CheckoutException( self::generic_error() );
		}

		$problem = self::problem( $payload, $session );
		if ( '' !== $problem ) {
			$this->logger->warning( 'FastSpring session does not match the order.', array( 'order' => $order->get_id(), 'mode' => $payload->mode, 'problem' => $problem ) );
			return null;
		}
		return $session;
	}

	/**
	 * Why a session does not match the request, or an empty string when it does.
	 *
	 * @param SessionPayload $payload Request.
	 * @param array<mixed>   $session FastSpring session.
	 */
	private static function problem( SessionPayload $payload, array $session ): string {
		$returned_lines = count( Arr::list_of_arrays( $session, 'cart.lineItems' ) );
		if ( null !== Arr::get( $session, 'cart.lineItems' ) && $returned_lines < $payload->line_count() ) {
			return sprintf( 'Sent %d lines, FastSpring returned %d.', $payload->line_count(), $returned_lines );
		}

		$currency = strtoupper( Arr::string( $session, 'currency' ) );
		if ( '' !== $currency && $currency !== $payload->currency ) {
			// Converted prices cannot be compared with the order; the quote is kept instead.
			return '';
		}

		$net   = Arr::number( $session, 'cart.withoutTaxNetTotal' );
		$gross = Arr::number( $session, 'cart.withTaxNetTotal' );
		if ( null === $net && null === $gross ) {
			return '';
		}

		// Net pricing adds tax on top of the price sent; gross pricing includes it.
		$expected = $payload->expected_minor;
		if ( null !== $net && abs( Money::to_minor( $net, $payload->decimals ) - $expected ) <= 1 ) {
			return '';
		}
		if ( null !== $gross && abs( Money::to_minor( $gross, $payload->decimals ) - $expected ) <= 1 ) {
			return '';
		}
		return sprintf(
			'Expected %s %s; FastSpring priced the session at %s before tax.',
			Money::format( $expected, $payload->decimals ),
			$payload->currency,
			null !== $net ? (string) $net : 'unknown'
		);
	}

	/**
	 * The converted price, when FastSpring opened the session in another currency.
	 *
	 * @param SessionPayload $payload Request.
	 * @param array<mixed>   $session FastSpring session.
	 * @return array{currency: string, net: int, gross: int}|null
	 */
	private static function quote( SessionPayload $payload, array $session ): ?array {
		$currency = strtoupper( Arr::string( $session, 'currency' ) );
		if ( '' === $currency || $currency === $payload->currency ) {
			return null;
		}
		$net   = Arr::number( $session, 'cart.withoutTaxNetTotal' );
		$gross = Arr::number( $session, 'cart.withTaxNetTotal' );
		if ( null === $net && null === $gross ) {
			return null;
		}
		$decimals = Money::decimals( $currency );
		return array(
			'currency' => $currency,
			'net'      => null !== $net ? Money::to_minor( $net, $decimals ) : -1,
			'gross'    => null !== $gross ? Money::to_minor( $gross, $decimals ) : -1,
		);
	}

	private static function generic_error(): string {
		return __( 'The secure FastSpring checkout could not be opened. Please try again in a moment, or contact us if this keeps happening.', 'woocommerce-fastspring-gateway' );
	}
}
