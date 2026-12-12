<?php
/**
 * Mirrors FastSpring returns as WooCommerce refunds.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Orders;

use Kernfield\FastSpringGateway\Logger;
use Kernfield\FastSpringGateway\Support\Arr;
use Kernfield\FastSpringGateway\Support\Money;
use RuntimeException;
use Throwable;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

/**
 * FastSpring is the merchant of record, so refunds are issued there (by the merchant
 * or by FastSpring support) and reported with return.created. Each return becomes one
 * WooCommerce refund, recorded once per FastSpring return id however often the event
 * is delivered.
 *
 * FastSpring amounts include FastSpring's tax and may be in a converted currency,
 * while the WooCommerce order total is the pre-tax price in the store currency. The
 * refund is therefore the same share of the WooCommerce total as the return is of
 * the FastSpring total, worked out on running totals so that several partial returns
 * never drift by a rounding cent, and a return that completes the FastSpring refund
 * refunds whatever is left in WooCommerce.
 */
final class RefundRecorder {

	public const REFUNDED          = 'refunded';
	public const DEFERRED          = 'deferred';
	public const ALREADY_RECORDED  = 'already_recorded';
	public const NOTHING_TO_REFUND = 'nothing_to_refund';
	public const DUPLICATE_ORDER   = 'duplicate_order';
	public const NOT_THIS_ORDER    = 'not_this_order';
	public const NEEDS_REVIEW      = 'needs_review';

	private DownloadAccess $downloads;

	public function __construct( private Logger $logger, ?DownloadAccess $downloads = null ) {
		$this->downloads = $downloads ?? new WcDownloadAccess();
	}

