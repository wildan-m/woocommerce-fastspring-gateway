<?php
/**
 * Typed reads from decoded JSON.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Support;

/**
 * FastSpring payloads arrive as loosely typed JSON, and with webhook expansion some
 * fields switch between an id string and an object. These helpers read a dotted path
 * and return a value of the expected type or a neutral default, so a missing or
 * oddly typed field never raises a notice in the middle of a payment.
 */
final class Arr {

	/**
	 * Value at a dotted path, or null.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @param string       $path Keys separated by dots, such as "original.tags".
	 */
	public static function get( array $data, string $path ): mixed {
		$value = $data;
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return null;
			}
			$value = $value[ $key ];
		}
		return $value;
	}

	/**
	 * Scalar at a path as a trimmed string; empty when missing or not scalar.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @param string       $path Dotted path.
	 */
	public static function string( array $data, string $path ): string {
		$value = self::get( $data, $path );
		if ( is_string( $value ) ) {
			return trim( $value );
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		return '';
	}

	/**
	 * Number at a path, or null when missing or not numeric.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @param string       $path Dotted path.
	 */
	public static function number( array $data, string $path ): ?float {
		$value = self::get( $data, $path );
		if ( is_int( $value ) || is_float( $value ) ) {
			return (float) $value;
		}
		if ( is_string( $value ) && is_numeric( $value ) ) {
			return (float) $value;
		}
		return null;
	}

	/**
	 * Boolean at a path. FastSpring sends real booleans; "true" strings are accepted
	 * because hand-edited fixtures and some tools stringify them.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @param string       $path Dotted path.
	 */
	public static function bool( array $data, string $path ): bool {
		$value = self::get( $data, $path );
		return true === $value || 'true' === $value || 1 === $value;
	}

	/**
	 * Array at a path; empty when missing or not an array.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @param string       $path Dotted path.
	 * @return array<mixed>
	 */
	public static function array( array $data, string $path ): array {
		$value = self::get( $data, $path );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * List of arrays at a path, skipping entries that are not arrays.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @param string       $path Dotted path.
	 * @return list<array<mixed>>
	 */
	public static function list_of_arrays( array $data, string $path ): array {
		$list = array();
		foreach ( self::array( $data, $path ) as $entry ) {
			if ( is_array( $entry ) ) {
				$list[] = $entry;
			}
		}
		return $list;
	}
}
