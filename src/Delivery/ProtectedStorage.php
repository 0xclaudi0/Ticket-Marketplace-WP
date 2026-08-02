<?php
/**
 * Custody of uploaded ticket files.
 *
 * Ticket files are the asset a buyer pays for, so they must never be reachable
 * except through DeliveryHandler, which checks entitlement per request. They are
 * not WooCommerce downloadables either: Woo grants access on order status alone,
 * and a ticket also requires that its listing cleared moderation.
 *
 * The default location is *outside the web root*, one directory above the
 * WordPress install. An earlier version kept files under uploads/ and relied on
 * an .htaccess deny, which was verified to fail completely: nginx ignores
 * .htaccess and web.config is IIS-only, so on an nginx host every ticket PDF
 * was downloadable by URL with no login at all. A guard file cannot be trusted
 * to protect anything; only being outside the served tree can.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Delivery;

defined( 'ABSPATH' ) || exit;

final class ProtectedStorage {

	private const DIR_OPTION      = 'tm_ticket_storage_dir';
	private const FALLBACK_OPTION = 'tm_ticket_storage_in_webroot';

	/**
	 * Create the storage directory and make it as unreachable as the host allows.
	 *
	 * @return string Absolute path, or an empty string if it could not be made.
	 */
	public static function provision(): string {
		$dir = self::directory();

		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		/*
		 * These guards only do anything on Apache, LiteSpeed and IIS. They are
		 * still written because they cost nothing and help if the fallback
		 * location is in use, but they are not what makes this safe.
		 */
		$guards = array(
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);

		foreach ( $guards as $filename => $contents ) {
			$path = $dir . '/' . $filename;

			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}

		return $dir;
	}

	/**
	 * Absolute path to the storage root.
	 *
	 * Resolution order:
	 *
	 *   1. TM_TICKET_STORAGE_DIR, if a site wants to place it explicitly.
	 *   2. A randomly-named directory one level above the WordPress root, which
	 *      on a normal install is not served by the web server.
	 *   3. Failing that (a host with no writable parent), inside uploads/ — and
	 *      the fact is recorded so an admin notice can say so.
	 *
	 * The random suffix is generated once and remembered, so the path is stable
	 * across requests but not guessable from outside.
	 */
	public static function directory(): string {
		if ( defined( 'TM_TICKET_STORAGE_DIR' ) && is_string( TM_TICKET_STORAGE_DIR ) ) {
			return untrailingslashit( TM_TICKET_STORAGE_DIR );
		}

		$name = get_option( self::DIR_OPTION, '' );

		if ( ! is_string( $name ) || '' === $name ) {
			$name = 'tm-tickets-' . wp_generate_password( 20, false, false );
			update_option( self::DIR_OPTION, $name, true );
		}

		$outside = self::outside_webroot_base();

		if ( null !== $outside ) {
			update_option( self::FALLBACK_OPTION, 0, true );

			return $outside . '/' . $name;
		}

		// Last resort. Safe on Apache and IIS, NOT safe on nginx.
		update_option( self::FALLBACK_OPTION, 1, true );

		$uploads = wp_get_upload_dir();

		return untrailingslashit( $uploads['basedir'] ) . '/' . $name;
	}

	/**
	 * Whether ticket files are sitting somewhere the web server may serve.
	 *
	 * True means the host had no writable directory above the WordPress root,
	 * so files fell back into uploads/ and are only protected by guard files
	 * that nginx ignores. A site in this state should set
	 * TM_TICKET_STORAGE_DIR to a path outside the document root.
	 */
	public static function is_web_accessible(): bool {
		if ( defined( 'TM_TICKET_STORAGE_DIR' ) ) {
			// Explicitly chosen by the site; assume they know where it points.
			return false;
		}

		return (bool) get_option( self::FALLBACK_OPTION, 0 );
	}

	/**
	 * A writable directory above the WordPress root, if one exists.
	 */
	private static function outside_webroot_base(): ?string {
		$parent = dirname( untrailingslashit( ABSPATH ) );

		if ( '' === $parent || '/' === $parent || ! is_dir( $parent ) ) {
			return null;
		}

		// Must be genuinely above the install, not the install itself.
		if ( untrailingslashit( $parent ) === untrailingslashit( ABSPATH ) ) {
			return null;
		}

		return is_writable( $parent ) ? untrailingslashit( $parent ) : null;
	}

	/**
	 * Move files from a previous storage location into the current one.
	 *
	 * Runs once, on upgrade. Without it, tickets uploaded before the location
	 * changed would resolve to nothing and buyers would lose access.
	 *
	 * @return int Number of files moved.
	 */
	public static function migrate_from_uploads(): int {
		$name = get_option( self::DIR_OPTION, '' );

		if ( ! is_string( $name ) || '' === $name ) {
			return 0;
		}

		$uploads = wp_get_upload_dir();
		$old     = untrailingslashit( $uploads['basedir'] ) . '/' . $name;
		$new     = self::directory();

		if ( $old === $new || ! is_dir( $old ) ) {
			return 0;
		}

		if ( '' === self::provision() ) {
			return 0;
		}

		$moved    = 0;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $old, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			/** @var \SplFileInfo $item */
			$relative = ltrim( str_replace( $old, '', $item->getPathname() ), '/\\' );

			if ( '' === $relative ) {
				continue;
			}

			$target = $new . '/' . $relative;

			if ( $item->isDir() ) {
				wp_mkdir_p( $target );

				continue;
			}

			// Guard files belong to the old location; the new one has its own.
			if ( in_array( $item->getFilename(), array( '.htaccess', 'web.config', 'index.php' ), true ) ) {
				continue;
			}

			if ( ! is_dir( dirname( $target ) ) ) {
				wp_mkdir_p( dirname( $target ) );
			}

			if ( @rename( $item->getPathname(), $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				++$moved;
			}
		}

		return $moved;
	}

	/**
	 * Resolve a stored relative path to an absolute one, refusing anything
	 * that escapes the storage root.
	 *
	 * @param string $relative Path as recorded on the listing row.
	 */
	public static function resolve( string $relative ): ?string {
		$relative = ltrim( $relative, '/' );

		if ( '' === $relative || str_contains( $relative, '..' ) ) {
			return null;
		}

		$root = self::directory();
		$path = $root . '/' . $relative;

		$real_root = realpath( $root );
		$real_path = realpath( $path );

		if ( false === $real_root || false === $real_path ) {
			return null;
		}

		// Guard against symlinks pointing out of the storage root.
		if ( ! str_starts_with( $real_path, $real_root . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		return $real_path;
	}
}
