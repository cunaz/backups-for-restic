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
 * A review of a live change gives the browser that asked for it a credential, 256 random bits as
 * 64 hexadecimal digits, before the confirmation is sent, so that the answer to the confirmation can
 * be lost without it. A credential admits nothing by itself: it becomes the grant of a job only
 * where the confirmation of a review that is bound to it creates that job, for the holder that it
 * was issued to (the caller names both: a user and a login session, and a review).
 *
 * One credential serves all reviews of its holder while it is valid. A review whose request
 * presents it binds itself to it (bind()); only a holder that presents none gets a new one
 * (issue()), which replaces the holder's earlier one together with the reviews bound to that. The
 * confirmation of a review unbinds that review alone (unbind()), once a job has the credential as
 * its grant: the credential stays for the reviews that are still open and for later ones, so that
 * the next confirmation in the same browser holds the control of its job before its answer too.
 * One job after another then has the same value as its grant, which nothing admits between two
 * jobs. Each review that binds itself gives the credential LIFETIME from then, the most for which
 * WordPress takes the review's token, so that no review outlives the credential that it is bound
 * to; a credential that no review extends expires.
 *
 * The store is one file in a directory that the caller names, written atomically and readable by
 * its owner only. It holds the SHA-256 hash of each credential, of its holder and of each review
 * bound to it, and the time it expires, never a credential: whoever reads the file, or a copy of
 * it, holds no credential. Reading and writing happen under a lock. Expired records are dropped
 * whenever the store is written, and the store is bounded: one record for each holder, at most
 * REVIEWS reviews in a record, of which the oldest gives way to a new one, and at most as many
 * records as the caller names, of which the one that expires first gives way. A file that cannot
 * be read as a store counts as empty, which refuses every credential in it.
 */
final class ControlCredentials {

	/**
	 * Seconds for which a credential is valid after the review that was last bound to it: the most
	 * for which WordPress takes the token of that review (two nonce ticks).
	 */
	public const int LIFETIME = 86400;

