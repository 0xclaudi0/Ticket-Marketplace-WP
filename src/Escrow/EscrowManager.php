<?php
/**
 * Holds buyers' money until after the event, then pays the seller.
 *
 * The model is Stripe Connect *separate charges and transfers*: the buyer's
 * payment lands in the platform balance at checkout and no transfer exists
 * until this class creates one, a day after the event has ended.
 *
 * Two alternatives were rejected. Delaying payouts on the connected account
 * caps at 90 days, and festival tickets sell further out than that. Stripe's
 * funds_segregation feature is preview-only, available in ten countries, and
 * incompatible with cross-border payouts, which a worldwide marketplace needs.
 *
 * The upside of holding funds is that a pre-release refund costs only the
 * processing fee, so every other decision here leans on that.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Escrow;

use TicketMarketplace\Commission\CommissionPolicy;
use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Listing\ListingRepository;
use TicketMarketplace\Seller\SellerRepository;
use TicketMarketplace\Stripe\PayoutGateway;

defined( 'ABSPATH' ) || exit;

final class EscrowManager {

	public function __construct(
		private readonly PayoutRepository $payouts,
		private readonly ListingRepository $listings,
		private readonly SellerRepository $sellers,
		private readonly CommissionPolicy $commission,
		private readonly PayoutGateway $gateway
	) {}

	/**
	 * Record what is owed for one sold order line.
	 *
	 * The commission breakdown is frozen onto the row here. Recomputing it at
	 * payout time would let an admin editing the default rate change what a
	 * seller is owed for a sale that already happened.
	 *
	 * @param int     $order_id      Order the line belongs to.
	 * @param int     $order_item_id Line item.
	 * @param Listing $listing       Listing that was sold.
	 * @param int     $quantity      Tickets sold on this line.
	 * @param int     $gross_minor   What the buyer paid for the line, in minor units.
	 */
	public function record_sale(
		int $order_id,
		int $order_item_id,
		Listing $listing,
		int $quantity,
		int $gross_minor
	): Payout|\WP_Error {
		$split = $this->commission->split_for_listing( $listing, $gross_minor );

		$payout = new Payout(
			order_id: $order_id,
			order_item_id: $order_item_id,
			listing_id: $listing->id,
			seller_id: $listing->seller_id,
			event_id: $listing->event_id,
			currency: '' !== $listing->currency ? $listing->currency : get_woocommerce_currency(),
			quantity: max( 1, $quantity ),
			gross_minor: $split->gross_minor,
			commission_minor: $split->commission_minor,
			net_minor: $split->net_minor,
			rate_basis_points: $split->rate->basis_points,
			rate_fixed_minor: $split->rate->fixed_minor,
			rate_source: $split->rate->source,
			status: Payout::STATUS_PENDING,
			release_after: $this->release_date_for( $listing->event_id )
		);

		$created = $this->payouts->create( $payout );

		if ( ! is_wp_error( $created ) ) {
			/*
			 * DAC7 counters are incremented at the moment of sale, not at
			 * payout. Reporting obligations attach to the transaction, and the
			 * data cannot be reconstructed later if it was never recorded.
			 */
			$this->sellers->record_sale(
				$listing->seller_id,
				$split->gross_minor,
				(int) gmdate( 'Y', time() )
			);

			/**
			 * Fires once a sale has been recorded against a seller.
			 *
			 * @param Payout  $created Payout row.
			 * @param Listing $listing Listing that sold.
			 */
			do_action( 'tm_sale_recorded', $created, $listing );
		}

		return $created;
	}

	/**
	 * When the seller becomes eligible for payment.
	 *
	 * Returns null when the event has no usable end time, which leaves the
	 * payout un-releasable rather than payable immediately. An operator has to
	 * fix the event date; the failure mode is a delayed payout, not money out
	 * of the door before the ticket was used.
	 */
	public function release_date_for( int $event_id ): ?string {
		$event = EventRecord::find( $event_id );

		if ( null === $event ) {
			return null;
		}

		$ends_at = $event->ends_at();

		if ( null === $ends_at ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', $ends_at + Payout::RELEASE_DELAY );
	}

	/**
	 * Release every payout that is due.
	 *
	 * @param int      $limit Maximum payouts per run.
	 * @param int|null $now   Override the clock, for tests.
	 * @return array{released: int, failed: int, skipped: int}
	 */
	public function release_due( int $limit = 100, ?int $now = null ): array {
		$summary = array(
			'released' => 0,
			'failed'   => 0,
			'skipped'  => 0,
		);

		foreach ( $this->payouts->find_due( $limit, $now ) as $payout ) {
			$result = $this->release( $payout );

			if ( true === $result ) {
				++$summary['released'];
			} elseif ( is_wp_error( $result ) ) {
				++$summary['failed'];
			} else {
				++$summary['skipped'];
			}
		}

		return $summary;
	}

	/**
	 * Transfer one payout to its seller.
	 *
	 * @return true|false|\WP_Error True on transfer, false when skipped, WP_Error on failure.
	 */
	public function release( Payout $payout ): bool|\WP_Error {
		$seller = $this->sellers->find( $payout->seller_id );

		if ( null === $seller || ! $seller->can_receive_payouts() ) {
			// Not an error worth retrying on a timer: the seller has to finish
			// verification before anything can move.
			$this->freeze(
				$payout,
				__( 'Seller cannot currently receive payouts.', 'ticket-marketplace' )
			);

			return false;
		}

		if ( ! $this->gateway->is_configured() ) {
			return new \WP_Error(
				'tm_gateway_not_configured',
				__( 'Cannot release payouts: the payment gateway is not configured.', 'ticket-marketplace' )
			);
		}

		// Take ownership before calling out, so an overlapping run cannot also
		// pick this row up.
		if ( ! $this->payouts->claim_for_release( $payout->id ) ) {
			return false;
		}

		$claimed = $this->payouts->find( $payout->id );

		if ( null === $claimed ) {
			return false;
		}

		$transfer = $this->gateway->create_transfer(
			$seller->stripe_account_id,
			$claimed->net_minor,
			$claimed->currency,
			$claimed->idempotency_key(),
			array(
				'tm_payout_id'  => (string) $claimed->id,
				'tm_order_id'   => (string) $claimed->order_id,
				'tm_listing_id' => (string) $claimed->listing_id,
				'tm_event_id'   => (string) $claimed->event_id,
			)
		);

		if ( is_wp_error( $transfer ) ) {
			/*
			 * A transient failure goes back to pending so the next run retries
			 * with the same idempotency key. Once the attempt budget is spent
			 * it stops retrying and waits for an operator, because a rate that
			 * Stripe keeps rejecting will not fix itself.
			 */
			$claimed->status     = $claimed->attempts >= Payout::MAX_ATTEMPTS
				? Payout::STATUS_FAILED
				: Payout::STATUS_PENDING;
			$claimed->last_error = $transfer->get_error_message();

			$this->payouts->save( $claimed );
			$this->log( 'Payout transfer failed for payout ' . $claimed->id, $transfer );

			return $transfer;
		}

		$claimed->status      = Payout::STATUS_RELEASED;
		$claimed->released_at = current_time( 'mysql', true );
		$claimed->transfer_id = (string) ( $transfer['id'] ?? '' );
		$claimed->last_error  = null;

		$this->payouts->save( $claimed );

		/**
		 * Fires after a seller has been paid.
		 *
		 * @param Payout $claimed Released payout.
		 */
		do_action( 'tm_payout_released', $claimed );

		return true;
	}

	/**
	 * Stop a payout from being released.
	 */
	public function freeze( Payout $payout, string $reason ): bool {
		$payout->status     = Payout::STATUS_FROZEN;
		$payout->last_error = $reason;

		return $this->payouts->save( $payout );
	}

	/**
	 * Return a frozen payout to the release queue.
	 */
	public function unfreeze( Payout $payout ): bool {
		if ( Payout::STATUS_FROZEN !== $payout->status ) {
			return false;
		}

		$payout->status     = Payout::STATUS_PENDING;
		$payout->last_error = null;

		return $this->payouts->save( $payout );
	}

	/**
	 * Open a buyer dispute, blocking release.
	 *
	 * The dispute window sits inside the pre-release hold by design, so an
	 * upheld dispute is refunded out of money the platform still holds rather
	 * than clawed back from a seller who has already been paid.
	 */
	public function open_dispute( Payout $payout, string $reason ): bool|\WP_Error {
		if ( Payout::STATUS_RELEASED === $payout->status ) {
			return new \WP_Error(
				'tm_already_released',
				__( 'This payout has already been sent to the seller.', 'ticket-marketplace' )
			);
		}

		if ( Payout::STATUS_REFUNDED === $payout->status ) {
			return new \WP_Error(
				'tm_already_refunded',
				__( 'This order has already been refunded.', 'ticket-marketplace' )
			);
		}

		$payout->dispute_state     = Payout::DISPUTE_OPEN;
		$payout->dispute_reason    = $reason;
		$payout->dispute_opened_at = current_time( 'mysql', true );

		$saved = $this->payouts->save( $payout );

		if ( $saved ) {
			/**
			 * Fires when a buyer opens a dispute.
			 *
			 * @param Payout $payout Disputed payout.
			 */
			do_action( 'tm_dispute_opened', $payout );
		}

		return $saved;
	}

	/**
	 * Resolve a dispute.
	 *
	 * @param bool $upheld True to side with the buyer and withhold the payout.
	 */
	public function resolve_dispute( Payout $payout, bool $upheld ): bool {
		$payout->dispute_state       = $upheld ? Payout::DISPUTE_UPHELD : Payout::DISPUTE_REJECTED;
		$payout->dispute_resolved_at = current_time( 'mysql', true );

		if ( $upheld ) {
			// The buyer gets their money back, so the seller is owed nothing and
			// the listing's stock returns for an honest relist.
			$payout->status    = Payout::STATUS_REFUNDED;
			$payout->net_minor = 0;
			$this->listings->release_quantity( $payout->listing_id, $payout->quantity );
		} else {
			$payout->dispute_state = Payout::DISPUTE_NONE;
			$payout->status        = Payout::STATUS_PENDING;
		}

		$saved = $this->payouts->save( $payout );

		if ( $saved ) {
			/**
			 * Fires once a dispute has been decided.
			 *
			 * @param Payout $payout Payout in question.
			 * @param bool   $upheld Whether the buyer won.
			 */
			do_action( 'tm_dispute_resolved', $payout, $upheld );
		}

		return $saved;
	}

	/**
	 * Cancel what is owed, e.g. when an order is refunded or cancelled.
	 *
	 * Returns false once the money has left, because at that point a refund is
	 * a reversal against the seller's account rather than a bookkeeping change
	 * and needs an operator.
	 */
	public function cancel( Payout $payout ): bool {
		if ( Payout::STATUS_RELEASED === $payout->status ) {
			return false;
		}

		$payout->status    = Payout::STATUS_REFUNDED;
		$payout->net_minor = 0;

		return $this->payouts->save( $payout );
	}

	private function log( string $message, \WP_Error $error ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error(
				$message . ': ' . $error->get_error_message(),
				array( 'source' => 'ticket-marketplace' )
			);
		}
	}
}
