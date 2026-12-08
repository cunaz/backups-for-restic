<?php
/**
 * Checked I/O inside a restore's private directories.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine\Restore;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\LockConflict;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Storage\Files as StorageFiles;

defined( 'ABSPATH' ) || exit;

/**
 * No operation follows a destination link or accepts a multiply linked working file.
 * The caller must keep these directories private; PHP has no portable openat/no-follow API.
 *
 * A file operation that the file system refuses, as a full disk, a quota or missing
 * permissions make it, raises StorageFailed with the code WRITE_FAILED: it is a local
 * problem, not damage in the repository. An entry that changed or is not what the run left
 * there raises FormatException.
 *
 * @phpstan-import-type Directory from State
 */
final class Files {

	/** The error code of a file operation in the private directory that failed. */
	public const string WRITE_FAILED = 'staging_write';

	/**
	 * Resolves a directory once and records its identity.
	 *
	 * @param string $path Existing directory.
	 * @return Directory Canonical identity.
	 * @throws InvalidArgument If restore inputs or directories are unsuitable.
	 */
	public static function bind( string $path ): array {
		$real = StorageFiles::real_path( $path );
		if ( false === $real || is_link( rtrim( $path, '\\' === DIRECTORY_SEPARATOR ? '/\\' : '/' ) ) || ! is_dir( $real ) ) {
			throw new InvalidArgument( 'Restore directories must exist and must not be symbolic links.' );
		}
		$stat = self::stat( $real );
		return [
			'path' => $real,
			'dev'  => $stat['dev'],
			'ino'  => $stat['ino'],
		];
	}

	/**
	 * Refuses replacing or redirecting a bound directory between requests.
	 *
	 * @param Directory $directory Bound identity.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	public static function verify( array $directory ): void {
		$stat = self::stat( $directory['path'] );
		if ( ( $stat['mode'] & 0170000 ) !== 0040000 || StorageFiles::real_path( $directory['path'] ) !== $directory['path'] || $stat['dev'] !== $directory['dev'] || $stat['ino'] !== $directory['ino'] ) {
			throw new FormatException( 'A restore directory has changed since the run started.' );
		}
	}

	/**
	 * Requires an empty directory, optionally allowing the run's local lock.
	 *
	 * @param string $path Directory.
	 * @param bool   $allow_lock Whether restore.lock is allowed.
	 * @throws InvalidArgument If restore inputs or directories are unsuitable.
	 */
	public static function empty_directory( string $path, bool $allow_lock = false ): void {
		$handle = opendir( $path );
		if ( false === $handle ) {
			throw new InvalidArgument( 'A restore directory cannot be inspected.' );
		}
		try {
			for ( $name = readdir( $handle ); false !== $name; $name = readdir( $handle ) ) {
				if ( '.' !== $name && '..' !== $name && ( ! $allow_lock || 'restore.lock' !== $name ) ) {
					throw new InvalidArgument( 'A new restore requires empty staging and working directories.' );
				}
			}
		} finally {
			closedir( $handle );
		}
	}

