<?php
/**
 * Seller and buyer self-service, inside WooCommerce's My Account area.
 *
 * Reuses Woo's account endpoints rather than building a separate portal, so
 * sellers get the existing login, navigation and theme styling for free.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Seller;

use TicketMarketplace\Delivery\DeliveryHandler;
use TicketMarketplace\Escrow\Payout;
use TicketMarketplace\Escrow\PayoutRepository;
use TicketMarketplace\Event\EventPostType;
use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Listing\ListingRepository;
use TicketMarketplace\Listing\ListingService;
use TicketMarketplace\Installer;

defined( 'ABSPATH' ) || exit;

final class SellerDashboard {

	public const ENDPOINT_SELL     = 'sell-tickets';
	public const ENDPOINT_LISTINGS = 'my-listings';
	public const ENDPOINT_EARNINGS = 'earnings';

	public function __construct(
		private readonly ListingRepository $listings,
		private readonly ListingService $service,
		private readonly SellerRepository $sellers,
		private readonly PayoutRepository $payouts,
		private readonly ConnectOnboarding $onboarding,
		private readonly DeliveryHandler $delivery
	) {}

	public function register(): void {
		add_action( 'init', array( $this, 'add_endpoints' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_items' ) );

		add_action( 'woocommerce_account_' . self::ENDPOINT_SELL . '_endpoint', array( $this, 'render_sell' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT_LISTINGS . '_endpoint', array( $this, 'render_listings' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT_EARNINGS . '_endpoint', array( $this, 'render_earnings' ) );

		add_action( 'template_redirect', array( $this, 'handle_submissions' ) );

		// Buyers get their tickets and the dispute button on the order page.
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_buyer_tickets' ) );
	}

	public function add_endpoints(): void {
		foreach ( array( self::ENDPOINT_SELL, self::ENDPOINT_LISTINGS, self::ENDPOINT_EARNINGS ) as $endpoint ) {
			add_rewrite_endpoint( $endpoint, EP_ROOT | EP_PAGES );
		}

		/*
		 * Activation cannot usefully flush rewrites for these: the endpoints are
		 * registered on init, which has already run by the time the activation
		 * hook fires. So activation leaves a flag and the flush happens here, on
		 * the first init after the endpoints exist.
		 */
		if ( get_option( Installer::FLUSH_FLAG ) ) {
			delete_option( Installer::FLUSH_FLAG );
			flush_rewrite_rules();
		}
	}

	/**
	 * @param array<string, string> $items Existing menu items.
	 * @return array<string, string>
	 */
	public function add_menu_items( $items ): array {
		$items = is_array( $items ) ? $items : array();

		// Insert before the logout link so it stays last.
		$logout = array();

		if ( isset( $items['customer-logout'] ) ) {
			$logout = array( 'customer-logout' => $items['customer-logout'] );
			unset( $items['customer-logout'] );
		}

		$items[ self::ENDPOINT_SELL ]     = __( 'Sell a ticket', 'ticket-marketplace' );
		$items[ self::ENDPOINT_LISTINGS ] = __( 'My listings', 'ticket-marketplace' );
		$items[ self::ENDPOINT_EARNINGS ] = __( 'Earnings', 'ticket-marketplace' );

		return array_merge( $items, $logout );
	}

	/**
	 * The listing form.
	 */
	public function render_sell(): void {
		$user_id = get_current_user_id();
		$seller  = $this->sellers->find( $user_id );

		$this->render_notices();

		if ( null === $seller || ! $seller->can_receive_payouts() ) {
			// Verification first. A ticket sold by somebody we cannot pay turns
			// into a support case and a refund, so the listing is blocked before
			// it exists rather than at payout time.
			echo '<h2>' . esc_html__( 'Set up payouts first', 'ticket-marketplace' ) . '</h2>';
			echo '<p>' . esc_html__(
				'Before you can list a ticket we need to verify your identity and bank details. This is handled by Stripe and takes a few minutes.',
				'ticket-marketplace'
			) . '</p>';

			printf(
				'<p><a class="button" href="%s">%s</a></p>',
				esc_url( $this->onboarding->start_url() ),
				esc_html__( 'Verify my details', 'ticket-marketplace' )
			);

			return;
		}

		$events = $this->sellable_events();

		if ( array() === $events ) {
			echo '<p>' . esc_html__( 'There are no events open for resale right now.', 'ticket-marketplace' ) . '</p>';

			return;
		}

		echo '<h2>' . esc_html__( 'Sell a ticket', 'ticket-marketplace' ) . '</h2>';

		printf(
			'<form method="post" enctype="multipart/form-data" action="%s">',
			esc_url( wc_get_account_endpoint_url( self::ENDPOINT_SELL ) )
		);

		wp_nonce_field( 'tm_create_listing', 'tm_listing_nonce' );

		echo '<p class="form-row form-row-wide"><label for="tm_event_id">'
			. esc_html__( 'Event', 'ticket-marketplace' )
			. '</label><select id="tm_event_id" name="event_id" class="input-text" required>';

		foreach ( $events as $event ) {
			$starts_at = $event->starts_at();

			printf(
				'<option value="%d">%s</option>',
				(int) $event->id,
				esc_html(
					$event->title()
					. ( null !== $starts_at ? ' — ' . date_i18n( get_option( 'date_format' ), $starts_at ) : '' )
				)
			);
		}

		echo '</select></p>';

		/*
		 * Tier options for every event are rendered up front and filtered by a
		 * small inline script. Face values differ per event, and a seller
		 * picking a tier from the wrong event would break the price cap.
		 */
		echo '<p class="form-row form-row-wide"><label for="tm_tier_id">'
			. esc_html__( 'Ticket type', 'ticket-marketplace' )
			. '</label><select id="tm_tier_id" name="tier_id" class="input-text" required>';

		foreach ( $events as $event ) {
			foreach ( $event->tiers() as $tier ) {
				printf(
					'<option value="%s" data-event="%d">%s — %s</option>',
					esc_attr( $tier['id'] ),
					(int) $event->id,
					esc_html( $tier['label'] ),
					esc_html(
						wp_strip_all_tags(
							wc_price( $tier['face_value_minor'] / 100, array( 'currency' => $event->currency() ) )
						)
					)
				);
			}
		}

		echo '</select></p>';

		printf(
			'<p class="form-row form-row-first"><label for="tm_ask_price">%s</label>'
			. '<input type="text" id="tm_ask_price" name="ask_price" class="input-text" inputmode="decimal" required /></p>',
			esc_html__( 'Your price per ticket', 'ticket-marketplace' )
		);

		printf(
			'<p class="form-row form-row-last"><label for="tm_quantity">%s</label>'
			. '<input type="number" id="tm_quantity" name="quantity" class="input-text" value="1" min="1" max="10" /></p>',
			esc_html__( 'How many', 'ticket-marketplace' )
		);

		printf(
			'<p class="form-row form-row-wide"><label for="tm_seat_info">%s</label>'
			. '<input type="text" id="tm_seat_info" name="seat_info" class="input-text" placeholder="%s" /></p>',
			esc_html__( 'Block, row and seat', 'ticket-marketplace' ),
			esc_attr__( 'e.g. Block A, Row 4, Seat 12', 'ticket-marketplace' )
		);

		printf(
			'<p class="form-row form-row-wide"><label for="tm_ticket_file">%s</label>'
			. '<input type="file" id="tm_ticket_file" name="ticket_file" accept=".pdf,.png,.jpg,.jpeg" required />'
			. '<span class="description">%s</span></p>',
			esc_html__( 'Your ticket', 'ticket-marketplace' ),
			esc_html__( 'PDF, PNG or JPEG, up to 10 MB. We check every ticket before it goes on sale.', 'ticket-marketplace' )
		);

		printf(
			'<p>%s</p>',
			esc_html__(
				'Your ticket is reviewed before it appears for sale. You are paid the day after the event, once the buyer has been able to use it.',
				'ticket-marketplace'
			)
		);

		printf(
			'<p><button type="submit" class="button" name="tm_create_listing" value="1">%s</button></p>',
			esc_html__( 'Submit for review', 'ticket-marketplace' )
		);

		echo '</form>';

		$this->render_tier_filter_script();
	}

	/**
	 * Show only the tiers belonging to the selected event.
	 */
	private function render_tier_filter_script(): void {
		?>
		<script>
		( function () {
			var events = document.getElementById( 'tm_event_id' );
			var tiers = document.getElementById( 'tm_tier_id' );

			if ( ! events || ! tiers ) {
				return;
			}

			var all = Array.prototype.slice.call( tiers.options );

			function sync() {
				var selected = events.value;
				tiers.innerHTML = '';

				all.filter( function ( option ) {
					return option.getAttribute( 'data-event' ) === selected;
				} ).forEach( function ( option ) {
					tiers.appendChild( option );
				} );
			}

			events.addEventListener( 'change', sync );
			sync();
		}() );
		</script>
		<?php
	}

	/**
	 * The seller's own listings.
	 */
	public function render_listings(): void {
		$this->render_notices();

		$rows = $this->listings->query(
			array(
				'seller_id' => get_current_user_id(),
				'orderby'   => 'created_at',
				'order'     => 'DESC',
				'limit'     => 100,
			)
		);

		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'You have not listed any tickets yet.', 'ticket-marketplace' ) . '</p>';

			return;
		}

		echo '<table class="woocommerce-orders-table shop_table"><thead><tr>';
		echo '<th>' . esc_html__( 'Event', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Price', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'ticket-marketplace' ) . '</th>';
		echo '<th></th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $listing ) {
			$event = EventRecord::find( $listing->event_id );

			echo '<tr>';

			printf(
				'<td>%s<br /><small>%s</small></td>',
				esc_html( null !== $event ? $event->title() : __( 'Unknown event', 'ticket-marketplace' ) ),
				esc_html( $listing->seat_info )
			);

			printf(
				'<td>%s<br /><small>%s</small></td>',
				wp_kses_post( wc_price( $listing->ask_price(), array( 'currency' => $listing->currency ) ) ),
				esc_html(
					sprintf(
						/* translators: 1: sold count, 2: total quantity. */
						__( '%1$d of %2$d sold', 'ticket-marketplace' ),
						$listing->quantity_sold,
						$listing->quantity
					)
				)
			);

			printf(
				'<td>%s<br /><small>%s</small></td>',
				esc_html( $this->describe_status( $listing ) ),
				esc_html( $listing->moderation_note )
			);

			echo '<td>';

			if ( 0 === $listing->quantity_sold && Listing::STATUS_DELISTED !== $listing->status
				&& Listing::STATUS_EXPIRED !== $listing->status ) {
				printf(
					'<form method="post" action="%s">%s<input type="hidden" name="listing_id" value="%d" />'
					. '<button type="submit" name="tm_delist_listing" value="1" class="button">%s</button></form>',
					esc_url( wc_get_account_endpoint_url( self::ENDPOINT_LISTINGS ) ),
					wp_nonce_field( 'tm_delist_listing', 'tm_delist_nonce', true, false ),
					(int) $listing->id,
					esc_html__( 'Withdraw', 'ticket-marketplace' )
				);
			}

			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Earnings, split into what is held and what has been paid.
	 */
	public function render_earnings(): void {
		$this->render_notices();

		$user_id  = get_current_user_id();
		$seller   = $this->sellers->find( $user_id );
		$totals   = $this->payouts->totals_for_seller( $user_id );
		$currency = get_woocommerce_currency();

		echo '<h2>' . esc_html__( 'Earnings', 'ticket-marketplace' ) . '</h2>';

		if ( null !== $seller && ! $seller->can_receive_payouts() ) {
			printf(
				'<p class="woocommerce-info">%s <a href="%s">%s</a></p>',
				esc_html__( 'Your payout details are not verified yet, so nothing can be sent to you.', 'ticket-marketplace' ),
				esc_url( $this->onboarding->start_url() ),
				esc_html__( 'Finish verification', 'ticket-marketplace' )
			);
		}

		$labels = array(
			Payout::STATUS_PENDING   => __( 'Held until after the event', 'ticket-marketplace' ),
			Payout::STATUS_RELEASING => __( 'Being sent', 'ticket-marketplace' ),
			Payout::STATUS_RELEASED  => __( 'Paid out', 'ticket-marketplace' ),
			Payout::STATUS_FROZEN    => __( 'On hold', 'ticket-marketplace' ),
			Payout::STATUS_FAILED    => __( 'Needs attention', 'ticket-marketplace' ),
			Payout::STATUS_REFUNDED  => __( 'Refunded to buyer', 'ticket-marketplace' ),
		);

		echo '<table class="woocommerce-orders-table shop_table"><tbody>';

		foreach ( $labels as $status => $label ) {
			$amount = isset( $totals[ $status ] ) ? $totals[ $status ]['net_minor'] : 0;
			$count  = isset( $totals[ $status ] ) ? $totals[ $status ]['count'] : 0;

			if ( 0 === $count ) {
				continue;
			}

			printf(
				'<tr><th>%s</th><td>%s<br /><small>%s</small></td></tr>',
				esc_html( $label ),
				wp_kses_post( wc_price( $amount / 100, array( 'currency' => $currency ) ) ),
				esc_html(
					sprintf(
						/* translators: %d: number of sales. */
						_n( '%d sale', '%d sales', $count, 'ticket-marketplace' ),
						$count
					)
				)
			);
		}

		echo '</tbody></table>';

		if ( array() === $totals ) {
			echo '<p>' . esc_html__( 'Nothing has sold yet.', 'ticket-marketplace' ) . '</p>';

			return;
		}

		printf(
			'<p class="description">%s</p>',
			esc_html__(
				'Money from a sale is held until the day after the event, so buyers are protected if a ticket does not work.',
				'ticket-marketplace'
			)
		);

		$this->render_dac7_notice( $seller );
	}

	/**
	 * Ask for a tax ID once a seller crosses the DAC7 reporting threshold.
	 */
	private function render_dac7_notice( ?Seller $seller ): void {
		if ( null === $seller || ! $seller->needs_dac7_tin() ) {
			return;
		}

		echo '<h3>' . esc_html__( 'Tax information needed', 'ticket-marketplace' ) . '</h3>';
		echo '<p>' . esc_html__(
			'You have passed the threshold where we are required to report seller details to the tax authorities. Please add your tax identification number.',
			'ticket-marketplace'
		) . '</p>';

		printf(
			'<form method="post" action="%s">%s'
			. '<p class="form-row form-row-wide"><label for="tm_dac7_tin">%s</label>'
			. '<input type="text" id="tm_dac7_tin" name="dac7_tin" class="input-text" required /></p>'
			. '<p><button type="submit" name="tm_save_tin" value="1" class="button">%s</button></p></form>',
			esc_url( wc_get_account_endpoint_url( self::ENDPOINT_EARNINGS ) ),
			wp_nonce_field( 'tm_save_tin', 'tm_tin_nonce', true, false ),
			esc_html__( 'Tax identification number', 'ticket-marketplace' ),
			esc_html__( 'Save', 'ticket-marketplace' )
		);
	}

	/**
	 * Buyer's tickets and dispute button on the order page.
	 *
	 * @param \WC_Order $order Order being viewed.
	 */
	public function render_buyer_tickets( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
			return;
		}

		$payouts = $this->payouts->find_by_order( $order->get_id() );

		if ( array() === $payouts ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Your tickets', 'ticket-marketplace' ) . '</h2>';

		if ( ! $order->is_paid() ) {
			echo '<p>' . esc_html__( 'Your tickets will appear here once payment has cleared.', 'ticket-marketplace' ) . '</p>';

			return;
		}

		echo '<table class="woocommerce-table shop_table"><tbody>';

		foreach ( $payouts as $payout ) {
			$listing = $this->listings->find( $payout->listing_id );
			$event   = EventRecord::find( $payout->event_id );

			echo '<tr><td>';
			echo esc_html( null !== $event ? $event->title() : __( 'Event', 'ticket-marketplace' ) );

			if ( null !== $listing && '' !== $listing->seat_info ) {
				printf( '<br /><small>%s</small>', esc_html( $listing->seat_info ) );
			}

			echo '</td><td>';

			if ( null !== $listing && '' !== $listing->file_path
				&& Listing::MODERATION_APPROVED === $listing->moderation_state ) {
				printf(
					'<a class="button" href="%s">%s</a>',
					esc_url( $this->delivery->signed_url( $listing->id ) ),
					esc_html__( 'Download ticket', 'ticket-marketplace' )
				);
			} else {
				echo esc_html__( 'Not available', 'ticket-marketplace' );
			}

			echo '</td><td>';

			$this->render_dispute_control( $order, $payout );

			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	private function render_dispute_control( \WC_Order $order, Payout $payout ): void {
		if ( Payout::DISPUTE_NONE !== $payout->dispute_state ) {
			printf(
				'<small>%s</small>',
				esc_html(
					sprintf(
						/* translators: %s: dispute state. */
						__( 'Dispute: %s', 'ticket-marketplace' ),
						$payout->dispute_state
					)
				)
			);

			return;
		}

		if ( Payout::STATUS_RELEASED === $payout->status ) {
			// Past the point where a self-service dispute can help: the money
			// has gone to the seller and recovering it needs an operator.
			printf(
				'<small>%s</small>',
				esc_html__( 'Contact support if there was a problem.', 'ticket-marketplace' )
			);

			return;
		}

		printf(
			'<form method="post" action="%s">%s'
			. '<input type="hidden" name="payout_id" value="%d" />'
			. '<input type="text" name="dispute_reason" placeholder="%s" required />'
			. '<button type="submit" name="tm_open_dispute" value="1" class="button">%s</button></form>',
			esc_url( $order->get_view_order_url() ),
			wp_nonce_field( 'tm_open_dispute', 'tm_dispute_nonce', true, false ),
			(int) $payout->id,
			esc_attr__( 'What went wrong?', 'ticket-marketplace' ),
			esc_html__( 'Report a problem', 'ticket-marketplace' )
		);
	}

	/**
	 * Handle every POST from the account and order pages.
	 */
	public function handle_submissions(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_user_logged_in() ) {
			return;
		}

		if ( isset( $_POST['tm_create_listing'] ) ) {
			$this->handle_create_listing();
		}

		if ( isset( $_POST['tm_delist_listing'] ) ) {
			$this->handle_delist();
		}

		if ( isset( $_POST['tm_open_dispute'] ) ) {
			$this->handle_open_dispute();
		}

		if ( isset( $_POST['tm_save_tin'] ) ) {
			$this->handle_save_tin();
		}
	}

	private function handle_create_listing(): void {
		if ( ! isset( $_POST['tm_listing_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['tm_listing_nonce'] ) ), 'tm_create_listing' ) ) {
			$this->redirect_to( self::ENDPOINT_SELL, 'bad_nonce' );
		}

		$input = array(
			'event_id'  => isset( $_POST['event_id'] ) ? (int) $_POST['event_id'] : 0,
			'tier_id'   => isset( $_POST['tier_id'] ) ? sanitize_key( (string) $_POST['tier_id'] ) : '',
			'ask_price' => isset( $_POST['ask_price'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['ask_price'] ) ) : '',
			'quantity'  => isset( $_POST['quantity'] ) ? (int) $_POST['quantity'] : 1,
			'seat_info' => isset( $_POST['seat_info'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['seat_info'] ) ) : '',
		);

		$file = isset( $_FILES['ticket_file'] ) && is_array( $_FILES['ticket_file'] )
			? $_FILES['ticket_file'] // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: array();

		$result = $this->service->create( get_current_user_id(), $input, $file );

		if ( is_wp_error( $result ) ) {
			$this->redirect_to( self::ENDPOINT_SELL, 'error', $result->get_error_message() );
		}

		$this->redirect_to( self::ENDPOINT_LISTINGS, 'listing_submitted' );
	}

	private function handle_delist(): void {
		if ( ! isset( $_POST['tm_delist_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['tm_delist_nonce'] ) ), 'tm_delist_listing' ) ) {
			$this->redirect_to( self::ENDPOINT_LISTINGS, 'bad_nonce' );
		}

		$listing_id = isset( $_POST['listing_id'] ) ? (int) $_POST['listing_id'] : 0;
		$listing    = $this->listings->find( $listing_id );

		// Ownership check, not just a nonce: a nonce proves the request came
		// from this user's session, not that the listing is theirs.
		if ( null === $listing || $listing->seller_id !== get_current_user_id() ) {
			$this->redirect_to( self::ENDPOINT_LISTINGS, 'not_yours' );
		}

		$result = $this->service->delist( $listing );

		if ( is_wp_error( $result ) ) {
			$this->redirect_to( self::ENDPOINT_LISTINGS, 'error', $result->get_error_message() );
		}

		$this->redirect_to( self::ENDPOINT_LISTINGS, 'delisted' );
	}

	private function handle_open_dispute(): void {
		if ( ! isset( $_POST['tm_dispute_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['tm_dispute_nonce'] ) ), 'tm_open_dispute' ) ) {
			return;
		}

		$payout_id = isset( $_POST['payout_id'] ) ? (int) $_POST['payout_id'] : 0;
		$payout    = $this->payouts->find( $payout_id );

		if ( null === $payout ) {
			return;
		}

		$order = wc_get_order( $payout->order_id );

		// The dispute must come from the buyer on that order, not merely from
		// somebody logged in who guessed a payout ID.
		if ( ! $order instanceof \WC_Order || (int) $order->get_customer_id() !== get_current_user_id() ) {
			return;
		}

		$reason = isset( $_POST['dispute_reason'] )
			? sanitize_textarea_field( wp_unslash( (string) $_POST['dispute_reason'] ) )
			: '';

		if ( '' === $reason ) {
			return;
		}

		\TicketMarketplace\plugin()->escrow()->open_dispute( $payout, $reason );

		wp_safe_redirect( $order->get_view_order_url() );
		exit;
	}

	private function handle_save_tin(): void {
		if ( ! isset( $_POST['tm_tin_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['tm_tin_nonce'] ) ), 'tm_save_tin' ) ) {
			$this->redirect_to( self::ENDPOINT_EARNINGS, 'bad_nonce' );
		}

		$seller = $this->sellers->find( get_current_user_id() );

		if ( null === $seller ) {
			$this->redirect_to( self::ENDPOINT_EARNINGS, 'error' );
		}

		$seller->dac7_tin = isset( $_POST['dac7_tin'] )
			? sanitize_text_field( wp_unslash( (string) $_POST['dac7_tin'] ) )
			: '';

		$this->sellers->save( $seller );

		$this->redirect_to( self::ENDPOINT_EARNINGS, 'tin_saved' );
	}

	/**
	 * Events a seller can list against.
	 *
	 * Excludes blocked markets and events that have already happened, so a
	 * seller never picks something the validator will only reject afterwards.
	 *
	 * @return EventRecord[]
	 */
	private function sellable_events(): array {
		$posts = get_posts(
			array(
				'post_type'      => EventPostType::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'meta_value',
				'meta_key'       => EventRecord::META_STARTS_AT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'order'          => 'ASC',
			)
		);

		$rules  = \TicketMarketplace\plugin()->rules();
		$events = array();

		foreach ( $posts as $post ) {
			$event = EventRecord::find( $post->ID );

			if ( null === $event || $event->has_ended() ) {
				continue;
			}

			if ( array() === $event->tiers() ) {
				// No face value recorded means no cap can be enforced.
				continue;
			}

			if ( ! $rules->rules_for( $event->country() )->resale_allowed ) {
				continue;
			}

			$events[] = $event;
		}

		return $events;
	}

	private function describe_status( Listing $listing ): string {
		if ( Listing::MODERATION_PENDING === $listing->moderation_state ) {
			return __( 'Awaiting review', 'ticket-marketplace' );
		}

		if ( Listing::MODERATION_REJECTED === $listing->moderation_state ) {
			return __( 'Rejected', 'ticket-marketplace' );
		}

		return match ( $listing->status ) {
			Listing::STATUS_ACTIVE   => __( 'On sale', 'ticket-marketplace' ),
			Listing::STATUS_SOLD_OUT => __( 'Sold', 'ticket-marketplace' ),
			Listing::STATUS_DELISTED => __( 'Withdrawn', 'ticket-marketplace' ),
			Listing::STATUS_EXPIRED  => __( 'Event has passed', 'ticket-marketplace' ),
			default                  => __( 'Draft', 'ticket-marketplace' ),
		};
	}

	private function render_notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['tm_notice'] ) ? sanitize_key( (string) $_GET['tm_notice'] ) : '';
		$detail = isset( $_GET['tm_detail'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['tm_detail'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $notice ) {
			return;
		}

		$messages = array(
			'listing_submitted'   => array( 'message', __( 'Thanks. Your ticket is being reviewed and will go on sale shortly.', 'ticket-marketplace' ) ),
			'delisted'            => array( 'message', __( 'Listing withdrawn.', 'ticket-marketplace' ) ),
			'tin_saved'           => array( 'message', __( 'Tax information saved.', 'ticket-marketplace' ) ),
			'onboarding_complete' => array( 'message', __( 'Your payout details are verified. You can list tickets now.', 'ticket-marketplace' ) ),
			'onboarding_pending'  => array( 'info', __( 'Stripe is still reviewing your details. We will let you know when it is done.', 'ticket-marketplace' ) ),
			'bad_nonce'           => array( 'error', __( 'That form expired. Please try again.', 'ticket-marketplace' ) ),
			'not_yours'           => array( 'error', __( 'That listing is not yours.', 'ticket-marketplace' ) ),
			'account_error'       => array( 'error', __( 'We could not set up your seller account. Please contact support.', 'ticket-marketplace' ) ),
			'stripe_error'        => array( 'error', __( 'We could not reach our payment provider. Please try again shortly.', 'ticket-marketplace' ) ),
			'error'               => array( 'error', '' !== $detail ? $detail : __( 'Something went wrong.', 'ticket-marketplace' ) ),
		);

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		[ $type, $message ] = $messages[ $notice ];

		$class = match ( $type ) {
			'error' => 'woocommerce-error',
			'info'  => 'woocommerce-info',
			default => 'woocommerce-message',
		};

		printf( '<div class="%s">%s</div>', esc_attr( $class ), esc_html( $message ) );
	}

	private function redirect_to( string $endpoint, string $notice, string $detail = '' ): void {
		$args = array( 'tm_notice' => $notice );

		if ( '' !== $detail ) {
			$args['tm_detail'] = $detail;
		}

		wp_safe_redirect( add_query_arg( $args, wc_get_account_endpoint_url( $endpoint ) ) );
		exit;
	}
}
