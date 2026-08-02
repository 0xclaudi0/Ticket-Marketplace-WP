<?php
/**
 * Integration checks against a real WordPress + WooCommerce install.
 *
 * Covers what tests/logic-check.php cannot: the repositories, the event meta
 * layer, product mirroring, and commission resolution across the seller and
 * event override precedence.
 *
 * Run with wp-cli:
 *
 *   wp eval-file wp-content/plugins/ticket-marketplace/tests/integration-check.php
 *
 * Creates its own fixtures and removes them again, so it is safe to re-run.
 * It writes to the live database of whichever site it is pointed at, so point
 * it at a development site only.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

use TicketMarketplace\Commission\CommissionRate;
use TicketMarketplace\Event\EventPostType;
use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Listing\ProductMirror;
use TicketMarketplace\Seller\Seller;

use function TicketMarketplace\plugin;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

/*
 * wp-cli's eval-file runs this file inside a function scope, so a plain
 * top-level assignment is not a global and `global $x` in a helper would
 * resolve to null. Shared state goes through $GLOBALS explicitly.
 */
$GLOBALS['tm_failures'] = 0;
$GLOBALS['tm_checks']   = 0;

/**
 * @param mixed $expected Expected value.
 * @param mixed $actual   Actual value.
 */
function tm_check( string $label, $expected, $actual ): void {
	++$GLOBALS['tm_checks'];

	if ( $expected === $actual ) {
		WP_CLI::log( '  ok    ' . $label );

		return;
	}

	++$GLOBALS['tm_failures'];
	WP_CLI::log( '  FAIL  ' . $label );
	WP_CLI::log( '          expected: ' . var_export( $expected, true ) );
	WP_CLI::log( '          actual:   ' . var_export( $actual, true ) );
}

$GLOBALS['tm_listings_repo'] = plugin()->listings();
$GLOBALS['tm_sellers_repo']  = plugin()->sellers();
$GLOBALS['tm_created_posts'] = array();
$GLOBALS['tm_created_users'] = array();

$listings_repo = $GLOBALS['tm_listings_repo'];
$sellers_repo  = $GLOBALS['tm_sellers_repo'];
$validator     = plugin()->validator();
$mirror        = plugin()->product_mirror();
$commission    = plugin()->commission();

/**
 * Create an event with a single face-value tier.
 */
function tm_make_event( string $country, int $face_value_minor, string $currency = 'GBP' ): EventRecord {
	$post_id = wp_insert_post(
		array(
			'post_type'   => EventPostType::POST_TYPE,
			'post_title'  => 'Integration Test Event ' . $country,
			'post_status' => 'publish',
		),
		true
	);

	if ( is_wp_error( $post_id ) ) {
		WP_CLI::error( 'Could not create event: ' . $post_id->get_error_message() );
	}

	$GLOBALS['tm_created_posts'][] = $post_id;

	update_post_meta( $post_id, EventRecord::META_COUNTRY, $country );
	update_post_meta( $post_id, EventRecord::META_CURRENCY, $currency );
	// Comfortably in the future so has_ended() is false.
	update_post_meta( $post_id, EventRecord::META_STARTS_AT, gmdate( 'Y-m-d H:i:s', time() + ( 60 * DAY_IN_SECONDS ) ) );

	$event = EventRecord::find( $post_id );

	if ( null === $event ) {
		WP_CLI::error( 'Event did not load back.' );
	}

	$event->save_tiers(
		array(
			array(
				'label'            => 'Standing',
				'face_value_minor' => $face_value_minor,
			),
		)
	);

	return $event;
}

/**
 * Create a verified seller who is eligible for payouts.
 */
function tm_make_seller(): Seller {
	$sellers_repo = $GLOBALS['tm_sellers_repo'];

	$user_id = wp_insert_user(
		array(
			'user_login' => 'tm_test_seller_' . wp_generate_password( 8, false, false ),
			'user_pass'  => wp_generate_password( 20 ),
			'user_email' => uniqid( 'tm_seller_', false ) . '@example.test',
			'role'       => 'customer',
		)
	);

	if ( is_wp_error( $user_id ) ) {
		WP_CLI::error( 'Could not create seller user: ' . $user_id->get_error_message() );
	}

	$GLOBALS['tm_created_users'][] = $user_id;

	$seller = $sellers_repo->find_or_create( $user_id );

	if ( null === $seller ) {
		WP_CLI::error( 'Seller row was not created.' );
	}

	$seller->stripe_account_id = 'acct_integration_test';
	$seller->payouts_enabled   = true;
	$seller->charges_enabled   = true;
	$seller->onboarding_state  = Seller::ONBOARDING_COMPLETE;
	$sellers_repo->save( $seller );

	return $seller;
}

