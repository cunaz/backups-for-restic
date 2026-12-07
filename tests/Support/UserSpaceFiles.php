<?php
/**
 * A user-space file:// wrapper like the one that Infection puts in place in a mutant process.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

/**
 * Opens every file through PHP's own wrapper and serves a replacement when the original file is
 * included, as Infection's include interceptor does. Like that interceptor it supports no stream
 * option, so fsync() fails on every stream it opens. A test can also have a callback run before
 * each directory is opened for listing, to change files between two listings of a directory as
 * another request could, callbacks that run before a file is opened and after the status of a
 * path was read, to change it at that moment, and an order in which a directory's names are listed,
 * whatever order the file system has.
 */
final class UserSpaceFiles {

	/** PHP passes this option when it opens a file to include it (main/php_streams.h). */
	private const int OPEN_FOR_INCLUDE = 0x80;

	/**
	 * Set by PHP.
	 *
	 * @var resource|null
	 */
	public $context;

	/**
	 * The stream opened through PHP's own wrapper.
	 *
	 * @var resource|false
	 */
	private $handle = false;

	/**
	 * The directory handle opened through PHP's own wrapper.
	 *
	 * @var resource|false
	 */
	private $directory = false;

	/**
	 * The names of the directory in the order that the test chose, or null for the file system's.
	 *
	 * @var list<string>|null
	 */
	private ?array $names = null;

	/** The next of those names to list. */
	private int $next = 0;

	private static string $original = '';

	private static string $replacement = '';

	/**
	 * Runs with the path before each directory is opened for listing, or null.
	 *
	 * @var (\Closure(string): void)|null
	 */
	private static ?\Closure $listing = null;

	/**
	 * Runs with the path and the mode before each file is opened, other than for an include, or null.
	 *
	 * @var (\Closure(string, string): void)|null
	 */
	private static ?\Closure $opening = null;

	/**
	 * Runs with the path and the flags of the look after each read of a path's status, or null.
	 *
	 * @var (\Closure(string, int): void)|null
	 */
	private static ?\Closure $looked = null;

	/**
	 * Puts a directory's names, the two dot entries included, in the order to list them, or null.
	 *
	 * @var (\Closure(list<string>): list<string>)|null
	 */
	private static ?\Closure $order = null;

	/**
	 * Lists every directory's names in the order that the callback returns, until disable(), or in
	 * the file system's order again with null.
	 *
	 * @param (\Closure(list<string>): list<string>)|null $order Gets a directory's names, the two dot entries included.
	 */
	public static function order( ?\Closure $order ): void {
		self::$order = $order;
	}

	/**
	 * Puts this wrapper in place of PHP's own.
	 *
	 * @param string                             $original    A file for which another one is served when it is included.
	 * @param string                             $replacement The file served instead.
	 * @param (\Closure(string): void)|null      $listing     Runs with the path before each directory is opened for listing, through PHP's own wrapper.
	 * @param (\Closure(string, string): void)|null $opening  Runs with the path and the mode before each file is opened other than for an include, through PHP's own wrapper.
	 * @param (\Closure(string, int): void)|null $looked      Runs with the path and STREAM_URL_STAT_LINK or 0 after each read of a path's status, through PHP's own wrapper.
	 */
	public static function enable( string $original = '', string $replacement = '', ?\Closure $listing = null, ?\Closure $opening = null, ?\Closure $looked = null ): void {
		self::$original    = $original;
		self::$replacement = $replacement;
		self::$listing     = $listing;
		self::$opening     = $opening;
		self::$looked      = $looked;
		self::register();
	}

	/** Gives PHP its own wrapper back, if it is not in place. */
	public static function disable(): void {
		self::$listing = null;
		self::$opening = null;
		self::$looked  = null;
		self::$order   = null;
		@stream_wrapper_restore( 'file' );
	}

	/** Registers this wrapper for file://. */
	private static function register(): void {
		stream_wrapper_unregister( 'file' );
		stream_wrapper_register( 'file', self::class );
	}

	/**
	 * Runs one operation through PHP's own wrapper.
	 *
	 * @template T
	 * @param callable(): T $operation The operation.
	 * @return T
	 */
	private static function plain( callable $operation ): mixed {
		stream_wrapper_restore( 'file' );
		try {
			return $operation();
		} finally {
			self::register();
		}
	}

	public function stream_open( string $path, string $mode, int $options ): bool {
		$include = 0 !== ( $options & self::OPEN_FOR_INCLUDE );
		if ( '' !== self::$original && $include && ( $path === self::$original || realpath( $path ) === self::$original ) ) {
			$path = self::$replacement;
		}
		$opening      = $include ? null : self::$opening;
		$this->handle = self::plain(
			static function () use ( $path, $mode, $opening ) {
				if ( null !== $opening ) {
					$opening( $path, $mode );
				}
				return @fopen( $path, $mode );
			}
		);
		return false !== $this->handle;
	}

