<?php
/**
 * In-memory stand-ins for the WordPress and WooCommerce classes the plugin uses.
 *
 * They keep only the behaviour the plugin relies on: order meta, notes, statuses,
 * payment_complete() and refunds for WC_Order; headers and bodies for the REST
 * classes. Production code type-hints the real class names, so the doubles carry
 * those names.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

// phpcs:disable Generic.Files.OneObjectStructurePerFile, Squiz.Classes.ClassFileName

class WP_Error {

	/**
	 * @param mixed $data Error data.
	 */
	public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

class WP_HTTP_Response {

	/** @var array<string, string> */
	public array $headers = array();

	public function __construct( public mixed $data = null, public int $status = 200 ) {}

	public function get_data(): mixed {
		return $this->data;
	}

	public function get_status(): int {
		return $this->status;
	}

	public function header( string $key, string $value ): void {
		$this->headers[ $key ] = $value;
	}

	/**
	 * @return array<string, string>
	 */
	public function get_headers(): array {
		return $this->headers;
	}
}

class WP_REST_Response extends WP_HTTP_Response {
}

class WP_REST_Server {
	public const CREATABLE = 'POST';
}

class WP_REST_Request {

	/** @var array<string, string> */
	private array $headers = array();

	/** @var array<string, mixed> */
	private array $params = array();

	private ?string $body = null;

	public function __construct( private string $method = 'GET', private string $route = '' ) {}

	public function get_method(): string {
		return $this->method;
	}

	public function get_route(): string {
		return $this->route;
	}

	/**
	 * Header names are matched the way WordPress does: case-insensitive, with
	 * dashes and underscores treated alike.
	 */
	private static function canonical( string $key ): string {
		return str_replace( '-', '_', strtolower( $key ) );
	}

	public function set_header( string $key, string $value ): void {
		$this->headers[ self::canonical( $key ) ] = $value;
	}

	public function get_header( string $key ): ?string {
		return $this->headers[ self::canonical( $key ) ] ?? null;
	}

	public function set_body( string $body ): void {
		$this->body = $body;
	}

	public function get_body(): ?string {
		return $this->body;
	}

	public function set_param( string $key, mixed $value ): void {
		$this->params[ $key ] = $value;
	}

	public function get_param( string $key ): mixed {
		return $this->params[ $key ] ?? null;
	}
}

class WC_Order_Item {

	public function __construct(
		private int $id,
		private string $name,
		private int $quantity = 1,
		private string $total = '0',
		private string $type = 'line_item'
	) {}

	public function get_id(): int {
		return $this->id;
	}

	public function get_name(): string {
		return $this->name;
	}

	public function get_quantity(): int {
		return $this->quantity;
	}

	public function get_total(): string {
		return $this->total;
	}

	public function get_type(): string {
		return $this->type;
	}

	/**
	 * @param string|list<string> $type Type or types.
	 */
	public function is_type( string|array $type ): bool {
		return in_array( $this->type, (array) $type, true );
	}
}

class WC_Order_Item_Product extends WC_Order_Item {

	public function __construct( int $id, string $name, int $quantity, string $total, private int $variation_id = 0 ) {
		parent::__construct( $id, $name, $quantity, $total, 'line_item' );
	}

	public function get_variation_id(): int {
		return $this->variation_id;
	}
}

class WC_Order_Item_Fee extends WC_Order_Item {

	public function __construct( int $id, string $name, string $total ) {
		parent::__construct( $id, $name, 1, $total, 'fee' );
	}
}

class WC_Order_Refund {

	/** @var array<string, mixed> */
	public array $meta = array();

	public int $saves = 0;

	/**
	 * @param array<int, array{qty?: int, refund_total?: string}> $line_items Refunded lines.
	 */
	public function __construct(
		private int $id,
		private string $amount,
		private string $reason,
		public array $line_items = array()
	) {}

	public function get_id(): int {
		return $this->id;
	}

	public function get_amount(): string {
		return $this->amount;
	}

	public function get_reason(): string {
		return $this->reason;
	}

	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( string $key, mixed $value ): void {
		$this->meta[ $key ] = $value;
	}

	public function save(): int {
		++$this->saves;
		return $this->id;
	}
}

class WC_Order {

	public string $status = 'pending';

	public string $currency = 'USD';

	public string $total = '0.00';

	public string $total_tax = '0.00';

	public string $payment_method = 'fastspring';

	public string $payment_method_title = 'Card and other payment methods';

	public string $transaction_id = '';

	public string $customer_ip = '192.0.2.10';

	/** @var array<string, string> */
	public array $billing = array(
		'email'      => 'customer1@kernfield.test',
		'first_name' => 'Test',
		'last_name'  => 'Customer 1',
		'company'    => '',
		'phone'      => '',
		'country'    => 'US',
		'state'      => 'CA',
		'postcode'   => '94016',
		'city'       => 'Testville',
		'address_1'  => '1 Test Street',
		'address_2'  => '',
	);

	/** @var array<string, mixed> */
	public array $meta = array();

	/** @var list<string> */
	public array $notes = array();

	/** @var array<string, array<int, WC_Order_Item>> */
	public array $items = array(
		'line_item' => array(),
		'fee'       => array(),
		'shipping'  => array(),
	);

	/** @var list<WC_Order_Refund> */
	public array $refunds = array();

	/** @var list<string> Transaction ids passed to payment_complete(). */
	public array $payments = array();

	/** @var list<int> Line item ids whose download permissions were revoked. */
	public array $revoked_downloads = array();

