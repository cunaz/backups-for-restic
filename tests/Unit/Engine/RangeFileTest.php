<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Backend\Backend;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Engine\RangeFile;
use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The private file into which a restore and a check download a range of a pack (ADR 0036): it
 * holds exactly the range or is not read, it is owner-only and made anew for each range, and a
 * link or a leftover in its place is removed, never followed.
 */
final class RangeFileTest extends TestCase {

	private InMemoryBackend $backend;
	private string $directory;
	private string $path;
	private string $pack;

	protected function setUp(): void {
		$this->backend   = new InMemoryBackend();
		$this->directory = TempDir::create( 'range-file' );
		$this->path      = $this->directory . '/pack-range';
		$this->pack      = random_bytes( 100000 );
		$this->backend->objects['data'][ hash( 'sha256', $this->pack ) ] = $this->pack;
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	private function pack_name(): string {
		return hash( 'sha256', $this->pack );
	}

	/**
	 * A backend that answers a download into a file with what the given closure writes there.
	 *
	 * @param \Closure(string, int, int): void $answer Takes the file, the offset and the length.
	 */
	private static function answering( \Closure $answer ): Backend {
		return new class( $answer ) implements Backend {
			public function __construct( private readonly \Closure $answer ) {
			}

			public function create(): void {
			}

			public function size( ObjectType $type, string $name ): ?int {
				return null;
			}

			public function load( ObjectType $type, string $name, int $offset = 0, ?int $length = null ): string {
				throw new \LogicException( 'A range goes into the file.' );
			}

			public function load_to_file( ObjectType $type, string $name, int $offset, int $length, string $file ): void {
				( $this->answer )( $file, $offset, $length );
			}

			public function save( ObjectType $type, string $name, string $body ): void {
			}

			public function delete( ObjectType $type, string $name ): void {
			}

			public function list( ObjectType $type ): array {
				return [];
			}

			public function list_to_file( ObjectType $type, string $file ): void {
			}
		};
	}

	/**
	 * Asserts that a download into the file fails as a storage error of the private directory.
	 *
	 * @param \Closure(): mixed $download What downloads.
	 * @param string           $message  What the error says.
	 */
	private static function assert_refused( \Closure $download, string $message ): StorageFailed {
		try {
			$download();
		} catch ( StorageFailed $error ) {
			self::assertSame( $message, $error->getMessage() );
			self::assertSame( RangeFile::WRITE_FAILED, JobError::from_throwable( $error )->code, 'The disk of the site, not the repository.' );
			return $error;
		}
		self::fail( 'The download must be refused.' );
	}

	/**
	 * Asserts that no byte can be read: no range is open, so every byte lies outside it.
	 */
	private static function assert_unreadable( RangeFile $file ): void {
		try {
			$file->read( 0, 1 );
			self::fail( 'Nothing may be read without a range.' );
		} catch ( InvalidArgument $error ) {
			self::assertSame( 'Bytes outside the downloaded range were asked for.', $error->getMessage() );
		}
	}

	public function test_a_range_is_downloaded_into_an_owner_only_file_and_read_back_exactly(): void {
		$file = new RangeFile( $this->path );
		$file->load( $this->backend, $this->pack_name(), 1000, 50000 );
		self::assertSame( 0600, fileperms( $this->path ) & 0777 );
		self::assertSame( 50000, filesize( $this->path ) );
		self::assertSame( substr( $this->pack, 1000, 10 ), $file->read( 0, 10 ) );
		self::assertSame( substr( $this->pack, 50990, 10 ), $file->read( 49990, 10 ) );
		self::assertSame( $this->pack[1000], $file->read( 0, 1 ), 'One byte, the first.' );
		self::assertSame( $this->pack[50999], $file->read( 49999, 1 ), 'One byte, the last.' );
		self::assertSame( substr( $this->pack, 1000, 50000 ), $file->read( 0, 50000 ) );
		$context = hash_init( 'sha256' );
		$file->hash( $context );
		self::assertSame( hash( 'sha256', substr( $this->pack, 1000, 50000 ) ), hash_final( $context ) );
		// The next range replaces it.
		$file->load( $this->backend, $this->pack_name(), 0, 7 );
		self::assertSame( 7, filesize( $this->path ) );
		self::assertSame( substr( $this->pack, 0, 7 ), $file->read( 0, 7 ) );
		$file->remove();
		self::assertFileDoesNotExist( $this->path );
	}

	public function test_no_byte_outside_the_range_is_read(): void {
		$file = new RangeFile( $this->path );
		$file->load( $this->backend, $this->pack_name(), 1000, 50000 );
		foreach ( [ [ 49991, 10 ], [ -1, 2 ], [ 0, 0 ], [ 50000, 1 ] ] as [ $offset, $length ] ) {
			try {
				$file->read( $offset, $length );
				self::fail( 'Bytes outside the range must not be read.' );
			} catch ( InvalidArgument $error ) {
				self::assertSame( 'Bytes outside the downloaded range were asked for.', $error->getMessage() );
			}
		}
	}

	public function test_after_a_short_answer_nothing_is_read_from_the_file(): void {
		$file = new RangeFile( $this->path );
		try {
			$file->load( $this->backend, $this->pack_name(), 90000, 20000 );
			self::fail( 'A short answer must be refused.' );
		} catch ( BackendException $error ) {
			self::assertSame( 'The server did not return the number of bytes that were requested.', $error->getMessage() );
		}
		self::assert_unreadable( $file );
		$file->remove();
		self::assertFileDoesNotExist( $this->path );
	}

	public function test_a_file_that_does_not_hold_exactly_the_range_after_the_download_is_not_read(): void {
		foreach ( [ -1, 1 ] as $more ) {
			$file = new RangeFile( $this->path );
			self::assert_refused(
				fn () => $file->load(
					self::answering(
						fn ( string $path, int $offset, int $length ) => file_put_contents( $path, substr( $this->pack, $offset, $length + $more ) )
					),
					$this->pack_name(),
					0,
					1000
				),
				'The downloaded range is not the file that was written.'
			);
			self::assert_unreadable( $file );
		}
	}

	public function test_a_link_or_a_second_name_in_place_of_the_written_file_is_not_read(): void {
		$other = $this->directory . '/other';
		file_put_contents( $other, str_repeat( 'o', 1000 ) );
		$file = new RangeFile( $this->path );
		self::assert_refused(
			fn () => $file->load(
				self::answering(
					static function ( string $path ) use ( $other ): void {
						unlink( $path );
						symlink( $other, $path );
					}
				),
				$this->pack_name(),
				0,
				1000
			),
			'The downloaded range cannot be opened.'
		);
		self::assertSame( str_repeat( 'o', 1000 ), file_get_contents( $other ) );
		self::assert_refused(
			fn () => $file->load(
				self::answering(
					function ( string $path, int $offset, int $length ) use ( $other ): void {
						file_put_contents( $path, substr( $this->pack, $offset, $length ) );
						unlink( $other );
						link( $path, $other );
					}
				),
				$this->pack_name(),
				0,
				1000
			),
			'The downloaded range is not the file that was written.'
		);
	}

	public function test_a_write_that_fails_is_a_storage_error_of_its_own(): void {
		$file  = new RangeFile( $this->path );
		$error = self::assert_refused(
			static fn () => $file->load(
				self::answering(
					static function (): void {
						StorageFailed::raise( 'The downloaded answer could not be written completely.' );
					}
				),
				'pack',
				0,
				1000
			),
			'The next range of the pack could not be written to the private working directory.'
		);
		self::assertSame( 'The downloaded answer could not be written completely.', $error->getPrevious()?->getMessage() );
	}

	public function test_without_free_space_for_the_range_nothing_is_downloaded(): void {
		// The range twice, as a chunked answer is decoded into a copy beside it, and its framing.
		self::assertSame( 2 * 50000 + 781 + 4098, RangeFile::room( 50000 ) );
		$file  = new RangeFile( $this->path, static fn (): float => (float) ( RangeFile::room( 50000 ) - 1 ) );
		$error = self::assert_refused( fn () => $file->load( $this->backend, $this->pack_name(), 0, 50000 ), 'The private working directory has no free space for the next range of the pack.' );
		self::assertSame( RangeFile::room( 50000 ), $error->context()['bytes'] ?? null );
		self::assertSame( 0, $this->backend->requests, 'Nothing was asked of the server.' );
		self::assertFileDoesNotExist( $this->path );
		// Free space that the host does not report, or reports as no number, is not a refusal.
		foreach ( [ false, -1.0, NAN, -INF ] as $figure ) {
			$unknown = new RangeFile( $this->path, static fn (): float|false => $figure );
			$unknown->load( $this->backend, $this->pack_name(), 0, 50000 );
			self::assertSame( 50000, filesize( $this->path ) );
			$unknown->remove();
		}
		$enough = new RangeFile( $this->path, static fn (): float => (float) RangeFile::room( 50000 ) );
		$enough->load( $this->backend, $this->pack_name(), 0, 50000 );
		self::assertSame( substr( $this->pack, 0, 50000 ), $enough->read( 0, 50000 ) );
		self::assertSame( PHP_INT_MAX, RangeFile::room( PHP_INT_MAX >> 1 ), 'No more than PHP counts.' );
	}

	/**
	 * A FIFO in place of the downloaded file is refused without opening it, which would wait for a
	 * writer: the type is told from lstat() first.
	 */
	public function test_a_fifo_in_place_of_the_downloaded_file_is_refused_without_waiting_for_a_writer(): void {
		if ( ! function_exists( 'posix_mkfifo' ) ) {
			self::markTestSkipped( 'The POSIX extension is not loaded.' );
		}
		$file = new RangeFile( $this->path );
		self::assert_refused(
			fn () => $file->load(
				self::answering(
					static function ( string $path ): void {
						unlink( $path );
						self::assertTrue( posix_mkfifo( $path, 0600 ) );
					}
				),
				$this->pack_name(),
				0,
				1000
			),
			'The downloaded range cannot be opened.'
		);
		self::assert_unreadable( $file );
		$file->remove();
		self::assertFileDoesNotExist( $this->path );
	}

	/**
	 * A downloaded file that another process removed before it is opened is refused with the
	 * storage error of the file, and PHP warns of nothing: the method answers that state itself.
	 */
	public function test_a_downloaded_file_that_is_gone_before_it_is_opened_is_refused_without_a_warning(): void {
		$file     = new RangeFile( $this->path );
		$warnings = [];
		// The warnings that PHP raises; one that @ silences is none, as PHPUnit counts them: @
		// leaves only the levels that it cannot silence.
		set_error_handler(
			static function ( int $level, string $message ) use ( &$warnings ): bool {
				if ( 0 !== ( error_reporting() & ~( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR ) ) ) {
					$warnings[] = $message;
				}
				return true;
			}
		);
		try {
			self::assert_refused(
				fn () => $file->load(
					self::answering(
						static function ( string $path ): void {
							unlink( $path );
						}
					),
					$this->pack_name(),
					0,
					1000
				),
				'The downloaded range cannot be opened.'
			);
		} finally {
			restore_error_handler();
		}
		self::assertSame( [], $warnings );
		self::assert_unreadable( $file );
	}

	/**
	 * What a request killed while it decoded a chunked answer left beside the file, its decoded
	 * copy, is removed with the file, so that the next chunked answer can be decoded.
	 */
	public function test_the_decoded_copy_that_a_killed_request_left_is_removed_with_the_file(): void {
		file_put_contents( $this->path . '.decoded', 'sealed bytes of a killed request' );
		$file = new RangeFile( $this->path );
		$file->load( $this->backend, $this->pack_name(), 0, 10 );
		self::assertFileDoesNotExist( $this->path . '.decoded', 'Removed before the download.' );
		file_put_contents( $this->path . '.decoded', 'sealed bytes of a killed request' );
		$file->remove();
		self::assertFileDoesNotExist( $this->path . '.decoded', 'And when the file goes.' );
		self::assertFileDoesNotExist( $this->path );
	}

	/**
	 * The room of a range: the answer as the client writes it, up to the range, a byte, a page and
	 * a 64th of the range, and the copy that a chunked answer is decoded into, up to the range and
	 * a byte; for a group of 16 MiB 33,820,674 bytes. Up to the largest length whose room is a
	 * figure; above it the largest figure.
	 */
	public function test_the_room_of_a_range_is_twice_its_length_and_its_framing_up_to_the_largest_figure(): void {
		self::assertSame( ( 1000 + 1 + 4096 + 15 ) + ( 1000 + 1 ), RangeFile::room( 1000 ) );
		self::assertSame( 33820674, RangeFile::room( 16 * 1048576 ) );
		$largest = intdiv( PHP_INT_MAX - 4098, 3 );
		self::assertSame( 2 * $largest + intdiv( $largest, 64 ) + 4098, RangeFile::room( $largest ) );
		self::assertSame( PHP_INT_MAX, RangeFile::room( $largest + 1 ) );
		self::assertSame( PHP_INT_MAX, RangeFile::room( PHP_INT_MAX ) );
	}

	/**
	 * What PHP remembers of an earlier look at the path is dropped before the file is removed: a
	 * link there that another process removed since is not taken for one that is still there.
	 */
	public function test_a_link_that_another_process_removed_since_php_looked_is_not_removed_again(): void {
		// Loaded first: PHP remembers one look at a time, and loading the class looks at others.
		self::assertSame( 6113, RangeFile::room( 1000 ) );
		symlink( $this->directory . '/elsewhere', $this->path );
		self::assertTrue( is_link( $this->path ) );
		self::remove_elsewhere( $this->path );
		RangeFile::discard( $this->path );
		self::assertFalse( is_link( $this->path ) );
	}

	/**
	 * What PHP remembers of an earlier look at the path is dropped before the downloaded file is
	 * opened: a file that another process put in its place since, holding exactly the range, is
	 * the file at the path, and it is read.
	 */
	public function test_the_downloaded_file_is_looked_at_as_it_is_now_not_as_php_last_saw_it(): void {
		$range = substr( $this->pack, 0, 1000 );
		file_put_contents( $this->directory . '/other', $range );
		$file = new RangeFile(
			$this->path,
			static fn (): float => 1000000.0
		);
		$file->load(
			self::answering(
				function ( string $path ) use ( $range ): void {
					file_put_contents( $path, str_repeat( 'x', 1000 ) );
					self::assertFalse( is_link( $path ) );
					$process = proc_open( [ 'mv', '-f', $this->directory . '/other', $path ], [], $pipes );
					self::assertIsResource( $process );
					self::assertSame( 0, proc_close( $process ) );
				}
			),
			$this->pack_name(),
			0,
			1000
		);
		self::assertSame( $range, $file->read( 0, 1000 ) );
	}

	/**
	 * Removes a path in another process, as PHP's stat cache does not see it go.
	 */
	private static function remove_elsewhere( string $path ): void {
		$process = proc_open( [ 'rm', '-f', $path ], [], $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ) );
	}

