<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Backend\Http\StreamedBody;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\IndexCache;
use BackupsForRestic\Engine\Locking;
use BackupsForRestic\Engine\RangeFile;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Engine\Restore\Files;
use BackupsForRestic\Engine\Restore\RestoreRun;
use BackupsForRestic\Engine\Restore\State;
use BackupsForRestic\Exception\AuthenticationFailed;
use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\LockConflict;
use BackupsForRestic\Exception\RepositoryChanged;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Support\GoJson;
use BackupsForRestic\Support\GoQuote;
use BackupsForRestic\Support\Throttle;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\HookedBackend;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class RestoreRunTest extends TestCase {

	private InMemoryBackend $backend;
	private Repository $repository;
	private BlobStore $store;
	private FrozenClock $clock;
	private string $scratch;
	private string $target;
	private string $work;

	protected function setUp(): void {
		$this->backend    = new InMemoryBackend();
		$this->repository = Repository::initialize( $this->backend, 'test password', new Identity( 'example.test' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$this->store      = new BlobStore( $this->repository, new IndexSet() );
		$this->clock      = new FrozenClock();
		$this->scratch    = TempDir::create( 'restore-run' );
		$this->target     = $this->scratch . '/target';
		$this->work       = $this->scratch . '/work';
		mkdir( $this->target, 0700 );
		mkdir( $this->work, 0700 );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->scratch );
	}

	private function file( string $name, string $body, int $repeat = 1, int $mode = 0644 ): Node {
		$blob = $this->store->save( BlobType::Data, $body );
		return new Node( $name, NodeType::File, $mode, '2026-01-01T00:00:00Z', size: strlen( $body ) * $repeat, content: array_fill( 0, $repeat, $blob ) );
	}

	/** @param list<Node> $nodes */
	private function directory( string $name, array $nodes ): Node {
		usort( $nodes, static fn ( Node $a, Node $b ): int => strcmp( $a->name, $b->name ) );
		return new Node( $name, NodeType::Dir, 0755, '2026-01-01T00:00:00Z', subtree: $this->store->save( BlobType::Tree, TreeCodec::encode( $nodes ) ) );
	}

	/** @param list<Node> $nodes */
	private function snapshot( array $nodes ): Id {
		$root = $this->directory( 'root', $nodes );
		self::assertNotNull( $root->subtree );
		$this->store->flush();
		$this->store->write_index();
		return $this->repository->save_unpacked( ObjectType::Snapshots, ( new Snapshot( '2026-01-01T00:00:00Z', $root->subtree, [ '/' ] ) )->to_json() );
	}

	/** @param list<string> $paths */
	private function start( Id $snapshot, array $paths = [ '/' ], ?Repository $repository = null, ?\Closure $space = null, ?Throttle $throttle = null ): RestoreRun {
		return RestoreRun::start( $repository ?? $this->repository, $snapshot, $this->target, $this->work, $paths, new Identity( 'example.test' ), $this->clock, $throttle, $space );
	}

	private function finish( RestoreRun $run, bool $resume = true ): RestoreRun {
		for ( $steps = 0; $steps < 1000; ++$steps ) {
			if ( $run->advance( 0.0 ) ) {
				return $run;
			}
			if ( $resume ) {
				$run = RestoreRun::resume( $this->repository, $this->work, $this->clock );
			}
		}
		self::fail( 'The restore did not make bounded forward progress.' );
	}

	private function plan( RestoreRun $run ): void {
		for ( $steps = 0; $steps < 1000; ++$steps ) {
			if ( 'plan' !== $run->progress()['phase'] ) {
				break;
			}
			self::assertFalse( $run->advance( 0.0 ) );
			self::assertSame( [], TempDir::describe( $this->target ), 'Planning must not write payload entries.' );
		}
		self::assertSame( 'restore', $run->progress()['phase'] );
	}

	private function repeated_file(): Id {
		return $this->snapshot( [ $this->file( 'repeated.txt', 'abc', 3 ) ] );
	}

	public function test_start_and_resume_do_not_read_the_repository_before_taking_a_lock(): void {
		$snapshot = $this->repeated_file();
		$requests = $this->backend->requests;
		$run      = $this->start( $snapshot );
		$again    = RestoreRun::resume( $this->repository, $this->work, $this->clock );
		self::assertSame( $requests, $this->backend->requests );
		self::assertSame( $run->progress(), $again->progress() );
		self::assertSame( [], TempDir::describe( $this->target ) );
	}

	public function test_multiple_overlapping_selections_preserve_their_original_paths(): void {
		$snapshot = $this->snapshot(
			[
				$this->directory( 'alpha', [ $this->file( 'same.txt', 'first' ), $this->file( 'unselected', 'omit' ) ] ),
				$this->directory( 'beta', [ $this->file( 'same.txt', 'second' ) ] ),
				$this->file( 'unselected', 'omit' ),
			]
		);
		$run      = $this->start( $snapshot, [ '/alpha/same.txt', '/beta/same.txt', '/beta', '/alpha/same.txt' ] );
		$this->plan( $run );
		self::assertSame( 2, $run->progress()['total_files'] );
		self::assertSame( 11, $run->progress()['total_bytes'] );
		$run = $this->finish( $run );
		self::assertSame( 'first', file_get_contents( $this->target . '/alpha/same.txt' ) );
		self::assertSame( 'second', file_get_contents( $this->target . '/beta/same.txt' ) );
		self::assertFileDoesNotExist( $this->target . '/alpha/unselected' );
		self::assertFileDoesNotExist( $this->target . '/unselected' );
		self::assertSame( 11, $run->progress()['bytes'] );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
		self::assertTrue( RestoreRun::resume( $this->repository, $this->work, $this->clock )->advance( 0.0 ) );
	}

	public function test_a_large_file_is_planned_in_bounded_ticks_without_publishing_partial_totals(): void {
		$name     = "large-\xe9";
		$snapshot = $this->snapshot( [ $this->file( $name, 'abc', 300 ) ] );
		$pauses   = 0;
		$throttle = new Throttle(
			0.0,
			0.0,
			static fn (): float => 1.0,
			static function () use ( &$pauses ): void {
				if ( ++$pauses > 129 ) {
					throw new \RuntimeException( 'A planning tick exceeded its bounded work.' );
				}
			}
		);
		$run      = $this->start( $snapshot, [ '/' . $name ], throttle: $throttle );
		foreach ( [ 128, 256 ] as $blobs ) {
			$pauses = 0;
			self::assertFalse( $run->advance( 0.0 ) );
			self::assertSame( 0, $run->progress()['total_files'] );
			self::assertSame( 0, $run->progress()['total_bytes'] );
			self::assertSame( [], TempDir::describe( $this->target ) );
			$state = Files::read( $this->work );
			self::assertSame(
				[
					'path'  => $name,
					'blob'  => $blobs,
					'bytes' => $blobs * 3,
				],
				$state->planning
			);
			self::assertSame( 0, $state->planned_entries );
			self::assertSame( [], $state->found );
			$run = RestoreRun::resume( $this->repository, $this->work, $this->clock, $throttle );
		}
		$pauses = 0;
		self::assertFalse( $run->advance( 0.0 ) );
		self::assertNull( Files::read( $this->work )->planning );
		self::assertSame( 1, $run->progress()['total_files'] );
		self::assertSame( 900, $run->progress()['total_bytes'] );
		$run = RestoreRun::resume( $this->repository, $this->work, $this->clock );
		self::assertTrue( $run->advance( INF ) );
		self::assertSame( str_repeat( 'abc', 300 ), file_get_contents( $this->target . '/' . $name ) );
		self::assertSame( 1, $run->progress()['files'] );
		self::assertSame( 900, $run->progress()['bytes'] );
	}

	public function test_a_restore_rests_after_every_blob_it_writes(): void {
		$content  = [ $this->store->save( BlobType::Data, 'one' ), $this->store->save( BlobType::Data, 'two' ), $this->store->save( BlobType::Data, 'six' ) ];
		$snapshot = $this->snapshot( [ new Node( 'three.bin', NodeType::File, 0644, '2026-01-01T00:00:00Z', size: 9, content: $content ) ] );
		$this->plan( $this->start( $snapshot ) );
		$target     = $this->target . '/three.bin';
		$sizes      = [];
		$throttle   = new Throttle(
			0.0,
			0.0,
			static fn (): float => 1.0,
			static function () use ( $target, &$sizes ): void {
				clearstatcache( true, $target );
				$sizes[] = is_file( $target ) ? filesize( $target ) : null;
			}
		);
		$range      = $this->range_file();
		$downloads  = 0;
		$repository = $this->hooked(
			static function ( string $method, ?ObjectType $type ) use ( $range, &$downloads ): void {
				clearstatcache();
				if ( 'load' === $method && ObjectType::Data === $type && is_file( $range ) ) {
					++$downloads;
				}
			}
		);
		self::assertTrue( RestoreRun::resume( $repository, $this->work, $this->clock, $throttle )->advance( INF ) );
		self::assertSame( 'onetwosix', file_get_contents( $target ) );
		// The three blobs are one group, downloaded in one range of the pack; the run rests after
		// each blob, with three and six bytes written.
		self::assertSame( 1, $downloads, 'One range holds the three blobs.' );
		self::assertSame( [ 3, 6, 9 ], array_values( array_unique( array_filter( $sizes, 'is_int' ) ) ) );
	}

	public function test_interrupted_planning_replays_only_the_uncommitted_blob_batch(): void {
		$run = $this->start( $this->snapshot( [ $this->file( 'large', 'abc', 300 ) ] ) );
		$run->advance( 0.0 );
		$before = Files::read( $this->work )->planning;
		self::assertNotNull( $before );
		$pauses   = 0;
		$throttle = new Throttle(
			0.0,
			0.0,
			static fn (): float => 1.0,
			function () use ( &$pauses ): void {
				if ( 1 === ++$pauses ) {
					$this->clock->advance( Locking::REFRESH_AFTER_SECONDS );
				}
				if ( 20 === $pauses ) {
					throw new \RuntimeException( 'Interrupted a later planning batch.' );
				}
			}
		);
		$run      = RestoreRun::resume( $this->repository, $this->work, $this->clock, $throttle );
		try {
			$run->advance( 0.0 );
			self::fail( 'The interruption must reach the caller.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Interrupted a later planning batch.', $error->getMessage() );
		}
		self::assertSame( $before, Files::read( $this->work )->planning );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
		$run = RestoreRun::resume( $this->repository, $this->work, $this->clock );
		self::assertTrue( $run->advance( INF ) );
		self::assertSame( 1, $run->progress()['total_files'] );
		self::assertSame( 900, $run->progress()['total_bytes'] );
		self::assertSame( str_repeat( 'abc', 300 ), file_get_contents( $this->target . '/large' ) );
	}

	public function test_missing_later_selection_refuses_all_payload_writes(): void {
		$run = $this->start( $this->repeated_file(), [ '/repeated.txt', '/z-missing' ] );
		try {
			$run->advance( INF );
			self::fail( 'Missing selections must not silently restore a subset.' );
		} catch ( InvalidArgument $error ) {
			self::assertStringContainsString( 'does not exist', $error->getMessage() );
			self::assertSame( 'restore_path_missing', JobError::from_throwable( $error )->code );
		}
		self::assertSame( [], TempDir::describe( $this->target ) );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	/** @return iterable<string, array{float}> */
	public static function insufficient_space(): iterable {
		yield 'full' => [ 0.0 ];
		yield 'data-only' => [ 9.0 ];
	}

	#[DataProvider( 'insufficient_space' )]
	public function test_disk_space_preflight_prevents_payload_writes( float $free ): void {
		$run = $this->start( $this->repeated_file(), space: static fn (): float => $free );
		try {
			$run->advance( INF );
			self::fail( 'Staging must have a known reserve beyond the logical file size.' );
		} catch ( StorageFailed $error ) {
			self::assertStringContainsString( 'free space', $error->getMessage() );
			self::assertSame( 'staging_space', JobError::from_throwable( $error )->code, 'Too little space is a local problem, not damage in the repository.' );
		}
		self::assertSame( [], TempDir::describe( $this->target ) );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	/** @return iterable<string, array{float|false}> */
	public static function unknown_space(): iterable {
		yield 'not reported' => [ false ];
		yield 'infinity' => [ INF ];
		yield 'not-a-number' => [ NAN ];
		yield 'negative' => [ -1.0 ];
	}

	#[DataProvider( 'unknown_space' )]
	public function test_free_space_that_the_host_does_not_report_is_unknown_and_the_restore_goes_on( float|false $free ): void {
		$run = $this->finish( $this->start( $this->repeated_file(), space: static fn (): float|false => $free ), false );

		self::assertTrue( $run->space_unknown() );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
		self::assertTrue( RestoreRun::resume( $this->repository, $this->work, $this->clock )->space_unknown(), 'The checkpoint keeps the note for the job.' );
	}

	public function test_known_free_space_that_suffices_leaves_no_note(): void {
		$run = $this->finish( $this->start( $this->repeated_file(), space: static fn (): float => 1073741824.0 ), false );

		self::assertFalse( $run->space_unknown() );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
	}

	public function test_working_filesystem_space_is_checked_separately(): void {
		$run = $this->start( $this->repeated_file(), space: fn ( string $path ): float => $this->work === $path ? 0.0 : 1073741824.0 );
		try {
			$run->advance( INF );
			self::fail( 'The report needs room of its own.' );
		} catch ( StorageFailed $error ) {
			self::assertStringContainsString( 'working filesystem', $error->getMessage() );
			self::assertSame( 'staging_space', JobError::from_throwable( $error )->code );
		}
	}

	public function test_a_host_that_disables_the_free_space_function_restores_with_the_space_unknown(): void {
		$scratch = $this->scratch . '/disabled';
		mkdir( $scratch, 0700 );
		$script = $scratch . '/restore.php';
		file_put_contents(
			$script,
			<<<'PHP'
			<?php
			declare( strict_types=1 );
			define( 'ABSPATH', $argv[1] . '/' );
			require $argv[1] . '/vendor/autoload.php';
			use BackupsForRestic\Backend\ObjectType;
			use BackupsForRestic\Crypto\ScryptParameters;
			use BackupsForRestic\Crypto\SystemRandom;
			use BackupsForRestic\Engine\BlobStore;
			use BackupsForRestic\Engine\Identity;
			use BackupsForRestic\Engine\Repository;
			use BackupsForRestic\Engine\Restore\RestoreRun;
			use BackupsForRestic\Format\BlobType;
			use BackupsForRestic\Format\Index\IndexSet;
			use BackupsForRestic\Format\Snapshot;
			use BackupsForRestic\Format\Tree\Node;
			use BackupsForRestic\Format\Tree\NodeType;
			use BackupsForRestic\Format\Tree\TreeCodec;
			use BackupsForRestic\Tests\Support\FrozenClock;
			use BackupsForRestic\Tests\Support\InMemoryBackend;
			$repository = Repository::initialize( new InMemoryBackend(), 'test password', new Identity( 'example.test' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
			$store      = new BlobStore( $repository, new IndexSet() );
			$body       = 'Restored on a host without disk_free_space().';
			$file       = new Node( 'file.txt', NodeType::File, 0644, '2026-01-01T00:00:00Z', size: strlen( $body ), content: [ $store->save( BlobType::Data, $body ) ] );
			$tree       = $store->save( BlobType::Tree, TreeCodec::encode( [ $file ] ) );
			$store->flush();
			$store->write_index();
			$snapshot = $repository->save_unpacked( ObjectType::Snapshots, ( new Snapshot( '2026-01-01T00:00:00Z', $tree, [ '/' ] ) )->to_json() );
			mkdir( $argv[2] . '/target', 0700 );
			mkdir( $argv[2] . '/work', 0700 );
			RestoreRun::start( $repository, $snapshot, $argv[2] . '/target', $argv[2] . '/work', [ '/' ], new Identity( 'example.test' ), new FrozenClock() );
			// The next request resumes the run, as one under another PHP configuration would.
			$run = RestoreRun::resume( $repository, $argv[2] . '/work', new FrozenClock() );
			echo json_encode( [ 'disabled' => ! function_exists( 'disk_free_space' ), 'complete' => $run->advance( INF ), 'unknown' => $run->space_unknown(), 'content' => file_get_contents( $argv[2] . '/target/file.txt' ) ] );
			PHP
		);
		$process = proc_open(
			[ PHP_BINARY, '-d', 'disable_functions=disk_free_space', '-d', 'display_errors=stderr', $script, dirname( __DIR__, 3 ), $scratch ],
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		$errors = (string) stream_get_contents( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), $output . $errors );

		self::assertSame(
			[
				'disabled' => true,
				'complete' => true,
				'unknown'  => true,
				'content'  => 'Restored on a host without disk_free_space().',
			],
			json_decode( $output, true ),
			$output . $errors
		);
	}

	/**
	 * Restores a file of four equal blobs of 16 KiB, each a group of its own, while no file may grow
	 * beyond the given bytes, as a full disk or a quota refuses a write, and gives what ended it.
	 *
	 * @param int $limit Bytes a file may hold.
	 */
	private function restore_with_file_size_limit( int $limit ): StorageFailed {
		$run = $this->start( $this->snapshot( [ $this->file( 'large.bin', str_repeat( 'x', 16384 ), 4 ) ] ), space: static fn (): float => 1073741824.0 );
		$this->plan( $run );
		$limits  = posix_getrlimit();
		$soft    = is_int( $limits['soft filesize'] ) ? $limits['soft filesize'] : POSIX_RLIMIT_INFINITY;
		$hard    = is_int( $limits['hard filesize'] ) ? $limits['hard filesize'] : POSIX_RLIMIT_INFINITY;
		$handler = pcntl_signal_get_handler( SIGXFSZ );
		pcntl_signal( SIGXFSZ, SIG_IGN );
		self::assertTrue( posix_setrlimit( POSIX_RLIMIT_FSIZE, $limit, $hard ) );
		set_error_handler( static fn (): bool => true, E_WARNING | E_NOTICE );
		try {
			$run->advance( INF );
		} catch ( StorageFailed $error ) {
			return $error;
		} finally {
			restore_error_handler();
			posix_setrlimit( POSIX_RLIMIT_FSIZE, $soft, $hard );
			pcntl_signal( SIGXFSZ, $handler );
			self::assertSame( [], $this->backend->list( ObjectType::Locks ), 'The lock is released.' );
			self::assertFileDoesNotExist( $this->work . '/' . RestoreRun::RANGE_FILE );
		}
		self::fail( 'A refused write must stop the restore.' );
	}

	#[RunInSeparateProcess]
	public function test_a_write_that_the_file_system_refuses_is_a_local_storage_failure(): void {
		if ( ! function_exists( 'posix_setrlimit' ) || ! function_exists( 'pcntl_signal_get_handler' ) || ! defined( 'POSIX_RLIMIT_FSIZE' ) ) {
			self::markTestSkipped( 'This failure injection needs POSIX file-size limits and signals.' );
		}
		// The range of a blob, 16,416 bytes, fits; the staged file may not grow beyond its first blob and a part.
		$error = $this->restore_with_file_size_limit( 20000 );
		self::assertSame( 'staging_write', JobError::from_throwable( $error )->code, 'The user is told about the disk, not about damage in the repository.' );
		self::assertSame( 20000, filesize( $this->target . '/large.bin' ) );
	}

	#[RunInSeparateProcess]
	public function test_a_range_that_the_file_system_refuses_to_write_is_a_storage_failure_of_its_own(): void {
		if ( ! function_exists( 'posix_setrlimit' ) || ! function_exists( 'pcntl_signal_get_handler' ) || ! defined( 'POSIX_RLIMIT_FSIZE' ) ) {
			self::markTestSkipped( 'This failure injection needs POSIX file-size limits and signals.' );
		}
		// Not even the range of one blob, 16,416 bytes, may be written into the private file.
		$error = $this->restore_with_file_size_limit( 16000 );
		self::assertSame( RangeFile::WRITE_FAILED, JobError::from_throwable( $error )->code, 'The disk, not the repository.' );
		self::assertSame( 'The next range of the pack could not be written to the private working directory.', $error->getMessage() );
		self::assertSame( 0, filesize( $this->target . '/large.bin' ), 'Nothing of the blob was staged.' );
	}

	/**
	 * Flips a bit in the ciphertext of every data blob, so that opening it fails its authentication.
	 */
	private function damage_data_blobs(): void {
		foreach ( array_keys( $this->backend->list( ObjectType::Index ) ) as $name ) {
			foreach ( IndexFile::decode( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) ) ) as $pack => $entries ) {
				foreach ( $entries as $entry ) {
					if ( BlobType::Data === $entry->type ) {
						$at = $entry->offset + 20;
						$this->backend->objects['data'][ $pack ][ $at ] = chr( ord( $this->backend->objects['data'][ $pack ][ $at ] ) ^ 1 );
					}
				}
			}
		}
	}

	/** The private file of the ranges in the working directory. */
	private function range_file(): string {
		return $this->work . '/' . RestoreRun::RANGE_FILE;
	}

	/**
	 * A restore of one file whose plan is made, so that its next step downloads.
	 *
	 * @param Repository|null $repository The repository as the run opens it; the test's own if null.
	 */
	private function planned( string $name = 'a.bin', ?Repository $repository = null ): RestoreRun {
		$run = $this->start( $this->snapshot( [ $this->file( $name, random_bytes( 3000 ) ) ] ), repository: $repository );
		$this->plan( $run );
		return $run;
	}

	/**
	 * The repository as a run opens it, with a hook that sees every request first.
	 *
	 * @param \Closure(string, ?ObjectType, string, int, ?int): void $hook Sees the method, type, name and, for loads, the range.
	 */
	private function hooked( \Closure $hook ): Repository {
		return Repository::open( new HookedBackend( $this->backend, $hook ), $this->repository->master_key(), new SystemRandom() );
	}

	/**
	 * A hook that puts a directory in place of the copy that a chunked answer is decoded into,
	 * once a range goes into the private file: the file can then not be removed.
	 *
	 * @param bool $placed Set once the directory is there.
	 * @return \Closure(string, ?ObjectType): void
	 */
	private function blocking_removal( bool &$placed ): \Closure {
		$range = $this->range_file();
		return static function ( string $method, ?ObjectType $type ) use ( $range, &$placed ): void {
			clearstatcache();
			if ( ! $placed && 'load' === $method && ObjectType::Data === $type && is_file( $range ) ) {
				$placed = true;
				mkdir( $range . StreamedBody::DECODED, 0700 );
			}
		};
	}

	public function test_each_range_goes_into_an_owner_only_file_in_the_working_directory(): void {
		$range = $this->range_file();
		$seen  = [];
		$run   = $this->planned(
			repository: $this->hooked(
				static function ( string $method, ?ObjectType $type ) use ( $range, &$seen ): void {
					// A download into the file finds it made; a tree is loaded without it.
					clearstatcache();
					if ( 'load' === $method && ObjectType::Data === $type && is_file( $range ) ) {
						$seen[] = fileperms( $range ) & 0777;
					}
				}
			)
		);
		$this->finish( $run, false );
		self::assertNotSame( [], $seen );
		self::assertSame( [ 0600 ], array_values( array_unique( $seen ) ) );
	}

	public function test_the_private_file_is_removed_when_the_restore_completes(): void {
		$this->finish( $this->planned(), false );
		self::assertFileDoesNotExist( $this->range_file() );
	}

	public function test_the_private_file_is_removed_when_a_step_fails(): void {
		$run = $this->planned();
		$this->damage_data_blobs();
		try {
			$run->advance( INF );
			self::fail( 'A damaged blob ends the step.' );
		} catch ( AuthenticationFailed ) {
			self::assertFileDoesNotExist( $this->range_file() );
		}
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	/**
	 * A step fails, and the private file cannot be removed either: the step's failure is the one
	 * raised, not the storage error of the removal, and the lock is released; the next request
	 * removes what is left before it downloads.
	 */
	public function test_a_failed_step_is_the_error_raised_where_the_private_file_cannot_be_removed_either(): void {
		$placed = false;
		$run    = $this->planned( repository: $this->hooked( $this->blocking_removal( $placed ) ) );
		$this->damage_data_blobs();
		try {
			$run->advance( INF );
			self::fail( 'A damaged blob ends the step.' );
		} catch ( AuthenticationFailed ) {
			self::assertTrue( $placed );
			self::assertDirectoryExists( $this->range_file() . StreamedBody::DECODED, 'The removal failed.' );
		}
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	/**
	 * The restore completes, and only then its private file cannot be removed: the request ends
	 * with the storage error of the file, as a failed removal always did, and the lock is
	 * released; once the file can go, the next request completes.
	 */
	public function test_a_private_file_that_cannot_be_removed_once_the_restore_completed_ends_the_request_as_a_storage_error(): void {
		$placed = false;
		$run    = $this->planned( repository: $this->hooked( $this->blocking_removal( $placed ) ) );
		try {
			$run->advance( INF );
			self::fail( 'The file cannot be removed.' );
		} catch ( StorageFailed $error ) {
			self::assertSame( RangeFile::WRITE_FAILED, JobError::from_throwable( $error )->code );
			self::assertSame( 'The file of an earlier range of a pack cannot be removed.', $error->getMessage() );
		}
		self::assertTrue( $placed );
		self::assertSame( 'complete', $run->progress()['phase'] );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
		rmdir( $this->range_file() . StreamedBody::DECODED );
		self::assertTrue( RestoreRun::resume( $this->repository, $this->work, $this->clock )->advance( 0.0 ) );
		self::assertFileDoesNotExist( $this->range_file() );
	}

	public function test_a_link_in_place_of_the_private_file_is_removed_by_the_next_download_and_not_followed(): void {
		$outside = $this->scratch . '/outside';
		file_put_contents( $outside, 'not to be written' );
		$run = $this->planned();
		symlink( $outside, $this->range_file() );
		$this->finish( $run );
		self::assertSame( 'not to be written', file_get_contents( $outside ) );
		self::assertFalse( is_link( $this->range_file() ) );
		self::assertFileDoesNotExist( $this->range_file() );
	}

	/** A request killed after the restore was complete leaves the file; the next one removes it. */
	public function test_a_private_file_left_after_the_restore_completed_is_removed_by_the_next_request(): void {
		$this->finish( $this->planned() );
		file_put_contents( $this->range_file(), 'sealed bytes of a killed request' );
		self::assertTrue( RestoreRun::resume( $this->repository, $this->work, $this->clock )->advance( 0.0 ) );
		self::assertFileDoesNotExist( $this->range_file() );
	}

	public function test_cancelling_the_restore_removes_the_private_file(): void {
		$run = $this->planned();
		file_put_contents( $this->range_file(), 'sealed bytes of a killed request' );
		$run->abort();
		self::assertFileDoesNotExist( $this->range_file() );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	/**
	 * A cancelled restore removes the private file before it releases its lock: where the release
	 * fails, no range of sealed bytes stays behind, and the release's error is the one raised.
	 */
	public function test_a_cancelled_restore_removes_the_range_file_before_it_releases_its_lock(): void {
		$range    = $this->work . '/' . RestoreRun::RANGE_FILE;
		$refuse   = false;
		$unstable = Repository::open(
			new HookedBackend(
				$this->backend,
				static function ( string $method, ?ObjectType $type ) use ( &$refuse ): void {
					if ( $refuse && 'delete' === $method && ObjectType::Locks === $type ) {
						throw new BackendException( 'The server answered 503.' );
					}
				}
			),
			$this->repository->master_key(),
			new SystemRandom()
		);
		$run      = $this->start( $this->snapshot( [ $this->file( 'a.bin', random_bytes( 3000 ) ) ] ), repository: $unstable );
		$this->plan( $run );
		file_put_contents( $range, 'sealed bytes of a killed request' );
		$refuse = true;
		try {
			$run->abort();
			self::fail( 'The lock cannot be released.' );
		} catch ( BackendException $error ) {
			self::assertSame( 'The server answered 503.', $error->getMessage() );
		}
		self::assertFileDoesNotExist( $range, 'Removed before the lock was released.' );
		self::assertCount( 1, $this->backend->list( ObjectType::Locks ), 'The lock stays for the next attempt.' );
	}

	/**
	 * A cancelled restore whose private file cannot be removed, as a directory in its place, still
	 * releases its lock, and then raises the removal's error.
	 */
	public function test_a_cancelled_restore_whose_range_file_cannot_be_removed_releases_its_lock_and_says_so(): void {
		$range = $this->work . '/' . RestoreRun::RANGE_FILE;
		$run   = $this->start( $this->snapshot( [ $this->file( 'a.bin', random_bytes( 3000 ) ) ] ) );
		$this->plan( $run );
		mkdir( $range, 0700 );
		try {
			$run->abort();
			self::fail( 'A directory in place of the file cannot be removed.' );
		} catch ( StorageFailed $error ) {
			self::assertSame( RangeFile::WRITE_FAILED, JobError::from_throwable( $error )->code );
		}
		self::assertSame( [], $this->backend->list( ObjectType::Locks ), 'The lock is released.' );
		self::assertDirectoryExists( $range );
	}

	public function test_nonempty_target_is_refused_without_changing_existing_content(): void {
		$snapshot = $this->repeated_file();
		file_put_contents( $this->target . '/owned-by-someone-else', 'keep' );
		$requests = $this->backend->requests;
		try {
			$this->start( $snapshot );
			self::fail( 'An occupied target is not staging.' );
		} catch ( InvalidArgument ) {
			self::assertSame( 'keep', file_get_contents( $this->target . '/owned-by-someone-else' ) );
		}
		self::assertSame( $requests, $this->backend->requests );
	}

	public function test_working_directory_must_not_be_inside_the_payload(): void {
		$this->work = $this->target . '/work';
		$this->expectException( InvalidArgument::class );
		$this->start( $this->repeated_file() );
	}

	public function test_late_unsafe_tree_name_is_rejected_during_planning(): void {
		$snapshot = $this->snapshot( [ $this->file( 'a-good', 'abc' ), $this->directory( 'z-bad', [ $this->file( '..', 'bad' ) ] ) ] );
		$run      = $this->start( $snapshot );
		try {
			$run->advance( INF );
			self::fail( 'All selected paths must validate before writing any of them.' );
		} catch ( FormatException ) {
			self::assertSame( [], TempDir::describe( $this->target ) );
		}
	}

	public function test_links_and_special_files_are_recorded_exactly_once_without_being_created(): void {
		$snapshot = $this->snapshot(
			[
				$this->file( "raw-\xe9", 'raw' ),
				new Node( 'link', NodeType::Symlink, link_target: "../../outside-\xe9" ),
				new Node( 'pipe', NodeType::Fifo ),
			]
		);
		$run      = $this->finish( $this->start( $snapshot ) );
		self::assertSame( 2, $run->progress()['skipped'] );
		self::assertSame( 'raw', file_get_contents( $this->target . "/raw-\xe9" ) );
		self::assertFalse( file_exists( $this->target . '/link' ) || is_link( $this->target . '/link' ) );
		self::assertFalse( file_exists( $this->target . '/pipe' ) );
		$lines = file( $this->work . '/entries.jsonl', FILE_IGNORE_NEW_LINES );
		self::assertIsArray( $lines );
		self::assertCount( 3, $lines );
		$entries = array_map( GoJson::decode_object( ... ), $lines );
		self::assertSame( '/link', GoQuote::unquote( $entries[0]['path'] ) );
		self::assertSame( "../../outside-\xe9", GoQuote::unquote( $entries[0]['link_target'] ) );
		self::assertSame( 'fifo', $entries[1]['type'] );
	}

	public function test_uncommitted_file_and_report_suffixes_are_discarded_after_an_interrupted_tick(): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		self::assertFalse( $run->advance( 0.0 ) );
		self::assertSame( 3, $run->progress()['bytes'] );
		file_put_contents( $this->target . '/repeated.txt', 'uncommitted bytes', FILE_APPEND );
		file_put_contents( $this->work . '/entries.jsonl', "uncommitted report\n", FILE_APPEND );
		$run = $this->finish( RestoreRun::resume( $this->repository, $this->work, $this->clock ) );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
		self::assertSame( 9, $run->progress()['bytes'] );
		self::assertCount( 1, file( $this->work . '/entries.jsonl' ) );
	}

	public function test_missing_committed_file_bytes_are_not_replaced_with_sparse_zeroes(): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		$run->advance( 0.0 );
		file_put_contents( $this->target . '/repeated.txt', '' );
		$this->expectExceptionMessage( 'committed offset' );
		$run->advance( INF );
	}

	public function test_replacing_a_partial_file_with_a_new_inode_is_refused(): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		$run->advance( 0.0 );
		rename( $this->target . '/repeated.txt', $this->scratch . '/original' );
		file_put_contents( $this->target . '/repeated.txt', 'foreign' );
		try {
			$run->advance( INF );
			self::fail( 'A new file is not the committed partial file.' );
		} catch ( FormatException ) {
			self::assertSame( 'foreign', file_get_contents( $this->target . '/repeated.txt' ) );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function link_types(): iterable {
		yield 'symbolic' => [ true ];
		yield 'hard' => [ false ];
	}

	#[DataProvider( 'link_types' )]
	public function test_links_cannot_replace_partial_files( bool $symbolic ): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		$run->advance( 0.0 );
		file_put_contents( $this->scratch . '/outside', 'must stay unchanged' );
		unlink( $this->target . '/repeated.txt' );
		if ( $symbolic ) {
			symlink( $this->scratch . '/outside', $this->target . '/repeated.txt' );
		} else {
			link( $this->scratch . '/outside', $this->target . '/repeated.txt' );
		}
		try {
			$run->advance( INF );
			self::fail( 'A restore must not follow a link.' );
		} catch ( FormatException ) {
			self::assertSame( 'must stay unchanged', file_get_contents( $this->scratch . '/outside' ) );
		}
	}

	public function test_a_replaced_target_directory_is_refused_but_abort_still_releases_the_lock(): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		rename( $this->target, $this->scratch . '/original' );
		mkdir( $this->target, 0700 );
		try {
			$run->advance( INF );
			self::fail( 'A fresh directory at the same path is not the bound staging directory.' );
		} catch ( FormatException ) {
			$run->abort();
		}
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
		self::assertSame( [], TempDir::describe( $this->target ) );
	}

	public function test_a_second_request_cannot_enter_while_the_local_lock_is_held(): void {
		$run    = $this->start( $this->repeated_file() );
		$handle = fopen( $this->work . '/restore.lock', 'r+b' );
		self::assertIsResource( $handle );
		self::assertTrue( flock( $handle, LOCK_EX | LOCK_NB ) );
		$requests = $this->backend->requests;
		try {
			$run->advance( INF );
			self::fail( 'Concurrent restore ticks must be serialized.' );
		} catch ( LockConflict ) {
			self::assertSame( $requests, $this->backend->requests );
		} finally {
			fclose( $handle );
		}
	}

	public function test_an_older_object_rereads_the_latest_progress_after_taking_the_local_lock(): void {
		$run = $this->start( $this->repeated_file() );
		$old = RestoreRun::resume( $this->repository, $this->work, $this->clock );
		$this->plan( $run );
		$run->advance( 0.0 );
		self::assertSame( 3, $run->progress()['bytes'] );
		$old->advance( 0.0 );
		self::assertSame( 6, $old->progress()['bytes'] );
		$run = $this->finish( $run, false );
		self::assertSame( 9, $run->progress()['bytes'] );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
	}

	/** @return iterable<string, array{bool}> */
	public static function lease_gaps(): iterable {
		yield 'elapsed' => [ true ];
		yield 'deleted' => [ false ];
	}

	#[DataProvider( 'lease_gaps' )]
	public function test_index_locations_are_reloaded_after_repacking_during_a_lease_gap( bool $elapsed ): void {
		$node     = $this->file( 'file.txt', 'content' );
		$snapshot = $this->snapshot( [ $node ] );
		$run      = $this->start( $snapshot );
		$run->advance( 0.0 );
		$packs       = array_keys( $this->backend->list( ObjectType::Data ) );
		$indexes     = array_keys( $this->backend->list( ObjectType::Index ) );
		$this->store = new BlobStore( $this->repository, new IndexSet() );
		$this->file( 'file.txt', 'content' );
		$this->directory( 'root', [ $node ] );
		$this->store->flush();
		$this->store->write_index();
		foreach ( $packs as $pack ) {
			$this->backend->delete( ObjectType::Data, $pack );
		}
		foreach ( $indexes as $index ) {
			$this->backend->delete( ObjectType::Index, $index );
		}
		if ( $elapsed ) {
			$this->clock->advance( Locking::TRUSTED_SECONDS + 1 );
		} else {
			$this->backend->objects['locks'] = [];
		}
		self::assertTrue( $run->advance( INF ) );
		self::assertSame( 'content', file_get_contents( $this->target . '/file.txt' ) );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	/**
	 * A repository whose loads of index files are counted, over the test's backend.
	 *
	 * @param int $loads Index files downloaded so far.
	 */
	private function counting( int &$loads ): Repository {
		$backend = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$loads ): void {
				if ( 'load' === $method && ObjectType::Index === $type ) {
					++$loads;
				}
			}
		);
		return Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
	}

	public function test_with_an_index_cache_a_resumed_run_downloads_no_index_file_twice(): void {
		$snapshot   = $this->snapshot( [ $this->file( 'one.txt', 'one' ), $this->file( 'two.txt', 'two' ), $this->directory( 'deep', [ $this->file( 'three.txt', 'three' ) ] ) ] );
		$files      = count( $this->backend->list( ObjectType::Index ) );
		$loads      = 0;
		$repository = $this->counting( $loads );
		$cache      = new IndexCache( $this->scratch . '/cache' );
		$run        = RestoreRun::start( $repository, $snapshot, $this->target, $this->work, [ '/' ], new Identity( 'example.test' ), $this->clock, null, null, $cache );
		$ticks      = 0;
		// Every tick is a request of its own: a new object, as after a resume.
		while ( ! $run->advance( 0.0 ) ) {
			$run = RestoreRun::resume( $repository, $this->work, $this->clock, null, null, $cache );
			++$ticks;
		}

		self::assertGreaterThan( 3, $ticks );
		self::assertSame( $files, $loads, 'Each index file is downloaded once, not once a tick.' );
		self::assertSame( 'three', file_get_contents( $this->target . '/deep/three.txt' ) );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	#[DataProvider( 'lease_gaps' )]
	public function test_a_cached_index_is_reloaded_after_repacking_during_a_lease_gap( bool $elapsed ): void {
		$node     = $this->file( 'file.txt', 'content' );
		$snapshot = $this->snapshot( [ $node ] );
		$cache    = new IndexCache( $this->scratch . '/cache' );
		$run      = RestoreRun::start( $this->repository, $snapshot, $this->target, $this->work, [ '/' ], new Identity( 'example.test' ), $this->clock, null, null, $cache );
		$run->advance( 0.0 );
		self::assertFileExists( $this->scratch . '/cache/index.bin', 'The index the run read is cached.' );
		$packs       = array_keys( $this->backend->list( ObjectType::Data ) );
		$indexes     = array_keys( $this->backend->list( ObjectType::Index ) );
		$this->store = new BlobStore( $this->repository, new IndexSet() );
		$this->file( 'file.txt', 'content' );
		$this->directory( 'root', [ $node ] );
		$this->store->flush();
		$this->store->write_index();
		foreach ( $packs as $pack ) {
			$this->backend->delete( ObjectType::Data, $pack );
		}
		foreach ( $indexes as $index ) {
			$this->backend->delete( ObjectType::Index, $index );
		}
		if ( $elapsed ) {
			$this->clock->advance( Locking::TRUSTED_SECONDS + 1 );
		} else {
			$this->backend->objects['locks'] = [];
		}

		self::assertTrue( $run->advance( INF ), 'The cache does not name the packs that a prune removed in the gap.' );
		self::assertSame( 'content', file_get_contents( $this->target . '/file.txt' ) );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	public function test_a_snapshot_removed_during_a_gap_is_not_restored_from_cached_trees(): void {
		$snapshot = $this->repeated_file();
		$run      = $this->start( $snapshot );
		$run->advance( 0.0 );
		$this->backend->delete( ObjectType::Snapshots, $snapshot->hex() );
		$this->clock->advance( Locking::TRUSTED_SECONDS + 1 );
		$this->expectExceptionMessage( 'snapshot no longer exists' );
		$run->advance( INF );
	}

	public function test_a_lease_lost_during_a_data_download_is_refused_before_writing_the_download(): void {
		$snapshot   = $this->repeated_file();
		$expire     = false;
		$backend    = new HookedBackend(
			$this->backend,
			function ( string $method, ?ObjectType $type, string $name, int $offset, ?int $length ) use ( &$expire ): void {
				if ( $expire && 'load' === $method && ObjectType::Data === $type && Cipher::OVERHEAD + 3 === $length ) {
					$expire = false;
					$this->clock->advance( Locking::TRUSTED_SECONDS + 1 );
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = $this->start( $snapshot, repository: $repository );
		$this->plan( $run );
		$expire = true;
		try {
			$run->advance( 0.0 );
			self::fail( 'An untrusted lease must discard its download.' );
		} catch ( RepositoryChanged ) {
			self::assertSame( '', file_get_contents( $this->target . '/repeated.txt' ) );
		}
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
		$this->finish( RestoreRun::resume( $this->repository, $this->work, $this->clock ) );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
	}

	public function test_a_slow_lock_head_cannot_extend_the_trusted_lease(): void {
		$snapshot   = $this->repeated_file();
		$delay      = true;
		$backend    = new HookedBackend(
			$this->backend,
			function ( string $method, ?ObjectType $type ) use ( &$delay ): void {
				if ( $delay && 'size' === $method && ObjectType::Locks === $type ) {
					$delay = false;
					$this->clock->advance( Locking::TRUSTED_SECONDS + 1 );
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = $this->start( $snapshot, repository: $repository );
		$this->expectException( RepositoryChanged::class );
		$run->advance( INF );
	}

	public function test_abort_releases_an_unrecorded_lock_without_reading_an_index(): void {
		$run     = $this->start( $this->repeated_file() );
		$state   = Files::read( $this->work );
		$locking = new Locking( $this->repository, new Identity( $state->hostname ), $this->clock, $state->pid );
		$locking->acquire( false );
		$this->backend->objects['index'] = [];
		$run->abort();
		$run->abort();
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
		self::assertSame( 'aborted', Files::read( $this->work )->phase );
		$this->expectException( InvalidArgument::class );
		$run->advance( INF );
	}

	/** @return iterable<string, array{bool}> */
	public static function abort_cleanup(): iterable {
		yield 'backend available' => [ false ];
		yield 'backend fails too' => [ true ];
	}

	#[DataProvider( 'abort_cleanup' )]
	public function test_abort_attempts_lock_cleanup_when_its_checkpoint_cannot_be_published( bool $fail ): void {
		$snapshot   = $this->repeated_file();
		$deletes    = 0;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$fail, &$deletes ): void {
				if ( 'delete' === $method && ObjectType::Locks === $type ) {
					++$deletes;
					if ( $fail ) {
						throw new \RuntimeException( 'Lock cleanup failed too.' );
					}
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = $this->start( $snapshot, repository: $repository );
		$run->advance( 0.0 );
		mkdir( $this->work . '/restore.json.tmp' );
		try {
			$run->abort();
			self::fail( 'The checkpoint failure must reach the caller.' );
		} catch ( FormatException $error ) {
			self::assertStringContainsString( 'not a regular private file', $error->getMessage() );
		}
		self::assertGreaterThan( 0, $deletes );
		self::assertCount( $fail ? 1 : 0, $this->backend->list( ObjectType::Locks ) );
		rmdir( $this->work . '/restore.json.tmp' );
		$fail = false;
		$run->abort();
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
		self::assertSame( 'aborted', Files::read( $this->work )->phase );
	}

	public function test_an_exclusive_repository_lock_blocks_restore_and_remains_owned_by_its_client(): void {
		$snapshot = $this->repeated_file();
		$foreign  = ( new Locking( $this->repository, new Identity( 'foreign.test' ), $this->clock, 1234 ) )->acquire( true );
		$run      = $this->start( $snapshot );
		try {
			$run->advance( INF );
			self::fail( 'A restore must cooperate with maintenance.' );
		} catch ( LockConflict ) {
			self::assertSame( [ $foreign->hex() ], array_keys( $this->backend->list( ObjectType::Locks ) ) );
		}
		self::assertSame( [], TempDir::describe( $this->target ) );
	}

	public function test_checkpoint_is_bound_to_its_repository(): void {
		$this->start( $this->repeated_file() );
		$other = Repository::initialize( new InMemoryBackend(), 'other', new Identity( 'other.test' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$this->expectExceptionMessage( 'another repository' );
		RestoreRun::resume( $other, $this->work, $this->clock );
	}

	public function test_future_checkpoint_versions_are_refused_before_repository_reads(): void {
		$this->start( $this->repeated_file() );
		$data            = GoJson::decode_object( (string) file_get_contents( $this->work . '/restore.json' ) );
		$data['version'] = State::VERSION + 1;
		file_put_contents( $this->work . '/restore.json', GoJson::encode( $data ) );
		$this->expectException( FormatException::class );
		RestoreRun::resume( $this->repository, $this->work, $this->clock );
	}


	public function test_an_existing_target_symlink_with_a_trailing_slash_is_refused(): void {
		$snapshot = $this->repeated_file();
		$link     = $this->scratch . '/linked-target';
		symlink( $this->target, $link );
		$this->target = $link . '/';
		$this->expectException( InvalidArgument::class );
		$this->start( $snapshot );
	}

	public function test_directory_creation_intent_can_be_replayed_after_mkdir_but_before_checkpoint(): void {
		$snapshot = $this->snapshot( [ $this->directory( 'folder', [ $this->file( 'child', 'abc' ) ] ) ] );
		$run      = $this->start( $snapshot );
		$this->plan( $run );
		$state           = Files::read( $this->work );
		$state->creating = 'folder';
		Files::persist( $state );
		mkdir( $this->target . '/folder', 0700 );
		$this->finish( RestoreRun::resume( $this->repository, $this->work, $this->clock ) );
		self::assertSame( 'abc', file_get_contents( $this->target . '/folder/child' ) );
		self::assertCount( 2, file( $this->work . '/entries.jsonl' ) );
	}

	public function test_file_creation_intent_can_be_replayed_after_open_but_before_identity_checkpoint(): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		$state       = Files::read( $this->work );
		$state->file = [
			'path'    => 'repeated.txt',
			'blob'    => 0,
			'written' => 0,
			'dev'     => null,
			'ino'     => null,
		];
		Files::persist( $state );
		$handle = fopen( $this->target . '/repeated.txt', 'x+b' );
		self::assertIsResource( $handle );
		fclose( $handle );
		$this->finish( RestoreRun::resume( $this->repository, $this->work, $this->clock ) );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
	}

	public function test_new_destination_collisions_are_refused_even_for_equal_content(): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		file_put_contents( $this->target . '/repeated.txt', 'abcabcabc' );
		$this->expectExceptionMessage( 'unexpected entry' );
		$run->advance( INF );
	}

	public function test_an_unexpected_entry_that_also_has_a_hard_link_is_no_other_spelling_of_it(): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		file_put_contents( $this->target . '/repeated.txt', 'abcabcabc' );
		// The folder lists the entry under its own name and a link to it under another, which
		// tmpfs lists first: the file system took no name for another.
		link( $this->target . '/repeated.txt', $this->target . '/copy.txt' );
		$this->expectException( FormatException::class );
		$this->expectExceptionMessage( 'unexpected entry' );
		$run->advance( INF );
	}

	public function test_an_unexpected_entry_that_a_reading_finds_under_its_own_name_before_the_deadline_is_no_other_spelling(): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		file_put_contents( $this->target . '/repeated.txt', 'abcabcabc' );
		link( $this->target . '/repeated.txt', $this->target . '/copy.txt' );
		// A tick with a deadline, which the reading of the folder keeps, reads it to its end in
		// time and finds the name itself.
		$this->expectException( FormatException::class );
		$this->expectExceptionMessage( 'unexpected entry' );
		$run->advance( microtime( true ) + 60.0 );
	}

	public function test_restoring_through_a_replaced_parent_directory_is_refused(): void {
		$snapshot = $this->snapshot( [ $this->directory( 'folder', [ $this->file( 'child', 'abc' ) ] ) ] );
		$run      = $this->start( $snapshot );
		$this->plan( $run );
		$run->advance( 0.0 );
		rmdir( $this->target . '/folder' );
		mkdir( $this->scratch . '/outside' );
		symlink( $this->scratch . '/outside', $this->target . '/folder' );
		try {
			$run->advance( INF );
			self::fail( 'A parent link must never redirect staged writes.' );
		} catch ( FormatException ) {
			self::assertSame( [], TempDir::describe( $this->scratch . '/outside' ) );
		}
	}

	public function test_inconsistent_file_metadata_is_refused_before_staging(): void {
		$blob     = $this->store->save( BlobType::Data, 'short' );
		$snapshot = $this->snapshot( [ new Node( 'file', NodeType::File, size: 100, content: [ $blob ] ) ] );
		$run      = $this->start( $snapshot );
		try {
			$run->advance( INF );
			self::fail( 'Preflight must compare logical sizes with indexed blobs.' );
		} catch ( FormatException $error ) {
			self::assertStringContainsString( 'size does not match', $error->getMessage() );
		}
		self::assertSame( [], TempDir::describe( $this->target ) );
	}

	public function test_refreshes_between_slow_index_reads_do_not_duplicate_planning_counters(): void {
		$nodes = [];
		for ( $number = 0; $number < 12; ++$number ) {
			$nodes[] = $this->file( 'file-' . $number, 'content-' . $number );
			$this->store->flush();
			$this->store->write_index();
		}
		$snapshot    = $this->snapshot( $nodes );
		$locks_saved = 0;
		$backend     = new HookedBackend(
			$this->backend,
			function ( string $method, ?ObjectType $type ) use ( &$locks_saved ): void {
				if ( 'load' === $method && ObjectType::Index === $type ) {
					$this->clock->advance( 180 );
				}
				if ( 'save' === $method && ObjectType::Locks === $type ) {
					++$locks_saved;
				}
			}
		);
		$repository  = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run         = $this->start( $snapshot, repository: $repository );
		self::assertTrue( $run->advance( INF ) );
		self::assertGreaterThan( 5, $locks_saved );
		self::assertSame( 12, $run->progress()['total_files'] );
		self::assertSame( 12, $run->progress()['files'] );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	public function test_slow_planning_can_refresh_without_checkpointing_a_half_counted_file(): void {
		$snapshot = $this->repeated_file();
		$pauses   = 0;
		$throttle = new Throttle(
			0.0,
			0.0,
			static fn (): float => 1.0,
			function () use ( &$pauses ): void {
				$this->clock->advance( Locking::REFRESH_AFTER_SECONDS );
				if ( 2 === ++$pauses ) {
					throw new \RuntimeException( 'Interrupted planning after a lease refresh.' );
				}
			}
		);
		$run      = $this->start( $snapshot, [ '/repeated.txt' ], throttle: $throttle );
		try {
			$run->advance( 0.0 );
			self::fail( 'The injected interruption must reach the caller.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Interrupted planning after a lease refresh.', $error->getMessage() );
		}
		$state = Files::read( $this->work );
		self::assertSame( 0, $state->planned_entries );
		self::assertSame( [], $state->found );
		$this->finish( RestoreRun::resume( $this->repository, $this->work, $this->clock ) );
		$state = Files::read( $this->work );
		self::assertSame( 1, $state->planned_entries );
		self::assertSame( 1, $state->planned_files );
		self::assertSame( 1, $state->files );
		self::assertSame( 9, $state->bytes );
	}

	public function test_cleanup_recognizes_a_refresh_that_died_before_recording_its_new_lock(): void {
		$run = $this->start( $this->repeated_file() );
		$run->advance( 0.0 );
		$state = Files::read( $this->work );
		self::assertNotNull( $state->lock );
		$locking = new Locking( $this->repository, new Identity( $state->hostname ), $this->clock, $state->pid );
		$locking->refresh( Id::from_hex( $state->lock ), false );
		$run->abort();
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	/** @return iterable<string, array{int}> */
	public static function snapshot_modes(): iterable {
		yield 'read-only' => [ 0400 ];
		yield 'group and world readable' => [ 0644 ];
		yield 'world writable' => [ 0666 ];
		yield 'setuid and executable' => [ 04755 ];
	}

	#[DataProvider( 'snapshot_modes' )]
	public function test_staging_is_owner_only_and_the_report_keeps_the_original_mode( int $mode ): void {
		$previous = umask( 0 );
		try {
			$snapshot = $this->snapshot( [ $this->directory( 'folder', [ $this->file( 'child', 'abc', 3, $mode ) ] ) ] );
			$this->finish( $this->start( $snapshot ) );
		} finally {
			umask( $previous );
		}
		clearstatcache();
		self::assertSame( 0700, fileperms( $this->target . '/folder' ) & 07777, 'A directory recorded as 0755 is staged for its owner only.' );
		self::assertSame( 0600, fileperms( $this->target . '/folder/child' ) & 07777 );
		self::assertSame( 0600, fileperms( $this->work . '/entries.jsonl' ) & 07777 );
		self::assertSame( 0600, fileperms( $this->work . '/restore.json' ) & 07777 );
		$lines = file( $this->work . '/entries.jsonl', FILE_IGNORE_NEW_LINES );
		self::assertIsArray( $lines );
		self::assertSame( [ 0755, $mode ], array_map( static fn ( string $line ): mixed => GoJson::decode_object( $line )['mode'], $lines ) );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/folder/child' ) );
	}

	public function test_a_file_left_with_a_wider_mode_is_made_private_when_it_is_opened_again(): void {
		$run = $this->start( $this->repeated_file() );
		$this->plan( $run );
		self::assertFalse( $run->advance( 0.0 ) );
		chmod( $this->target . '/repeated.txt', 0644 );
		chmod( $this->work . '/entries.jsonl', 0664 );
		self::assertFalse( RestoreRun::resume( $this->repository, $this->work, $this->clock )->advance( 0.0 ) );
		clearstatcache();
		self::assertSame( 0600, fileperms( $this->target . '/repeated.txt' ) & 07777 );
		self::assertSame( 0600, fileperms( $this->work . '/entries.jsonl' ) & 07777 );
	}

	public function test_creating_a_file_leaves_it_private_and_restores_the_request_umask(): void {
		$previous = umask( 0 );
		try {
			$handle = Files::open( $this->work . '/fresh', true );
			$mode   = fstat( $handle );
			fclose( $handle );
			self::assertSame( 0, umask(), 'The umask of the request is restored.' );
		} finally {
			umask( $previous );
		}
		self::assertIsArray( $mode );
		self::assertSame( 0600, $mode['mode'] & 07777 );
	}

	public function test_the_lock_is_probed_once_per_tick_and_again_after_a_refresh(): void {
		$nodes = [ $this->file( 'large', 'abc', 300 ) ];
		for ( $number = 0; $number < 6; ++$number ) {
			$nodes[] = $this->directory( 'folder-' . $number, [ $this->file( 'one', 'one-' . $number ), $this->file( 'two', 'two-' . $number ) ] );
		}
		$snapshot   = $this->snapshot( $nodes );
		$probes     = 0;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$probes ): void {
				if ( 'size' === $method && ObjectType::Locks === $type ) {
					++$probes;
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = $this->start( $snapshot, repository: $repository );
		self::assertFalse( $run->advance( 0.0 ) );
		self::assertSame( 1, $probes, 'A tick that takes the lock asks for it once.' );
		$this->plan( $run );
		$probes = 0;
		$this->clock->advance( Locking::REFRESH_AFTER_SECONDS );
		self::assertFalse( $run->advance( 0.0 ) );
		self::assertSame( 2, $probes, 'A refresh asks for the new lock.' );
		$probes = 0;
		self::assertTrue( $run->advance( INF ) );
		self::assertSame( 1, $probes, 'Entries, blobs and directories cost no lock request of their own.' );
		self::assertSame( 13, $run->progress()['files'] );
	}

	public function test_a_refreshed_lock_that_is_missing_refuses_to_go_on(): void {
		$snapshot   = $this->repeated_file();
		$probes     = null;
		$backend    = new HookedBackend(
			$this->backend,
			function ( string $method, ?ObjectType $type ) use ( &$probes ): void {
				// The first probe of the tick finds the lock; the one after the refresh does not.
				if ( null !== $probes && 'size' === $method && ObjectType::Locks === $type && 2 === ++$probes ) {
					$this->backend->objects['locks'] = [];
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = $this->start( $snapshot, repository: $repository );
		$this->plan( $run );
		$probes = 0;
		$this->clock->advance( Locking::REFRESH_AFTER_SECONDS );
		try {
			$run->advance( INF );
			self::fail( 'A lock that vanished must stop the tick.' );
		} catch ( RepositoryChanged $error ) {
			self::assertSame( 'The refreshed restore lock is missing; resume the run to revalidate it.', $error->getMessage() );
			self::assertFalse( Files::exists( $this->target . '/repeated.txt' ) );
		}
		$probes = null;
		$this->finish( RestoreRun::resume( $this->repository, $this->work, $this->clock ) );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
	}

	/** @return iterable<string, array{bool}> */
	public static function forgotten(): iterable {
		yield 'the snapshot remains' => [ false ];
		yield 'the snapshot was forgotten' => [ true ];
	}

	#[DataProvider( 'forgotten' )]
	public function test_a_lock_removed_before_a_refresh_inside_a_tick_is_not_replaced( bool $forgotten ): void {
		$snapshot   = $this->repeated_file();
		$unlock     = false;
		$probes     = 0;
		$saved      = 0;
		$backend    = new HookedBackend(
			$this->backend,
			function ( string $method, ?ObjectType $type ) use ( &$unlock, &$probes, &$saved, $snapshot, $forgotten ): void {
				// Another client removes every lock while a download is under way, and the
				// download lasts until the refresh is due.
				if ( $unlock && 'load' === $method && ObjectType::Data === $type ) {
					$unlock                          = false;
					$this->backend->objects['locks'] = [];
					if ( $forgotten ) {
						$this->backend->delete( ObjectType::Snapshots, $snapshot->hex() );
					}
					$this->clock->advance( Locking::REFRESH_AFTER_SECONDS );
				}
				if ( 'size' === $method && ObjectType::Locks === $type ) {
					++$probes;
				}
				if ( 'save' === $method && ObjectType::Locks === $type ) {
					++$saved;
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = $this->start( $snapshot, repository: $repository );
		$this->plan( $run );
		$unlock = true;
		$probes = 0;
		$saved  = 0;
		try {
			$run->advance( INF );
			self::fail( 'A refresh must not replace a lock that another client removed.' );
		} catch ( RepositoryChanged $error ) {
			self::assertSame( 'The restore repository lock was lost during a read; resume the run to revalidate it.', $error->getMessage() );
		}
		self::assertSame( 2, $probes, 'The tick asks at its start and before the refresh.' );
		self::assertSame( 0, $saved, 'No new lock hides the gap from the next tick.' );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
		$resumed = RestoreRun::resume( $this->repository, $this->work, $this->clock );
		if ( $forgotten ) {
			$this->expectExceptionMessage( 'The selected snapshot no longer exists.' );
			$resumed->advance( INF );
			return;
		}
		$this->finish( $resumed );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
	}

	public function test_a_lock_taken_again_is_recorded_only_after_the_snapshot_was_seen(): void {
		$snapshot   = $this->repeated_file();
		$outage     = false;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$outage ): void {
				// The server stops answering right after the new lock was written.
				if ( $outage && ( ( 'size' === $method && ObjectType::Snapshots === $type ) || ( 'delete' === $method && ObjectType::Locks === $type ) ) ) {
					throw new BackendException( 'The server does not answer.' );
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = $this->start( $snapshot, repository: $repository );
		$this->plan( $run );
		// Another client removes the lock and forgets the snapshot between two calls.
		$this->backend->objects['locks'] = [];
		$this->backend->delete( ObjectType::Snapshots, $snapshot->hex() );
		$outage = true;
		try {
			$run->advance( INF );
			self::fail( 'The call cannot go on without an answer about the snapshot.' );
		} catch ( BackendException ) {
			self::assertCount( 1, $this->backend->list( ObjectType::Locks ), 'The lock of this call stays: its release failed as well.' );
		}
		$outage  = false;
		$resumed = RestoreRun::resume( $this->repository, $this->work, $this->clock );
		// The checkpoint must not name the lock of the call that never saw the snapshot, or
		// this call would find it, skip the check and restore a snapshot that was forgotten.
		$this->expectException( RepositoryChanged::class );
		$this->expectExceptionMessage( 'The selected snapshot no longer exists.' );
		$resumed->advance( INF );
	}

	public function test_a_refresh_inside_a_tick_asks_for_the_old_lock_and_the_new_one(): void {
		$snapshot   = $this->repeated_file();
		$slow       = false;
		$probes     = 0;
		$backend    = new HookedBackend(
			$this->backend,
			function ( string $method, ?ObjectType $type ) use ( &$slow, &$probes ): void {
				if ( $slow && 'load' === $method && ObjectType::Data === $type ) {
					$slow = false;
					$this->clock->advance( Locking::REFRESH_AFTER_SECONDS );
				}
				if ( 'size' === $method && ObjectType::Locks === $type ) {
					++$probes;
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = $this->start( $snapshot, repository: $repository );
		$this->plan( $run );
		$before = array_keys( $this->backend->list( ObjectType::Locks ) );
		$slow   = true;
		$probes = 0;
		self::assertFalse( $run->advance( 0.0 ) );
		self::assertSame( 3, $probes, 'The start of the tick, the lock that was due and the lock that replaced it.' );
		$after = array_keys( $this->backend->list( ObjectType::Locks ) );
		self::assertCount( 1, $after );
		self::assertNotSame( $before, $after );
		$this->finish( $run );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
	}

	public function test_unselected_siblings_are_skipped_within_one_step(): void {
		$nodes = [];
		foreach ( [ 'a', 'b', 'c', 'd', 'e', 'f' ] as $name ) {
			$nodes[] = $this->file( $name, 'body-' . $name );
		}
		$run   = $this->start( $this->snapshot( $nodes ), [ '/e' ] );
		$ticks = 0;
		while ( 'plan' === $run->progress()['phase'] ) {
			self::assertFalse( $run->advance( 0.0 ) );
			++$ticks;
		}
		self::assertSame( 3, $ticks, 'One step for the selected file, one for its directory, one for the pass.' );
		$this->finish( $run );
		self::assertSame( [ 'e' ], array_keys( TempDir::describe( $this->target ) ) );
	}

	public function test_an_unselected_name_beyond_the_destination_limit_does_not_block_its_siblings(): void {
		$long     = str_repeat( 'x', 300 );
		$snapshot = $this->snapshot( [ $this->file( 'a.txt', 'abc' ), $this->file( $long, 'long' ) ] );
		$this->finish( $this->start( $snapshot, [ '/a.txt' ] ) );
		self::assertSame( 'abc', file_get_contents( $this->target . '/a.txt' ) );
		TempDir::remove( $this->target );
		TempDir::remove( $this->work );
		mkdir( $this->target, 0700 );
		mkdir( $this->work, 0700 );
		$this->expectExceptionMessage( 'exceeds the destination component limit' );
		$this->start( $snapshot, [ '/' . $long ] )->advance( INF );
	}

	public function test_a_start_killed_while_publishing_its_first_checkpoint_can_be_repeated(): void {
		$snapshot = $this->repeated_file();
		file_put_contents( $this->work . '/restore.lock', '' );
		file_put_contents( $this->work . '/restore.json.tmp', '{"version":2' );
		$this->finish( $this->start( $snapshot ) );
		self::assertSame( 'abcabcabc', file_get_contents( $this->target . '/repeated.txt' ) );
		self::assertFalse( Files::exists( $this->work . '/restore.json.tmp' ) );
	}

	public function test_a_temporary_checkpoint_beside_a_published_one_still_refuses_a_new_start(): void {
		$snapshot = $this->repeated_file();
		$this->start( $snapshot );
		file_put_contents( $this->work . '/restore.json.tmp', '{"version":2' );
		try {
			$this->start( $snapshot );
			self::fail( 'A working directory that holds a run must not be started again.' );
		} catch ( InvalidArgument ) {
			self::assertTrue( Files::exists( $this->work . '/restore.json.tmp' ), 'The existing run keeps its files.' );
		}
	}

	public function test_cpu_throttle_runs_during_planning_and_data_restore(): void {
		$pauses   = 0;
		$throttle = new Throttle(
			0.0,
			0.0,
			static fn (): float => 1.0,
			static function () use ( &$pauses ): void {
				++$pauses;
			}
		);
		$run      = $this->start( $this->repeated_file(), throttle: $throttle );
		$this->plan( $run );
		self::assertGreaterThan( 3, $pauses );
		$before = $pauses;
		$run->advance( INF );
		self::assertGreaterThan( $before + 3, $pauses );
	}
}
