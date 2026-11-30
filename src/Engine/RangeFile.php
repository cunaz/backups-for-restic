<?php
/**
 * The private file into which a range of a pack is downloaded.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

use BackupsForRestic\Backend\Backend;
use BackupsForRestic\Backend\Http\StreamedBody;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\StorageFailed;

defined( 'ABSPATH' ) || exit;

/**
 * A restore and a check download a range of a pack into this file (Backend::load_to_file()) and
 * read one blob at a time out of it, so that no range is ever held in memory (ADR 0036). The
 * file lies in the run's private working directory, which the run keeps owner-only, and holds
 * sealed bytes only. Each range makes it anew: what stands at its path is removed first, also a
 * link, which is removed and not followed, and the file is created exclusively and owner-only.
 * It is read only once it holds exactly the range: the backend refuses a short or a long answer,
 * and the file is checked again when it is opened. The run removes it when a request of the run
 * ends, and a request removes what a killed one left behind before it downloads.
 *
 * A file that cannot be created or written, also for want of free space, ends the step with a
 * storage error of its own (WRITE_FAILED): it is a problem of the site's disk, not of the
 * repository.
 */
final class RangeFile {

	/** The error code of a range that could not be written to the private working directory. */
	public const string WRITE_FAILED = 'download_write';

	/**
	 * The file opened for reading, or null.
	 *
	 * @var resource|null
	 */
	private $handle = null;

	/**
	 * Bytes of the range the file holds.
	 *
	 * @var int
	 */
	private int $length = 0;

	/**
	 * What tells the free space of a directory.
	 *
	 * @var \Closure(string): (float|false)
	 */
	private readonly \Closure $free_space;

	/**
	 * Names the file.
	 *
	 * @param string                                 $path       Path in the run's private working directory.
	 * @param (\Closure(string): (float|false))|null $free_space Free space of a directory: disk_free_space(), false where a host disables it, unless a test asks; false, a negative figure or one that is no number is unknown.
	 */
	public function __construct( private readonly string $path, ?\Closure $free_space = null ) {
		// PHP treats a function in disable_functions as undefined: it is looked for when the space
		// is asked for, so that a host without it reads ranges without the check.
		$this->free_space = $free_space ?? static fn ( string $directory ): float|false => function_exists( 'disk_free_space' ) ? disk_free_space( $directory ) : false;
	}

	/** Closes the file when the reader is let go. */
	public function __destruct() {
		$this->close();
	}

	/**
	 * Downloads a range of a pack into the file and opens it for reading.
	 *
	 * @param Backend $backend The repository's backend.
	 * @param string  $pack    Pack ID (hex).
	 * @param int     $offset  First byte of the range in the pack.
	 * @param int     $length  Bytes of the range, at least one.
	 * @throws StorageFailed With the code WRITE_FAILED if the file cannot be made, written or opened.
	 */
	public function load( Backend $backend, string $pack, int $offset, int $length ): void {
		$this->close();
		self::discard( $this->path );
		$free   = ( $this->free_space )( dirname( $this->path ) );
		$needed = self::room( $length );
		// Free space that the host does not report, or reports as no number, is unknown, as for the
		// restore's staging (Restore\RestoreRun): every write is checked all the same.
		if ( false !== $free && is_finite( $free ) && $free >= 0 && $free < $needed ) {
			StorageFailed::raise(
				'The private working directory has no free space for the next range of the pack.',
				[
					'code'  => self::WRITE_FAILED,
					'bytes' => $needed,
				]
			);
		}
		$umask = umask( 0077 );
		try {
			$created = fopen( $this->path, 'x+b' );
		} finally {
			umask( $umask );
		}
		if ( false === $created || ! fclose( $created ) || ! chmod( $this->path, 0600 ) ) {
			self::failed( 'The file for the next range of the pack cannot be created.' );
		}
		try {
			$backend->load_to_file( ObjectType::Data, $pack, $offset, $length, $this->path );
		} catch ( StorageFailed $error ) {
			self::failed( 'The next range of the pack could not be written to the private working directory.', $error );
		}
		$this->open( $length );
	}

	/**
	 * Reads bytes of the range, without PHP's read buffer: one string of their length.
	 *
	 * @param int $offset Offset in the range.
	 * @param int $length Bytes, at least one.
	 * @return string Bytes.
	 * @throws InvalidArgument If they are not all in the range.
	 * @throws StorageFailed With the code WRITE_FAILED if the file cannot be read.
	 */
	public function read( int $offset, int $length ): string {
		if ( $offset < 0 || $length < 1 || $offset > $this->length - $length ) {
			throw new InvalidArgument( 'Bytes outside the downloaded range were asked for.' );
		}
		$handle = $this->handle();
		if ( 0 !== fseek( $handle, $offset ) ) {
			self::failed( 'The downloaded range cannot be read back.' );
		}
		$bytes = fread( $handle, $length );
		if ( false === $bytes || strlen( $bytes ) !== $length ) {
			self::failed( 'The downloaded range cannot be read back.' );
		}
		return $bytes;
	}