/**
 * Build an unsaved listing against an event and seller.
 */
function tm_make_listing( EventRecord $event, Seller $seller, int $ask_minor, array $overrides = array() ): Listing {
	$tiers = $event->tiers();

	return new Listing(
		event_id: $event->id,
		seller_id: $seller->user_id,
		tier_id: $tiers[0]['id'],
		currency: $event->currency(),
		face_value_minor: $tiers[0]['face_value_minor'],
		ask_price_minor: $ask_minor,
		quantity: (int) ( $overrides['quantity'] ?? 1 ),
		status: (string) ( $overrides['status'] ?? Listing::STATUS_ACTIVE ),
		moderation_state: (string) ( $overrides['moderation_state'] ?? Listing::MODERATION_APPROVED ),
		barcode_hash: $overrides['barcode_hash'] ?? null,
		seat_info: (string) ( $overrides['seat_info'] ?? 'Block A, Row 4, Seat 12' )
	);
}

WP_CLI::log( '' );
WP_CLI::log( 'Seller repository' );

$seller = tm_make_seller();
tm_check( 'seller row round-trips', 'acct_integration_test', $sellers_repo->find( $seller->user_id )?->stripe_account_id );
tm_check( 'payouts_enabled survives save', true, $sellers_repo->find( $seller->user_id )?->payouts_enabled );
tm_check( 'seller eligible for payouts', true, $sellers_repo->find( $seller->user_id )?->can_receive_payouts() );
tm_check( 'no commission override by default', null, $sellers_repo->find( $seller->user_id )?->commission_basis_points );
tm_check( 'lookup by stripe account', $seller->user_id, $sellers_repo->find_by_stripe_account( 'acct_integration_test' )?->user_id );

WP_CLI::log( '' );
WP_CLI::log( 'Event meta and tiers' );

$gb_event = tm_make_event( 'GB', 4500 );
tm_check( 'country stored', 'GB', $gb_event->country() );
tm_check( 'currency stored', 'GBP', $gb_event->currency() );
tm_check( 'one tier saved', 1, count( $gb_event->tiers() ) );
tm_check( 'tier face value', 4500, $gb_event->tiers()[0]['face_value_minor'] );
tm_check( 'tier id derived from label', 'standing', $gb_event->tiers()[0]['id'] );
tm_check( 'event has not ended', false, $gb_event->has_ended() );
tm_check( 'ends_at defaults to six hours after start', $gb_event->starts_at() + ( 6 * HOUR_IN_SECONDS ), $gb_event->ends_at() );
tm_check( 'no commission override on event', null, $gb_event->commission_basis_points() );

WP_CLI::log( '' );
WP_CLI::log( 'Compliance enforcement (GB: face-value cap, seat disclosure)' );

$over_cap = $validator->validate( tm_make_listing( $gb_event, $seller, 6000 ) );
tm_check( 'listing above face value rejected', false, $over_cap->is_valid() );
tm_check( 'rejection names the cap', true, array_key_exists( 'tm_price_above_cap', $over_cap->errors() ) );

$no_seat = $validator->validate( tm_make_listing( $gb_event, $seller, 4500, array( 'seat_info' => '' ) ) );
tm_check( 'missing seat info rejected in GB', false, $no_seat->is_valid() );
tm_check( 'rejection names seat disclosure', true, array_key_exists( 'tm_seat_info_required', $no_seat->errors() ) );

$at_cap = $validator->validate( tm_make_listing( $gb_event, $seller, 4500 ) );
tm_check( 'listing at exactly face value accepted', true, $at_cap->is_valid() );

$one_under = $validator->validate( tm_make_listing( $gb_event, $seller, 4499 ) );
tm_check( 'listing below face value accepted', true, $one_under->is_valid() );

