<?php
/**
 * A built session request and what it should cost.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Checkout;

/**
 * The request body together with the pre-tax amount it adds up to, so the session
 * FastSpring returns can be checked against what was asked for.
 */
final class SessionPayload {

	/**
	 * @param array<string, mixed> $body           CreateSessionRequest body.
	 * @param string               $mode           SessionPayloadBuilder::MODE_LINES or MODE_COMBINED.
	 * @param string               $currency       ISO 4217 code of every price in the body.
	 * @param int                  $decimals       Currency decimals.
	 * @param int                  $expected_minor Sum of all line prices, in minor units.
	 */
	public function __construct(
		public readonly array $body,
		public readonly string $mode,
		public readonly string $currency,
		public readonly int $decimals,
		public readonly int $expected_minor
	) {}

	/**
	 * Number of cart lines in the request.
	 */
	public function line_count(): int {
		$cart = $this->body['cart'] ?? array();
		return is_array( $cart ) && isset( $cart['lineItems'] ) && is_array( $cart['lineItems'] ) ? count( $cart['lineItems'] ) : 0;
	}
}
