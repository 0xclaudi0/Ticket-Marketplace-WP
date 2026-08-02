<?php
/**
 * Standalone checks for the parts of the plugin that are pure logic.
 *
 * The compliance engine and the money parser are where a mistake costs real
 * money or breaches a statutory cap, and neither needs WordPress to run. This
 * script stubs the few WordPress functions they touch so the logic can be
 * verified with `php tests/logic-check.php` before a WordPress install exists.
 *
 * The integration surface (repositories, product mirroring, Stripe) is covered
 * by the PHPUnit suite against the WordPress test framework instead.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

/**
 * @param string $tag   Filter name.
 * @param mixed  $value Value being filtered.
 * @return mixed
 */
function apply_filters( string $tag, $value ) { // phpcs:ignore
	return $value;
}

/**
 * @param string $text Text to translate.
 */
function __( string $text ): string { // phpcs:ignore
	return $text;
}

require __DIR__ . '/../src/Support/Autoloader.php';

TicketMarketplace\Support\Autoloader::register( 'TicketMarketplace', __DIR__ . '/../src' );

use TicketMarketplace\Compliance\RuleEngine;
use TicketMarketplace\Event\Sanitizer;

$failures = 0;
$checks   = 0;

/**
 * @param mixed $expected Expected value.
 * @param mixed $actual   Actual value.
 */
function check( string $label, $expected, $actual ): void {
	global $failures, $checks;

	++$checks;

	if ( $expected === $actual ) {
		printf( "  ok    %s\n", $label );

		return;
	}

	++$failures;
	printf(
		"  FAIL  %s\n          expected: %s\n          actual:   %s\n",
		$label,
		var_export( $expected, true ),
		var_export( $actual, true )
	);
}

echo "Money parsing\n";
check( 'plain decimal', 4500, Sanitizer::money_to_minor( '45.00' ) );
check( 'comma decimal separator', 1250, Sanitizer::money_to_minor( '12,50' ) );
check( 'integer input', 4500, Sanitizer::money_to_minor( 45 ) );
check( 'european thousands and decimal', 123450, Sanitizer::money_to_minor( '1.234,50' ) );
check( 'anglo thousands and decimal', 123450, Sanitizer::money_to_minor( '1,234.50' ) );
check( 'whitespace tolerated', 999, Sanitizer::money_to_minor( ' 9.99 ' ) );
check( 'rounds to nearest minor unit', 1000, Sanitizer::money_to_minor( '9.999' ) );
check( 'zero is a value, not a failure', 0, Sanitizer::money_to_minor( '0' ) );
check( 'empty is unparseable', null, Sanitizer::money_to_minor( '' ) );
check( 'garbage is unparseable', null, Sanitizer::money_to_minor( 'free' ) );
check( 'negative rejected', null, Sanitizer::money_to_minor( '-5.00' ) );

echo "\nCountry and currency codes\n";
check( 'country uppercased', 'GB', Sanitizer::country( 'gb' ) );
check( 'country strips punctuation', 'NL', Sanitizer::country( 'n-l' ) );
check( 'three letters rejected as country', '', Sanitizer::country( 'GBR' ) );
check( 'currency uppercased', 'EUR', Sanitizer::currency( 'eur' ) );
check( 'two letters rejected as currency', '', Sanitizer::currency( 'EU' ) );

echo "\nDatetime normalisation\n";
check( 'ISO datetime to UTC string', '2026-08-01 20:00:00', Sanitizer::datetime( '2026-08-01 20:00:00' ) );
check( 'unparseable datetime', '', Sanitizer::datetime( 'next tuesday-ish' ) );
check( 'empty datetime', '', Sanitizer::datetime( '' ) );

echo "\nMarket rules\n";
$engine = new RuleEngine();

$be = $engine->rules_for( 'BE' );
check( 'Belgium blocked', false, $be->resale_allowed );

