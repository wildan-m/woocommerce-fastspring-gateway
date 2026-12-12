<?php
/**
 * Collects what the plugin writes to the WooCommerce log.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Support;

final class FakeLogger {

	/** @var list<array{level: string, message: string, source: string}> */
	public array $lines = array();

	/**
	 * @param array<string, mixed> $context Context.
	 */
	public function log( string $level, string $message, array $context = array() ): void {
		$this->lines[] = array(
			'level'   => $level,
			'message' => $message,
			'source'  => (string) ( $context['source'] ?? '' ),
		);
	}

	public function has( string $level, string $fragment ): bool {
		foreach ( $this->lines as $line ) {
			if ( $line['level'] === $level && str_contains( $line['message'], $fragment ) ) {
				return true;
			}
		}
		return false;
	}
}
