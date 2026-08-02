<?php
/**
 * Per-market resale rules.
 *
 * Rules resolve against the country the event takes place in, not the seller's
 * or buyer's country. A ticket for a London show is governed by UK resale law
 * regardless of who is selling it.
 *
 * The default is deliberately restrictive. A worldwide marketplace will
 * encounter countries nobody has researched yet, and the safe failure mode is
 * a face-value cap rather than an uncapped free-for-all in a jurisdiction that
 * turns out to prohibit it.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Compliance;

defined( 'ABSPATH' ) || exit;

final class RuleEngine {

	public const DEFAULT_KEY = '*';

	/** @var array<string, MarketRules> */
	private array $cache = array();

	/**
	 * Rules for one country.
	 *
	 * @param string $country ISO 3166-1 alpha-2 code.
	 */
	public function rules_for( string $country ): MarketRules {
		$country = strtoupper( trim( $country ) );

		if ( isset( $this->cache[ $country ] ) ) {
			return $this->cache[ $country ];
		}

		$config = $this->config();
		$key    = isset( $config[ $country ] ) ? $country : self::DEFAULT_KEY;

		$rules = MarketRules::from_array(
			'' === $country ? self::DEFAULT_KEY : $country,
			$config[ $key ] ?? array()
		);

		/**
		 * Adjust the resolved rules for a market.
		 *
		 * @param MarketRules $rules   Resolved rules.
		 * @param string      $country Requested country code.
		 */
		$rules = apply_filters( 'tm_market_rules', $rules, $country );

		$this->cache[ $country ] = $rules;

		return $rules;
	}

	/**
	 * Countries where the marketplace will not operate at all.
	 *
	 * @return string[]
	 */
	public function blocked_countries(): array {
		$blocked = array();

		foreach ( $this->config() as $country => $config ) {
			if ( self::DEFAULT_KEY === $country ) {
				continue;
			}

			if ( ! ( $config['allowed'] ?? true ) ) {
				$blocked[] = $country;
			}
		}

		return $blocked;
	}

	/**
	 * The rule table.
	 *
	 * Legal positions move: the UK cap and the EU Digital Fairness Act were
	 * both in flight when this was written. Treat every entry as needing
	 * periodic review, and keep the note field populated so whoever reviews it
	 * next knows what the rule was reacting to.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function config(): array {
		$defaults = array(
			/*
			 * Unresearched markets get a face-value cap rather than free
			 * pricing. Sellers can still recover what they paid.
			 */
			self::DEFAULT_KEY => array(
				'max_price_multiplier' => 1.0,
				'note'                 => 'Unreviewed market. Capped at face value until local rules are confirmed.',
			),

			/*
			 * Belgium bans habitual resale outright and also bans the
			 * "provision of means" for it, which plausibly reaches platforms
			 * themselves. The question is before the EU Court of Justice.
			 * Blocked until that resolves.
			 */
			'BE'              => array(
				'allowed' => false,
				'note'    => 'Statutory ban on habitual resale and on providing the means for it. Under EU Court of Justice review.',
			),

			/*
			 * UK: draft Ticket Tout Ban Bill caps resale at face value plus
			 * unavoidable fees, and requires platforms to enforce it actively.
			 * CMA penalties reach 10% of global turnover.
			 */
			'GB'              => array(
				'max_price_multiplier'              => 1.0,
				'require_seat_disclosure'           => true,
				'max_listings_per_seller_per_event' => 4,
				'note'                              => 'Ticket Tout Ban Bill: face value cap, seat disclosure, platform enforcement duty.',
			),

			'NL'              => array(
				'max_price_multiplier' => 1.0,
				'note'                 => 'Permissive today, but the Digital Fairness Act is expected to address resale. Capped as a precaution.',
			),

			/*
			 * US resale is a state-by-state patchwork and broadly permissive on
			 * price. The BOTS Act targets automated purchasing rather than
			 * pricing, which is a bot-detection concern instead of a cap.
			 */
			'US'              => array(
				'max_price_multiplier' => null,
				'note'                 => 'No federal price cap. State rules vary; BOTS Act applies to bulk automated buying.',
			),

			'IE'              => array(
				'max_price_multiplier' => 1.0,
				'note'                 => 'Sale of Tickets Act 2021 prohibits resale above face value for designated venues and events.',
			),

			'AU'              => array(
				'max_price_multiplier'    => 1.1,
				'require_seat_disclosure' => true,
				'note'                    => 'Several states cap resale at 110% of face value and require ticket detail disclosure.',
			),
		);

		/**
		 * Adjust the whole market rule table.
		 *
		 * @param array<string, array<string, mixed>> $defaults Rule table keyed by ISO country code.
		 */
		return apply_filters( 'tm_market_rules_config', $defaults );
	}
}
