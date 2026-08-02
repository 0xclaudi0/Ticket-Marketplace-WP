<?php
/**
 * Shared input sanitisation for event fields.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Event;

defined( 'ABSPATH' ) || exit;

final class Sanitizer {

	/**
	 * Normalise a datetime to 'Y-m-d H:i:s' in UTC, or empty on failure.
	 *
	 * Event times are stored in UTC because the escrow release job compares
	 * them against the current time, and a marketplace selling worldwide has
	 * events in many timezones at once.
	 *
	 * @param mixed $value Raw input, expected to be a datetime string.
	 */
	public static function datetime( mixed $value ): string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return '';
		}

		$timestamp = strtotime( $value );

		if ( false === $timestamp ) {
			return '';
		}

		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Uppercase ISO 3166-1 alpha-2 country code.
	 *
	 * @param mixed $value Raw input.
	 */
	public static function country( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$code = strtoupper( preg_replace( '/[^A-Za-z]/', '', $value ) ?? '' );

		return 2 === strlen( $code ) ? $code : '';
	}

	/**
	 * Uppercase ISO 4217 currency code.
	 *
	 * @param mixed $value Raw input.
	 */
	public static function currency( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$code = strtoupper( preg_replace( '/[^A-Za-z]/', '', $value ) ?? '' );

		return 3 === strlen( $code ) ? $code : '';
	}

	/**
	 * Parse a human-entered price into integer minor units.
	 *
	 * Accepts both decimal separators, since sellers type what their locale
	 * taught them. Returns null when the input is not a usable amount so
	 * callers can distinguish "zero" from "unparseable".
	 *
	 * @param mixed $value    Raw input such as "12,50" or "12.50".
	 * @param int   $exponent Minor units per major unit, as a power of ten.
	 */
	public static function money_to_minor( mixed $value, int $exponent = 2 ): ?int {
		if ( is_int( $value ) || is_float( $value ) ) {
			$value = (string) $value;
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( $value );

		if ( '' === $value ) {
			return null;
		}

		// Drop thousands separators and normalise the decimal mark to a dot.
		$value = str_replace( array( ' ', "\u{00A0}" ), '', $value );

		if ( str_contains( $value, ',' ) && str_contains( $value, '.' ) ) {
			// Whichever appears last is the decimal separator.
			$value = strrpos( $value, ',' ) > strrpos( $value, '.' )
				? str_replace( array( '.', ',' ), array( '', '.' ), $value )
				: str_replace( ',', '', $value );
		} else {
			$value = str_replace( ',', '.', $value );
		}

		if ( ! is_numeric( $value ) ) {
			return null;
		}

		$minor = (float) $value * ( 10 ** $exponent );

		if ( $minor < 0 ) {
			return null;
		}

		return (int) round( $minor );
	}
}
