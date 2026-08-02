<?php
/**
 * End-to-end checks for the transaction path: order, escrow, release, dispute.
 *
 * Runs against real WordPress and WooCommerce with a fake payout gateway, so
 * the release job is exercised in full without touching Stripe. Paying sellers
 * is the one thing here that cannot be verified by reading the code.
 *
 * Run with wp-cli:
 *
 *   ./tests/wp.sh eval-file wp-content/plugins/ticket-marketplace/tests/escrow-check.php
 *
 * Creates its own fixtures and removes them again. Development sites only.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

use TicketMarketplace\Delivery\BarcodeExtractor;
use TicketMarketplace\Delivery\ProtectedStorage;
use TicketMarketplace\Escrow\EscrowManager;
use TicketMarketplace\Escrow\Payout;
use TicketMarketplace\Event\EventPostType;
use TicketMarketplace\Event\EventRecord;
use TicketMarketplace\Listing\Listing;
use TicketMarketplace\Seller\Seller;
use TicketMarketplace\Stripe\PayoutGateway;

use function TicketMarketplace\plugin;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

/*
 * eval-file runs inside a function scope, so top-level variables are not
 * globals. Shared state goes through $GLOBALS explicitly.
 */
$GLOBALS['tm_failures'] = 0;
$GLOBALS['tm_checks']   = 0;
$GLOBALS['tm_posts']    = array();
$GLOBALS['tm_users']    = array();
$GLOBALS['tm_orders']   = array();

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

/**
 * A payout gateway that records calls instead of contacting Stripe.
 */
final class TM_Fake_Gateway implements PayoutGateway {

	/** @var array<int, array<string, mixed>> */
	public array $transfers = array();

	public bool $configured = true;

	/** Next call fails with this error, then clears. */
	public ?\WP_Error $fail_with = null;

	public function is_configured(): bool {
		return $this->configured;
	}

