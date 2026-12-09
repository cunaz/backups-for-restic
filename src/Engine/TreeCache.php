<?php
/**
 * Authenticated tree blobs cached in the private directory.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Exception\AuthenticationFailed;
use BackupsForRestic\Exception\CryptoException;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Format\Id;

defined( 'ABSPATH' ) || exit;

/**
 * Stores only encrypted tree bytes, never decoded nodes or plaintext metadata. Index bytes
 * take priority within the shared per-repository cache limit. Eviction needs no in-memory
 * list of cached IDs; any evicted tree can be fetched again by its content hash.
 */
final class TreeCache {

	/** Large directories may be read, but are not retained in this small-object cache. */
	private const int MAX_PLAIN_BYTES = 4194304;

	/** Age after which a temporary file belongs to a request that ended before publishing it. */
	private const int TEMPORARY_SECONDS = 60;

	/**
	 * Whether this instance has enforced its configured limit.
	 *
	 * @var bool
	 */
	private bool $trimmed = false;

	/**
	 * Uses a per-repository cache directory.
	 *
	 * @param string $directory cache/<repository-id>, shared with IndexCache.
	 * @param int    $limit     Combined limit for published index and tree files, in bytes.
	 */
	public function __construct( private readonly string $directory, private readonly int $limit = PHP_INT_MAX ) {
	}

