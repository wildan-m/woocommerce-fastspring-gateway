<?php
/**
 * The popup storefront a session is created for and opened in.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\FastSpring;

/**
 * One popup checkout, addressed two ways.
 *
 * The Store Builder Library wants the host form in data-storefront
 * ("kernfield.onfastspring.com/popup-kernfield"), while the Sessions API wants the
 * checkout path ("kernfield/popup-kernfield"). Both carry ".test" after the store id
 * for the test version of the checkout. Merchants copy whichever form the FastSpring
 * app shows them, so both are accepted and stored in the host form.
 */
final class Storefront {

	private const PATTERN = '~^(?P<store>[a-z0-9][a-z0-9-]*)(?:\.test)?(?:\.onfastspring\.com)?/(?P<checkout>popup-[a-z0-9][a-z0-9_-]*)$~';

	private function __construct(
		public readonly string $store_id,
		public readonly string $checkout_id
	) {}

	/**
	 * Parses a storefront as typed or pasted by a merchant.
	 *
	 * @param string $value Such as "https://kernfield.test.onfastspring.com/popup-kernfield/".
	 */
	public static function parse( string $value ): ?self {
		$value = strtolower( trim( $value ) );
		$value = (string) preg_replace( '~^https?://~', '', $value );
		$value = rtrim( $value, '/' );

		if ( 1 !== preg_match( self::PATTERN, $value, $match ) ) {
			return null;
		}
		return new self( $match['store'], $match['checkout'] );
	}

	/**
	 * Value for the Store Builder Library's data-storefront attribute.
	 *
	 * @param bool $test Whether to open the test version of the checkout.
	 */
	public function sbl_storefront( bool $test ): string {
		return $this->store_id . ( $test ? '.test' : '' ) . '.onfastspring.com/' . $this->checkout_id;
	}

	/**
	 * Checkout path for POST /v2/checkouts/{checkoutPath}/sessions.
	 *
	 * @param bool $test Whether the session is for the test version of the checkout.
	 */
	public function api_checkout_path( bool $test ): string {
		return $this->store_id . ( $test ? '.test' : '' ) . '/' . $this->checkout_id;
	}

	/**
	 * Normalised form saved in the settings.
	 */
	public function canonical(): string {
		return $this->sbl_storefront( false );
	}
}