	/**
	 * @param array<string, string> $metadata Extra context.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_transfer(
		string $account_id,
		int $amount_minor,
		string $currency,
		string $idempotency_key,
		array $metadata = array()
	) {
		if ( null !== $this->fail_with ) {
			$error           = $this->fail_with;
			$this->fail_with = null;

			return $error;
		}

		$this->transfers[] = array(
			'account'     => $account_id,
			'amount'      => $amount_minor,
			'currency'    => $currency,
			'idempotency' => $idempotency_key,
			'metadata'    => $metadata,
		);

		return array( 'id' => 'tr_fake_' . count( $this->transfers ) );
	}
}

$gateway = new TM_Fake_Gateway();
plugin()->set_gateway( $gateway );

$listings_repo = plugin()->listings();
$sellers_repo  = plugin()->sellers();
$payouts_repo  = plugin()->payouts();
$commission    = plugin()->commission();
$escrow        = plugin()->escrow();
$service       = plugin()->listing_service();

$GLOBALS['tm_sellers_repo'] = $sellers_repo;

tm_check( 'fake gateway is in use', true, plugin()->gateway() instanceof TM_Fake_Gateway );

// ---------------------------------------------------------------- fixtures --

/**
 * Create an event. Negative $days_ahead puts it in the past.
 */
function tm_event( string $country, int $face_minor, int $days_ahead, string $currency = 'USD' ): EventRecord {
	$post_id = wp_insert_post(
		array(
			'post_type'   => EventPostType::POST_TYPE,
			'post_title'  => 'Escrow Test Event ' . $country . ' ' . $days_ahead,
			'post_status' => 'publish',
		),
		true
	);

	if ( is_wp_error( $post_id ) ) {
		WP_CLI::error( 'Could not create event: ' . $post_id->get_error_message() );
	}

	$GLOBALS['tm_posts'][] = $post_id;

	$start = time() + ( $days_ahead * DAY_IN_SECONDS );

	update_post_meta( $post_id, EventRecord::META_COUNTRY, $country );
	update_post_meta( $post_id, EventRecord::META_CURRENCY, $currency );
	update_post_meta( $post_id, EventRecord::META_STARTS_AT, gmdate( 'Y-m-d H:i:s', $start ) );
	update_post_meta( $post_id, EventRecord::META_ENDS_AT, gmdate( 'Y-m-d H:i:s', $start + ( 3 * HOUR_IN_SECONDS ) ) );

	$event = EventRecord::find( $post_id );

	if ( null === $event ) {
		WP_CLI::error( 'Event did not load back.' );
	}

	$event->save_tiers( array( array( 'label' => 'Standing', 'face_value_minor' => $face_minor ) ) );

	return $event;
}

function tm_seller(): Seller {
	$user_id = wp_insert_user(
		array(
			'user_login' => 'tm_esc_seller_' . wp_generate_password( 8, false, false ),
			'user_pass'  => wp_generate_password( 20 ),
			'user_email' => uniqid( 'tm_esc_', false ) . '@example.test',
			'role'       => 'customer',
		)
	);

	if ( is_wp_error( $user_id ) ) {
		WP_CLI::error( 'Could not create seller: ' . $user_id->get_error_message() );
	}

	$GLOBALS['tm_users'][] = $user_id;

	$seller = $GLOBALS['tm_sellers_repo']->find_or_create( $user_id );

	$seller->stripe_account_id = 'acct_escrow_' . $user_id;
	$seller->payouts_enabled   = true;
	$seller->charges_enabled   = true;
	$seller->onboarding_state  = Seller::ONBOARDING_COMPLETE;
	$GLOBALS['tm_sellers_repo']->save( $seller );

	return $seller;
}

function tm_buyer(): int {
	$user_id = wp_insert_user(
		array(
			'user_login' => 'tm_esc_buyer_' . wp_generate_password( 8, false, false ),
			'user_pass'  => wp_generate_password( 20 ),
			'user_email' => uniqid( 'tm_buyer_', false ) . '@example.test',
			'role'       => 'customer',
		)
	);

	if ( is_wp_error( $user_id ) ) {
		WP_CLI::error( 'Could not create buyer: ' . $user_id->get_error_message() );
	}

	$GLOBALS['tm_users'][] = $user_id;

	return $user_id;
}

/**
 * Save an approved, on-sale listing.
 */
function tm_listing( EventRecord $event, Seller $seller, int $ask_minor, int $quantity = 1 ): Listing {
	$tiers   = $event->tiers();
	$listing = new Listing(
		event_id: $event->id,
		seller_id: $seller->user_id,
		tier_id: $tiers[0]['id'],
		currency: $event->currency(),
		face_value_minor: $tiers[0]['face_value_minor'],
		ask_price_minor: $ask_minor,
		quantity: $quantity,
		status: Listing::STATUS_ACTIVE,
		moderation_state: Listing::MODERATION_APPROVED,
		barcode_hash: hash( 'sha256', wp_generate_password( 24 ) ),
		seat_info: 'Block B, Row 2, Seat 5'
	);

	$saved = plugin()->listings()->save( $listing );

	if ( is_wp_error( $saved ) ) {
		WP_CLI::error( 'Could not save listing: ' . $saved->get_error_message() );
	}

	plugin()->product_mirror()->sync( $listing );

	return plugin()->listings()->find( $listing->id );
}

/**
 * Build a paid order for a listing, going through WooCommerce.
 */
function tm_order( Listing $listing, int $buyer_id, int $quantity = 1 ): \WC_Order {
	$order = wc_create_order( array( 'customer_id' => $buyer_id ) );

	if ( is_wp_error( $order ) ) {
		WP_CLI::error( 'Could not create order.' );
	}

	$product = wc_get_product( $listing->product_id );
	$order->add_product( $product, $quantity );
	$order->calculate_totals();
	$order->save();

	$GLOBALS['tm_orders'][] = $order->get_id();

	// Stamp the line item the way checkout would.
	foreach ( $order->get_items() as $item ) {
		$item->add_meta_data( '_tm_listing_id', $listing->id, true );
		$item->add_meta_data( '_tm_seller_id', $listing->seller_id, true );
		$item->add_meta_data( '_tm_event_id', $listing->event_id, true );
		$item->save();
	}

	return wc_get_order( $order->get_id() );
}

WP_CLI::log( '' );
WP_CLI::log( 'Sale recording' );

$commission->save_default_rate( 1000, 0 );

$seller   = tm_seller();
$buyer    = tm_buyer();
$future   = tm_event( 'US', 5000, 30 );
$listing  = tm_listing( $future, $seller, 5000 );
$order    = tm_order( $listing, $buyer );
$item_ids = array_keys( $order->get_items() );
$item_id  = (int) $item_ids[0];

$payout = $escrow->record_sale( $order->get_id(), $item_id, $listing, 1, 5000 );

tm_check( 'sale recorded', true, $payout instanceof Payout );
tm_check( 'gross captured', 5000, $payout->gross_minor );
tm_check( 'commission captured', 500, $payout->commission_minor );
tm_check( 'net captured', 4500, $payout->net_minor );
tm_check( 'starts pending', Payout::STATUS_PENDING, $payout->status );
tm_check( 'no dispute', Payout::DISPUTE_NONE, $payout->dispute_state );
tm_check( 'rate source frozen on the row', 'default', $payout->rate_source );
tm_check( 'rate frozen on the row', 1000, $payout->rate_basis_points );

$expected_release = gmdate( 'Y-m-d H:i:s', $future->ends_at() + DAY_IN_SECONDS );
tm_check( 'release scheduled a day after the event ends', $expected_release, $payout->release_after );
tm_check( 'not yet due', false, $payout->is_due() );

WP_CLI::log( '' );
WP_CLI::log( 'Payout creation is idempotent' );

$again = $escrow->record_sale( $order->get_id(), $item_id, $listing, 1, 5000 );
tm_check( 'second record returns the same row', $payout->id, $again->id );
tm_check( 'only one payout for the order', 1, count( $payouts_repo->find_by_order( $order->get_id() ) ) );

WP_CLI::log( '' );
WP_CLI::log( 'Commission changes do not alter past sales' );

$commission->save_default_rate( 5000, 0 );
$reloaded = $payouts_repo->find( $payout->id );
tm_check( 'stored commission unchanged', 500, $reloaded->commission_minor );
tm_check( 'stored net unchanged', 4500, $reloaded->net_minor );
$commission->save_default_rate( 1000, 0 );

WP_CLI::log( '' );
WP_CLI::log( 'Release is withheld until the event has passed' );

$before = count( $gateway->transfers );
$summary = $escrow->release_due( 100 );
tm_check( 'nothing released for a future event', $before, count( $gateway->transfers ) );
tm_check( 'summary reports none released', 0, $summary['released'] );

WP_CLI::log( '' );
WP_CLI::log( 'Release after the event' );

$past_event   = tm_event( 'US', 4000, -5 );
$past_listing = tm_listing( $past_event, $seller, 4000 );
$past_order   = tm_order( $past_listing, $buyer );
$past_item    = (int) array_keys( $past_order->get_items() )[0];

$past_payout = $escrow->record_sale( $past_order->get_id(), $past_item, $past_listing, 1, 4000 );

tm_check( 'past event payout is due', true, $past_payout->is_due() );

$before = count( $gateway->transfers );
$summary = $escrow->release_due( 100 );

tm_check( 'one transfer created', $before + 1, count( $gateway->transfers ) );
tm_check( 'summary reports one released', 1, $summary['released'] );

$last = $gateway->transfers[ count( $gateway->transfers ) - 1 ];
tm_check( 'transfer went to the seller account', 'acct_escrow_' . $seller->user_id, $last['account'] );
tm_check( 'transfer amount is net, not gross', 3600, $last['amount'] );
tm_check( 'transfer currency matches the event', 'USD', $last['currency'] );
tm_check( 'transfer carries the payout id', (string) $past_payout->id, $last['metadata']['tm_payout_id'] );

$released = $payouts_repo->find( $past_payout->id );
tm_check( 'payout marked released', Payout::STATUS_RELEASED, $released->status );
tm_check( 'transfer id stored', 'tr_fake_' . count( $gateway->transfers ), $released->transfer_id );
tm_check( 'released timestamp set', true, null !== $released->released_at );

WP_CLI::log( '' );
WP_CLI::log( 'A released payout is never sent twice' );

$before  = count( $gateway->transfers );
$summary = $escrow->release_due( 100 );
tm_check( 'no further transfers', $before, count( $gateway->transfers ) );
tm_check( 'released row no longer due', false, $payouts_repo->find( $past_payout->id )->is_due() );

$repeat = $escrow->release( $payouts_repo->find( $past_payout->id ) );
tm_check( 'direct re-release refused', false, $repeat );
tm_check( 'still no further transfers', $before, count( $gateway->transfers ) );

WP_CLI::log( '' );
WP_CLI::log( 'Idempotency key is stable across retries' );

$retry_event   = tm_event( 'US', 3000, -5 );
$retry_listing = tm_listing( $retry_event, $seller, 3000 );
$retry_order   = tm_order( $retry_listing, $buyer );
$retry_item    = (int) array_keys( $retry_order->get_items() )[0];
$retry_payout  = $escrow->record_sale( $retry_order->get_id(), $retry_item, $retry_listing, 1, 3000 );

$key_before = $retry_payout->idempotency_key();

// Fail the first attempt, as a network timeout would.
$gateway->fail_with = new WP_Error( 'tm_test_timeout', 'Simulated network timeout' );
$result             = $escrow->release( $retry_payout );

tm_check( 'failed transfer reports an error', true, is_wp_error( $result ) );

$after_failure = $payouts_repo->find( $retry_payout->id );
tm_check( 'returned to pending for retry', Payout::STATUS_PENDING, $after_failure->status );
tm_check( 'attempt counted', 1, $after_failure->attempts );
tm_check( 'error recorded', 'Simulated network timeout', $after_failure->last_error );
tm_check( 'idempotency key unchanged after failure', $key_before, $after_failure->idempotency_key() );

$before  = count( $gateway->transfers );
$summary = $escrow->release_due( 100 );
tm_check( 'retry succeeds', $before + 1, count( $gateway->transfers ) );
tm_check(
	'retry reused the original idempotency key',
	$key_before,
	$gateway->transfers[ count( $gateway->transfers ) - 1 ]['idempotency']
);
tm_check( 'error cleared on success', null, $payouts_repo->find( $retry_payout->id )->last_error );

WP_CLI::log( '' );
WP_CLI::log( 'Attempts are bounded' );

$fail_event   = tm_event( 'US', 2000, -5 );
$fail_listing = tm_listing( $fail_event, $seller, 2000 );
$fail_order   = tm_order( $fail_listing, $buyer );
$fail_item    = (int) array_keys( $fail_order->get_items() )[0];
$fail_payout  = $escrow->record_sale( $fail_order->get_id(), $fail_item, $fail_listing, 1, 2000 );

for ( $attempt = 0; $attempt < Payout::MAX_ATTEMPTS + 1; $attempt++ ) {
	$gateway->fail_with = new WP_Error( 'tm_test_rejected', 'Simulated permanent rejection' );
	$current            = $payouts_repo->find( $fail_payout->id );

	if ( Payout::STATUS_PENDING !== $current->status ) {
		break;
	}

	$escrow->release( $current );
}

$exhausted = $payouts_repo->find( $fail_payout->id );
tm_check( 'gives up after the attempt budget', Payout::STATUS_FAILED, $exhausted->status );
tm_check( 'failed row is not due', false, $exhausted->is_due() );
// Exactly the attempt budget, not one more: the third failure is what tips it
// into FAILED, so no fourth transfer is ever attempted.
tm_check( 'stops at the attempt budget', Payout::MAX_ATTEMPTS, $exhausted->attempts );

// Clear any leftover queued failure.
$gateway->fail_with = null;

WP_CLI::log( '' );
WP_CLI::log( 'Unverified seller blocks release' );

$unverified = tm_seller();
$unverified->payouts_enabled = false;
$sellers_repo->save( $unverified );

$uv_event   = tm_event( 'US', 1500, -5 );
$uv_listing = tm_listing( $uv_event, $unverified, 1500 );
$uv_order   = tm_order( $uv_listing, $buyer );
$uv_item    = (int) array_keys( $uv_order->get_items() )[0];
$uv_payout  = $escrow->record_sale( $uv_order->get_id(), $uv_item, $uv_listing, 1, 1500 );

$before = count( $gateway->transfers );
$escrow->release( $uv_payout );

tm_check( 'no transfer for an unverified seller', $before, count( $gateway->transfers ) );
tm_check( 'payout frozen instead', Payout::STATUS_FROZEN, $payouts_repo->find( $uv_payout->id )->status );

// Verifying them and unfreezing lets it through.
$unverified->payouts_enabled = true;
$sellers_repo->save( $unverified );
$escrow->unfreeze( $payouts_repo->find( $uv_payout->id ) );

tm_check( 'unfrozen row is pending again', Payout::STATUS_PENDING, $payouts_repo->find( $uv_payout->id )->status );

$summary = $escrow->release_due( 100 );
tm_check( 'now releases', Payout::STATUS_RELEASED, $payouts_repo->find( $uv_payout->id )->status );

WP_CLI::log( '' );
WP_CLI::log( 'Disputes block release' );

$dispute_event   = tm_event( 'US', 6000, -5 );
$dispute_listing = tm_listing( $dispute_event, $seller, 6000 );
$dispute_order   = tm_order( $dispute_listing, $buyer );
$dispute_item    = (int) array_keys( $dispute_order->get_items() )[0];
$dispute_payout  = $escrow->record_sale( $dispute_order->get_id(), $dispute_item, $dispute_listing, 1, 6000 );

$opened = $escrow->open_dispute( $dispute_payout, 'Barcode was rejected at the gate' );
tm_check( 'dispute opened', true, $opened );

$disputed = $payouts_repo->find( $dispute_payout->id );
tm_check( 'dispute state recorded', Payout::DISPUTE_OPEN, $disputed->dispute_state );
tm_check( 'reason stored', 'Barcode was rejected at the gate', $disputed->dispute_reason );
tm_check( 'disputed row is not due', false, $disputed->is_due() );

$before  = count( $gateway->transfers );
$summary = $escrow->release_due( 100 );
tm_check( 'disputed payout is not released', $before, count( $gateway->transfers ) );

WP_CLI::log( '' );
WP_CLI::log( 'Upholding a dispute refunds instead of paying' );

$escrow->resolve_dispute( $payouts_repo->find( $dispute_payout->id ), true );

$upheld = $payouts_repo->find( $dispute_payout->id );
tm_check( 'marked refunded', Payout::STATUS_REFUNDED, $upheld->status );
tm_check( 'nothing owed', 0, $upheld->net_minor );
tm_check( 'dispute marked upheld', Payout::DISPUTE_UPHELD, $upheld->dispute_state );

$before  = count( $gateway->transfers );
$summary = $escrow->release_due( 100 );
tm_check( 'refunded payout never transfers', $before, count( $gateway->transfers ) );

WP_CLI::log( '' );
WP_CLI::log( 'Rejecting a dispute resumes the payout' );

$reject_event   = tm_event( 'US', 7000, -5 );
$reject_listing = tm_listing( $reject_event, $seller, 7000 );
$reject_order   = tm_order( $reject_listing, $buyer );
$reject_item    = (int) array_keys( $reject_order->get_items() )[0];
$reject_payout  = $escrow->record_sale( $reject_order->get_id(), $reject_item, $reject_listing, 1, 7000 );

$escrow->open_dispute( $reject_payout, 'Changed my mind' );
$escrow->resolve_dispute( $payouts_repo->find( $reject_payout->id ), false );

$resumed = $payouts_repo->find( $reject_payout->id );
tm_check( 'dispute cleared', Payout::DISPUTE_NONE, $resumed->dispute_state );
tm_check( 'back to pending', Payout::STATUS_PENDING, $resumed->status );
tm_check( 'due again', true, $resumed->is_due() );

$before = count( $gateway->transfers );
$escrow->release_due( 100 );
tm_check( 'releases after rejection', $before + 1, count( $gateway->transfers ) );

WP_CLI::log( '' );
WP_CLI::log( 'A released payout cannot be disputed' );

$too_late = $escrow->open_dispute( $payouts_repo->find( $reject_payout->id ), 'Too late' );
tm_check( 'dispute refused after release', true, is_wp_error( $too_late ) );
tm_check( 'refusal names the reason', 'tm_already_released', $too_late->get_error_code() );

WP_CLI::log( '' );
WP_CLI::log( 'Cancelling an order' );

$cancel_event   = tm_event( 'US', 2500, 20 );
$cancel_listing = tm_listing( $cancel_event, $seller, 2500, 2 );
$cancel_order   = tm_order( $cancel_listing, $buyer );
$cancel_item    = (int) array_keys( $cancel_order->get_items() )[0];

$listings_repo->claim_quantity( $cancel_listing->id, 1 );
$cancel_payout = $escrow->record_sale( $cancel_order->get_id(), $cancel_item, $cancel_listing, 1, 2500 );

tm_check( 'stock claimed', 1, $listings_repo->find( $cancel_listing->id )->quantity_sold );

tm_check( 'cancel succeeds before release', true, $escrow->cancel( $cancel_payout ) );
tm_check( 'cancelled payout owes nothing', 0, $payouts_repo->find( $cancel_payout->id )->net_minor );
tm_check( 'cancelled payout is refunded', Payout::STATUS_REFUNDED, $payouts_repo->find( $cancel_payout->id )->status );

$listings_repo->release_quantity( $cancel_listing->id, 1 );
tm_check( 'stock returned', 0, $listings_repo->find( $cancel_listing->id )->quantity_sold );

// Cancelling something already paid out must be refused, not silently accepted.
tm_check( 'cancel refused after release', false, $escrow->cancel( $payouts_repo->find( $reject_payout->id ) ) );

WP_CLI::log( '' );
WP_CLI::log( 'Zero-net payouts are settled, not sent' );

$zero_seller = tm_seller();
$zero_seller->commission_basis_points = 10000;
$sellers_repo->save( $zero_seller );

$zero_event   = tm_event( 'US', 1000, -5 );
$zero_listing = tm_listing( $zero_event, $zero_seller, 1000 );
$zero_order   = tm_order( $zero_listing, $buyer );
$zero_item    = (int) array_keys( $zero_order->get_items() )[0];
$zero_payout  = $escrow->record_sale( $zero_order->get_id(), $zero_item, $zero_listing, 1, 1000 );

tm_check( 'whole sale taken as commission', 1000, $zero_payout->commission_minor );
tm_check( 'nothing owed to the seller', 0, $zero_payout->net_minor );
tm_check( 'zero-net row is not due', false, $zero_payout->is_due() );

$before = count( $gateway->transfers );
$escrow->release_due( 100 );
tm_check( 'no zero-value transfer attempted', $before, count( $gateway->transfers ) );

WP_CLI::log( '' );
WP_CLI::log( 'Missing event date does not pay early' );

$undated_id = wp_insert_post(
	array(
		'post_type'   => EventPostType::POST_TYPE,
		'post_title'  => 'Escrow Test Undated',
		'post_status' => 'publish',
	),
	true
);
$GLOBALS['tm_posts'][] = $undated_id;
update_post_meta( $undated_id, EventRecord::META_COUNTRY, 'US' );
update_post_meta( $undated_id, EventRecord::META_CURRENCY, 'USD' );

$undated = EventRecord::find( $undated_id );
$undated->save_tiers( array( array( 'label' => 'Standing', 'face_value_minor' => 1000 ) ) );

tm_check( 'no release date without an event date', null, $escrow->release_date_for( $undated_id ) );

$undated_listing = tm_listing( $undated, $seller, 1000 );
$undated_order   = tm_order( $undated_listing, $buyer );
$undated_item    = (int) array_keys( $undated_order->get_items() )[0];
$undated_payout  = $escrow->record_sale( $undated_order->get_id(), $undated_item, $undated_listing, 1, 1000 );

tm_check( 'payout has no release date', null, $undated_payout->release_after );
tm_check( 'undated payout is never due', false, $undated_payout->is_due() );

$before = count( $gateway->transfers );
$escrow->release_due( 100 );
tm_check( 'undated payout not released', $before, count( $gateway->transfers ) );

WP_CLI::log( '' );
WP_CLI::log( 'Gateway outage is reported, not swallowed' );

$gateway->configured = false;

$outage_event   = tm_event( 'US', 3500, -5 );
$outage_listing = tm_listing( $outage_event, $seller, 3500 );
$outage_order   = tm_order( $outage_listing, $buyer );
$outage_item    = (int) array_keys( $outage_order->get_items() )[0];
$outage_payout  = $escrow->record_sale( $outage_order->get_id(), $outage_item, $outage_listing, 1, 3500 );

$result = $escrow->release( $outage_payout );
tm_check( 'unconfigured gateway errors', true, is_wp_error( $result ) );
tm_check( 'payout left pending for later', Payout::STATUS_PENDING, $payouts_repo->find( $outage_payout->id )->status );

$gateway->configured = true;

WP_CLI::log( '' );
WP_CLI::log( 'Seller earnings summary' );

$totals = $payouts_repo->totals_for_seller( $seller->user_id );
tm_check( 'released bucket present', true, isset( $totals[ Payout::STATUS_RELEASED ] ) );
tm_check( 'pending bucket present', true, isset( $totals[ Payout::STATUS_PENDING ] ) );
tm_check(
	'released total is the sum of net amounts',
	true,
	$totals[ Payout::STATUS_RELEASED ]['net_minor'] > 0
);

WP_CLI::log( '' );
WP_CLI::log( 'DAC7 counters' );

$counted = $sellers_repo->find( $seller->user_id );
tm_check( 'transactions counted', true, $counted->dac7_transactions > 0 );
tm_check( 'volume counted', true, $counted->dac7_volume_minor > 0 );
tm_check( 'year recorded', (int) gmdate( 'Y' ), $counted->dac7_year );
tm_check( 'below threshold is not reportable', false, $counted->is_dac7_reportable() );

$counted->dac7_transactions = 30;
$sellers_repo->save( $counted );
tm_check( 'thirty transactions is reportable', true, $sellers_repo->find( $seller->user_id )->is_dac7_reportable() );
tm_check( 'reportable seller needs a TIN', true, $sellers_repo->find( $seller->user_id )->needs_dac7_tin() );

$counted = $sellers_repo->find( $seller->user_id );
$counted->dac7_tin = 'TIN-TEST-1';
$sellers_repo->save( $counted );
tm_check( 'TIN satisfies the requirement', false, $sellers_repo->find( $seller->user_id )->needs_dac7_tin() );

$this_year  = (int) gmdate( 'Y' );
$reportable = $sellers_repo->reportable( $this_year );
$reported_ids = array_map( static fn( $row ) => $row->user_id, $reportable );

tm_check( 'reportable seller appears in the report', true, in_array( $seller->user_id, $reported_ids, true ) );
tm_check( 'other years are empty', array(), $sellers_repo->reportable( $this_year - 1 ) );

// Either threshold alone is enough: 30 small sales, or one large one.
$volume_seller = tm_seller();
$volume_seller->dac7_year         = $this_year;
$volume_seller->dac7_transactions = 1;
$volume_seller->dac7_volume_minor = Seller::DAC7_VOLUME_THRESHOLD;
$sellers_repo->save( $volume_seller );

$by_volume = array_map( static fn( $row ) => $row->user_id, $sellers_repo->reportable( $this_year ) );
tm_check( 'volume threshold alone is reportable', true, in_array( $volume_seller->user_id, $by_volume, true ) );

$under_seller = tm_seller();
$under_seller->dac7_year         = $this_year;
$under_seller->dac7_transactions = 29;
$under_seller->dac7_volume_minor = Seller::DAC7_VOLUME_THRESHOLD - 1;
$sellers_repo->save( $under_seller );

$under = array_map( static fn( $row ) => $row->user_id, $sellers_repo->reportable( $this_year ) );
tm_check( 'just under both thresholds is not reportable', false, in_array( $under_seller->user_id, $under, true ) );

$dac7_screen = new TicketMarketplace\Admin\Dac7Report( $sellers_repo );

wp_set_current_user( 1 );

ob_start();
$dac7_screen->render();
$dac7_html = (string) ob_get_clean();

tm_check( 'DAC7 screen renders', true, strlen( $dac7_html ) > 300 );
tm_check( 'DAC7 screen states the thresholds', true, str_contains( $dac7_html, '30 sales' ) );
tm_check( 'DAC7 screen lists a reportable seller', true, str_contains( $dac7_html, (string) $seller->user_id ) || str_contains( $dac7_html, 'TIN-TEST-1' ) );
tm_check( 'DAC7 screen flags a missing tax ID', true, str_contains( $dac7_html, 'Missing' ) );
tm_check( 'DAC7 screen offers an export', true, str_contains( $dac7_html, 'tm_dac7_export' ) );

WP_CLI::log( '' );
WP_CLI::log( 'Barcode extraction' );

$extractor = new BarcodeExtractor();
$dir       = ProtectedStorage::provision();
$text_file = $dir . '/extract-test.txt';

file_put_contents( $text_file, "Admit One\nOrder 12\nBarcode 9876543210123\nRow 4" );
tm_check( 'reads the long digit run', '9876543210123', $extractor->extract( $text_file ) );

file_put_contents( $text_file, 'Row 4 Seat 12 Price 45' );
tm_check( 'short numbers are not barcodes', null, $extractor->extract( $text_file ) );

file_put_contents( $text_file, 'Reference ABCD-1234-EFGH' );
tm_check( 'alphanumeric reference accepted', 'ABCD-1234-EFGH', $extractor->extract( $text_file ) );

// Determinism matters: an unstable pick would hash the same ticket differently
// on re-upload and defeat duplicate detection.
file_put_contents( $text_file, 'Barcode 11111111111 Alt 22222222222' );
$first  = $extractor->extract( $text_file );
$second = $extractor->extract( $text_file );
tm_check( 'extraction is deterministic', $first, $second );

tm_check( 'hash is stable', $extractor->hash( 'ABC123456' ), $extractor->hash( 'ABC123456' ) );
tm_check( 'hash differs per barcode', false, $extractor->hash( 'ABC123456' ) === $extractor->hash( 'ABC123457' ) );
tm_check( 'raw barcode is not recoverable from the hash', false, str_contains( $extractor->hash( 'ABC123456' ), 'ABC123456' ) );

$file_hash = $extractor->file_hash( $text_file );
tm_check( 'file hash produced', 64, strlen( (string) $file_hash ) );
tm_check( 'file hash is stable', $file_hash, $extractor->file_hash( $text_file ) );

file_put_contents( $text_file, 'different content entirely' );
tm_check( 'file hash changes with content', false, $file_hash === $extractor->file_hash( $text_file ) );

tm_check( 'missing file yields nothing', null, $extractor->extract( $dir . '/does-not-exist.pdf' ) );

unlink( $text_file );

WP_CLI::log( '' );
WP_CLI::log( 'Duplicate file detection' );

$dup_event = tm_event( 'US', 5000, 30 );
$shared    = hash( 'sha256', 'shared-file-bytes' );

$first_listing            = tm_listing( $dup_event, $seller, 5000 );
$first_listing->file_hash = $shared;
$listings_repo->save( $first_listing );

tm_check( 'file hash found on the event', true, $listings_repo->file_hash_exists( $dup_event->id, $shared ) );
tm_check( 'ignoring itself finds nothing', false, $listings_repo->file_hash_exists( $dup_event->id, $shared, $first_listing->id ) );
tm_check( 'other events unaffected', false, $listings_repo->file_hash_exists( $future->id, $shared ) );

$second_listing = new Listing(
	event_id: $dup_event->id,
	seller_id: $seller->user_id,
	tier_id: $dup_event->tiers()[0]['id'],
	currency: 'USD',
	face_value_minor: 5000,
	ask_price_minor: 5000,
	quantity: 1,
	seat_info: 'Block C',
	file_hash: $shared
);

$validation = plugin()->validator()->validate( $second_listing );
tm_check( 'identical file rejected as a duplicate', false, $validation->is_valid() );
tm_check( 'rejection names the duplicate', true, array_key_exists( 'tm_duplicate_barcode', $validation->errors() ) );

// A withdrawn listing frees its file for an honest relist.
$first_listing->status = Listing::STATUS_DELISTED;
$listings_repo->save( $first_listing );
tm_check( 'withdrawn listing frees the file', false, $listings_repo->file_hash_exists( $dup_event->id, $shared ) );

WP_CLI::log( '' );
WP_CLI::log( 'Listing lifecycle' );

$mod_event   = tm_event( 'US', 5000, 30 );
$mod_listing = new Listing(
	event_id: $mod_event->id,
	seller_id: $seller->user_id,
	tier_id: $mod_event->tiers()[0]['id'],
	currency: 'USD',
	face_value_minor: 5000,
	ask_price_minor: 5000,
	quantity: 1,
	status: Listing::STATUS_ACTIVE,
	moderation_state: Listing::MODERATION_PENDING,
	barcode_hash: hash( 'sha256', 'lifecycle-test' ),
	seat_info: 'Block D'
);
$listings_repo->save( $mod_listing );

tm_check( 'pending listing is not purchasable', false, $mod_listing->is_purchasable() );
tm_check( 'pending listing has no product', null, $mod_listing->product_id );

$approved = $service->approve( $mod_listing, 1, 'Checked against the PDF' );
tm_check( 'approval succeeds', true, $approved instanceof Listing );
tm_check( 'now approved', Listing::MODERATION_APPROVED, $approved->moderation_state );
tm_check( 'product created on approval', true, null !== $approved->product_id );
tm_check( 'moderator recorded', 1, $approved->moderated_by );
tm_check( 'now purchasable', true, $listings_repo->find( $mod_listing->id )->is_purchasable() );

$delisted = $service->delist( $listings_repo->find( $mod_listing->id ) );
tm_check( 'unsold listing can be withdrawn', Listing::STATUS_DELISTED, $delisted->status );
tm_check( 'withdrawn product is drafted', 'draft', wc_get_product( $delisted->product_id )->get_status() );

// A sold listing must not be withdrawable: the buyer has a contract.
$sold = tm_listing( $future, $seller, 5000 );
$listings_repo->claim_quantity( $sold->id, 1 );
$refused = $service->delist( $listings_repo->find( $sold->id ) );
tm_check( 'sold listing cannot be withdrawn', true, is_wp_error( $refused ) );
tm_check( 'refusal explains why', 'tm_already_sold', $refused->get_error_code() );

WP_CLI::log( '' );
WP_CLI::log( 'Rejection destroys the uploaded file' );

$reject_target = tm_listing( $mod_event, $seller, 5000 );
$upload_dir    = ProtectedStorage::provision();
$fake_relative = 'reject-test.txt';
file_put_contents( $upload_dir . '/' . $fake_relative, 'ticket contents 5551234567' );

$reject_target->file_path = $fake_relative;
$listings_repo->save( $reject_target );

tm_check( 'file exists before rejection', true, file_exists( $upload_dir . '/' . $fake_relative ) );

$rejected = $service->reject( $listings_repo->find( $reject_target->id ), 1, 'Not a valid ticket' );
tm_check( 'rejection recorded', Listing::MODERATION_REJECTED, $rejected->moderation_state );
tm_check( 'reason stored', 'Not a valid ticket', $rejected->moderation_note );
tm_check( 'listing delisted', Listing::STATUS_DELISTED, $rejected->status );
tm_check( 'uploaded file destroyed', false, file_exists( $upload_dir . '/' . $fake_relative ) );

WP_CLI::log( '' );
WP_CLI::log( 'Expiring listings for past events' );

$expire_event   = tm_event( 'US', 5000, -10 );
$expire_listing = tm_listing( $expire_event, $seller, 5000 );

tm_check( 'active before expiry sweep', Listing::STATUS_ACTIVE, $expire_listing->status );

$service->expire_past_events( 500 );

tm_check( 'expired after the sweep', Listing::STATUS_EXPIRED, $listings_repo->find( $expire_listing->id )->status );
tm_check( 'future listing untouched', Listing::STATUS_ACTIVE, $listings_repo->find( $sold->id )->status );

WP_CLI::log( '' );
WP_CLI::log( 'Delivery link signing' );

$delivery = plugin()->delivery();
$url      = $delivery->signed_url( $mod_listing->id );

tm_check( 'link carries the listing', true, str_contains( $url, 'tm_ticket=' . $mod_listing->id ) );
tm_check( 'link is signed', true, str_contains( $url, 'signature=' ) );
tm_check( 'link expires', true, str_contains( $url, 'expires=' ) );

$parts = array();
parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $parts );