$one_over = $validator->validate( tm_make_listing( $gb_event, $seller, 4501 ) );
tm_check( 'one penny over the cap rejected', false, $one_over->is_valid() );

$be_event    = tm_make_event( 'BE', 4500, 'EUR' );
$be_rejected = $validator->validate( tm_make_listing( $be_event, $seller, 1000 ) );
tm_check( 'Belgium blocked regardless of price', false, $be_rejected->is_valid() );
tm_check( 'Belgium rejection is the market block', true, array_key_exists( 'tm_market_blocked', $be_rejected->errors() ) );

$us_event = tm_make_event( 'US', 4500, 'USD' );
$us_high  = $validator->validate( tm_make_listing( $us_event, $seller, 20000 ) );
tm_check( 'US allows above face value', true, $us_high->is_valid() );

WP_CLI::log( '' );
WP_CLI::log( 'Listing persistence' );

$listing    = tm_make_listing( $gb_event, $seller, 4500, array( 'barcode_hash' => str_repeat( 'a', 64 ) ) );
$listing_id = $listings_repo->save( $listing );
tm_check( 'listing saved', true, is_int( $listing_id ) && $listing_id > 0 );

$loaded = $listings_repo->find( (int) $listing_id );
tm_check( 'ask price round-trips exactly', 4500, $loaded?->ask_price_minor );
tm_check( 'barcode hash round-trips', str_repeat( 'a', 64 ), $loaded?->barcode_hash );
tm_check( 'seat info round-trips', 'Block A, Row 4, Seat 12', $loaded?->seat_info );
tm_check( 'listing is purchasable', true, $loaded?->is_purchasable() );

WP_CLI::log( '' );
WP_CLI::log( 'Duplicate barcode defence' );

global $wpdb;

$suppressed = $wpdb->suppress_errors( true );
$duplicate  = tm_make_listing( $gb_event, $seller, 4500, array( 'barcode_hash' => str_repeat( 'a', 64 ) ) );
$dupe_result = $listings_repo->save( $duplicate );
$wpdb->suppress_errors( $suppressed );

tm_check( 'duplicate barcode insert refused', true, is_wp_error( $dupe_result ) );
tm_check(
	'duplicate error is the friendly one',
	'tm_duplicate_barcode',
	is_wp_error( $dupe_result ) ? $dupe_result->get_error_code() : ''
);

$dupe_validation = $validator->validate( $duplicate );
tm_check( 'validator catches the duplicate before the DB does', false, $dupe_validation->is_valid() );

$other_barcode = tm_make_listing( $gb_event, $seller, 4500, array( 'barcode_hash' => str_repeat( 'b', 64 ) ) );
tm_check( 'a different barcode on the same event is fine', true, is_int( $listings_repo->save( $other_barcode ) ) );

// Two listings with no extractable barcode must both be allowed through to
// manual review; a unique index over NULLs would wrongly collide here.
$null_one = tm_make_listing( $gb_event, $seller, 4400 );
$null_two = tm_make_listing( $gb_event, $seller, 4300 );
tm_check( 'first null barcode accepted', true, is_int( $listings_repo->save( $null_one ) ) );
tm_check( 'second null barcode also accepted', true, is_int( $listings_repo->save( $null_two ) ) );

WP_CLI::log( '' );
WP_CLI::log( 'Oversell protection' );

$stock = tm_make_listing( $gb_event, $seller, 4500, array( 'quantity' => 2 ) );
$listings_repo->save( $stock );

tm_check( 'claim within stock succeeds', true, $listings_repo->claim_quantity( $stock->id, 2 ) );
tm_check( 'claim beyond stock refused', false, $listings_repo->claim_quantity( $stock->id, 1 ) );
tm_check( 'sold count reflects the claim', 2, $listings_repo->find( $stock->id )?->quantity_sold );
tm_check( 'sold-out listing not purchasable', false, $listings_repo->find( $stock->id )?->is_purchasable() );
tm_check( 'release returns stock', true, $listings_repo->release_quantity( $stock->id, 1 ) );
tm_check( 'availability recovered', 1, $listings_repo->find( $stock->id )?->quantity_available() );
/*
 * Releasing more than was claimed must clamp, not error. quantity_sold is
 * SMALLINT UNSIGNED, so a naive `quantity_sold - 99` aborts the UPDATE with an
 * out-of-range error and leaves the stock claimed forever.
 */