	/**
	 * Reviews that one credential serves at once. One browser has a few open at most: a database
	 * and a file change of each staged restore, and the undo of each earlier one.
	 */
	public const int REVIEWS = 16;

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
	 * Issues a new credential to a holder, bound to one review. The credential that the holder had
	 * before is gone from now on, together with the reviews bound to it.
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
					'reviews' => [ hash( 'sha256', $review ) ],
					'expires' => $this->clock->now()[0] + self::LIFETIME,
				];
				$this->write( $records );
			},
			true
		);
		return $credential;
	}

	/**
	 * Binds a review to the credential that its request presents, where that is the valid
	 * credential of the same holder, and gives the credential LIFETIME from now. A review that is
	 * bound already moves to the end; the oldest review gives way beyond REVIEWS.
	 *
	 * @param string $credential Credential from the request.
	 * @param string $holder     Who presents it.
	 * @param string $review     The review that the request makes.
	 * @return bool Whether the review is bound to it: false for a credential of another holder, an expired one or none.
	 * @throws StorageFailed If the store cannot be written.
	 */
	public function bind( string $credential, string $holder, string $review ): bool {
		if ( ! self::has_form( $credential ) || ! is_file( $this->file() ) ) {
			return false;
		}
		$hash   = hash( 'sha256', $credential );
		$holder = hash( 'sha256', $holder );
		$review = hash( 'sha256', $review );
		return $this->lock->hold(
			function () use ( $hash, $holder, $review ): bool {
				$records = $this->read();
				$found   = self::find( $records, $hash, $holder );
				if ( null === $found ) {
					return false;
				}
				$record = $records[ $found ];
				unset( $records[ $found ] );
				$record['reviews'] = array_slice( [ ...self::without( $record['reviews'], $review ), $review ], -self::REVIEWS );
				$record['expires'] = $this->clock->now()[0] + self::LIFETIME;
				$this->write( [ ...array_values( $records ), $record ] );
				return true;
			},
			true
		);
	}

	/**
	 * Tells whether a credential is the valid one of this holder and this review is bound to it. It
	 * uses nothing up: unbind() does, once the job has it as its grant.
	 *
	 * @param string $credential Credential from the request.
	 * @param string $holder     Who presents it.
	 * @param string $review     The review that the request confirms.
	 * @return bool Whether it is.
	 */
	public function holds( string $credential, string $holder, string $review ): bool {
		if ( ! self::has_form( $credential ) || ! is_file( $this->file() ) ) {
			return false;
		}
		$hash   = hash( 'sha256', $credential );
		$holder = hash( 'sha256', $holder );
		$review = hash( 'sha256', $review );
		return $this->lock->hold(
			function () use ( $hash, $holder, $review ): bool {
				$records = $this->read();
				$found   = self::find( $records, $hash, $holder );
				$bound   = false;
				// Every review of the record is compared, each in constant time, wherever the match is.
				foreach ( null === $found ? [] : $records[ $found ]['reviews'] as $bound_review ) {
					$bound = hash_equals( $bound_review, $review ) || $bound;
				}
				return $bound;
			},
			false
		);
	}

	/**
	 * Unbinds a review from the credential of its holder, as once a job has the credential as its
	 * grant: no later confirmation of that review takes it up again. The credential stays, for the
	 * other reviews bound to it and for later ones.
	 *
	 * @param string $credential The credential, as the confirmation presented it.
	 * @param string $holder     The holder, as issue() got it.
	 * @param string $review     The confirmed review.
	 * @throws StorageFailed If the store cannot be written.
	 */
	public function unbind( string $credential, string $holder, string $review ): void {
		if ( ! self::has_form( $credential ) ) {
			return;
		}
		$hash   = hash( 'sha256', $credential );
		$holder = hash( 'sha256', $holder );
		$review = hash( 'sha256', $review );
		$this->lock->hold(
			function () use ( $hash, $holder, $review ): void {
				$records = $this->read();
				$found   = self::find( $records, $hash, $holder );
				if ( null === $found ) {
					return;
				}
				$record = $records[ $found ];
				$kept   = self::without( $record['reviews'], $review );
				if ( count( $kept ) !== count( $record['reviews'] ) ) {
					unset( $records[ $found ] );
					$record['reviews'] = $kept;
					$this->write( [ ...array_values( $records ), $record ] );
				}
			},
			true
		);
	}

	/**
	 * Finds the record of a credential and its holder. Every record is compared, each in constant
	 * time, wherever the match is.
	 *
	 * @param list<array{hash: string, holder: string, reviews: list<string>, expires: int}> $records Records as read().
	 * @param string                                                                         $hash    Hash of the credential.
	 * @param string                                                                         $holder  Hash of the holder.
	 * @return int|null Position of the record, or null.
	 */
	private static function find( array $records, string $hash, string $holder ): ?int {
		$found = null;
		foreach ( $records as $position => $record ) {
			$credential_matches = hash_equals( $record['hash'], $hash );
			$holder_matches     = hash_equals( $record['holder'], $holder );
			$found              = $credential_matches && $holder_matches ? $position : $found;
		}
		return $found;
	}

	/**
	 * The reviews of a record without one of them.
	 *
	 * @param list<string> $reviews Hashes of the reviews.
	 * @param string       $review  Hash of the review to leave out.
	 * @return list<string> The others, in their order.
	 */
	private static function without( array $reviews, string $review ): array {
		return array_values( array_filter( $reviews, static fn ( string $bound ): bool => ! hash_equals( $bound, $review ) ) );
	}

	/**
	 * Reads the credentials that are still valid.
	 *
	 * @return list<array{hash: string, holder: string, reviews: list<string>, expires: int}> Records; none for a missing or damaged store.
	 */
	private function read(): array {
		$file = $this->file();
		clearstatcache( true, $file );
		// A record with REVIEWS reviews takes less than 1,300 bytes; a larger file is not a store
		// of this class.
		$limit = 1024 + ( 200 + 68 * self::REVIEWS ) * max( 1, $this->limit );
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
			$reviews = is_array( $record ) ? self::reviews( $record['reviews'] ?? null ) : null;
			$expires = is_array( $record ) ? ( $record['expires'] ?? null ) : null;
			if ( self::is_hash( $hash ) && self::is_hash( $holder ) && null !== $reviews && is_int( $expires ) && $expires > $now && $expires <= $now + self::LIFETIME + self::CLOCK_TOLERANCE && count( $records ) < $this->limit ) {
				$records[] = [
					'hash'    => $hash,
					'holder'  => $holder,
					'reviews' => $reviews,
					'expires' => $expires,
				];
			}
		}
		return $records;
	}

	/**
	 * Reads the reviews of a record: a list of at most REVIEWS hashes, none after the last
	 * confirmation of a credential's reviews.
	 *
	 * @param mixed $value Decoded value.
	 * @return list<string>|null The hashes, or null where the value is no such list.
	 */
	private static function reviews( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::REVIEWS ) {
			return null;
		}
		$reviews = [];
		foreach ( $value as $review ) {
			if ( ! self::is_hash( $review ) ) {
				return null;
			}
			$reviews[] = $review;
		}
		return $reviews;
	}

	/**
	 * Replaces the store. The records that expire first give way, so that a full store never
	 * refuses a review.
	 *
	 * @param list<array{hash: string, holder: string, reviews: list<string>, expires: int}> $records Records to keep.
	 * @throws StorageFailed If the directory is missing or the file cannot be written.
	 */
	private function write( array $records ): void {
		usort( $records, static fn ( array $one, array $other ): int => $one['expires'] <=> $other['expires'] );
		$json = json_encode(
			[
				'version'     => self::VERSION,
				'credentials' => array_slice( $records, -max( 1, $this->limit ) ),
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
	 * @return bool True for a text of 64 lower-case hexadecimal digits.
	 * @phpstan-assert-if-true string $value
	 */
	private static function is_hash( mixed $value ): bool {
		return is_string( $value ) && self::has_form( $value );
	}

	/**
	 * Tells whether a text has the form of a credential, which is that of a SHA-256 hash.
	 *
	 * @param string $value Text.
	 * @return bool True for 64 lower-case hexadecimal digits.
	 */
	private static function has_form( string $value ): bool {
		return 64 === strlen( $value ) && 64 === strspn( $value, '0123456789abcdef' );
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
