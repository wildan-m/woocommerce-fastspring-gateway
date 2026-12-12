<?php
/**
 * Wires the plugin into WordPress and WooCommerce.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Kernfield\FastSpringGateway\Admin\OrderMetaBox;
use Kernfield\FastSpringGateway\Blocks\PaymentMethod;
use Kernfield\FastSpringGateway\Checkout\CheckoutException;
use Kernfield\FastSpringGateway\Checkout\SessionPayloadBuilder;
use Kernfield\FastSpringGateway\Checkout\SessionService;
use Kernfield\FastSpringGateway\Cli\ReplayCommand;
use Kernfield\FastSpringGateway\FastSpring\ApiClient;
use Kernfield\FastSpringGateway\Gateway\FastSpringGateway;
use Kernfield\FastSpringGateway\Orders\OrderLocator;
use Kernfield\FastSpringGateway\Orders\PaymentRecorder;
use Kernfield\FastSpringGateway\Orders\Reconciler;
use Kernfield\FastSpringGateway\Orders\RefundRecorder;
use Kernfield\FastSpringGateway\Orders\TotalsDisplay;
use Kernfield\FastSpringGateway\Orders\WpdbOrderLock;
use Kernfield\FastSpringGateway\Rest\OrderStatusController;
use Kernfield\FastSpringGateway\Rest\WebhookController;
use Kernfield\FastSpringGateway\Webhook\EventProcessor;
use Kernfield\FastSpringGateway\Webhook\EventStore;
use Kernfield\FastSpringGateway\Webhook\WpdbEventStore;
use WC_Order;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Registers hooks and builds the objects each request needs. Objects are built from
 * the saved settings on demand, so a webhook request never builds the checkout
 * classes and a page view never builds the webhook classes.
 */
final class Plugin {

	public const VERSION        = '1.0.0';
	public const GATEWAY_ID     = 'fastspring';
	public const REST_NAMESPACE = 'wc-fastspring/v1';

	/**
	 * Store Builder Library, at the version FastSpring's popup checkout guide uses.
	 * Filter "fsg_sbl_url" to pin another version.
	 */
	public const SBL_URL = 'https://sbl.onfastspring.com/sbl/1.0.6/fastspring-builder.min.js';