tm_check( 'over-release still reports success', true, $listings_repo->release_quantity( $stock->id, 99 ) );
tm_check( 'over-release clamps to zero', 0, $listings_repo->find( $stock->id )?->quantity_sold );
tm_check( 'stock fully available again', 2, $listings_repo->find( $stock->id )?->quantity_available() );
tm_check( 'purchasable query finds the restocked listing', true, in_array(
	$stock->id,
	array_map(
		static fn( $row ) => $row->id,
		$listings_repo->query( array( 'event_id' => $gb_event->id, 'purchasable_only' => true, 'limit' => 200 ) )
	),
	true
) );

// A listing whose stock is exhausted must drop out of the purchasable query
// rather than tripping the same unsigned arithmetic.
$listings_repo->claim_quantity( $stock->id, 2 );
tm_check( 'exhausted listing excluded from purchasable query', false, in_array(
	$stock->id,
	array_map(
		static fn( $row ) => $row->id,
		$listings_repo->query( array( 'event_id' => $gb_event->id, 'purchasable_only' => true, 'limit' => 200 ) )
	),
	true
) );

WP_CLI::log( '' );
WP_CLI::log( 'Per-seller listing ceiling (GB: 4 per event)' );

$counted = $listings_repo->count_for_seller_event( $seller->user_id, $gb_event->id );
tm_check( 'existing listings counted', true, $counted >= 4 );

$over_limit = $validator->validate( tm_make_listing( $gb_event, $seller, 4500, array( 'barcode_hash' => str_repeat( 'c', 64 ) ) ) );
tm_check( 'listing beyond the ceiling rejected', false, $over_limit->is_valid() );
tm_check( 'rejection names the limit', true, array_key_exists( 'tm_listing_limit', $over_limit->errors() ) );

WP_CLI::log( '' );
WP_CLI::log( 'WooCommerce product mirroring' );

$product_id = $mirror->sync( $loaded );
tm_check( 'product created', true, is_int( $product_id ) && $product_id > 0 );

$product = wc_get_product( (int) $product_id );
tm_check( 'product is a WC product', true, $product instanceof WC_Product );
tm_check( 'product hidden from catalog', 'hidden', $product?->get_catalog_visibility() );
tm_check( 'product is virtual', true, $product?->is_virtual() );
tm_check( 'product is not a Woo downloadable', false, $product?->is_downloadable() );
tm_check( 'price mirrors the ask', '45', (string) $product?->get_price() );
tm_check( 'stock mirrors availability', 1, $product?->get_stock_quantity() );
tm_check( 'listing id stored on product', (string) $loaded->id, (string) $product?->get_meta( ProductMirror::LISTING_META ) );
tm_check( 'title includes event and seat', true, str_contains( (string) $product?->get_name(), 'Block A' ) );
tm_check( 'product not visible in catalog', false, $product?->is_visible() );
tm_check( 'purchasable while listing is live', true, $product?->is_purchasable() );
tm_check( 'listing knows its product', (int) $product_id, $listings_repo->find( $loaded->id )?->product_id );
tm_check( 'reverse lookup by product', $loaded->id, $listings_repo->find_by_product( (int) $product_id )?->id );

// Delisting must close the purchase path even though the product still exists.
$delisted         = $listings_repo->find( $loaded->id );
$delisted->status = Listing::STATUS_DELISTED;
$listings_repo->save( $delisted );

$product_after = wc_get_product( (int) $product_id );
tm_check( 'delisted listing is not purchasable', false, $product_after?->is_purchasable() );

$mirror->unpublish( $delisted );
tm_check( 'unpublish drafts the product', 'draft', wc_get_product( (int) $product_id )?->get_status() );

WP_CLI::log( '' );
WP_CLI::log( 'Commission resolution' );

$commission->save_default_rate( 1000, 0 );
tm_check( 'default rate saved', 1000, $commission->default_rate()->basis_points );

$split = $commission->split_for_listing( $loaded, 4500 );
tm_check( 'default commission applied', 450, $split->commission_minor );
tm_check( 'seller net', 4050, $split->net_minor );
tm_check( 'source recorded as default', 'default', $split->rate->source );
tm_check( 'split balances', true, $split->balances() );