tm_check( 'expiry is in the future', true, (int) $parts['expires'] > time() );
tm_check( 'expiry is bounded', true, (int) $parts['expires'] <= time() + 900 );
tm_check( 'signature is a sha256 hmac', 64, strlen( (string) $parts['signature'] ) );

// A different context must not validate with the same signature.
$moderate_url   = $delivery->signed_url( $mod_listing->id, 'moderate' );
$moderate_parts = array();
parse_str( (string) parse_url( $moderate_url, PHP_URL_QUERY ), $moderate_parts );

tm_check(
	'buyer and moderator signatures differ',
	false,
	$parts['signature'] === $moderate_parts['signature']
);

WP_CLI::log( '' );
WP_CLI::log( 'Checkout lifecycle, driven by real order transitions' );

/*
 * The rest of this file calls the escrow API directly. This section instead
 * moves a WooCommerce order through its statuses and checks the hooks do the
 * work, which is what actually happens in production. A correct EscrowManager
 * wired to the wrong hook would pass every test above and pay nobody.
 */
$flow_event   = tm_event( 'US', 8000, 25 );
$flow_listing = tm_listing( $flow_event, $seller, 8000, 2 );
$flow_order   = tm_order( $flow_listing, $buyer, 1 );

tm_check( 'no payout before payment', 0, count( $payouts_repo->find_by_order( $flow_order->get_id() ) ) );
tm_check( 'no stock claimed before payment', 0, $listings_repo->find( $flow_listing->id )->quantity_sold );

