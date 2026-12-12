<?php
/**
 * Base test case.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Kernfield\FastSpringGateway\Logger;
use Kernfield\FastSpringGateway\Tests\Support\FakeLogger;
use Kernfield\FastSpringGateway\Tests\Support\Store;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use WC_Order;
use WC_Order_Item_Product;
use WP_Error;

/**
 * Brain Monkey for WordPress functions, an in-memory order store behind the
 * WooCommerce order functions, and a queue of canned HTTP responses for the
 * FastSpring API.
 */
abstract class TestCase extends PHPUnitTestCase {

	use MockeryPHPUnitIntegration;

	protected const ORDER_ID  = 1001;
	protected const ORDER_KEY = 'wc_order_kf7Hq2Lx9TzR3';
	protected const ITEM_1    = 11;
	protected const ITEM_2    = 12;

	protected Store $store;

	protected FakeLogger $wc_logger;

	/** @var array<string, mixed> */
	protected array $options = array();

	/** @var list<array{code: int, body: string}|WP_Error> */
	protected array $http_queue = array();

	/** @var list<array{url: string, args: array<string, mixed>}> */
	protected array $http_log = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->store     = new Store();
		$this->wc_logger = new FakeLogger();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_json_encode' )->alias( static fn ( mixed $data, int $flags = 0 ): string|false => json_encode( $data, $flags ) );
		Functions\when( 'absint' )->alias( static fn ( mixed $value ): int => abs( (int) $value ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $value ): string => trim( strip_tags( $value ) ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $value ): string => trim( strip_tags( $value ) ) );
		Functions\when( 'is_email' )->alias( static fn ( string $value ): string|false => false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : false );
		Functions\when( 'is_wp_error' )->alias( static fn ( mixed $value ): bool => $value instanceof WP_Error );
		Functions\when( 'rest_url' )->alias( static fn ( string $path = '' ): string => 'https://kernfield.test/wp-json/' . ltrim( $path, '/' ) );
		Functions\when( 'home_url' )->alias( static fn ( string $path = '' ): string => 'https://kernfield.test' . $path );
		Functions\when( 'get_option' )->alias(
			fn ( string $name, mixed $fallback = false ): mixed => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $fallback
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, mixed $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'wc_get_logger' )->justReturn( $this->wc_logger );
		Functions\when( 'wc_get_order' )->alias( fn ( mixed $id ): WC_Order|false => $this->store->get( $id ) );
		Functions\when( 'wc_get_orders' )->alias( fn ( array $args ): array => $this->store->query( $args ) );
		Functions\when( 'wc_create_refund' )->alias( fn ( array $args ): mixed => $this->store->create_refund( $args ) );
		Functions\when( 'wp_remote_request' )->alias( fn ( string $url, array $args ): mixed => $this->http( $url, $args ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn ( mixed $response ): int|string => is_array( $response ) ? $response['response']['code'] : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn ( mixed $response ): string => is_array( $response ) ? $response['body'] : '' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	protected function logger(): Logger {
		return new Logger( true );
	}

	/**
	 * Gateway settings as saved in WordPress.
	 *
	 * @param array<string, string> $overrides Values to change.
	 */
	protected function configure( array $overrides = array() ): void {
		$this->options['woocommerce_fastspring_settings'] = array_merge(
			array(
				'enabled'         => 'yes',
				'testmode'        => 'yes',
				'storefront'      => 'kernfield.onfastspring.com/popup-kernfield',
				'api_username'    => 'KFAPIUSER',
				'api_password'    => 'kf-api-password',
				'webhook_secret'  => 'kf-webhook-secret',
				'carrier_product' => 'font-licence',
				'debug'           => 'yes',
			),
			$overrides
		);
	}

	/**
	 * The order the fixtures describe: two font licences, 138.00 USD before tax,
	 * placed by Test Customer 1 and awaiting payment.
	 */
	protected function order(): WC_Order {
		$order        = new WC_Order( self::ORDER_ID, self::ORDER_KEY );
		$order->total = '138.00';
		$order->add_item( new WC_Order_Item_Product( self::ITEM_1, 'Orlen Sans &#8211; Desktop licence', 1, '49.00' ) );
		$order->add_item( new WC_Order_Item_Product( self::ITEM_2, 'Tessary Serif &#8211; Web licence', 1, '89.00' ) );
		return $this->store->add( $order );
	}

	/**
	 * A webhook fixture with its placeholders filled in for an order.
	 *
	 * @param string   $name  File name in tests/fixtures.
	 * @param WC_Order $order Order the events refer to.
	 */
	protected function fixture_body( string $name, WC_Order $order ): string {
		$body  = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/' . $name );
		$items = array_keys( $order->get_items( 'line_item' ) );
		return strtr(
			$body,
			array(
				'{{order_id}}'  => (string) $order->get_id(),
				'{{order_key}}' => $order->get_order_key(),
				'{{item_1}}'    => (string) ( $items[0] ?? 0 ),
				'{{item_2}}'    => (string) ( $items[1] ?? 0 ),
			)
		);
	}

	/**
	 * Events of a webhook fixture.
	 *
	 * @param string   $name  File name in tests/fixtures.
	 * @param WC_Order $order Order the events refer to.
	 * @return list<array<string, mixed>>
	 */
	protected function fixture_events( string $name, WC_Order $order ): array {
		$payload = json_decode( $this->fixture_body( $name, $order ), true );
		$this->assertIsArray( $payload );
		$this->assertIsArray( $payload['events'] );
		return array_values( $payload['events'] );
	}

	/**
	 * Data of the first event in a webhook fixture.
	 *
	 * @param string   $name  File name in tests/fixtures.
	 * @param WC_Order $order Order the event refers to.
	 * @return array<string, mixed>
	 */
	protected function fixture_data( string $name, WC_Order $order ): array {
		$data = $this->fixture_events( $name, $order )[0]['data'];
		$this->assertIsArray( $data );
		return $data;
	}

	/**
	 * Queues the next FastSpring API response.
	 *
	 * @param int                 $code HTTP status.
	 * @param array<mixed>|string $body Decoded JSON or raw body.
	 */
	protected function respond( int $code, array|string $body ): void {
		$this->http_queue[] = array(
			'code' => $code,
			'body' => is_string( $body ) ? $body : (string) json_encode( $body ),
		);
	}

	/**
	 * @param array<string, mixed> $args Request arguments.
	 * @return array<string, mixed>|WP_Error
	 */
	private function http( string $url, array $args ): array|WP_Error {
		$this->http_log[] = array(
			'url'  => $url,
			'args' => $args,
		);
		$next = array_shift( $this->http_queue );
		if ( null === $next ) {
			$this->fail( 'Unexpected HTTP request to ' . $url );
		}
		if ( $next instanceof WP_Error ) {
			return $next;
		}
		return array(
			'response' => array( 'code' => $next['code'] ),
			'body'     => $next['body'],
		);
	}

	/**
	 * Decoded JSON body of a logged HTTP request.
	 *
	 * @return array<string, mixed>
	 */
	protected function sent_body( int $index = 0 ): array {
		$body = json_decode( (string) ( $this->http_log[ $index ]['args']['body'] ?? '' ), true );
		$this->assertIsArray( $body );
		return $body;
	}

	protected function notes_contain( WC_Order $order, string $fragment ): bool {
		foreach ( $order->notes as $note ) {
			if ( str_contains( $note, $fragment ) ) {
				return true;
			}
		}
		return false;
	}
}
