<?php
/**
 * Activation and deactivation routines.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace;

use TicketMarketplace\Delivery\ProtectedStorage;
use TicketMarketplace\Support\Migrator;

defined( 'ABSPATH' ) || exit;

final class Installer {

	public const RELEASE_ESCROW_HOOK = 'tm_release_escrow';

	/**
	 * Set at activation, consumed on the next init.
	 *
	 * The My Account endpoints are registered on init, which has already run by
	 * the time an activation hook fires, so flushing here would produce rules
	 * that do not include them.
	 */
	public const FLUSH_FLAG = 'tm_flush_rewrites';

	public static function activate(): void {
		Migrator::install();
		ProtectedStorage::provision();
		self::add_capabilities();

		if ( ! wp_next_scheduled( self::RELEASE_ESCROW_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::RELEASE_ESCROW_HOOK );
		}

		update_option( self::FLUSH_FLAG, 1 );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::RELEASE_ESCROW_HOOK );
		flush_rewrite_rules();
	}

	/**
	 * Ops reviewers need to moderate listings without full administrator
	 * access, so moderation gets its own capability rather than reusing
	 * manage_woocommerce.
	 */
	private static function add_capabilities(): void {
		$role = get_role( 'administrator' );

		if ( $role instanceof \WP_Role ) {
			$role->add_cap( 'tm_moderate_listings' );
			$role->add_cap( 'tm_manage_events' );
			$role->add_cap( 'tm_view_payouts' );
		}
	}
}
