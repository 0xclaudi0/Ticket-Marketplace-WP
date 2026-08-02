<?php
/**
 * Serves ticket files to the people entitled to them.
 *
 * Access is decided here rather than by the web server, because entitlement is
 * not a property of the file. A buyer may have the file only once their order is
 * paid, and only while the listing has cleared moderation. A moderator may see
 * any pending file. Nobody else may see anything.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Delivery;

use TicketMarketplace\Escrow\PayoutRepository;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Listing\ListingRepository;

defined( 'ABSPATH' ) || exit;

final class DeliveryHandler {

	private const QUERY_VAR = 'tm_ticket';

	/**
	 * How long a signed link stays valid.
	 *
	 * Short enough that a link pasted into a chat or leaked through a referrer
	 * header is useless by the time anyone finds it, long enough to survive a
	 * slow mobile download.
	 */
	public const LINK_TTL = 900;

	public function __construct(
		private readonly ListingRepository $listings,
		private readonly PayoutRepository $payouts
	) {}

	public function register(): void {
		add_action( 'init', array( $this, 'maybe_serve' ), 5 );
	}

	/**
	 * Build a signed, expiring URL for a listing's ticket file.
	 *
	 * @param int    $listing_id Listing whose file is wanted.
	 * @param string $context    Either 'buyer' or 'moderate'.
	 */
	public function signed_url( int $listing_id, string $context = 'buyer' ): string {
		$expires = time() + self::LINK_TTL;

		return add_query_arg(
			array(
				self::QUERY_VAR => $listing_id,
				'context'       => $context,
				'expires'       => $expires,
				'signature'     => $this->signature( $listing_id, $context, $expires ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Serve a ticket file if the request is for one.
	 */
	public function maybe_serve(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}

		$listing_id = (int) $_GET[ self::QUERY_VAR ];
		$context    = isset( $_GET['context'] ) ? sanitize_key( (string) $_GET['context'] ) : 'buyer';
		$expires    = isset( $_GET['expires'] ) ? (int) $_GET['expires'] : 0;
		$signature  = isset( $_GET['signature'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['signature'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $listing_id <= 0 ) {
			$this->deny( 400, __( 'Invalid ticket request.', 'ticket-marketplace' ) );
		}

		if ( $expires < time() ) {
			$this->deny( 403, __( 'This download link has expired. Please reload the page for a new one.', 'ticket-marketplace' ) );
		}

		// hash_equals, not ==, so the comparison does not leak the signature
		// one byte at a time through timing.
		if ( ! hash_equals( $this->signature( $listing_id, $context, $expires ), $signature ) ) {
			$this->deny( 403, __( 'This download link is not valid.', 'ticket-marketplace' ) );
		}

		$listing = $this->listings->find( $listing_id );

		if ( null === $listing || '' === $listing->file_path ) {
			$this->deny( 404, __( 'Ticket not found.', 'ticket-marketplace' ) );
		}

		if ( ! $this->is_entitled( $listing, $context ) ) {
			$this->deny( 403, __( 'You do not have access to this ticket.', 'ticket-marketplace' ) );
		}

		$path = ProtectedStorage::resolve( $listing->file_path );

		if ( null === $path ) {
			$this->deny( 404, __( 'Ticket file is missing.', 'ticket-marketplace' ) );
		}

		$this->stream( $path, $listing );
	}

	/**
	 * Decide whether the current user may have this file.
	 */
	private function is_entitled( Listing $listing, string $context ): bool {
		if ( 'moderate' === $context ) {
			// Reviewers must see the file before it is approved; that is the
			// whole point of the queue.
			return current_user_can( 'tm_moderate_listings' );
		}

		$user_id = get_current_user_id();

		if ( 0 === $user_id ) {
			return false;
		}

		// A seller can always retrieve their own upload.
		if ( $user_id === $listing->seller_id ) {
			return true;
		}

		/*
		 * A buyer needs a paid order for this listing. Both conditions matter:
		 * an unpaid order must not release the ticket, and an unapproved
		 * listing must not either, even if somehow paid for.
		 */
		if ( Listing::MODERATION_APPROVED !== $listing->moderation_state ) {
			return false;
		}

		foreach ( $this->payouts->query( array( 'listing_id' => $listing->id, 'limit' => 200 ) ) as $payout ) {
			$order = wc_get_order( $payout->order_id );

			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			if ( (int) $order->get_customer_id() !== $user_id ) {
				continue;
			}

			if ( ! $order->is_paid() ) {
				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * Send the file.
	 */
	private function stream( string $path, Listing $listing ): void {
		$size = filesize( $path );
		$type = (string) ( wp_check_filetype( $path )['type'] ?? 'application/octet-stream' );
		$name = '' !== $listing->file_name ? $listing->file_name : basename( $path );

		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( $name ) . '"' );

		if ( is_int( $size ) ) {
			header( 'Content-Length: ' . $size );
		}

		// Stop a PDF viewer or proxy from second-guessing the declared type.
		header( 'X-Content-Type-Options: nosniff' );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.readfile_readfile
		exit;
	}

	/**
	 * HMAC over the request, keyed on the site's auth salt.
	 */
	private function signature( int $listing_id, string $context, int $expires ): string {
		return hash_hmac(
			'sha256',
			sprintf( 'tm_ticket|%d|%s|%d', $listing_id, $context, $expires ),
			wp_salt( 'auth' )
		);
	}

	private function deny( int $status, string $message ): void {
		wp_die(
			esc_html( $message ),
			esc_html__( 'Ticket unavailable', 'ticket-marketplace' ),
			array( 'response' => $status )
		);
	}
}
