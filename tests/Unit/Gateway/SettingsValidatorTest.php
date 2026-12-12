<?php
/**
 * Settings checks on save.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Gateway;

use Kernfield\FastSpringGateway\Gateway\SettingsValidator;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;

final class SettingsValidatorTest extends TestCase {

	/**
	 * @return array<string, string>
	 */
	private static function settings(): array {
		return array(
			'enabled'         => 'yes',
			'testmode'        => 'yes',
			'storefront'      => ' https://kernfield.test.onfastspring.com/popup-kernfield/ ',
			'api_username'    => ' KFAPIUSER ',
			'api_password'    => 'kf-api-password',
			'webhook_secret'  => 'kf-webhook-secret',
			'carrier_product' => 'font-licence',
		);
	}

	public function test_complete_settings_are_normalised_and_kept_enabled(): void {
		$check = SettingsValidator::validate( self::settings(), 'USD', false );

		$this->assertSame( array(), $check['errors'] );
		$this->assertSame( 'yes', $check['settings']['enabled'] );
		$this->assertSame( 'kernfield.onfastspring.com/popup-kernfield', $check['settings']['storefront'] );
		$this->assertSame( 'KFAPIUSER', $check['settings']['api_username'] );
	}

	public function test_gateway_is_not_enabled_while_settings_are_missing(): void {
		$settings                   = self::settings();
		$settings['webhook_secret'] = '';
		$settings['storefront']     = 'kernfield.onfastspring.com';

		$check = SettingsValidator::validate( $settings, 'USD', false );

		$this->assertSame( 'no', $check['settings']['enabled'] );
		$this->assertCount( 2, $check['errors'] );
		$this->assertStringContainsString( 'should look like', $check['errors'][0] );
		$this->assertStringContainsString( 'Popup storefront, Webhook HMAC secret', $check['errors'][1] );
	}

	public function test_carrier_product_path_is_checked(): void {
		$settings                    = self::settings();
		$settings['carrier_product'] = 'font licence';

		$check = SettingsValidator::validate( $settings, 'USD', false );

		$this->assertStringContainsString( 'carrier product path', $check['errors'][0] );
	}

	public function test_unsupported_currency_and_woocommerce_taxes_are_flagged(): void {
		$check = SettingsValidator::validate( self::settings(), 'XAF', true );

		$this->assertCount( 2, $check['errors'] );
		$this->assertStringContainsString( 'cannot take prices in XAF', $check['errors'][0] );
		$this->assertStringContainsString( 'Switch off WooCommerce taxes', $check['errors'][1] );
		$this->assertSame( 'yes', $check['settings']['enabled'] );
	}

	public function test_disabled_gateway_may_be_saved_incomplete(): void {
		$check = SettingsValidator::validate( array( 'enabled' => 'no' ), 'USD', false );

		$this->assertSame( array(), $check['errors'] );
	}
}