	/**
	 * On a file system where chmod() changes nothing, the file is owner-only by the mask under
	 * which it was created.
	 */
	#[RunInSeparateProcess]
	public function test_the_file_is_owner_only_by_its_mask_where_chmod_changes_nothing(): void {
		require dirname( __DIR__, 2 ) . '/Fixtures/chmod-unchanged.php';
		$umask = umask( 0022 );
		try {
			$file = new RangeFile( $this->path, static fn (): float => 1000000.0 );
			$file->load( $this->backend, $this->pack_name(), 0, 10 );
			self::assertSame( 0600, fileperms( $this->path ) & 0777 );
		} finally {
			umask( $umask );
		}
	}

	/** A file whose mode cannot be set is not downloaded into. */
	#[RunInSeparateProcess]
	public function test_a_file_whose_mode_cannot_be_set_is_refused(): void {
		require dirname( __DIR__, 2 ) . '/Fixtures/chmod-failing.php';
		$file = new RangeFile( $this->path, static fn (): float => 1000000.0 );
		self::assert_refused( fn () => $file->load( $this->backend, $this->pack_name(), 0, 10 ), 'The file for the next range of the pack cannot be created.' );
		self::assertSame( 0, $this->backend->requests );
	}

	/**
	 * A file put in place of the downloaded one between its check and its opening, on the same
	 * file system, is refused: device and inode are compared, not the device alone.
	 */
	#[RunInSeparateProcess]
	public function test_a_file_put_in_place_between_the_check_and_the_opening_is_refused(): void {
		require dirname( __DIR__, 2 ) . '/Fixtures/fopen-swap.php';
		$file = new RangeFile( $this->path, static fn (): float => 1000000.0 );
		self::assert_refused(
			fn () => $file->load(
				self::answering(
					function ( string $path ): void {
						file_put_contents( $path, substr( $this->pack, 0, 100 ) );
						file_put_contents( $path . '.swap', substr( $this->pack, 0, 100 ) );
					}
				),
				$this->pack_name(),
				0,
				100
			),
			'The downloaded range is not the file that was written.'
		);
	}

