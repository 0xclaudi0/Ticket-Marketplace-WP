<?php
/**
 * Schema installation and upgrades.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Support;

use TicketMarketplace\Delivery\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

final class Migrator {

	private const OPTION = 'tm_schema_version';

	/**
	 * Run dbDelta when the stored schema version is behind the code.
	 *
	 * Safe to call on every request: the option check is a single autoloaded
	 * read and dbDelta only runs when the version actually moved.
	 */
	public static function maybe_upgrade(): void {
		$installed = (int) get_option( self::OPTION, 0 );

		if ( $installed >= Schema::VERSION ) {
			return;
		}

		self::install();

		/*
		 * Version 4 moved ticket storage out of the web root. Files uploaded
		 * before that are still in uploads/ and would resolve to nothing, so
		 * buyers would lose access to tickets they had paid for.
		 */
		if ( $installed > 0 && $installed < 4 ) {
			ProtectedStorage::migrate_from_uploads();
		}
	}

	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( Schema::definitions() as $definition ) {
			dbDelta( $definition );
		}

		update_option( self::OPTION, Schema::VERSION, true );
	}
}
