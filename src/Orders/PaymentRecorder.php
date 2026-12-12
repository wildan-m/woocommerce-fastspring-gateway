<?php
/**
 * Applies a completed FastSpring order to its WooCommerce order.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

use Kernfield\FastSpringGateway\Logger;
use Kernfield\FastSpringGateway\Plugin;
use Kernfield\FastSpringGateway\Support\Arr;
use Kernfield\FastSpringGateway\Support\Money;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Used by the order.completed webhook and by the API lookup that recovers a missed
 * webhook, so both paths apply exactly the same checks.
 *
 * A payment that matches the order completes it through WC_Order::payment_complete(),
 * which is what makes WooCommerce grant download permissions and send the email with
 * the download links. A payment that does not match puts the order on hold instead,
 * so nothing is delivered until someone has looked at it.
 */
final class PaymentRecorder {

	public const PAID             = 'paid';
	public const HELD             = 'held';
	public const ALREADY_RECORDED = 'already_recorded';
	public const DUPLICATE        = 'duplicate';
	public const TEST_IGNORED     = 'test_ignored';

	/**
	 * Allowed difference, in minor units, between what FastSpring charged and what
	 * the order expects. One cent absorbs tax rounding on FastSpring's side.
	 */
	private const TOLERANCE = 1;

	public function __construct(
		private bool $test_mode,
		private RefundRecorder $refunds,
		private Logger $logger
	) {}

