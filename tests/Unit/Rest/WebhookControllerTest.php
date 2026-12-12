<?php
/**
 * Webhook endpoint: authentication and status codes.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Rest;

use Kernfield\FastSpringGateway\Orders\OrderLocator;
use Kernfield\FastSpringGateway\Orders\PaymentRecorder;
use Kernfield\FastSpringGateway\Orders\RefundRecorder;
use Kernfield\FastSpringGateway\Rest\WebhookController;
use Kernfield\FastSpringGateway\Tests\Support\FakeOrderLock;
use Kernfield\FastSpringGateway\Tests\Support\InMemoryEventStore;
use Kernfield\FastSpringGateway\Tests\Unit\TestCase;
use Kernfield\FastSpringGateway\Webhook\EventProcessor;
use Kernfield\FastSpringGateway\Webhook\SignatureVerifier;
use WP_REST_Request;
use WP_REST_Response;

final class WebhookControllerTest extends TestCase {

	private const SECRET = 'kf-webhook-secret';

	private InMemoryEventStore $events;

	private FakeOrderLock $locks;

	private int $processor_builds = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->events = new InMemoryEventStore();
		$this->locks  = new FakeOrderLock();
	}

	private function controller( string $secret = self::SECRET ): WebhookController {
		return new WebhookController(
			$secret,
			function (): EventProcessor {
				++$this->processor_builds;
				$refunds = new RefundRecorder( $this->logger() );
				return new EventProcessor(
					$this->events,
					new OrderLocator(),
					new PaymentRecorder( true, $refunds, $this->logger() ),
					$refunds,
					$this->locks,
					$this->logger()
				);
			},
			$this->logger()
		);
	}

	private function request( string $body, ?string $signature = null ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/wc-fastspring/v1/webhook' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $body );
		$request->set_header( 'X-FS-Signature', $signature ?? SignatureVerifier::sign( $body, self::SECRET ) );
		return $request;
	}

	public function test_signed_delivery_is_processed_and_acknowledged(): void {
		$order = $this->order();

		$response = $this->controller()->handle( $this->request( $this->fixture_body( 'order-completed.json', $order ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'completed', $order->status );
	}

	public function test_bad_signature_is_refused_before_anything_is_read(): void {
		$order = $this->order();
		$body  = $this->fixture_body( 'order-completed.json', $order );

		$response = $this->controller()->handle( $this->request( $body, SignatureVerifier::sign( $body, 'wrong-secret' ) ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 0, $this->processor_builds );
		$this->assertSame( 'pending', $order->status );
		$this->assertTrue( $this->wc_logger->has( 'warning', 'invalid signature' ) );
	}

	public function test_tampered_body_is_refused(): void {
		$order     = $this->order();
		$body      = $this->fixture_body( 'order-completed.json', $order );
		$signature = SignatureVerifier::sign( $body, self::SECRET );

		$response = $this->controller()->handle( $this->request( str_replace( '149.04', '1.49', $body ), $signature ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'pending', $order->status );
	}

	public function test_missing_signature_is_refused(): void {
		$request = new WP_REST_Request( 'POST', '/wc-fastspring/v1/webhook' );
		$request->set_body( '{"events":[]}' );

		$this->assertSame( 401, $this->controller()->handle( $request )->get_status() );
	}

	public function test_without_a_secret_every_delivery_waits_for_configuration(): void {
		$response = $this->controller( '' )->handle( $this->request( '{"events":[]}' ) );

		$this->assertSame( 503, $response->get_status() );
		$this->assertTrue( $this->wc_logger->has( 'error', 'no webhook HMAC secret' ) );
	}

	public function test_signed_body_that_is_not_a_delivery_is_a_bad_request(): void {
		$this->assertSame( 400, $this->controller()->handle( $this->request( 'not json' ) )->get_status() );
		$this->assertSame( 400, $this->controller()->handle( $this->request( '{"event":{}}' ) )->get_status() );
	}

	public function test_partly_handled_delivery_lists_the_handled_ids_as_plain_text(): void {
		$paid   = $this->order();
		$locked = $this->store->add( new \WC_Order( 1003, 'wc_order_kfLocked9' ) );
		$locked->total = '138.00';
		$this->locks->held_elsewhere[1003] = true;

		$events   = $this->fixture_events( 'order-completed.json', $paid );
		$second   = $events[0];
		$second['id']                         = 'KfLockedOrderEvent000001';
		$second['data']['tags']['wc_order_id']  = '1003';
		$second['data']['tags']['wc_order_key'] = 'wc_order_kfLocked9';
		$second['data']['items']                = array();
		$body = (string) json_encode( array( 'events' => array( $events[0], $second ) ) );

		$response = $this->controller()->handle( $this->request( $body ) );

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 'Kf3vR8tYq2LmN6wXc1BzDa', $response->get_data() );
		$this->assertSame( 'text/plain; charset=utf-8', $response->get_headers()['Content-Type'] );
	}

	public function test_delivery_with_nothing_handled_asks_for_a_retry(): void {
		$order                             = $this->order();
		$this->locks->held_elsewhere[1001] = true;

		$response = $this->controller()->handle( $this->request( $this->fixture_body( 'order-completed.json', $order ) ) );

		$this->assertSame( 500, $response->get_status() );
	}

	public function test_empty_delivery_is_acknowledged(): void {
		$this->assertSame( 200, $this->controller()->handle( $this->request( '{"events":[]}' ) )->get_status() );
	}

	public function test_plain_text_body_is_sent_unencoded(): void {
		$request  = new WP_REST_Request( 'POST', '/wc-fastspring/v1/webhook' );
		$response = new WP_REST_Response( "KfOne\nKfTwo", 202 );

		ob_start();
		$served = WebhookController::serve_plain_text( false, $response, $request, new \WP_REST_Server() );
		$output = ob_get_clean();

		$this->assertTrue( $served );
		$this->assertSame( "KfOne\nKfTwo", $output );
	}

	public function test_other_responses_are_left_to_the_rest_server(): void {
		$server = new \WP_REST_Server();

		$this->assertFalse( WebhookController::serve_plain_text( false, new WP_REST_Response( array( 'processed' => 1 ), 200 ), new WP_REST_Request( 'POST', '/wc-fastspring/v1/webhook' ), $server ) );
		$this->assertFalse( WebhookController::serve_plain_text( false, new WP_REST_Response( 'text', 200 ), new WP_REST_Request( 'GET', '/wp/v2/posts' ), $server ) );
		$this->assertTrue( WebhookController::serve_plain_text( true, null, null, $server ) );
	}
}
