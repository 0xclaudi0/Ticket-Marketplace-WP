<?php
/**
 * Plugin bootstrap and service wiring.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace;

use TicketMarketplace\Admin\Dac7Report;
use TicketMarketplace\Admin\ModerationQueue;
use TicketMarketplace\Admin\PayoutsScreen;
use TicketMarketplace\Admin\SellerCommissionField;
use TicketMarketplace\Admin\SettingsPage;
use TicketMarketplace\Checkout\CheckoutIntegration;
use TicketMarketplace\Commission\CommissionPolicy;
use TicketMarketplace\Compliance\ListingValidator;
use TicketMarketplace\Compliance\RuleEngine;
use TicketMarketplace\Delivery\BarcodeExtractor;
use TicketMarketplace\Delivery\DeliveryHandler;
use TicketMarketplace\Delivery\ProtectedStorage;
use TicketMarketplace\Delivery\TicketFileStore;
use TicketMarketplace\Escrow\EscrowManager;
use TicketMarketplace\Escrow\PayoutRepository;
use TicketMarketplace\Escrow\ReleaseScheduler;
use TicketMarketplace\Event\EventMetaBox;
use TicketMarketplace\Event\EventPostType;
use TicketMarketplace\Frontend\EventListings;
use TicketMarketplace\Listing\ListingRepository;
use TicketMarketplace\Listing\ListingService;
use TicketMarketplace\Listing\ProductMirror;
use TicketMarketplace\Notifications\Notifier;
use TicketMarketplace\Seller\ConnectOnboarding;
use TicketMarketplace\Seller\SellerDashboard;
use TicketMarketplace\Seller\SellerRepository;
use TicketMarketplace\Stripe\PayoutGateway;
use TicketMarketplace\Stripe\StripeClient;
use TicketMarketplace\Support\CliCommands;
use TicketMarketplace\Support\Migrator;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private ?ListingRepository $listings        = null;
	private ?SellerRepository $sellers          = null;
	private ?PayoutRepository $payouts          = null;
	private ?RuleEngine $rules                  = null;
	private ?PayoutGateway $gateway             = null;
	private ?ListingValidator $validator        = null;
	private ?ProductMirror $product_mirror      = null;
	private ?CommissionPolicy $commission       = null;
	private ?EscrowManager $escrow              = null;
	private ?ListingService $listing_service    = null;
	private ?DeliveryHandler $delivery          = null;
	private ?ReleaseScheduler $scheduler        = null;
	private ?TicketFileStore $files             = null;
	private ?BarcodeExtractor $barcodes         = null;

	/**
	 * Register everything the plugin needs at runtime.
	 */
	public function boot(): void {
		add_action( 'plugins_loaded', array( $this, 'on_plugins_loaded' ) );
		add_action( 'before_woocommerce_init', array( $this, 'declare_woocommerce_compatibility' ) );
	}

	/**
	 * WooCommerce is a hard dependency: without it there is no checkout, no
	 * order state machine, and nothing to mirror listings onto.
	 */
	public function on_plugins_loaded(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'render_missing_woocommerce_notice' ) );

			return;
		}

		Migrator::maybe_upgrade();

		( new EventPostType() )->register();
		( new EventMetaBox() )->register();
		$this->product_mirror()->register();
		$this->connect_onboarding()->register();
		$this->delivery()->register();
		$this->release_scheduler()->register();

		( new CheckoutIntegration(
			$this->listings(),
			$this->validator(),
			$this->payouts(),
			$this->escrow()
		) )->register();

		( new SettingsPage( $this->commission() ) )->register();
		( new SellerCommissionField( $this->sellers(), $this->commission() ) )->register();
		( new ModerationQueue( $this->listings(), $this->listing_service(), $this->delivery() ) )->register();
		( new PayoutsScreen( $this->payouts(), $this->escrow() ) )->register();
		( new Dac7Report( $this->sellers() ) )->register();

		( new SellerDashboard(
			$this->listings(),
			$this->listing_service(),
			$this->sellers(),
			$this->payouts(),
			$this->connect_onboarding(),
			$this->delivery()
		) )->register();

		( new EventListings( $this->listings() ) )->register();
		( new Notifier() )->register();

		CliCommands::register();

		add_action( 'admin_notices', array( $this, 'render_storage_warning' ) );
	}

	/**
	 * Warn when ticket files ended up somewhere the web server may serve them.
	 *
	 * Only happens on hosts with no writable directory above the WordPress
	 * root. The guard files written alongside them are ignored by nginx, so on
	 * such a host every uploaded ticket is one URL away from being public.
	 */
	public function render_storage_warning(): void {
		if ( ! current_user_can( 'manage_options' ) || ! ProtectedStorage::is_web_accessible() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p><p><code>%s</code></p></div>',
			esc_html__( 'Ticket Marketplace: ticket files are stored inside the web root.', 'ticket-marketplace' ),
			esc_html__(
				'No writable directory was found above your WordPress install, so tickets fell back into the uploads folder. On nginx they may be downloadable by direct URL. Define TM_TICKET_STORAGE_DIR in wp-config.php to point at a directory outside your document root.',
				'ticket-marketplace'
			),
			"define( 'TM_TICKET_STORAGE_DIR', '/path/outside/webroot/tickets' );"
		);
	}

	/**
	 * Opt in to High-Performance Order Storage. Our escrow queries go through
	 * wc_get_orders() rather than raw postmeta, so HPOS is safe here.
	 */
	public function declare_woocommerce_compatibility(): void {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			PLUGIN_FILE,
			true
		);
	}

	public function render_missing_woocommerce_notice(): void {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__(
				'Ticket Marketplace requires WooCommerce to be installed and active.',
				'ticket-marketplace'
			)
		);
	}

	public function listings(): ListingRepository {
		return $this->listings ??= new ListingRepository();
	}

	public function sellers(): SellerRepository {
		return $this->sellers ??= new SellerRepository();
	}

	public function payouts(): PayoutRepository {
		return $this->payouts ??= new PayoutRepository();
	}

	public function rules(): RuleEngine {
		return $this->rules ??= new RuleEngine();
	}

	/**
	 * The payout gateway.
	 *
	 * Filterable so tests, and any future non-Stripe provider, can substitute
	 * an implementation without the escrow code knowing.
	 */
	public function gateway(): PayoutGateway {
		if ( null === $this->gateway ) {
			/**
			 * Replace the payout gateway.
			 *
			 * @param PayoutGateway $gateway Default Stripe-backed gateway.
			 */
			$this->gateway = apply_filters( 'tm_payout_gateway', StripeClient::from_settings() );
		}

		return $this->gateway;
	}

	/**
	 * Swap the gateway at runtime. Intended for tests.
	 */
	public function set_gateway( PayoutGateway $gateway ): void {
		$this->gateway = $gateway;

		/*
		 * Both of these must go, not just the escrow manager. The scheduler is
		 * memoised during boot and holds its own reference to an EscrowManager,
		 * so clearing only $escrow left the cron — the one consumer that
		 * actually sends money — still pointing at the previous gateway.
		 */
		$this->escrow    = null;
		$this->scheduler = null;
	}

	public function stripe(): PayoutGateway {
		return $this->gateway();
	}

	public function validator(): ListingValidator {
		return $this->validator ??= new ListingValidator(
			$this->rules(),
			$this->listings(),
			$this->sellers()
		);
	}

	public function commission(): CommissionPolicy {
		return $this->commission ??= new CommissionPolicy( $this->sellers() );
	}

	public function product_mirror(): ProductMirror {
		return $this->product_mirror ??= new ProductMirror( $this->listings() );
	}

	public function files(): TicketFileStore {
		return $this->files ??= new TicketFileStore();
	}

	public function barcodes(): BarcodeExtractor {
		return $this->barcodes ??= new BarcodeExtractor();
	}

	public function escrow(): EscrowManager {
		return $this->escrow ??= new EscrowManager(
			$this->payouts(),
			$this->listings(),
			$this->sellers(),
			$this->commission(),
			$this->gateway()
		);
	}

	public function listing_service(): ListingService {
		return $this->listing_service ??= new ListingService(
			$this->listings(),
			$this->validator(),
			$this->product_mirror(),
			$this->files(),
			$this->barcodes()
		);
	}

	public function delivery(): DeliveryHandler {
		return $this->delivery ??= new DeliveryHandler( $this->listings(), $this->payouts() );
	}

	public function release_scheduler(): ReleaseScheduler {
		return $this->scheduler ??= new ReleaseScheduler( $this->escrow(), $this->listing_service() );
	}

	public function connect_onboarding(): ConnectOnboarding {
		$gateway = $this->gateway();

		// Onboarding needs the concrete Stripe client, not just the transfer
		// capability. With a substituted gateway there is nothing to onboard to.
		return new ConnectOnboarding(
			$this->sellers(),
			$gateway instanceof StripeClient ? $gateway : StripeClient::from_settings()
		);
	}
}
