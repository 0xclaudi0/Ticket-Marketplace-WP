<?php
/**
 * Typed accessor over an event post.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Event;

defined( 'ABSPATH' ) || exit;

final class EventRecord {

	public const META_STARTS_AT = '_tm_event_starts_at';
	public const META_ENDS_AT   = '_tm_event_ends_at';
	public const META_COUNTRY   = '_tm_event_country';
	public const META_CITY      = '_tm_event_city';
	public const META_VENUE     = '_tm_event_venue';
	public const META_CURRENCY  = '_tm_event_currency';
	public const META_TIERS     = '_tm_event_tiers';

	public const META_COMMISSION_BP    = '_tm_event_commission_bp';
	public const META_COMMISSION_FIXED = '_tm_event_commission_fixed_minor';

	private function __construct(
		public readonly int $id,
		private readonly \WP_Post $post
	) {}

	/**
	 * Load an event by post ID, or null if it is not one of ours.
	 */
	public static function find( int $id ): ?self {
		$post = get_post( $id );

		if ( ! $post instanceof \WP_Post || EventPostType::POST_TYPE !== $post->post_type ) {
			return null;
		}

		return new self( $post->ID, $post );
	}

	public function title(): string {
		return get_the_title( $this->post );
	}

	public function country(): string {
		return (string) get_post_meta( $this->id, self::META_COUNTRY, true );
	}

	public function city(): string {
		return (string) get_post_meta( $this->id, self::META_CITY, true );
	}

	public function venue(): string {
		return (string) get_post_meta( $this->id, self::META_VENUE, true );
	}

	/**
	 * Currency for every listing on this event, falling back to the store
	 * currency so a half-configured event still behaves predictably.
	 */
	public function currency(): string {
		$currency = (string) get_post_meta( $this->id, self::META_CURRENCY, true );

		return '' !== $currency ? $currency : get_woocommerce_currency();
	}

	/**
	 * Event start as a UTC timestamp, or null when unset.
	 */
	public function starts_at(): ?int {
		return $this->timestamp_meta( self::META_STARTS_AT );
	}

	/**
	 * Event end as a UTC timestamp.
	 *
	 * Falls back to six hours after the start when no explicit end is set:
	 * the escrow release job keys off the end of the event, and a missing
	 * value must not cause an early payout.
	 */
	public function ends_at(): ?int {
		$end = $this->timestamp_meta( self::META_ENDS_AT );

		if ( null !== $end ) {
			return $end;
		}

		$start = $this->starts_at();

		return null === $start ? null : $start + ( 6 * HOUR_IN_SECONDS );
	}

	public function has_ended(): bool {
		$end = $this->ends_at();

		return null !== $end && $end < time();
	}

	/**
	 * Commission override for this event in basis points, or null to inherit.
	 *
	 * An empty meta value means "not set" and must stay distinct from a stored
	 * zero, which is a deliberate zero-commission event.
	 */
	public function commission_basis_points(): ?int {
		return $this->nullable_int_meta( self::META_COMMISSION_BP );
	}

	public function commission_fixed_minor(): ?int {
		return $this->nullable_int_meta( self::META_COMMISSION_FIXED );
	}

	/**
	 * Face-value tiers, normalised.
	 *
	 * @return array<int, array{id: string, label: string, face_value_minor: int}>
	 */
	public function tiers(): array {
		$raw = get_post_meta( $this->id, self::META_TIERS, true );

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$tiers = array();

		foreach ( $raw as $tier ) {
			if ( ! is_array( $tier ) ) {
				continue;
			}

			$id = isset( $tier['id'] ) ? sanitize_key( (string) $tier['id'] ) : '';

			if ( '' === $id ) {
				continue;
			}

			$tiers[] = array(
				'id'               => $id,
				'label'            => isset( $tier['label'] ) ? sanitize_text_field( (string) $tier['label'] ) : $id,
				'face_value_minor' => isset( $tier['face_value_minor'] ) ? max( 0, (int) $tier['face_value_minor'] ) : 0,
			);
		}

		return $tiers;
	}

	/**
	 * Look up a single tier by its identifier.
	 *
	 * @return array{id: string, label: string, face_value_minor: int}|null
	 */
	public function tier( string $tier_id ): ?array {
		foreach ( $this->tiers() as $tier ) {
			if ( $tier['id'] === $tier_id ) {
				return $tier;
			}
		}

		return null;
	}

	/**
	 * Replace the tier list.
	 *
	 * @param array<int, array<string, mixed>> $tiers Tier definitions.
	 */
	public function save_tiers( array $tiers ): void {
		$clean = array();
		$seen  = array();

		foreach ( $tiers as $tier ) {
			if ( ! is_array( $tier ) ) {
				continue;
			}

			$label = isset( $tier['label'] ) ? sanitize_text_field( (string) $tier['label'] ) : '';

			if ( '' === $label ) {
				continue;
			}

			$id = isset( $tier['id'] ) && '' !== (string) $tier['id']
				? sanitize_key( (string) $tier['id'] )
				: sanitize_key( $label );

			if ( '' === $id || isset( $seen[ $id ] ) ) {
				// Keep identifiers stable and unique; listings reference them.
				$id = $id . '-' . ( count( $clean ) + 1 );
			}

			$seen[ $id ] = true;

			$clean[] = array(
				'id'               => $id,
				'label'            => $label,
				'face_value_minor' => isset( $tier['face_value_minor'] ) ? max( 0, (int) $tier['face_value_minor'] ) : 0,
			);
		}

		update_post_meta( $this->id, self::META_TIERS, $clean );
	}

	/**
	 * Read an integer meta value, treating an absent or empty string as null.
	 *
	 * get_post_meta() returns '' for a missing key, which casts to 0. That
	 * would turn "no override" into "zero commission", so the distinction is
	 * made explicitly here.
	 */
	private function nullable_int_meta( string $key ): ?int {
		$value = get_post_meta( $this->id, $key, true );

		if ( ! is_scalar( $value ) || '' === (string) $value ) {
			return null;
		}

		return (int) $value;
	}

	private function timestamp_meta( string $key ): ?int {
		$value = (string) get_post_meta( $this->id, $key, true );

		if ( '' === $value ) {
			return null;
		}

		$timestamp = strtotime( $value . ' UTC' );

		return false === $timestamp ? null : $timestamp;
	}
}
