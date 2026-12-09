<?php
/**
 * The CA certificate of a server with a certificate of its own authority.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Connection;

use BackupsForRestic\Exception\InvalidArgument;

defined( 'ABSPATH' ) || exit;

/**
 * The text that an administrator gives as the CA certificate of an own server, which the
 * plugin stores as ca.pem and the recovery kit prints for restic: blocks of the label
 * CERTIFICATE and nothing else (docs/02-architecture.md §13.2). openssl_x509_parse() read only
 * the first certificate of a text and skipped everything around it, so a certificate pasted
 * with its private key was taken, stored and printed in the kit with the key.
 *
 * Every line between the blocks is empty or holds only blanks. A block runs from its line
 * -----BEGIN CERTIFICATE----- to its line -----END CERTIFICATE-----, and OpenSSL reads each
 * on its own. The answers name what was found, never a part of the text.
 */
final class CaCertificate {

	/** Bytes that the text may have. */
	public const int MAX_BYTES = 65536;

	/**
	 * Certificates that the text may hold: an authority and those in between take a few, and the
	 * blocks are counted before any is read.
	 */
	public const int MAX_CERTIFICATES = 64;

	/**
	 * Checks a text that is to become the CA certificate.
	 *
	 * @param string $pem Text as given.
	 * @return list<string> The certificate blocks, each from its BEGIN line to its END line and a
	 *                      line break, every line without blanks around it or a carriage
	 *                      return: what is to be stored, which restic and OpenSSL read only
	 *                      with each BEGIN line at the start of its line.
	 * @throws InvalidArgument With the code certificate_private_key if the text names a private
	 *                         key, certificate_not_only if it holds a block of another kind or
	 *                         text outside the blocks besides certificates,
	 *                         certificate_too_many beyond MAX_CERTIFICATES blocks, and
	 *                         invalid_certificate if it is larger than MAX_BYTES, holds no
	 *                         certificate block, or has a block that does not begin, does not
	 *                         end or that OpenSSL cannot read as a certificate.
	 */
	public static function certificates( string $pem ): array {
		if ( strlen( $pem ) > self::MAX_BYTES ) {
			InvalidArgument::raise( 'The CA certificate is larger than 64 KiB.', [ 'code' => 'invalid_certificate' ] );
		}
		$blocks = self::blocks( $pem );
		if ( count( $blocks ) > self::MAX_CERTIFICATES ) {
			InvalidArgument::raise( 'The CA certificate holds more certificates than it may.', [ 'code' => 'certificate_too_many' ] );
		}
		foreach ( $blocks as $block ) {
			$certificate = @openssl_x509_read( $block ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A block that is no certificate is answered below.
			// OpenSSL keeps its errors for the next caller otherwise.
			do {
				$error = openssl_error_string();
			} while ( false !== $error );
			if ( false === $certificate ) {
				InvalidArgument::raise( 'A block of the CA certificate is no certificate.', [ 'code' => 'invalid_certificate' ] );
			}
		}
		return $blocks;
	}

	/**
	 * Whether a stored text holds certificate blocks and nothing else, which the recovery kit
	 * may print. A file stored before 2026-12-07 can hold a private key or other text after
	 * its first certificate. The certificates themselves are not read again.
	 *
	 * @param string $pem Stored text.
	 * @return bool True if the text holds certificate blocks alone.
	 */
	public static function only_certificates( string $pem ): bool {
		try {
			self::blocks( $pem );
			return true;
		} catch ( InvalidArgument ) {
			return false;
		}
	}

	/**
	 * Cuts a text into its certificate blocks.
	 *
	 * @param string $pem Text.
	 * @return list<string> The blocks, as certificates() returns them.
	 * @throws InvalidArgument With the code certificate_private_key, certificate_not_only or
	 *                         invalid_certificate, as certificates() describes.
	 */
	private static function blocks( string $pem ): array {
		// A private key is named as such wherever it stands, also in a block whose lines are
		// broken: base64 has no blank, so no certificate holds these words.
		if ( false !== stripos( $pem, 'PRIVATE KEY' ) ) {
			InvalidArgument::raise( 'The CA certificate holds a private key.', [ 'code' => 'certificate_private_key' ] );
		}
		$blocks = [];
		$block  = null;
		$other  = false;
		foreach ( explode( "\n", $pem ) as $line ) {
			$bare = trim( $line, " \t\r" );
			if ( null === $block ) {
				if ( '-----BEGIN CERTIFICATE-----' === $bare ) {
					$block = [ $bare ];
				} elseif ( '-----END CERTIFICATE-----' === $bare ) {
					InvalidArgument::raise( 'A block of the CA certificate does not begin.', [ 'code' => 'invalid_certificate' ] );
				} elseif ( '' !== $bare ) {
					// Another block, or text outside the blocks: a certificate request, a public
					// key, the attributes that openssl pkcs12 prints, or a note.
					$other = true;
				}
				continue;
			}
			if ( '-----END CERTIFICATE-----' === $bare ) {
				$block[]  = $bare;
				$blocks[] = implode( "\n", $block ) . "\n";
				$block    = null;
				continue;
			}
			if ( str_starts_with( $bare, '-----' ) ) {
				// A block that does not end before the next begins.
				InvalidArgument::raise( 'A block of the CA certificate does not end.', [ 'code' => 'invalid_certificate' ] );
			}
			$block[] = $bare;
		}
		if ( null !== $block ) {
			InvalidArgument::raise( 'A block of the CA certificate does not end.', [ 'code' => 'invalid_certificate' ] );
		}
		if ( [] === $blocks ) {
			// Nothing of it is a certificate, which says more than that it holds other things.
			InvalidArgument::raise( 'The CA certificate holds no certificate.', [ 'code' => 'invalid_certificate' ] );
		}
		if ( $other ) {
			InvalidArgument::raise( 'The CA certificate holds more than certificates.', [ 'code' => 'certificate_not_only' ] );
		}
		return $blocks;
	}
}