	/** The mode of the downloaded file does not matter, only that it is a regular file. */
	public function test_a_downloaded_file_of_another_mode_is_read(): void {
		$file = new RangeFile( $this->path, static fn (): float => 1000000.0 );
		$file->load(
			self::answering(
				function ( string $path ): void {
					file_put_contents( $path, substr( $this->pack, 0, 100 ) );
					chmod( $path, 0601 );
				}
			),
			$this->pack_name(),
			0,
			100
		);
		self::assertSame( substr( $this->pack, 0, 100 ), $file->read( 0, 100 ) );
	}

	public function test_no_free_space_at_all_is_a_refusal_and_without_a_figure_the_host_is_asked(): void {
		$none = new RangeFile( $this->path, static fn (): float => 0.0 );
		self::assert_refused( fn () => $none->load( $this->backend, $this->pack_name(), 0, 1 ), 'The private working directory has no free space for the next range of the pack.' );
		// The host's own figure (disk_free_space()): no disk has room for a range of 4 EiB.
		$host = new RangeFile( $this->path );
		self::assert_refused( fn () => $host->load( $this->backend, $this->pack_name(), 0, PHP_INT_MAX >> 1 ), 'The private working directory has no free space for the next range of the pack.' );
		self::assertSame( 0, $this->backend->requests, 'Nothing was asked of the server.' );
		self::assertFileDoesNotExist( $this->path );
	}

