<?php
/**
 * Resale rules for a single market.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Compliance;

defined( 'ABSPATH' ) || exit;

final class MarketRules {

	/**
	 * @param string     $country                       ISO 3166-1 alpha-2 code, or '*' for the default.
	 * @param bool       $resale_allowed                False blocks listing and buying outright.
	 * @param float|null $max_price_multiplier          Cap as a multiple of face value; null means uncapped.
	 * @param bool       $require_seat_disclosure       Seller must state row/seat/block.
	 * @param int|null   $max_listings_per_seller_event Per-event listing ceiling; null means unlimited.
	 * @param string     $note                          Operator-facing explanation of why the rule exists.
	 */
	public function __construct(
		public readonly string $country,
		public readonly bool $resale_allowed = true,
		public readonly ?float $max_price_multiplier = null,
		public readonly bool $require_seat_disclosure = false,
		public readonly ?int $max_listings_per_seller_event = null,
		public readonly string $note = ''
	) {}

	/**
	 * Highest permitted ask for a given face value, or null when uncapped.
	 *
	 * Rounds down so a rounding artefact can never push a listing a cent over
	 * a statutory cap.
	 */
	public function price_ceiling_minor( int $face_value_minor ): ?int {
		if ( null === $this->max_price_multiplier ) {
			return null;
		}

		return (int) floor( $face_value_minor * $this->max_price_multiplier );
	}

	/**
	 * Build rules from a config array, filling in defaults for absent keys.
	 *
	 * @param string              $country ISO country code.
	 * @param array<string,mixed> $config  Raw configuration.
	 */
	public static function from_array( string $country, array $config ): self {
		$multiplier = $config['max_price_multiplier'] ?? null;
		$max_listings = $config['max_listings_per_seller_per_event'] ?? null;

		return new self(
			country: $country,
			resale_allowed: (bool) ( $config['allowed'] ?? true ),
			max_price_multiplier: null === $multiplier ? null : (float) $multiplier,
			require_seat_disclosure: (bool) ( $config['require_seat_disclosure'] ?? false ),
			max_listings_per_seller_event: null === $max_listings ? null : (int) $max_listings,
			note: (string) ( $config['note'] ?? '' )
		);
	}
}