	public static function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Payment_Gateway' ) ) {
			add_action( 'admin_notices', array( self::class, 'missing_woocommerce_notice' ) );
			return;
		}

		Installer::maybe_upgrade();

		add_filter( 'woocommerce_payment_gateways', array( self::class, 'add_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( self::class, 'register_block_method' ) );
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( WebhookController::class, 'serve_plain_text' ), 10, 4 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_checkout_scripts' ) );
		add_action( Installer::PURGE_HOOK, array( self::class, 'purge_events' ) );
		TotalsDisplay::register();

		if ( is_admin() ) {
			OrderMetaBox::register();
			add_filter( 'plugin_action_links_' . plugin_basename( FSG_PLUGIN_FILE ), array( self::class, 'action_links' ) );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'fsg', ReplayCommand::class );
		}
	}

	/**
	 * @param array<int, string|object> $gateways Gateway classes.
	 * @return array<int, string|object>
	 */
	public static function add_gateway( array $gateways ): array {
		$gateways[] = FastSpringGateway::class;
		return $gateways;
	}

	/**
	 * @param PaymentMethodRegistry $registry Block payment method registry.
	 */
	public static function register_block_method( $registry ): void {
		$registry->register( new PaymentMethod() );
	}

	public static function register_routes(): void {
		WebhookController::register();
		OrderStatusController::register();
	}

	public static function enqueue_checkout_scripts(): void {
		if ( ! is_checkout() || is_wc_endpoint_url( 'order-received' ) || ! self::settings()->enabled() ) {
			return;
		}
		self::register_popup_script();
		// The classic checkout script binds to form.checkout and does nothing on a block checkout.
		wp_enqueue_script( 'fsg-checkout', self::url( 'assets/js/checkout.js' ), array( 'jquery', 'fsg-popup' ), self::VERSION, true );
	}

	/**
	 * Registers the popup script with its configuration, once per request.
	 */
	public static function register_popup_script(): void {
		if ( wp_script_is( 'fsg-popup', 'registered' ) ) {
			return;
		}
		$settings   = self::settings();
		$storefront = $settings->storefront();
		$config     = array(
			'sbl'          => (string) apply_filters( 'fsg_sbl_url', self::SBL_URL ),
			'storefront'   => null !== $storefront ? $storefront->sbl_storefront( $settings->test_mode() ) : '',
			'debug'        => $settings->debug(),
			'pollInterval' => 2500,
			'pollTimeout'  => 90000,
			'i18n'         => array(
				'loading'    => __( 'Opening the secure FastSpring checkout…', 'woocommerce-fastspring-gateway' ),
				'confirming' => __( 'Payment received. Confirming your order…', 'woocommerce-fastspring-gateway' ),
				'cancelled'  => __( 'The payment was not completed. You can try again.', 'woocommerce-fastspring-gateway' ),
				'failed'     => __( 'The FastSpring checkout could not be opened. Please try again.', 'woocommerce-fastspring-gateway' ),
			),
		);

		wp_register_script( 'fsg-popup', self::url( 'assets/js/popup.js' ), array(), self::VERSION, true );
		// Inline JSON keeps booleans and numbers typed; wp_localize_script() would stringify them.
		wp_add_inline_script( 'fsg-popup', 'window.fsgPopupConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	public static function enqueue_popup_script(): void {
		self::register_popup_script();
		wp_enqueue_script( 'fsg-popup' );
	}

	/**
	 * What the page needs to open the popup and follow up afterwards.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $session_id FastSpring session id.
	 * @return array{session: string, order: int, key: string, status: string, received: string}
	 */
	public static function checkout_data( WC_Order $order, string $session_id ): array {
		return array(
			'session'  => $session_id,
			'order'    => $order->get_id(),
			'key'      => $order->get_order_key(),
			'status'   => rest_url( self::REST_NAMESPACE . '/orders/' . $order->get_id() . '/status' ),
			'received' => $order->get_checkout_order_received_url(),
		);
	}

	public static function tax_note(): string {
		return __( 'Any VAT or sales tax is calculated in the secure FastSpring checkout.', 'woocommerce-fastspring-gateway' );
	}

	public static function settings(): Settings {
		return Settings::load();
	}

	public static function logger(): Logger {
		return new Logger( self::settings()->debug() );
	}

	public static function api(): ?ApiClient {
		$settings = self::settings();
		return $settings->has_api_credentials()
			? new ApiClient( $settings->api_username(), $settings->api_password(), self::logger() )
			: null;
	}

	/**
	 * @throws CheckoutException When the gateway is not configured.
	 */
	public static function session_service(): SessionService {
		$settings   = self::settings();
		$api        = self::api();
		$storefront = $settings->storefront();
		if ( null === $api || null === $storefront || '' === $settings->carrier_product() ) {
			self::logger()->error( 'Checkout attempted while the FastSpring settings are incomplete.', array( 'missing' => $settings->missing() ) );
			throw new CheckoutException( __( 'This payment method is not available right now. Please choose another one or contact us.', 'woocommerce-fastspring-gateway' ) );
		}

		$builder = new SessionPayloadBuilder(
			$settings->carrier_product(),
			! $settings->test_mode(),
			determine_locale(),
			(string) wp_parse_url( home_url(), PHP_URL_HOST )
		);
		return new SessionService( $api, $builder, $storefront, $settings->test_mode(), self::logger() );
	}

	public static function event_store(): EventStore {
		return new WpdbEventStore();
	}

	public static function refund_recorder(): RefundRecorder {
		return new RefundRecorder( self::logger() );
	}

	public static function payment_recorder(): PaymentRecorder {
		return new PaymentRecorder( self::settings()->test_mode(), self::refund_recorder(), self::logger() );
	}

	public static function event_processor(): EventProcessor {
		return new EventProcessor(
			self::event_store(),
			new OrderLocator(),
			self::payment_recorder(),
			self::refund_recorder(),
			new WpdbOrderLock(),
			self::logger()
		);
	}

	public static function reconciler(): ?Reconciler {
		$api = self::api();
		return null === $api
			? null
			: new Reconciler( $api, new OrderLocator(), self::payment_recorder(), new WpdbOrderLock(), self::logger() );
	}

	public static function webhook_controller(): WebhookController {
		return new WebhookController( self::settings()->webhook_secret(), array( self::class, 'event_processor' ), self::logger() );
	}

	public static function order_status_controller(): OrderStatusController {
		return new OrderStatusController( array( self::class, 'reconciler' ) );
	}

	public static function purge_events(): void {
		self::event_store()->purge( Installer::EVENT_RETENTION_DAYS );
	}

	/**
	 * @param array<int|string, string> $links Plugin row links.
	 * @return array<int|string, string>
	 */
	public static function action_links( array $links ): array {
		array_unshift(
			$links,
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . self::GATEWAY_ID ) ),
				esc_html__( 'Settings', 'woocommerce-fastspring-gateway' )
			)
		);
		return $links;
	}

	public static function missing_woocommerce_notice(): void {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'FastSpring Gateway for WooCommerce needs WooCommerce to be installed and active.', 'woocommerce-fastspring-gateway' )
		);
	}

	/**
	 * @param non-empty-string $path Path inside the plugin folder.
	 * @return non-empty-string
	 */
	public static function url( string $path ): string {
		$url = plugins_url( $path, FSG_PLUGIN_FILE );
		// plugins_url() always returns at least the plugin folder's URL.
		return '' !== $url ? $url : $path;
	}
}
