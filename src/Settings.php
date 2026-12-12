<?php
/**
 * Read-only view of the gateway settings.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway;

use Kernfield\FastSpringGateway\FastSpring\Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Webhooks, REST calls and WP-CLI need the settings without building the whole
 * payment gateway object, so they read the gateway's option through this class.
 */
final class Settings {

	public const OPTION = 'woocommerce_fastspring_settings';

	/**
	 * @param array<string, mixed> $values Raw option values.
	 */
	public function __construct( private array $values ) {}

	/**
	 * Settings as currently saved.
	 */
	public static function load(): self {
		$values = get_option( self::OPTION, array() );
		return new self( is_array( $values ) ? $values : array() );
	}

	public function enabled(): bool {
		return 'yes' === $this->text( 'enabled' );
	}

	public function test_mode(): bool {
		return 'yes' === $this->text( 'testmode' );
	}

	public function debug(): bool {
		return 'yes' === $this->text( 'debug' );
	}

	public function storefront(): ?Storefront {
		return Storefront::parse( $this->text( 'storefront' ) );
	}

	public function api_username(): string {
		return $this->text( 'api_username' );
	}

	public function api_password(): string {
		return $this->text( 'api_password' );
	}

	public function webhook_secret(): string {
		return $this->text( 'webhook_secret' );
	}

	public function carrier_product(): string {
		return $this->text( 'carrier_product' );
	}

	public function has_api_credentials(): bool {
		return '' !== $this->api_username() && '' !== $this->api_password();
	}

	/**
	 * Labels of the settings a working checkout still needs.
	 *
	 * @return list<string>
	 */
	public function missing(): array {
		$missing = array();
		if ( null === $this->storefront() ) {
			$missing[] = __( 'Popup storefront', 'woocommerce-fastspring-gateway' );
		}
		if ( '' === $this->api_username() ) {
			$missing[] = __( 'API username', 'woocommerce-fastspring-gateway' );
		}
		if ( '' === $this->api_password() ) {
			$missing[] = __( 'API password', 'woocommerce-fastspring-gateway' );
		}
		if ( '' === $this->webhook_secret() ) {
			$missing[] = __( 'Webhook HMAC secret', 'woocommerce-fastspring-gateway' );
		}
		if ( '' === $this->carrier_product() ) {
			$missing[] = __( 'Carrier product path', 'woocommerce-fastspring-gateway' );
		}
		return $missing;
	}

	public function is_configured(): bool {
		return array() === $this->missing();
	}

	private function text( string $key ): string {
		$value = $this->values[ $key ] ?? '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
