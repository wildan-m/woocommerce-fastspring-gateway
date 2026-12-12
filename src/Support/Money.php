<?php
/**
 * Currency precision and minor-unit arithmetic.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Support;

/**
 * Every amount the plugin compares or adds up goes through integer minor units
 * (cents), so a total built from several prices never drifts by a float rounding
 * error and a comparison never fails on 0.1 + 0.2.
 */
final class Money {

	/**
	 * Currencies the Sessions API accepts in a price map (the PriceMap keys in
	 * FastSpring's Create session reference). A store currency outside this list
	 * cannot be priced per session, so the gateway is not offered.
	 */
	public const SUPPORTED_CURRENCIES = array(
		'AED',
		'ARS',
		'AUD',
		'BRL',
		'CAD',
		'CHF',
		'CLP',
		'CNY',
		'COP',
		'CZK',
		'DKK',
		'EUR',
		'GBP',
		'HKD',
		'HUF',
		'IDR',
		'INR',
		'JPY',
		'KRW',
		'MXN',
		'MYR',
		'NOK',
		'NZD',
		'PEN',
		'PHP',
		'PLN',
		'RUB',
		'SAR',
		'SEK',
		'SGD',
		'THB',
		'TRY',
		'TWD',
		'USD',
		'VND',
		'ZAR',
	);

	/**
	 * ISO 4217 currencies in the list above that have no minor unit.
	 */
	private const ZERO_DECIMAL_CURRENCIES = array( 'CLP', 'JPY', 'KRW', 'VND' );

	/**
	 * Whether FastSpring can take a session price in this currency.
	 *
	 * @param string $currency ISO 4217 code.
	 */
	public static function is_supported( string $currency ): bool {
		return in_array( strtoupper( $currency ), self::SUPPORTED_CURRENCIES, true );
	}

	/**
	 * Number of decimals FastSpring charges in for a currency.
	 *
	 * The store's own price-decimals setting is not used: a store showing yen with two
	 * decimals still gets charged whole yen.
	 *
	 * @param string $currency ISO 4217 code.
	 */
	public static function decimals( string $currency ): int {
		return in_array( strtoupper( $currency ), self::ZERO_DECIMAL_CURRENCIES, true ) ? 0 : 2;
	}

	/**
	 * Amount in minor units, rounded half away from zero.
	 *
	 * @param float|int|string $amount   Major-unit amount, such as 19.99 or "19.99".
	 * @param int              $decimals Currency decimals.
	 */
	public static function to_minor( float|int|string $amount, int $decimals ): int {
		// Rounding to the currency first lets PHP's pre-rounding absorb binary noise
		// such as 1.005 being stored as 1.00499999.
		return (int) round( round( (float) $amount, $decimals ) * ( 10 ** $decimals ) );
	}

	/**
	 * Major-unit number for a JSON payload: an int for zero-decimal currencies.
	 *
	 * @param int $minor    Amount in minor units.
	 * @param int $decimals Currency decimals.
	 */
	public static function from_minor( int $minor, int $decimals ): float|int {
		if ( 0 === $decimals ) {
			return $minor;
		}
		return round( $minor / ( 10 ** $decimals ), $decimals );
	}

	/**
	 * Plain decimal string for notes, logs and meta, such as "138.00".
	 *
	 * @param int $minor    Amount in minor units.
	 * @param int $decimals Currency decimals.
	 */
	public static function format( int $minor, int $decimals ): string {
		return number_format( $minor / ( 10 ** $decimals ), $decimals, '.', '' );
	}
}
