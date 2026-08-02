<?php
/**
 * DAC7 seller reporting.
 *
 * EU platforms must report sellers who pass either of two thresholds in a
 * calendar year: 30 transactions, or €2,000 in consideration. This screen shows
 * who is reportable and exports the rows an accountant needs.
 *
 * Reporting is an annual obligation, but the counters behind it are incremented
 * at the moment of each sale. Reconstructing a year's transaction counts after
 * the fact, from data nobody recorded, is the part that goes wrong.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Admin;

use TicketMarketplace\Event\EventPostType;
use TicketMarketplace\Seller\Seller;
use TicketMarketplace\Seller\SellerRepository;

defined( 'ABSPATH' ) || exit;

final class Dac7Report {

	private const PAGE_SLUG = 'tm-dac7';

	public function __construct( private readonly SellerRepository $sellers ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_tm_dac7_export', array( $this, 'handle_export' ) );
	}

	public function add_page(): void {
		add_submenu_page(
			'edit.php?post_type=' . EventPostType::POST_TYPE,
			__( 'Seller Tax Reporting', 'ticket-marketplace' ),
			__( 'Tax Reporting', 'ticket-marketplace' ),
			'tm_view_payouts',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'tm_view_payouts' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this report.', 'ticket-marketplace' ) );
		}

		$year      = $this->requested_year();
		$reportable = $this->sellers->reportable( $year );

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Seller Tax Reporting (DAC7)', 'ticket-marketplace' ) . '</h1>';

		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: transaction threshold, 2: volume threshold. */
					__( 'Sellers who reached %1$d sales or %2$s in a calendar year must be reported. Both counters reset each year.', 'ticket-marketplace' ),
					Seller::DAC7_TRANSACTION_THRESHOLD,
					wp_strip_all_tags( wc_price( Seller::DAC7_VOLUME_THRESHOLD / 100 ) )
				)
			)
		);

		$this->render_year_selector( $year );

		if ( array() === $reportable ) {
			printf(
				'<p>%s</p></div>',
				esc_html__( 'No sellers reached the reporting threshold in this year.', 'ticket-marketplace' )
			);

			return;
		}

		$missing_tin = 0;

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Seller', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Country', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Sales', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Volume', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Tax ID', 'ticket-marketplace' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $reportable as $seller ) {
			$user = get_userdata( $seller->user_id );

			if ( $seller->needs_dac7_tin() ) {
				++$missing_tin;
			}

			printf(
				'<tr><td>%s<br /><small>%s</small></td><td>%s</td><td>%d</td><td>%s</td><td>%s</td></tr>',
				esc_html( $user instanceof \WP_User ? $user->display_name : (string) $seller->user_id ),
				esc_html( $user instanceof \WP_User ? $user->user_email : '' ),
				esc_html( '' !== $seller->country ? $seller->country : '—' ),
				(int) $seller->dac7_transactions,
				esc_html( wp_strip_all_tags( wc_price( $seller->dac7_volume_minor / 100 ) ) ),
				'' !== trim( $seller->dac7_tin )
					? esc_html( $seller->dac7_tin )
					: '<span style="color:#b32d2e;">' . esc_html__( 'Missing', 'ticket-marketplace' ) . '</span>'
			);
		}

		echo '</tbody></table>';

		if ( $missing_tin > 0 ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of sellers. */
						_n(
							'%d reportable seller has not provided a tax ID yet. They are prompted for it on their earnings page.',
							'%d reportable sellers have not provided a tax ID yet. They are prompted for it on their earnings page.',
							$missing_tin,
							'ticket-marketplace'
						),
						$missing_tin
					)
				)
			);
		}

		printf(
			'<form method="post" action="%s">%s<input type="hidden" name="action" value="tm_dac7_export" />'
			. '<input type="hidden" name="year" value="%d" />'
			. '<p><button type="submit" class="button button-primary">%s</button></p></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'tm_dac7_export', 'tm_dac7_nonce', true, false ),
			(int) $year,
			esc_html__( 'Download CSV', 'ticket-marketplace' )
		);

		echo '</div>';
	}

	private function render_year_selector( int $current ): void {
		$this_year = (int) gmdate( 'Y' );

		echo '<form method="get"><input type="hidden" name="post_type" value="' . esc_attr( EventPostType::POST_TYPE ) . '" />';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '" />';
		echo '<select name="year">';

		for ( $year = $this_year; $year >= $this_year - 6; $year-- ) {
			printf(
				'<option value="%1$d"%2$s>%1$d</option>',
				$year,
				selected( $current, $year, false )
			);
		}

		echo '</select> ';
		submit_button( __( 'Show', 'ticket-marketplace' ), 'secondary', '', false );
		echo '</form><br />';
	}

	public function handle_export(): void {
		if ( ! current_user_can( 'tm_view_payouts' ) ) {
			wp_die( esc_html__( 'You do not have permission to export this report.', 'ticket-marketplace' ) );
		}

		check_admin_referer( 'tm_dac7_export', 'tm_dac7_nonce' );

		$year = isset( $_POST['year'] ) ? (int) $_POST['year'] : (int) gmdate( 'Y' );
		$rows = $this->sellers->reportable( $year );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="dac7-sellers-' . $year . '.csv"' );

		$out = fopen( 'php://output', 'w' );

		if ( false === $out ) {
			exit;
		}

		fputcsv(
			$out,
			array( 'user_id', 'name', 'email', 'country', 'tax_id', 'transactions', 'volume_minor', 'currency', 'year' )
		);

		$currency = get_woocommerce_currency();

		foreach ( $rows as $seller ) {
			$user = get_userdata( $seller->user_id );

			fputcsv(
				$out,
				array(
					$seller->user_id,
					$user instanceof \WP_User ? $user->display_name : '',
					$user instanceof \WP_User ? $user->user_email : '',
					$seller->country,
					$seller->dac7_tin,
					$seller->dac7_transactions,
					$seller->dac7_volume_minor,
					$currency,
					$seller->dac7_year,
				)
			);
		}

		fclose( $out );
		exit;
	}

	private function requested_year(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$year = isset( $_GET['year'] ) ? (int) $_GET['year'] : (int) gmdate( 'Y' );

		return $year >= 2020 && $year <= (int) gmdate( 'Y' ) ? $year : (int) gmdate( 'Y' );
	}
}