// Event override beats the site default.
update_post_meta( $gb_event->id, EventRecord::META_COMMISSION_BP, 500 );
$event_split = $commission->split_for_listing( $listings_repo->find( $loaded->id ), 4500 );
tm_check( 'event override applied', 225, $event_split->commission_minor );
tm_check( 'source recorded as event', 'event', $event_split->rate->source );

// Seller override beats the event override.
$seller_row                          = $sellers_repo->find( $seller->user_id );
$seller_row->commission_basis_points = 250;
$seller_row->commission_fixed_minor  = 0;
$sellers_repo->save( $seller_row );

$seller_split = $commission->split_for_listing( $listings_repo->find( $loaded->id ), 4500 );
tm_check( 'seller override wins over event override', 112, $seller_split->commission_minor );
tm_check( 'source recorded as seller', 'seller', $seller_split->rate->source );
tm_check( 'seller split balances', true, $seller_split->balances() );

// A stored zero is a real arrangement, not an absent override.
$seller_row->commission_basis_points = 0;
$sellers_repo->save( $seller_row );
$zero_split = $commission->split_for_listing( $listings_repo->find( $loaded->id ), 4500 );
tm_check( 'zero-commission seller takes nothing', 0, $zero_split->commission_minor );
tm_check( 'zero override still reports seller as source', 'seller', $zero_split->rate->source );
tm_check( 'zero override does not fall back to event rate', 4500, $zero_split->net_minor );

// Clearing it restores inheritance.
$seller_row->commission_basis_points = null;
$sellers_repo->save( $seller_row );
tm_check(
	'cleared override inherits the event rate again',
	'event',
	$commission->split_for_listing( $listings_repo->find( $loaded->id ), 4500 )->rate->source
);

$commission->save_default_rate( 1500, 50 );
delete_post_meta( $gb_event->id, EventRecord::META_COMMISSION_BP );
$fixed_split = $commission->split_for_listing( $listings_repo->find( $loaded->id ), 4500 );
tm_check( 'percentage plus fixed fee', 725, $fixed_split->commission_minor );
tm_check( 'fixed fee split balances', true, $fixed_split->balances() );

$commission->save_default_rate( 20000, 0 );
tm_check( 'stored rate above 100% is clamped on read', CommissionRate::MAX_BASIS_POINTS, $commission->default_rate()->basis_points );
tm_check( 'clamped rate takes the whole sale, not more', 4500, $commission->apply( 4500, $commission->default_rate() )->commission_minor );

$commission->save_default_rate( 1000, 0 );

WP_CLI::log( '' );
WP_CLI::log( 'Protected ticket storage' );

$storage = TicketMarketplace\Delivery\ProtectedStorage::directory();
tm_check( 'storage directory provisioned', true, is_dir( $storage ) );
tm_check( 'htaccess guard present', true, file_exists( $storage . '/.htaccess' ) );
tm_check( 'index.php guard present', true, file_exists( $storage . '/index.php' ) );
tm_check( 'directory name is not guessable', true, 1 === preg_match( '#/tm-tickets-[A-Za-z0-9]{20}$#', $storage ) );

/*
 * The storage location is the check that matters most here. An earlier version
 * kept tickets under uploads/ behind an .htaccess deny, and on this nginx host
 * every ticket PDF was downloadable by URL with no login — verified by curl,
 * not theory. .htaccess and web.config are Apache and IIS only, so nothing but
 * being outside the served tree actually protects these files.
 */
tm_check(
	'storage is outside the WordPress root',
	false,
	str_starts_with( $storage, untrailingslashit( ABSPATH ) )
);
tm_check( 'storage is not reported as web accessible', false, TicketMarketplace\Delivery\ProtectedStorage::is_web_accessible() );
tm_check(
	'storage is not under the uploads directory',
	false,
	str_starts_with( $storage, untrailingslashit( wp_get_upload_dir()['basedir'] ) )
);
tm_check( 'traversal refused', null, TicketMarketplace\Delivery\ProtectedStorage::resolve( '../../wp-config.php' ) );
tm_check( 'empty path refused', null, TicketMarketplace\Delivery\ProtectedStorage::resolve( '' ) );
tm_check( 'absent file refused', null, TicketMarketplace\Delivery\ProtectedStorage::resolve( 'nope.pdf' ) );

