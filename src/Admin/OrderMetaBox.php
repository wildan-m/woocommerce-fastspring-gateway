<?php
/**
 * FastSpring box on the order edit screen.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Admin;

use Kernfield\FastSpringGateway\Orders\OrderMeta;
use Kernfield\FastSpringGateway\Plugin;
use WC_Order;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Shows what FastSpring reported for an order (order reference, session, tax, total,
 * webhook events) and offers "Check with FastSpring", which reads the order through
 * the API to recover a payment whose webhook never arrived.
 *
 * Works on both order screens: the HPOS orders page and the legacy post editor.
 */
final class OrderMetaBox {

	private const NONCE_ACTION = 'fsg_reconcile';
	private const NONCE_FIELD  = 'fsg_reconcile_nonce';
	private const ID_FIELD     = 'fsg_fastspring_order_id';
	private const NOTICE       = 'fsg_admin_notice_';

	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'save' ), 50, 1 );
		add_filter( 'woocommerce_order_actions', array( self::class, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_fsg_reconcile', array( self::class, 'order_action' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	public static function add(): void {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'fsg-fastspring', __( 'FastSpring', 'woocommerce-fastspring-gateway' ), array( self::class, 'render' ), $screen, 'side', 'default' );
	}

	/**
	 * @param WC_Order|WP_Post|mixed $subject Order (HPOS screen) or post (legacy screen).
	 */
	public static function render( $subject ): void {
		$order = $subject instanceof WP_Post ? wc_get_order( $subject->ID ) : $subject;
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$rows = array(
			__( 'Order reference', 'woocommerce-fastspring-gateway' ) => OrderMeta::text( $order, OrderMeta::FS_REFERENCE ),
			__( 'Order ID', 'woocommerce-fastspring-gateway' )        => OrderMeta::text( $order, OrderMeta::FS_ORDER_ID ),
			__( 'Tax', 'woocommerce-fastspring-gateway' )             => self::amount( $order, OrderMeta::FS_TAX ),
			__( 'Total charged', 'woocommerce-fastspring-gateway' )   => self::amount( $order, OrderMeta::FS_TOTAL ),
			__( 'Session', 'woocommerce-fastspring-gateway' )         => OrderMeta::text( $order, OrderMeta::SESSION_ID ),
			__( 'Session expires', 'woocommerce-fastspring-gateway' ) => self::time( (int) OrderMeta::text( $order, OrderMeta::SESSION_EXPIRES ) ),
			__( 'Popup reported', 'woocommerce-fastspring-gateway' )  => OrderMeta::has_fastspring_payment( $order ) ? '' : OrderMeta::text( $order, OrderMeta::POPUP_ORDER_ID ),
		);

		echo '<dl class="fsg-meta">';
		foreach ( $rows as $label => $value ) {
			if ( '' === $value ) {
				continue;
			}
			printf( '<dt><strong>%1$s</strong></dt><dd style="margin:0 0 .5em;word-break:break-all">%2$s</dd>', esc_html( $label ), esc_html( $value ) );
		}
		echo '</dl>';

		$invoice = OrderMeta::text( $order, OrderMeta::FS_INVOICE_URL );
		if ( '' !== $invoice ) {
			printf( '<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>', esc_url( $invoice ), esc_html__( 'FastSpring invoice', 'woocommerce-fastspring-gateway' ) );
		}

		$duplicates = OrderMeta::map( $order, OrderMeta::DUPLICATE_ORDERS );
		if ( array() !== $duplicates ) {
			printf(
				'<p class="description" style="color:#b32d2e">%s</p>',
				/* translators: %s: FastSpring order references. */
				esc_html( sprintf( __( 'Second payments to refund in FastSpring: %s', 'woocommerce-fastspring-gateway' ), implode( ', ', array_map( 'strval', array_filter( $duplicates, 'is_string' ) ) ) ) )
			);
		}

		self::render_events( $order );

		wp_nonce_field( self::NONCE_ACTION . $order->get_id(), self::NONCE_FIELD );
		printf(
			'<p><label for="%1$s">%2$s</label><input type="text" class="widefat" id="%1$s" name="%1$s" value="" placeholder="%3$s" autocomplete="off" /></p>',
			esc_attr( self::ID_FIELD ),
			esc_html__( 'FastSpring order ID (optional)', 'woocommerce-fastspring-gateway' ),
			esc_attr( OrderMeta::text( $order, OrderMeta::FS_ORDER_ID ) )
		);
		printf(
			'<p><button type="submit" class="button" name="fsg_reconcile" value="1">%s</button></p><p class="description">%s</p>',
			esc_html__( 'Check with FastSpring', 'woocommerce-fastspring-gateway' ),
			esc_html__( 'Reads the order from FastSpring and records the payment if the webhook was missed.', 'woocommerce-fastspring-gateway' )
		);
	}

	/**
	 * Runs the check when the order is saved with the button pressed. WooCommerce has
	 * already verified its own nonce and the edit capability by this point; the box's
	 * nonce makes sure the button, not a stray form field, triggered the API call.
	 *
	 * @param int $order_id Order id.
	 */
	public static function save( $order_id ): void {
		if ( ! isset( $_POST['fsg_reconcile'], $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}
		$order_id = absint( $order_id );
		$nonce    = self::posted( self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION . $order_id ) || ! current_user_can( 'edit_shop_order', $order_id ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			self::reconcile( $order, self::posted_id() );
		}
	}

	/**
	 * @param array<string, string> $actions Order actions.
	 * @param WC_Order|null         $order   Order being edited.
	 * @return array<string, string>
	 */
	public static function order_actions( array $actions, $order = null ): array {
		if ( $order instanceof WC_Order && Plugin::GATEWAY_ID === $order->get_payment_method() ) {
			$actions['fsg_reconcile'] = __( 'Check payment with FastSpring', 'woocommerce-fastspring-gateway' );
		}
		return $actions;
	}

	/**
	 * Order action dropdown entry; WooCommerce checks its nonce and capability first.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_action( WC_Order $order ): void {
		if ( current_user_can( 'edit_shop_order', $order->get_id() ) && ! isset( $_POST['fsg_reconcile'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by WooCommerce before order actions run.
			self::reconcile( $order, self::posted_id() );
		}
	}

	public static function notice(): void {
		$key     = self::NOTICE . get_current_user_id();
		$message = get_transient( $key );
		if ( ! is_array( $message ) || ! isset( $message['text'] ) || ! is_string( $message['text'] ) ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( 'success' === ( $message['type'] ?? '' ) ? 'success' : 'warning' ),
			esc_html( $message['text'] )
		);
	}

	/**
	 * @param WC_Order $order       Order.
	 * @param string   $fs_order_id FastSpring order id typed by the administrator.
	 */
	private static function reconcile( WC_Order $order, string $fs_order_id ): void {
		$reconciler = Plugin::reconciler();
		if ( null === $reconciler ) {
			$result = array(
				'result'  => 'not_configured',
				'message' => __( 'Enter the FastSpring API credentials in the gateway settings first.', 'woocommerce-fastspring-gateway' ),
			);
		} else {
			$result = $reconciler->reconcile( $order, $fs_order_id, true );
		}

		$fresh = wc_get_order( $order->get_id() );
		if ( $fresh instanceof WC_Order ) {
			/* translators: %s: result of the check. */
			$fresh->add_order_note( sprintf( __( 'Check with FastSpring: %s', 'woocommerce-fastspring-gateway' ), $result['message'] ), 0, true );
		}

		set_transient(
			self::NOTICE . get_current_user_id(),
			array(
				'type' => in_array( $result['result'], array( 'paid', 'already_recorded' ), true ) ? 'success' : 'warning',
				'text' => $result['message'],
			),
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * @param WC_Order $order Order.
	 */
	private static function render_events( WC_Order $order ): void {
		$events = Plugin::event_store()->for_order( $order->get_id(), 20 );
		printf( '<p><strong>%s</strong></p>', esc_html__( 'Webhook events', 'woocommerce-fastspring-gateway' ) );
		if ( array() === $events ) {
			printf( '<p class="description">%s</p>', esc_html__( 'None received yet.', 'woocommerce-fastspring-gateway' ) );
			return;
		}
		echo '<ul class="fsg-events" style="margin-top:0">';
		foreach ( $events as $event ) {
			printf(
				'<li style="margin-bottom:.5em"><code>%1$s</code> %2$s<br /><span class="description">%3$s, %4$s%5$s</span><br /><span class="description" style="word-break:break-all">%6$s</span></li>',
				esc_html( $event['event_type'] ),
				esc_html( $event['status'] ),
				esc_html( self::time( (int) strtotime( $event['received_at'] . ' UTC' ) ) ),
				$event['live'] ? esc_html__( 'live', 'woocommerce-fastspring-gateway' ) : esc_html__( 'test', 'woocommerce-fastspring-gateway' ),
				'' !== $event['message'] ? esc_html( ': ' . $event['message'] ) : '',
				esc_html( $event['event_id'] )
			);
		}
		echo '</ul>';
	}

	private static function posted_id(): string {
		return self::posted( self::ID_FIELD );
	}

	/**
	 * A posted text field, unslashed and sanitised; empty when missing or not text.
	 *
	 * @param string $field Field name.
	 */
	private static function posted( string $field ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers verify the nonce.
		$value = $_POST[ $field ] ?? '';
		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}

	/**
	 * @param WC_Order $order Order.
	 * @param string   $key   Amount meta key.
	 */
	private static function amount( WC_Order $order, string $key ): string {
		$value = OrderMeta::text( $order, $key );
		return '' === $value ? '' : $value . ' ' . OrderMeta::text( $order, OrderMeta::FS_CURRENCY );
	}

	private static function time( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return '';
		}
		$date = get_option( 'date_format' );
		$time = get_option( 'time_format' );
		$text = wp_date( ( is_string( $date ) ? $date : 'Y-m-d' ) . ' ' . ( is_string( $time ) ? $time : 'H:i' ), $timestamp );
		return false !== $text ? $text : '';
	}
}
