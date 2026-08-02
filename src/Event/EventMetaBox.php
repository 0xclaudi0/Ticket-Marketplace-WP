<?php
/**
 * Admin editor for event details and face-value tiers.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Event;

use TicketMarketplace\Commission\CommissionRate;
use TicketMarketplace\Compliance\RuleEngine;

defined( 'ABSPATH' ) || exit;

final class EventMetaBox {

	private const NONCE_ACTION = 'tm_save_event';
	private const NONCE_FIELD  = 'tm_event_nonce';

	/**
	 * Blank tier rows offered on top of the saved ones. Keeps the repeater
	 * usable without shipping JavaScript for it.
	 */
	private const SPARE_TIER_ROWS = 3;

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'save_post_' . EventPostType::POST_TYPE, array( $this, 'save' ), 10, 2 );
	}

	public function add_meta_box(): void {
		add_meta_box(
			'tm-event-details',
			__( 'Event Details', 'ticket-marketplace' ),
			array( $this, 'render' ),
			EventPostType::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * @param \WP_Post $post Event being edited.
	 */
	public function render( \WP_Post $post ): void {
		$event = EventRecord::find( $post->ID );
		$tiers = null !== $event ? $event->tiers() : array();

		$starts_at = (string) get_post_meta( $post->ID, EventRecord::META_STARTS_AT, true );
		$ends_at   = (string) get_post_meta( $post->ID, EventRecord::META_ENDS_AT, true );
		$country   = (string) get_post_meta( $post->ID, EventRecord::META_COUNTRY, true );
		$city      = (string) get_post_meta( $post->ID, EventRecord::META_CITY, true );
		$venue     = (string) get_post_meta( $post->ID, EventRecord::META_VENUE, true );
		$currency  = (string) get_post_meta( $post->ID, EventRecord::META_CURRENCY, true );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		echo '<table class="form-table" role="presentation"><tbody>';

		$this->text_row(
			'tm_event_starts_at',
			__( 'Starts at (UTC)', 'ticket-marketplace' ),
			$starts_at,
			__( 'Format: YYYY-MM-DD HH:MM. Stored and compared in UTC.', 'ticket-marketplace' )
		);

		$this->text_row(
			'tm_event_ends_at',
			__( 'Ends at (UTC)', 'ticket-marketplace' ),
			$ends_at,
			__( 'Escrow releases 24 hours after this time. Defaults to six hours after the start if left blank.', 'ticket-marketplace' )
		);

		$this->country_row( $country );

		$this->text_row( 'tm_event_city', __( 'City', 'ticket-marketplace' ), $city );
		$this->text_row( 'tm_event_venue', __( 'Venue', 'ticket-marketplace' ), $venue );

		$this->text_row(
			'tm_event_currency',
			__( 'Currency', 'ticket-marketplace' ),
			$currency,
			sprintf(
				/* translators: %s: store currency code. */
				esc_html__( 'ISO code, e.g. EUR. Defaults to the store currency (%s).', 'ticket-marketplace' ),
				esc_html( get_woocommerce_currency() )
			)
		);

		echo '</tbody></table>';

		$this->render_commission_override( $post->ID );
		$this->render_tiers( $tiers );
	}

	/**
	 * Optional commission override for this event.
	 *
	 * Blank inherits. A stored zero is a deliberate zero-commission event, so
	 * the field distinguishes the two rather than treating empty as 0.
	 */
	private function render_commission_override( int $post_id ): void {
		$event = EventRecord::find( $post_id );

		if ( null === $event ) {
			return;
		}

		$basis_points = $event->commission_basis_points();
		$fixed_minor  = $event->commission_fixed_minor();

		echo '<h3>' . esc_html__( 'Commission Override', 'ticket-marketplace' ) . '</h3>';
		echo '<p class="description">' . esc_html__(
			'Leave blank to use the marketplace default. A per-seller override takes precedence over this.',
			'ticket-marketplace'
		) . '</p>';

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="tm_event_commission_percent">%s</label></th><td>'
			. '<input type="text" id="tm_event_commission_percent" name="tm_event_commission_percent" value="%s" inputmode="decimal" class="small-text" /> %%'
			. '<p class="description">%s</p></td></tr>',
			esc_html__( 'Commission', 'ticket-marketplace' ),
			esc_attr(
				null !== $basis_points
					? rtrim( rtrim( number_format( $basis_points / 100, 2, '.', '' ), '0' ), '.' )
					: ''
			),
			esc_html__( 'Enter 0 for a zero-commission event.', 'ticket-marketplace' )
		);

		printf(
			'<tr><th scope="row"><label for="tm_event_commission_fixed">%s</label></th><td>'
			. '<input type="text" id="tm_event_commission_fixed" name="tm_event_commission_fixed" value="%s" inputmode="decimal" class="small-text" /></td></tr>',
			esc_html__( 'Fixed fee', 'ticket-marketplace' ),
			esc_attr(
				null !== $fixed_minor && $fixed_minor > 0
					? number_format( $fixed_minor / 100, 2, '.', '' )
					: ''
			)
		);

		echo '</tbody></table>';
	}

	/**
	 * @param array<int, array{id: string, label: string, face_value_minor: int}> $tiers Saved tiers.
	 */
	private function render_tiers( array $tiers ): void {
		echo '<h3>' . esc_html__( 'Face-Value Tiers', 'ticket-marketplace' ) . '</h3>';
		echo '<p class="description">' . esc_html__(
			'Sellers choose one of these tiers when listing. Price caps are enforced against the face value recorded here, so it must match the printed ticket.',
			'ticket-marketplace'
		) . '</p>';

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Label', 'ticket-marketplace' ) . '</th>';
		echo '<th>' . esc_html__( 'Face value', 'ticket-marketplace' ) . '</th>';
		echo '</tr></thead><tbody>';

		$rows = array_merge( $tiers, array_fill( 0, self::SPARE_TIER_ROWS, null ) );

		foreach ( $rows as $index => $tier ) {
			$label = is_array( $tier ) ? $tier['label'] : '';
			$id    = is_array( $tier ) ? $tier['id'] : '';
			$value = is_array( $tier ) && $tier['face_value_minor'] > 0
				? number_format( $tier['face_value_minor'] / 100, 2, '.', '' )
				: '';

			printf(
				'<tr><td><input type="text" class="regular-text" name="tm_event_tiers[%1$d][label]" value="%2$s" />'
				. '<input type="hidden" name="tm_event_tiers[%1$d][id]" value="%3$s" /></td>'
				. '<td><input type="text" name="tm_event_tiers[%1$d][face_value]" value="%4$s" inputmode="decimal" /></td></tr>',
				(int) $index,
				esc_attr( $label ),
				esc_attr( $id ),
				esc_attr( $value )
			);
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Clear a label to delete that tier. Save to add more rows.', 'ticket-marketplace' ) . '</p>';
	}

	private function text_row( string $name, string $label, string $value, string $description = '' ): void {
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>'
			. '<input type="text" class="regular-text" id="%1$s" name="%1$s" value="%3$s" />',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $value )
		);

		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}

		echo '</td></tr>';
	}

	/**
	 * Country is a select rather than free text: it is the key the compliance
	 * engine resolves rules against, so a typo would silently drop an event
	 * into the permissive default.
	 */
	private function country_row( string $selected ): void {
		$countries = array();

		if ( class_exists( \WC_Countries::class ) ) {
			$countries = ( new \WC_Countries() )->get_countries();
		}

		echo '<tr><th scope="row"><label for="tm_event_country">'
			. esc_html__( 'Country', 'ticket-marketplace' ) . '</label></th><td>';

		if ( empty( $countries ) ) {
			printf(
				'<input type="text" id="tm_event_country" name="tm_event_country" value="%s" maxlength="2" />',
				esc_attr( $selected )
			);
		} else {
			echo '<select id="tm_event_country" name="tm_event_country">';
			printf( '<option value="">%s</option>', esc_html__( '— Select —', 'ticket-marketplace' ) );

			foreach ( $countries as $code => $name ) {
				printf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $code ),
					selected( $selected, $code, false ),
					esc_html( $name )
				);
			}

			echo '</select>';
		}

		$this->render_country_rule_hint( $selected );

		echo '</td></tr>';
	}

	/**
	 * Surface the resale rules for the chosen country inline, so an ops user
	 * setting up an event knows what sellers will be allowed to ask before
	 * listings start getting rejected.
	 */
	private function render_country_rule_hint( string $country ): void {
		if ( '' === $country ) {
			return;
		}

		$rules = ( new RuleEngine() )->rules_for( $country );

		if ( ! $rules->resale_allowed ) {
			printf(
				'<p class="description" style="color:#b32d2e;"><strong>%s</strong></p>',
				esc_html__( 'Resale is blocked in this country. Listings cannot be created for this event.', 'ticket-marketplace' )
			);

			return;
		}

		if ( null === $rules->max_price_multiplier ) {
			printf( '<p class="description">%s</p>', esc_html__( 'No price cap in this market.', 'ticket-marketplace' ) );

			return;
		}

		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: percentage of face value, e.g. 100%%. */
					__( 'Listings capped at %s of face value.', 'ticket-marketplace' ),
					round( $rules->max_price_multiplier * 100 ) . '%'
				)
			)
		);
	}

	/**
	 * @param int      $post_id Event post ID.
	 * @param \WP_Post $post    Event post.
	 */
	public function save( int $post_id, \WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( 'revision' === $post->post_type ) {
			return;
		}

		$nonce = isset( $_POST[ self::NONCE_FIELD ] )
			? sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) )
			: '';

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$scalars = array(
			EventRecord::META_STARTS_AT => array( 'tm_event_starts_at', array( Sanitizer::class, 'datetime' ) ),
			EventRecord::META_ENDS_AT   => array( 'tm_event_ends_at', array( Sanitizer::class, 'datetime' ) ),
			EventRecord::META_COUNTRY   => array( 'tm_event_country', array( Sanitizer::class, 'country' ) ),
			EventRecord::META_CITY      => array( 'tm_event_city', 'sanitize_text_field' ),
			EventRecord::META_VENUE     => array( 'tm_event_venue', 'sanitize_text_field' ),
			EventRecord::META_CURRENCY  => array( 'tm_event_currency', array( Sanitizer::class, 'currency' ) ),
		);

		foreach ( $scalars as $meta_key => [ $field, $sanitizer ] ) {
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}

			$value = call_user_func( $sanitizer, wp_unslash( $_POST[ $field ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			if ( '' === $value ) {
				delete_post_meta( $post_id, $meta_key );
			} else {
				update_post_meta( $post_id, $meta_key, $value );
			}
		}

		$this->save_commission_override( $post_id );
		$this->save_tiers( $post_id );
	}

	/**
	 * Persist the event commission override.
	 *
	 * An emptied field deletes the meta rather than storing 0, so "inherit" and
	 * "zero commission" stay distinguishable.
	 */
	private function save_commission_override( int $post_id ): void {
		$fields = array(
			EventRecord::META_COMMISSION_BP    => 'tm_event_commission_percent',
			EventRecord::META_COMMISSION_FIXED => 'tm_event_commission_fixed',
		);

		foreach ( $fields as $meta_key => $field ) {
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}

			$raw = trim( wp_unslash( (string) $_POST[ $field ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			if ( '' === $raw ) {
				delete_post_meta( $post_id, $meta_key );

				continue;
			}

			$minor = Sanitizer::money_to_minor( $raw );

			if ( null === $minor ) {
				continue;
			}

			if ( EventRecord::META_COMMISSION_BP === $meta_key ) {
				$minor = min( CommissionRate::MAX_BASIS_POINTS, $minor );
			}

			update_post_meta( $post_id, $meta_key, $minor );
		}
	}

	private function save_tiers( int $post_id ): void {
		if ( ! isset( $_POST['tm_event_tiers'] ) || ! is_array( $_POST['tm_event_tiers'] ) ) {
			return;
		}

		$event = EventRecord::find( $post_id );

		if ( null === $event ) {
			return;
		}

		$submitted = wp_unslash( $_POST['tm_event_tiers'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$tiers     = array();

		foreach ( $submitted as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = isset( $row['label'] ) ? (string) $row['label'] : '';

			// An emptied label is the delete gesture for that row.
			if ( '' === trim( $label ) ) {
				continue;
			}

			$tiers[] = array(
				'id'               => isset( $row['id'] ) ? (string) $row['id'] : '',
				'label'            => $label,
				'face_value_minor' => Sanitizer::money_to_minor( $row['face_value'] ?? '' ) ?? 0,
			);
		}

		$event->save_tiers( $tiers );
	}
}
