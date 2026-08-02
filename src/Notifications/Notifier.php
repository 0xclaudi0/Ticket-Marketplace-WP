<?php
/**
 * Transactional email for the events people actually need to know about.
 *
 * Deliberately plain wp_mail rather than WC_Email subclasses. These messages go
 * to sellers about listings and payouts, which are not WooCommerce order
 * emails, and registering them in Woo's email settings would suggest they can
 * be switched off. A seller not being told their listing was rejected, or that
 * money has moved, is a support ticket either way.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Notifications;

use TicketMarketplace\Escrow\Payout;
use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Seller\SellerDashboard;

defined( 'ABSPATH' ) || exit;

final class Notifier {

	public function register(): void {
		add_action( 'tm_listing_submitted', array( $this, 'on_listing_submitted' ) );
		add_action( 'tm_listing_approved', array( $this, 'on_listing_approved' ) );
		add_action( 'tm_listing_rejected', array( $this, 'on_listing_rejected' ), 10, 2 );
		add_action( 'tm_sale_recorded', array( $this, 'on_sale_recorded' ), 10, 2 );
		add_action( 'tm_payout_released', array( $this, 'on_payout_released' ) );
		add_action( 'tm_dispute_opened', array( $this, 'on_dispute_opened' ) );
		add_action( 'tm_dispute_resolved', array( $this, 'on_dispute_resolved' ), 10, 2 );
	}

	public function on_listing_submitted( Listing $listing ): void {
		$this->to_seller(
			$listing->seller_id,
			__( 'We have your ticket', 'ticket-marketplace' ),
			array(
				__( 'Thanks for listing your ticket.', 'ticket-marketplace' ),
				sprintf(
					/* translators: %s: event name. */
					__( 'Event: %s', 'ticket-marketplace' ),
					$this->event_title( $listing->event_id )
				),
				__( 'We check every ticket before it goes on sale. We will email you once that is done, usually within a day.', 'ticket-marketplace' ),
			)
		);

		$this->to_moderators(
			__( 'A ticket is waiting for review', 'ticket-marketplace' ),
			array(
				sprintf(
					/* translators: 1: listing ID, 2: event name. */
					__( 'Listing #%1$d for %2$s needs a decision.', 'ticket-marketplace' ),
					$listing->id,
					$this->event_title( $listing->event_id )
				),
				admin_url( 'edit.php?post_type=tm_event&page=tm-moderation' ),
			)
		);
	}

	public function on_listing_approved( Listing $listing ): void {
		$this->to_seller(
			$listing->seller_id,
			__( 'Your ticket is on sale', 'ticket-marketplace' ),
			array(
				sprintf(
					/* translators: %s: event name. */
					__( 'Your ticket for %s is now listed.', 'ticket-marketplace' ),
					$this->event_title( $listing->event_id )
				),
				__( 'You will be paid the day after the event, once the buyer has been able to use the ticket.', 'ticket-marketplace' ),
				$this->account_url( SellerDashboard::ENDPOINT_LISTINGS ),
			)
		);
	}

	/**
	 * @param Listing $listing Rejected listing.
	 * @param string  $reason  Why it was rejected.
	 */
	public function on_listing_rejected( Listing $listing, string $reason ): void {
		$this->to_seller(
			$listing->seller_id,
			__( 'We could not list your ticket', 'ticket-marketplace' ),
			array(
				sprintf(
					/* translators: %s: event name. */
					__( 'We were not able to list your ticket for %s.', 'ticket-marketplace' ),
					$this->event_title( $listing->event_id )
				),
				sprintf(
					/* translators: %s: reason given by the reviewer. */
					__( 'Reason: %s', 'ticket-marketplace' ),
					$reason
				),
				__( 'The file you uploaded has been deleted. You are welcome to try again.', 'ticket-marketplace' ),
			)
		);
	}

	/**
	 * @param Payout  $payout  Recorded payout.
	 * @param Listing $listing Listing that sold.
	 */
	public function on_sale_recorded( Payout $payout, Listing $listing ): void {
		$this->to_seller(
			$payout->seller_id,
			__( 'Your ticket sold', 'ticket-marketplace' ),
			array(
				sprintf(
					/* translators: 1: event name, 2: net amount. */
					__( 'Your ticket for %1$s has sold. You will receive %2$s.', 'ticket-marketplace' ),
					$this->event_title( $listing->event_id ),
					$this->money( $payout->net(), $payout->currency )
				),
				null !== $payout->release_after
					? sprintf(
						/* translators: %s: date the payout is due. */
						__( 'Payment is scheduled for %s, the day after the event.', 'ticket-marketplace' ),
						$payout->release_after
					)
					: __( 'Payment will be scheduled once the event date is confirmed.', 'ticket-marketplace' ),
				$this->account_url( SellerDashboard::ENDPOINT_EARNINGS ),
			)
		);
	}

	public function on_payout_released( Payout $payout ): void {
		$this->to_seller(
			$payout->seller_id,
			__( 'We have sent your payment', 'ticket-marketplace' ),
			array(
				sprintf(
					/* translators: %s: amount paid. */
					__( '%s is on its way to your bank account.', 'ticket-marketplace' ),
					$this->money( $payout->net(), $payout->currency )
				),
				__( 'How long it takes to arrive depends on your bank, usually one to two working days.', 'ticket-marketplace' ),
			)
		);
	}

	public function on_dispute_opened( Payout $payout ): void {
		$this->to_seller(
			$payout->seller_id,
			__( 'A buyer has reported a problem', 'ticket-marketplace' ),
			array(
				__( 'A buyer has reported a problem with a ticket you sold, so the payment is on hold while we look into it.', 'ticket-marketplace' ),
				sprintf(
					/* translators: %s: the buyer's stated reason. */
					__( 'What they told us: %s', 'ticket-marketplace' ),
					(string) $payout->dispute_reason
				),
				__( 'We will be in touch. You do not need to do anything yet.', 'ticket-marketplace' ),
			)
		);

		$this->to_moderators(
			__( 'A ticket sale is disputed', 'ticket-marketplace' ),
			array(
				sprintf(
					/* translators: 1: payout ID, 2: order ID. */
					__( 'Payout #%1$d on order %2$d is disputed and will not release until resolved.', 'ticket-marketplace' ),
					$payout->id,
					$payout->order_id
				),
				(string) $payout->dispute_reason,
				admin_url( 'edit.php?post_type=tm_event&page=tm-payouts&status=disputed' ),
			)
		);
	}

	/**
	 * @param Payout $payout Payout in question.
	 * @param bool   $upheld Whether the buyer won.
	 */
	public function on_dispute_resolved( Payout $payout, bool $upheld ): void {
		$lines = $upheld
			? array(
				__( 'We have refunded the buyer for a ticket you sold, so this sale will not be paid out.', 'ticket-marketplace' ),
				__( 'If you think this is wrong, reply to this email and we will take another look.', 'ticket-marketplace' ),
			)
			: array(
				__( 'We have looked into the problem a buyer reported and your payment is back on schedule.', 'ticket-marketplace' ),
			);

		$this->to_seller( $payout->seller_id, __( 'Update on the reported problem', 'ticket-marketplace' ), $lines );
	}

	/**
	 * @param string[] $lines Body paragraphs.
	 */
	private function to_seller( int $seller_id, string $subject, array $lines ): void {
		$user = get_userdata( $seller_id );

		if ( ! $user instanceof \WP_User || '' === $user->user_email ) {
			return;
		}

		$this->send( $user->user_email, $subject, $lines );
	}

	/**
	 * @param string[] $lines Body paragraphs.
	 */
	private function to_moderators( string $subject, array $lines ): void {
		/**
		 * Where operational notifications go.
		 *
		 * @param string $email Defaults to the site admin address.
		 */
		$email = apply_filters( 'tm_moderator_email', (string) get_option( 'admin_email' ) );

		if ( '' === $email ) {
			return;
		}

		$this->send( $email, $subject, $lines );
	}

	/**
	 * @param string[] $lines Body paragraphs.
	 */
	private function send( string $email, string $subject, array $lines ): void {
		$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );

		$body = implode( "\n\n", array_filter( array_map( 'trim', $lines ) ) );

		/**
		 * Adjust a marketplace notification before it is sent.
		 *
		 * @param array{to: string, subject: string, body: string} $mail Message parts.
		 */
		$mail = apply_filters(
			'tm_notification',
			array(
				'to'      => $email,
				'subject' => sprintf( '[%s] %s', $site, $subject ),
				'body'    => $body,
			)
		);

		if ( ! is_array( $mail ) || empty( $mail['to'] ) ) {
			return;
		}

		wp_mail( (string) $mail['to'], (string) $mail['subject'], (string) $mail['body'] );
	}

	private function event_title( int $event_id ): string {
		$event = EventRecord::find( $event_id );

		return null !== $event ? $event->title() : __( 'your event', 'ticket-marketplace' );
	}

	private function money( float $amount, string $currency ): string {
		return wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) );
	}

	private function account_url( string $endpoint ): string {
		return function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( $endpoint ) : '';
	}
}
