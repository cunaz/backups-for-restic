<?php
/**
 * The control credential that a review gives the browser before it confirms a live change.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Storage;

use BackupsForRestic\Crypto\RandomSource;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Support\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * Issues the credential with which the browser that confirms a live change controls its job in
 * maintenance, and tells whether a confirmation presents one for its review.
 *
 * The review of a live change gives its credential, 256 random bits as 64 hexadecimal digits,
 * before the confirmation is sent, so that the answer to the confirmation can be lost without it.
 * A credential admits nothing by itself: it becomes the grant of a job only where the confirmation
 * of the review that it was issued for creates that job, for the holder that it was issued to
 * (the caller names both: a user and a login session, and a review). Each holder has one
 * credential at most: a review issues a new one and the earlier one is gone, also for another
 * review, so that a second review of the same restore neither revives nor shares an older
 * credential. The caller forgets a holder's credential once a job has it as its grant; one that
 * nobody confirms expires after LIFETIME, the most for which a review's token is valid.
 *
 * The store is one file in a directory that the caller names, written atomically and readable by
 * its owner only. It holds the SHA-256 hash of each credential, of its holder and of its review,
 * and the time it expires, never a credential: whoever reads the file, or a copy of it, holds no
 * credential. Reading and writing happen under a lock. Expired records are dropped whenever a
 * credential is issued, and the number of records is bounded: when the bound is reached, the
 * record that expires first gives way. A file that cannot be read as a store counts as empty,
 * which refuses every credential in it.
 */
final class ControlCredentials {

	/**
	 * Seconds for which a credential is valid: the most for which WordPress takes the token of
	 * the review that it was issued with (two nonce ticks).
	 */
	public const int LIFETIME = 86400;

	/**
	 * Seconds by which the clock of the server may have been set back since a credential was
	 * issued. A record that expires later than that after a full lifetime is not one of this class.
	 */
	private const int CLOCK_TOLERANCE = 300;

	/**
	 * Random bytes of a credential.
	 */
	private const int CREDENTIAL_BYTES = 32;

	/**
	 * Layout number of the store.
	 */
	private const int VERSION = 1;

	/**
	 * Keeps two requests from changing the store at once.
	 *
	 * @var FileLock
	 */
	private readonly FileLock $lock;

	/**
	 * Names the place of the store.
	 *
	 * @param string       $directory Existing directory that only the plugin reads and writes.
	 * @param RandomSource $random    Source of the credentials.
	 * @param Clock        $clock     Time source for the expiry.
	 * @param int          $limit     Largest number of credentials that are valid at once.
	 */
	public function __construct( private readonly string $directory, private readonly RandomSource $random, private readonly Clock $clock, private readonly int $limit = 64 ) {
		$this->lock = new FileLock( $directory . '/control-credentials.lock' );
	}

	/**
	 * Issues the credential of a review to its holder. Any credential that the holder had before
	 * is gone from now on.
	 *
	 * @param string $holder Who holds it, in the caller's own terms: the user and the login session.
	 * @param string $review The review that it is issued with, in the caller's own terms.
	 * @return string The credential, 64 hexadecimal digits. It is not stored and cannot be read again.
	 * @throws StorageFailed If the store cannot be written.
	 */
	public function issue( string $holder, string $review ): string {
		$credential = bin2hex( $this->random->bytes( self::CREDENTIAL_BYTES ) );
		$holder     = hash( 'sha256', $holder );
		$this->lock->hold(
			function () use ( $credential, $holder, $review ): void {
				$records   = array_values( array_filter( $this->read(), static fn ( array $record ): bool => ! hash_equals( $record['holder'], $holder ) ) );
				$records[] = [
					'hash'    => hash( 'sha256', $credential ),
					'holder'  => $holder,
					'review'  => hash( 'sha256', $review ),
					'expires' => $this->clock->now()[0] + self::LIFETIME,
				];
				// The records that expire first give way, so that a full store never refuses a review.
				usort( $records, static fn ( array $one, array $other ): int => $one['expires'] <=> $other['expires'] );
				$this->write( array_slice( $records, -max( 1, $this->limit ) ) );
			},
			true
		);
		return $credential;
	}

