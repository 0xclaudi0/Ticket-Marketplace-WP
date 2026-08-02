<?php
/**
 * Creating and moderating listings.
 *
 * The one place a listing is brought into existence, so file custody, barcode
 * extraction, compliance validation and product mirroring cannot be done in a
 * different order or skipped by a new caller.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Listing;

use TicketMarketplace\Compliance\ListingValidator;
use TicketMarketplace\Delivery\BarcodeExtractor;
use TicketMarketplace\Delivery\ProtectedStorage;
use TicketMarketplace\Delivery\TicketFileStore;
use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Event\Sanitizer;

defined( 'ABSPATH' ) || exit;

final class ListingService {

	public function __construct(
		private readonly ListingRepository $listings,
		private readonly ListingValidator $validator,
		private readonly ProductMirror $mirror,
		private readonly TicketFileStore $files,
		private readonly BarcodeExtractor $barcodes
	) {}

	/**
	 * Create a listing from a seller's submission.
	 *
	 * @param int                  $seller_id Seller creating the listing.
	 * @param array<string, mixed> $input     Raw form values.
	 * @param array<string, mixed> $file      One entry from $_FILES.
	 */
	public function create( int $seller_id, array $input, array $file ): Listing|\WP_Error {
		$event_id = isset( $input['event_id'] ) ? (int) $input['event_id'] : 0;
		$event    = EventRecord::find( $event_id );

		if ( null === $event ) {
			return new \WP_Error(
				'tm_unknown_event',
				__( 'Choose the event your ticket is for.', 'ticket-marketplace' )
			);
		}

		$tier_id = isset( $input['tier_id'] ) ? sanitize_key( (string) $input['tier_id'] ) : '';
		$tier    = $event->tier( $tier_id );

		if ( null === $tier ) {
			return new \WP_Error(
				'tm_unknown_tier',
				__( 'Choose which type of ticket you are selling.', 'ticket-marketplace' )
			);
		}

		$ask_minor = Sanitizer::money_to_minor( $input['ask_price'] ?? '' );

		if ( null === $ask_minor ) {
			return new \WP_Error(
				'tm_invalid_price',
				__( 'Enter the price you want for the ticket.', 'ticket-marketplace' )
			);
		}

		$listing = new Listing(
			event_id: $event->id,
			seller_id: $seller_id,
			tier_id: $tier['id'],
			currency: $event->currency(),
			face_value_minor: $tier['face_value_minor'],
			ask_price_minor: $ask_minor,
			quantity: max( 1, (int) ( $input['quantity'] ?? 1 ) ),
			// Every listing waits for a human. The file-handoff model has no
			// cryptographic guarantee, so review is the control.
			status: Listing::STATUS_ACTIVE,
			moderation_state: Listing::MODERATION_PENDING,
			seat_info: isset( $input['seat_info'] ) ? sanitize_text_field( (string) $input['seat_info'] ) : ''
		);

		/*
		 * The file is stored before validation so its barcode can be extracted
		 * and checked for duplicates as part of the same decision. If anything
		 * downstream fails, the stored file is removed again below.
		 */
		$stored = $this->files->accept( $file );

		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		$listing->file_path = $stored['path'];
		$listing->file_name = $stored['name'];

		$absolute = ProtectedStorage::resolve( $stored['path'] );

		if ( null !== $absolute ) {
			$barcode = $this->barcodes->extract( $absolute );

			if ( null !== $barcode ) {
				$listing->barcode_hash = $this->barcodes->hash( $barcode );
			}

			$listing->file_hash = $this->barcodes->file_hash( $absolute );
		}

		$validation = $this->validator->validate( $listing );

		if ( ! $validation->is_valid() ) {
			$this->files->delete( $listing->file_path );

			return $validation->to_wp_error();
		}

		$saved = $this->listings->save( $listing );

		if ( is_wp_error( $saved ) ) {
			$this->files->delete( $listing->file_path );

			return $saved;
		}

		/*
		 * No product until a moderator approves. Mirroring at creation would
		 * put an unreviewed ticket one direct add-to-cart URL away from being
		 * bought, even with the purchasable filter as a backstop.
		 */

		/**
		 * Fires after a seller submits a listing for review.
		 *
		 * @param Listing $listing Newly created listing.
		 */
		do_action( 'tm_listing_submitted', $listing );

		return $listing;
	}

	/**
	 * Approve a listing and put it on sale.
	 */
	public function approve( Listing $listing, int $moderator_id, string $note = '' ): Listing|\WP_Error {
		// Re-validate at approval: the listing may have sat in the queue while
		// the event sold out, ended, or its market rules changed.
		$validation = $this->validator->validate( $listing );

		if ( ! $validation->is_valid() ) {
			return $validation->to_wp_error();
		}

		$listing->moderation_state = Listing::MODERATION_APPROVED;
		$listing->moderation_note  = $note;
		$listing->moderated_by     = $moderator_id;
		$listing->moderated_at     = current_time( 'mysql', true );

		if ( Listing::STATUS_DRAFT === $listing->status ) {
			$listing->status = Listing::STATUS_ACTIVE;
		}

		$saved = $this->listings->save( $listing );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$product_id = $this->mirror->sync( $listing );

		if ( is_wp_error( $product_id ) ) {
			return $product_id;
		}

		/**
		 * Fires when a listing goes on sale.
		 *
		 * @param Listing $listing Approved listing.
		 */
		do_action( 'tm_listing_approved', $listing );

		return $listing;
	}

	/**
	 * Reject a listing and destroy the uploaded file.
	 *
	 * The file is deleted rather than kept: a rejected ticket is either invalid
	 * or fraudulent, and holding somebody's ticket barcode after refusing to
	 * sell it serves no purpose.
	 */
	public function reject( Listing $listing, int $moderator_id, string $reason ): Listing|\WP_Error {
		$listing->moderation_state = Listing::MODERATION_REJECTED;
		$listing->moderation_note  = $reason;
		$listing->moderated_by     = $moderator_id;
		$listing->moderated_at     = current_time( 'mysql', true );
		$listing->status           = Listing::STATUS_DELISTED;

		$saved = $this->listings->save( $listing );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$this->mirror->unpublish( $listing );

		if ( '' !== $listing->file_path ) {
			$this->files->delete( $listing->file_path );
		}

		/**
		 * Fires when a listing is rejected.
		 *
		 * @param Listing $listing Rejected listing.
		 * @param string  $reason  Operator's reason.
		 */
		do_action( 'tm_listing_rejected', $listing, $reason );

		return $listing;
	}

	/**
	 * Withdraw a listing at the seller's request.
	 *
	 * Refused once any of it has sold: the buyer has a contract and the seller
	 * cannot walk away from it by pressing a button.
	 */
	public function delist( Listing $listing ): Listing|\WP_Error {
		if ( $listing->quantity_sold > 0 ) {
			return new \WP_Error(
				'tm_already_sold',
				__( 'This listing has already sold and cannot be withdrawn. Contact support if there is a problem.', 'ticket-marketplace' )
			);
		}

		$listing->status = Listing::STATUS_DELISTED;

		$saved = $this->listings->save( $listing );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$this->mirror->unpublish( $listing );

		return $listing;
	}

	/**
	 * Close listings for events that have already happened.
	 *
	 * Runs on the same schedule as the escrow release. Without it, an old
	 * listing stays "active" forever and clutters both seller dashboards and
	 * the per-event listing ceiling.
	 *
	 * @return int Number of listings expired.
	 */
	public function expire_past_events( int $limit = 200 ): int {
		$expired = 0;

		$candidates = $this->listings->query(
			array(
				'status' => array( Listing::STATUS_ACTIVE, Listing::STATUS_SOLD_OUT ),
				'limit'  => $limit,
			)
		);

		foreach ( $candidates as $listing ) {
			$event = EventRecord::find( $listing->event_id );

			if ( null !== $event && ! $event->has_ended() ) {
				continue;
			}

			$listing->status = Listing::STATUS_EXPIRED;
			$this->listings->save( $listing );
			$this->mirror->unpublish( $listing );

			++$expired;
		}

		return $expired;
	}
}