	public function test_the_file_is_made_owner_only_and_the_process_keeps_its_mask(): void {
		$umask = umask( 0022 );
		try {
			$file = new RangeFile( $this->path );
			$file->load( $this->backend, $this->pack_name(), 0, 10 );
			self::assertSame( 0600, fileperms( $this->path ) & 0777 );
			self::assertSame( 0022, umask(), 'The mask of the process is the one before.' );
		} finally {
			umask( $umask );
		}
	}

	/**
	 * An error handler that throws, as some plugins install one, turns the warning of a file that
	 * cannot be made into an exception inside the creation: the mask of the process is the one
	 * before all the same.
	 */
	public function test_the_process_keeps_its_mask_when_an_error_handler_throws_at_the_creation(): void {
		$umask = umask( 0022 );
		set_error_handler(
			static function ( int $severity, string $message ): never {
				throw new \ErrorException( $message, 0, $severity );
			}
		);
		try {
			$file = new RangeFile( $this->directory . '/missing/pack-range', static fn (): float => 1000000.0 );
			try {
				$file->load( $this->backend, $this->pack_name(), 0, 10 );
				self::fail( 'The file cannot be made in a directory that does not exist.' );
			} catch ( \ErrorException $error ) {
				self::assertStringContainsString( 'fopen', $error->getMessage() );
			}
			self::assertSame( 0022, umask(), 'The mask of the process is the one before.' );
		} finally {
			restore_error_handler();
			umask( $umask );
		}
	}

