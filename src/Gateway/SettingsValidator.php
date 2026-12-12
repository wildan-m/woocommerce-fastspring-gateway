<?php
/**
 * Checks gateway settings when they are saved.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Gateway;

use Kernfield\FastSpringGateway\FastSpring\Storefront;
use Kernfield\FastSpringGateway\Settings;
use Kernfield\FastSpringGateway\Support\Money;

/**
 * Normalises what can be normalised (a pasted storefront URL) and refuses to switch
 * the gateway on while something it needs is missing, so a half-configured gateway
 * never appears at checkout and fails in front of a shopper.
 */
final class SettingsValidator {

	/**
	 * @param array<string, mixed> $settings       Settings as saved.
	 * @param string               $store_currency WooCommerce currency.
	 * @param bool                 $taxes_enabled  Whether WooCommerce calculates taxes.
	 * @return array{settings: array<string, mixed>, errors: list<string>}
	 */
	public static function validate( array $settings, string $store_currency, bool $taxes_enabled ): array {
		$errors = array();

		foreach ( array( 'storefront', 'api_username', 'api_password', 'webhook_secret', 'carrier_product' ) as $key ) {
			$settings[ $key ] = is_scalar( $settings[ $key ] ?? null ) ? trim( (string) $settings[ $key ] ) : '';
		}

		if ( '' !== $settings['storefront'] ) {
			$storefront = Storefront::parse( (string) $settings['storefront'] );
			if ( null === $storefront ) {
				$errors[] = __( 'The popup storefront should look like "yourstore.onfastspring.com/popup-yourstore". Copy it from Checkouts > Popup Checkouts in the FastSpring app.', 'woocommerce-fastspring-gateway' );
			} else {
				$settings['storefront'] = $storefront->canonical();
			}
		}

		if ( '' !== $settings['carrier_product'] && 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,254}$/', (string) $settings['carrier_product'] ) ) {
			$errors[] = __( 'The carrier product path may contain only letters, digits, dots, dashes and underscores, as in the FastSpring product path.', 'woocommerce-fastspring-gateway' );
		}

		$missing = ( new Settings( $settings ) )->missing();
		if ( 'yes' === ( $settings['enabled'] ?? 'no' ) && array() !== $missing ) {
			$settings['enabled'] = 'no';
			$errors[]            = sprintf(
				/* translators: %s: comma-separated list of setting names. */
				__( 'FastSpring was not enabled because these settings are missing or invalid: %s.', 'woocommerce-fastspring-gateway' ),
				implode( ', ', $missing )
			);
		}

		if ( ! Money::is_supported( $store_currency ) ) {
			$errors[] = sprintf(
				/* translators: %s: currency code. */
				__( 'FastSpring cannot take prices in %s, the store currency, so the gateway will not be offered at checkout.', 'woocommerce-fastspring-gateway' ),
				$store_currency
			);
		}

		if ( $taxes_enabled ) {
			$errors[] = __( 'WooCommerce taxes are switched on. FastSpring calculates and collects tax itself, so sessions use prices without WooCommerce tax and the checkout totals will differ from what the buyer pays. Switch off WooCommerce taxes.', 'woocommerce-fastspring-gateway' );
		}

		return array(
			'settings' => $settings,
			'errors'   => $errors,
		);
	}
}