	/**
	 * Records a FastSpring order on the WooCommerce order it was created for.
	 *
	 * @param WC_Order     $order    WooCommerce order, already matched by id and key.
	 * @param array<mixed> $fs_order FastSpring order from a webhook or the API.
	 * @param string       $source   Where the data came from, for the order note.
	 * @return string One of the class constants.
	 */
	public function record( WC_Order $order, array $fs_order, string $source ): string {
		$fs_id     = self::fastspring_id( $fs_order );
		$reference = Arr::string( $fs_order, 'reference' );
		$live      = Arr::bool( $fs_order, 'live' );

		// A test purchase must never pay for real downloads in a live shop.
		if ( ! $this->test_mode && ! $live ) {
			$order->add_order_note(
				/* translators: 1: FastSpring order reference, 2: FastSpring order id. */
				sprintf( __( 'FastSpring test order %1$s (%2$s) was ignored because the gateway is in live mode.', 'woocommerce-fastspring-gateway' ), $reference, $fs_id )
			);
			$this->logger->warning( 'Ignored a FastSpring test order in live mode.', array( 'order' => $order->get_id(), 'fs_order' => $fs_id ) );
			return self::TEST_IGNORED;
		}

		$recorded = OrderMeta::text( $order, OrderMeta::FS_ORDER_ID );
		if ( $recorded === $fs_id ) {
			// Picks up a deferred return that failed when the payment was first recorded.
			$this->refunds->apply_deferred( $order );
			return self::ALREADY_RECORDED;
		}
		if ( '' !== $recorded ) {
			return $this->record_duplicate( $order, $fs_id, $reference, $fs_order, $recorded );
		}

		$check    = $this->check_amount( $order, $fs_order );
		$currency = $check['currency'];
		$decimals = Money::decimals( $currency );

		$order->update_meta_data( OrderMeta::FS_ORDER_ID, $fs_id );
		$order->update_meta_data( OrderMeta::FS_REFERENCE, $reference );
		$order->update_meta_data( OrderMeta::FS_CURRENCY, $currency );
		$order->update_meta_data( OrderMeta::FS_TOTAL, Money::format( $check['total'], $decimals ) );
		$order->update_meta_data( OrderMeta::FS_TAX, Money::format( $check['tax'], $decimals ) );
		$order->update_meta_data( OrderMeta::FS_LIVE, $live ? 'yes' : 'no' );
		$invoice = Arr::string( $fs_order, 'invoiceUrl' );
		if ( 1 === preg_match( '~^https://~', $invoice ) ) {
			$order->update_meta_data( OrderMeta::FS_INVOICE_URL, esc_url_raw( $invoice ) );
		}
		$order->set_transaction_id( $fs_id );

		if ( Plugin::GATEWAY_ID !== $order->get_payment_method() ) {
			$order->add_order_note(
				/* translators: %s: previous payment method title. */
				sprintf( __( 'Payment method changed from "%s" to FastSpring because FastSpring reported a payment for this order.', 'woocommerce-fastspring-gateway' ), $order->get_payment_method_title() )
			);
			$order->set_payment_method( Plugin::GATEWAY_ID );
			$order->set_payment_method_title( __( 'FastSpring', 'woocommerce-fastspring-gateway' ) );
		}

		$charged = sprintf(
			/* translators: 1: amount, 2: currency code, 3: tax amount. */
			__( '%1$s %2$s including %3$s tax', 'woocommerce-fastspring-gateway' ),
			Money::format( $check['total'], $decimals ),
			$currency,
			Money::format( $check['tax'], $decimals )
		);

		if ( $check['matches'] ) {
			$order->update_meta_data( OrderMeta::PAYMENT_STATE, OrderMeta::STATE_PAID );
			$order->save();
			$order->add_order_note(
				/* translators: 1: FastSpring order reference, 2: amount charged, 3: "webhook" or "API lookup". */
				sprintf( __( 'FastSpring payment received for order %1$s: %2$s (via %3$s).', 'woocommerce-fastspring-gateway' ), $reference, $charged, self::source_label( $source ) )
			);

			if ( $order->is_paid() ) {
				$order->add_order_note( __( 'The order was already marked as paid, so its status was left unchanged.', 'woocommerce-fastspring-gateway' ) );
			} elseif ( ! $order->payment_complete( $fs_id ) ) {
				$this->logger->error( 'WooCommerce did not complete the payment.', array( 'order' => $order->get_id(), 'status' => $order->get_status() ) );
				$order->add_order_note( __( 'WooCommerce could not mark the order as paid from its current status. Check the order status.', 'woocommerce-fastspring-gateway' ) );
			}
			$this->logger->info( 'Recorded a FastSpring payment.', array( 'order' => $order->get_id(), 'fs_order' => $fs_id, 'source' => $source ) );
			$result = self::PAID;
		} else {
			$order->update_meta_data( OrderMeta::PAYMENT_STATE, OrderMeta::STATE_HELD );
			$order->save();
			$note = sprintf(
				/* translators: 1: FastSpring order reference, 2: description of the difference. */
				__( 'FastSpring order %1$s was paid, but the payment does not match this order: %2$s. Check the payment in FastSpring before delivering the order.', 'woocommerce-fastspring-gateway' ),
				$reference,
				$check['detail']
			);
			if ( $order->is_paid() ) {
				$order->add_order_note( $note );
			} else {
				$order->update_status( 'on-hold', $note );
			}
			$this->logger->warning( 'FastSpring payment does not match the order; order put on hold.', array( 'order' => $order->get_id(), 'fs_order' => $fs_id, 'detail' => $check['detail'] ) );
			$result = self::HELD;
		}

		// A return that overtook this payment can be applied now.
		$this->refunds->apply_deferred( $order );

		return $result;
	}

	/**
	 * FastSpring order id; webhooks and the API carry it as both "id" and "order".
	 *
	 * @param array<mixed> $fs_order FastSpring order.
	 */
	public static function fastspring_id( array $fs_order ): string {
		$id = Arr::string( $fs_order, 'id' );
		return '' !== $id ? $id : Arr::string( $fs_order, 'order' );
	}

