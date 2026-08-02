<?php
/**
 * A commission rate.
 *
 * Stored in basis points rather than a float percentage. A rate of 8.25% is
 * 825, which stays exact through every calculation; 0.0825 does not.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Commission;

defined( 'ABSPATH' ) || exit;

final class CommissionRate {

	public const MAX_BASIS_POINTS = 10000;

	/**
	 * @param int    $basis_points Percentage of the sale, in hundredths of a percent.
	 * @param int    $fixed_minor  Flat amount added on top, in minor units.
	 * @param string $source       Where the rate came from, for the audit trail.
	 */
	public function __construct(
		public readonly int $basis_points,
		public readonly int $fixed_minor = 0,
		public readonly string $source = 'default'
	) {}

	/**
	 * Build a rate, clamping both components into a sane range.
	 *
	 * Clamping rather than rejecting is deliberate: this runs during a payout,
	 * and a nonsensical stored rate must not be able to throw and strand the
	 * transfer. A rate over 100% is capped, not honoured.
	 */
	public static function create( int $basis_points, int $fixed_minor = 0, string $source = 'default' ): self {
		return new self(
			max( 0, min( self::MAX_BASIS_POINTS, $basis_points ) ),
			max( 0, $fixed_minor ),
			$source
		);
	}

	public function percentage(): float {
		return $this->basis_points / 100;
	}

	public function is_zero(): bool {
		return 0 === $this->basis_points && 0 === $this->fixed_minor;
	}

	/**
	 * Human-readable form for admin screens and payout notes.
	 */
	public function describe( string $currency = '' ): string {
		$percent = rtrim( rtrim( number_format( $this->percentage(), 2, '.', '' ), '0' ), '.' ) . '%';

		if ( 0 === $this->fixed_minor ) {
			return $percent;
		}

		$fixed = function_exists( 'wc_price' )
			? wp_strip_all_tags( wc_price( $this->fixed_minor / 100, array( 'currency' => $currency ) ) )
			: number_format( $this->fixed_minor / 100, 2 );

		return sprintf( '%s + %s', $percent, $fixed );
	}
}
