<?php
/**
 * Connects WooCommerce's cart and order lifecycle to listings and escrow.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Checkout;

use TicketMarketplace\Compliance\ListingValidator;
use TicketMarketplace\Escrow\EscrowManager;
use TicketMarketplace\Escrow\PayoutRepository;
use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Listing\ListingRepository;

defined( 'ABSPATH' ) || exit;

final class CheckoutIntegration {

	public const ITEM_LISTING_META = '_tm_listing_id';
	public const ITEM_SELLER_META  = '_tm_seller_id';
	public const ITEM_EVENT_META   = '_tm_event_id';

	public function __construct(
		private readonly ListingRepository $listings,
		private readonly ListingValidator $validator,
		private readonly PayoutRepository $payouts,
		private readonly EscrowManager $escrow
	) {}

	public function register(): void {
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart' ), 10, 3 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'validate_cart_items' ) );

		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'attach_listing_to_line_item' ), 10, 4 );

		// Both hooks fire for a paid order depending on gateway; the payout
		// creation is idempotent so double-firing is harmless.
		add_action( 'woocommerce_payment_complete', array( $this, 'handle_order_paid' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'handle_order_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'handle_order_paid' ) );

		add_action( 'woocommerce_order_status_cancelled', array( $this, 'handle_order_reversed' ) );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'handle_order_reversed' ) );
		add_action( 'woocommerce_order_status_failed', array( $this, 'handle_order_reversed' ) );

		// Surface event and seat details in the cart, checkout and emails.
		add_filter( 'woocommerce_get_item_data', array( $this, 'display_cart_item_meta' ), 10, 2 );
	}

	/**
	 * Refuse to add a listing to the cart when it is no longer sellable.
	 *
	 * @param bool $passed     Whether Woo would allow the add.
	 * @param int  $product_id Product being added.
	 * @param int  $quantity   Quantity requested.
	 */
	public function validate_add_to_cart( $passed, $product_id, $quantity ): bool {
		if ( ! $passed ) {
			return false;
		}

		$listing = $this->listings->find_by_product( (int) $product_id );

		if ( null === $listing ) {
			return true;
		}

		$result = $this->validator->validate_for_purchase( $listing );

		if ( ! $result->is_valid() ) {
			wc_add_notice( $result->first_message(), 'error' );

			return false;
		}

		if ( $listing->quantity_available() < (int) $quantity ) {
			wc_add_notice(
				__( 'There are not that many tickets left in this listing.', 'ticket-marketplace' ),
				'error'
			);

			return false;
		}

		return true;
	}

	/**
	 * Re-check every listing in the cart before checkout proceeds.
	 *
	 * A listing for a festival can sit in a cart, or live on the site, for
	 * months. The compliance rules and the listing's own state will have moved
	 * on, so the cart is not trusted.
	 */
	public function validate_cart_items(): void {
		if ( ! function_exists( 'WC' ) || null === WC()->cart ) {
			return;
		}

		foreach ( WC()->cart->get_cart() as $item ) {
			$product_id = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			$listing    = $this->listings->find_by_product( $product_id );

			if ( null === $listing ) {
				continue;
			}

			$result = $this->validator->validate_for_purchase( $listing );

			if ( ! $result->is_valid() ) {
				wc_add_notice( $result->first_message(), 'error' );

				continue;
			}

			$quantity = isset( $item['quantity'] ) ? (int) $item['quantity'] : 1;

			if ( $listing->quantity_available() < $quantity ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: listing title. */
						__( 'Only %s is still available in the quantity you asked for.', 'ticket-marketplace' ),
						esc_html( $this->listing_label( $listing ) )
					),
					'error'
				);
			}
		}
	}

	/**
	 * Stamp the listing onto the order line.
	 *
	 * The line item is the durable record of which listing was sold. Product
	 * meta is not enough: products are mutable projections and a listing can be
	 * edited or unpublished after the sale.
	 *
	 * @param \WC_Order_Item_Product $item          Line item being built.
	 * @param string                 $cart_item_key Cart key.
	 * @param array<string, mixed>   $values        Cart item values.
	 * @param \WC_Order              $order         Order being created.
	 */
	public function attach_listing_to_line_item( $item, $cart_item_key, $values, $order ): void {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}

		$product_id = (int) $item->get_product_id();
		$listing    = $this->listings->find_by_product( $product_id );

		if ( null === $listing ) {
			return;
		}

		$item->add_meta_data( self::ITEM_LISTING_META, $listing->id, true );
		$item->add_meta_data( self::ITEM_SELLER_META, $listing->seller_id, true );
		$item->add_meta_data( self::ITEM_EVENT_META, $listing->event_id, true );

		$event = $listing->event();

		if ( null !== $event ) {
			// Visible meta, so the buyer's order and emails show what they bought
			// even if the listing is later removed.
			$item->add_meta_data( __( 'Event', 'ticket-marketplace' ), $event->title(), true );

			$starts_at = $event->starts_at();

			if ( null !== $starts_at ) {
				$item->add_meta_data(
					__( 'Event date', 'ticket-marketplace' ),
					date_i18n( get_option( 'date_format' ), $starts_at ),
					true
				);
			}
		}

		if ( '' !== trim( $listing->seat_info ) ) {
			$item->add_meta_data( __( 'Seat', 'ticket-marketplace' ), $listing->seat_info, true );
		}
	}

	/**
	 * Claim stock and record what is owed, once the buyer has paid.
	 *
	 * @param int $order_id Order that was paid.
	 */
	public function handle_order_paid( $order_id ): void {
		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$listing_id = (int) $item->get_meta( self::ITEM_LISTING_META );

			if ( $listing_id <= 0 ) {
				continue;
			}

			// Already accounted for. Woo fires these transitions more than once.
			if ( null !== $this->payouts->find_by_order_item( (int) $item_id ) ) {
				continue;
			}

			$listing = $this->listings->find( $listing_id );

			if ( null === $listing ) {
				continue;
			}

			$quantity = max( 1, (int) $item->get_quantity() );

			/*
			 * Claim stock through the conditional UPDATE rather than trusting
			 * Woo's stock check. Two buyers can clear Woo's check on the same
			 * single ticket; only one can win this.
			 */
			if ( ! $this->listings->claim_quantity( $listing_id, $quantity ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: %d: listing ID. */
						__( 'Ticket Marketplace: listing %d was no longer available. This line needs a refund.', 'ticket-marketplace' ),
						$listing_id
					)
				);

				$this->log(
					sprintf( 'Oversell prevented on order %d, listing %d', $order->get_id(), $listing_id )
				);

				continue;
			}

			/*
			 * Re-check after claiming. Two concurrent runs of this handler can
			 * both clear the check above and both claim stock, which would leave
			 * a ticket reserved twice against one payout and permanently
			 * unavailable. The unique index means only one payout can exist, so
			 * whoever finds one here gives their claim back.
			 */
			if ( null !== $this->payouts->find_by_order_item( (int) $item_id ) ) {
				$this->listings->release_quantity( $listing_id, $quantity );

				continue;
			}

			$gross_minor = (int) round( (float) $item->get_total() * 100 );

			$payout = $this->escrow->record_sale(
				$order->get_id(),
				(int) $item_id,
				$listing,
				$quantity,
				$gross_minor
			);

			if ( is_wp_error( $payout ) ) {
				// The stock claim already succeeded, so give it back rather than
				// leaving a ticket both unsold and unavailable.
				$this->listings->release_quantity( $listing_id, $quantity );
				$this->log( 'Could not record payout: ' . $payout->get_error_message() );

				continue;
			}

			$this->mark_sold_out_if_exhausted( $listing_id );
		}
	}

	/**
	 * Give stock back and cancel what was owed.
	 *
	 * @param int $order_id Order that was cancelled, refunded or failed.
	 */
	public function handle_order_reversed( $order_id ): void {
		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		foreach ( $this->payouts->find_by_order( $order->get_id() ) as $payout ) {
			if ( ! $this->escrow->cancel( $payout ) ) {
				// Money already left. A reversal against the seller's balance is
				// an operator decision, not something to attempt automatically.
				$order->add_order_note(
					sprintf(
						/* translators: %d: payout ID. */
						__( 'Ticket Marketplace: payout %d was already released and needs a manual reversal.', 'ticket-marketplace' ),
						$payout->id
					)
				);

				continue;
			}

			$this->listings->release_quantity( $payout->listing_id, $payout->quantity );
			$this->reactivate_if_available( $payout->listing_id );
		}
	}

	/**
	 * Show event and seat details on cart and checkout lines.
	 *
	 * @param array<int, array<string, string>> $data Existing item data.
	 * @param array<string, mixed>              $item Cart item.
	 * @return array<int, array<string, string>>
	 */
	public function display_cart_item_meta( $data, $item ): array {
		$data       = is_array( $data ) ? $data : array();
		$product_id = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
		$listing    = $this->listings->find_by_product( $product_id );

		if ( null === $listing ) {
			return $data;
		}

		$event = $listing->event();

		if ( null !== $event ) {
			$data[] = array(
				'key'   => __( 'Event', 'ticket-marketplace' ),
				'value' => $event->title(),
			);

			$venue = trim( $event->venue() . ' ' . $event->city() );

			if ( '' !== $venue ) {
				$data[] = array(
					'key'   => __( 'Venue', 'ticket-marketplace' ),
					'value' => $venue,
				);
			}
		}

		if ( '' !== trim( $listing->seat_info ) ) {
			$data[] = array(
				'key'   => __( 'Seat', 'ticket-marketplace' ),
				'value' => $listing->seat_info,
			);
		}

		return $data;
	}

	/**
	 * Flip an exhausted listing to sold out and take its product off sale.
	 */
	private function mark_sold_out_if_exhausted( int $listing_id ): void {
		$listing = $this->listings->find( $listing_id );

		if ( null === $listing || $listing->quantity_available() > 0 ) {
			return;
		}

		$listing->status = Listing::STATUS_SOLD_OUT;
		$this->listings->save( $listing );

		$this->sync_product( $listing );
	}

	/**
	 * Put a sold-out listing back on sale after stock was returned.
	 */
	private function reactivate_if_available( int $listing_id ): void {
		$listing = $this->listings->find( $listing_id );

		if ( null === $listing || Listing::STATUS_SOLD_OUT !== $listing->status ) {
			return;
		}

		if ( $listing->quantity_available() <= 0 ) {
			return;
		}

		$event = EventRecord::find( $listing->event_id );

		if ( null === $event || $event->has_ended() ) {
			// Nothing to sell any more; leave it closed.
			return;
		}

		$listing->status = Listing::STATUS_ACTIVE;
		$this->listings->save( $listing );

		$this->sync_product( $listing );
	}

	/**
	 * Keep the mirrored product's stock in step with the listing.
	 */
	private function sync_product( Listing $listing ): void {
		if ( null === $listing->product_id ) {
			return;
		}

		$product = wc_get_product( $listing->product_id );

		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$available = $listing->quantity_available();

		$product->set_stock_quantity( $available );
		$product->set_stock_status( $available > 0 ? 'instock' : 'outofstock' );
		$product->save();
	}

	private function listing_label( Listing $listing ): string {
		$event = $listing->event();

		return null !== $event ? $event->title() : sprintf( '#%d', $listing->id );
	}

	private function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'ticket-marketplace' ) );
		}
	}
}
