<?php
/**
 * Persistence for payouts.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Escrow;

use TicketMarketplace\Support\Schema;

defined( 'ABSPATH' ) || exit;

final class PayoutRepository {

	/**
	 * @return array<string, string>
	 */
	private function formats(): array {
		return array(
			'id'                  => '%d',
			'order_id'            => '%d',
			'order_item_id'       => '%d',
			'listing_id'          => '%d',
			'seller_id'           => '%d',
			'event_id'            => '%d',
			'currency'            => '%s',
			'quantity'            => '%d',
			'gross_minor'         => '%d',
			'commission_minor'    => '%d',
			'net_minor'           => '%d',
			'rate_basis_points'   => '%d',
			'rate_fixed_minor'    => '%d',
			'rate_source'         => '%s',
			'status'              => '%s',
			'release_after'       => '%s',
			'released_at'         => '%s',
			'transfer_id'         => '%s',
			'attempts'            => '%d',
			'last_error'          => '%s',
			'dispute_state'       => '%s',
			'dispute_reason'      => '%s',
			'dispute_opened_at'   => '%s',
			'dispute_resolved_at' => '%s',
			'created_at'          => '%s',
			'updated_at'          => '%s',
		);
	}

	/**
	 * Format specifiers ordered to match the given data array.
	 *
	 * $wpdb applies formats positionally, so they must follow $data's key order.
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

	private function table(): string {
		return Schema::table( Schema::PAYOUTS );
	}

	public function find( int $id ): ?Payout {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM `' . $this->table() . '` WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? Payout::from_row( $row ) : null;
	}

	public function find_by_order_item( int $order_item_id ): ?Payout {
		global $wpdb;

		if ( $order_item_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM `' . $this->table() . '` WHERE order_item_id = %d', $order_item_id ),
			ARRAY_A
		);

		return is_array( $row ) ? Payout::from_row( $row ) : null;
	}

	/**
	 * @return Payout[]
	 */
	public function find_by_order( int $order_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM `' . $this->table() . '` WHERE order_id = %d ORDER BY id ASC', $order_id ),
			ARRAY_A
		);

		return is_array( $rows ) ? array_map( array( Payout::class, 'from_row' ), $rows ) : array();
	}

	/**
	 * Insert a payout, refusing to create a second row for the same order line.
	 *
	 * WooCommerce can fire a status transition more than once, and a duplicate
	 * payout row would pay the seller twice. The unique index on order_item_id
	 * is the enforcement; this returns the existing row instead of an error so
	 * callers can treat creation as idempotent.
	 */
	public function create( Payout $payout ): Payout|\WP_Error {
		global $wpdb;

		$existing = $this->find_by_order_item( $payout->order_item_id );

		if ( null !== $existing ) {
			return $existing;
		}

		$now  = current_time( 'mysql', true );
		$data = $payout->to_row();

		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		$suppressed = $wpdb->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->insert( $this->table(), $data, $this->formats_for( $data ) );

		$last_error = $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );

		if ( false === $result ) {
			// Lost a race against a concurrent insert: the other one wins.
			$existing = $this->find_by_order_item( $payout->order_item_id );

			if ( null !== $existing ) {
				return $existing;
			}

			return new \WP_Error( 'tm_payout_create_failed', $last_error );
		}

		$payout->id         = (int) $wpdb->insert_id;
		$payout->created_at = $now;
		$payout->updated_at = $now;

		return $payout;
	}

	public function save( Payout $payout ): bool {
		global $wpdb;

		if ( $payout->id <= 0 ) {
			return false;
		}

		$now                = current_time( 'mysql', true );
		$data               = $payout->to_row();
		$data['updated_at'] = $now;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$this->table(),
			$data,
			array( 'id' => $payout->id ),
			$this->formats_for( $data ),
			array( '%d' )
		);

		if ( false !== $result ) {
			$payout->updated_at = $now;
		}

		return false !== $result;
	}

	/**
	 * Claim a pending payout for release.
	 *
	 * The status flip is a conditional UPDATE, so only one worker can ever move
	 * a given row out of "pending". Without it, two overlapping cron runs would
	 * both see the same due row and both attempt a transfer; the Stripe
	 * idempotency key would catch that, but relying on it as the only guard
	 * means a network hiccup at the wrong moment becomes a double payment.
	 *
	 * @return bool True when this caller owns the row.
	 */
	public function claim_for_release( int $payout_id ): bool {
		global $wpdb;

		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$claimed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE `' . $table . '`
				 SET status = %s, attempts = attempts + 1, updated_at = %s
				 WHERE id = %d AND status = %s AND dispute_state = %s',
				'releasing',
				current_time( 'mysql', true ),
				$payout_id,
				Payout::STATUS_PENDING,
				Payout::DISPUTE_NONE
			)
		);

		return is_int( $claimed ) && $claimed > 0;
	}

	/**
	 * Payouts whose release date has passed and which are clear to send.
	 *
	 * @param int $limit Maximum rows per run.
	 * @param int|null $now Override the clock, for tests.
	 * @return Payout[]
	 */
	public function find_due( int $limit = 100, ?int $now = null ): array {
		global $wpdb;

		$limit = max( 1, min( 500, $limit ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', $now ?? time() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM `' . $this->table() . '`
				 WHERE status = %s AND dispute_state = %s
				 AND release_after IS NOT NULL AND release_after <= %s
				 AND net_minor > 0
				 ORDER BY release_after ASC
				 LIMIT %d',
				Payout::STATUS_PENDING,
				Payout::DISPUTE_NONE,
				$cutoff,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_map( array( Payout::class, 'from_row' ), $rows ) : array();
	}

	/**
	 * Aggregate a seller's earnings by payout status.
	 *
	 * @return array<string, array{count: int, net_minor: int}>
	 */
	public function totals_for_seller( int $seller_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT status, COUNT(*) AS row_count, SUM(net_minor) AS net_total
				 FROM `' . $this->table() . '`
				 WHERE seller_id = %d GROUP BY status',
				$seller_id
			),
			ARRAY_A
		);

		$totals = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$totals[ (string) $row['status'] ] = array(
				'count'     => (int) $row['row_count'],
				'net_minor' => (int) $row['net_total'],
			);
		}

		return $totals;
	}

	/**
	 * @param array<string, mixed> $args Supported: seller_id, status, dispute_state, limit, offset.
	 * @return Payout[]
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$where  = array( '1=1' );
		$params = array();

		foreach ( array( 'seller_id', 'order_id', 'listing_id', 'event_id' ) as $column ) {
			if ( empty( $args[ $column ] ) ) {
				continue;
			}

			$where[]  = "{$column} = %d";
			$params[] = (int) $args[ $column ];
		}

		foreach ( array( 'status', 'dispute_state' ) as $column ) {
			if ( empty( $args[ $column ] ) ) {
				continue;
			}

			$values       = (array) $args[ $column ];
			$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
			$where[]      = "{$column} IN ({$placeholders})";
			$params       = array_merge( $params, array_map( 'strval', $values ) );
		}

		$limit  = max( 1, min( 500, (int) ( $args['limit'] ?? 50 ) ) );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$sql = 'SELECT * FROM `' . $this->table() . '` WHERE ' . implode( ' AND ', $where )
			. ' ORDER BY id DESC LIMIT %d OFFSET %d';

		$params[] = $limit;
		$params[] = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );

		return is_array( $rows ) ? array_map( array( Payout::class, 'from_row' ), $rows ) : array();
	}
}
