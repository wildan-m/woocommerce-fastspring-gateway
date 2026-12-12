<?php
/**
 * The FastSpring payment gateway.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Gateway;

use Kernfield\FastSpringGateway\Checkout\CheckoutException;
use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Plugin;
use Kernfield\FastSpringGateway\Settings;
use Kernfield\FastSpringGateway\Support\Money;
use WC_Admin_Settings;
use WC_Order;
use WC_Payment_Gateway;

defined( 'ABSPATH' ) || exit;

/**
 * Placing the order creates a FastSpring session for it; the checkout page then opens
 * the FastSpring popup on top of itself. The order stays pending until FastSpring
 * reports the payment by webhook.
 *
 * Without the checkout scripts (or when a shopper returns through a "pay for this
 * order" link) the shopper lands on the order-pay page, which opens the same popup.
 */
class FastSpringGateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = Plugin::GATEWAY_ID;
		$this->method_title       = __( 'FastSpring (popup checkout)', 'woocommerce-fastspring-gateway' );
		$this->method_description = __( 'Takes payment in a FastSpring popup on the checkout page. FastSpring is the merchant of record: it calculates and collects tax, and reports payments and refunds back by webhook.', 'woocommerce-fastspring-gateway' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = (string) $this->get_option( 'title' );
		$this->description = (string) $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'save_settings' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
	}

	/**
	 * Settings form.
	 */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'         => array(
				'title'   => __( 'Enable', 'woocommerce-fastspring-gateway' ),
				'type'    => 'checkbox',
				'label'   => __( 'Take payments through FastSpring', 'woocommerce-fastspring-gateway' ),
				'default' => 'no',
			),
			'title'           => array(
				'title'       => __( 'Title', 'woocommerce-fastspring-gateway' ),
				'type'        => 'text',
				'description' => __( 'Payment method name shown at checkout.', 'woocommerce-fastspring-gateway' ),
				'default'     => __( 'Card and other payment methods', 'woocommerce-fastspring-gateway' ),
				'desc_tip'    => true,
			),
			'description'     => array(
				'title'       => __( 'Description', 'woocommerce-fastspring-gateway' ),
				'type'        => 'textarea',
				'description' => __( 'Shown under the payment method at checkout.', 'woocommerce-fastspring-gateway' ),
				'default'     => __( 'Pay in a secure FastSpring window without leaving this page.', 'woocommerce-fastspring-gateway' ),
				'desc_tip'    => true,
			),
			'testmode'        => array(
				'title'       => __( 'Test mode', 'woocommerce-fastspring-gateway' ),
				'type'        => 'checkbox',
				'label'       => __( 'Use the test version of the popup checkout', 'woocommerce-fastspring-gateway' ),
				'description' => __( 'Test orders use FastSpring test cards and are never charged. In live mode, test orders reported by webhook are ignored.', 'woocommerce-fastspring-gateway' ),
				'default'     => 'yes',
			),
			'storefront'      => array(
				'title'       => __( 'Popup storefront', 'woocommerce-fastspring-gateway' ),
				'type'        => 'text',
				'description' => __( 'From Checkouts > Popup Checkouts in the FastSpring app, such as "yourstore.onfastspring.com/popup-yourstore". Enter it without ".test"; test mode adds it.', 'woocommerce-fastspring-gateway' ),
				'placeholder' => 'yourstore.onfastspring.com/popup-yourstore',
			),
			'api_username'    => array(
				'title'       => __( 'API username', 'woocommerce-fastspring-gateway' ),
				'type'        => 'text',
				'description' => __( 'From Developer Tools > APIs > API Credentials in the FastSpring app.', 'woocommerce-fastspring-gateway' ),
				'autocomplete' => 'off',
			),
			'api_password'    => array(
				'title' => __( 'API password', 'woocommerce-fastspring-gateway' ),
				'type'  => 'password',
			),
			'webhook_secret'  => array(
				'title'       => __( 'Webhook HMAC secret', 'woocommerce-fastspring-gateway' ),
				'type'        => 'password',
				'description' => sprintf(
					/* translators: %s: webhook URL. */
					__( 'In Developer Tools > Webhooks, add a webhook with the URL %s, set this HMAC SHA256 secret, and enable the order.completed and return.created events.', 'woocommerce-fastspring-gateway' ),
					'<code>' . esc_html( rest_url( Plugin::REST_NAMESPACE . '/webhook' ) ) . '</code>'
				),
			),
			'carrier_product' => array(
				'title'       => __( 'Carrier product path', 'woocommerce-fastspring-gateway' ),
				'type'        => 'text',
				'description' => __( 'A FastSpring product that carries each cart line. Its price and name are replaced for every order; its tax category still applies. Give it no FastSpring fulfilment: WooCommerce delivers the downloads.', 'woocommerce-fastspring-gateway' ),
				'placeholder' => 'woocommerce-order-line',
			),
			'debug'           => array(
				'title'       => __( 'Debug log', 'woocommerce-fastspring-gateway' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log API calls and webhook events', 'woocommerce-fastspring-gateway' ),
				/* translators: %s: log source name. */
				'description' => sprintf( __( 'Written to WooCommerce > Status > Logs under "%s". Problems are always logged.', 'woocommerce-fastspring-gateway' ), 'fastspring-gateway' ),
				'default'     => 'no',
			),
		);
	}

	/**
	 * Settings save hook; actions have no use for process_admin_options()'s return value.
	 */
	public function save_settings(): void {
		$this->process_admin_options();
	}

	/**
	 * Saves the settings, then validates them as a whole.
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();

		$check = SettingsValidator::validate( $this->settings, get_woocommerce_currency(), wc_tax_enabled() );
		if ( $check['settings'] !== $this->settings ) {
			$this->settings = $check['settings'];
			$this->enabled  = 'yes' === ( $this->settings['enabled'] ?? 'no' ) ? 'yes' : 'no';
			$saved          = update_option( $this->get_option_key(), $this->settings, true ) || $saved;
		}
		foreach ( $check['errors'] as $error ) {
			WC_Admin_Settings::add_error( $error );
		}

		return $saved;
	}

	/**
	 * Offered only when the settings are complete, the store currency can be priced in
	 * FastSpring, and nothing in the cart needs shipping: FastSpring sells digital
	 * goods and the session has no place for a shipping address or shipping costs.
	 */
	public function is_available() {
		if ( ! parent::is_available() || ! Settings::load()->is_configured() || ! Money::is_supported( get_woocommerce_currency() ) ) {
			return false;
		}
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		return ! ( $cart && $cart->needs_shipping() );
	}

	/**
	 * Description plus the tax note on the classic checkout.
	 */
	public function payment_fields(): void {
		if ( '' !== $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
		printf( '<p class="fsg-tax-note">%s</p>', esc_html( Plugin::tax_note() ) );
	}

	/**
	 * Creates the FastSpring session and hands it to the checkout page.
	 *
	 * The classic checkout script and the block checkout both read "fsg_checkout" and
	 * open the popup. The redirect is the fallback for a page without those scripts.
	 *
	 * @param int $order_id Order id.
	 * @return array<string, string>
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wc_add_notice( __( 'The order could not be found. Please try again.', 'woocommerce-fastspring-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		try {
			$session = Plugin::session_service()->create( $order );
		} catch ( CheckoutException $e ) {
			// The block checkout turns notices into its error message; no "message" key,
			// because the classic checkout would then show it twice.
			wc_add_notice( $e->getMessage(), 'error' );
			return array( 'result' => 'failure' );
		}

		return array(
			'result'       => 'success',
			'redirect'     => $order->get_checkout_payment_url( true ),
			// The block checkout passes extra keys on as strings, so the data travels as JSON.
			'fsg_checkout' => (string) wp_json_encode( Plugin::checkout_data( $order, $session['id'] ) ),
		);
	}

	/**
	 * Order-pay page: opens the popup for the order, with a new session if the last one
	 * has expired or is about to.
	 *
	 * @param int $order_id Order id.
	 */
	public function receipt_page( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! $order->needs_payment() ) {
			return;
		}

		$session_id = OrderMeta::text( $order, OrderMeta::SESSION_ID );
		$expires    = (int) OrderMeta::text( $order, OrderMeta::SESSION_EXPIRES );
		if ( '' === $session_id || $expires < time() + 5 * MINUTE_IN_SECONDS ) {
			try {
				$session_id = Plugin::session_service()->create( $order )['id'];
			} catch ( CheckoutException $e ) {
				wc_print_notice( $e->getMessage(), 'error' );
				return;
			}
		}

		Plugin::enqueue_popup_script();
		printf(
			'<div class="fsg-receipt" data-fsg-checkout="%1$s"><p class="fsg-tax-note">%2$s</p><p class="fsg-receipt-status" role="status" aria-live="polite"></p><p><button type="button" class="button alt fsg-receipt-open">%3$s</button></p></div>',
			esc_attr( (string) wp_json_encode( Plugin::checkout_data( $order, $session_id ) ) ),
			esc_html( Plugin::tax_note() ),
			esc_html__( 'Pay with FastSpring', 'woocommerce-fastspring-gateway' )
		);
	}
}
