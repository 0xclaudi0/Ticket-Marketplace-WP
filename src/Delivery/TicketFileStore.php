<?php
/**
 * Accepts an uploaded ticket into protected storage.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Delivery;

defined( 'ABSPATH' ) || exit;

final class TicketFileStore {

	/**
	 * Ten megabytes. Comfortably above any real ticket, low enough that a
	 * hostile upload cannot fill the disk.
	 */
	public const MAX_BYTES = 10485760;

	/**
	 * What a ticket is allowed to be.
	 *
	 * Extension and MIME are both checked against this list, and the extension
	 * that ends up on disk comes from here rather than from the upload, so a
	 * file called invoice.pdf.php cannot land as executable.
	 *
	 * @return array<string, string> Extension => MIME type.
	 */
	public static function allowed_types(): array {
		return array(
			'pdf'  => 'application/pdf',
			'png'  => 'image/png',
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
		);
	}

	/**
	 * Move an uploaded file into protected storage.
	 *
	 * @param array<string, mixed> $file One entry from $_FILES.
	 * @return array{path: string, name: string}|\WP_Error Relative path and original filename.
	 */
	public function accept( array $file ): array|\WP_Error {
		$error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;

		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return new \WP_Error(
				'tm_no_file',
				__( 'Attach the ticket file.', 'ticket-marketplace' )
			);
		}

		if ( UPLOAD_ERR_OK !== $error ) {
			return new \WP_Error(
				'tm_upload_error',
				__( 'The file could not be uploaded. Please try again.', 'ticket-marketplace' )
			);
		}

		$tmp_name = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';

		if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			// Not a genuine upload for this request.
			return new \WP_Error(
				'tm_invalid_upload',
				__( 'The file could not be verified. Please try again.', 'ticket-marketplace' )
			);
		}

		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;

		if ( $size <= 0 || $size > self::MAX_BYTES ) {
			return new \WP_Error(
				'tm_file_too_large',
				sprintf(
					/* translators: %s: maximum file size, e.g. "10 MB". */
					__( 'Ticket files must be smaller than %s.', 'ticket-marketplace' ),
					size_format( self::MAX_BYTES )
				)
			);
		}

		$original = isset( $file['name'] ) ? sanitize_file_name( (string) $file['name'] ) : 'ticket';

		/*
		 * Trust WordPress's own sniffing rather than the browser-supplied type,
		 * which is trivially spoofed.
		 */
		$checked = wp_check_filetype_and_ext( $tmp_name, $original, self::allowed_types() );
		$ext     = is_string( $checked['ext'] ?? null ) ? (string) $checked['ext'] : '';
		$type    = is_string( $checked['type'] ?? null ) ? (string) $checked['type'] : '';

		if ( '' === $ext || '' === $type || ! isset( self::allowed_types()[ $ext ] ) ) {
			return new \WP_Error(
				'tm_unsupported_type',
				__( 'Tickets must be a PDF, PNG or JPEG.', 'ticket-marketplace' )
			);
		}

		$dir = ProtectedStorage::provision();

		if ( '' === $dir ) {
			return new \WP_Error(
				'tm_storage_unavailable',
				__( 'Ticket storage is not available. Please contact support.', 'ticket-marketplace' )
			);
		}

		/*
		 * Sharded by date so a busy marketplace does not end up with one
		 * directory holding a million files, which some filesystems handle
		 * badly.
		 */
		$relative_dir = gmdate( 'Y/m' );

		if ( ! wp_mkdir_p( $dir . '/' . $relative_dir ) ) {
			return new \WP_Error(
				'tm_storage_unavailable',
				__( 'Ticket storage is not available. Please contact support.', 'ticket-marketplace' )
			);
		}

		// Random name, extension from the allowlist. The stored name reveals
		// nothing and is never guessable.
		$relative = $relative_dir . '/' . wp_generate_password( 32, false, false ) . '.' . $ext;
		$target   = $dir . '/' . $relative;

		if ( ! move_uploaded_file( $tmp_name, $target ) ) {
			return new \WP_Error(
				'tm_move_failed',
				__( 'The file could not be saved. Please try again.', 'ticket-marketplace' )
			);
		}

		// Not executable, not group or world readable.
		chmod( $target, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.chmod_chmod

		return array(
			'path' => $relative,
			'name' => $original,
		);
	}

	/**
	 * Delete a stored ticket file.
	 */
	public function delete( string $relative ): bool {
		$path = ProtectedStorage::resolve( $relative );

		if ( null === $path ) {
			return false;
		}

		return unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}
}