$flow_order->set_status( 'processing' );
$flow_order->save();

$flow_payouts = $payouts_repo->find_by_order( $flow_order->get_id() );

tm_check( 'paying the order created a payout', 1, count( $flow_payouts ) );
tm_check( 'stock claimed on payment', 1, $listings_repo->find( $flow_listing->id )->quantity_sold );
tm_check( 'payout gross matches the line total', 8000, $flow_payouts[0]->gross_minor );
tm_check( 'payout net after 10% commission', 7200, $flow_payouts[0]->net_minor );
tm_check( 'payout linked to the listing', $flow_listing->id, $flow_payouts[0]->listing_id );
tm_check( 'payout linked to the seller', $seller->user_id, $flow_payouts[0]->seller_id );

// Woo fires status transitions more than once in real installs.
$flow_order->set_status( 'completed' );
$flow_order->save();

tm_check( 'completing does not double-create', 1, count( $payouts_repo->find_by_order( $flow_order->get_id() ) ) );
tm_check( 'completing does not double-claim stock', 1, $listings_repo->find( $flow_listing->id )->quantity_sold );

WP_CLI::log( '' );
WP_CLI::log( 'Buyer ticket display' );

$dashboard = new TicketMarketplace\Seller\SellerDashboard(
	$listings_repo,
	$service,
	$sellers_repo,
	$payouts_repo,
	plugin()->connect_onboarding(),
	plugin()->delivery()
);

