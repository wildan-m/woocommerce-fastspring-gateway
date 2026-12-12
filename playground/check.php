<?php
/**
 * End-to-end check of the plugin in the Playground site started by start.sh.
 *
 * Talks to the site over HTTP the way FastSpring, shoppers and the store manager do,
 * and prints one line per check. Run it on the host once the server prints "Ready!":
 *
 *     php playground/check.php
 *
 * The site has no FastSpring account: webhooks are signed here with the seeded
 * secret, and the gateway's API calls are answered by fastspring-api-stand-in.php.
 * Exits with status 1 when a check fails.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

const FS_ORDER  = 'KFq7Tm2xNc4RbW9sLe6vYd';
const FS_RETURN = 'KER261212-4410-71027R';

$repo  = dirname( __DIR__ );
$base  = 'http://127.0.0.1:' . ( getenv( 'PORT' ) ?: '9420' );
$seed  = ( getenv( 'FSG_WORKDIR' ) ?: $repo . '/.playground' ) . '/seed';
$state = json_decode( (string) @file_get_contents( $seed . '/state.json' ), true );
if ( ! is_array( $state ) ) {
	fwrite( STDERR, "No seed state in $seed. Start the site with playground/start.sh first.\n" );
	exit( 1 );
}

/**
 * HTTP client with its own cookies, like one browser.
 */
final class Browser {

	private CurlShareHandle $share;

	/** @var list<string> */
	public array $headers = array();

	public function __construct( private string $base ) {
		$this->share = curl_share_init();
		curl_share_setopt( $this->share, CURLSHOPT_SHARE, CURL_LOCK_DATA_COOKIE );
	}

	/**
	 * @param list<string> $headers Extra request headers.
	 * @return array{status: int, headers: array<string, string>, body: string, seconds: float, url: string}
	 */
	public function request( string $method, string $path, ?string $body = null, array $headers = array(), bool $follow = true ): array {
		$response_headers = array();
		$handle           = curl_init( str_starts_with( $path, 'http' ) ? $path : $this->base . $path );
		curl_setopt_array(
			$handle,
			array(
				CURLOPT_SHARE          => $this->share,
				CURLOPT_COOKIEFILE     => '',
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => $follow,
				CURLOPT_TIMEOUT        => 180,
				CURLOPT_HTTPHEADER     => array_merge( $this->headers, $headers ),
				CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$response_headers ): int {
					$parts = explode( ':', $line, 2 );
					if ( 2 === count( $parts ) ) {
						$response_headers[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
					}
					return strlen( $line );
				},
			)
		);
		if ( null !== $body ) {
			curl_setopt( $handle, CURLOPT_POSTFIELDS, $body );
		}
		$started = microtime( true );
		$content = curl_exec( $handle );
		return array(
			'status'  => (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ),
			'headers' => $response_headers,
			'body'    => is_string( $content ) ? $content : '',
			'seconds' => microtime( true ) - $started,
			'url'     => (string) curl_getinfo( $handle, CURLINFO_EFFECTIVE_URL ),
		);
	}

	/**
	 * @param array<string, mixed>|list<array{0: string, 1: string}> $fields Form fields.
	 */
	public function post_form( string $path, array $fields, bool $follow = true ): array {
		return $this->request( 'POST', $path, encode_form( $fields ), array( 'Content-Type: application/x-www-form-urlencoded' ), $follow );
	}

	/**
	 * @param array<mixed> $data JSON body.
	 * @param list<string> $headers Extra headers.
	 */
	public function post_json( string $path, array $data, array $headers = array() ): array {
		return $this->request( 'POST', $path, (string) json_encode( $data ), array_merge( array( 'Content-Type: application/json' ), $headers ) );
	}

	public function login( string $user, string $password ): bool {
		$this->request( 'GET', '/wp-login.php' );
		$response = $this->post_form(
			'/wp-login.php',
			array(
				'log'         => $user,
				'pwd'         => $password,
				'wp-submit'   => 'Log In',
				'redirect_to' => $this->base . '/wp-admin/',
				'testcookie'  => '1',
			)
		);
		return str_contains( $response['url'], '/wp-admin/' ) && ! str_contains( $response['body'], 'login_error' );
	}
}

/**
 * @param array<string, mixed>|list<array{0: string, 1: string}> $fields Fields, as a map or as name/value pairs.
 */
