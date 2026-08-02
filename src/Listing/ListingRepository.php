<?php
/**
 * Persistence for listings.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Listing;

use TicketMarketplace\Support\Schema;

defined( 'ABSPATH' ) || exit;

final class ListingRepository {

	/**
	 * Column format specifiers for $wpdb, in to_row() key order.
	 *
	 * @return array<string, string>
	 */
	private function formats(): array {
		return array(
			'event_id'         => '%d',
			'seller_id'        => '%d',
			'product_id'       => '%d',
			'tier_id'          => '%s',
			'currency'         => '%s',
			'face_value_minor' => '%d',
			'ask_price_minor'  => '%d',
			'quantity'         => '%d',
			'quantity_sold'    => '%d',
			'status'           => '%s',
			'moderation_state' => '%s',
			'moderation_note'  => '%s',
			'moderated_by'     => '%d',
			'moderated_at'     => '%s',
			'barcode_hash'     => '%s',
			'seat_info'        => '%s',
			'file_path'        => '%s',
			'file_name'        => '%s',
			'file_hash'        => '%s',
			'created_at'       => '%s',
			'updated_at'       => '%s',
		);
	}

	private function table(): string {
		return Schema::table( Schema::LISTINGS );
	}

	/**
	 * Format specifiers ordered to match the given data array.
	 *
	 * $wpdb applies the format array positionally, so it must follow $data's
	 * key order rather than the canonical column order. Deriving it from
	 * $data's keys keeps the two in step no matter what order a caller built
	 * the array in.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @return string[]
	 */
	private function formats_for( array $data ): array {
		$formats = $this->formats();
		$ordered = array();

		foreach ( array_keys( $data ) as $column ) {
			$ordered[] = $formats[ $column ] ?? '%s';
		}

		return $ordered;
	}

	public function find( int $id ): ?Listing {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM `' . $this->table() . '` WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? Listing::from_row( $row ) : null;
	}

	public function find_by_product( int $product_id ): ?Listing {
		global $wpdb;

		if ( $product_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM `' . $this->table() . '` WHERE product_id = %d', $product_id ),
			ARRAY_A
		);

		return is_array( $row ) ? Listing::from_row( $row ) : null;
	}

	/**
	 * Insert or update, returning the listing id, or a WP_Error on failure.
	 *
	 * The duplicate-barcode unique key surfaces here as a database error. It is
	 * translated into a specific message because it is a real user-facing case
	 * rather than a bug: the ticket has already been listed.
	 */
	public function save( Listing $listing ): int|\WP_Error {
		global $wpdb;

		$now  = current_time( 'mysql', true );
		$data = $listing->to_row();

		if ( $listing->id > 0 ) {
			$data['updated_at'] = $now;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->update(
				$this->table(),
				$data,
				array( 'id' => $listing->id ),
				$this->formats_for( $data ),
				array( '%d' )
			);

			if ( false === $result ) {
				return $this->translate_db_error( $wpdb->last_error );
			}

			$listing->updated_at = $now;

			return $listing->id;
		}

		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->insert(
			$this->table(),
			$data,
			$this->formats_for( $data )
		);

		if ( false === $result ) {
			return $this->translate_db_error( $wpdb->last_error );
		}

		$listing->id         = (int) $wpdb->insert_id;
		$listing->created_at = $now;
		$listing->updated_at = $now;

		return $listing->id;
	}

	/**
	 * Atomically claim stock for a sale.
	 *
	 * Written as a single conditional UPDATE rather than read-then-write so two
	 * concurrent checkouts cannot both pass an availability check and oversell
	 * a ticket that exists exactly once. Returns false when there was not
	 * enough left to claim.
	 *
	 * The condition is stated as an addition rather than `quantity -
	 * quantity_sold >= n`, because both columns are unsigned: if quantity_sold
	 * ever exceeded quantity, that subtraction would raise an out-of-range
	 * error instead of simply failing the comparison.
	 */
	public function claim_quantity( int $listing_id, int $quantity ): bool {
		global $wpdb;

		if ( $listing_id <= 0 || $quantity <= 0 ) {
			return false;
		}

		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$claimed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE `' . $table . '`
				 SET quantity_sold = quantity_sold + %d, updated_at = %s
				 WHERE id = %d AND quantity >= quantity_sold + %d',
				$quantity,
				current_time( 'mysql', true ),
				$listing_id,
				$quantity
			)
		);

		return is_int( $claimed ) && $claimed > 0;
	}

	/**
	 * Return previously claimed stock, e.g. when an order is cancelled.
	 *
	 * The clamp is `- LEAST(quantity_sold, n)` rather than
	 * `GREATEST(0, quantity_sold - n)`. Both express the same intent, but
	 * quantity_sold is SMALLINT UNSIGNED, and on an unsigned column MySQL
	 * raises "value is out of range" for the subtraction itself before
	 * GREATEST ever sees the result. That aborted the whole UPDATE, so an
	 * over-release left the stock claimed and the ticket permanently unbuyable.
	 * Subtracting LEAST() cannot underflow.
	 */
	public function release_quantity( int $listing_id, int $quantity ): bool {
		global $wpdb;

		if ( $listing_id <= 0 || $quantity <= 0 ) {
			return false;
		}

		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$released = $wpdb->query(
			$wpdb->prepare(
				'UPDATE `' . $table . '`
				 SET quantity_sold = quantity_sold - LEAST(quantity_sold, %d), updated_at = %s
				 WHERE id = %d',
				$quantity,
				current_time( 'mysql', true ),
				$listing_id
			)
		);

		return is_int( $released ) && $released > 0;
	}

	/**
	 * How many listings a seller already has on one event.
	 *
	 * Used for the per-market listing ceiling. Delisted and rejected listings
	 * are excluded so a seller is not permanently penalised for a withdrawn
	 * listing.
	 */
	public function count_for_seller_event( int $seller_id, int $event_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM `' . $this->table() . '`
				 WHERE seller_id = %d AND event_id = %d
				 AND status NOT IN (%s, %s) AND moderation_state != %s',
				$seller_id,
				$event_id,
				Listing::STATUS_DELISTED,
				Listing::STATUS_EXPIRED,
				Listing::MODERATION_REJECTED
			)
		);
	}

	/**
	 * Whether a barcode is already recorded against an event.
	 *
	 * The unique index is the real enforcement; this exists so the listing form
	 * can reject a duplicate with a useful message instead of a DB error.
	 */
	public function barcode_exists( int $event_id, string $barcode_hash, int $ignore_listing_id = 0 ): bool {
		global $wpdb;

		if ( '' === $barcode_hash ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM `' . $this->table() . '`
				 WHERE event_id = %d AND barcode_hash = %s AND id != %d LIMIT 1',
				$event_id,
				$barcode_hash,
				$ignore_listing_id
			)
		);

		return null !== $found;
	}

	/**
	 * Whether a byte-identical file has already been listed for an event.
	 *
	 * A second duplicate signal alongside the barcode. It catches the case the
	 * barcode check cannot: a ticket whose barcode could not be extracted, and
	 * which is then uploaded again by the same or another seller. Enforced in
	 * the validator rather than by a unique index, because a seller who
	 * withdraws and relists the same ticket is legitimate.
	 */
	public function file_hash_exists( int $event_id, string $file_hash, int $ignore_listing_id = 0 ): bool {
		global $wpdb;

		if ( '' === $file_hash ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM `' . $this->table() . '`
				 WHERE event_id = %d AND file_hash = %s AND id != %d
				 AND status NOT IN (%s, %s) LIMIT 1',
				$event_id,
				$file_hash,
				$ignore_listing_id,
				Listing::STATUS_DELISTED,
				Listing::STATUS_EXPIRED
			)
		);

		return null !== $found;
	}

	/**
	 * Query listings.
	 *
	 * @param array<string, mixed> $args Supported: event_id, seller_id, status,
	 *                                   moderation_state, purchasable_only,
	 *                                   orderby, order, limit, offset.
	 * @return Listing[]
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['event_id'] ) ) {
			$where[]  = 'event_id = %d';
			$params[] = (int) $args['event_id'];
		}

		if ( ! empty( $args['seller_id'] ) ) {
			$where[]  = 'seller_id = %d';
			$params[] = (int) $args['seller_id'];
		}

		if ( ! empty( $args['purchasable_only'] ) ) {
			// Comparison, not subtraction: see claim_quantity() on unsigned underflow.
			$where[]  = 'status = %s AND moderation_state = %s AND quantity > quantity_sold';
			$params[] = Listing::STATUS_ACTIVE;
			$params[] = Listing::MODERATION_APPROVED;
		} else {
			foreach ( array( 'status', 'moderation_state' ) as $column ) {
				if ( empty( $args[ $column ] ) ) {
					continue;
				}

				$values      = (array) $args[ $column ];
				$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
				$where[]     = "{$column} IN ({$placeholders})";
				$params      = array_merge( $params, array_map( 'strval', $values ) );
			}
		}

		$allowed_orderby = array( 'id', 'ask_price_minor', 'created_at', 'updated_at' );
		$orderby         = in_array( $args['orderby'] ?? '', $allowed_orderby, true )
			? (string) $args['orderby']
			: 'created_at';
		$order           = 'ASC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';

		$limit  = max( 1, min( 200, (int) ( $args['limit'] ?? 50 ) ) );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$sql = 'SELECT * FROM `' . $this->table() . '` WHERE ' . implode( ' AND ', $where )
			. " ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";

		$params[] = $limit;
		$params[] = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( array( Listing::class, 'from_row' ), $rows );
	}

	private function translate_db_error( string $error ): \WP_Error {
		if ( str_contains( $error, 'event_barcode' ) || str_contains( strtolower( $error ), 'duplicate entry' ) ) {
			return new \WP_Error(
				'tm_duplicate_barcode',
				__( 'This ticket has already been listed. Each ticket can only be listed once.', 'ticket-marketplace' )
			);
		}

		return new \WP_Error(
			'tm_listing_save_failed',
			__( 'The listing could not be saved. Please try again.', 'ticket-marketplace' )
		);
	}
}