$gb = $engine->rules_for( 'GB' );
check( 'UK allowed', true, $gb->resale_allowed );
check( 'UK capped at face value', 1.0, $gb->max_price_multiplier );
check( 'UK requires seat disclosure', true, $gb->require_seat_disclosure );
check( 'UK listing ceiling', 4, $gb->max_listings_per_seller_event );

$us = $engine->rules_for( 'US' );
check( 'US uncapped', null, $us->max_price_multiplier );
check( 'US has no ceiling', null, $us->price_ceiling_minor( 5000 ) );

$au = $engine->rules_for( 'AU' );
check( 'Australia allows 110 percent', 5500, $au->price_ceiling_minor( 5000 ) );

echo "\nPrice ceilings\n";
check( 'face value cap on 45.00', 4500, $gb->price_ceiling_minor( 4500 ) );
check( 'fractional result truncated downward', 5501, $au->price_ceiling_minor( 5001 ) );

/*
 * The property that matters: a ceiling must never come out above the true
 * statutory maximum, because a cent over a cap is a breach. Float
 * multiplication can land either side of the exact product, so this sweeps a
 * range of face values and asserts the result is never greater than the true
 * value. Landing a cent low is acceptable; landing a cent high is not.
 */
$overshoot = null;

foreach ( range( 1, 2000 ) as $face_value ) {
	$ceiling = $au->price_ceiling_minor( $face_value );
	$true_max = ( $face_value * 11 ) / 10; // 1.1x computed without binary fractions.

	if ( null !== $ceiling && $ceiling > $true_max ) {
		$overshoot = sprintf( 'face %d gave %d, true max %.2f', $face_value, $ceiling, $true_max );
		break;
	}
}

check( 'ceiling never exceeds the true cap across 2000 face values', null, $overshoot );

echo "\nUnknown markets fall back safely\n";
$unknown = $engine->rules_for( 'ZZ' );
check( 'unknown market still allowed', true, $unknown->resale_allowed );
check( 'unknown market capped at face value', 1.0, $unknown->max_price_multiplier );
check( 'unknown market keeps its own code', 'ZZ', $unknown->country );

$empty = $engine->rules_for( '' );
check( 'empty country falls back to default key', '*', $empty->country );
check( 'empty country capped', 1.0, $empty->max_price_multiplier );

echo "\nBlocked country list\n";
check( 'Belgium listed as blocked', array( 'BE' ), $engine->blocked_countries() );

/*
 * $wpdb applies the format array positionally against $data, so a format list
 * built in canonical column order silently misaligns whenever a caller appends
 * keys out of order. That is how stripe_account_id ended up formatted as %d and
 * written as 0. These checks assert the formats follow $data's key order.
 */
echo "\nDatabase format alignment\n";

/**
 * @param object               $repository Repository under test.
 * @param array<string, mixed> $data       Column => value in caller order.
 * @return string[]
 */
function formats_for( object $repository, array $data ): array {
	$method = new ReflectionMethod( $repository, 'formats_for' );
	$method->setAccessible( true );

	return $method->invoke( $repository, $data );
}

$sellers = new TicketMarketplace\Seller\SellerRepository();

// The insert path appends user_id and the timestamps after to_row()'s keys.
$seller_insert = array(
	'stripe_account_id' => 'acct_123',
	'onboarding_state'  => 'complete',
	'payouts_enabled'   => 1,
	'user_id'           => 7,
	'created_at'        => '2026-07-29 00:00:00',
);

check(
	'seller insert formats follow data order',
	array( '%s', '%s', '%d', '%d', '%s' ),
	formats_for( $sellers, $seller_insert )
);

$listings = new TicketMarketplace\Listing\ListingRepository();

check(
	'listing formats follow data order',
	array( '%d', '%s', '%d', '%s' ),
	formats_for(
		$listings,
		array(
			'ask_price_minor' => 4500,
			'status'          => 'active',
			'event_id'        => 12,
			'barcode_hash'    => 'abc',
		)
	)
);

check(
	'unknown column falls back to string format',
	array( '%s' ),
	formats_for( $listings, array( 'not_a_column' => 'x' ) )
);

echo "\nCommission rates\n";

