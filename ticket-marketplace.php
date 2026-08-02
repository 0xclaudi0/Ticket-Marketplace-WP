<?php
/**
 * Plugin Name:       Ticket Marketplace
 * Plugin URI:        https://example.com/ticket-marketplace
 * Description:       Peer-to-peer ticket resale marketplace. Fans list tickets they cannot use; buyers purchase them with funds held until after the event.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Ticket Marketplace
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ticket-marketplace
 * Domain Path:       /languages
 *
 * WC requires at least: 8.0
 * WC tested up to:      10.9
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.1.0';
const PLUGIN_FILE = __FILE__;
const PLUGIN_DIR  = __DIR__;

require_once __DIR__ . '/src/Support/Autoloader.php';

Support\Autoloader::register( __NAMESPACE__, __DIR__ . '/src' );

/**
 * Shared plugin instance.
 */
function plugin(): Plugin {
	static $plugin = null;

	if ( null === $plugin ) {
		$plugin = new Plugin();
	}

	return $plugin;
}

register_activation_hook( __FILE__, array( Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Installer::class, 'deactivate' ) );

plugin()->boot();