	/**
	 * Adds the bytes of the range to a hash, a kilobyte at a time, without a string of them.
	 *
	 * @param \HashContext $context Hash of the pack.
	 * @throws StorageFailed With the code WRITE_FAILED if the file cannot be read.
	 */
	public function hash( \HashContext $context ): void {
		$handle = $this->handle();
		if ( ! rewind( $handle ) || hash_update_stream( $context, $handle, $this->length ) !== $this->length ) {
			self::failed( 'The downloaded range cannot be read back.' );
		}
	}

	/**
	 * Closes the file and removes it.
	 *
	 * @throws StorageFailed With the code WRITE_FAILED if it cannot be removed.
	 */
	public function remove(): void {
		$this->close();
		self::discard( $this->path );
	}

	/**
	 * The free space that downloading a range takes at most: the answer as the client writes it,
	 * which it reads up to the range, a byte, 4 KiB and a 64th of the range, room for the framing
	 * of a chunked answer (WordPress\WpHttpClient), and the copy that a chunked answer is decoded
	 * into beside it, up to the range and a byte (Backend\Http\StreamedBody).
	 *
	 * @param int $length Bytes of the range.
	 * @return int Bytes.
	 */
	public static function room( int $length ): int {
		return $length > intdiv( PHP_INT_MAX - 4098, 3 ) ? PHP_INT_MAX : 2 * $length + intdiv( $length, 64 ) + 4098;
	}

	/**
	 * Removes what stands at the path: a file, or a link, which is removed and not followed; and
	 * the copy that a chunked answer was decoded into, which a request killed meanwhile leaves.
	 *
	 * @param string $path Path of the file.
	 * @throws StorageFailed With the code WRITE_FAILED if something else stands there or it cannot be removed.
	 */
	public static function discard( string $path ): void {
		foreach ( [ $path, $path . StreamedBody::DECODED ] as $name ) {
			clearstatcache( true, $name );
			if ( ! is_link( $name ) && ! file_exists( $name ) ) {
				continue;
			}
			if ( ( is_dir( $name ) && ! is_link( $name ) ) || ! unlink( $name ) ) {
				self::failed( 'The file of an earlier range of a pack cannot be removed.' );
			}
		}
	}

	/**
	 * Opens the downloaded file for reading: a regular file with one name, not a link, that holds
	 * exactly the range. The type is told before the file is opened: fopen() of a FIFO waits for
	 * a writer. A file that is gone is refused as anything else is, without a warning of PHP's.
	 *
	 * @param int $length Bytes of the range.
	 * @throws StorageFailed With the code WRITE_FAILED if it is anything else.
	 */
	private function open( int $length ): void {
		clearstatcache( true, $this->path );
		$before = is_link( $this->path ) ? false : @lstat( $this->path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file that is gone is answered below, with the storage error of the file.
		$handle = false === $before || ( $before['mode'] & 0170000 ) !== 0100000 ? false : @fopen( $this->path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A checked storage error replaces PHP's warning about the private path.
		if ( false === $handle ) {
			self::failed( 'The downloaded range cannot be opened.' );
		}
		$after = fstat( $handle );
		if ( false === $after || ( $after['mode'] & 0170000 ) !== 0100000 || 1 !== $after['nlink'] || $after['dev'] !== $before['dev'] || $after['ino'] !== $before['ino'] || $after['size'] !== $length ) {
			fclose( $handle );
			self::failed( 'The downloaded range is not the file that was written.' );
		}
		stream_set_read_buffer( $handle, 0 );
		$this->handle = $handle;
		$this->length = $length;
	}

	/**
	 * The open file.
	 *
	 * @return resource Handle.
	 * @throws StorageFailed With the code WRITE_FAILED if no range is open.
	 */
	private function handle() {
		if ( ! is_resource( $this->handle ) ) {
			self::failed( 'No downloaded range is open.' );
		}
		return $this->handle;
	}

	/** Closes the file, if it is open. */
	private function close(): void {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle );
		}
		$this->handle = null;
		$this->length = 0;
	}

	/**
	 * Raises the storage error of the file.
	 *
	 * @param string          $message  What failed.
	 * @param \Throwable|null $previous What the file system or the HTTP layer reported.
	 * @throws StorageFailed With the code WRITE_FAILED, always.
	 */
	private static function failed( string $message, ?\Throwable $previous = null ): never {
		StorageFailed::raise( $message, [ 'code' => self::WRITE_FAILED ], $previous );
	}
}
