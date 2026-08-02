<?php
/**
 * Marketplace settings, including the default commission rate.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Admin;

use TicketMarketplace\Commission\CommissionPolicy;
use TicketMarketplace\Commission\CommissionRate;
use TicketMarketplace\Event\EventPostType;
use TicketMarketplace\Event\Sanitizer;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	private const PAGE_SLUG    = 'tm-settings';
	private const NONCE_ACTION = 'tm_save_settings';
	private const NONCE_FIELD  = 'tm_settings_nonce';

	public function __construct( private readonly CommissionPolicy $commission ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_tm_save_settings', array( $this, 'handle_save' ) );
	}

	public function add_page(): void {
		add_submenu_page(
			'edit.php?post_type=' . EventPostType::POST_TYPE,
			__( 'Marketplace Settings', 'ticket-marketplace' ),
			__( 'Settings', 'ticket-marketplace' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'ticket-marketplace' ) );
		}

		$rate = $this->commission->default_rate();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Marketplace Settings', 'ticket-marketplace' ) . '</h1>';

		$this->render_notice();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="tm_save_settings" />';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		echo '<h2>' . esc_html__( 'Default Commission', 'ticket-marketplace' ) . '</h2>';
		echo '<p class="description">' . esc_html__(
			'Deducted from the seller\'s payout when escrow is released. Individual sellers and individual events can override this.',
			'ticket-marketplace'
		) . '</p>';

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="tm_commission_percent">%s</label></th><td>'
			. '<input type="text" id="tm_commission_percent" name="tm_commission_percent" value="%s" inputmode="decimal" class="small-text" /> %%'
			. '<p class="description">%s</p></td></tr>',
			esc_html__( 'Percentage of sale', 'ticket-marketplace' ),
			esc_attr( $this->format_percent( $rate->basis_points ) ),
			esc_html__( 'Up to two decimal places, e.g. 8.25. Maximum 100.', 'ticket-marketplace' )
		);

		printf(
			'<tr><th scope="row"><label for="tm_commission_fixed">%s</label></th><td>'
			. '<input type="text" id="tm_commission_fixed" name="tm_commission_fixed" value="%s" inputmode="decimal" class="small-text" /> %s'
			. '<p class="description">%s</p></td></tr>',
			esc_html__( 'Fixed fee per ticket', 'ticket-marketplace' ),
			esc_attr( $rate->fixed_minor > 0 ? number_format( $rate->fixed_minor / 100, 2, '.', '' ) : '' ),
			esc_html( get_woocommerce_currency() ),
			esc_html__( 'Optional, added on top of the percentage. Leave blank for none.', 'ticket-marketplace' )
		);

		echo '</tbody></table>';

		$this->render_worked_example( $rate );

		submit_button( __( 'Save Settings', 'ticket-marketplace' ) );

		echo '</form></div>';
	}

	/**
	 * Show what the configured rate actually does to a sale.
	 *
	 * Percentages plus fixed fees are easy to misconfigure by an order of
	 * magnitude, and a worked example makes that obvious before it reaches a
	 * seller's payout rather than after.
	 */
	private function render_worked_example( CommissionRate $rate ): void {
		$currency = get_woocommerce_currency();
		$samples  = array( 2500, 5000, 15000 );

		echo '<h3>' . esc_html__( 'What sellers receive', 'ticket-marketplace' ) . '</h3>';
		echo '<table class="widefat striped" style="max-width:40em;"><thead><tr>';
		echo '<th>' . esc_html__( 'Ticket sells for', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Your commission', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Seller receives', 'ticket-marketplace' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $samples as $gross ) {
			$split = $this->commission->apply( $gross, $rate, $currency );

			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
				wp_kses_post( wc_price( $split->gross_minor / 100, array( 'currency' => $currency ) ) ),
				wp_kses_post( wc_price( $split->commission_minor / 100, array( 'currency' => $currency ) ) ),
				wp_kses_post( wc_price( $split->net_minor / 100, array( 'currency' => $currency ) ) )
			);
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__(
			'Stripe processing fees are charged to the platform separately and are not shown here.',
			'ticket-marketplace'
		) . '</p>';
	}

	public function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'ticket-marketplace' ) );
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		$percent_raw = isset( $_POST['tm_commission_percent'] )
			? wp_unslash( (string) $_POST['tm_commission_percent'] )
			: '';
		$fixed_raw   = isset( $_POST['tm_commission_fixed'] )
			? wp_unslash( (string) $_POST['tm_commission_fixed'] )
			: '';

		// A percentage in basis points is the same conversion as money in minor
		// units: two decimal places scaled to an integer.
		$basis_points = Sanitizer::money_to_minor( $percent_raw );
		$fixed_minor  = '' === trim( $fixed_raw ) ? 0 : Sanitizer::money_to_minor( $fixed_raw );

		if ( null === $basis_points || null === $fixed_minor ) {
			$this->redirect( 'invalid' );
		}

		$clamped = $basis_points > CommissionRate::MAX_BASIS_POINTS;

		$this->commission->save_default_rate( $basis_points, $fixed_minor );

		$this->redirect( $clamped ? 'clamped' : 'saved' );
	}

	private function render_notice(): void {
		$notice = isset( $_GET['tm_notice'] ) ? sanitize_key( (string) $_GET['tm_notice'] ) : '';

		$messages = array(
			'saved'   => array( 'success', __( 'Settings saved.', 'ticket-marketplace' ) ),
			'clamped' => array(
				'warning',
				__( 'Commission cannot exceed 100%. It has been saved as 100%.', 'ticket-marketplace' ),
			),
			'invalid' => array(
				'error',
				__( 'Enter the commission as a number, for example 8.25.', 'ticket-marketplace' ),
			),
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

	private function format_percent( int $basis_points ): string {
		return rtrim( rtrim( number_format( $basis_points / 100, 2, '.', '' ), '0' ), '.' );
	}

	private function redirect( string $notice ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type' => EventPostType::POST_TYPE,
					'page'      => self::PAGE_SLUG,
					'tm_notice' => $notice,
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}
}
