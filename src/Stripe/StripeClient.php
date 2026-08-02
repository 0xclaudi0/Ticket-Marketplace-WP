<?php
/**
 * Thin Stripe REST client.
 *
 * Deliberately not the official PHP SDK. Two WordPress plugins each bundling a
 * different major version of stripe-php is a well-known way to break a site,
 * and the surface we need (accounts, account links, transfers, balance) is
 * small enough to call directly.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Stripe;

defined( 'ABSPATH' ) || exit;

final class StripeClient implements PayoutGateway {

	private const API_BASE    = 'https://api.stripe.com/v1/';
	private const API_VERSION = '2024-06-20';

	public function __construct( private readonly string $secret_key ) {}

	/**
	 * Build a client from stored settings.
	 *
	 * The key is read from a constant first so production deployments can keep
	 * it out of the database entirely.
	 */
	public static function from_settings(): self {
		if ( defined( 'TM_STRIPE_SECRET_KEY' ) && is_string( TM_STRIPE_SECRET_KEY ) ) {
			return new self( TM_STRIPE_SECRET_KEY );
		}

		$settings = get_option( 'tm_stripe_settings', array() );
		$key      = is_array( $settings ) ? (string) ( $settings['secret_key'] ?? '' ) : '';

		return new self( $key );
	}

	public function is_configured(): bool {
		return '' !== $this->secret_key;
	}

	/**
	 * Create an Express connected account for a seller.
	 *
	 * Express is chosen over Custom so Stripe runs identity verification and
	 * hosts the onboarding form. Building KYC ourselves for a worldwide seller
	 * base is not a reasonable trade.
	 *
	 * @param string $email   Seller email.
	 * @param string $country Two-letter country of the seller.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_express_account( string $email, string $country ) {
		return $this->post(
			'accounts',
			array(
				'type'                 => 'express',
				'email'                => $email,
				'country'              => strtoupper( $country ),
				'capabilities'         => array(
					'transfers' => array( 'requested' => 'true' ),
				),
				'business_type'        => 'individual',
				'business_profile'     => array(
					// Stripe treats ticket resale as restricted-but-allowed. Declaring
					// the MCC honestly at creation avoids a later account review
					// discovering it and freezing payouts.
					'mcc'                => '7922',
					'product_description' => 'Peer-to-peer resale of event tickets originally purchased for personal use.',
				),
				'settings'             => array(
					'payouts' => array(
						// Payout timing is controlled by our escrow release job holding
						// funds in the platform balance, not by delaying payouts on the
						// connected account. Stripe caps that delay at 90 days and
						// events are routinely sold further out than that.
						'schedule' => array( 'interval' => 'daily' ),
					),
				),
				'tos_acceptance'       => array( 'service_agreement' => 'full' ),
			)
		);
	}

	/**
	 * Create a one-time onboarding or update link.
	 *
	 * @param string $account_id  Connected account.
	 * @param string $return_url  Where Stripe sends the seller on success.
	 * @param string $refresh_url Where Stripe sends the seller if the link expired.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_account_link( string $account_id, string $return_url, string $refresh_url ) {
		return $this->post(
			'account_links',
			array(
				'account'     => $account_id,
				'return_url'  => $return_url,
				'refresh_url' => $refresh_url,
				'type'        => 'account_onboarding',
			)
		);
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public function retrieve_account( string $account_id ) {
		return $this->get( 'accounts/' . rawurlencode( $account_id ) );
	}

	/**
	 * Move funds from the platform balance to a seller.
	 *
	 * This is the payout half of "separate charges and transfers": the buyer's
	 * payment landed in the platform balance at checkout and nothing was owed
	 * to the seller until this call, which the escrow job makes the day after
	 * the event.
	 *
	 * @param string $account_id     Destination connected account.
	 * @param int    $amount_minor   Amount in minor units.
	 * @param string $currency       ISO currency code.
	 * @param string $idempotency_key Stable key so a retried job cannot pay twice.
	 * @param array<string, string> $metadata Extra context stored on the transfer.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_transfer(
		string $account_id,
		int $amount_minor,
		string $currency,
		string $idempotency_key,
		array $metadata = array()
	) {
		if ( $amount_minor <= 0 ) {
			return new \WP_Error( 'tm_invalid_transfer_amount', 'Transfer amount must be positive.' );
		}

		return $this->post(
			'transfers',
			array(
				'amount'      => $amount_minor,
				'currency'    => strtolower( $currency ),
				'destination' => $account_id,
				'metadata'    => $metadata,
			),
			$idempotency_key
		);
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public function retrieve_balance() {
		return $this->get( 'balance' );
	}

	/**
	 * @param array<string, mixed> $body Request parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function post( string $path, array $body, string $idempotency_key = '' ) {
		$headers = $this->headers();

		if ( '' !== $idempotency_key ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}

		return $this->request(
			$path,
			array(
				'method'  => 'POST',
				'headers' => $headers,
				'body'    => $this->encode( $body ),
			)
		);
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private function get( string $path ) {
		return $this->request(
			$path,
			array(
				'method'  => 'GET',
				'headers' => $this->headers(),
			)
		);
	}

	/**
	 * @param array<string, mixed> $args wp_remote_request arguments.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( string $path, array $args ) {
		if ( ! $this->is_configured() ) {
			return new \WP_Error( 'tm_stripe_not_configured', __( 'Stripe is not configured.', 'ticket-marketplace' ) );
		}

		$args['timeout'] = 30;

		$response = wp_remote_request( self::API_BASE . $path, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'tm_stripe_bad_response', __( 'Unreadable response from Stripe.', 'ticket-marketplace' ) );
		}

		if ( $code >= 400 ) {
			$error = is_array( $data['error'] ?? null ) ? $data['error'] : array();

			return new \WP_Error(
				'tm_stripe_error_' . (string) ( $error['code'] ?? $code ),
				(string) ( $error['message'] ?? __( 'Stripe rejected the request.', 'ticket-marketplace' ) ),
				array(
					'status' => $code,
					'type'   => (string) ( $error['type'] ?? '' ),
				)
			);
		}

		return $data;
	}

	/**
	 * @return array<string, string>
	 */
	private function headers(): array {
		return array(
			'Authorization'  => 'Bearer ' . $this->secret_key,
			'Stripe-Version' => self::API_VERSION,
			'Content-Type'   => 'application/x-www-form-urlencoded',
		);
	}

	/**
	 * Encode parameters in the bracketed form Stripe expects for nesting.
	 *
	 * http_build_query alone produces indices for nested arrays that Stripe
	 * accepts, so this exists mainly to normalise booleans, which would
	 * otherwise arrive as "1" and "" instead of "true" and "false".
	 *
	 * @param array<string, mixed> $body Parameters.
	 */
	private function encode( array $body ): string {
		array_walk_recursive(
			$body,
			static function ( &$value ): void {
				if ( is_bool( $value ) ) {
					$value = $value ? 'true' : 'false';
				}
			}
		);

		return http_build_query( $body, '', '&', PHP_QUERY_RFC3986 );
	}
}
