<?php
/**
 * Resolves and applies the commission rate for a sale.
 *
 * The rate is never hardcoded. It comes from the admin settings, with optional
 * overrides recorded against an individual seller or an individual event.
 *
 * Resolution order, most specific first:
 *
 *   1. Seller override   — a negotiated rate for one seller.
 *   2. Event override    — e.g. a promoter partnership or a zero-fee event.
 *   3. Global default    — the admin setting.
 *
 * The seller override wins over the event override because it usually reflects
 * a contractual arrangement, which should not be silently overwritten by a
 * marketing promotion on one event. Override the `tm_commission_rate` filter if
 * a site needs the opposite precedence.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Commission;

use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Seller\SellerRepository;

defined( 'ABSPATH' ) || exit;

final class CommissionPolicy {

	public const OPTION = 'tm_commission_settings';

	/** Fallback used before an admin has saved anything. */
	public const DEFAULT_BASIS_POINTS = 1000;

	public function __construct( private readonly SellerRepository $sellers ) {}

	/**
	 * The global default rate as configured by the admin.
	 */
	public function default_rate(): CommissionRate {
		$settings = get_option( self::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();

		return CommissionRate::create(
			isset( $settings['basis_points'] ) ? (int) $settings['basis_points'] : self::DEFAULT_BASIS_POINTS,
			isset( $settings['fixed_minor'] ) ? (int) $settings['fixed_minor'] : 0,
			'default'
		);
	}

	/**
	 * Persist the global default rate.
	 */
	public function save_default_rate( int $basis_points, int $fixed_minor ): bool {
		$rate = CommissionRate::create( $basis_points, $fixed_minor );

		return update_option(
			self::OPTION,
			array(
				'basis_points' => $rate->basis_points,
				'fixed_minor'  => $rate->fixed_minor,
			)
		);
	}

	/**
	 * The rate that applies to one listing.
	 */
	public function rate_for_listing( Listing $listing ): CommissionRate {
		$rate = $this->resolve( $listing->seller_id, $listing->event_id );

		/**
		 * Adjust the commission rate for a listing.
		 *
		 * @param CommissionRate $rate    Resolved rate.
		 * @param Listing        $listing Listing being priced.
		 */
		return apply_filters( 'tm_commission_rate', $rate, $listing );
	}

	/**
	 * Resolve a rate from the seller and event overrides.
	 */
	public function resolve( int $seller_id, int $event_id ): CommissionRate {
		$seller = $seller_id > 0 ? $this->sellers->find( $seller_id ) : null;

		if ( null !== $seller && null !== $seller->commission_basis_points ) {
			return CommissionRate::create(
				$seller->commission_basis_points,
				$seller->commission_fixed_minor ?? 0,
				'seller'
			);
		}

		$event = $event_id > 0 ? EventRecord::find( $event_id ) : null;

		if ( null !== $event ) {
			$event_bp = $event->commission_basis_points();

			if ( null !== $event_bp ) {
				return CommissionRate::create( $event_bp, $event->commission_fixed_minor() ?? 0, 'event' );
			}
		}

		return $this->default_rate();
	}

	/**
	 * Split a gross amount into commission and seller net.
	 *
	 * The percentage part floors and the net is then derived by subtraction, so
	 * the two halves always add back to the gross exactly. Computing both sides
	 * independently is how marketplaces end up a cent short on every payout.
	 *
	 * @param int            $gross_minor Amount the buyer paid, in minor units.
	 * @param CommissionRate $rate        Rate to apply.
	 * @param string         $currency    ISO currency code, for display only.
	 */
	public function apply( int $gross_minor, CommissionRate $rate, string $currency = '' ): Breakdown {
		$gross_minor = max( 0, $gross_minor );

		$percentage_part = intdiv( $gross_minor * $rate->basis_points, CommissionRate::MAX_BASIS_POINTS );
		$commission      = $percentage_part + $rate->fixed_minor;

		/*
		 * A fixed fee larger than the sale would otherwise produce a negative
		 * payout, which Stripe rejects and which would leave the order stuck.
		 * Cap the fee at the sale instead.
		 */
		$commission = min( $commission, $gross_minor );

		return new Breakdown(
			gross_minor: $gross_minor,
			commission_minor: $commission,
			net_minor: $gross_minor - $commission,
			currency: $currency,
			rate: $rate
		);
	}

	/**
	 * Convenience: resolve the rate for a listing and split the given amount.
	 */
	public function split_for_listing( Listing $listing, int $gross_minor ): Breakdown {
		return $this->apply( $gross_minor, $this->rate_for_listing( $listing ), $listing->currency );
	}
}