	/**
	 * A host that lists disk_free_space() in disable_functions: the function counts as undefined
	 * and is not called, and the range is downloaded without the check of the free space, as
	 * every write is checked all the same.
	 */
	#[RunInSeparateProcess]
	public function test_where_disk_free_space_is_disabled_the_range_is_read_without_the_check(): void {
		require dirname( __DIR__, 2 ) . '/Fixtures/disabled-functions.php';
		$file = new RangeFile( $this->path );
		$file->load( $this->backend, $this->pack_name(), 100, 50 );
		self::assertSame( substr( $this->pack, 100, 50 ), $file->read( 0, 50 ) );
		self::assertSame( 1, $this->backend->requests );
	}

	/**
	 * The file is read without PHP's read buffer: reading a few bytes takes no more than their
	 * string, not the 8 KiB that PHP otherwise reads ahead into a buffer of the stream.
	 */
	#[RunInSeparateProcess]
	public function test_reading_a_few_bytes_takes_no_buffer_of_the_stream(): void {
		$file = new RangeFile( $this->path, static fn (): float => 1000000.0 );
		$file->load( $this->backend, $this->pack_name(), 0, 20000 );
		$before = memory_get_usage();
		$bytes  = $file->read( 300, 100 );
		$grown  = memory_get_usage() - $before;
		self::assertSame( substr( $this->pack, 300, 100 ), $bytes );
		self::assertLessThan( 1024, $grown, 'The string of 100 bytes, and no buffer of 8 KiB.' );
	}

	public function test_after_a_download_that_fails_nothing_of_the_range_before_is_read(): void {
		$free = 1000000.0;
		$file = new RangeFile(
			$this->path,
			static function () use ( &$free ): float {
				return $free;
			}
		);
		$file->load( $this->backend, $this->pack_name(), 0, 50000 );
		try {
			$file->load( $this->backend, $this->pack_name(), 90000, 20000 );
			self::fail( 'A short answer must be refused.' );
		} catch ( BackendException ) {
			self::assert_unreadable( $file );
		}
		$file->load( $this->backend, $this->pack_name(), 0, 50000 );
		$free = 0.0;
		self::assert_refused( fn () => $file->load( $this->backend, $this->pack_name(), 0, 50000 ), 'The private working directory has no free space for the next range of the pack.' );
		self::assert_unreadable( $file );
	}