function encode_form( array $fields ): string {
	$pairs = array_is_list( $fields ) ? $fields : array_map( null, array_keys( $fields ), array_values( $fields ) );
	return implode( '&', array_map( static fn ( array $pair ): string => rawurlencode( (string) $pair[0] ) . '=' . rawurlencode( (string) $pair[1] ), $pairs ) );
}

/**
 * The fields a browser would submit from a form, as name/value pairs.
 *
 * @return list<array{0: string, 1: string}>
 */
function form_fields( string $html, string $form_id ): array {
	$document = new DOMDocument();
	libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="utf-8"?>' . $html );
	libxml_clear_errors();
	$xpath = new DOMXPath( $document );
	$form  = $xpath->query( "//form[@id='$form_id']" )->item( 0 );
	if ( null === $form ) {
		return array();
	}
	$fields = array();
	foreach ( $xpath->query( './/input|.//select|.//textarea', $form ) as $node ) {
		if ( ! $node instanceof DOMElement || '' === $node->getAttribute( 'name' ) || $node->hasAttribute( 'disabled' ) ) {
			continue;
		}
		$name = $node->getAttribute( 'name' );
		if ( 'input' === $node->nodeName ) {
			$type = strtolower( $node->getAttribute( 'type' ) ?: 'text' );
			if ( in_array( $type, array( 'submit', 'button', 'image', 'reset', 'file' ), true ) ) {
				continue;
			}
			if ( in_array( $type, array( 'checkbox', 'radio' ), true ) && ! $node->hasAttribute( 'checked' ) ) {
				continue;
			}
			$fields[] = array( $name, $node->hasAttribute( 'value' ) ? $node->getAttribute( 'value' ) : ( 'checkbox' === $type ? 'on' : '' ) );
		} elseif ( 'select' === $node->nodeName ) {
			$value = null;
			$first = null;
			foreach ( $xpath->query( './/option', $node ) as $option ) {
				if ( ! $option instanceof DOMElement ) {
					continue;
				}
				$option_value = $option->hasAttribute( 'value' ) ? $option->getAttribute( 'value' ) : $option->textContent;
				$first      ??= $option_value;
				if ( $option->hasAttribute( 'selected' ) ) {
					$value = $option_value;
				}
			}
			$fields[] = array( $name, $value ?? $first ?? '' );
		} else {
			$fields[] = array( $name, $node->textContent );
		}
	}
	return $fields;
}

/**
 * @param list<array{0: string, 1: string}> $fields Fields.
 * @param array<string, string>             $values Values to set; fields not present are added.
 * @return list<array{0: string, 1: string}>
 */
function with_values( array $fields, array $values ): array {
	foreach ( $fields as $index => $field ) {
		if ( array_key_exists( $field[0], $values ) ) {
			$fields[ $index ][1] = $values[ $field[0] ];
			unset( $values[ $field[0] ] );
		}
	}
	foreach ( $values as $name => $value ) {
		$fields[] = array( $name, $value );
	}
	return $fields;
}

$failures = 0;