$probe = $storage . '/probe.txt';
file_put_contents( $probe, 'test' );
tm_check( 'real file inside the root resolves', realpath( $probe ), TicketMarketplace\Delivery\ProtectedStorage::resolve( 'probe.txt' ) );
unlink( $probe );

WP_CLI::log( '' );
WP_CLI::log( 'Admin screens render' );

/*
 * These screens are otherwise never executed by the rest of the suite, so a
 * fatal in a render path would go unnoticed until an admin opened the page.
 * Rendering into a buffer under an administrator exercises the real code.
 */
require_once ABSPATH . 'wp-admin/includes/template.php';

wp_set_current_user( 1 );

$settings_page = new TicketMarketplace\Admin\SettingsPage( $commission );

ob_start();
$settings_page->render();
$settings_html = (string) ob_get_clean();

tm_check( 'settings page produced output', true, strlen( $settings_html ) > 500 );
tm_check( 'settings page has the percentage field', true, str_contains( $settings_html, 'name="tm_commission_percent"' ) );
tm_check( 'settings page has the fixed fee field', true, str_contains( $settings_html, 'name="tm_commission_fixed"' ) );
tm_check( 'settings page carries a nonce', true, str_contains( $settings_html, 'tm_settings_nonce' ) );
tm_check( 'settings page shows the worked example', true, str_contains( $settings_html, 'What sellers receive' ) );

$seller_field = new TicketMarketplace\Admin\SellerCommissionField( $sellers_repo, $commission );
$seller_user  = get_userdata( $seller->user_id );

ob_start();
$seller_field->render( $seller_user );
$profile_html = (string) ob_get_clean();

tm_check( 'seller profile field renders', true, str_contains( $profile_html, 'name="tm_seller_commission_percent"' ) );
tm_check( 'seller profile field states the default', true, str_contains( $profile_html, 'marketplace default' ) );

// A seller must never see or set their own rate.
wp_set_current_user( $seller->user_id );

ob_start();
$seller_field->render( $seller_user );
$own_profile_html = (string) ob_get_clean();

tm_check( 'seller cannot see their own commission field', '', $own_profile_html );

wp_set_current_user( 1 );

$meta_box = new TicketMarketplace\Event\EventMetaBox();

ob_start();
$meta_box->render( get_post( $gb_event->id ) );
$gb_meta_html = (string) ob_get_clean();

tm_check( 'event metabox renders', true, strlen( $gb_meta_html ) > 500 );
tm_check( 'metabox has the country select', true, str_contains( $gb_meta_html, 'name="tm_event_country"' ) );
tm_check( 'metabox preselects the saved country', true, str_contains( $gb_meta_html, "value=\"GB\" selected='selected'" ) );
tm_check( 'metabox shows the GB price cap hint', true, str_contains( $gb_meta_html, 'capped at 100% of face value' ) );
tm_check( 'metabox has the tier repeater', true, str_contains( $gb_meta_html, 'name="tm_event_tiers[0][label]"' ) );
tm_check( 'metabox shows the saved tier', true, str_contains( $gb_meta_html, 'value="Standing"' ) );
tm_check( 'metabox has commission override fields', true, str_contains( $gb_meta_html, 'name="tm_event_commission_percent"' ) );

ob_start();
$meta_box->render( get_post( $be_event->id ) );
$be_meta_html = (string) ob_get_clean();

tm_check( 'blocked market warns in the metabox', true, str_contains( $be_meta_html, 'Resale is blocked in this country' ) );

ob_start();
$meta_box->render( get_post( $us_event->id ) );
$us_meta_html = (string) ob_get_clean();

tm_check( 'uncapped market says so', true, str_contains( $us_meta_html, 'No price cap in this market' ) );

WP_CLI::log( '' );
WP_CLI::log( 'Moderation queue renders' );

