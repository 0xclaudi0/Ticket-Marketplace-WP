<?php
/**
 * The event catalogue.
 *
 * Events are curated by the platform, never created by sellers. Two reasons:
 * a face-value cap is unenforceable if the seller also declares the face
 * value, and open creation produces dozens of misspelled duplicates of the
 * same concert that fragment every listing page.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Event;

defined( 'ABSPATH' ) || exit;

final class EventPostType {

	public const POST_TYPE = 'tm_event';

	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'init', array( $this, 'register_meta' ) );
	}

	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'               => __( 'Events', 'ticket-marketplace' ),
					'singular_name'      => __( 'Event', 'ticket-marketplace' ),
					'add_new_item'       => __( 'Add Event', 'ticket-marketplace' ),
					'edit_item'          => __( 'Edit Event', 'ticket-marketplace' ),
					'search_items'       => __( 'Search Events', 'ticket-marketplace' ),
					'not_found'          => __( 'No events found.', 'ticket-marketplace' ),
					'menu_name'          => __( 'Ticket Marketplace', 'ticket-marketplace' ),
				),
				'public'          => true,
				'hierarchical'    => false,
				'show_in_rest'    => true,
				'menu_icon'       => 'dashicons-tickets-alt',
				'supports'        => array( 'title', 'editor', 'thumbnail', 'excerpt' ),
				'has_archive'     => true,
				'rewrite'         => array( 'slug' => 'events' ),
				'capability_type' => array( 'tm_event', 'tm_events' ),
				'map_meta_cap'    => true,
			)
		);
	}

	/**
	 * Meta is registered so the REST API and any future block editor UI see
	 * the same sanitisation the admin form applies.
	 */
	public function register_meta(): void {
		$definitions = array(
			EventRecord::META_STARTS_AT => array( 'string', array( Sanitizer::class, 'datetime' ) ),
			EventRecord::META_ENDS_AT   => array( 'string', array( Sanitizer::class, 'datetime' ) ),
			EventRecord::META_COUNTRY   => array( 'string', array( Sanitizer::class, 'country' ) ),
			EventRecord::META_CITY      => array( 'string', 'sanitize_text_field' ),
			EventRecord::META_VENUE     => array( 'string', 'sanitize_text_field' ),
			EventRecord::META_CURRENCY  => array( 'string', array( Sanitizer::class, 'currency' ) ),
		);

		foreach ( $definitions as $key => [ $type, $sanitizer ] ) {
			register_post_meta(
				self::POST_TYPE,
				$key,
				array(
					'type'              => $type,
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => $sanitizer,
					'auth_callback'     => static fn(): bool => current_user_can( 'tm_manage_events' ),
				)
			);
		}

		/*
		 * Tiers are an array of arrays, which register_post_meta cannot express
		 * usefully in REST without a full schema. Kept out of REST for now and
		 * written only through EventRecord::save_tiers().
		 */
		register_post_meta(
			self::POST_TYPE,
			EventRecord::META_TIERS,
			array(
				'type'          => 'array',
				'single'        => true,
				'show_in_rest'  => false,
				'auth_callback' => static fn(): bool => current_user_can( 'tm_manage_events' ),
			)
		);
	}
}
