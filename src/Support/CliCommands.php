<?php
/**
 * WP-CLI commands for operating the marketplace.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Support;

use TicketMarketplace\Escrow\Payout;

use function TicketMarketplace\plugin;

defined( 'ABSPATH' ) || exit;

final class CliCommands {

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		\WP_CLI::add_command( 'tm escrow-release', array( self::class, 'escrow_release' ) );
		\WP_CLI::add_command( 'tm payouts', array( self::class, 'payouts' ) );
		\WP_CLI::add_command( 'tm moderate', array( self::class, 'moderate' ) );
	}

	/**
	 * Release every payout that is due.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would be released without transferring anything.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public static function escrow_release( array $args, array $assoc_args ): void {
		$dry_run = isset( $assoc_args['dry-run'] );

		if ( $dry_run ) {
			$due = plugin()->payouts()->find_due( 500 );

			if ( array() === $due ) {
				\WP_CLI::success( 'Nothing is due for release.' );

				return;
			}

			foreach ( $due as $payout ) {
				\WP_CLI::log(
					sprintf(
						'payout %d: order %d, seller %d, %s %s due %s',
						$payout->id,
						$payout->order_id,
						$payout->seller_id,
						$payout->currency,
						number_format( $payout->net(), 2 ),
						(string) $payout->release_after
					)
				);
			}

			\WP_CLI::success( sprintf( '%d payouts would be released.', count( $due ) ) );

			return;
		}

		$summary = plugin()->release_scheduler()->run();

		\WP_CLI::success(
			sprintf(
				'%d released, %d failed, %d skipped, %d listings expired.',
				$summary['released'],
				$summary['failed'],
				$summary['skipped'],
				$summary['expired']
			)
		);
	}

	/**
	 * List payouts.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter by status: pending, releasing, released, frozen, refunded, failed.
	 *
	 * [--seller=<id>]
	 * : Filter by seller user ID.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public static function payouts( array $args, array $assoc_args ): void {
		$query = array( 'limit' => 200 );

		if ( isset( $assoc_args['status'] ) ) {
			$query['status'] = sanitize_key( $assoc_args['status'] );
		}

		if ( isset( $assoc_args['seller'] ) ) {
			$query['seller_id'] = (int) $assoc_args['seller'];
		}

		$rows = array();

		foreach ( plugin()->payouts()->query( $query ) as $payout ) {
			$rows[] = array(
				'id'         => $payout->id,
				'order'      => $payout->order_id,
				'seller'     => $payout->seller_id,
				'gross'      => number_format( $payout->gross(), 2 ),
				'commission' => number_format( $payout->commission(), 2 ),
				'net'        => number_format( $payout->net(), 2 ),
				'status'     => $payout->status,
				'dispute'    => $payout->dispute_state,
				'due'        => (string) $payout->release_after,
			);
		}

		if ( array() === $rows ) {
			\WP_CLI::success( 'No payouts match.' );

			return;
		}

		\WP_CLI\Utils\format_items(
			'table',
			$rows,
			array( 'id', 'order', 'seller', 'gross', 'commission', 'net', 'status', 'dispute', 'due' )
		);
	}

	/**
	 * Approve or reject a listing awaiting review.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : Either approve or reject.
	 *
	 * <listing_id>
	 * : Listing to act on.
	 *
	 * [--reason=<reason>]
	 * : Note stored against the decision. Required when rejecting.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public static function moderate( array $args, array $assoc_args ): void {
		$action     = isset( $args[0] ) ? sanitize_key( $args[0] ) : '';
		$listing_id = isset( $args[1] ) ? (int) $args[1] : 0;
		$reason     = isset( $assoc_args['reason'] ) ? sanitize_text_field( $assoc_args['reason'] ) : '';

		$listing = plugin()->listings()->find( $listing_id );

		if ( null === $listing ) {
			\WP_CLI::error( sprintf( 'No listing with ID %d.', $listing_id ) );
		}

		$service = plugin()->listing_service();

		if ( 'approve' === $action ) {
			$result = $service->approve( $listing, get_current_user_id(), $reason );
		} elseif ( 'reject' === $action ) {
			if ( '' === $reason ) {
				\WP_CLI::error( 'Rejecting requires --reason so the seller can be told why.' );
			}

			$result = $service->reject( $listing, get_current_user_id(), $reason );
		} else {
			\WP_CLI::error( 'Action must be approve or reject.' );

			return;
		}

		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::success( sprintf( 'Listing %d is now %s.', $listing_id, $result->moderation_state ) );
	}
}
