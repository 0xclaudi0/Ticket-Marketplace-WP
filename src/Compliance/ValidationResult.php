<?php
/**
 * Outcome of a compliance check.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Compliance;

defined( 'ABSPATH' ) || exit;

final class ValidationResult {

	/**
	 * @param array<string, string> $errors Machine code => buyer/seller-facing message.
	 */
	private function __construct( private array $errors = array() ) {}

	public static function pass(): self {
		return new self();
	}

	/**
	 * @param array<string, string> $errors Machine code => message.
	 */
	public static function fail( array $errors ): self {
		return new self( $errors );
	}

	public function is_valid(): bool {
		return array() === $this->errors;
	}

	/**
	 * @return array<string, string>
	 */
	public function errors(): array {
		return $this->errors;
	}

	public function first_message(): string {
		foreach ( $this->errors as $message ) {
			return $message;
		}

		return '';
	}

	public function to_wp_error(): ?\WP_Error {
		if ( $this->is_valid() ) {
			return null;
		}

		$error = new \WP_Error();

		foreach ( $this->errors as $code => $message ) {
			$error->add( $code, $message );
		}

		return $error;
	}
}