// A listing awaiting review, with no readable barcode, so the reviewer warning
// is exercised too.
$pending = new TicketMarketplace\Listing\Listing(
	event_id: $gb_event->id,
	seller_id: $seller->user_id,
	tier_id: $gb_event->tiers()[0]['id'],
	currency: 'GBP',
	face_value_minor: 4500,
	ask_price_minor: 4500,
	quantity: 1,
	status: TicketMarketplace\Listing\Listing::STATUS_ACTIVE,
	moderation_state: TicketMarketplace\Listing\Listing::MODERATION_PENDING,
	seat_info: 'Block Q, Row 1, Seat 1',
	file_path: 'queue-render-test.txt'
);
$listings_repo->save( $pending );

$queue = new TicketMarketplace\Admin\ModerationQueue(
	$listings_repo,
	plugin()->listing_service(),
	plugin()->delivery()
);

ob_start();
$queue->render();
$queue_html = (string) ob_get_clean();

tm_check( 'queue renders', true, strlen( $queue_html ) > 500 );
tm_check( 'queue lists the pending listing', true, str_contains( $queue_html, '#' . $pending->id ) );
tm_check( 'queue shows face and asking price', true, str_contains( $queue_html, 'Asking' ) );
tm_check( 'queue offers approve', true, str_contains( $queue_html, 'value="approve"' ) );
tm_check( 'queue offers reject', true, str_contains( $queue_html, 'value="reject"' ) );
tm_check( 'queue links the ticket file', true, str_contains( $queue_html, 'tm_ticket=' . $pending->id ) );
tm_check( 'queue warns when no barcode was read', true, str_contains( $queue_html, 'Barcode could not be read' ) );
tm_check( 'queue carries a per-listing nonce', true, str_contains( $queue_html, 'tm_moderation_nonce' ) );

WP_CLI::log( '' );
WP_CLI::log( 'Payouts screen renders' );

$payouts_screen = new TicketMarketplace\Admin\PayoutsScreen( plugin()->payouts(), plugin()->escrow() );

ob_start();
$payouts_screen->render();
$payouts_html = (string) ob_get_clean();

tm_check( 'payouts screen renders', true, strlen( $payouts_html ) > 300 );
tm_check( 'payouts screen explains the hold', true, str_contains( $payouts_html, 'platform Stripe balance' ) );
tm_check( 'payouts screen has a disputed filter', true, str_contains( $payouts_html, 'status=disputed' ) );

WP_CLI::log( '' );
WP_CLI::log( 'Seller dashboard renders' );

$dashboard = new TicketMarketplace\Seller\SellerDashboard(
	$listings_repo,
	plugin()->listing_service(),
	$sellers_repo,
	plugin()->payouts(),
	plugin()->connect_onboarding(),
	plugin()->delivery()
);

$menu = $dashboard->add_menu_items( array( 'orders' => 'Orders', 'customer-logout' => 'Logout' ) );

tm_check( 'sell endpoint added to the account menu', true, isset( $menu['sell-tickets'] ) );
tm_check( 'listings endpoint added', true, isset( $menu['my-listings'] ) );
tm_check( 'earnings endpoint added', true, isset( $menu['earnings'] ) );
tm_check( 'logout stays last', 'customer-logout', array_key_last( $menu ) );

wp_set_current_user( $seller->user_id );

ob_start();
$dashboard->render_sell();
$sell_html = (string) ob_get_clean();

tm_check( 'listing form renders for a verified seller', true, str_contains( $sell_html, 'name="ticket_file"' ) );
tm_check( 'form has an event select', true, str_contains( $sell_html, 'name="event_id"' ) );
tm_check( 'form has a tier select', true, str_contains( $sell_html, 'name="tier_id"' ) );
tm_check( 'form has a price field', true, str_contains( $sell_html, 'name="ask_price"' ) );
tm_check( 'form is multipart, or the upload would be dropped', true, str_contains( $sell_html, 'enctype="multipart/form-data"' ) );
tm_check( 'form carries a nonce', true, str_contains( $sell_html, 'tm_listing_nonce' ) );
tm_check( 'form explains when sellers are paid', true, str_contains( $sell_html, 'day after the event' ) );

// Blocked and ended events must not be offerable, or the seller would only
// discover the problem after filling the form in.
tm_check( 'blocked market absent from the event list', false, str_contains( $sell_html, 'value="' . $be_event->id . '"' ) );
tm_check( 'permitted market present', true, str_contains( $sell_html, 'value="' . $gb_event->id . '"' ) );

