<?php
/**
 * A FastSpring API call that did not succeed.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\FastSpring;

use RuntimeException;

/**
 * Carries the HTTP status (0 for a network failure) so callers can tell a rejected
 * request, which retrying will not fix, from an outage, which it might.
 */
final class ApiException extends RuntimeException {

	/**
	 * @param string       $message Readable reason.
	 * @param int          $status  HTTP status, 0 when no response arrived.
	 * @param array<mixed> $body    Decoded error body, when there was one.
	 */
	public function __construct( string $message, public readonly int $status = 0, public readonly array $body = array() ) {
		parent::__construct( $message, $status );
	}

	public function is_client_error(): bool {
		return $this->status >= 400 && $this->status < 500;
	}
}
