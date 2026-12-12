<?php
/**
 * A checkout that cannot be handed to FastSpring.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Checkout;

use RuntimeException;

/**
 * The message is safe to show to the shopper; details for the merchant go to the log.
 */
final class CheckoutException extends RuntimeException {
}
