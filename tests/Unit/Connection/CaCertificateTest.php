<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Connection;

use BackupsForRestic\Connection\CaCertificate;
use BackupsForRestic\Exception\InvalidArgument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The CA certificate of an own server: blocks of certificates and nothing else, each read by
 * OpenSSL, and refusals that name what the text holds without repeating it.
 */
final class CaCertificateTest extends TestCase {

	/**
	 * A self-signed certificate and its private key, made once.
	 *
	 * @var array{string, string}|null
	 */
	private static ?array $pair = null;

	/**
	 * A small certificate of an authority and its private key, in PEM form.
	 *
	 * @return array{string, string} Certificate and key.
	 */
	private static function pair(): array {
		if ( null === self::$pair ) {
			$key = openssl_pkey_new(
				[
					'private_key_type' => OPENSSL_KEYTYPE_EC,
					'curve_name'       => 'prime256v1',
				]
			);
			self::assertNotFalse( $key );
			$request = openssl_csr_new( [ 'commonName' => 'Backup CA' ], $key );
			self::assertNotFalse( $request );
			$signed = openssl_csr_sign( $request, null, $key, 30 );
			self::assertNotFalse( $signed );
			self::assertTrue( openssl_x509_export( $signed, $certificate ) );
			self::assertTrue( openssl_pkey_export( $key, $private ) );
			self::$pair = [ (string) $certificate, (string) $private ];
		}
		return self::$pair;
	}

	private static function certificate(): string {
		return self::pair()[0];
	}

	private static function key(): string {
		return self::pair()[1];
	}

	/**
	 * Texts that are taken, as closures since the certificate is made when the test runs, and
	 * how many certificates each holds.
	 *
	 * @return iterable<string, array{\Closure(): string, int}>
	 */
	public static function accepted(): iterable {
		yield 'one certificate' => [ static fn (): string => self::certificate(), 1 ];
		yield 'two with blank lines and blanks around them' => [ static fn (): string => "\n  \n" . self::certificate() . " \t\n\n" . self::certificate() . "\n\n", 2 ];
		yield 'line ends with a carriage return' => [ static fn (): string => str_replace( "\n", "\r\n", self::certificate() . self::certificate() ), 2 ];
		yield 'indented lines' => [ static fn (): string => preg_replace( '/^/m', '    ', self::certificate() ) ?? '', 1 ];
		yield 'no line break at the end' => [ static fn (): string => rtrim( self::certificate() ), 1 ];
		yield 'as many certificates as allowed' => [ static fn (): string => str_repeat( self::certificate(), CaCertificate::MAX_CERTIFICATES ), CaCertificate::MAX_CERTIFICATES ];
		yield 'as many bytes as allowed' => [ static fn (): string => str_pad( self::certificate(), CaCertificate::MAX_BYTES, "\n" ), 1 ];
	}

	/**
	 * @param \Closure(): string $text
	 */
	#[DataProvider( 'accepted' )]
	public function test_certificate_blocks_are_taken_each_on_its_own_and_without_blanks( \Closure $text, int $count ): void {
		$blocks = CaCertificate::certificates( $text() );
		self::assertCount( $count, $blocks );
		$canonical = self::certificate();
		foreach ( $blocks as $block ) {
			self::assertSame( $canonical, $block, 'Each block from its BEGIN line to its END line, without blanks or carriage returns.' );
			self::assertNotFalse( openssl_x509_read( $block ) );
		}
		self::assertTrue( CaCertificate::only_certificates( $text() ) );
	}

