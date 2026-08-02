<?php
/**
 * Operator view of the escrow ledger, and where disputes get decided.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Admin;

use TicketMarketplace\Escrow\EscrowManager;
use TicketMarketplace\Escrow\Payout;
use TicketMarketplace\Escrow\PayoutRepository;
use TicketMarketplace\Event\EventPostType;

defined( 'ABSPATH' ) || exit;

final class PayoutsScreen {

	private const PAGE_SLUG    = 'tm-payouts';
	private const NONCE_ACTION = 'tm_payout_action';

	public function __construct(
		private readonly PayoutRepository $payouts,
		private readonly EscrowManager $escrow
	) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_tm_payout_action', array( $this, 'handle_action' ) );
	}

	public function add_page(): void {
		$disputes = count(
			$this->payouts->query(
				array(
					'dispute_state' => Payout::DISPUTE_OPEN,
					'limit'         => 100,
				)
			)
		);

		$label = __( 'Payouts', 'ticket-marketplace' );

		if ( $disputes > 0 ) {
			$label .= sprintf( ' <span class="awaiting-mod">%d</span>', $disputes );
		}

		add_submenu_page(
			'edit.php?post_type=' . EventPostType::POST_TYPE,
			__( 'Payouts & Disputes', 'ticket-marketplace' ),
			$label,
			'tm_view_payouts',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'tm_view_payouts' ) ) {
			wp_die( esc_html__( 'You do not have permission to view payouts.', 'ticket-marketplace' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter = isset( $_GET['status'] ) ? sanitize_key( (string) $_GET['status'] ) : 'all';

		$query = array( 'limit' => 100 );

		if ( 'disputed' === $filter ) {
			$query['dispute_state'] = Payout::DISPUTE_OPEN;
		} elseif ( 'all' !== $filter ) {
			$query['status'] = $filter;
		}

		$rows = $this->payouts->query( $query );

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Payouts & Disputes', 'ticket-marketplace' ) . '</h1>';

		$this->render_notice();
		$this->render_explainer();
		$this->render_tabs( $filter );

		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No payouts match.', 'ticket-marketplace' ) . '</p></div>';

			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Payout', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Seller', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Amounts', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Actions', 'ticket-marketplace' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $payout ) {
			$this->render_row( $payout );
		}

		echo '</tbody></table></div>';
	}

	private function render_explainer(): void {
		printf(
			'<p class="description">%s</p>',
			esc_html__(
				'Buyers\' funds stay in the platform Stripe balance until a day after the event ends. A dispute upheld before release costs only the processing fee; after release it needs a manual reversal.',
				'ticket-marketplace'
			)
		);
	}

	private function render_tabs( string $current ): void {
		$filters = array(
			'all'                    => __( 'All', 'ticket-marketplace' ),
			'disputed'               => __( 'Disputed', 'ticket-marketplace' ),
			Payout::STATUS_PENDING   => __( 'Pending', 'ticket-marketplace' ),
			Payout::STATUS_RELEASED  => __( 'Released', 'ticket-marketplace' ),
			Payout::STATUS_FROZEN    => __( 'Frozen', 'ticket-marketplace' ),
			Payout::STATUS_FAILED    => __( 'Failed', 'ticket-marketplace' ),
			Payout::STATUS_REFUNDED  => __( 'Refunded', 'ticket-marketplace' ),
		);

		echo '<ul class="subsubsub">';

		foreach ( $filters as $key => $label ) {
			printf(
				'<li><a href="%s"%s>%s</a> | </li>',
				esc_url(
					add_query_arg(
						array(
							'post_type' => EventPostType::POST_TYPE,
							'page'      => self::PAGE_SLUG,
							'status'    => $key,
						),
						admin_url( 'edit.php' )
					)
				),
				$key === $current ? ' class="current"' : '',
				esc_html( $label )
			);
		}

		echo '</ul><br class="clear" />';
	}

	private function render_row( Payout $payout ): void {
		$seller = get_userdata( $payout->seller_id );

		echo '<tr>';

		printf(
			'<td><strong>#%d</strong><br /><small>%s</small></td>',
			(int) $payout->id,
			esc_html(
				sprintf(
					/* translators: %d: order number. */
					__( 'Order %d', 'ticket-marketplace' ),
					$payout->order_id
				)
			)
		);

		printf(
			'<td>%s</td>',
			esc_html( $seller instanceof \WP_User ? $seller->display_name : (string) $payout->seller_id )
		);

		printf(
			'<td>%s<br /><small>%s</small></td>',
			esc_html(
				sprintf(
					/* translators: 1: gross, 2: net to seller. */
					__( 'Gross %1$s → Net %2$s', 'ticket-marketplace' ),
					wp_strip_all_tags( wc_price( $payout->gross(), array( 'currency' => $payout->currency ) ) ),
					wp_strip_all_tags( wc_price( $payout->net(), array( 'currency' => $payout->currency ) ) )
				)
			),
			esc_html(
				sprintf(
					/* translators: 1: commission amount, 2: rate source. */
					__( 'Commission %1$s (%2$s rate)', 'ticket-marketplace' ),
					wp_strip_all_tags( wc_price( $payout->commission(), array( 'currency' => $payout->currency ) ) ),
					$payout->rate_source
				)
			)
		);

		echo '<td>' . esc_html( $payout->status );

		if ( Payout::DISPUTE_NONE !== $payout->dispute_state ) {
			printf( '<br /><strong>%s</strong>', esc_html( $payout->dispute_state ) );
		}

		if ( null !== $payout->release_after ) {
			printf(
				'<br /><small>%s</small>',
				esc_html(
					sprintf(
						/* translators: %s: date. */
						__( 'Due %s', 'ticket-marketplace' ),
						$payout->release_after
					)
				)
			);
		}

		if ( null !== $payout->last_error && '' !== $payout->last_error ) {
			printf( '<br /><small style="color:#b32d2e;">%s</small>', esc_html( $payout->last_error ) );
		}

		echo '</td><td>';

		$this->render_actions( $payout );

		echo '</td></tr>';
	}

	private function render_actions( Payout $payout ): void {
		$actions = array();

		if ( $payout->is_disputed() ) {
			$actions['uphold_dispute'] = __( 'Refund buyer', 'ticket-marketplace' );
			$actions['reject_dispute'] = __( 'Reject dispute', 'ticket-marketplace' );
		}

		if ( Payout::STATUS_FROZEN === $payout->status ) {
			$actions['unfreeze'] = __( 'Unfreeze', 'ticket-marketplace' );
		}

		if ( Payout::STATUS_PENDING === $payout->status && ! $payout->is_disputed() ) {
			$actions['freeze']      = __( 'Freeze', 'ticket-marketplace' );
			$actions['release_now'] = __( 'Release now', 'ticket-marketplace' );
		}

		if ( Payout::STATUS_FAILED === $payout->status ) {
			$actions['retry'] = __( 'Retry', 'ticket-marketplace' );
		}

		if ( array() === $actions ) {
			echo '—';

			return;
		}

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="tm_payout_action" />';
		printf( '<input type="hidden" name="payout_id" value="%d" />', (int) $payout->id );
		wp_nonce_field( self::NONCE_ACTION . '_' . $payout->id, 'tm_payout_nonce' );

		foreach ( $actions as $value => $label ) {
			printf(
				'<button type="submit" name="payout_action" value="%s" class="button">%s</button> ',
				esc_attr( $value ),
				esc_html( $label )
			);
		}

		echo '</form>';
	}

	public function handle_action(): void {
		if ( ! current_user_can( 'tm_view_payouts' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage payouts.', 'ticket-marketplace' ) );
		}

		$payout_id = isset( $_POST['payout_id'] ) ? (int) $_POST['payout_id'] : 0;

		check_admin_referer( self::NONCE_ACTION . '_' . $payout_id, 'tm_payout_nonce' );

		$payout = $this->payouts->find( $payout_id );

		if ( null === $payout ) {
			$this->redirect( 'not_found' );
		}

		$action = isset( $_POST['payout_action'] ) ? sanitize_key( (string) $_POST['payout_action'] ) : '';

		switch ( $action ) {
			case 'uphold_dispute':
				$this->escrow->resolve_dispute( $payout, true );
				break;

			case 'reject_dispute':
				$this->escrow->resolve_dispute( $payout, false );
				break;

			case 'freeze':
				$this->escrow->freeze( $payout, __( 'Frozen by an operator.', 'ticket-marketplace' ) );
				break;

			case 'unfreeze':
				$this->escrow->unfreeze( $payout );
				break;

			case 'retry':
				// Put it back in the queue rather than transferring inline: the
				// release path is the only thing that should create transfers.
				$payout->status     = Payout::STATUS_PENDING;
				$payout->attempts   = 0;
				$payout->last_error = null;
				$this->payouts->save( $payout );
				break;

			case 'release_now':
				$result = $this->escrow->release( $payout );

				if ( is_wp_error( $result ) ) {
					$this->redirect( 'error', $result->get_error_message() );
				}
				break;

			default:
				$this->redirect( 'unknown_action' );
		}

		$this->redirect( 'saved' );
	}

	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['tm_notice'] ) ? sanitize_key( (string) $_GET['tm_notice'] ) : '';
		$detail = isset( $_GET['tm_detail'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['tm_detail'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $notice ) {
			return;
		}

		$messages = array(
			'saved'          => array( 'success', __( 'Done.', 'ticket-marketplace' ) ),
			'not_found'      => array( 'error', __( 'That payout no longer exists.', 'ticket-marketplace' ) ),
			'unknown_action' => array( 'error', __( 'Unrecognised action.', 'ticket-marketplace' ) ),
			'error'          => array( 'error', '' !== $detail ? $detail : __( 'The action failed.', 'ticket-marketplace' ) ),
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

	private function redirect( string $notice, string $detail = '' ): void {
		$args = array(
			'post_type' => EventPostType::POST_TYPE,
			'page'      => self::PAGE_SLUG,
			'tm_notice' => $notice,
		);

		if ( '' !== $detail ) {
			$args['tm_detail'] = $detail;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php' ) ) );
		exit;
	}
}
