<?php
/**
 * A single ticket listing.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Listing;

use TicketMarketplace\Event\EventRecord;

defined( 'ABSPATH' ) || exit;

final class Listing {

	public const STATUS_DRAFT     = 'draft';
	public const STATUS_ACTIVE    = 'active';
	public const STATUS_SOLD_OUT  = 'sold_out';
	public const STATUS_DELISTED  = 'delisted';
	public const STATUS_EXPIRED   = 'expired';

	public const MODERATION_PENDING  = 'pending';
	public const MODERATION_APPROVED = 'approved';
	public const MODERATION_REJECTED = 'rejected';

	public function __construct(
		public int $id = 0,
		public int $event_id = 0,
		public int $seller_id = 0,
		public ?int $product_id = null,
		public string $tier_id = '',
		public string $currency = '',
		public int $face_value_minor = 0,
		public int $ask_price_minor = 0,
		public int $quantity = 1,
		public int $quantity_sold = 0,
		public string $status = self::STATUS_DRAFT,
		public string $moderation_state = self::MODERATION_PENDING,
		public string $moderation_note = '',
		public ?int $moderated_by = null,
		public ?string $moderated_at = null,
		public ?string $barcode_hash = null,
		public string $seat_info = '',
		public string $file_path = '',
		public string $file_name = '',
		public ?string $file_hash = null,
		public ?string $created_at = null,
		public ?string $updated_at = null
	) {}

	/**
	 * Hydrate from a database row.
	 *
	 * @param array<string, mixed> $row Raw row from $wpdb.
	 */
	public static function from_row( array $row ): self {
		$barcode = isset( $row['barcode_hash'] ) && '' !== (string) $row['barcode_hash']
			? (string) $row['barcode_hash']
			: null;

		return new self(
			id: (int) ( $row['id'] ?? 0 ),
			event_id: (int) ( $row['event_id'] ?? 0 ),
			seller_id: (int) ( $row['seller_id'] ?? 0 ),
			product_id: isset( $row['product_id'] ) && $row['product_id'] > 0 ? (int) $row['product_id'] : null,
			tier_id: (string) ( $row['tier_id'] ?? '' ),
			currency: (string) ( $row['currency'] ?? '' ),
			face_value_minor: (int) ( $row['face_value_minor'] ?? 0 ),
			ask_price_minor: (int) ( $row['ask_price_minor'] ?? 0 ),
			quantity: (int) ( $row['quantity'] ?? 1 ),
			quantity_sold: (int) ( $row['quantity_sold'] ?? 0 ),
			status: (string) ( $row['status'] ?? self::STATUS_DRAFT ),
			moderation_state: (string) ( $row['moderation_state'] ?? self::MODERATION_PENDING ),
			moderation_note: (string) ( $row['moderation_note'] ?? '' ),
			moderated_by: isset( $row['moderated_by'] ) && $row['moderated_by'] > 0 ? (int) $row['moderated_by'] : null,
			moderated_at: isset( $row['moderated_at'] ) ? (string) $row['moderated_at'] : null,
			barcode_hash: $barcode,
			seat_info: (string) ( $row['seat_info'] ?? '' ),
			file_path: (string) ( $row['file_path'] ?? '' ),
			file_name: (string) ( $row['file_name'] ?? '' ),
			file_hash: isset( $row['file_hash'] ) && '' !== (string) $row['file_hash']
				? (string) $row['file_hash']
				: null,
			created_at: isset( $row['created_at'] ) ? (string) $row['created_at'] : null,
			updated_at: isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null
		);
	}

	/**
	 * Column values for persistence, excluding the primary key.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'event_id'         => $this->event_id,
			'seller_id'        => $this->seller_id,
			'product_id'       => $this->product_id,
			'tier_id'          => $this->tier_id,
			'currency'         => $this->currency,
			'face_value_minor' => $this->face_value_minor,
			'ask_price_minor'  => $this->ask_price_minor,
			'quantity'         => $this->quantity,
			'quantity_sold'    => $this->quantity_sold,
			'status'           => $this->status,
			'moderation_state' => $this->moderation_state,
			'moderation_note'  => $this->moderation_note,
			'moderated_by'     => $this->moderated_by,
			'moderated_at'     => $this->moderated_at,
			'barcode_hash'     => $this->barcode_hash,
			'seat_info'        => $this->seat_info,
			'file_path'        => $this->file_path,
			'file_name'        => $this->file_name,
			'file_hash'        => $this->file_hash,
		);
	}

	public function event(): ?EventRecord {
		return EventRecord::find( $this->event_id );
	}

	public function quantity_available(): int {
		return max( 0, $this->quantity - $this->quantity_sold );
	}

	/**
	 * Whether the listing should be visible and buyable.
	 *
	 * Both gates must hold: an approved listing that has been delisted is not
	 * purchasable, and neither is an active listing still awaiting review.
	 */
	public function is_purchasable(): bool {
		return self::STATUS_ACTIVE === $this->status
			&& self::MODERATION_APPROVED === $this->moderation_state
			&& $this->quantity_available() > 0;
	}

	public function ask_price(): float {
		return $this->ask_price_minor / 100;
	}

	public function face_value(): float {
		return $this->face_value_minor / 100;
	}
}