	/**
	 * Compares the charge with the order.
	 *
	 * FastSpring's total includes the tax it added. When the shop charges net prices,
	 * total minus tax equals the WooCommerce order total; when it charges gross prices,
	 * the total itself does. Either is accepted. A charge in another currency is only
	 * accepted when it matches the converted price FastSpring quoted for the session.
	 *
	 * @param WC_Order     $order    WooCommerce order.
	 * @param array<mixed> $fs_order FastSpring order.
	 * @return array{matches: bool, currency: string, total: int, tax: int, detail: string}
	 */
	private function check_amount( WC_Order $order, array $fs_order ): array {
		$store_currency = strtoupper( $order->get_currency() );
		$currency       = strtoupper( Arr::string( $fs_order, 'currency' ) );
		$currency       = '' !== $currency ? $currency : $store_currency;
		$decimals       = Money::decimals( $currency );
		$total_number   = Arr::number( $fs_order, 'total' );
		$total          = Money::to_minor( $total_number ?? 0.0, $decimals );
		$tax            = Money::to_minor( Arr::number( $fs_order, 'tax' ) ?? 0.0, $decimals );

		$result = array(
			'matches'  => false,
			'currency' => $currency,
			'total'    => $total,
			'tax'      => $tax,
			'detail'   => '',
		);

		if ( null === $total_number ) {
			$result['detail'] = __( 'FastSpring did not report an order total', 'woocommerce-fastspring-gateway' );
			return $result;
		}

		if ( $currency === $store_currency ) {
			$expected_net   = Money::to_minor( (float) $order->get_total() - (float) $order->get_total_tax(), $decimals );
			$expected_gross = $expected_net;
		} else {
			$quote = OrderMeta::map( $order, OrderMeta::QUOTE );
			if ( strtoupper( is_string( $quote['currency'] ?? null ) ? $quote['currency'] : '' ) !== $currency ) {
				$result['detail'] = sprintf(
					/* translators: 1: currency charged, 2: store currency. */
					__( 'FastSpring charged in %1$s, but the order is in %2$s and no %1$s price was quoted for it', 'woocommerce-fastspring-gateway' ),
					$currency,
					$store_currency
				);
				return $result;
			}
			$expected_net   = is_int( $quote['net'] ?? null ) ? $quote['net'] : -1;
			$expected_gross = is_int( $quote['gross'] ?? null ) ? $quote['gross'] : -1;
		}

		$result['matches'] = abs( ( $total - $tax ) - $expected_net ) <= self::TOLERANCE
			|| abs( $total - $expected_gross ) <= self::TOLERANCE;

		$result['detail'] = sprintf(
			/* translators: 1: expected amount, 2: currency, 3: amount charged, 4: tax amount. */
			__( 'expected %1$s %2$s before tax, FastSpring charged %3$s %2$s including %4$s tax', 'woocommerce-fastspring-gateway' ),
			Money::format( max( 0, $expected_net ), $decimals ),
			$currency,
			Money::format( $total, $decimals ),
			Money::format( $tax, $decimals )
		);
		return $result;
	}

	/**
	 * A second FastSpring order for an order that is already paid, such as a shopper
	 * paying in two browser tabs. The money has to go back through FastSpring.
	 *
	 * @param WC_Order     $order     WooCommerce order.
	 * @param string       $fs_id     The second FastSpring order id.
	 * @param string       $reference Its reference.
	 * @param array<mixed> $fs_order  The second FastSpring order.
	 * @param string       $recorded  FastSpring order id that paid the order.
	 */
	private function record_duplicate( WC_Order $order, string $fs_id, string $reference, array $fs_order, string $recorded ): string {
		$duplicates = OrderMeta::map( $order, OrderMeta::DUPLICATE_ORDERS );
		if ( isset( $duplicates[ $fs_id ] ) ) {
			return self::DUPLICATE;
		}

		$duplicates[ $fs_id ] = $reference;
		$order->update_meta_data( OrderMeta::DUPLICATE_ORDERS, $duplicates );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: FastSpring order reference, 2: total, 3: currency code, 4: FastSpring reference of the first payment. */
				__( 'FastSpring order %1$s (%2$s %3$s) is a second payment for this order, which FastSpring order %4$s already paid. Refund %1$s in FastSpring.', 'woocommerce-fastspring-gateway' ),
				$reference,
				Arr::string( $fs_order, 'total' ),
				Arr::string( $fs_order, 'currency' ),
				OrderMeta::text( $order, OrderMeta::FS_REFERENCE )
			)
		);
		$this->logger->warning( 'Second FastSpring payment for an order.', array( 'order' => $order->get_id(), 'fs_order' => $fs_id, 'first' => $recorded ) );

		return self::DUPLICATE;
	}

	private static function source_label( string $source ): string {
		return 'api' === $source
			? __( 'FastSpring API lookup', 'woocommerce-fastspring-gateway' )
			: __( 'webhook', 'woocommerce-fastspring-gateway' );
	}
}
