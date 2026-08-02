<?php
/**
 * Stripe Connect Express onboarding for sellers.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Seller;

use TicketMarketplace\Stripe\StripeClient;

defined( 'ABSPATH' ) || exit;

final class ConnectOnboarding {

	private const START_ACTION  = 'tm_start_onboarding';
	private const RETURN_ACTION = 'tm_onboarding_return';

	public function __construct(
		private readonly SellerRepository $sellers,
		private readonly StripeClient $stripe
	) {}

	public function register(): void {
		add_action( 'admin_post_' . self::START_ACTION, array( $this, 'handle_start' ) );
		add_action( 'admin_post_' . self::RETURN_ACTION, array( $this, 'handle_return' ) );
	}

	/**
	 * URL that begins or resumes onboarding.
	 */
	public function start_url(): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::START_ACTION ),
			self::START_ACTION
		);
	}

	/**
	 * Send the seller to Stripe's hosted onboarding.
	 *
	 * The account is created once and reused: Stripe account links expire after
	 * a few minutes, so a seller who abandons and comes back needs a fresh link
	 * against the same account rather than a second account.
	 */
	public function handle_start(): void {
		$user_id = get_current_user_id();

		if ( 0 === $user_id ) {
			wp_safe_redirect( wp_login_url( $this->dashboard_url() ) );
			exit;
		}

		check_admin_referer( self::START_ACTION );

		$seller = $this->sellers->find_or_create( $user_id );

		if ( null === $seller ) {
			$this->redirect_with_notice( 'account_error' );
		}

		if ( '' === $seller->stripe_account_id ) {
			$user    = get_userdata( $user_id );
			$email   = $user instanceof \WP_User ? $user->user_email : '';
			$country = $this->resolve_seller_country( $user_id );

			$account = $this->stripe->create_express_account( $email, $country );

			if ( is_wp_error( $account ) ) {
				$this->log( 'Express account creation failed', $account );
				$this->redirect_with_notice( 'stripe_error' );
			}

			$seller->stripe_account_id = (string) ( $account['id'] ?? '' );
			$seller->country           = $country;
			$seller->onboarding_state  = Seller::ONBOARDING_STARTED;

			$this->sellers->save( $seller );
		}

		$link = $this->stripe->create_account_link(
			$seller->stripe_account_id,
			$this->return_url(),
			$this->start_url()
		);

		if ( is_wp_error( $link ) ) {
			$this->log( 'Account link creation failed', $link );
			$this->redirect_with_notice( 'stripe_error' );
		}

		$url = (string) ( $link['url'] ?? '' );

		if ( '' === $url ) {
			$this->redirect_with_notice( 'stripe_error' );
		}

		// Off-site to Stripe, so wp_safe_redirect's host allowlist does not apply.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Handle the seller returning from Stripe.
	 *
	 * Returning proves nothing on its own — Stripe sends the seller back
	 * whether or not verification succeeded — so the account is re-fetched and
	 * the capability flags are the source of truth.
	 */
	public function handle_return(): void {
		$user_id = get_current_user_id();

		if ( 0 === $user_id ) {
			wp_safe_redirect( wp_login_url( $this->dashboard_url() ) );
			exit;
		}

		$seller = $this->sellers->find( $user_id );

		if ( null === $seller || '' === $seller->stripe_account_id ) {
			$this->redirect_with_notice( 'account_error' );
		}

		$this->refresh( $seller );

		$this->redirect_with_notice(
			$seller->can_receive_payouts() ? 'onboarding_complete' : 'onboarding_pending'
		);
	}

	/**
	 * Pull current capability state from Stripe onto the seller row.
	 *
	 * Also used by the webhook handler for account.updated, so onboarding that
	 * completes after the seller has closed the tab is still picked up.
	 */
	public function refresh( Seller $seller ): bool {
		$account = $this->stripe->retrieve_account( $seller->stripe_account_id );

		if ( is_wp_error( $account ) ) {
			$this->log( 'Account refresh failed', $account );

			return false;
		}

		$seller->payouts_enabled = (bool) ( $account['payouts_enabled'] ?? false );
		$seller->charges_enabled = (bool) ( $account['charges_enabled'] ?? false );

		$country = (string) ( $account['country'] ?? '' );

		if ( '' !== $country ) {
			$seller->country = strtoupper( $country );
		}

		$requirements = is_array( $account['requirements'] ?? null ) ? $account['requirements'] : array();
		$disabled     = (string) ( $requirements['disabled_reason'] ?? '' );
		$due          = is_array( $requirements['currently_due'] ?? null ) ? $requirements['currently_due'] : array();

		if ( $seller->payouts_enabled && array() === $due ) {
			$seller->onboarding_state = Seller::ONBOARDING_COMPLETE;
		} elseif ( '' !== $disabled ) {
			$seller->onboarding_state = Seller::ONBOARDING_RESTRICTED;
		} else {
			$seller->onboarding_state = Seller::ONBOARDING_PENDING;
		}

		/*
		 * A verified seller who can be paid gets a higher listing ceiling. New
		 * and restricted accounts stay at the conservative default, which
		 * limits the damage a single bad actor can do before review catches up.
		 */
		$seller->listing_limit = Seller::ONBOARDING_COMPLETE === $seller->onboarding_state ? 10 : 2;

		return $this->sellers->save( $seller );
	}

	/**
	 * Best guess at the seller's country for account creation.
	 *
	 * Stripe requires a country up front and it cannot be changed afterwards,
	 * so this only seeds the value; the authoritative code comes back from
	 * Stripe once the seller has completed the form.
	 */
	private function resolve_seller_country( int $user_id ): string {
		$billing = get_user_meta( $user_id, 'billing_country', true );

		if ( is_string( $billing ) && 2 === strlen( $billing ) ) {
			return strtoupper( $billing );
		}

		if ( function_exists( 'wc_get_base_location' ) ) {
			$base = wc_get_base_location();

			if ( is_array( $base ) && ! empty( $base['country'] ) ) {
				return strtoupper( (string) $base['country'] );
			}
		}

		return 'US';
	}

	private function return_url(): string {
		return admin_url( 'admin-post.php?action=' . self::RETURN_ACTION );
	}

	/**
	 * Seller dashboard landing page.
	 *
	 * Falls back to the WooCommerce My Account page, which is where the seller
	 * dashboard template is rendered.
	 */
	private function dashboard_url(): string {
		$account_page = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : '';

		return is_string( $account_page ) && '' !== $account_page ? $account_page : home_url( '/' );
	}

	private function redirect_with_notice( string $notice ): void {
		wp_safe_redirect( add_query_arg( 'tm_notice', $notice, $this->dashboard_url() ) );
		exit;
	}

	private function log( string $message, \WP_Error $error ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error(
				$message . ': ' . $error->get_error_message(),
				array( 'source' => 'ticket-marketplace' )
			);
		}
	}
}