	/**
	 * Texts that are refused, and the code of the refusal.
	 *
	 * @return iterable<string, array{\Closure(): string, string}>
	 */
	public static function refused(): iterable {
		$block = static fn ( string $label, string $body = 'MIIBAAAA' ): string => '-----BEGIN ' . $label . "-----\n" . $body . "\n-----END " . $label . "-----\n";
		yield 'a certificate and its private key' => [ static fn (): string => self::certificate() . self::key(), 'certificate_private_key' ];
		yield 'the private key before the certificate' => [ static fn (): string => self::key() . "\n" . self::certificate(), 'certificate_private_key' ];
		yield 'an RSA key' => [ static fn (): string => self::certificate() . $block( 'RSA PRIVATE KEY' ), 'certificate_private_key' ];
		yield 'an encrypted key' => [ static fn (): string => self::certificate() . $block( 'ENCRYPTED PRIVATE KEY' ), 'certificate_private_key' ];
		yield 'an OpenSSH key' => [ static fn (): string => self::certificate() . $block( 'OPENSSH PRIVATE KEY' ), 'certificate_private_key' ];
		yield 'a key whose lines lost a dash' => [ static fn (): string => self::certificate() . "-----BEGIN PRIVATE KEY----\nMIIB\n-----END PRIVATE KEY----\n", 'certificate_private_key' ];
		yield 'a key inside a certificate block' => [ static fn (): string => "-----BEGIN CERTIFICATE-----\n" . self::key() . "-----END CERTIFICATE-----\n", 'certificate_private_key' ];
		yield 'a certificate request' => [ static fn (): string => self::certificate() . $block( 'CERTIFICATE REQUEST' ), 'certificate_not_only' ];
		yield 'a public key' => [ static fn (): string => self::certificate() . $block( 'PUBLIC KEY' ), 'certificate_not_only' ];
		yield 'a trusted certificate of OpenSSL, which restic does not read' => [ static fn (): string => self::certificate() . $block( 'TRUSTED CERTIFICATE' ), 'certificate_not_only' ];
		yield 'the attributes that openssl pkcs12 prints' => [ static fn (): string => "Bag Attributes\n    friendlyName: Backup CA\nsubject=CN = Backup CA\nissuer=CN = Backup CA\n" . self::certificate(), 'certificate_not_only' ];
		yield 'a note after the certificate' => [ static fn (): string => self::certificate() . "Valid until next year\n", 'certificate_not_only' ];
		yield 'a path that OpenSSL would open' => [ static fn (): string => "file:///etc/ssl/certs/ca-certificates.crt\n" . self::certificate(), 'certificate_not_only' ];
		yield 'a block that does not end' => [ static fn (): string => substr( self::certificate(), 0, -strlen( "-----END CERTIFICATE-----\n" ) ), 'invalid_certificate' ];
		// Not only the one block a text holds: the certificate before it would otherwise be taken alone.
		yield 'a certificate and a block that does not end' => [ static fn (): string => self::certificate() . "-----BEGIN CERTIFICATE-----\nMIIB\n", 'invalid_certificate' ];
		yield 'a block that begins inside another' => [ static fn (): string => "-----BEGIN CERTIFICATE-----\n" . self::certificate(), 'invalid_certificate' ];
		yield 'a block that does not begin' => [ static fn (): string => "-----END CERTIFICATE-----\n" . self::certificate(), 'invalid_certificate' ];
		yield 'a public key alone' => [ static fn (): string => $block( 'PUBLIC KEY' ), 'invalid_certificate' ];
		yield 'a sentence alone' => [ static fn (): string => 'not a certificate', 'invalid_certificate' ];
		yield 'no block at all' => [ static fn (): string => "\n \t\n", 'invalid_certificate' ];
		yield 'nothing' => [ static fn (): string => '', 'invalid_certificate' ];
		yield 'a block that is no certificate' => [ static fn (): string => $block( 'CERTIFICATE' ), 'invalid_certificate' ];
		yield 'a certificate and a block that is none' => [ static fn (): string => self::certificate() . $block( 'CERTIFICATE', base64_encode( random_bytes( 300 ) ) ), 'invalid_certificate' ];
		yield 'one certificate more than allowed' => [ static fn (): string => str_repeat( self::certificate(), CaCertificate::MAX_CERTIFICATES + 1 ), 'certificate_too_many' ];
		yield 'one byte more than allowed' => [ static fn (): string => str_pad( self::certificate(), CaCertificate::MAX_BYTES + 1, "\n" ), 'invalid_certificate' ];
	}

	/**
	 * @param \Closure(): string $text
	 */
	#[DataProvider( 'refused' )]
	public function test_a_text_with_anything_but_certificates_is_refused_by_what_it_holds_without_repeating_it( \Closure $text, string $code ): void {
		$given = $text();
		// Making the certificate can leave errors of OpenSSL behind; those of the check must not stay.
		do {
			$error = openssl_error_string();
		} while ( false !== $error );
		try {
			CaCertificate::certificates( $given );
			self::fail( 'Expected a refusal.' );
		} catch ( InvalidArgument $e ) {
			self::assertSame( [ 'code' => $code ], $e->context() );
			foreach ( (array) preg_split( '/\s+/', $given, -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
				if ( is_string( $word ) && strlen( $word ) > 12 ) {
					self::assertStringNotContainsString( $word, $e->getMessage(), 'The refusal repeats a part of the text.' );
				}
			}
		}
		self::assertFalse( openssl_error_string(), 'OpenSSL keeps no error of the check for the next caller.' );
	}

	public function test_a_stored_text_is_printed_only_with_certificate_blocks_alone(): void {
		self::assertTrue( CaCertificate::only_certificates( self::certificate() . "\n" . self::certificate() ) );
		// The kit does not read the certificates again: one that OpenSSL cannot read is still no key.
		self::assertTrue( CaCertificate::only_certificates( "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----" ) );

		self::assertFalse( CaCertificate::only_certificates( self::certificate() . self::key() ), 'A private key, as the upload took it before.' );
		self::assertFalse( CaCertificate::only_certificates( self::certificate() . "-----BEGIN PUBLIC KEY-----\nMIIB\n-----END PUBLIC KEY-----" ) );
		self::assertFalse( CaCertificate::only_certificates( "Bag Attributes\n" . self::certificate() ) );
		self::assertFalse( CaCertificate::only_certificates( self::certificate() . 'x' ) );
		self::assertFalse( CaCertificate::only_certificates( "-----BEGIN CERTIFICATE-----\nMIIB\n" ) );
		self::assertFalse( CaCertificate::only_certificates( self::certificate() . "-----BEGIN CERTIFICATE-----\nMIIB\n" ), 'A last block that does not end.' );
		// Here OpenSSL does not stand behind the structure: a block that begins inside another
		// is no certificate block, whatever lines it holds.
		self::assertFalse( CaCertificate::only_certificates( "-----BEGIN CERTIFICATE-----\n" . self::certificate() ), 'A block that begins inside another.' );
		self::assertFalse( CaCertificate::only_certificates( "-----BEGIN CERTIFICATE-----\nMIIB\n-----BEGIN PUBLIC KEY-----\nMIIB\n-----END CERTIFICATE-----\n" ), 'A line of another block inside a certificate block.' );
		self::assertFalse( CaCertificate::only_certificates( '' ) );
	}
}
