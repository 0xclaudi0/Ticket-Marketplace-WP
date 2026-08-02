<?php
/**
 * Runs the escrow release on a schedule.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Escrow;

use TicketMarketplace\Installer;
use TicketMarketplace\Listing\ListingService;

defined( 'ABSPATH' ) || exit;

final class ReleaseScheduler {

	/** How many payouts one run will attempt. */
	private const BATCH_SIZE = 100;

	public function __construct(
		private readonly EscrowManager $escrow,
		private readonly ListingService $listings
	) {}

	public function register(): void {
		add_action( Installer::RELEASE_ESCROW_HOOK, array( $this, 'run' ) );

		// Activation schedules the job, but a site that had the plugin active
		// before the hook existed, or whose cron entry was cleared, would never
		// pay anyone. Re-assert it cheaply on every load.
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	public function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( Installer::RELEASE_ESCROW_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Installer::RELEASE_ESCROW_HOOK );
		}
	}

	/**
	 * Release everything due and tidy up finished events.
	 *
	 * @param int|null $now Override the clock, for tests.
	 * @return array{released: int, failed: int, skipped: int, expired: int}
	 */
	public function run( ?int $now = null ): array {
		$summary = $this->escrow->release_due( self::BATCH_SIZE, $now );

		$summary['expired'] = $this->listings->expire_past_events();

		if ( $summary['released'] > 0 || $summary['failed'] > 0 ) {
			$this->log(
				sprintf(
					'Escrow release: %d released, %d failed, %d skipped, %d listings expired.',
					$summary['released'],
					$summary['failed'],
					$summary['skipped'],
					$summary['expired']
				)
			);
		}

		return $summary;
	}

	private function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info( $message, array( 'source' => 'ticket-marketplace' ) );
		}
	}
}
