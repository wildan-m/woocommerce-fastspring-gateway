<?php
/**
 * Webhook signature check.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Unit\Webhook;

use Kernfield\FastSpringGateway\Webhook\SignatureVerifier;
use PHPUnit\Framework\TestCase;

final class SignatureVerifierTest extends TestCase {

	private const SECRET = 'kf-webhook-secret';
	private const BODY   = '{"events":[{"id":"Kf3vR8tYq2LmN6wXc1BzDa","type":"order.completed"}]}';

	/**
	 * Base64 of the raw HMAC-SHA256 of BODY with SECRET, computed outside PHP.
	 */
	private const SIGNATURE = 'QceMfJxLE8TjdJvV+So9FWKUgTXCz3T7Ug6QjQS3Xqs=';

	public function test_signs_like_fastspring(): void {
		$this->assertSame( self::SIGNATURE, SignatureVerifier::sign( self::BODY, self::SECRET ) );
	}

	public function test_valid_signature_is_accepted(): void {
		$this->assertTrue( SignatureVerifier::verify( self::BODY, self::SIGNATURE, self::SECRET ) );
	}

	public function test_signature_from_another_secret_is_refused(): void {
		$this->assertFalse( SignatureVerifier::verify( self::BODY, SignatureVerifier::sign( self::BODY, 'another-secret' ), self::SECRET ) );
	}

	public function test_tampered_body_is_refused(): void {
		$tampered = str_replace( 'order.completed', 'return.created', self::BODY );

		$this->assertFalse( SignatureVerifier::verify( $tampered, self::SIGNATURE, self::SECRET ) );
	}

	public function test_body_reencoded_by_a_json_parser_is_refused(): void {
		// The check must run on the raw bytes: decoding and re-encoding changes them.
		$reencoded = (string) json_encode( json_decode( self::BODY, true ), JSON_PRETTY_PRINT );

		$this->assertFalse( SignatureVerifier::verify( $reencoded, self::SIGNATURE, self::SECRET ) );
	}

	public function test_hex_digest_is_not_accepted_as_signature(): void {
		$hex = hash_hmac( 'sha256', self::BODY, self::SECRET );

		$this->assertFalse( SignatureVerifier::verify( self::BODY, $hex, self::SECRET ) );
	}

	public function test_missing_signature_or_secret_is_refused(): void {
		$this->assertFalse( SignatureVerifier::verify( self::BODY, '', self::SECRET ) );
		$this->assertFalse( SignatureVerifier::verify( self::BODY, self::SIGNATURE, '' ) );
	}

	public function test_whitespace_around_the_header_value_is_ignored(): void {
		$this->assertTrue( SignatureVerifier::verify( self::BODY, '  ' . self::SIGNATURE . "\n", self::SECRET ) );
	}
}
