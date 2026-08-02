<?php
/**
 * Compliance gate for listings.
 *
 * Called at three points, not one: creation, edit, and again at checkout.
 * Re-validating at checkout matters because listings for a festival can sit
 * live for months, and the rule table will change underneath them.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Compliance;

use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Listing\ListingRepository;
use TicketMarketplace\Seller\SellerRepository;

defined( 'ABSPATH' ) || exit;

final class ListingValidator {

	public function __construct(
		private readonly RuleEngine $rules,
		private readonly ListingRepository $listings,
		private readonly SellerRepository $sellers
	) {}

	/**
	 * Validate a listing that is about to be created or updated.
	 */
	public function validate( Listing $listing ): ValidationResult {
		$errors = array();

		$event = EventRecord::find( $listing->event_id );

		if ( null === $event ) {
			return ValidationResult::fail(
				array( 'tm_unknown_event' => __( 'Select an event from the catalogue.', 'ticket-marketplace' ) )
			);
		}

		if ( $event->has_ended() ) {
			$errors['tm_event_ended'] = __( 'This event has already taken place.', 'ticket-marketplace' );
		}

		$country = $event->country();
		$rules   = $this->rules->rules_for( $country );

		if ( ! $rules->resale_allowed ) {
			// Nothing else is worth reporting: no ask price makes this listable.
			return ValidationResult::fail(
				array(
					'tm_market_blocked' => __(
						'Ticket resale is not permitted for events in this country.',
						'ticket-marketplace'
					),
				)
			);
		}

		$errors = array_merge(
			$errors,
			$this->validate_tier_and_price( $listing, $event, $rules ),
			$this->validate_disclosure( $listing, $rules ),
			$this->validate_quantity( $listing ),
			$this->validate_limits( $listing, $rules ),
			$this->validate_seller( $listing ),
			$this->validate_barcode( $listing )
		);

		return array() === $errors ? ValidationResult::pass() : ValidationResult::fail( $errors );
	}

	/**
	 * Re-check a listing at the moment of purchase.
	 *
	 * Deliberately narrower than validate(): a rule tightening after listing
	 * should stop the sale, but a seller's later verification lapse or an
	 * unrelated field drifting out of spec should not strand a buyer mid-cart.
	 */
	public function validate_for_purchase( Listing $listing ): ValidationResult {
		$event = EventRecord::find( $listing->event_id );

		if ( null === $event ) {
			return ValidationResult::fail(
				array( 'tm_unknown_event' => __( 'This listing is no longer available.', 'ticket-marketplace' ) )
			);
		}

		if ( $event->has_ended() ) {
			return ValidationResult::fail(
				array( 'tm_event_ended' => __( 'This event has already taken place.', 'ticket-marketplace' ) )
			);
		}

		if ( ! $listing->is_purchasable() ) {
			return ValidationResult::fail(
				array( 'tm_not_purchasable' => __( 'This listing is no longer available.', 'ticket-marketplace' ) )
			);
		}

		$rules = $this->rules->rules_for( $event->country() );

		if ( ! $rules->resale_allowed ) {
			return ValidationResult::fail(
				array(
					'tm_market_blocked' => __(
						'Ticket resale is not permitted for events in this country.',
						'ticket-marketplace'
					),
				)
			);
		}

		$ceiling = $rules->price_ceiling_minor( $listing->face_value_minor );

		if ( null !== $ceiling && $listing->ask_price_minor > $ceiling ) {
			return ValidationResult::fail(
				array(
					'tm_price_above_cap' => __(
						'This listing exceeds the resale price cap for its market and cannot be purchased.',
						'ticket-marketplace'
					),
				)
			);
		}

		return ValidationResult::pass();
	}

	/**
	 * @return array<string, string>
	 */
	private function validate_tier_and_price( Listing $listing, EventRecord $event, MarketRules $rules ): array {
		$errors = array();
		$tier   = $event->tier( $listing->tier_id );

		if ( null === $tier ) {
			$errors['tm_unknown_tier'] = __( 'Select which ticket type you are selling.', 'ticket-marketplace' );

			return $errors;
		}

		if ( $tier['face_value_minor'] <= 0 ) {
			// Without a trusted face value a cap cannot be enforced at all.
			$errors['tm_missing_face_value'] = __(
				'This ticket type has no face value recorded yet, so it cannot be listed. Please contact support.',
				'ticket-marketplace'
			);

			return $errors;
		}

		if ( $listing->face_value_minor !== $tier['face_value_minor'] ) {
			$errors['tm_face_value_mismatch'] = __(
				'The face value does not match the selected ticket type.',
				'ticket-marketplace'
			);
		}

		if ( $listing->ask_price_minor <= 0 ) {
			$errors['tm_invalid_price'] = __( 'Enter the price you want for the ticket.', 'ticket-marketplace' );

			return $errors;
		}

		$ceiling = $rules->price_ceiling_minor( $tier['face_value_minor'] );

		if ( null !== $ceiling && $listing->ask_price_minor > $ceiling ) {
			$errors['tm_price_above_cap'] = sprintf(
				/* translators: %s: formatted maximum price. */
				__( 'The most you can ask for this ticket is %s.', 'ticket-marketplace' ),
				wp_strip_all_tags(
					wc_price(
						$ceiling / 100,
						array( 'currency' => $event->currency() )
					)
				)
			);
		}

		return $errors;
	}

	/**
	 * @return array<string, string>
	 */
	private function validate_disclosure( Listing $listing, MarketRules $rules ): array {
		if ( $rules->require_seat_disclosure && '' === trim( $listing->seat_info ) ) {
			return array(
				'tm_seat_info_required' => __(
					'This market requires you to state the block, row and seat number.',
					'ticket-marketplace'
				),
			);
		}

		return array();
	}

	/**
	 * @return array<string, string>
	 */
	private function validate_quantity( Listing $listing ): array {
		if ( $listing->quantity < 1 ) {
			return array( 'tm_invalid_quantity' => __( 'List at least one ticket.', 'ticket-marketplace' ) );
		}

		if ( $listing->quantity_sold > $listing->quantity ) {
			return array(
				'tm_quantity_below_sold' => __(
					'You cannot reduce the quantity below the number already sold.',
					'ticket-marketplace'
				),
			);
		}

		return array();
	}

	/**
	 * @return array<string, string>
	 */
	private function validate_limits( Listing $listing, MarketRules $rules ): array {
		if ( null === $rules->max_listings_per_seller_event ) {
			return array();
		}

		$existing = $this->listings->count_for_seller_event( $listing->seller_id, $listing->event_id );

		// An edit re-counts itself, so only new listings consume a slot.
		if ( $listing->id > 0 ) {
			--$existing;
		}

		if ( $existing >= $rules->max_listings_per_seller_event ) {
			return array(
				'tm_listing_limit' => sprintf(
					/* translators: %d: maximum number of listings. */
					__( 'You can have at most %d listings for this event.', 'ticket-marketplace' ),
					$rules->max_listings_per_seller_event
				),
			);
		}

		return array();
	}

	/**
	 * @return array<string, string>
	 */
	private function validate_seller( Listing $listing ): array {
		$seller = $this->sellers->find( $listing->seller_id );

		if ( null === $seller ) {
			return array(
				'tm_seller_not_registered' => __(
					'Set up your seller account before listing a ticket.',
					'ticket-marketplace'
				),
			);
		}

		if ( ! $seller->can_receive_payouts() ) {
			return array(
				'tm_seller_not_verified' => __(
					'Finish verifying your payout details before listing a ticket.',
					'ticket-marketplace'
				),
			);
		}

		return array();
	}

	/**
	 * @return array<string, string>
	 */
	private function validate_barcode( Listing $listing ): array {
		$duplicate = array(
			'tm_duplicate_barcode' => __(
				'This ticket has already been listed. Each ticket can only be listed once.',
				'ticket-marketplace'
			),
		);

		if ( null !== $listing->barcode_hash && '' !== $listing->barcode_hash
			&& $this->listings->barcode_exists( $listing->event_id, $listing->barcode_hash, $listing->id ) ) {
			return $duplicate;
		}

		/*
		 * The file hash catches what the barcode check cannot: a ticket whose
		 * barcode would not extract, uploaded a second time. Extraction failures
		 * are legitimate and go to manual review, but an identical file is the
		 * same ticket either way.
		 */
		if ( null !== $listing->file_hash && '' !== $listing->file_hash
			&& $this->listings->file_hash_exists( $listing->event_id, $listing->file_hash, $listing->id ) ) {
			return $duplicate;
		}

		return array();
	}
}