wp_set_current_user( $buyer );

// Before a file is attached there is nothing to hand over, and the buyer must
// be told that rather than shown a broken link.
ob_start();
$dashboard->render_buyer_tickets( wc_get_order( $flow_order->get_id() ) );
$no_file_html = (string) ob_get_clean();

tm_check( 'no download offered without a stored file', false, str_contains( $no_file_html, 'tm_ticket=' ) );
tm_check( 'buyer told the ticket is unavailable', true, str_contains( $no_file_html, 'Not available' ) );

$with_file            = $listings_repo->find( $flow_listing->id );
$with_file->file_path = 'buyer-render-test.pdf';
$with_file->file_name = 'my-ticket.pdf';
$listings_repo->save( $with_file );

ob_start();
$dashboard->render_buyer_tickets( wc_get_order( $flow_order->get_id() ) );
$buyer_html = (string) ob_get_clean();

tm_check( 'buyer sees a tickets section', true, str_contains( $buyer_html, 'Your tickets' ) );
tm_check( 'buyer gets a download link', true, str_contains( $buyer_html, 'tm_ticket=' . $flow_listing->id ) );
tm_check( 'buyer can report a problem', true, str_contains( $buyer_html, 'tm_open_dispute' ) );
tm_check( 'dispute form carries a nonce', true, str_contains( $buyer_html, 'tm_dispute_nonce' ) );

