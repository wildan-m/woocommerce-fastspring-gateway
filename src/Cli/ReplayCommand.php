<?php
/**
 * WP-CLI: replay a webhook file against this site.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Cli;

use Kernfield\FastSpringGateway\Plugin;
use Kernfield\FastSpringGateway\Rest\WebhookController;
use Kernfield\FastSpringGateway\Webhook\SignatureVerifier;
use WC_Order;
use WP_CLI;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Signs a webhook JSON file with the configured secret and posts it to this site's
 * webhook endpoint, exactly as FastSpring would. Used to test the endpoint locally
 * and to re-run a delivery copied from the FastSpring webhook log.
 */
final class ReplayCommand {

	/**
	 * Signs a FastSpring webhook file and posts it to the webhook endpoint.
	 *
	 * The file holds a webhook body: {"events": [...]}. These placeholders are
	 * replaced before signing: {{order_id}} and {{order_key}} with the order given by
	 * --order, and {{item_1}}, {{item_2}}, ... with the ids of its line items.
	 *
	 * Typical use: wp fsg replay tests/fixtures/order-completed.json --order=123
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the webhook JSON file.
	 *
	 * [--order=<id>]
	 * : WooCommerce order to fill the placeholders from.
	 *
	 * [--fresh-ids]
	 * : Give each event a new id, like a manual resend from the FastSpring app.
	 *
	 * [--endpoint=<url>]
	 * : Post to this URL instead of the site's own webhook URL.
	 *
	 * [--in-process]
	 * : Dispatch inside this process instead of over HTTP.
	 *
	 * [--print]
	 * : Print the signed body and signature header instead of sending them.
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function replay( array $args, array $assoc_args ): void {
		$file = $args[0] ?? '';
		if ( '' === $file || ! is_readable( $file ) ) {
			WP_CLI::error( sprintf( 'Cannot read %s.', $file ) );
		}
		$secret = Plugin::settings()->webhook_secret();
		if ( '' === $secret ) {
			WP_CLI::error( 'Set the webhook HMAC secret in the gateway settings first.' );
		}

		$body = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

		if ( isset( $assoc_args['order'] ) ) {
			$order = wc_get_order( absint( $assoc_args['order'] ) );
			if ( ! $order instanceof WC_Order ) {
				WP_CLI::error( sprintf( 'Order %s not found.', $assoc_args['order'] ) );
				return;
			}
			$body = self::fill( $body, $order );
		}

		$payload = json_decode( $body, true );
		$events  = is_array( $payload ) ? ( $payload['events'] ?? null ) : null;
		if ( ! is_array( $payload ) || ! is_array( $events ) ) {
			WP_CLI::error( 'The file is not a webhook body with an "events" list.' );
			return;
		}
		if ( isset( $assoc_args['fresh-ids'] ) ) {
			foreach ( $events as $index => $event ) {
				if ( is_array( $event ) ) {
					$event['id']      = 'replay-' . wp_generate_password( 20, false );
					$events[ $index ] = $event;
				}
			}
			$payload['events'] = $events;
			$body              = (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		}

		$signature = SignatureVerifier::sign( $body, $secret );

		if ( isset( $assoc_args['print'] ) ) {
			WP_CLI::line( SignatureVerifier::HEADER . ': ' . $signature );
			WP_CLI::line( $body );
			return;
		}

		if ( isset( $assoc_args['in-process'] ) ) {
			$request = new WP_REST_Request( 'POST', '/' . Plugin::REST_NAMESPACE . WebhookController::ROUTE );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_header( SignatureVerifier::HEADER, $signature );
			$request->set_body( $body );
			$response = rest_do_request( $request );
			$data     = $response->get_data();
			self::report( $response->get_status(), is_string( $data ) ? $data : (string) wp_json_encode( $data ) );
			return;
		}

		// Not --url: WP-CLI reserves that name for the site to load.
		$url      = $assoc_args['endpoint'] ?? rest_url( Plugin::REST_NAMESPACE . WebhookController::ROUTE );
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 30,
				'headers' => array(
					'Content-Type'            => 'application/json',
					SignatureVerifier::HEADER => $signature,
				),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			WP_CLI::error( $response->get_error_message() );
			return;
		}
		self::report( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Prints the endpoint's answer. Anything but 200 (every event processed) fails the
	 * command, so a script replaying deliveries can tell.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Response body.
	 */
	private static function report( int $status, string $body ): void {
		WP_CLI::line( $body );
		if ( 200 === $status ) {
			WP_CLI::success( sprintf( 'HTTP %d', $status ) );
			return;
		}
		WP_CLI::error( sprintf( 'HTTP %d', $status ) );
	}

	/**
	 * Replaces the placeholders with values from an order.
	 *
	 * @param string   $body  File contents.
	 * @param WC_Order $order Order.
	 */
	public static function fill( string $body, WC_Order $order ): string {
		$replace = array(
			'{{order_id}}'  => (string) $order->get_id(),
			'{{order_key}}' => $order->get_order_key(),
		);
		$position = 0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			++$position;
			$replace[ '{{item_' . $position . '}}' ] = (string) $item->get_id();
		}
		return strtr( $body, $replace );
	}
}
