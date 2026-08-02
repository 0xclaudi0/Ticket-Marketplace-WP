<?php
/**
 * Pulls a barcode out of an uploaded ticket, when it can.
 *
 * This is the weakest link in a file-handoff marketplace and it is worth being
 * honest about why. Without an integration with the original ticketing
 * platform there is no way to prove a PDF is valid or that it has not already
 * been sold to somebody else. What this class provides is narrower: a stable
 * identifier for a ticket, so the same ticket cannot be listed twice on this
 * marketplace.
 *
 * PDF text extraction is deliberately conservative. When nothing usable comes
 * out, the answer is null and the listing goes to a human, which is the correct
 * outcome — guessing would let a duplicate through under a different hash.
 *
 * Photographs and screenshots return null: decoding a QR code from an image
 * needs a real computer-vision dependency, and pretending otherwise would give
 * false confidence. Those go to manual review too.
 *
 * @package TicketMarketplace
 */

declare( strict_types=1 );

namespace TicketMarketplace\Delivery;

defined( 'ABSPATH' ) || exit;

final class BarcodeExtractor {

	/**
	 * Shortest run of characters treated as a candidate barcode.
	 *
	 * Below this, ordinary words and short numbers on a ticket (row numbers,
	 * prices, dates) start producing matches.
	 */
	private const MIN_LENGTH = 8;

	private const MAX_LENGTH = 64;

	/**
	 * Extract a barcode from a ticket file.
	 *
	 * @param string $path Absolute path to the stored file.
	 * @return string|null The barcode, or null when none could be read.
	 */
	public function extract( string $path ): ?string {
		if ( ! is_readable( $path ) ) {
			return null;
		}

		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $contents || '' === $contents ) {
			return null;
		}

		if ( $this->looks_like_pdf( $contents ) ) {
			return $this->extract_from_pdf( $contents );
		}

		// Plain text tickets are rare but trivial to support and used by tests.
		if ( $this->looks_like_text( $contents ) ) {
			return $this->best_candidate( $contents );
		}

		return null;
	}

	/**
	 * A hash of the file's bytes.
	 *
	 * A second duplicate signal, independent of whether a barcode could be
	 * read. Two uploads of byte-identical files are the same ticket, and this
	 * catches that even when extraction fails on both.
	 */
	public function file_hash( string $path ): ?string {
		if ( ! is_readable( $path ) ) {
			return null;
		}

		$hash = hash_file( 'sha256', $path );

		return is_string( $hash ) ? $hash : null;
	}

	/**
	 * Hash a barcode for storage.
	 *
	 * The raw barcode is not kept. It is the secret that admits somebody to a
	 * venue, and a marketplace database is not the place for a plaintext copy;
	 * a hash is all duplicate detection needs.
	 */
	public function hash( string $barcode ): string {
		return hash( 'sha256', 'tm_barcode|' . $barcode );
	}

	private function looks_like_pdf( string $contents ): bool {
		return str_starts_with( $contents, '%PDF-' );
	}

	private function looks_like_text( string $contents ): bool {
		return (bool) preg_match( '//u', $contents ) && ! str_contains( $contents, "\0" );
	}

	/**
	 * Recover text from a PDF's content streams.
	 *
	 * Handles the two common cases: uncompressed streams, and Flate-compressed
	 * streams, which is what most ticket generators emit. Anything else (object
	 * streams, encryption, scanned images) yields nothing and falls through to
	 * manual review.
	 */
	private function extract_from_pdf( string $contents ): ?string {
		$text = '';

		if ( preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', $contents, $matches ) ) {
			foreach ( $matches[1] as $stream ) {
				$decoded = $this->inflate( $stream );

				if ( null !== $decoded ) {
					$text .= ' ' . $this->text_from_content_stream( $decoded );
				}
			}
		}

		if ( '' === trim( $text ) ) {
			// Some generators write literal text outside a compressed stream.
			$text = $this->text_from_content_stream( $contents );
		}

		return $this->best_candidate( $text );
	}

	/**
	 * Inflate a stream if it is compressed, otherwise pass it through.
	 */
	private function inflate( string $stream ): ?string {
		if ( '' === trim( $stream ) ) {
			return null;
		}

		if ( function_exists( 'gzuncompress' ) ) {
			// Suppressed: a non-Flate stream is expected and simply means this
			// branch does not apply.
			$inflated = @gzuncompress( $stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( is_string( $inflated ) && '' !== $inflated ) {
				return $inflated;
			}
		}

		if ( function_exists( 'gzinflate' ) ) {
			$inflated = @gzinflate( $stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( is_string( $inflated ) && '' !== $inflated ) {
				return $inflated;
			}
		}

		return $stream;
	}

	/**
	 * Pull the string literals out of a PDF content stream.
	 *
	 * Text in a PDF sits inside parentheses, fed to the Tj and TJ operators.
	 * Collecting those is enough to find a printed barcode number without
	 * implementing a PDF parser.
	 */
	private function text_from_content_stream( string $stream ): string {
		if ( ! preg_match_all( '/\(((?:[^()\\\\]|\\\\.)*)\)/s', $stream, $matches ) ) {
			return '';
		}

		$parts = array();

		foreach ( $matches[1] as $literal ) {
			$parts[] = str_replace(
				array( '\\(', '\\)', '\\\\' ),
				array( '(', ')', '\\' ),
				$literal
			);
		}

		return implode( ' ', $parts );
	}

	/**
	 * Choose the most barcode-like token in a blob of text.
	 *
	 * Prefers a long digit run, which is what a printed ticket barcode almost
	 * always is, and falls back to a long alphanumeric token for platforms that
	 * use an alphanumeric reference. Where several candidates tie, the longest
	 * wins, then the lexicographically first, so the choice is deterministic:
	 * an unstable pick would hash the same ticket differently on a re-upload
	 * and defeat duplicate detection entirely.
	 */
	private function best_candidate( string $text ): ?string {
		if ( '' === trim( $text ) ) {
			return null;
		}

		$patterns = array(
			'/\b\d{' . self::MIN_LENGTH . ',' . self::MAX_LENGTH . '}\b/',
			'/\b[A-Z0-9][A-Z0-9\-]{' . ( self::MIN_LENGTH - 1 ) . ',' . self::MAX_LENGTH . '}\b/',
		);

		foreach ( $patterns as $pattern ) {
			if ( ! preg_match_all( $pattern, strtoupper( $text ), $matches ) ) {
				continue;
			}

			$candidates = array_unique( $matches[0] );

			usort(
				$candidates,
				static function ( string $a, string $b ): int {
					$by_length = strlen( $b ) <=> strlen( $a );

					return 0 !== $by_length ? $by_length : strcmp( $a, $b );
				}
			);

			$best = $candidates[0] ?? '';

			if ( '' !== $best ) {
				return $best;
			}
		}

		return null;
	}
}