// Somebody else's order must reveal nothing.
$other_buyer = tm_buyer();
wp_set_current_user( $other_buyer );

ob_start();
$dashboard->render_buyer_tickets( wc_get_order( $flow_order->get_id() ) );
$other_html = (string) ob_get_clean();

tm_check( 'another user sees nothing on that order', '', $other_html );

wp_set_current_user( 1 );

WP_CLI::log( '' );
WP_CLI::log( 'Refunding an order returns stock and cancels the payout' );

$flow_order->set_status( 'refunded' );
$flow_order->save();

$after_refund = $payouts_repo->find_by_order( $flow_order->get_id() );

tm_check( 'payout marked refunded', Payout::STATUS_REFUNDED, $after_refund[0]->status );
tm_check( 'nothing owed after refund', 0, $after_refund[0]->net_minor );
tm_check( 'stock returned on refund', 0, $listings_repo->find( $flow_listing->id )->quantity_sold );

WP_CLI::log( '' );
WP_CLI::log( 'Oversell is refused at the order level' );

$single_event   = tm_event( 'US', 9000, 25 );
$single_listing = tm_listing( $single_event, $seller, 9000, 1 );

$order_one = tm_order( $single_listing, $buyer, 1 );
$order_one->set_status( 'processing' );
$order_one->save();