function check( string $label, bool $ok, string $detail = '' ): bool {
	global $failures;
	if ( ! $ok ) {
		++$failures;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( '' !== $detail && ! $ok ? "\n     " . $detail : '' ) . "\n";
	return $ok;
}

function section( string $title ): void {
	echo "\n== $title\n";
}

/**
 * @return array<mixed>
 */
function json( array $response ): array {
	$data = json_decode( $response['body'], true );
	return is_array( $data ) ? $data : array();
}

function snippet( array $response ): string {
	return 'HTTP ' . $response['status'] . ': ' . substr( preg_replace( '/\s+/', ' ', strip_tags( $response['body'] ) ) ?? '', 0, 300 );
}

/**
 * A webhook fixture with its placeholders filled in for an order.
 *
 * @param array{id: int, key: string, items: list<int>} $order Order from the seed state.
 */
function fixture( string $name, array $order ): string {
	global $repo;
	$replace = array(
		'{{order_id}}'  => (string) $order['id'],
		'{{order_key}}' => $order['key'],
	);
	foreach ( $order['items'] as $index => $item_id ) {
		$replace[ '{{item_' . ( $index + 1 ) . '}}' ] = (string) $item_id;
	}
	return strtr( (string) file_get_contents( $repo . '/tests/fixtures/' . $name ), $replace );
}

function signature( string $body ): string {
	global $state;
	return base64_encode( hash_hmac( 'sha256', $body, (string) $state['secret'], true ) );
}

function deliver( Browser $fastspring, string $body, ?string $signature ): array {
	$headers = array( 'Content-Type: application/json' );
	if ( null !== $signature ) {
		$headers[] = 'X-FS-Signature: ' . $signature;
	}
	return $fastspring->request( 'POST', '/wp-json/wc-fastspring/v1/webhook', $body, $headers );
}

function rest( string $method, string $route, ?array $data = null ): array {
	global $admin;
	$response = null === $data
		? $admin->request( $method, '/wp-json' . $route )
		: $admin->post_json( '/wp-json' . $route, $data );
	return json( $response );
}

/**
 * @return list<string>
 */
function notes( int $order_id ): array {
	return array_map( static fn ( array $note ): string => (string) $note['note'], rest( 'GET', "/wc/v3/orders/$order_id/notes" ) );
}

function notes_contain( array $notes, string $fragment ): bool {
	foreach ( $notes as $note ) {
		if ( str_contains( $note, $fragment ) ) {
			return true;
		}
	}
	return false;
}

/**
 * @return list<array<string, mixed>>
 */
function downloads_for( int $order_id ): array {
	global $state;
	$all = rest( 'GET', '/wc/v3/customers/' . (int) $state['customer']['id'] . '/downloads' );
	return array_values( array_filter( $all, static fn ( array $download ): bool => (int) $download['order_id'] === $order_id ) );
}

/**
 * Calls the Store API as a shopper's browser does, keeping the nonce it hands out:
 * the nonce changes once the guest session exists.
 *
 * @param array<mixed>|null $data JSON body; null for GET.
 */
function store_api( Browser $shopper, string $route, ?array $data = null ): array {
	static $nonces = array();
	$id       = spl_object_id( $shopper );
	$headers  = isset( $nonces[ $id ] ) ? array( 'Nonce: ' . $nonces[ $id ] ) : array();
	$response = null === $data
		? $shopper->request( 'GET', '/wp-json/wc/store/v1' . $route, null, $headers )
		: $shopper->post_json( '/wp-json/wc/store/v1' . $route, $data, $headers );
	if ( isset( $response['headers']['nonce'] ) ) {
		$nonces[ $id ] = $response['headers']['nonce'];
	}
	return $response;
}

function edit_url( int $order_id ): string {
	global $state;
	return $state['hpos'] ? "/wp-admin/admin.php?page=wc-orders&action=edit&id=$order_id" : "/wp-admin/post.php?post=$order_id&action=edit";
}

/**
 * Stand-in API requests logged since the given count.
 *
 * @return list<array<string, mixed>>
 */
function api_log( int $since = 0 ): array {
	global $seed;
	$files = glob( $seed . '/api-log/*.json' ) ?: array();
	sort( $files );
	return array_values( array_map( static fn ( string $file ): array => (array) json_decode( (string) file_get_contents( $file ), true ), array_slice( $files, $since ) ) );
}

/**
 * Makes the stand-in API report a FastSpring order as paid.
 *
 * @param array<string, mixed> $order GetOrdersById fields.
 */
function stand_in_order( array $order ): void {
	global $seed;
	file_put_contents( $seed . '/api-orders/' . $order['id'] . '.json', (string) json_encode( $order, JSON_PRETTY_PRINT ) );
}

$admin      = new Browser( $base );
$fastspring = new Browser( $base );
$webhook    = $state['orders']['webhook'];
$cli_order  = $state['orders']['cli'];

section( 'Site' );
$index = $admin->request( 'GET', '/wp-json/' );
if ( ! check( 'REST index answers', 200 === $index['status'], snippet( $index ) ) ) {
	exit( 1 );
}
check( 'Webhook namespace is registered', in_array( 'wc-fastspring/v1', (array) ( json( $index )['namespaces'] ?? array() ), true ) );
echo sprintf( "     WordPress %s, WooCommerce %s, PHP %s, HPOS %s\n", $state['versions']['wordpress'], $state['versions']['woocommerce'], $state['versions']['php'], $state['hpos'] ? 'on' : 'off' );
if ( ! check( 'Store manager can sign in', $admin->login( $state['admin']['user'], $state['admin']['password'] ) ) ) {
	exit( 1 );
}
$nonce            = trim( $admin->request( 'GET', '/wp-admin/admin-ajax.php?action=rest-nonce' )['body'] );
$admin->headers[] = 'X-WP-Nonce: ' . $nonce;

section( 'Gateway settings' );
$gateway = rest( 'GET', '/wc/v3/payment_gateways/fastspring' );
check( 'Gateway is listed in WooCommerce', 'FastSpring (popup checkout)' === ( $gateway['method_title'] ?? '' ), (string) json_encode( $gateway ) );
check( 'Gateway is enabled from the seeded settings', true === ( $gateway['enabled'] ?? null ) );

$settings_url  = '/wp-admin/admin.php?page=wc-settings&tab=checkout&section=fastspring';
$settings_page = $admin->request( 'GET', $settings_url );
check( 'Settings page renders the gateway form', str_contains( $settings_page['body'], 'woocommerce_fastspring_storefront' ), snippet( $settings_page ) );
check( 'Settings page shows the webhook URL', str_contains( $settings_page['body'], '/wp-json/wc-fastspring/v1/webhook' ) );
$form = form_fields( $settings_page['body'], 'mainform' );

$saved = $admin->post_form( $settings_url, with_values( $form, array( 'woocommerce_fastspring_title' => 'Pay securely with FastSpring', 'save' => 'Save changes' ) ) );
check( 'Settings save', str_contains( $saved['body'], 'Your settings have been saved' ) && ! str_contains( $saved['body'], 'id="message" class="error' ), snippet( $saved ) );
check( 'Saved title is used by the gateway', 'Pay securely with FastSpring' === ( rest( 'GET', '/wc/v3/payment_gateways/fastspring' )['title'] ?? '' ) );

$invalid = $admin->post_form( $settings_url, with_values( $form, array( 'woocommerce_fastspring_storefront' => 'kernfield.onfastspring.com', 'save' => 'Save changes' ) ) );
check( 'Invalid storefront is reported', str_contains( $invalid['body'], 'The popup storefront should look like' ), snippet( $invalid ) );
check( 'Gateway is switched off while the storefront is invalid', false === ( rest( 'GET', '/wc/v3/payment_gateways/fastspring' )['enabled'] ?? null ) );
check( 'Each settings error is shown once', 1 === substr_count( $invalid['body'], 'The popup storefront should look like' ) );

$restored = $admin->post_form( $settings_url, with_values( $form, array( 'woocommerce_fastspring_storefront' => 'https://kernfield.test.onfastspring.com/popup-kernfield/', 'save' => 'Save changes' ) ) );
$gateway  = rest( 'GET', '/wc/v3/payment_gateways/fastspring' );
check( 'Pasted storefront URL is accepted and normalised', 'kernfield.onfastspring.com/popup-kernfield' === ( $gateway['settings']['storefront']['value'] ?? '' ), snippet( $restored ) );
check( 'Gateway is enabled again', true === ( $gateway['enabled'] ?? null ) );

section( 'Webhook authentication' );
$completed = fixture( 'order-completed.json', $webhook );
$response  = deliver( $fastspring, $completed, signature( $completed . ' ' ) );
check( 'Wrong signature is refused with 401', 401 === $response['status'], snippet( $response ) );
$response = deliver( $fastspring, $completed, null );
check( 'Missing signature is refused with 401', 401 === $response['status'], snippet( $response ) );
$response = deliver( $fastspring, str_replace( '149.04', '1.49', $completed ), signature( $completed ) );
check( 'Tampered body is refused with 401', 401 === $response['status'], snippet( $response ) );
check( 'Order is still unpaid after refused deliveries', 'pending' === ( rest( 'GET', '/wc/v3/orders/' . $webhook['id'] )['status'] ?? '' ) );
$response = deliver( $fastspring, '{"event": "nothing"}', signature( '{"event": "nothing"}' ) );
check( 'Signed body without events is a bad request', 400 === $response['status'], snippet( $response ) );

section( 'order.completed' );
$response = deliver( $fastspring, $completed, signature( $completed ) );
check( 'Signed order.completed is acknowledged with 200', 200 === $response['status'] && 1 === ( json( $response )['processed'] ?? null ), snippet( $response ) );
printf( "     answered in %.2f s\n", $response['seconds'] );
$order = rest( 'GET', '/wc/v3/orders/' . $webhook['id'] );
check( 'Order is paid and completed', 'completed' === ( $order['status'] ?? '' ), 'status ' . ( $order['status'] ?? '?' ) );
check( 'FastSpring order id is the transaction id', FS_ORDER === ( $order['transaction_id'] ?? '' ) );
$notes = notes( $webhook['id'] );
check( 'Order note records the FastSpring charge and tax', notes_contain( $notes, 'FastSpring payment received for order KER261212-4410-62193: 149.04 USD including 11.04 tax' ), implode( ' | ', $notes ) );
$downloads = downloads_for( $webhook['id'] );
check( 'Both licences are downloadable by the customer', 2 === count( $downloads ), (string) json_encode( $downloads ) );
if ( array() !== $downloads ) {
	$file = ( new Browser( $base ) )->request( 'GET', (string) $downloads[0]['download_url'] );
	check( 'Download link serves the ZIP', 200 === $file['status'] && str_starts_with( $file['body'], 'PK' ), snippet( $file ) );
}
$status = json( $fastspring->post_json( '/wp-json/wc-fastspring/v1/orders/' . $webhook['id'] . '/status', array( 'key' => $webhook['key'] ) ) );
check( 'Status endpoint reports the order as paid', 'paid' === ( $status['state'] ?? '' ) && str_contains( (string) ( $status['redirect'] ?? '' ), 'order-received' ), (string) json_encode( $status ) );
$wrong_key = $fastspring->post_json( '/wp-json/wc-fastspring/v1/orders/' . $webhook['id'] . '/status', array( 'key' => 'wc_order_guessed' ) );
check( 'Status endpoint answers 404 to a wrong order key', 404 === $wrong_key['status'], snippet( $wrong_key ) );

$customer = new Browser( $base );
$customer->login( 'customer1', $state['admin']['password'] );
$view = $customer->request( 'GET', '/my-account/view-order/' . $webhook['id'] . '/' );
check( 'Customer sees the tax FastSpring collected on the order', str_contains( $view['body'], 'Tax collected by FastSpring' ) && str_contains( $view['body'], '11.04' ), snippet( $view ) );

section( 'Redelivery' );
$notes_before = count( $notes );
$response     = deliver( $fastspring, $completed, signature( $completed ) );
check( 'Same delivery again is acknowledged with 200', 200 === $response['status'], snippet( $response ) );
check( 'Same delivery again changes nothing', count( notes( $webhook['id'] ) ) === $notes_before && 2 === count( downloads_for( $webhook['id'] ) ) );
$resend   = str_replace( 'Kf3vR8tYq2LmN6wXc1BzDa', 'KfManualResend5Tq8Wn2Lm', $completed );
$response = deliver( $fastspring, $resend, signature( $resend ) );
check( 'Resend under a new event id is acknowledged and changes nothing', 200 === $response['status'] && count( notes( $webhook['id'] ) ) === $notes_before, snippet( $response ) );

section( 'return.created' );
$returned = fixture( 'return-created.json', $webhook );
$response = deliver( $fastspring, $returned, signature( $returned ) );
check( 'Signed return.created is acknowledged with 200', 200 === $response['status'], snippet( $response ) );
$refunds = rest( 'GET', '/wc/v3/orders/' . $webhook['id'] . '/refunds' );
check( 'One refund of 89.00 is created', 1 === count( $refunds ) && '89.00' === ( $refunds[0]['amount'] ?? '' ), (string) json_encode( $refunds ) );
check( 'Refund names the FastSpring return', str_contains( (string) ( $refunds[0]['reason'] ?? '' ), FS_RETURN ) );
check( 'Partly refunded order stays completed', 'completed' === ( rest( 'GET', '/wc/v3/orders/' . $webhook['id'] )['status'] ?? '' ) );
$downloads = downloads_for( $webhook['id'] );
check( 'Refunded licence is no longer downloadable', 1 === count( $downloads ) && str_contains( (string) ( $downloads[0]['product_name'] ?? '' ), 'Orlen Sans' ), (string) json_encode( $downloads ) );
check( 'Order note records the FastSpring refund', notes_contain( notes( $webhook['id'] ), 'FastSpring refunded 96.12 USD including 7.12 tax' ) );
$response = deliver( $fastspring, $returned, signature( $returned ) );
check( 'Same return again is acknowledged and creates no second refund', 200 === $response['status'] && 1 === count( rest( 'GET', '/wc/v3/orders/' . $webhook['id'] . '/refunds' ) ), snippet( $response ) );

$box = $admin->request( 'GET', edit_url( $webhook['id'] ) );
check( 'Order screen shows the FastSpring box with the reference', str_contains( $box['body'], 'id="fsg-fastspring"' ) && str_contains( $box['body'], 'KER261212-4410-62193' ), snippet( $box ) );
check( 'FastSpring box lists the webhook events', str_contains( $box['body'], 'order.completed' ) && str_contains( $box['body'], 'return.created' ) );

section( 'wp fsg replay' );
$cli_output = (string) @file_get_contents( $seed . '/cli-replay.txt' );
check( 'WP-CLI replay signed and delivered the fixture', str_contains( $cli_output, 'HTTP 200' ), $cli_output );
$order = rest( 'GET', '/wc/v3/orders/' . $cli_order['id'] );
check( 'Replayed order is paid', 'completed' === ( $order['status'] ?? '' ) && 'KFcli4Rb8Tm2Xq6Nw9Lc3V' === ( $order['transaction_id'] ?? '' ), (string) json_encode( array( $order['status'] ?? null, $order['transaction_id'] ?? null ) ) );

section( 'Block checkout (Store API)' );
$shopper = new Browser( $base );
store_api( $shopper, '/cart' );
$added  = store_api( $shopper, '/cart/add-item', array( 'id' => $state['variations']['orlen_desktop'], 'quantity' => 2 ) );
$added  = store_api( $shopper, '/cart/add-item', array( 'id' => $state['variations']['tessary_web'], 'quantity' => 1 ) );
$coupon = store_api( $shopper, '/cart/apply-coupon', array( 'code' => $state['coupon'] ) );
check( 'Licences are added to the cart', 201 === $added['status'] || 200 === $added['status'], snippet( $added ) );
check( 'Coupon applies to the cart', 200 === $coupon['status'] && '16830' === (string) ( json( $coupon )['totals']['total_price'] ?? '' ), snippet( $coupon ) );

$page = $shopper->request( 'GET', '/checkout/' );
check( 'Checkout block loads the FastSpring payment method script', str_contains( $page['body'], 'assets/js/blocks.js' ), snippet( $page ) );
// Block settings are printed URL-encoded inside the wcSettings script.
$settings = rawurldecode( $page['body'] );
check( 'Checkout block receives the payment method data', str_contains( $settings, '"paymentMethodData":{"fastspring":{' ) && str_contains( $settings, 'calculated in the secure FastSpring checkout' ) );

$api_before = count( api_log() );
$address    = array(
	'first_name' => 'Test',
	'last_name'  => 'Customer 2',
	'company'    => '',
	'address_1'  => '2 Test Street',
	'address_2'  => '',
	'city'       => 'Testville',
	'state'      => 'CA',
	'postcode'   => '94016',
	'country'    => 'US',
	'phone'      => '',
);
$placed     = store_api(
	$shopper,
	'/checkout',
	array(
		'billing_address'  => $address + array( 'email' => 'customer2@kernfield.test' ),
		'shipping_address' => $address,
		'payment_method'   => 'fastspring',
		'payment_data'     => array(),
	)
);
$result     = json( $placed );
$details    = array_column( (array) ( $result['payment_result']['payment_details'] ?? array() ), 'value', 'key' );
$checkout   = json_decode( (string) ( $details['fsg_checkout'] ?? '' ), true );
$block_id   = (int) ( $result['order_id'] ?? 0 );
check( 'Placing the order returns a FastSpring session to the page', 200 === $placed['status'] && is_array( $checkout ) && str_starts_with( (string) ( $checkout['session'] ?? '' ), 'KFsess' ), snippet( $placed ) );
check( 'Order waits for payment', 'pending' === ( $result['status'] ?? '' ) );

$session_call = api_log( $api_before )[0] ?? array();
$lines        = (array) ( $session_call['body']['cart']['lineItems'] ?? array() );
check( 'Session is created on the test checkout path with Basic auth', '/v2/checkouts/kernfield.test/popup-kernfield/sessions' === ( $session_call['path'] ?? '' ) && true === ( $session_call['auth_ok'] ?? false ) && str_starts_with( (string) ( $session_call['user_agent'] ?? '' ), 'FastSpringGatewayForWooCommerce/1.0.0' ), (string) json_encode( $session_call ) );
check(
	'Session lines carry quantities and prices after the coupon',
	2 === count( $lines )
		&& 2 === ( $lines[0]['quantity'] ?? null ) && array( 'USD' => 44.1 ) === ( $lines[0]['customPrice']['unitPrice'] ?? null )
		&& 1 === ( $lines[1]['quantity'] ?? null ) && array( 'USD' => 80.1 ) === ( $lines[1]['customPrice']['unitPrice'] ?? null )
		&& 'font-licence' === ( $lines[0]['productPath'] ?? '' ),
	(string) json_encode( $lines )
);
check( 'Session tags the WooCommerce order', (string) $block_id === (string) ( $session_call['body']['orderTags']['wc_order_id'] ?? '' ) && (string) ( $result['order_key'] ?? '' ) === (string) ( $session_call['body']['orderTags']['wc_order_key'] ?? '' ) );
check( 'Session carries the buyer email and country, and test mode', 'customer2@kernfield.test' === ( $session_call['body']['customer']['billToContact']['email'] ?? '' ) && 'US' === ( $session_call['body']['country'] ?? '' ) && false === ( $session_call['body']['live'] ?? null ) );

$pay_page = $shopper->request( 'GET', (string) ( $result['payment_result']['redirect_url'] ?? '' ) );
check( 'Order-pay fallback page opens the same popup', str_contains( $pay_page['body'], 'class="fsg-receipt"' ) && str_contains( $pay_page['body'], 'data-fsg-checkout' ) && str_contains( $pay_page['body'], 'assets/js/popup.js' ), snippet( $pay_page ) );
check( 'Popup script is configured for the test storefront', str_contains( $pay_page['body'], 'kernfield.test.onfastspring.com\/popup-kernfield' ) && str_contains( $pay_page['body'], 'sbl.onfastspring.com\/sbl\/1.0.6\/fastspring-builder.min.js' ) );

$status_url = '/wp-json/wc-fastspring/v1/orders/' . $block_id . '/status';
$status     = json( $shopper->post_json( $status_url, array( 'key' => $result['order_key'] ?? '' ) ) );
check( 'Status endpoint reports pending before payment', 'pending' === ( $status['state'] ?? '' ), (string) json_encode( $status ) );

// The buyer pays in the popup; the popup reports the FastSpring order id before any webhook arrives.
$fs_block = 'KFblk6Wn3Tq9Lm2Rc5Xz8B';
stand_in_order(
	array(
		'id'        => $fs_block,
		'order'     => $fs_block,
		'reference' => 'KER261212-4410-62301',
		'completed' => true,
		'live'      => false,
		'currency'  => 'USD',
		'total'     => 181.76,
		'tax'       => 13.46,
		'subtotal'  => 168.30,
		'tags'      => array(
			'wc_order_id'  => (string) $block_id,
			'wc_order_key' => (string) ( $result['order_key'] ?? '' ),
			'wc_site'      => '127.0.0.1',
		),
		'items'     => array(),
	)
);
$status = json( $shopper->post_json( $status_url, array( 'key' => $result['order_key'] ?? '', 'fs_order' => $fs_block ) ) );
check( 'Popup-reported order is confirmed through the API before the webhook', 'paid' === ( $status['state'] ?? '' ), (string) json_encode( $status ) );
$order = rest( 'GET', '/wc/v3/orders/' . $block_id );
check( 'Block checkout order is completed with the FastSpring id', 'completed' === ( $order['status'] ?? '' ) && $fs_block === ( $order['transaction_id'] ?? '' ) );
check( 'Order note says the payment came from the API lookup', notes_contain( notes( $block_id ), '181.76 USD including 13.46 tax (via FastSpring API lookup)' ) );

$late = (string) json_encode(
	array(
		'events' => array(
			array(
				'id'      => 'KfLateWebhook3Hn7Qw2Zr5T',
				'type'    => 'order.completed',
				'live'    => false,
				'created' => (int) ( microtime( true ) * 1000 ),
				'data'    => json_decode( (string) file_get_contents( $seed . '/api-orders/' . $fs_block . '.json' ), true ),
			),
		),
	)
);
$notes_before = count( notes( $block_id ) );
$response     = deliver( $fastspring, $late, signature( $late ) );
check( 'Late webhook for an order already confirmed is a no-op', 200 === $response['status'] && count( notes( $block_id ) ) === $notes_before, snippet( $response ) );

section( 'Classic checkout' );
$classic = new Browser( $base );
store_api( $classic, '/cart' );
store_api( $classic, '/cart/add-item', array( 'id' => $state['variations']['orlen_web'], 'quantity' => 1 ) );
$page = $classic->request( 'GET', (string) $state['pages']['classic_checkout'] );
check( 'Classic checkout lists FastSpring with the tax note', str_contains( $page['body'], 'payment_method_fastspring' ) && str_contains( $page['body'], 'class="fsg-tax-note"' ), snippet( $page ) );
check( 'Classic checkout loads the popup scripts', str_contains( $page['body'], 'assets/js/checkout.js' ) && str_contains( $page['body'], 'assets/js/popup.js' ) );
preg_match( '/name="woocommerce-process-checkout-nonce" value="([^"]+)"/', $page['body'], $match );
$placed = $classic->post_form(
	'/?wc-ajax=checkout',
	array(
		'billing_first_name'                 => 'Test',
		'billing_last_name'                  => 'Customer 3',
		'billing_country'                    => 'US',
		'billing_address_1'                  => '3 Test Street',
		'billing_city'                       => 'Testville',
		'billing_state'                      => 'CA',
		'billing_postcode'                   => '94016',
		'billing_phone'                      => '5550100',
		'billing_email'                      => 'customer3@kernfield.test',
		'payment_method'                     => 'fastspring',
		'woocommerce-process-checkout-nonce' => $match[1] ?? '',
		'_wp_http_referer'                   => '/classic-checkout/',
	)
);
$result     = json( $placed );
$checkout   = json_decode( (string) ( $result['fsg_checkout'] ?? '' ), true );
$classic_id = (int) ( $checkout['order'] ?? 0 );
check( 'Placing the order returns a FastSpring session to the page', 'success' === ( $result['result'] ?? '' ) && str_starts_with( (string) ( $checkout['session'] ?? '' ), 'KFsess' ), snippet( $placed ) );
check( 'Redirect fallback is the order-pay page', str_contains( (string) ( $result['redirect'] ?? '' ), 'order-pay' ) );

section( 'Check with FastSpring' );
$screen = $admin->request( 'GET', edit_url( $classic_id ) );
check( 'Order screen shows the session and the check button', str_contains( $screen['body'], (string) ( $checkout['session'] ?? 'missing' ) ) && str_contains( $screen['body'], 'name="fsg_reconcile"' ), snippet( $screen ) );

// The webhook never arrived. GET /orders/{id} documents no tags, so this one has none.
$fs_classic = 'KFcls2Tq7Wn4Lm9Rb6Xc3D';
stand_in_order(
	array(
		'id'        => $fs_classic,
		'order'     => $fs_classic,
		'reference' => 'KER261212-4410-62388',
		'completed' => true,
		'live'      => false,
		'currency'  => 'USD',
		'total'     => 74.52,
		'tax'       => 5.52,
		'subtotal'  => 69.0,
		'items'     => array(),
	)
);
$form    = form_fields( $screen['body'], $state['hpos'] ? 'order' : 'post' );
$checked = $admin->post_form( edit_url( $classic_id ), with_values( $form, array( 'fsg_fastspring_order_id' => $fs_classic, 'fsg_reconcile' => '1' ) ) );
check( 'Check reports the payment to the store manager', str_contains( $checked['body'], 'FastSpring confirmed the payment and the order is now paid.' ), snippet( $checked ) );
$order = rest( 'GET', '/wc/v3/orders/' . $classic_id );
check( 'Checked order is completed with the FastSpring id', 'completed' === ( $order['status'] ?? '' ) && $fs_classic === ( $order['transaction_id'] ?? '' ), (string) json_encode( array( $order['status'] ?? null, $order['transaction_id'] ?? null ) ) );
check( 'Checked order keeps its customer details', 'customer3@kernfield.test' === ( $order['billing']['email'] ?? '' ) );

section( 'PHP log' );
$log    = (string) @file_get_contents( $seed . '/debug.log' );
$ours   = array_filter( explode( "\n", $log ), static fn ( string $line ): bool => str_contains( $line, 'woocommerce-fastspring-gateway' ) || str_contains( $line, 'fastspring-api-stand-in' ) );
check( 'No PHP errors, warnings or notices from the plugin', array() === $ours, implode( "\n     ", array_slice( $ours, 0, 10 ) ) );
$other = count( array_filter( explode( "\n", $log ), static fn ( string $line ): bool => str_starts_with( $line, '[' ) ) ) - count( $ours );
echo "     $other other log lines (WordPress core and WooCommerce)\n";

echo "\n" . ( 0 === $failures ? 'All checks passed.' : "$failures check(s) failed." ) . "\n";
exit( 0 === $failures ? 0 : 1 );
