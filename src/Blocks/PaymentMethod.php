<?php
/**
 * FastSpring in the Cart and Checkout blocks.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Kernfield\FastSpringGateway\Plugin;
use Kernfield\FastSpringGateway\Settings;
use Kernfield\FastSpringGateway\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the payment method with the block checkout. The block checkout calls the
 * gateway's process_payment() through the Store API; assets/js/blocks.js then opens
 * the popup when the order has been placed.
 */
final class PaymentMethod extends AbstractPaymentMethodType {

	/**
	 * Must match the gateway id, so the Store API routes payment to the gateway.
	 *
	 * @var string
	 */
	protected $name = Plugin::GATEWAY_ID;

	public function initialize(): void {
		$settings       = get_option( Settings::OPTION, array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	public function is_active(): bool {
		return 'yes' === ( $this->settings['enabled'] ?? 'no' )
			&& ( new Settings( $this->settings ) )->is_configured()
			&& Money::is_supported( get_woocommerce_currency() );
	}

	/**
	 * @return list<string>
	 */
	public function get_payment_method_script_handles(): array {
		Plugin::register_popup_script();
		wp_register_script(
			'fsg-blocks',
			Plugin::url( 'assets/js/blocks.js' ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n', 'fsg-popup' ),
			Plugin::VERSION,
			true
		);
		wp_set_script_translations( 'fsg-blocks', 'woocommerce-fastspring-gateway' );
		return array( 'fsg-blocks' );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_payment_method_data(): array {
		return array(
			'title'       => (string) ( $this->settings['title'] ?? __( 'Card and other payment methods', 'woocommerce-fastspring-gateway' ) ),
			'description' => (string) ( $this->settings['description'] ?? '' ),
			'taxNote'     => Plugin::tax_note(),
			'supports'    => $this->get_supported_features(),
		);
	}
}
