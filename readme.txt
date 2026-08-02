=== Ticket Marketplace ===
Contributors: 0xclaudi0
Tags: tickets, marketplace, resale, escrow, woocommerce
Requires at least: 6.4
Tested up to: 7.0
Stable tag: 0.1.0
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fan-to-fan ticket resale on WooCommerce. Sellers are paid after the event, with per-market price caps enforced at listing and checkout.

== Description ==

Ticket Marketplace turns a WooCommerce store into a peer-to-peer ticket resale platform. Fans list tickets they cannot use, other fans buy them, and the platform takes a commission and protects both sides.

It is not a primary ticketing plugin. It does not sell tickets to your own events — it lets other people resell tickets they already hold.

= How the money works =

The buyer's payment lands in the platform's Stripe balance at checkout, and the seller is not paid until the day after the event ends. That delay is the whole buyer-protection model: an invalid ticket reveals itself at the door, while the money is still with the platform. A refund before release costs only the processing fee.

Payouts use Stripe Connect separate charges and transfers, with the transfer created by a daily job rather than at checkout. Sellers onboard through Stripe Connect Express, which performs identity verification.

= Compliance =

Ticket resale law varies sharply by country and is changing quickly. This plugin resolves rules against the country the **event** takes place in, not the seller's or the buyer's, because a London show is governed by UK law whoever sells the ticket.

Rules ship for the UK, Ireland, Netherlands, Belgium, Australia and the US. Belgium is blocked outright. Any country not in the table defaults to a face-value cap rather than free pricing, on the basis that the safe failure mode for an unresearched market is a cap.

Enforcement happens at four points — listing creation, listing edit, moderator approval, and again at checkout — because a festival listing can sit live for months while the rules change underneath it.

Sellers who pass the DAC7 thresholds (30 transactions or EUR 2,000 in a calendar year) are tracked from the first sale, prompted for a tax identification number, and exportable as CSV.

= Trust and safety =

* Every listing is reviewed by a human before it goes on sale. No purchasable product exists until approval, so an unreviewed ticket cannot be bought even through a direct add-to-cart URL.
* Duplicate detection on both an extracted barcode hash and a file-content hash, so the same ticket cannot be listed twice.
* Ticket files are stored outside the web root and served only through a signed, expiring URL that checks payment, ownership and moderation state per request.
* Buyers can raise a dispute up to 48 hours after the event, which freezes the payout before it is sent.

= What this plugin cannot do =

Worth being direct about the limit. Platforms such as TicketSwap and Tixel are trusted because a sold ticket's original barcode is invalidated and a fresh one issued, which requires an integration with whoever sold the ticket first. Those APIs are restricted to approved partners.

This plugin does file handoff instead. There is no cryptographic guarantee that a seller has not kept a copy. Moderation, duplicate detection, seller identity verification and post-event payouts are compensating controls, not an equivalent. The payout layer sits behind an interface so a real barcode-reissue integration can be added later without rewriting the escrow logic.

== Installation ==

1. Install and activate WooCommerce.
2. Upload the plugin to `/wp-content/plugins/` and activate it.
3. Add your Stripe secret key to `wp-config.php`:
   `define( 'TM_STRIPE_SECRET_KEY', 'sk_live_...' );`
4. Set your commission rate under **Ticket Marketplace → Settings**.
5. Create events under **Ticket Marketplace → Add Event**, each with a country, a date, and at least one face-value tier. Sellers can only list against events you create.

Activation creates three database tables, provisions protected ticket storage outside the web root, adds the moderation and payout capabilities to administrators, and schedules the daily payout release job.

Before taking real money, declare the business model to Stripe. Ticket resale is a restricted-but-allowed category, so expect a rolling reserve and disclose it during onboarding rather than being shut off after launch.

== Frequently Asked Questions ==

= Does this sell tickets to my own events? =

No. This is a secondary marketplace: it lets other people resell tickets they already hold. For primary ticketing, use a plugin built for that and run this alongside it.

= When do sellers get paid? =

The day after the event ends. Funds stay in the platform's Stripe balance until then, which is what makes buyer protection affordable.

= Can I let sellers charge whatever they like? =

Only where the law allows it. The compliance engine caps resale at face value by default and only lifts the cap for markets configured to allow it, such as the US. Both the rule table and individual resolved markets are filterable.

= What happens if a ticket does not work at the venue? =

The buyer raises a dispute from their order page, which freezes the payout. An operator then either refunds the buyer or rejects the dispute. Because the money has not left the platform, a refund costs only the processing fee.

= How are duplicate listings prevented? =

Two independent signals. A barcode is extracted from the uploaded file and hashed, with a unique database index preventing the same barcode being listed twice for one event. Where a barcode cannot be read, a hash of the file contents catches an identical re-upload. Files that fail extraction are flagged for the reviewer rather than silently accepted.

= Is a seller's identity verified? =

Yes, by Stripe Connect Express during payout onboarding. A seller who cannot be paid cannot list, which is checked before a listing goes live rather than at payout time.

= Where are ticket files stored? =

Outside the web root by default, in a randomly named directory above the WordPress install, with restrictive file permissions. An earlier version relied on an `.htaccess` deny inside the uploads folder; testing over HTTP showed nginx ignores that entirely, so nothing but being outside the served tree is trusted. Override the location with `TM_TICKET_STORAGE_DIR`.

= Does it work with High-Performance Order Storage? =

Yes. The plugin declares HPOS compatibility and queries orders through the WooCommerce CRUD layer rather than postmeta.

== Changelog ==

= 0.1.0 =
* Initial release.
* Event catalogue with per-event face-value tiers.
* Listings with oversell protection enforced by a conditional database update rather than WooCommerce stock alone.
* Per-market compliance engine with price caps, seat-disclosure requirements, per-event listing limits and blocked markets.
* Admin-configurable commission in basis points, with per-seller and per-event overrides, frozen onto each sale at the moment it happens.
* Escrow that holds funds until the day after the event, with retry handling and a stable idempotency key.
* Disputes that freeze payouts before release.
* Moderation queue with barcode and file-hash duplicate detection.
* Ticket delivery through signed, expiring URLs with per-request entitlement checks.
* Seller dashboard, buyer ticket access, event search and geoblocking.
* DAC7 seller counters, tax ID collection and CSV export.
* WP-CLI commands for releasing payouts, inspecting the ledger and moderating listings.

== Upgrade Notice ==

= 0.1.0 =
First release. Declare your business model to Stripe before processing live payments, and review the market rule table against the countries you intend to operate in.