	public function test_a_file_cut_short_after_it_was_opened_is_not_read_past_its_end(): void {
		$file = new RangeFile( $this->path );
		$file->load( $this->backend, $this->pack_name(), 0, 50000 );
		// Its name and its inode stay, most of its bytes do not.
		$cut = fopen( $this->path, 'r+b' );
		self::assertNotFalse( $cut );
		ftruncate( $cut, 100 );
		fclose( $cut );
		self::assert_refused( fn () => $file->read( 0, 1000 ), 'The downloaded range cannot be read back.' );
		self::assert_refused( fn () => $file->hash( hash_init( 'sha256' ) ), 'The downloaded range cannot be read back.' );
		self::assertSame( substr( $this->pack, 0, 100 ), $file->read( 0, 100 ), 'What is left is read as it is.' );
	}

	public function test_a_link_in_place_of_the_file_is_removed_and_not_followed(): void {
		$outside = TempDir::create( 'range-file-outside' );
		try {
			file_put_contents( $outside . '/kept', 'not to be written' );
			symlink( $outside . '/kept', $this->path );
			$file = new RangeFile( $this->path );
			$file->load( $this->backend, $this->pack_name(), 0, 1000 );
			self::assertFalse( is_link( $this->path ) );
			self::assertSame( substr( $this->pack, 0, 1000 ), file_get_contents( $this->path ) );
			self::assertSame( 'not to be written', file_get_contents( $outside . '/kept' ) );
			// A link to nowhere, as a killed request can leave one, is removed as well.
			$file->remove();
			symlink( $outside . '/gone', $this->path );
			RangeFile::discard( $this->path );
			self::assertFalse( is_link( $this->path ) );
			self::assertFileDoesNotExist( $outside . '/gone' );
		} finally {
			TempDir::remove( $outside );
		}
	}

	public function test_what_a_killed_request_left_is_replaced_by_a_new_owner_only_file(): void {
		file_put_contents( $this->path, str_repeat( 'l', 300000 ) );
		chmod( $this->path, 0644 );
		$left = fopen( $this->path, 'rb' );
		self::assertNotFalse( $left );
		try {
			$file = new RangeFile( $this->path );
			$file->load( $this->backend, $this->pack_name(), 10, 100 );
			clearstatcache();
			self::assertSame( 0600, fileperms( $this->path ) & 0777 );
			self::assertSame( substr( $this->pack, 10, 100 ), file_get_contents( $this->path ) );
			// Made anew, not written into: the file that was left has no name any more and its bytes.
			self::assertSame( 0, fstat( $left )['nlink'] ?? null );
			self::assertSame( str_repeat( 'l', 300000 ), stream_get_contents( $left ) );
		} finally {
			fclose( $left );
		}
	}

	public function test_a_file_that_cannot_be_made_is_a_storage_error_of_its_own(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestIncomplete( 'Root can write everywhere; a file that cannot be made cannot be observed.' );
		}
		chmod( $this->directory, 0500 );
		// fopen() warns of the directory it cannot write to; the refusal is what counts.
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			$file = new RangeFile( $this->path );
			self::assert_refused( fn () => $file->load( $this->backend, $this->pack_name(), 0, 10 ), 'The file for the next range of the pack cannot be created.' );
		} finally {
			restore_error_handler();
			chmod( $this->directory, 0700 );
		}
		self::assertSame( 0, $this->backend->requests, 'Nothing was asked of the server.' );
		self::assertFileDoesNotExist( $this->path );
	}

	public function test_a_directory_in_place_of_the_file_is_refused(): void {
		mkdir( $this->path, 0700 );
		$file = new RangeFile( $this->path );
		self::assert_refused( fn () => $file->load( $this->backend, $this->pack_name(), 0, 10 ), 'The file of an earlier range of a pack cannot be removed.' );
		self::assertDirectoryExists( $this->path );
		self::assertSame( 0, $this->backend->requests );
	}

	public function test_removing_closes_and_deletes_the_file_and_may_be_repeated(): void {
		$file = new RangeFile( $this->path );
		$file->remove();
		$file->load( $this->backend, $this->pack_name(), 0, 10 );
		$file->remove();
		self::assertFileDoesNotExist( $this->path );
		$file->remove();
		RangeFile::discard( $this->path );
		self::assert_unreadable( $file );
	}
}