	public function stream_read( int $count ): string|false {
		return false === $this->handle ? false : fread( $this->handle, max( 1, $count ) );
	}

	public function stream_write( string $data ): int|false {
		return false === $this->handle ? false : fwrite( $this->handle, $data );
	}

	public function stream_flush(): bool {
		return false !== $this->handle && fflush( $this->handle );
	}

	public function stream_eof(): bool {
		return false === $this->handle || feof( $this->handle );
	}

	public function stream_seek( int $offset, int $whence ): bool {
		return false !== $this->handle && 0 === fseek( $this->handle, $offset, $whence );
	}

	public function stream_tell(): int|false {
		return false === $this->handle ? false : ftell( $this->handle );
	}

	/**
	 * The stream's status.
	 *
	 * @return array<int|string, int>|false
	 */
	public function stream_stat(): array|false {
		return false === $this->handle ? false : fstat( $this->handle );
	}

	public function stream_lock( int $operation ): bool {
		return false !== $this->handle && flock( $this->handle, $operation );
	}

	public function stream_set_option( int $option, int $arg1, ?int $arg2 ): bool {
		return false;
	}

	public function stream_close(): void {
		if ( false !== $this->handle ) {
			fclose( $this->handle );
		}
	}

	/**
	 * A file's status.
	 *
	 * @param string $path  The file.
	 * @param int    $flags STREAM_URL_STAT_LINK and STREAM_URL_STAT_QUIET.
	 * @return array<int|string, int>|false
	 */
	public function url_stat( string $path, int $flags ): array|false {
		$looked = self::$looked;
		return self::plain(
			static function () use ( $path, $flags, $looked ): array|false {
				$link   = $flags & STREAM_URL_STAT_LINK;
				$status = 0 !== $link ? @lstat( $path ) : @stat( $path );
				if ( null !== $looked ) {
					$looked( $path, $link );
				}
				return $status;
			}
		);
	}

	public function unlink( string $path ): bool {
		return self::plain( static fn() => @unlink( $path ) );
	}

	public function rename( string $from, string $to ): bool {
		return self::plain( static fn() => @rename( $from, $to ) );
	}

	public function mkdir( string $path, int $mode, int $options ): bool {
		return self::plain( static fn() => @mkdir( $path, $mode, 0 !== ( $options & STREAM_MKDIR_RECURSIVE ) ) );
	}

	public function rmdir( string $path ): bool {
		return self::plain( static fn() => @rmdir( $path ) );
	}

	public function dir_opendir( string $path ): bool {
		$listing         = self::$listing;
		$this->directory = self::plain(
			static function () use ( $path, $listing ) {
				if ( null !== $listing ) {
					$listing( $path );
				}
				return @opendir( $path );
			}
		);
		$this->names     = null;
		if ( false !== $this->directory && null !== self::$order ) {
			$names = [];
			for ( $name = readdir( $this->directory ); false !== $name; $name = readdir( $this->directory ) ) {
				$names[] = $name;
			}
			$this->names = array_values( ( self::$order )( $names ) );
			$this->next  = 0;
		}
		return false !== $this->directory;
	}

	public function dir_readdir(): string|false {
		if ( null !== $this->names ) {
			return $this->names[ $this->next++ ] ?? false;
		}
		return false === $this->directory ? false : readdir( $this->directory );
	}

	public function dir_rewinddir(): bool {
		$this->next = 0;
		if ( false !== $this->directory && null === $this->names ) {
			rewinddir( $this->directory );
		}
		return true;
	}

	public function dir_closedir(): bool {
		if ( false !== $this->directory ) {
			closedir( $this->directory );
		}
		return true;
	}

	/**
	 * Changes a file's metadata (touch, chmod).
	 *
	 * @param string $path   The file.
	 * @param int    $option STREAM_META_TOUCH or STREAM_META_ACCESS.
	 * @param mixed  $value  The times or the mode.
	 */
	public function stream_metadata( string $path, int $option, mixed $value ): bool {
		return self::plain(
			static function () use ( $path, $option, $value ): bool {
				if ( STREAM_META_TOUCH === $option ) {
					return is_array( $value ) && isset( $value[0], $value[1] ) ? @touch( $path, (int) $value[0], (int) $value[1] ) : @touch( $path );
				}
				return STREAM_META_ACCESS === $option && is_int( $value ) && @chmod( $path, $value );
			}
		);
	}
}
