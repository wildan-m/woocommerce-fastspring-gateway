<?php
/**
 * FastSpring API over the WordPress HTTP API.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\FastSpring;

use Kernfield\FastSpringGateway\Logger;
use Kernfield\FastSpringGateway\Plugin;
use Kernfield\FastSpringGateway\Support\Arr;

defined( 'ABSPATH' ) || exit;

/**
 * The two calls the gateway makes: create a checkout session, and read an order back
 * when a webhook went missing.
 *
 * FastSpring authenticates with HTTP Basic credentials from Developer Tools > APIs >
 * API Credentials, requires a User-Agent that identifies the integration, and takes
 * and returns JSON on https://api.fastspring.com.
 */
final class ApiClient {

	public const BASE_URL = 'https://api.fastspring.com';

	public function __construct(
		private string $username,
		private string $password,
		private Logger $logger
	) {}

	/**
	 * Creates a checkout session (POST /v2/checkouts/{checkoutPath}/sessions).
	 *
	 * @param string               $checkout_path Such as "kernfield/popup-kernfield".
	 * @param array<string, mixed> $payload       CreateSessionRequest body.
	 * @return array<mixed> The session, including its "id".
	 * @throws ApiException When FastSpring refuses the request or cannot be reached.
	 */
	public function create_session( string $checkout_path, array $payload ): array {
		$segments = array_map( 'rawurlencode', explode( '/', $checkout_path ) );
		$response = $this->request( 'POST', '/v2/checkouts/' . implode( '/', $segments ) . '/sessions', $payload, 20 );

		if ( '' === Arr::string( $response, 'id' ) ) {
			throw new ApiException( 'FastSpring returned a session without an id.' );
		}
		return $response;
	}

	/**
	 * Reads one order (GET /orders/{order_id}).
	 *
	 * @param string $order_id FastSpring order id (not the buyer-facing reference).
	 * @return array<mixed>|null The order, or null when FastSpring has no such order.
	 * @throws ApiException When FastSpring refuses the request or cannot be reached.
	 */
	public function get_order( string $order_id ): ?array {
		try {
			$response = $this->request( 'GET', '/orders/' . rawurlencode( $order_id ), null, 15 );
		} catch ( ApiException $e ) {
			// An unknown id is answered with HTTP 400 and an "orders" list whose entry has
			// result "error" and error.order "Not found".
			if ( 404 === $e->status || ( 400 === $e->status && self::is_order_error( $e->body ) ) ) {
				return null;
			}
			throw $e;
		}

		// A lookup by several ids answers with an "orders" list; one entry per id, each
		// with result "success" or "error".
		if ( isset( $response['orders'] ) && is_array( $response['orders'] ) ) {
			foreach ( $response['orders'] as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				if ( 'error' === Arr::string( $entry, 'result' ) ) {
					return null;
				}
				return $entry;
			}
			return null;
		}

		if ( 'error' === Arr::string( $response, 'result' ) || ( '' === Arr::string( $response, 'id' ) && '' === Arr::string( $response, 'order' ) ) ) {
			return null;
		}
		return $response;
	}

	/**
	 * Whether a body is the per-order error list of GET /orders.
	 *
	 * @param array<mixed> $body Decoded body.
	 */
	private static function is_order_error( array $body ): bool {
		foreach ( Arr::list_of_arrays( $body, 'orders' ) as $entry ) {
			if ( 'error' === Arr::string( $entry, 'result' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string                    $method  HTTP method.
	 * @param string                    $path    Path below the API root.
	 * @param array<string, mixed>|null $body    JSON body, if any.
	 * @param int                       $timeout Seconds; a shopper is waiting on session calls.
	 * @return array<mixed>
	 * @throws ApiException On a transport error, a non-2xx status or a body that is not JSON.
	 */
	private function request( string $method, string $path, ?array $body, int $timeout ): array {
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic credentials.
				'Authorization' => 'Basic ' . base64_encode( $this->username . ':' . $this->password ),
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'User-Agent'    => self::user_agent(),
			),
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}

		$started  = microtime( true );
		$response = wp_remote_request( self::BASE_URL . $path, $args );

		if ( is_wp_error( $response ) ) {
			$this->logger->warning( 'FastSpring API request failed.', array( 'method' => $method, 'path' => $path, 'error' => $response->get_error_message() ) );
			throw new ApiException( $response->get_error_message() );
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );

		$this->logger->debug(
			'FastSpring API response.',
			array(
				'method' => $method,
				'path'   => $path,
				'status' => $status,
				'ms'     => (int) round( ( microtime( true ) - $started ) * 1000 ),
			)
		);

		if ( $status < 200 || $status >= 300 ) {
			$message = is_array( $decoded ) ? self::error_message( $decoded ) : '';
			$this->logger->warning( 'FastSpring API refused a request.', array( 'method' => $method, 'path' => $path, 'status' => $status, 'message' => $message ) );
			throw new ApiException( '' !== $message ? $message : sprintf( 'FastSpring answered HTTP %d.', $status ), $status, is_array( $decoded ) ? $decoded : array() );
		}

		if ( ! is_array( $decoded ) ) {
			throw new ApiException( 'FastSpring returned a response that is not JSON.', $status );
		}
		return $decoded;
	}

	/**
	 * Readable summary of a FastSpring error body (ErrorResponse: message plus
	 * field-level errors).
	 *
	 * @param array<mixed> $body Decoded error response.
	 */
	private static function error_message( array $body ): string {
		$parts = array();
		if ( '' !== Arr::string( $body, 'message' ) ) {
			$parts[] = Arr::string( $body, 'message' );
		}
		foreach ( Arr::list_of_arrays( $body, 'errors' ) as $error ) {
			$field   = Arr::string( $error, 'field' );
			$text    = Arr::string( $error, 'message' );
			$parts[] = '' !== $field ? $field . ': ' . $text : $text;
		}
		foreach ( Arr::list_of_arrays( $body, 'orders' ) as $entry ) {
			foreach ( Arr::array( $entry, 'error' ) as $text ) {
				$parts[] = is_scalar( $text ) ? (string) $text : '';
			}
		}
		return implode( ' ', array_filter( $parts ) );
	}

	/**
	 * FastSpring rejects requests without a User-Agent that names the integration.
	 */
	public static function user_agent(): string {
		global $wp_version;
		$wc_version = defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : 'unknown';
		return sprintf(
			'FastSpringGatewayForWooCommerce/%s (WordPress/%s; WooCommerce/%s; +%s)',
			Plugin::VERSION,
			is_string( $wp_version ) ? $wp_version : 'unknown',
			$wc_version,
			home_url( '/' )
		);
	}
}
