<?php
/**
 * Projects listings onto hidden WooCommerce products.
 *
 * The listing row is the source of truth; the product is a one-way projection
 * that exists so checkout, tax, order state and refunds come from WooCommerce
 * instead of being rebuilt. Nothing should ever write listing data back from
 * the product.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Listing;

use TicketMarketplace\Event\EventRecord;

defined( 'ABSPATH' ) || exit;

final class ProductMirror {

	public const LISTING_META = '_tm_listing_id';

	public function __construct( private readonly ListingRepository $listings ) {}

	public function register(): void {
		// Keep mirrored products out of the shop, search and REST listings.
		add_action( 'woocommerce_product_query', array( $this, 'exclude_from_queries' ) );
		add_filter( 'woocommerce_product_is_visible', array( $this, 'filter_visibility' ), 10, 2 );

		// A listing that is no longer purchasable must not be buyable via a
		// stale cart or a direct add-to-cart URL.
		add_filter( 'woocommerce_is_purchasable', array( $this, 'filter_purchasable' ), 10, 2 );
	}

	/**
	 * Create or update the product for a listing.
	 *
	 * @return int|\WP_Error Product ID.
	 */
	public function sync( Listing $listing ): int|\WP_Error {
		$event = $listing->event();

		if ( null === $event ) {
			return new \WP_Error( 'tm_unknown_event', __( 'The listing has no valid event.', 'ticket-marketplace' ) );
		}

		$product = null !== $listing->product_id ? wc_get_product( $listing->product_id ) : null;

		if ( ! $product instanceof \WC_Product ) {
			$product = new \WC_Product_Simple();
		}

		$product->set_name( $this->build_title( $listing, $event ) );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'hidden' );
		$product->set_virtual( true );

		/*
		 * Not a WooCommerce downloadable. Woo's download handler grants access
		 * on order status alone, whereas a ticket file must also require that
		 * the listing passed moderation. Delivery goes through our own handler.
		 */
		$product->set_downloadable( false );

		$product->set_regular_price( (string) $listing->ask_price() );
		$product->set_price( (string) $listing->ask_price() );
		$product->set_sold_individually( false );

		/*
		 * Stock is mirrored so Woo blocks an obviously-unavailable add to cart
		 * early, but it is not the authority. The listing table's conditional
		 * UPDATE is, because two simultaneous checkouts can both pass a Woo
		 * stock check and oversell a ticket that exists exactly once.
		 */
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $listing->quantity_available() );
		$product->set_backorders( 'no' );
		$product->set_stock_status( $listing->quantity_available() > 0 ? 'instock' : 'outofstock' );

		$product->update_meta_data( self::LISTING_META, $listing->id );
		$product->update_meta_data( '_tm_event_id', $listing->event_id );
		$product->update_meta_data( '_tm_seller_id', $listing->seller_id );

		$product_id = $product->save();

		if ( ! is_int( $product_id ) || $product_id <= 0 ) {
			return new \WP_Error( 'tm_product_sync_failed', __( 'The listing product could not be saved.', 'ticket-marketplace' ) );
		}

		if ( $listing->product_id !== $product_id ) {
			$listing->product_id = $product_id;
			$this->listings->save( $listing );
		}

		return $product_id;
	}

	/**
	 * Take a listing's product off sale without deleting order history.
	 *
	 * Products are drafted rather than trashed because past orders still
	 * reference them, and a trashed product degrades the buyer's order view.
	 */
	public function unpublish( Listing $listing ): void {
		if ( null === $listing->product_id ) {
			return;
		}

		$product = wc_get_product( $listing->product_id );

		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$product->set_status( 'draft' );
		$product->set_stock_status( 'outofstock' );
		$product->save();
	}

	/**
	 * Build the product title shown in cart, checkout and order emails.
	 */
	private function build_title( Listing $listing, EventRecord $event ): string {
		$parts = array( $event->title() );

		$tier = $event->tier( $listing->tier_id );

		if ( null !== $tier ) {
			$parts[] = $tier['label'];
		}

		if ( '' !== trim( $listing->seat_info ) ) {
			$parts[] = $listing->seat_info;
		}

		return implode( ' — ', $parts );
	}

	/**
	 * @param \WP_Query $query Product query.
	 */
	public function exclude_from_queries( $query ): void {
		if ( ! $query instanceof \WP_Query ) {
			return;
		}

		$meta_query = $query->get( 'meta_query' );
		$meta_query = is_array( $meta_query ) ? $meta_query : array();

		$meta_query[] = array(
			'key'     => self::LISTING_META,
			'compare' => 'NOT EXISTS',
		);

		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * @param bool $visible    Whether Woo considers the product visible.
	 * @param int  $product_id Product ID.
	 */
	public function filter_visibility( $visible, $product_id ): bool {
		if ( '' !== (string) get_post_meta( (int) $product_id, self::LISTING_META, true ) ) {
			return false;
		}

		return (bool) $visible;
	}

	/**
	 * @param bool        $purchasable Whether Woo considers the product purchasable.
	 * @param \WC_Product $product     Product being checked.
	 */
	public function filter_purchasable( $purchasable, $product ): bool {
		if ( ! $product instanceof \WC_Product ) {
			return (bool) $purchasable;
		}

		$listing_id = (int) $product->get_meta( self::LISTING_META );

		if ( $listing_id <= 0 ) {
			return (bool) $purchasable;
		}

		$listing = $this->listings->find( $listing_id );

		if ( null === $listing ) {
			return false;
		}

		return $listing->is_purchasable();
	}
}