	/**
	 * Returns authenticated bytes with the requested hash, or a miss for absent/corrupt data.
	 * With the repository's memory budget, a file whose reading and opening does not fit into
	 * the memory left is a miss as well (fits()): the tree is then downloaded where that fits,
	 * and refused before where it does not (Repository::load_blob()).
	 *
	 * @param Repository $repository Repository whose key protects the cache.
	 * @param Id         $id         Plaintext tree ID.
	 * @return string|null Tree bytes or a cache miss.
	 * @throws StorageFailed If the cache directory is unsafe or cannot be trimmed.
	 */
	public function read( Repository $repository, Id $id ): ?string {
		if ( is_link( $this->directory . '/trees' ) ) {
			throw new StorageFailed( 'The tree cache directory is a symbolic link.' );
		}
		if ( ! $this->trimmed ) {
			$this->trim();
		}
		$file = $this->directory . '/trees/' . $id->hex() . '.bin';
		if ( is_link( $file ) || ! is_file( $file ) ) {
			return null;
		}
		$cap  = min( $this->limit, self::MAX_PLAIN_BYTES + Cipher::OVERHEAD );
		$size = (int) filesize( $file );
		if ( $cap < Cipher::OVERHEAD || $size > $cap || ! self::fits( $repository, $id, $size ) ) {
			return null;
		}
		// A different request may evict the file after it was found. Treat that as a miss.
		$sealed = @file_get_contents( $file, false, null, 0, $cap + 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A concurrent eviction is an ordinary cache miss.
		if ( false === $sealed || strlen( $sealed ) > $cap ) {
			return null;
		}
		try {
			$plain = $repository->cipher()->open( $sealed );
			return Id::of( $plain )->equals( $id ) ? $plain : null;
		} catch ( AuthenticationFailed | CryptoException ) {
			return null;
		}
	}

	/**
	 * Caches a tree only when it fits beside the index, and where sealing it fits into the memory
	 * that the repository's budget leaves (fits()). All temporary bytes are ciphertext.
	 *
	 * @param Repository $repository Repository key.
	 * @param Id         $id         Verified plaintext ID.
	 * @param string     $plain      Verified and decoded tree blob.
	 * @throws StorageFailed If the cache cannot be written safely.
	 */
	public function write( Repository $repository, Id $id, string $plain ): void {
		$bytes = strlen( $plain ) + Cipher::OVERHEAD;
		if ( strlen( $plain ) > self::MAX_PLAIN_BYTES || $bytes > $this->limit - $this->index_bytes() || ! self::fits( $repository, $id, $bytes ) ) {
			$this->trim();
			return;
		}
		$this->trim( $bytes );
		$directory = $this->directory . '/trees';
		if ( is_link( $directory ) || ( ! is_dir( $directory ) && ! mkdir( $directory, 0700, true ) && ! is_dir( $directory ) ) ) {
			throw new StorageFailed( 'The tree cache directory could not be created safely.' );
		}
		$this->publish( $directory . '/' . $id->hex() . '.bin', $repository->cipher()->seal( $plain ) );
		// Other readers or an index writer may have populated the cache meanwhile.
		$this->trim();
	}

	/**
	 * Whether reading and opening a cached tree, or sealing one, fits into the memory that the
	 * repository's budget leaves (MemoryBudget::measure()): opening holds the file's bytes, its
	 * ciphertext, Poly1305's pages and the plaintext, as opening a stored blob of that length
	 * does (MemoryBudget::blob()); sealing holds the ciphertext, Poly1305's pages and the sealed
	 * bytes beside the plaintext, no more. Without a budget anything fits.
	 *
	 * @param Repository $repository Repository with its budget.
	 * @param Id         $id         Plaintext tree ID.
	 * @param int        $sealed     Length of the encrypted tree.
	 * @return bool Whether it fits.
	 */
	private static function fits( Repository $repository, Id $id, int $sealed ): bool {
		$memory = $repository->memory();
		if ( null === $memory ) {
			return true;
		}
		$room = $memory->measure();
		return MemoryBudget::blob( new PackEntry( BlobType::Tree, $id, 0, $sealed, 0 ), $room ) <= $room;
	}

	/**
	 * Makes room for a write or enforces a reduced limit. The index always takes priority.
	 * Temporary files older than a minute are leftovers of ended requests and are removed.
	 * IndexCache calls this after loading/writing its own file as well.
	 *
	 * @param int $reserve Bytes about to be published, zero when only enforcing the limit.
	 * @throws StorageFailed If the cache cannot be measured or trimmed safely.
	 */
	public function trim( int $reserve = 0 ): void {
		$directory = $this->directory . '/trees';
		if ( is_link( $directory ) ) {
			throw new StorageFailed( 'The tree cache directory is a symbolic link.' );
		}
		if ( ! is_dir( $directory ) ) {
			$this->trimmed = true;
			return;
		}
		try {
			$bytes = $this->index_bytes();
			foreach ( new \DirectoryIterator( $directory ) as $entry ) {
				if ( ! $entry->isFile() || $entry->isLink() ) {
					continue;
				}
				if ( 1 === preg_match( '/^[0-9a-f]{64}\.bin$/D', $entry->getFilename() ) ) {
					$bytes += $entry->getSize();
				} elseif ( 1 === preg_match( '/^[0-9a-f]{64}\.bin\.[0-9a-f]{16}\.tmp$/D', $entry->getFilename() ) && time() - $entry->getMTime() > self::TEMPORARY_SECONDS ) {
					// Left by a request that was ended between creating and publishing the file.
					// It is outside the limit, so nothing else would ever remove it.
					@unlink( $entry->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Another request may already have removed it.
				}
			}
			$target = max( 0, $this->limit - $reserve );
			foreach ( new \DirectoryIterator( $directory ) as $entry ) {
				if ( $bytes <= $target ) {
					break;
				}
				if ( $entry->isFile() && ! $entry->isLink() && 1 === preg_match( '/^[0-9a-f]{64}\.bin$/D', $entry->getFilename() ) ) {
					$size = $entry->getSize();
					$file = $entry->getPathname();
					if ( ! @unlink( $file ) && file_exists( $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Another request may already have evicted it; a real refusal is reported.
						throw new StorageFailed( 'A tree cache file could not be removed.' );
					}
					$bytes -= $size;
				}
			}
		} catch ( \UnexpectedValueException | \RuntimeException $error ) {
			StorageFailed::raise( 'The tree cache could not be measured or trimmed.', [], $error );
		}
		$this->trimmed = true;
	}

	/**
	 * Measures the index before reserving room for trees.
	 *
	 * @return int Bytes already reserved by the published index.
	 */
	private function index_bytes(): int {
		$file = $this->directory . '/index.bin';
		clearstatcache( true, $file );
		return is_file( $file ) ? (int) filesize( $file ) : 0;
	}

	/**
	 * Writes all ciphertext to a private temporary file and publishes only after close.
	 *
	 * @param string $file   Destination.
	 * @param string $sealed Ciphertext.
	 * @throws StorageFailed If a write, close or replacement fails.
	 */
	private function publish( string $file, string $sealed ): void {
		$temporary = $file . '.' . bin2hex( random_bytes( 8 ) ) . '.tmp';
		$handle    = fopen( $temporary, 'x+b' );
		if ( false === $handle ) {
			throw new StorageFailed( 'A temporary tree cache file could not be created.' );
		}
		try {
			if ( ! chmod( $temporary, 0600 ) ) {
				throw new StorageFailed( 'A tree cache file could not be made private.' );
			}
			for ( $position = 0, $length = strlen( $sealed ); $position < $length; $position += $written ) {
				$written = fwrite( $handle, substr( $sealed, $position ) );
				if ( false === $written || 0 === $written ) {
					throw new StorageFailed( 'A tree cache file could not be completely written.' );
				}
			}
			$closed = fclose( $handle );
			$handle = null;
			if ( ! $closed || ! rename( $temporary, $file ) ) {
				throw new StorageFailed( 'A tree cache file could not be published.' );
			}
		} finally {
			if ( is_resource( $handle ) ) {
				fclose( $handle );
			}
			if ( is_file( $temporary ) ) {
				unlink( $temporary );
			}
		}
	}
}
