<?php
/**
 * The transfer capability the escrow job depends on.
 *
 * Extracted as an interface so the release job can be exercised end to end
 * against a fake, without network access and without a live Stripe account.
 * Paying sellers is the one thing in this plugin that cannot be verified by
 * "it looked right in code review".
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Stripe;

defined( 'ABSPATH' ) || exit;

interface PayoutGateway {

	/**
	 * Whether the gateway has credentials and can be called at all.
	 */
	public function is_configured(): bool;

	/**
	 * Move funds from the platform balance to a connected account.
	 *
	 * @param string                $account_id      Destination connected account.
	 * @param int                   $amount_minor    Amount in minor units.
	 * @param string                $currency        ISO currency code.
	 * @param string                $idempotency_key Stable key so a retried job cannot pay twice.
	 * @param array<string, string> $metadata        Extra context stored on the transfer.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_transfer(
		string $account_id,
		int $amount_minor,
		string $currency,
		string $idempotency_key,
		array $metadata = array()
	);
}