	/**
	 * Records a return on its WooCommerce order.
	 *
	 * @param WC_Order     $order     WooCommerce order the return belongs to.
	 * @param array<mixed> $fs_return return.created data.
	 * @return string One of the class constants.
	 * @throws RuntimeException When WooCommerce refuses the refund; the event is then retried.
	 */
	public function record( WC_Order $order, array $fs_return ): string {
		$return_id = Arr::string( $fs_return, 'return' );
		if ( '' === $return_id ) {
			throw new RuntimeException( 'The return has no id.' );
		}

		$paid_by = OrderMeta::text( $order, OrderMeta::FS_ORDER_ID );
		if ( '' === $paid_by ) {
			// The return overtook the payment it refunds. Keep it until the payment is
			// recorded; acknowledging it now spares FastSpring days of retries.
			return $this->defer( $order, $return_id, $fs_return );
		}

		$refunds = OrderMeta::map( $order, OrderMeta::REFUNDS );
		if ( isset( $refunds[ $return_id ] ) || $this->has_refund_for( $order, $return_id ) ) {
			return self::ALREADY_RECORDED;
		}

		$label     = 'CHARGEBACK' === strtoupper( Arr::string( $fs_return, 'type' ) ) ? __( 'chargeback', 'woocommerce-fastspring-gateway' ) : __( 'return', 'woocommerce-fastspring-gateway' );
		$reference = Arr::string( $fs_return, 'reference' );
		$reference = '' !== $reference ? $reference : $return_id;
		$original  = Arr::string( $fs_return, 'original.id' );
		$original  = '' !== $original ? $original : Arr::string( $fs_return, 'original.order' );

		if ( '' !== $original && $original !== $paid_by ) {
			return $this->record_foreign( $order, $return_id, $reference, $label, $original, $fs_return );
		}

		$currency        = OrderMeta::text( $order, OrderMeta::FS_CURRENCY );
		$return_currency = strtoupper( Arr::string( $fs_return, 'currency' ) );
		if ( '' !== $return_currency && '' !== $currency && $return_currency !== $currency ) {
			return $this->needs_review(
				$order,
				sprintf(
					/* translators: 1: "return" or "chargeback", 2: FastSpring reference, 3: return currency, 4: payment currency. */
					__( 'FastSpring %1$s %2$s is in %3$s but the payment was in %4$s, so no WooCommerce refund was created. Record the refund by hand.', 'woocommerce-fastspring-gateway' ),
					$label,
					$reference,
					$return_currency,
					$currency
				)
			);
		}

		$currency    = '' !== $currency ? $currency : $return_currency;
		$fs_decimals = Money::decimals( $currency );
		$fs_total    = Money::to_minor( OrderMeta::text( $order, OrderMeta::FS_TOTAL ), $fs_decimals );
		if ( $fs_total <= 0 ) {
			$fs_total = Money::to_minor( Arr::number( $fs_return, 'original.total' ) ?? 0.0, $fs_decimals );
		}
		$fs_amount = Money::to_minor( Arr::number( $fs_return, 'totalReturn' ) ?? 0.0, $fs_decimals );
		$fs_tax    = Money::to_minor( Arr::number( $fs_return, 'tax' ) ?? 0.0, $fs_decimals );

		if ( $fs_total <= 0 ) {
			return $this->needs_review(
				$order,
				/* translators: 1: "return" or "chargeback", 2: FastSpring reference. */
				sprintf( __( 'FastSpring %1$s %2$s could not be matched to the payment total, so no WooCommerce refund was created. Record the refund by hand.', 'woocommerce-fastspring-gateway' ), $label, $reference )
			);
		}

		$wc_decimals = Money::decimals( $order->get_currency() );
		$wc_amount   = $this->wc_amount( $order, $refunds, $fs_amount, $fs_total, $wc_decimals );
		$fs_text     = sprintf( '%s %s', Money::format( $fs_amount, $fs_decimals ), $currency );

		if ( $wc_amount <= 0 ) {
			$refunds[ $return_id ] = array(
				'fs'        => $fs_amount,
				'wc'        => 0,
				'refund_id' => 0,
			);
			$order->update_meta_data( OrderMeta::REFUNDS, $refunds );
			$order->save();
			$order->add_order_note(
				/* translators: 1: "return" or "chargeback", 2: FastSpring reference, 3: amount and currency. */
				sprintf( __( 'FastSpring %1$s %2$s (%3$s) recorded. Nothing is left to refund in WooCommerce.', 'woocommerce-fastspring-gateway' ), $label, $reference, $fs_text )
			);
			return self::NOTHING_TO_REFUND;
		}

		$reason = Arr::string( $fs_return, 'reason' );
		$lines  = $this->line_items( $order, $fs_return, $wc_amount, $wc_decimals );
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => Money::format( $wc_amount, $wc_decimals ),
				/* translators: 1: "return" or "chargeback", 2: FastSpring reference. */
				'reason'         => sprintf( __( 'FastSpring %1$s %2$s', 'woocommerce-fastspring-gateway' ), $label, $reference ) . ( '' !== $reason ? ': ' . $reason : '' ),
				'line_items'     => $lines,
				// FastSpring has already paid the buyer back; WooCommerce only records it.
				'refund_payment' => false,
				'restock_items'  => false,
			)
		);
		if ( is_wp_error( $refund ) ) {
			throw new RuntimeException( 'WooCommerce refused the refund: ' . $refund->get_error_message() );
		}
		$refund->update_meta_data( OrderMeta::REFUND_RETURN_ID, $return_id );
		$refund->save();
		$this->revoke_variation_downloads( $order, $lines );

		// wc_create_refund() saved its own copy of the order (its status may now be
		// "refunded"), so continue on a fresh copy rather than overwrite it.
		$fresh = wc_get_order( $order->get_id() );
		$fresh = $fresh instanceof WC_Order ? $fresh : $order;

		$refunds[ $return_id ] = array(
			'fs'        => $fs_amount,
			'wc'        => $wc_amount,
			'refund_id' => $refund->get_id(),
		);
		$fresh->update_meta_data( OrderMeta::REFUNDS, $refunds );
		$fresh->save();
		$fresh->add_order_note(
			sprintf(
				/* translators: 1: "return" or "chargeback", 2: FastSpring reference, 3: amount and currency, 4: tax amount, 5: WooCommerce refund amount. */
				__( 'FastSpring %1$s %2$s recorded: FastSpring refunded %3$s including %4$s tax; WooCommerce refund of %5$s created.', 'woocommerce-fastspring-gateway' ),
				$label,
				$reference,
				$fs_text,
				Money::format( $fs_tax, $fs_decimals ),
				Money::format( $wc_amount, $wc_decimals ) . ' ' . $order->get_currency()
			)
		);
		$this->logger->info( 'Recorded a FastSpring return.', array( 'order' => $order->get_id(), 'return' => $return_id, 'refund' => $refund->get_id() ) );

		return self::REFUNDED;
	}

	/**
	 * Applies returns that arrived before the payment.
	 *
	 * @param WC_Order $order Order whose payment was just recorded.
	 */
	public function apply_deferred( WC_Order $order ): void {
		$deferred = OrderMeta::map( $order, OrderMeta::DEFERRED_RETURNS );
		if ( array() === $deferred ) {
			return;
		}
		$order->delete_meta_data( OrderMeta::DEFERRED_RETURNS );
		$order->save();

		$failed = array();
		foreach ( $deferred as $return_id => $fs_return ) {
			if ( ! is_array( $fs_return ) ) {
				continue;
			}
			$fresh = wc_get_order( $order->get_id() );
			if ( ! $fresh instanceof WC_Order ) {
				return;
			}
			try {
				$this->record( $fresh, $fs_return );
			} catch ( Throwable $e ) {
				$failed[ $return_id ] = $fs_return;
				$this->logger->error( 'A deferred FastSpring return could not be recorded.', array( 'order' => $order->get_id(), 'return' => $return_id, 'error' => $e->getMessage() ) );
			}
		}

		if ( array() !== $failed ) {
			$fresh = wc_get_order( $order->get_id() );
			if ( $fresh instanceof WC_Order ) {
				$fresh->update_meta_data( OrderMeta::DEFERRED_RETURNS, $failed );
				$fresh->save();
				$fresh->add_order_note( __( 'A FastSpring return could not be recorded yet; see the FastSpring gateway log. It will be tried again with "Check with FastSpring".', 'woocommerce-fastspring-gateway' ) );
			}
		}
	}

	/**
	 * Keeps a return until the payment it refunds is recorded.
	 *
	 * @param WC_Order     $order     WooCommerce order.
	 * @param string       $return_id FastSpring return id.
	 * @param array<mixed> $fs_return return.created data.
	 */
	private function defer( WC_Order $order, string $return_id, array $fs_return ): string {
		$deferred = OrderMeta::map( $order, OrderMeta::DEFERRED_RETURNS );
		if ( ! isset( $deferred[ $return_id ] ) ) {
			$deferred[ $return_id ] = self::slim( $fs_return );
			$order->update_meta_data( OrderMeta::DEFERRED_RETURNS, $deferred );
			$order->save();
			$order->add_order_note(
				/* translators: %s: FastSpring return reference. */
				sprintf( __( 'FastSpring return %s arrived before the payment was recorded. It will be applied when the payment is recorded.', 'woocommerce-fastspring-gateway' ), Arr::string( $fs_return, 'reference' ) )
			);
		}
		return self::DEFERRED;
	}

	/**
	 * A return of a FastSpring order other than the one that paid this order.
	 *
	 * @param WC_Order     $order     WooCommerce order.
	 * @param string       $return_id FastSpring return id.
	 * @param string       $reference Return reference.
	 * @param string       $label     "return" or "chargeback".
	 * @param string       $original  FastSpring order the return refunds.
	 * @param array<mixed> $fs_return return.created data.
	 */
	private function record_foreign( WC_Order $order, string $return_id, string $reference, string $label, string $original, array $fs_return ): string {
		$duplicates = OrderMeta::map( $order, OrderMeta::DUPLICATE_ORDERS );
		if ( ! isset( $duplicates[ $original ] ) ) {
			$this->logger->warning( 'FastSpring return refers to an order that did not pay this order.', array( 'order' => $order->get_id(), 'return' => $return_id, 'original' => $original ) );
			return self::NOT_THIS_ORDER;
		}

		// Refunding a second payment settles it; the WooCommerce order stays paid.
		$refunds               = OrderMeta::map( $order, OrderMeta::REFUNDS );
		$refunds[ $return_id ] = array(
			'fs'        => Money::to_minor( Arr::number( $fs_return, 'totalReturn' ) ?? 0.0, Money::decimals( Arr::string( $fs_return, 'currency' ) ) ),
			'wc'        => 0,
			'refund_id' => 0,
			'original'  => $original,
		);
		$order->update_meta_data( OrderMeta::REFUNDS, $refunds );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: 1: "return" or "chargeback", 2: FastSpring reference, 3: FastSpring reference of the second payment. */
				__( 'FastSpring %1$s %2$s refunded the second payment %3$s. The order itself stays paid, so no WooCommerce refund was created.', 'woocommerce-fastspring-gateway' ),
				$label,
				$reference,
				is_string( $duplicates[ $original ] ) && '' !== $duplicates[ $original ] ? $duplicates[ $original ] : $original
			)
		);
		return self::DUPLICATE_ORDER;
	}

	/**
	 * @param WC_Order $order   WooCommerce order.
	 * @param string   $message Order note.
	 */
	private function needs_review( WC_Order $order, string $message ): string {
		$order->add_order_note( $message );
		$this->logger->warning( $message, array( 'order' => $order->get_id() ) );
		return self::NEEDS_REVIEW;
	}

	/**
	 * WooCommerce amount for a return, in minor units.
	 *
	 * @param WC_Order             $order       WooCommerce order.
	 * @param array<string, mixed> $refunds     Returns already recorded.
	 * @param int                  $fs_amount   This return, FastSpring minor units.
	 * @param int                  $fs_total    The FastSpring payment, FastSpring minor units.
	 * @param int                  $wc_decimals Store currency decimals.
	 */
	private function wc_amount( WC_Order $order, array $refunds, int $fs_amount, int $fs_total, int $wc_decimals ): int {
		$fs_before = 0;
		$wc_before = 0;
		foreach ( $refunds as $entry ) {
			if ( ! is_array( $entry ) || isset( $entry['original'] ) ) {
				continue;
			}
			$fs_before += is_int( $entry['fs'] ?? null ) ? $entry['fs'] : 0;
			$wc_before += is_int( $entry['wc'] ?? null ) ? $entry['wc'] : 0;
		}

		$remaining = Money::to_minor( (float) $order->get_remaining_refund_amount(), $wc_decimals );
		$fs_after  = $fs_before + $fs_amount;

		if ( $fs_after >= $fs_total - 1 ) {
			return max( 0, $remaining );
		}

		$wc_total  = Money::to_minor( (float) $order->get_total(), $wc_decimals );
		$wc_target = (int) round( $fs_after * $wc_total / $fs_total );
		return max( 0, min( $wc_target - $wc_before, $remaining ) );
	}

	/**
	 * Refund lines for items FastSpring refunded in full. Listing an item makes
	 * WooCommerce revoke its download permissions, which is right only for a full
	 * refund of that item.
	 *
	 * @param WC_Order     $order       WooCommerce order.
	 * @param array<mixed> $fs_return   return.created data.
	 * @param int          $wc_amount   Refund amount, minor units.
	 * @param int          $wc_decimals Store currency decimals.
	 * @return array<int, array{qty: int, refund_total: string}>
	 */
	private function line_items( WC_Order $order, array $fs_return, int $wc_amount, int $wc_decimals ): array {
		$order_items = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$order_items[ $item->get_id() ] = $item;
		}

		$lines     = array();
		$allocated = 0;
		foreach ( Arr::list_of_arrays( $fs_return, 'items' ) as $fs_item ) {
			if ( 'full refund' !== strtolower( Arr::string( $fs_item, 'refundType' ) ) ) {
				continue;
			}
			$item_id = Arr::string( $fs_item, 'attributes.wc_item_id' );
			$item_id = ctype_digit( $item_id ) ? (int) $item_id : 0;
			if ( ! isset( $order_items[ $item_id ] ) || isset( $lines[ $item_id ] ) ) {
				continue;
			}

			$item = $order_items[ $item_id ];
			$qty  = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item_id );
			if ( $qty <= 0 ) {
				continue;
			}
			$left  = Money::to_minor( self::item_total( $item ) - (float) $order->get_total_refunded_for_item( $item_id ), $wc_decimals );
			$total = max( 0, min( $left, $wc_amount - $allocated ) );

			$allocated        += $total;
			$lines[ $item_id ] = array(
				'qty'          => $qty,
				'refund_total' => Money::format( $total, $wc_decimals ),
			);
		}
		return $lines;
	}

	/**
	 * wc_create_refund() removes the download access of refunded lines by looking the
	 * permissions up under the line's parent product id. Permissions for a variation
	 * (such as a desktop or web licence) are stored under the variation id, so they
	 * survive the refund unless they are removed here.
	 *
	 * @param WC_Order                $order Order.
	 * @param array<int, array<mixed>> $lines Refunded lines by item id.
	 */
	private function revoke_variation_downloads( WC_Order $order, array $lines ): void {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( isset( $lines[ $item->get_id() ] ) && $item instanceof WC_Order_Item_Product && $item->get_variation_id() > 0 ) {
				$this->downloads->revoke( $order->get_id(), $item->get_variation_id() );
			}
		}
	}

	/**
	 * Whether a WooCommerce refund already carries this return id. Covers a request
	 * that created the refund but died before the order meta was saved.
	 *
	 * @param WC_Order $order     WooCommerce order.
	 * @param string   $return_id FastSpring return id.
	 */
	private function has_refund_for( WC_Order $order, string $return_id ): bool {
		foreach ( $order->get_refunds() as $refund ) {
			if ( $refund->get_meta( OrderMeta::REFUND_RETURN_ID ) === $return_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param WC_Order_Item $item Order item.
	 */
	private static function item_total( WC_Order_Item $item ): float {
		return is_callable( array( $item, 'get_total' ) ) ? (float) $item->get_total() : 0.0;
	}

	/**
	 * The parts of a return needed to apply it later, without the buyer's details.
	 *
	 * @param array<mixed> $fs_return return.created data.
	 * @return array<string, mixed>
	 */
	private static function slim( array $fs_return ): array {
		$items = array();
		foreach ( Arr::list_of_arrays( $fs_return, 'items' ) as $item ) {
			$items[] = array(
				'quantity'   => Arr::number( $item, 'quantity' ),
				'refundType' => Arr::string( $item, 'refundType' ),
				'attributes' => array( 'wc_item_id' => Arr::string( $item, 'attributes.wc_item_id' ) ),
			);
		}
		return array(
			'return'      => Arr::string( $fs_return, 'return' ),
			'reference'   => Arr::string( $fs_return, 'reference' ),
			'type'        => Arr::string( $fs_return, 'type' ),
			'reason'      => Arr::string( $fs_return, 'reason' ),
			'currency'    => Arr::string( $fs_return, 'currency' ),
			'totalReturn' => Arr::number( $fs_return, 'totalReturn' ),
			'tax'         => Arr::number( $fs_return, 'tax' ),
			'live'        => Arr::bool( $fs_return, 'live' ),
			'original'    => array(
				'id'       => Arr::string( $fs_return, 'original.id' ),
				'order'    => Arr::string( $fs_return, 'original.order' ),
				'currency' => Arr::string( $fs_return, 'original.currency' ),
				'total'    => Arr::number( $fs_return, 'original.total' ),
			),
			'items'       => $items,
		);
	}
}
