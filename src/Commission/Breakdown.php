<?php
/**
 * The split of a single sale between the platform and the seller.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Commission;

defined( 'ABSPATH' ) || exit;

final class Breakdown {

	public function __construct(
		public readonly int $gross_minor,
		public readonly int $commission_minor,
		public readonly int $net_minor,
		public readonly string $currency,
		public readonly CommissionRate $rate
	) {}

	/**
	 * Whether the split accounts for every minor unit of the sale.
	 *
	 * The invariant the payout depends on. Asserted in tests rather than
	 * trusted, because a rounding rule that loses a cent per sale is both easy
	 * to write and hard to notice.
	 */
	public function balances(): bool {
		return $this->commission_minor + $this->net_minor === $this->gross_minor;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'gross_minor'      => $this->gross_minor,
			'commission_minor' => $this->commission_minor,
			'net_minor'        => $this->net_minor,
			'currency'         => $this->currency,
			'rate_bp'          => $this->rate->basis_points,
			'rate_fixed_minor' => $this->rate->fixed_minor,
			'rate_source'      => $this->rate->source,
		);
	}
}
