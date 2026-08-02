<?php
/**
 * Persistence for sellers.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Seller;

use TicketMarketplace\Support\Schema;

defined( 'ABSPATH' ) || exit;

final class SellerRepository {

	/**
	 * @return array<string, string>
	 */
	private function formats(): array {
		return array(
			'user_id'           => '%d',
			'stripe_account_id' => '%s',
			'onboarding_state'  => '%s',
			'payouts_enabled'   => '%d',
			'charges_enabled'   => '%d',
			'country'           => '%s',
			'phone_verified_at' => '%s',
			'trust_score'       => '%d',
			'listing_limit'     => '%d',
			'commission_basis_points' => '%d',
			'commission_fixed_minor'  => '%d',
			'dac7_year'         => '%d',
			'dac7_transactions' => '%d',
			'dac7_volume_minor' => '%d',
			'dac7_tin'          => '%s',
			'created_at'        => '%s',
			'updated_at'        => '%s',
		);
	}

	private function table(): string {
		return Schema::table( Schema::SELLERS );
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

	public function find( int $user_id ): ?Seller {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM `' . $this->table() . '` WHERE user_id = %d', $user_id ),
			ARRAY_A
		);

		return is_array( $row ) ? Seller::from_row( $row ) : null;
	}

	public function find_by_stripe_account( string $account_id ): ?Seller {
		global $wpdb;

		if ( '' === $account_id ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM `' . $this->table() . '` WHERE stripe_account_id = %s', $account_id ),
			ARRAY_A
		);

		return is_array( $row ) ? Seller::from_row( $row ) : null;
	}

	/**
	 * Fetch the seller row for a user, creating a blank one if absent.
	 */
	public function find_or_create( int $user_id ): ?Seller {
		$seller = $this->find( $user_id );

		if ( null !== $seller ) {
			return $seller;
		}

		if ( $user_id <= 0 || false === get_userdata( $user_id ) ) {
			return null;
		}

		$seller = new Seller( user_id: $user_id );

		return $this->save( $seller ) ? $seller : null;
	}

	public function save( Seller $seller ): bool {
		global $wpdb;

		if ( $seller->user_id <= 0 ) {
			return false;
		}

		$now    = current_time( 'mysql', true );
		$exists = null !== $this->find( $seller->user_id );

		$data = $seller->to_row();

		if ( $exists ) {
			$data['updated_at'] = $now;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->update(
				$this->table(),
				$data,
				array( 'user_id' => $seller->user_id ),
				$this->formats_for( $data ),
				array( '%d' )
			);

			if ( false !== $result ) {
				$seller->updated_at = $now;
			}

			return false !== $result;
		}

		$data['user_id']    = $seller->user_id;
		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->insert(
			$this->table(),
			$data,
			$this->formats_for( $data )
		);

		if ( false !== $result ) {
			$seller->created_at = $now;
			$seller->updated_at = $now;
		}

		return false !== $result;
	}

	/**
	 * Sellers who reached a DAC7 reporting threshold in a given year.
	 *
	 * Either threshold is enough, so the query is an OR rather than an AND: a
	 * seller with 30 small sales is reportable even well under the volume
	 * figure, and one large sale over the volume threshold is reportable on its
	 * own.
	 *
	 * @return Seller[]
	 */
	public function reportable( int $year ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM `' . $this->table() . '`
				 WHERE dac7_year = %d AND (dac7_transactions >= %d OR dac7_volume_minor >= %d)
				 ORDER BY dac7_volume_minor DESC',
				$year,
				Seller::DAC7_TRANSACTION_THRESHOLD,
				Seller::DAC7_VOLUME_THRESHOLD
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_map( array( Seller::class, 'from_row' ), $rows ) : array();
	}

	/**
	 * Record a completed sale against the seller's DAC7 counters.
	 *
	 * Counters are per calendar year and reset when the year rolls over. This
	 * runs from day one because DAC7 reporting cannot be reconstructed later
	 * from data that was never recorded.
	 *
	 * @param int $user_id      Seller user ID.
	 * @param int $amount_minor Gross sale amount in minor units.
	 * @param int $year         Calendar year of the sale.
	 */
	public function record_sale( int $user_id, int $amount_minor, int $year ): void {
		$seller = $this->find_or_create( $user_id );

		if ( null === $seller ) {
			return;
		}

		if ( $seller->dac7_year !== $year ) {
			$seller->dac7_year         = $year;
			$seller->dac7_transactions = 0;
			$seller->dac7_volume_minor = 0;
		}

		++$seller->dac7_transactions;
		$seller->dac7_volume_minor += max( 0, $amount_minor );

		$this->save( $seller );
	}
}
