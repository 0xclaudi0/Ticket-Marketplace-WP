<?php
// Mark a user as a verified seller without going through Stripe. Local testing only.
use TicketMarketplace\Seller\Seller;
use function TicketMarketplace\plugin;

$login = $args[0] ?? '';
$user  = get_user_by( 'login', $login ) ?: get_user_by( 'email', $login );

if ( ! $user ) {
	WP_CLI::error( "No user matching '{$login}'." );
}

$seller = plugin()->sellers()->find_or_create( $user->ID );
$seller->stripe_account_id = 'acct_local_test_' . $user->ID;
$seller->payouts_enabled   = true;
$seller->charges_enabled   = true;
$seller->onboarding_state  = Seller::ONBOARDING_COMPLETE;
$seller->listing_limit     = 10;
plugin()->sellers()->save( $seller );

WP_CLI::success( "{$user->user_login} can now list tickets." );
