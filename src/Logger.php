<?php
/**
 * WooCommerce logger wrapper.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to WooCommerce > Status > Logs under the "fastspring-gateway" source.
 *
 * Warnings and errors are always written, because they are what a merchant needs to
 * find a stuck payment. Info and debug lines, which include request and webhook
 * summaries, are written only when debug logging is switched on.
 */
final class Logger {

	public const SOURCE = 'fastspring-gateway';

	public function __construct( private bool $debug ) {}

	/**
	 * @param array<string, mixed> $context Extra data, JSON-encoded onto the line.
	 */
	public function debug( string $message, array $context = array() ): void {
		if ( $this->debug ) {
			$this->write( 'debug', $message, $context );
		}
	}

	/**
	 * @param array<string, mixed> $context Extra data, JSON-encoded onto the line.
	 */
	public function info( string $message, array $context = array() ): void {
		if ( $this->debug ) {
			$this->write( 'info', $message, $context );
		}
	}

	/**
	 * @param array<string, mixed> $context Extra data, JSON-encoded onto the line.
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->write( 'warning', $message, $context );
	}

	/**
	 * @param array<string, mixed> $context Extra data, JSON-encoded onto the line.
	 */
	public function error( string $message, array $context = array() ): void {
		$this->write( 'error', $message, $context );
	}

	/**
	 * @param array<string, mixed> $context Extra data.
	 */
	private function write( string $level, string $message, array $context ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		if ( array() !== $context ) {
			$message .= ' ' . wp_json_encode( $context );
		}
		wc_get_logger()->log( $level, $message, array( 'source' => self::SOURCE ) );
	}
}