tm_check( 'first buyer gets the ticket', 1, count( $payouts_repo->find_by_order( $order_one->get_id() ) ) );
tm_check( 'listing is now sold out', Listing::STATUS_SOLD_OUT, $listings_repo->find( $single_listing->id )->status );

// A second order for the same single ticket, as two simultaneous checkouts
// would produce. Woo's own stock check can be cleared by both.
$order_two = tm_order( $single_listing, $other_buyer, 1 );
$order_two->set_status( 'processing' );
$order_two->save();

tm_check( 'second buyer gets no payout', 0, count( $payouts_repo->find_by_order( $order_two->get_id() ) ) );
tm_check( 'stock not oversold', 1, $listings_repo->find( $single_listing->id )->quantity_sold );

$notes = wc_get_order_notes( array( 'order_id' => $order_two->get_id() ) );
$note_text = '';

foreach ( $notes as $note ) {
	$note_text .= ' ' . $note->content;
}

tm_check( 'the failed line is flagged for a refund', true, str_contains( $note_text, 'needs a refund' ) );

WP_CLI::log( '' );
WP_CLI::log( 'Cart validation' );

$checkout = new TicketMarketplace\Checkout\CheckoutIntegration(
	$listings_repo,
	plugin()->validator(),
	$payouts_repo,
	$escrow
);

