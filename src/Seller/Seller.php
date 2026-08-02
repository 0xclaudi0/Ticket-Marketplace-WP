<?php
/**
 * A marketplace seller.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Seller;

defined( 'ABSPATH' ) || exit;

final class Seller {

	public const ONBOARDING_NONE       = 'none';
	public const ONBOARDING_STARTED    = 'started';
	public const ONBOARDING_PENDING    = 'pending';
	public const ONBOARDING_COMPLETE   = 'complete';
	public const ONBOARDING_RESTRICTED = 'restricted';

	public function __construct(
		public int $user_id = 0,
		public string $stripe_account_id = '',
		public string $onboarding_state = self::ONBOARDING_NONE,
		public bool $payouts_enabled = false,
		public bool $charges_enabled = false,
		public string $country = '',
		public ?string $phone_verified_at = null,
		public int $trust_score = 0,
		public int $listing_limit = 2,
		/**
		 * Commission override for this seller. Null means inherit; zero is a
		 * genuine 0% arrangement and is not the same thing.
		 */
		public ?int $commission_basis_points = null,
		public ?int $commission_fixed_minor = null,
		public int $dac7_year = 0,
		public int $dac7_transactions = 0,
		public int $dac7_volume_minor = 0,
		public string $dac7_tin = '',
		public ?string $created_at = null,
		public ?string $updated_at = null
	) {}

	/**
	 * @param array<string, mixed> $row Raw row from $wpdb.
	 */
	public static function from_row( array $row ): self {
		return new self(
			user_id: (int) ( $row['user_id'] ?? 0 ),
			stripe_account_id: (string) ( $row['stripe_account_id'] ?? '' ),
			onboarding_state: (string) ( $row['onboarding_state'] ?? self::ONBOARDING_NONE ),
			payouts_enabled: (bool) ( $row['payouts_enabled'] ?? false ),
			charges_enabled: (bool) ( $row['charges_enabled'] ?? false ),
			country: (string) ( $row['country'] ?? '' ),
			phone_verified_at: isset( $row['phone_verified_at'] ) ? (string) $row['phone_verified_at'] : null,
			trust_score: (int) ( $row['trust_score'] ?? 0 ),
			listing_limit: (int) ( $row['listing_limit'] ?? 2 ),
			commission_basis_points: isset( $row['commission_basis_points'] ) && null !== $row['commission_basis_points']
				? (int) $row['commission_basis_points']
				: null,
			commission_fixed_minor: isset( $row['commission_fixed_minor'] ) && null !== $row['commission_fixed_minor']
				? (int) $row['commission_fixed_minor']
				: null,
			dac7_year: (int) ( $row['dac7_year'] ?? 0 ),
			dac7_transactions: (int) ( $row['dac7_transactions'] ?? 0 ),
			dac7_volume_minor: (int) ( $row['dac7_volume_minor'] ?? 0 ),
			dac7_tin: (string) ( $row['dac7_tin'] ?? '' ),
			created_at: isset( $row['created_at'] ) ? (string) $row['created_at'] : null,
			updated_at: isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'stripe_account_id' => $this->stripe_account_id,
			'onboarding_state'  => $this->onboarding_state,
			'payouts_enabled'   => $this->payouts_enabled ? 1 : 0,
			'charges_enabled'   => $this->charges_enabled ? 1 : 0,
			'country'           => $this->country,
			'phone_verified_at' => $this->phone_verified_at,
			'trust_score'       => $this->trust_score,
			'listing_limit'     => $this->listing_limit,
			'commission_basis_points' => $this->commission_basis_points,
			'commission_fixed_minor'  => $this->commission_fixed_minor,
			'dac7_year'         => $this->dac7_year,
			'dac7_transactions' => $this->dac7_transactions,
			'dac7_volume_minor' => $this->dac7_volume_minor,
			'dac7_tin'          => $this->dac7_tin,
		);
	}

	/**
	 * Whether we are willing to owe this seller money.
	 *
	 * Checked before a listing goes live rather than only at payout time: a
	 * ticket sold by someone we cannot pay becomes a support case and a refund,
	 * so it is better to block the listing.
	 */
	public function can_receive_payouts(): bool {
		return '' !== $this->stripe_account_id && $this->payouts_enabled;
	}

	public function phone_verified(): bool {
		return null !== $this->phone_verified_at && '' !== $this->phone_verified_at;
	}

	public function has_commission_override(): bool {
		return null !== $this->commission_basis_points;
	}

	/**
	 * DAC7 reporting thresholds for EU sellers: 30 transactions or €2,000 in a
	 * calendar year. Volume is compared in minor units of the platform's
	 * reporting currency.
	 */
	public const DAC7_TRANSACTION_THRESHOLD = 30;
	public const DAC7_VOLUME_THRESHOLD      = 200000;

	public function is_dac7_reportable(): bool {
		return $this->dac7_transactions >= self::DAC7_TRANSACTION_THRESHOLD
			|| $this->dac7_volume_minor >= self::DAC7_VOLUME_THRESHOLD;
	}

	/**
	 * Whether we still need to collect a tax identification number.
	 */
	public function needs_dac7_tin(): bool {
		return $this->is_dac7_reportable() && '' === trim( $this->dac7_tin );
	}
}
