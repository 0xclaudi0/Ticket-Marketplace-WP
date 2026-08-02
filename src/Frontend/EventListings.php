<?php
/**
 * Buyer-facing display of listings, and event browsing.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Frontend;

use TicketMarketplace\Event\EventPostType;
use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Listing\ListingRepository;

defined( 'ABSPATH' ) || exit;

final class EventListings {

	public function __construct( private readonly ListingRepository $listings ) {}

	public function register(): void {
		add_filter( 'the_content', array( $this, 'append_listings_to_event' ) );
		add_shortcode( 'tm_events', array( $this, 'render_events_shortcode' ) );
		add_shortcode( 'tm_listings', array( $this, 'render_listings_shortcode' ) );

		// Blocked markets are hidden entirely rather than shown and refused at
		// checkout, which would be a worse experience and a worse legal posture.
		add_action( 'pre_get_posts', array( $this, 'hide_blocked_events' ) );
	}

	/**
	 * Show the tickets for sale underneath an event's description.
	 *
	 * @param string $content Post content.
	 */
	public function append_listings_to_event( $content ): string {
		$content = is_string( $content ) ? $content : '';

		if ( ! is_singular( EventPostType::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$event = EventRecord::find( get_the_ID() );

		if ( null === $event ) {
			return $content;
		}

		return $content . $this->render_listings_for_event( $event );
	}

	/**
	 * `[tm_listings event_id="12"]`
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public function render_listings_shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'event_id' => '0' ), is_array( $atts ) ? $atts : array(), 'tm_listings' );

		$event = EventRecord::find( (int) $atts['event_id'] );

		return null === $event ? '' : $this->render_listings_for_event( $event );
	}

	/**
	 * `[tm_events limit="20" country="GB"]`
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public function render_events_shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'limit'   => '20',
				'country' => '',
				'city'    => '',
				'search'  => '',
			),
			is_array( $atts ) ? $atts : array(),
			'tm_events'
		);

		$query = array(
			'post_type'      => EventPostType::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => max( 1, min( 100, (int) $atts['limit'] ) ),
			'orderby'        => 'meta_value',
			'meta_key'       => EventRecord::META_STARTS_AT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'order'          => 'ASC',
			'meta_query'     => array(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		);

		/*
		 * Filters come from the shortcode, but a visitor-supplied search term is
		 * accepted too so a site can drop this on a page and have a working
		 * search without extra code.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['tm_search'] )
			? sanitize_text_field( wp_unslash( (string) $_GET['tm_search'] ) )
			: (string) $atts['search'];

		if ( '' !== $search ) {
			$query['s'] = $search;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$country = isset( $_GET['tm_country'] )
			? sanitize_text_field( wp_unslash( (string) $_GET['tm_country'] ) )
			: (string) $atts['country'];

		if ( '' !== $country ) {
			$query['meta_query'][] = array(
				'key'   => EventRecord::META_COUNTRY,
				'value' => strtoupper( substr( $country, 0, 2 ) ),
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$city = isset( $_GET['tm_city'] )
			? sanitize_text_field( wp_unslash( (string) $_GET['tm_city'] ) )
			: (string) $atts['city'];

		if ( '' !== $city ) {
			$query['meta_query'][] = array(
				'key'     => EventRecord::META_CITY,
				'value'   => $city,
				'compare' => 'LIKE',
			);
		}

		$posts = get_posts( $query );
		$html  = $this->render_search_form( $search, $country, $city );

		$rows = array();

		foreach ( $posts as $post ) {
			$event = EventRecord::find( $post->ID );

			if ( null === $event || $event->has_ended() ) {
				continue;
			}

			if ( ! $this->is_market_open( $event ) ) {
				continue;
			}

			$available = $this->available_count( $event->id );
			$cheapest  = $this->cheapest_price( $event->id );

			$rows[] = sprintf(
				'<li class="tm-event"><a href="%s"><strong>%s</strong></a><br /><span>%s</span><br /><span>%s</span></li>',
				esc_url( (string) get_permalink( $post ) ),
				esc_html( $event->title() ),
				esc_html( $this->describe_when_where( $event ) ),
				0 === $available
					? esc_html__( 'No tickets available', 'ticket-marketplace' )
					: esc_html(
						sprintf(
							/* translators: 1: number of tickets, 2: lowest price. */
							_n( '%1$d ticket from %2$s', '%1$d tickets from %2$s', $available, 'ticket-marketplace' ),
							$available,
							wp_strip_all_tags( wc_price( $cheapest / 100, array( 'currency' => $event->currency() ) ) )
						)
					)
			);
		}

		if ( array() === $rows ) {
			return $html . '<p>' . esc_html__( 'No events found.', 'ticket-marketplace' ) . '</p>';
		}

		return $html . '<ul class="tm-events">' . implode( '', $rows ) . '</ul>';
	}

	private function render_search_form( string $search, string $country, string $city ): string {
		return sprintf(
			'<form class="tm-event-search" method="get">'
			. '<input type="search" name="tm_search" value="%s" placeholder="%s" />'
			. '<input type="text" name="tm_city" value="%s" placeholder="%s" />'
			. '<input type="text" name="tm_country" value="%s" maxlength="2" placeholder="%s" />'
			. '<button type="submit">%s</button></form>',
			esc_attr( $search ),
			esc_attr__( 'Artist, team or event', 'ticket-marketplace' ),
			esc_attr( $city ),
			esc_attr__( 'City', 'ticket-marketplace' ),
			esc_attr( $country ),
			esc_attr__( 'Country', 'ticket-marketplace' ),
			esc_html__( 'Search', 'ticket-marketplace' )
		);
	}

	/**
	 * Render the purchasable listings for one event.
	 */
	private function render_listings_for_event( EventRecord $event ): string {
		if ( ! $this->is_market_open( $event ) ) {
			return sprintf(
				'<p class="tm-blocked">%s</p>',
				esc_html__( 'Ticket resale is not available for events in this country.', 'ticket-marketplace' )
			);
		}

		if ( $event->has_ended() ) {
			return sprintf(
				'<p class="tm-ended">%s</p>',
				esc_html__( 'This event has already taken place.', 'ticket-marketplace' )
			);
		}

		$listings = $this->listings->query(
			array(
				'event_id'         => $event->id,
				'purchasable_only' => true,
				'orderby'          => 'ask_price_minor',
				'order'            => 'ASC',
				'limit'            => 100,
			)
		);

		if ( array() === $listings ) {
			return sprintf(
				'<h2>%s</h2><p>%s</p>',
				esc_html__( 'Tickets', 'ticket-marketplace' ),
				esc_html__( 'No tickets are for sale right now. Check back soon.', 'ticket-marketplace' )
			);
		}

		$rows = array();

		foreach ( $listings as $listing ) {
			$rows[] = $this->render_listing_row( $event, $listing );
		}

		return sprintf(
			'<h2>%s</h2><table class="tm-listings shop_table"><tbody>%s</tbody></table><p class="tm-guarantee">%s</p>',
			esc_html__( 'Tickets', 'ticket-marketplace' ),
			implode( '', $rows ),
			esc_html__(
				'Every ticket is checked before it goes on sale, and the seller is not paid until the day after the event.',
				'ticket-marketplace'
			)
		);
	}

	private function render_listing_row( EventRecord $event, Listing $listing ): string {
		$tier = $event->tier( $listing->tier_id );

		$cell = sprintf(
			'<td><strong>%s</strong>%s</td><td>%s</td>',
			esc_html( null !== $tier ? $tier['label'] : $listing->tier_id ),
			'' !== $listing->seat_info ? '<br /><small>' . esc_html( $listing->seat_info ) . '</small>' : '',
			wp_kses_post( wc_price( $listing->ask_price(), array( 'currency' => $listing->currency ) ) )
		);

		$button = '';

		if ( null !== $listing->product_id ) {
			$product = wc_get_product( $listing->product_id );

			if ( $product instanceof \WC_Product && $product->is_purchasable() ) {
				$button = sprintf(
					'<a href="%s" class="button" rel="nofollow">%s</a>',
					esc_url( (string) $product->add_to_cart_url() ),
					esc_html__( 'Buy', 'ticket-marketplace' )
				);
			}
		}

		return '<tr>' . $cell . '<td>' . $button . '</td></tr>';
	}

	/**
	 * Keep events from blocked markets out of ordinary queries.
	 *
	 * @param \WP_Query $query Query being prepared.
	 */
	public function hide_blocked_events( $query ): void {
		if ( ! $query instanceof \WP_Query || is_admin() ) {
			return;
		}

		if ( ! $query->is_post_type_archive( EventPostType::POST_TYPE ) && ! $query->is_search() ) {
			return;
		}

		$blocked = \TicketMarketplace\plugin()->rules()->blocked_countries();

		if ( array() === $blocked ) {
			return;
		}

		$meta_query = $query->get( 'meta_query' );
		$meta_query = is_array( $meta_query ) ? $meta_query : array();

		/*
		 * NOT IN alone would drop events with no country set, because a missing
		 * meta row cannot satisfy a comparison. The OR NOT EXISTS branch keeps
		 * those visible; they are unconfigured rather than blocked.
		 */
		$meta_query[] = array(
			'relation' => 'OR',
			array(
				'key'     => EventRecord::META_COUNTRY,
				'value'   => $blocked,
				'compare' => 'NOT IN',
			),
			array(
				'key'     => EventRecord::META_COUNTRY,
				'compare' => 'NOT EXISTS',
			),
		);

		$query->set( 'meta_query', $meta_query );
	}

	private function is_market_open( EventRecord $event ): bool {
		return \TicketMarketplace\plugin()->rules()->rules_for( $event->country() )->resale_allowed;
	}

	private function available_count( int $event_id ): int {
		$total = 0;

		foreach ( $this->listings->query( array( 'event_id' => $event_id, 'purchasable_only' => true, 'limit' => 200 ) ) as $listing ) {
			$total += $listing->quantity_available();
		}

		return $total;
	}

	private function cheapest_price( int $event_id ): int {
		$listings = $this->listings->query(
			array(
				'event_id'         => $event_id,
				'purchasable_only' => true,
				'orderby'          => 'ask_price_minor',
				'order'            => 'ASC',
				'limit'            => 1,
			)
		);

		return array() === $listings ? 0 : $listings[0]->ask_price_minor;
	}

	private function describe_when_where( EventRecord $event ): string {
		$parts = array();

		$starts_at = $event->starts_at();

		if ( null !== $starts_at ) {
			$parts[] = date_i18n( get_option( 'date_format' ), $starts_at );
		}

		$where = trim( $event->venue() . ', ' . $event->city(), ', ' );

		if ( '' !== $where ) {
			$parts[] = $where;
		}

		return implode( ' · ', $parts );
	}
}