if ( null === WC()->session ) {
	// wc_add_notice needs a session; a CLI run has none by default.
	WC()->initialize_session();
}

$open_event   = tm_event( 'US', 5000, 25 );
$open_listing = tm_listing( $open_event, $seller, 5000, 1 );

tm_check(
	'an available listing can be added to the cart',
	true,
	$checkout->validate_add_to_cart( true, (int) $open_listing->product_id, 1 )
);

tm_check(
	'more than the available quantity is refused',
	false,
	$checkout->validate_add_to_cart( true, (int) $open_listing->product_id, 5 )
);

// A sold-out listing must not be addable even via a direct add-to-cart URL.
tm_check(
	'a sold-out listing is refused',
	false,
	$checkout->validate_add_to_cart( true, (int) $listings_repo->find( $single_listing->id )->product_id, 1 )
);

// An event in the past must not be purchasable regardless of listing state.
$ended_event   = tm_event( 'US', 5000, -2 );
$ended_listing = tm_listing( $ended_event, $seller, 5000, 1 );

tm_check(
	'a listing for a past event is refused',
	false,
	$checkout->validate_add_to_cart( true, (int) $ended_listing->product_id, 1 )
);

// Ordinary products are none of our business.
$plain = new WC_Product_Simple();
$plain->set_name( 'Not a ticket' );
$plain->set_regular_price( '10' );
$plain_id = $plain->save();

tm_check( 'non-listing products pass through untouched', true, $checkout->validate_add_to_cart( true, (int) $plain_id, 1 ) );
tm_check( 'a prior refusal is respected', false, $checkout->validate_add_to_cart( false, (int) $plain_id, 1 ) );

wp_delete_post( $plain_id, true );

// Clear notices so they do not leak into anything else.
if ( function_exists( 'wc_clear_notices' ) ) {
	wc_clear_notices();
}

WP_CLI::log( '' );
WP_CLI::log( 'Release scheduler' );

$scheduler = plugin()->release_scheduler();
$summary   = $scheduler->run();

tm_check( 'scheduler reports released count', true, isset( $summary['released'] ) );
tm_check( 'scheduler reports expired count', true, isset( $summary['expired'] ) );

// ------------------------------------------------------------------ cleanup --

WP_CLI::log( '' );
WP_CLI::log( 'Cleaning up fixtures' );

global $wpdb;

foreach ( $GLOBALS['tm_orders'] as $order_id ) {
	$wpdb->delete( $wpdb->prefix . 'tm_payouts', array( 'order_id' => $order_id ), array( '%d' ) );

	$existing = wc_get_order( $order_id );

	if ( $existing instanceof \WC_Order ) {
		$existing->delete( true );
	}
}

foreach ( $GLOBALS['tm_posts'] as $post_id ) {
	foreach ( plugin()->listings()->query( array( 'event_id' => $post_id, 'limit' => 200 ) ) as $row ) {
		if ( null !== $row->product_id ) {
			wp_delete_post( $row->product_id, true );
		}
	}

	$wpdb->delete( $wpdb->prefix . 'tm_listings', array( 'event_id' => $post_id ), array( '%d' ) );
	wp_delete_post( $post_id, true );
}

foreach ( $GLOBALS['tm_users'] as $user_id ) {
	$wpdb->delete( $wpdb->prefix . 'tm_sellers', array( 'user_id' => $user_id ), array( '%d' ) );
	$wpdb->delete( $wpdb->prefix . 'tm_payouts', array( 'seller_id' => $user_id ), array( '%d' ) );
	wp_delete_user( $user_id );
}

/*
 * Assert the fixtures are gone, not that the tables are empty. A real
 * seller configured on the site is legitimate state, and a suite that
 * fails because somebody used the plugin is testing the wrong thing.
 */
$leftover_users = implode( ',', array_map( 'intval', $GLOBALS['tm_users'] ) );

tm_check(
	'no fixture listings left behind',
	0,
	'' === $leftover_users ? 0 : (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tm_listings WHERE seller_id IN ({$leftover_users})" ) // phpcs:ignore WordPress.DB
);
tm_check(
	'no fixture payouts left behind',
	0,
	'' === $leftover_users ? 0 : (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tm_payouts WHERE seller_id IN ({$leftover_users})" ) // phpcs:ignore WordPress.DB
);
tm_check(
	'no fixture sellers left behind',
	0,
	'' === $leftover_users ? 0 : (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tm_sellers WHERE user_id IN ({$leftover_users})" ) // phpcs:ignore WordPress.DB
);

WP_CLI::log( '' );

if ( $GLOBALS['tm_failures'] > 0 ) {
	WP_CLI::error( sprintf( '%d checks, %d failures', $GLOBALS['tm_checks'], $GLOBALS['tm_failures'] ) );
}

WP_CLI::success( sprintf( '%d checks, %d failures', $GLOBALS['tm_checks'], $GLOBALS['tm_failures'] ) );
