<?php
/**
 * FastSpring webhook signature check.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Webhook;

/**
 * FastSpring signs each webhook request with the HMAC secret set on the webhook
 * container: the X-FS-Signature header holds the base64-encoded HMAC-SHA256 of the
 * raw request body. The check must run on the body exactly as received, before any
 * JSON decoding, because re-encoding changes the bytes.
 */
final class SignatureVerifier {

	public const HEADER = 'X-FS-Signature';

	/**
	 * Signature FastSpring would send for a body.
	 *
	 * @param string $body   Raw request body.
	 * @param string $secret Webhook HMAC secret.
	 */
	public static function sign( string $body, string $secret ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- FastSpring's signature encoding.
		return base64_encode( hash_hmac( 'sha256', $body, $secret, true ) );
	}

	/**
	 * Whether a request body carries a valid signature.
	 *
	 * @param string $body      Raw request body.
	 * @param string $signature X-FS-Signature header value.
	 * @param string $secret    Webhook HMAC secret.
	 */
	public static function verify( string $body, string $signature, string $secret ): bool {
		$signature = trim( $signature );
		if ( '' === $secret || '' === $signature ) {
			return false;
		}
		// hash_equals takes the same time wherever the strings differ, so response
		// timing reveals nothing about how close a forged signature is.
		return hash_equals( self::sign( $body, $secret ), $signature );
	}
}