$rate = TicketMarketplace\Commission\CommissionRate::create( 1000 );
check( '10% is 1000 basis points', 10.0, $rate->percentage() );
check( 'rate above 100% is clamped', 10000, TicketMarketplace\Commission\CommissionRate::create( 15000 )->basis_points );
check( 'negative rate clamped to zero', 0, TicketMarketplace\Commission\CommissionRate::create( -500 )->basis_points );
check( 'negative fixed fee clamped to zero', 0, TicketMarketplace\Commission\CommissionRate::create( 1000, -100 )->fixed_minor );
check( 'zero rate detected', true, TicketMarketplace\Commission\CommissionRate::create( 0 )->is_zero() );
check( 'fixed-only rate is not zero', false, TicketMarketplace\Commission\CommissionRate::create( 0, 50 )->is_zero() );
check( 'describe trims trailing zeros', '8.25%', TicketMarketplace\Commission\CommissionRate::create( 825 )->describe() );
check( 'describe on whole percent', '10%', TicketMarketplace\Commission\CommissionRate::create( 1000 )->describe() );

echo "\nCommission splits\n";

/*
 * CommissionPolicy needs a SellerRepository only for override lookups, which
 * apply() never touches. get_option is stubbed below for default_rate().
 */
$policy = new TicketMarketplace\Commission\CommissionPolicy( $sellers );

$split = $policy->apply( 5000, TicketMarketplace\Commission\CommissionRate::create( 1000 ) );
check( '10% of 50.00 is 5.00', 500, $split->commission_minor );
check( 'seller nets 45.00', 4500, $split->net_minor );
check( 'split balances', true, $split->balances() );

$with_fixed = $policy->apply( 5000, TicketMarketplace\Commission\CommissionRate::create( 1000, 99 ) );
check( 'percentage plus fixed fee', 599, $with_fixed->commission_minor );
check( 'net after fixed fee', 4401, $with_fixed->net_minor );
check( 'split with fixed fee balances', true, $with_fixed->balances() );

$zero = $policy->apply( 5000, TicketMarketplace\Commission\CommissionRate::create( 0 ) );
check( 'zero commission takes nothing', 0, $zero->commission_minor );
check( 'zero commission pays out in full', 5000, $zero->net_minor );

/*
 * A fixed fee larger than the sale would otherwise produce a negative transfer,
 * which Stripe rejects and which would wedge the order.
 */
$oversized = $policy->apply( 200, TicketMarketplace\Commission\CommissionRate::create( 1000, 5000 ) );
check( 'fee capped at the sale amount', 200, $oversized->commission_minor );
check( 'net never goes negative', 0, $oversized->net_minor );
check( 'capped split still balances', true, $oversized->balances() );

check( 'zero-value sale is safe', 0, $policy->apply( 0, $rate )->commission_minor );
check( 'negative gross treated as zero', 0, $policy->apply( -500, $rate )->gross_minor );

/*
 * The invariant the payout depends on: commission + net must equal gross for
 * every amount and every rate. Independently rounding both halves is how a
 * marketplace ends up a cent short on each transfer.
 */
$unbalanced = null;

foreach ( array( 0, 1, 7, 99, 100, 333, 4999, 5000, 123456 ) as $gross ) {
	foreach ( array( 0, 1, 250, 825, 1000, 3333, 10000 ) as $bp ) {
		foreach ( array( 0, 1, 99 ) as $fixed ) {
			$candidate = $policy->apply(
				$gross,
				TicketMarketplace\Commission\CommissionRate::create( $bp, $fixed )
			);

			if ( ! $candidate->balances() || $candidate->net_minor < 0 || $candidate->commission_minor < 0 ) {
				$unbalanced = sprintf( 'gross %d, bp %d, fixed %d', $gross, $bp, $fixed );
				break 3;
			}
		}
	}
}

check( 'every split balances with no negative side', null, $unbalanced );

printf( "\n%d checks, %d failures\n", $checks, $failures );

exit( $failures > 0 ? 1 : 0 );
