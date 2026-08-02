<?php
/**
 * Per-seller commission override on the user profile screen.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Admin;

use TicketMarketplace\Commission\CommissionPolicy;
use TicketMarketplace\Commission\CommissionRate;
use TicketMarketplace\Event\Sanitizer;
use TicketMarketplace\Seller\SellerRepository;

defined( 'ABSPATH' ) || exit;

final class SellerCommissionField {

	private const NONCE_ACTION = 'tm_save_seller_commission';
	private const NONCE_FIELD  = 'tm_seller_commission_nonce';

	public function __construct(
		private readonly SellerRepository $sellers,
		private readonly CommissionPolicy $commission
	) {}

	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'render' ) );
		add_action( 'edit_user_profile', array( $this, 'render' ) );
		add_action( 'personal_options_update', array( $this, 'save' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save' ) );
	}

	/**
	 * @param \WP_User $user User being edited.
	 */
	public function render( \WP_User $user ): void {
		// Only an admin sets commission. A seller must not be able to edit
		// their own rate from their profile screen.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$seller = $this->sellers->find( $user->ID );

		if ( null === $seller ) {
			return;
		}

		$default = $this->commission->default_rate();

		echo '<h2>' . esc_html__( 'Marketplace Commission', 'ticket-marketplace' ) . '</h2>';

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th><label for="tm_seller_commission_percent">%s</label></th><td>'
			. '<input type="text" id="tm_seller_commission_percent" name="tm_seller_commission_percent" value="%s" inputmode="decimal" class="small-text" /> %%'
			. '<p class="description">%s</p></td></tr>',
			esc_html__( 'Commission override', 'ticket-marketplace' ),
			esc_attr(
				null !== $seller->commission_basis_points
					? rtrim( rtrim( number_format( $seller->commission_basis_points / 100, 2, '.', '' ), '0' ), '.' )
					: ''
			),
			esc_html(
				sprintf(
					/* translators: %s: the site-wide default commission, e.g. "10%". */
					__( 'Leave blank to use the marketplace default (%s). Enter 0 for a zero-commission arrangement.', 'ticket-marketplace' ),
					$default->describe( get_woocommerce_currency() )
				)
			)
		);

		printf(
			'<tr><th><label for="tm_seller_commission_fixed">%s</label></th><td>'
			. '<input type="text" id="tm_seller_commission_fixed" name="tm_seller_commission_fixed" value="%s" inputmode="decimal" class="small-text" /> %s'
			. '<p class="description">%s</p></td></tr>',
			esc_html__( 'Fixed fee override', 'ticket-marketplace' ),
			esc_attr(
				null !== $seller->commission_fixed_minor && $seller->commission_fixed_minor > 0
					? number_format( $seller->commission_fixed_minor / 100, 2, '.', '' )
					: ''
			),
			esc_html( get_woocommerce_currency() ),
			esc_html__( 'Only applies when a commission override is set above.', 'ticket-marketplace' )
		);

		echo '</tbody></table>';
	}

	/**
	 * @param int $user_id User being saved.
	 */
	public function save( int $user_id ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$nonce = isset( $_POST[ self::NONCE_FIELD ] )
			? sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) )
			: '';

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		$seller = $this->sellers->find( $user_id );

		if ( null === $seller ) {
			return;
		}

		$percent_raw = isset( $_POST['tm_seller_commission_percent'] )
			? trim( wp_unslash( (string) $_POST['tm_seller_commission_percent'] ) )
			: '';
		$fixed_raw   = isset( $_POST['tm_seller_commission_fixed'] )
			? trim( wp_unslash( (string) $_POST['tm_seller_commission_fixed'] ) )
			: '';

		if ( '' === $percent_raw ) {
			// Blank clears the override entirely, including the fixed fee, which
			// is meaningless on its own.
			$seller->commission_basis_points = null;
			$seller->commission_fixed_minor  = null;

			$this->sellers->save( $seller );

			return;
		}

		$basis_points = Sanitizer::money_to_minor( $percent_raw );

		if ( null === $basis_points ) {
			// Unparseable input leaves the existing override untouched rather
			// than silently reverting the seller to the default rate.
			return;
		}

		$seller->commission_basis_points = min( CommissionRate::MAX_BASIS_POINTS, $basis_points );
		$seller->commission_fixed_minor  = '' === $fixed_raw
			? 0
			: ( Sanitizer::money_to_minor( $fixed_raw ) ?? 0 );

		$this->sellers->save( $seller );
	}
}