	public bool $downloads_granted = false;

	public int $saves = 0;

	public function __construct( private int $id = 1001, private string $order_key = 'wc_order_kf7Hq2Lx9TzR3' ) {}

	public function get_id(): int {
		return $this->id;
	}

	public function get_order_key(): string {
		return $this->order_key;
	}

	public function get_order_number(): string {
		return (string) $this->id;
	}

	public function get_currency(): string {
		return $this->currency;
	}

	public function get_total(): string {
		return $this->total;
	}

	public function get_total_tax(): string {
		return $this->total_tax;
	}

	public function get_status(): string {
		return $this->status;
	}

	/**
	 * @param string|list<string> $status Status or statuses.
	 */
	public function has_status( string|array $status ): bool {
		return in_array( $this->status, (array) $status, true );
	}

	public function is_paid(): bool {
		return $this->has_status( array( 'processing', 'completed' ) );
	}

	public function needs_payment(): bool {
		return $this->has_status( array( 'pending', 'failed' ) ) && (float) $this->total > 0;
	}

	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( string $key, mixed $value ): void {
		$this->meta[ $key ] = $value;
	}

	public function delete_meta_data( string $key ): void {
		unset( $this->meta[ $key ] );
	}

	public function save(): int {
		++$this->saves;
		return $this->id;
	}

	public function add_order_note( string $note, int $is_customer_note = 0, bool $added_by_user = false ): int {
		$this->notes[] = $note;
		return count( $this->notes );
	}

	public function update_status( string $status, string $note = '' ): bool {
		$this->status = $status;
		if ( '' !== $note ) {
			$this->add_order_note( $note );
		}
		return true;
	}

	/**
	 * Mirrors WooCommerce: only unpaid statuses can be completed, and completing a
	 * downloadable order grants its download permissions.
	 */
	public function payment_complete( string $transaction_id = '' ): bool {
		if ( ! $this->has_status( array( 'on-hold', 'pending', 'failed', 'cancelled' ) ) ) {
			return false;
		}
		$this->payments[]        = $transaction_id;
		$this->transaction_id    = $transaction_id;
		$this->status            = 'completed';
		$this->downloads_granted = true;
		return true;
	}

	public function set_transaction_id( string $id ): void {
		$this->transaction_id = $id;
	}

	public function get_transaction_id(): string {
		return $this->transaction_id;
	}

	public function get_payment_method(): string {
		return $this->payment_method;
	}

	public function set_payment_method( string $method ): void {
		$this->payment_method = $method;
	}

	public function get_payment_method_title(): string {
		return $this->payment_method_title;
	}

	public function set_payment_method_title( string $title ): void {
		$this->payment_method_title = $title;
	}

	/**
	 * @param string|list<string> $types Item types.
	 * @return array<int, WC_Order_Item>
	 */
	public function get_items( string|array $types = 'line_item' ): array {
		$items = array();
		foreach ( (array) $types as $type ) {
			$items += $this->items[ $type ] ?? array();
		}
		return $items;
	}

	public function add_item( WC_Order_Item $item ): void {
		$this->items[ $item->get_type() ][ $item->get_id() ] = $item;
	}

	/**
	 * @return list<WC_Order_Refund>
	 */
	public function get_refunds(): array {
		return $this->refunds;
	}

	public function get_total_refunded(): float {
		$total = 0.0;
		foreach ( $this->refunds as $refund ) {
			$total += (float) $refund->get_amount();
		}
		return $total;
	}

	public function get_remaining_refund_amount(): string {
		return number_format( (float) $this->total - $this->get_total_refunded(), 2, '.', '' );
	}

	public function get_qty_refunded_for_item( int $item_id ): int {
		$qty = 0;
		foreach ( $this->refunds as $refund ) {
			$qty -= (int) ( $refund->line_items[ $item_id ]['qty'] ?? 0 );
		}
		return $qty;
	}

	public function get_total_refunded_for_item( int $item_id ): float {
		$total = 0.0;
		foreach ( $this->refunds as $refund ) {
			$total += (float) ( $refund->line_items[ $item_id ]['refund_total'] ?? 0 );
		}
		return $total;
	}

	public function get_customer_ip_address(): string {
		return $this->customer_ip;
	}

	public function get_billing_email(): string {
		return $this->billing['email'];
	}

	public function get_billing_first_name(): string {
		return $this->billing['first_name'];
	}

	public function get_billing_last_name(): string {
		return $this->billing['last_name'];
	}

	public function get_billing_company(): string {
		return $this->billing['company'];
	}

	public function get_billing_phone(): string {
		return $this->billing['phone'];
	}

	public function get_billing_country(): string {
		return $this->billing['country'];
	}

	public function get_billing_state(): string {
		return $this->billing['state'];
	}

	public function get_billing_postcode(): string {
		return $this->billing['postcode'];
	}

	public function get_billing_city(): string {
		return $this->billing['city'];
	}

	public function get_billing_address_1(): string {
		return $this->billing['address_1'];
	}

	public function get_billing_address_2(): string {
		return $this->billing['address_2'];
	}

	public function get_checkout_order_received_url(): string {
		return 'https://kernfield.test/checkout/order-received/' . $this->id . '/?key=' . $this->order_key;
	}

	public function get_checkout_payment_url( bool $on_checkout = false ): string {
		return 'https://kernfield.test/checkout/order-pay/' . $this->id . '/?key=' . $this->order_key;
	}
}