	/**
	 * Tells whether a credential is the one that was issued last to this holder with this review
	 * and has not expired. It uses nothing up: forget() does, once the job has it as its grant.
	 *
	 * @param string $credential Credential from the request.
	 * @param string $holder     Who presents it.
	 * @param string $review     The review that the request confirms.
	 * @return bool Whether it is.
	 */
	public function holds( string $credential, string $holder, string $review ): bool {
		if ( 64 !== strlen( $credential ) || 64 !== strspn( $credential, '0123456789abcdef' ) || ! is_file( $this->file() ) ) {
			return false;
		}
		$hash   = hash( 'sha256', $credential );
		$holder = hash( 'sha256', $holder );
		$review = hash( 'sha256', $review );
		return $this->lock->hold(
			function () use ( $hash, $holder, $review ): bool {
				$found = false;
				// Every record is compared, each in constant time, wherever the match is.
				foreach ( $this->read() as $record ) {
					$credential_matches = hash_equals( $record['hash'], $hash );
					$holder_matches     = hash_equals( $record['holder'], $holder );
					$review_matches     = hash_equals( $record['review'], $review );
					$found              = $found || ( $credential_matches && $holder_matches && $review_matches );
				}
				return $found;
			},
			false
		);
	}

	/**
	 * Forgets the credential of a holder, as once a job has it as its grant: no later
	 * confirmation takes it up again.
	 *
	 * @param string $holder The holder, as issue() got it.
	 * @throws StorageFailed If the store cannot be written.
	 */
	public function forget( string $holder ): void {
		$holder = hash( 'sha256', $holder );
		$this->lock->hold(
			function () use ( $holder ): void {
				$records = $this->read();
				$kept    = array_values( array_filter( $records, static fn ( array $record ): bool => ! hash_equals( $record['holder'], $holder ) ) );
				if ( count( $kept ) !== count( $records ) ) {
					$this->write( $kept );
				}
			},
			true
		);
	}

	/**
	 * Reads the credentials that are still valid.
	 *
	 * @return list<array{hash: string, holder: string, review: string, expires: int}> Records; none for a missing or damaged store.
	 */
	private function read(): array {
		$file = $this->file();
		clearstatcache( true, $file );
		// A record takes less than 300 bytes; a larger file is not a store of this class.
		$limit = 1024 + 320 * max( 1, $this->limit );
		$json  = is_file( $file ) && ! is_link( $file ) ? file_get_contents( $file, false, null, 0, $limit + 1 ) : false;
		$data  = false === $json || strlen( $json ) > $limit ? null : json_decode( $json, true );
		$list  = is_array( $data ) && self::VERSION === ( $data['version'] ?? null ) ? ( $data['credentials'] ?? null ) : null;
		if ( ! is_array( $list ) ) {
			return [];
		}
		$now     = $this->clock->now()[0];
		$records = [];
		foreach ( $list as $record ) {
			$hash    = is_array( $record ) ? ( $record['hash'] ?? null ) : null;
			$holder  = is_array( $record ) ? ( $record['holder'] ?? null ) : null;
			$review  = is_array( $record ) ? ( $record['review'] ?? null ) : null;
			$expires = is_array( $record ) ? ( $record['expires'] ?? null ) : null;
			if ( self::is_hash( $hash ) && self::is_hash( $holder ) && self::is_hash( $review ) && is_int( $expires ) && $expires > $now && $expires <= $now + self::LIFETIME + self::CLOCK_TOLERANCE && count( $records ) < $this->limit ) {
				$records[] = [
					'hash'    => $hash,
					'holder'  => $holder,
					'review'  => $review,
					'expires' => $expires,
				];
			}
		}
		return $records;
	}

	/**
	 * Replaces the store.
	 *
	 * @param list<array{hash: string, holder: string, review: string, expires: int}> $records Records to keep.
	 * @throws StorageFailed If the directory is missing or the file cannot be written.
	 */
	private function write( array $records ): void {
		$json = json_encode(
			[
				'version'     => self::VERSION,
				'credentials' => $records,
			]
		);
		if ( false === $json || ! is_dir( $this->directory ) ) {
			StorageFailed::raise( 'The control credentials could not be stored.' );
		}
		Files::write_atomic( $this->file(), $json );
	}

	/**
	 * Tells whether a stored value has the form of a SHA-256 hash.
	 *
	 * @param mixed $value Decoded value.
	 * @return bool True for 64 lower-case hexadecimal digits.
	 * @phpstan-assert-if-true string $value
	 */
	private static function is_hash( mixed $value ): bool {
		return is_string( $value ) && 64 === strlen( $value ) && 64 === strspn( $value, '0123456789abcdef' );
	}

	/**
	 * Returns the path of the store.
	 *
	 * @return string File in the directory the caller named.
	 */
	private function file(): string {
		return $this->directory . '/control-credentials.json';
	}
}
