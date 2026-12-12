<?php
/**
 * Plugin Name: FastSpring API stand-in (local Playground only)
 * Description: Answers the gateway's FastSpring API calls inside the local Playground site, which has no FastSpring account. Never install it on a real store.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/*
 * Requests to https://api.fastspring.com are answered here instead of on the network:
 *
 * - POST /v2/checkouts/{store}/{checkout}/sessions answers in the documented
 *   CreateSessionResponse shape, priced from the request plus an 8% stand-in tax,
 *   and writes the request to /seed/api-log for the check script.
 * - GET /orders/{id} answers with /seed/api-orders/{id}.json once the check script
 *   has written it (that is, once the "buyer" has paid), and otherwise with the
 *   documented "Not found" error.
 *
 * Credentials other than the seeded ones get HTTP 401, as from the real API.
 */
add_filter( 'pre_http_request', 'kernfield_fastspring_stand_in', 10, 3 );

/**
 * @param false|array<mixed>|WP_Error $preempt Response so far.
 * @param array<string, mixed>        $args    Request arguments.
 * @param string                      $url     Request URL.
 * @return false|array<mixed>|WP_Error
 */
function kernfield_fastspring_stand_in( $preempt, $args, $url ) {
	if ( ! is_string( $url ) || ! str_starts_with( $url, 'https://api.fastspring.com/' ) ) {
		return $preempt;
	}

	$state    = json_decode( (string) file_get_contents( '/seed/state.json' ), true );
	$headers  = array_change_key_case( is_array( $args['headers'] ?? null ) ? $args['headers'] : array(), CASE_LOWER );
	$expected = 'Basic ' . base64_encode( ( $state['api']['username'] ?? '' ) . ':' . ( $state['api']['password'] ?? '' ) );
	$method   = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$path     = (string) wp_parse_url( $url, PHP_URL_PATH );

	$log = array(
		'method'     => $method,
		'path'       => $path,
		'user_agent' => (string) ( $headers['user-agent'] ?? '' ),
		'auth_ok'    => hash_equals( $expected, (string) ( $headers['authorization'] ?? '' ) ),
		'body'       => json_decode( (string) ( $args['body'] ?? '' ), true ),
	);

	if ( ! $log['auth_ok'] ) {
		$response = kernfield_stand_in_response( 401, array( 'error' => 'Unauthorized' ) );
	} elseif ( 'POST' === $method && 1 === preg_match( '~^/v2/checkouts/[^/]+/[^/]+/sessions$~', $path ) ) {
		$response = kernfield_stand_in_response( 201, kernfield_stand_in_session( is_array( $log['body'] ) ? $log['body'] : array() ) );
	} elseif ( 'GET' === $method && 1 === preg_match( '~^/orders/([A-Za-z0-9_-]+)$~', $path, $match ) ) {
		$file     = '/seed/api-orders/' . $match[1] . '.json';
		$response = is_readable( $file )
			? kernfield_stand_in_response( 200, (array) json_decode( (string) file_get_contents( $file ), true ) )
			: kernfield_stand_in_response(
				400,
				array(
					'orders' => array(
						array(
							'action' => 'order.get',
							'order'  => $match[1],
							'result' => 'error',
							'error'  => array( 'order' => 'Not found' ),
						),
					),
				)
			);
	} else {
		$response = kernfield_stand_in_response( 404, array( 'error' => 'Not handled by the local stand-in' ) );
	}

	$log['status']   = $response['response']['code'];
	$log['response'] = json_decode( $response['body'], true );
	$number          = count( (array) glob( '/seed/api-log/*.json' ) ) + 1;
	file_put_contents( sprintf( '/seed/api-log/%03d.json', $number ), (string) wp_json_encode( $log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

	return $response;
}

/**
 * A session for the requested cart.
 *
 * @param array<string, mixed> $request CreateSessionRequest body.
 * @return array<string, mixed>
 */
function kernfield_stand_in_session( array $request ): array {
	$lines    = is_array( $request['cart']['lineItems'] ?? null ) ? $request['cart']['lineItems'] : array();
	$currency = '';
	$net      = 0.0;
	$items    = array();
	foreach ( $lines as $line ) {
		$prices = is_array( $line['customPrice']['unitPrice'] ?? null ) ? $line['customPrice']['unitPrice'] : array();
		foreach ( $prices as $code => $price ) {
			$currency = (string) $code;
			$net     += (float) $price * (int) ( $line['quantity'] ?? 1 );
		}
		$items[] = array(
			'productPath' => $line['productPath'] ?? '',
			'quantity'    => (int) ( $line['quantity'] ?? 1 ),
			'display'     => $line['descriptions']['display']['en'] ?? '',
		);
	}
	$net = round( $net, 2 );
	$tax = round( $net * 0.08, 2 );

	return array(
		'id'       => 'KFsess' . wp_generate_password( 16, false ),
		'created'  => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
		'expires'  => gmdate( 'Y-m-d\TH:i:s.000\Z', time() + DAY_IN_SECONDS ),
		'status'   => 'OPEN',
		'live'     => (bool) ( $request['live'] ?? false ),
		'country'  => (string) ( $request['country'] ?? 'US' ),
		'currency' => $currency,
		'cart'     => array(
			'lineItems'          => $items,
			'netTotal'           => $net,
			'withoutTaxNetTotal' => $net,
			'withTaxNetTotal'    => round( $net + $tax, 2 ),
			'taxIncluded'        => 'TAXES_ADDED_TO_PRICE',
		),
		'warnings' => array(),
	);
}

/**
 * @param int          $code HTTP status.
 * @param array<mixed> $body JSON body.
 * @return array<string, mixed>
 */
function kernfield_stand_in_response( int $code, array $body ): array {
	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => (string) wp_json_encode( $body ),
		'response' => array(
			'code'    => $code,
			'message' => get_status_header_desc( $code ),
		),
		'cookies'  => array(),
		'filename' => null,
	);
}
