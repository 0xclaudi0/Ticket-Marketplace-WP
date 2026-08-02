<?php
/**
 * What the platform owes a seller for one sold order line.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Escrow;

defined( 'ABSPATH' ) || exit;

final class Payout {

	/** Sale recorded, funds held in the platform balance, nothing transferred. */
	public const STATUS_PENDING = 'pending';

	/** A dispute or a failed verification is blocking release. */
	public const STATUS_FROZEN = 'frozen';

	/**
	 * Claimed by a release worker.
	 *
	 * A row sits here only for the duration of the Stripe call. It exists so a
	 * second overlapping cron run cannot pick up the same row.
	 */
	public const STATUS_RELEASING = 'releasing';

	/** Transfers are retried this many times before an operator is needed. */
	public const MAX_ATTEMPTS = 3;

	/** Transfer created at Stripe. */
	public const STATUS_RELEASED = 'released';

	/** Buyer refunded; the seller is owed nothing. */
	public const STATUS_REFUNDED = 'refunded';

	/** Transfer attempted and rejected. Needs an operator. */
	public const STATUS_FAILED = 'failed';

	public const DISPUTE_NONE     = 'none';
	public const DISPUTE_OPEN     = 'open';
	public const DISPUTE_UPHELD   = 'upheld';
	public const DISPUTE_REJECTED = 'rejected';

	/**
	 * How long after an event ends before a seller is paid.
	 *
	 * The buyer-protection window. An invalid ticket reveals itself at the
	 * door, so the money stays with the platform until the event is over and
	 * the buyer has had a chance to complain.
	 */
	public const RELEASE_DELAY = DAY_IN_SECONDS;

	public function __construct(
		public int $id = 0,
		public int $order_id = 0,
		public int $order_item_id = 0,
		public int $listing_id = 0,
		public int $seller_id = 0,
		public int $event_id = 0,
		public string $currency = '',
		public int $quantity = 1,
		public int $gross_minor = 0,
		public int $commission_minor = 0,
		public int $net_minor = 0,
		public int $rate_basis_points = 0,
		public int $rate_fixed_minor = 0,
		public string $rate_source = '',
		public string $status = self::STATUS_PENDING,
		public ?string $release_after = null,
		public ?string $released_at = null,
		public string $transfer_id = '',
		public int $attempts = 0,
		public ?string $last_error = null,
		public string $dispute_state = self::DISPUTE_NONE,
		public ?string $dispute_reason = null,
		public ?string $dispute_opened_at = null,
		public ?string $dispute_resolved_at = null,
		public ?string $created_at = null,
		public ?string $updated_at = null
	) {}

	/**
	 * @param array<string, mixed> $row Raw row from $wpdb.
	 */
	public static function from_row( array $row ): self {
		return new self(
			id: (int) ( $row['id'] ?? 0 ),
			order_id: (int) ( $row['order_id'] ?? 0 ),
			order_item_id: (int) ( $row['order_item_id'] ?? 0 ),
			listing_id: (int) ( $row['listing_id'] ?? 0 ),
			seller_id: (int) ( $row['seller_id'] ?? 0 ),
			event_id: (int) ( $row['event_id'] ?? 0 ),
			currency: (string) ( $row['currency'] ?? '' ),
			quantity: (int) ( $row['quantity'] ?? 1 ),
			gross_minor: (int) ( $row['gross_minor'] ?? 0 ),
			commission_minor: (int) ( $row['commission_minor'] ?? 0 ),
			net_minor: (int) ( $row['net_minor'] ?? 0 ),
			rate_basis_points: (int) ( $row['rate_basis_points'] ?? 0 ),
			rate_fixed_minor: (int) ( $row['rate_fixed_minor'] ?? 0 ),
			rate_source: (string) ( $row['rate_source'] ?? '' ),
			status: (string) ( $row['status'] ?? self::STATUS_PENDING ),
			release_after: isset( $row['release_after'] ) ? (string) $row['release_after'] : null,
			released_at: isset( $row['released_at'] ) ? (string) $row['released_at'] : null,
			transfer_id: (string) ( $row['transfer_id'] ?? '' ),
			attempts: (int) ( $row['attempts'] ?? 0 ),
			last_error: isset( $row['last_error'] ) ? (string) $row['last_error'] : null,
			dispute_state: (string) ( $row['dispute_state'] ?? self::DISPUTE_NONE ),
			dispute_reason: isset( $row['dispute_reason'] ) ? (string) $row['dispute_reason'] : null,
			dispute_opened_at: isset( $row['dispute_opened_at'] ) ? (string) $row['dispute_opened_at'] : null,
			dispute_resolved_at: isset( $row['dispute_resolved_at'] ) ? (string) $row['dispute_resolved_at'] : null,
			created_at: isset( $row['created_at'] ) ? (string) $row['created_at'] : null,
			updated_at: isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'order_id'            => $this->order_id,
			'order_item_id'       => $this->order_item_id,
			'listing_id'          => $this->listing_id,
			'seller_id'           => $this->seller_id,
			'event_id'            => $this->event_id,
			'currency'            => $this->currency,
			'quantity'            => $this->quantity,
			'gross_minor'         => $this->gross_minor,
			'commission_minor'    => $this->commission_minor,
			'net_minor'           => $this->net_minor,
			'rate_basis_points'   => $this->rate_basis_points,
			'rate_fixed_minor'    => $this->rate_fixed_minor,
			'rate_source'         => $this->rate_source,
			'status'              => $this->status,
			'release_after'       => $this->release_after,
			'released_at'         => $this->released_at,
			'transfer_id'         => $this->transfer_id,
			'attempts'            => $this->attempts,
			'last_error'          => $this->last_error,
			'dispute_state'       => $this->dispute_state,
			'dispute_reason'      => $this->dispute_reason,
			'dispute_opened_at'   => $this->dispute_opened_at,
			'dispute_resolved_at' => $this->dispute_resolved_at,
		);
	}

	/**
	 * Whether this row is eligible for a transfer right now.
	 */
	public function is_due( ?int $now = null ): bool {
		if ( self::STATUS_PENDING !== $this->status ) {
			return false;
		}

		if ( self::DISPUTE_NONE !== $this->dispute_state ) {
			return false;
		}

		if ( $this->net_minor <= 0 ) {
			// Nothing to send. A zero-net sale is settled, not owed.
			return false;
		}

		if ( null === $this->release_after ) {
			return false;
		}

		$due = strtotime( $this->release_after . ' UTC' );

		if ( false === $due ) {
			return false;
		}

		return $due <= ( $now ?? time() );
	}

	/**
	 * Idempotency key for the Stripe transfer.
	 *
	 * Derived from the payout row rather than generated, so a job that is
	 * retried after a timeout reuses the same key and Stripe returns the
	 * original transfer instead of creating a second one.
	 */
	public function idempotency_key(): string {
		return sprintf( 'tm_payout_%d_%d', $this->id, $this->net_minor );
	}

	public function is_disputed(): bool {
		return self::DISPUTE_OPEN === $this->dispute_state;
	}

	public function net(): float {
		return $this->net_minor / 100;
	}

	public function gross(): float {
		return $this->gross_minor / 100;
	}

	public function commission(): float {
		return $this->commission_minor / 100;
	}
}