// An unverified seller is shown verification instead of the form.
$unverified_seller                  = $sellers_repo->find( $seller->user_id );
$unverified_seller->payouts_enabled = false;
$sellers_repo->save( $unverified_seller );

ob_start();
$dashboard->render_sell();
$blocked_html = (string) ob_get_clean();

tm_check( 'unverified seller sees verification first', true, str_contains( $blocked_html, 'Set up payouts first' ) );
tm_check( 'unverified seller gets no upload field', false, str_contains( $blocked_html, 'name="ticket_file"' ) );

$unverified_seller->payouts_enabled = true;
$sellers_repo->save( $unverified_seller );

ob_start();
$dashboard->render_listings();
$my_listings_html = (string) ob_get_clean();

tm_check( 'my listings renders', true, strlen( $my_listings_html ) > 200 );
tm_check( 'my listings shows review state', true, str_contains( $my_listings_html, 'Awaiting review' ) );
tm_check( 'my listings offers withdraw on unsold rows', true, str_contains( $my_listings_html, 'tm_delist_listing' ) );

ob_start();
$dashboard->render_earnings();
$earnings_html = (string) ob_get_clean();

tm_check( 'earnings renders', true, strlen( $earnings_html ) > 100 );
tm_check( 'earnings explains the hold', true, str_contains( $earnings_html, 'held until the day after' ) || str_contains( $earnings_html, 'Nothing has sold yet' ) );

wp_set_current_user( 1 );

WP_CLI::log( '' );
WP_CLI::log( 'Frontend rendering' );

$frontend = new TicketMarketplace\Frontend\EventListings( $listings_repo );

$events_html = $frontend->render_events_shortcode( array( 'limit' => '50' ) );

tm_check( 'events shortcode renders', true, strlen( $events_html ) > 100 );
tm_check( 'events shortcode has a search form', true, str_contains( $events_html, 'name="tm_search"' ) );
tm_check( 'permitted event listed', true, str_contains( $events_html, (string) get_permalink( $gb_event->id ) ) );
tm_check( 'blocked market event hidden', false, str_contains( $events_html, (string) get_permalink( $be_event->id ) ) );

$blocked_listings_html = $frontend->render_listings_shortcode( array( 'event_id' => (string) $be_event->id ) );
tm_check( 'blocked event says resale is unavailable', true, str_contains( $blocked_listings_html, 'not available for events in this country' ) );

$us_listings_html = $frontend->render_listings_shortcode( array( 'event_id' => (string) $us_event->id ) );
tm_check( 'permitted event renders a listings section', true, str_contains( $us_listings_html, 'Tickets' ) );

$unknown_html = $frontend->render_listings_shortcode( array( 'event_id' => '0' ) );
tm_check( 'unknown event renders nothing', '', $unknown_html );

// ------------------------------------------------------------------ cleanup --

WP_CLI::log( '' );
WP_CLI::log( 'Cleaning up fixtures' );

$table = $wpdb->prefix . 'tm_listings';

foreach ( $GLOBALS['tm_created_posts'] as $post_id ) {
	$rows = $listings_repo->query( array( 'event_id' => $post_id, 'limit' => 200 ) );

	foreach ( $rows as $row ) {
		if ( null !== $row->product_id ) {
			wp_delete_post( $row->product_id, true );
		}
	}

	$wpdb->delete( $table, array( 'event_id' => $post_id ), array( '%d' ) );
	wp_delete_post( $post_id, true );
}

foreach ( $GLOBALS['tm_created_users'] as $user_id ) {
	$wpdb->delete( $wpdb->prefix . 'tm_sellers', array( 'user_id' => $user_id ), array( '%d' ) );
	wp_delete_user( $user_id );
}

$leftover = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB
tm_check( 'no listings left behind', 0, $leftover );

WP_CLI::log( '' );

if ( $GLOBALS['tm_failures'] > 0 ) {
	WP_CLI::error( sprintf( '%d checks, %d failures', $GLOBALS['tm_checks'], $GLOBALS['tm_failures'] ) );
}

WP_CLI::success( sprintf( '%d checks, %d failures', $GLOBALS['tm_checks'], $GLOBALS['tm_failures'] ) );
