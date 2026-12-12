<?php
/**
 * The endpoint FastSpring posts webhooks to.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Rest;

use Kernfield\FastSpringGateway\Logger;
use Kernfield\FastSpringGateway\Plugin;
use Kernfield\FastSpringGateway\Webhook\EventProcessor;
use Kernfield\FastSpringGateway\Webhook\SignatureVerifier;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/wc-fastspring/v1/webhook
 *
 * The route is public because FastSpring cannot log in; the HMAC signature over the
 * raw body is what authenticates the request. The status code tells FastSpring what
 * to do next:
 *
 * - 200: every event is done (handled now, handled before, or nothing to do).
 * - 202: only the event ids listed in the plain-text body, one per line, are done;
 *   FastSpring delivers the rest again.
 * - 401, 400, 503, 500: nothing is done; FastSpring retries the delivery for up to
 *   seven days.
 */
final class WebhookController {

	public const ROUTE = '/webhook';

	/**
	 * @param string                 $secret    Webhook HMAC secret; empty when not configured.
	 * @param callable(): EventProcessor $processor Builds the processor once the request is authenticated.
	 * @param Logger                 $logger    Logger.
	 */
	public function __construct(
		private string $secret,
		private $processor,
		private Logger $logger
	) {}

	public static function register(): void {
		register_rest_route(
			Plugin::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static fn ( WP_REST_Request $request ): WP_REST_Response => Plugin::webhook_controller()->handle( $request ),
				// Authenticated by the HMAC signature inside the callback.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Incoming webhook.
	 */
	public function handle( WP_REST_Request $request ): WP_REST_Response {
		if ( '' === $this->secret ) {
			$this->logger->error( 'A webhook arrived but no webhook HMAC secret is configured; FastSpring will retry it.' );
			return new WP_REST_Response( array( 'error' => 'not_configured' ), 503 );
		}

		$body      = $request->get_body() ?? '';
		$signature = (string) $request->get_header( 'x-fs-signature' );
		if ( ! SignatureVerifier::verify( $body, $signature, $this->secret ) ) {
			$this->logger->warning( 'Refused a webhook with a missing or invalid signature.', array( 'has_signature' => '' !== $signature ) );
			return new WP_REST_Response( array( 'error' => 'invalid_signature' ), 401 );
		}

		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) || ! isset( $payload['events'] ) || ! is_array( $payload['events'] ) ) {
			$this->logger->warning( 'Refused a signed webhook without an events list.' );
			return new WP_REST_Response( array( 'error' => 'invalid_payload' ), 400 );
		}

		$events = array_values( array_filter( $payload['events'], 'is_array' ) );
		if ( array() === $events ) {
			return new WP_REST_Response( array( 'processed' => 0 ), 200 );
		}

		$results      = ( $this->processor )()->process( $events );
		$acknowledged = array();
		$pending      = 0;
		foreach ( $results as $result ) {
			if ( ! $result->acknowledged ) {
				++$pending;
			} elseif ( '' !== $result->event_id ) {
				// Ids go back one per line, so no id may contain a line break.
				$acknowledged[] = str_replace( array( "\r", "\n" ), '', $result->event_id );
			}
		}

		if ( 0 === $pending ) {
			return new WP_REST_Response( array( 'processed' => count( $results ) ), 200 );
		}
		if ( array() === $acknowledged ) {
			return new WP_REST_Response( array( 'error' => 'retry_later' ), 500 );
		}

		$response = new WP_REST_Response( implode( "\n", $acknowledged ), 202 );
		$response->header( 'Content-Type', 'text/plain; charset=utf-8' );
		return $response;
	}

	/**
	 * Sends a 202 body as plain text. The REST server would JSON-encode the string,
	 * wrapping it in quotes that FastSpring would read as part of the first id.
	 *
	 * @param bool             $served  Whether the request was already served.
	 * @param mixed            $result  Response.
	 * @param mixed            $request Request.
	 * @param WP_REST_Server   $server  Server.
	 */
	public static function serve_plain_text( $served, $result, $request, $server ): bool {
		unset( $server );
		if ( $served || ! $result instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request ) {
			return (bool) $served;
		}
		if ( '/' . Plugin::REST_NAMESPACE . self::ROUTE !== $request->get_route() || ! is_string( $result->get_data() ) ) {
			return false;
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/plain list of event ids for FastSpring.
		return true;
	}
}
