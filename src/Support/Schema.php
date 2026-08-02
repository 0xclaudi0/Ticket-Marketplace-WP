<?php
/**
 * Database schema definitions.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Support;

defined( 'ABSPATH' ) || exit;

final class Schema {

	/**
	 * Bumped whenever a table definition below changes, which triggers
	 * dbDelta on the next admin request.
	 */
	public const VERSION = 4;

	public const LISTINGS = 'tm_listings';
	public const SELLERS  = 'tm_sellers';
	public const PAYOUTS  = 'tm_payouts';

	public static function table( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . $name;
	}

	/**
	 * All CREATE TABLE statements, in dbDelta's expected format.
	 *
	 * dbDelta is fussy: two spaces after PRIMARY KEY, one field per line, and
	 * KEY names must be present. Do not reformat casually.
	 *
	 * @return string[]
	 */
	public static function definitions(): array {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$listings        = self::table( self::LISTINGS );
		$sellers         = self::table( self::SELLERS );

		$sql = array();

		/*
		 * Listings are a custom table rather than a CPT. They are transactional
		 * rows filtered hard on event + status + price, which postmeta handles
		 * badly. Money is stored in integer minor units to keep float rounding
		 * out of anything a seller gets paid from.
		 *
		 * The unique key on (event_id, barcode_hash) is the primary duplicate
		 * fraud defence. MySQL permits repeated NULLs in a unique index, which
		 * is exactly the behaviour we want: files whose barcode could not be
		 * extracted go to manual review instead of colliding with each other.
		 */
		$sql[] = "CREATE TABLE {$listings} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			seller_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NULL DEFAULT NULL,
			tier_id varchar(64) NOT NULL DEFAULT '',
			currency char(3) NOT NULL DEFAULT '',
			face_value_minor bigint(20) NOT NULL DEFAULT 0,
			ask_price_minor bigint(20) NOT NULL DEFAULT 0,
			quantity smallint(5) unsigned NOT NULL DEFAULT 1,
			quantity_sold smallint(5) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'draft',
			moderation_state varchar(20) NOT NULL DEFAULT 'pending',
			moderation_note text NULL,
			moderated_by bigint(20) unsigned NULL DEFAULT NULL,
			moderated_at datetime NULL DEFAULT NULL,
			barcode_hash char(64) NULL DEFAULT NULL,
			seat_info varchar(255) NOT NULL DEFAULT '',
			file_path varchar(255) NOT NULL DEFAULT '',
			file_name varchar(255) NOT NULL DEFAULT '',
			file_hash char(64) NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_barcode (event_id, barcode_hash),
			KEY event_status (event_id, status, moderation_state),
			KEY seller_status (seller_id, status),
			KEY product_id (product_id),
			KEY ask_price_minor (ask_price_minor),
			KEY event_file_hash (event_id, file_hash)
		) {$charset_collate};";

		/*
		 * One row per seller, keyed on the WordPress user. Kept separate from
		 * user meta because payout state and the DAC7 counters are queried
		 * across all sellers by the release job and the reporting screens.
		 *
		 * The commission columns are nullable, and NULL means "inherit". A zero
		 * has to stay distinguishable from "unset", because a negotiated 0%
		 * rate for one seller is a real arrangement and must not silently fall
		 * back to the global default.
		 */
		$sql[] = "CREATE TABLE {$sellers} (
			user_id bigint(20) unsigned NOT NULL,
			stripe_account_id varchar(64) NOT NULL DEFAULT '',
			onboarding_state varchar(20) NOT NULL DEFAULT 'none',
			payouts_enabled tinyint(1) NOT NULL DEFAULT 0,
			charges_enabled tinyint(1) NOT NULL DEFAULT 0,
			country char(2) NOT NULL DEFAULT '',
			phone_verified_at datetime NULL DEFAULT NULL,
			trust_score smallint(5) unsigned NOT NULL DEFAULT 0,
			listing_limit smallint(5) unsigned NOT NULL DEFAULT 2,
			commission_basis_points smallint(5) unsigned NULL DEFAULT NULL,
			commission_fixed_minor bigint(20) NULL DEFAULT NULL,
			dac7_year smallint(5) unsigned NOT NULL DEFAULT 0,
			dac7_transactions int(10) unsigned NOT NULL DEFAULT 0,
			dac7_volume_minor bigint(20) NOT NULL DEFAULT 0,
			dac7_tin varchar(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (user_id),
			KEY stripe_account_id (stripe_account_id),
			KEY onboarding_state (onboarding_state)
		) {$charset_collate};";

		/*
		 * One row per sold order line: the ledger the escrow release job works
		 * from.
		 *
		 * The commission breakdown is copied here at the moment of sale rather
		 * than recomputed at payout time. Rates change, and what a seller is
		 * owed for a past sale must not move when an admin edits the default a
		 * month later.
		 *
		 * UNIQUE on order_item_id makes payout creation idempotent. WooCommerce
		 * can fire the same status transition more than once, and paying a
		 * seller twice for one ticket is not recoverable by a retry.
		 */
		$payouts = self::table( self::PAYOUTS );

		$sql[] = "CREATE TABLE {$payouts} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			order_item_id bigint(20) unsigned NOT NULL,
			listing_id bigint(20) unsigned NOT NULL,
			seller_id bigint(20) unsigned NOT NULL,
			event_id bigint(20) unsigned NOT NULL,
			currency char(3) NOT NULL DEFAULT '',
			quantity smallint(5) unsigned NOT NULL DEFAULT 1,
			gross_minor bigint(20) NOT NULL DEFAULT 0,
			commission_minor bigint(20) NOT NULL DEFAULT 0,
			net_minor bigint(20) NOT NULL DEFAULT 0,
			rate_basis_points smallint(5) unsigned NOT NULL DEFAULT 0,
			rate_fixed_minor bigint(20) NOT NULL DEFAULT 0,
			rate_source varchar(20) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'pending',
			release_after datetime NULL DEFAULT NULL,
			released_at datetime NULL DEFAULT NULL,
			transfer_id varchar(64) NOT NULL DEFAULT '',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			last_error text NULL,
			dispute_state varchar(20) NOT NULL DEFAULT 'none',
			dispute_reason text NULL,
			dispute_opened_at datetime NULL DEFAULT NULL,
			dispute_resolved_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY order_item_id (order_item_id),
			KEY order_id (order_id),
			KEY seller_id (seller_id),
			KEY listing_id (listing_id),
			KEY due (status, release_after),
			KEY dispute_state (dispute_state)
		) {$charset_collate};";

		return $sql;
	}
}
