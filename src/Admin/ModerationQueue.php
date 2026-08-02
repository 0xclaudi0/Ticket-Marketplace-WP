<?php
/**
 * Review screen for listings awaiting approval.
 *
 * In a file-handoff marketplace this queue is the control that stands in for a
 * barcode-reissue integration. A reviewer compares the uploaded ticket against
 * what the seller claimed: right event, right tier, face value matching the
 * printed price.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Admin;

use TicketMarketplace\Delivery\DeliveryHandler;
use TicketMarketplace\Event\EventPostType;
use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Listing\ListingRepository;
use TicketMarketplace\Listing\ListingService;

defined( 'ABSPATH' ) || exit;

final class ModerationQueue {

	private const PAGE_SLUG    = 'tm-moderation';
	private const NONCE_ACTION = 'tm_moderate_listing';

	public function __construct(
		private readonly ListingRepository $listings,
		private readonly ListingService $service,
		private readonly DeliveryHandler $delivery
	) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_tm_moderate_listing', array( $this, 'handle_decision' ) );
	}

	public function add_page(): void {
		$pending = count(
			$this->listings->query(
				array(
					'moderation_state' => Listing::MODERATION_PENDING,
					'limit'            => 100,
				)
			)
		);

		$label = __( 'Moderation', 'ticket-marketplace' );

		if ( $pending > 0 ) {
			// Surface the backlog in the menu: an unattended queue means sellers
			// are waiting and tickets are not on sale.
			$label .= sprintf( ' <span class="awaiting-mod">%d</span>', $pending );
		}

		add_submenu_page(
			'edit.php?post_type=' . EventPostType::POST_TYPE,
			__( 'Listing Moderation', 'ticket-marketplace' ),
			$label,
			'tm_moderate_listings',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'tm_moderate_listings' ) ) {
			wp_die( esc_html__( 'You do not have permission to moderate listings.', 'ticket-marketplace' ) );
		}

		$state = isset( $_GET['state'] ) ? sanitize_key( (string) $_GET['state'] ) : Listing::MODERATION_PENDING; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $state, array( Listing::MODERATION_PENDING, Listing::MODERATION_APPROVED, Listing::MODERATION_REJECTED ), true ) ) {
			$state = Listing::MODERATION_PENDING;
		}

		$rows = $this->listings->query(
			array(
				'moderation_state' => $state,
				'orderby'          => 'created_at',
				'order'            => 'ASC',
				'limit'            => 50,
			)
		);

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Listing Moderation', 'ticket-marketplace' ) . '</h1>';

		$this->render_notice();
		$this->render_tabs( $state );

		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'Nothing here.', 'ticket-marketplace' ) . '</p></div>';

			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Listing', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Seller', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Claimed', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Ticket', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Decision', 'ticket-marketplace' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $listing ) {
			$this->render_row( $listing, $state );
		}

		echo '</tbody></table></div>';
	}

	private function render_tabs( string $current ): void {
		$states = array(
			Listing::MODERATION_PENDING  => __( 'Pending', 'ticket-marketplace' ),
			Listing::MODERATION_APPROVED => __( 'Approved', 'ticket-marketplace' ),
			Listing::MODERATION_REJECTED => __( 'Rejected', 'ticket-marketplace' ),
		);

		echo '<ul class="subsubsub">';

		foreach ( $states as $state => $label ) {
			printf(
				'<li><a href="%s"%s>%s</a> | </li>',
				esc_url(
					add_query_arg(
						array(
							'post_type' => EventPostType::POST_TYPE,
							'page'      => self::PAGE_SLUG,
							'state'     => $state,
						),
						admin_url( 'edit.php' )
					)
				),
				$state === $current ? ' class="current"' : '',
				esc_html( $label )
			);
		}

		echo '</ul><br class="clear" />';
	}

	private function render_row( Listing $listing, string $state ): void {
		$event  = EventRecord::find( $listing->event_id );
		$seller = get_userdata( $listing->seller_id );
		$tier   = null !== $event ? $event->tier( $listing->tier_id ) : null;

		echo '<tr>';

		printf(
			'<td><strong>#%d</strong><br />%s<br /><small>%s</small></td>',
			(int) $listing->id,
			esc_html( null !== $event ? $event->title() : __( 'Unknown event', 'ticket-marketplace' ) ),
			esc_html( null !== $event ? $event->country() . ' · ' . $event->city() : '' )
		);

		printf(
			'<td>%s<br /><small>%s</small></td>',
			esc_html( $seller instanceof \WP_User ? $seller->display_name : (string) $listing->seller_id ),
			esc_html( $seller instanceof \WP_User ? $seller->user_email : '' )
		);

		$currency = null !== $event ? $event->currency() : get_woocommerce_currency();

		printf(
			'<td>%s<br /><small>%s</small><br /><small>%s</small></td>',
			esc_html( null !== $tier ? $tier['label'] : $listing->tier_id ),
			esc_html(
				sprintf(
					/* translators: 1: face value, 2: asking price. */
					__( 'Face %1$s · Asking %2$s', 'ticket-marketplace' ),
					wp_strip_all_tags( wc_price( $listing->face_value(), array( 'currency' => $currency ) ) ),
					wp_strip_all_tags( wc_price( $listing->ask_price(), array( 'currency' => $currency ) ) )
				)
			),
			esc_html( '' !== $listing->seat_info ? $listing->seat_info : __( 'No seat details', 'ticket-marketplace' ) )
		);

		echo '<td>';

		if ( '' !== $listing->file_path ) {
			printf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url( $this->delivery->signed_url( $listing->id, 'moderate' ) ),
				esc_html__( 'Open ticket file', 'ticket-marketplace' )
			);
		} else {
			echo esc_html__( 'No file', 'ticket-marketplace' );
		}

		if ( null === $listing->barcode_hash ) {
			// Worth flagging: automatic duplicate detection did not apply here,
			// so this reviewer is the only thing standing between a duplicate
			// listing and a buyer.
			printf(
				'<br /><span style="color:#b32d2e;"><small>%s</small></span>',
				esc_html__( 'Barcode could not be read — check for duplicates manually.', 'ticket-marketplace' )
			);
		}

		echo '</td><td>';

		if ( Listing::MODERATION_PENDING === $state ) {
			$this->render_decision_form( $listing );
		} else {
			printf(
				'%s<br /><small>%s</small>',
				esc_html( ucfirst( $listing->moderation_state ) ),
				esc_html( $listing->moderation_note )
			);
		}

		echo '</td></tr>';
	}

	private function render_decision_form( Listing $listing ): void {
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="tm_moderate_listing" />';
		printf( '<input type="hidden" name="listing_id" value="%d" />', (int) $listing->id );
		wp_nonce_field( self::NONCE_ACTION . '_' . $listing->id, 'tm_moderation_nonce' );

		printf(
			'<input type="text" name="reason" placeholder="%s" class="regular-text" /><br /><br />',
			esc_attr__( 'Reason (required to reject)', 'ticket-marketplace' )
		);

		printf(
			'<button type="submit" name="decision" value="approve" class="button button-primary">%s</button> ',
			esc_html__( 'Approve', 'ticket-marketplace' )
		);
		printf(
			'<button type="submit" name="decision" value="reject" class="button">%s</button>',
			esc_html__( 'Reject', 'ticket-marketplace' )
		);

		echo '</form>';
	}

	public function handle_decision(): void {
		if ( ! current_user_can( 'tm_moderate_listings' ) ) {
			wp_die( esc_html__( 'You do not have permission to moderate listings.', 'ticket-marketplace' ) );
		}

		$listing_id = isset( $_POST['listing_id'] ) ? (int) $_POST['listing_id'] : 0;

		check_admin_referer( self::NONCE_ACTION . '_' . $listing_id, 'tm_moderation_nonce' );

		$listing = $this->listings->find( $listing_id );

		if ( null === $listing ) {
			$this->redirect( 'not_found', Listing::MODERATION_PENDING );
		}

		$decision = isset( $_POST['decision'] ) ? sanitize_key( (string) $_POST['decision'] ) : '';
		$reason   = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['reason'] ) ) : '';

		if ( 'reject' === $decision ) {
			if ( '' === $reason ) {
				// The seller has to be told why, or they will simply resubmit.
				$this->redirect( 'reason_required', Listing::MODERATION_PENDING );
			}

			$result = $this->service->reject( $listing, get_current_user_id(), $reason );
		} elseif ( 'approve' === $decision ) {
			$result = $this->service->approve( $listing, get_current_user_id(), $reason );
		} else {
			$this->redirect( 'unknown_decision', Listing::MODERATION_PENDING );

			return;
		}

		if ( is_wp_error( $result ) ) {
			$this->redirect( 'error', Listing::MODERATION_PENDING, $result->get_error_message() );
		}

		$this->redirect( 'saved', Listing::MODERATION_PENDING );
	}

	private function render_notice(): void {
		$notice = isset( $_GET['tm_notice'] ) ? sanitize_key( (string) $_GET['tm_notice'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( '' === $notice ) {
			return;
		}

		$detail = isset( $_GET['tm_detail'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['tm_detail'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$messages = array(
			'saved'            => array( 'success', __( 'Decision saved.', 'ticket-marketplace' ) ),
			'reason_required'  => array( 'error', __( 'A reason is required when rejecting a listing.', 'ticket-marketplace' ) ),
			'not_found'        => array( 'error', __( 'That listing no longer exists.', 'ticket-marketplace' ) ),
			'unknown_decision' => array( 'error', __( 'Choose approve or reject.', 'ticket-marketplace' ) ),
			'error'            => array( 'error', '' !== $detail ? $detail : __( 'The decision could not be saved.', 'ticket-marketplace' ) ),
		);

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		[ $type, $message ] = $messages[ $notice ];

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}

	private function redirect( string $notice, string $state, string $detail = '' ): void {
		$args = array(
			'post_type' => EventPostType::POST_TYPE,
			'page'      => self::PAGE_SLUG,
			'state'     => $state,
			'tm_notice' => $notice,
		);

		if ( '' !== $detail ) {
			$args['tm_detail'] = $detail;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php' ) ) );
		exit;
	}
}