	/**
	 * Serializes requests; callers reread the checkpoint after taking this lock.
	 *
	 * @param string $work Canonical private working directory.
	 * @return resource Held lock handle.
	 * @throws LockConflict If another request holds the local restore lock.
	 */
	public static function lock( string $work ) {
		$path   = $work . '/restore.lock';
		$handle = self::open( $path, ! self::exists( $path ) );
		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle );
			throw new LockConflict( 'Another request is working on this restore.' );
		}
		return $handle;
	}

	/**
	 * Builds a path only after verifying all existing parent components.
	 *
	 * @param State  $state Run state.
	 * @param string $relative Raw relative path below the target.
	 * @return string Destination path.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	public static function destination( State $state, string $relative ): string {
		self::verify( $state->target );
		$parts = explode( '/', $relative );
		if ( count( $parts ) > 256 || strlen( $relative ) > 4095 ) {
			throw new FormatException( 'A restore path exceeds its depth or length limit.' );
		}
		$path = $state->target['path'];
		$last = count( $parts ) - 1;
		foreach ( $parts as $number => $part ) {
			Names::validate( $part );
			$path .= '/' . $part;
			if ( $number < $last ) {
				$stat = self::stat( $path );
				if ( ( $stat['mode'] & 0170000 ) !== 0040000 ) {
					throw new FormatException( 'A restore parent is missing, a link or not a directory.' );
				}
			}
		}
		return $path;
	}

	/**
	 * Reads a bounded checkpoint without following a local link.
	 *
	 * @param string $work Canonical private working directory.
	 * @return State Parsed checkpoint.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	public static function read( string $work ): State {
		$handle = self::open( $work . '/restore.json' );
		try {
			$json = stream_get_contents( $handle, State::MAX_BYTES + 1 );
			if ( false === $json || strlen( $json ) > State::MAX_BYTES ) {
				throw new FormatException( 'The restore checkpoint cannot be read within its size limit.' );
			}
			return State::from_json( $json );
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Publishes complete checkpoint bytes, leaving the old checkpoint intact on failure.
	 *
	 * @param State $state State to publish.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 * @throws StorageFailed With the code WRITE_FAILED if it cannot be written or published.
	 */
	public static function persist( State $state ): void {
		self::verify( $state->work );
		$path = $state->work['path'] . '/restore.json';
		$temp = $path . '.tmp';
		self::remove_temporary( $temp );
		if ( self::exists( $path ) ) {
			self::regular( $path );
		}
		$handle = self::open( $temp, true );
		try {
			self::write( $handle, $state->to_json() );
			self::flush( $handle );
		} finally {
			self::close( $handle );
		}
		if ( ! rename( $temp, $path ) ) {
			StorageFailed::raise( 'The restore checkpoint cannot be published.', [ 'code' => self::WRITE_FAILED ] );
		}
	}

	/**
	 * Removes the temporary checkpoint of a start() that was killed before it published its
	 * first checkpoint. Without restore.json no run exists, so nothing else was written yet;
	 * with it, the directory belongs to a run and start() refuses it as before.
	 *
	 * @param string $work Canonical private working directory.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	public static function discard_unpublished( string $work ): void {
		if ( ! self::exists( $work . '/restore.json' ) ) {
			self::remove_temporary( $work . '/restore.json.tmp' );
		}
	}

	/**
	 * Removes a temporary checkpoint that a killed request left behind.
	 *
	 * @param string $temp Temporary checkpoint path.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 * @throws StorageFailed With the code WRITE_FAILED if it cannot be removed.
	 */
	private static function remove_temporary( string $temp ): void {
		if ( self::exists( $temp ) ) {
			self::regular( $temp );
			if ( ! unlink( $temp ) ) {
				StorageFailed::raise( 'A restore checkpoint temporary file cannot be removed.', [ 'code' => self::WRITE_FAILED ] );
			}
		}
	}

	/**
	 * Opens a single-link regular file without truncating it. The file is owner-only from the
	 * moment it exists: it is created under a umask of 077, so a request killed right after
	 * creating it leaves nothing wider, and every open sets 0600 again, which also covers
	 * filesystems whose default ACLs override the umask.
	 *
	 * @param string $path Private path whose parents the caller verified.
	 * @param bool   $create Create exclusively, otherwise require an existing regular file.
	 * @return resource Checked handle.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 * @throws StorageFailed With the code WRITE_FAILED if it cannot be opened or made private.
	 * @throws \Throwable Preserves the original failure after releasing owned resources.
	 */
	public static function open( string $path, bool $create = false ) {
		$before = $create ? null : self::regular( $path );
		$umask  = umask( 0077 );
		try {
			$handle = fopen( $path, $create ? 'x+b' : 'r+b' );
		} finally {
			umask( $umask );
		}
		if ( false === $handle ) {
			StorageFailed::raise( 'A restore file cannot be opened.', [ 'code' => self::WRITE_FAILED ] );
		}
		try {
			$stat  = fstat( $handle );
			$after = self::regular( $path );
			if ( false === $stat || $stat['dev'] !== $after['dev'] || $stat['ino'] !== $after['ino'] || ( null !== $before && ( $before['dev'] !== $after['dev'] || $before['ino'] !== $after['ino'] ) ) ) {
				throw new FormatException( 'A restore file changed while it was being opened.' );
			}
			if ( ! chmod( $path, 0600 ) ) {
				StorageFailed::raise( 'A restore file cannot be made private.', [ 'code' => self::WRITE_FAILED ] );
			}
		} catch ( \Throwable $error ) {
			fclose( $handle );
			throw $error;
		}
		return $handle;
	}

	/**
	 * Rewinds only bytes beyond a committed offset; never invents missing committed data.
	 *
	 * @param resource $handle Open file.
	 * @param int      $offset Committed length.
	 * @throws FormatException If the file is shorter than its committed length.
	 * @throws StorageFailed With the code WRITE_FAILED if it cannot be cut or positioned.
	 */
	public static function rewind( $handle, int $offset ): void {
		$stat = fstat( $handle );
		if ( $offset < 0 || false === $stat || $stat['size'] < $offset ) {
			throw new FormatException( 'A restore file cannot be resumed at its committed offset.' );
		}
		if ( ! ftruncate( $handle, $offset ) || 0 !== fseek( $handle, $offset ) ) {
			StorageFailed::raise( 'A restore file cannot be resumed at its committed offset.', [ 'code' => self::WRITE_FAILED ] );
		}
	}

	/**
	 * Completes short writes and refuses zero progress.
	 *
	 * @param resource $handle Open file.
	 * @param string   $bytes Bytes to write.
	 * @throws StorageFailed With the code WRITE_FAILED if a write makes no progress: a full disk, a quota.
	 */
	public static function write( $handle, string $bytes ): void {
		$offset = 0;
		$length = strlen( $bytes );
		while ( $offset < $length ) {
			$written = fwrite( $handle, substr( $bytes, $offset ) );
			if ( false === $written || 0 === $written ) {
				StorageFailed::raise( 'A restore file cannot be written completely.', [ 'code' => self::WRITE_FAILED ] );
			}
			$offset += $written;
		}
	}

	/**
	 * Checks buffered writes before publishing a cursor.
	 *
	 * @param resource $handle Open file.
	 * @throws StorageFailed With the code WRITE_FAILED if the buffered bytes cannot be written.
	 */
	public static function flush( $handle ): void {
		if ( ! fflush( $handle ) ) {
			StorageFailed::raise( 'A restore file cannot be flushed.', [ 'code' => self::WRITE_FAILED ] );
		}
	}

	/**
	 * Reports delayed write errors.
	 *
	 * @param resource $handle Open file.
	 * @throws StorageFailed With the code WRITE_FAILED if a delayed write fails.
	 */
	public static function close( $handle ): void {
		if ( ! fclose( $handle ) ) {
			StorageFailed::raise( 'A restore file cannot be closed.', [ 'code' => self::WRITE_FAILED ] );
		}
	}

	/**
	 * Tests directory entries including dangling symlinks, bypassing PHP's stat cache.
	 *
	 * @param string $path Path.
	 * @return bool Whether an entry exists.
	 */
	public static function exists( string $path ): bool {
		clearstatcache( true, $path );
		return file_exists( $path ) || is_link( $path );
	}

	/**
	 * Finds the name under which a folder lists the entry that the file system finds at a path
	 * whose own name the folder does not list: a file system that takes several spellings for
	 * one name answers there for another entry, which has the same device and inode. A folder
	 * that lists the name itself has no such entry, also where a hard link of it has another
	 * name, so the folder is read to its end, and only until the deadline: a reading that the
	 * deadline ends names no entry, also one that it found.
	 *
	 * @param string $path  Existing path whose parents the caller verified.
	 * @param float  $until Deadline of the reading, in the seconds of microtime( true ).
	 * @return string|false|null The other entry's name; null where the folder lists the name
	 *                           itself, or no entry is the one found; false where the deadline
	 *                           came before the end of the folder.
	 */
	public static function alias( string $path, float $until ): string|false|null {
		clearstatcache( true );
		$slash  = (int) strrpos( $path, '/' );
		$folder = substr( $path, 0, $slash );
		$name   = substr( $path, $slash + 1 );
		$wanted = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An entry that went is answered by the return value.
		$handle = false === $wanted ? false : @opendir( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder that cannot be read is answered by the return value.
		if ( false === $handle ) {
			return null;
		}
		$found = null;
		try {
			for ( $entry = readdir( $handle ); false !== $entry; $entry = readdir( $handle ) ) {
				if ( $entry === $name ) {
					return null;
				}
				if ( microtime( true ) >= $until ) {
					return false;
				}
				$stat  = null === $found ? @lstat( $folder . '/' . $entry ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An entry that went is not the one found.
				$found = false !== $stat && $stat['dev'] === $wanted['dev'] && $stat['ino'] === $wanted['ino'] ? $entry : $found;
			}
		} finally {
			closedir( $handle );
		}
		return $found;
	}

	/**
	 * Reads the entry itself; symbolic links are never dereferenced.
	 *
	 * @param string $path Path.
	 * @return array{dev: int, ino: int, mode: int, nlink: int, size: int} Relevant stat fields.
	 * @throws StorageFailed With the code WRITE_FAILED if the entry is gone or cannot be inspected.
	 */
	public static function stat( string $path ): array {
		clearstatcache( true, $path );
		$stat = lstat( $path );
		if ( false === $stat ) {
			StorageFailed::raise( 'A restore directory or file cannot be inspected.', [ 'code' => self::WRITE_FAILED ] );
		}
		return [
			'dev'   => $stat['dev'],
			'ino'   => $stat['ino'],
			'mode'  => $stat['mode'],
			'nlink' => $stat['nlink'],
			'size'  => $stat['size'],
		];
	}

	/**
	 * Rejects links and special files before opening them.
	 *
	 * @param string $path Existing path.
	 * @return array{dev: int, ino: int, mode: int, nlink: int, size: int} Relevant stat fields.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	public static function regular( string $path ): array {
		$stat = self::stat( $path );
		if ( ( $stat['mode'] & 0170000 ) !== 0100000 || 1 !== $stat['nlink'] ) {
			throw new FormatException( 'A restore file is a link or is not a regular private file.' );
		}
		return $stat;
	}
}
