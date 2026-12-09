<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use BackupsForRestic\Backend\Backend;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Backend\Http\StreamedBody;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Engine\Backup\BackupRun;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Check\CheckRun;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\IndexCache;
use BackupsForRestic\Engine\Locking;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\RangeFile;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\InsufficientDecodingMemory;
use BackupsForRestic\Exception\LockConflict;
use BackupsForRestic\Exception\NotFound;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Exception\UnsupportedRepository;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Chunker\RabinChunker;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Config;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Lock;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Format\Pack\PackReader;
use BackupsForRestic\Format\Pack\PackWriter;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Support\SystemClock;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\GiveBacks;
use BackupsForRestic\Tests\Support\HookedBackend;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * The repository check finds what restic check finds, in resumable ticks (ADR 0022).
 */
final class CheckTest extends TestCase {

	private const string PASSWORD = 'check password';

	private string $site;

	private InMemoryBackend $backend;

	private Repository $repository;

	private Identity $identity;

	/** @var list<string> */
	private array $cleanup = [];

	/** PHP's memory limit when the test started; a test that sets it gets it back. */
	private string $memory_limit = '';

	protected function setUp(): void {
		$this->memory_limit = (string) ini_get( 'memory_limit' );
		$this->site         = TempDir::create( 'site' );
		$this->cleanup[]    = $this->site;
		TempDir::fixture( $this->site, 1048576 );
		$this->identity   = new Identity( 'example.com', 'www-data' );
		$this->backend    = new InMemoryBackend();
		$this->repository = Repository::initialize( $this->backend, self::PASSWORD, $this->identity, new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$this->back_up();
		file_put_contents( $this->site . '/index.php', "<?php\n// Changed.\n" );
		$this->back_up();
	}

	protected function tearDown(): void {
		self::limit_php( $this->memory_limit );
		foreach ( $this->cleanup as $path ) {
			TempDir::remove( $path );
		}
		// PHPUnit keeps every test object to the end of the run, and a run whose backend's hook
		// holds its repository (check_with_budget(), read_one_pack()) is a cycle that PHP frees
		// only when its collector runs: the repository of each test would stay in memory
		// beside the tests that follow.
		unset( $this->backend, $this->repository );
		gc_collect_cycles();
	}

	/**
	 * Sets PHP's memory limit, which the decoder reads; tearDown() restores it.
	 */
	private static function limit_php( string $limit ): void {
		// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The decoder reads PHP's own limit; this test without WordPress sets it as a host would.
		self::assertNotFalse( ini_set( 'memory_limit', $limit ) );
	}

	/**
	 * Leaves 64 MiB beside the memory that PHP has reserved.
	 */
	private static function leave_64_mib(): void {
		self::limit_php( (string) ( memory_get_usage( true ) + 64 * 1048576 ) );
	}

	/**
	 * A zstd frame of one raw block, without a declared size and with a window of 64 MiB, as a
	 * streaming encoder may write it: the decoder counts four times its window
	 * (Format\Compression), 256 MiB, more than PHP's limit leaves.
	 */
	private static function wide_frame( string $content ): string {
		self::assertLessThanOrEqual( 131072, strlen( $content ), 'One raw block holds at most 128 KiB.' );
		return "\x28\xb5\x2f\xfd\x00\x80" . substr( pack( 'V', strlen( $content ) << 3 | 1 ), 0, 3 ) . $content;
	}

	/**
	 * Stores a pack of one blob in a wide frame (wide_frame()), indexed, and gives its name. With
	 * $first, the blob is of two frames: that content in a frame that declares its size, as
	 * restic writes one, and then the wide frame.
	 */
	private function wide_pack( BlobType $type, string $content, string $first = '' ): string {
		$cipher                                  = $this->repository->cipher();
		$id                                      = Id::of( $first . $content );
		$sealed                                  = $cipher->seal( ( '' === $first ? '' : (string) zstd_compress( $first, 3 ) ) . self::wide_frame( $content ) );
		$header                                  = $cipher->seal( chr( BlobType::Tree === $type ? 3 : 2 ) . pack( 'VV', strlen( $sealed ), strlen( $first . $content ) ) . $id->bytes() );
		$body                                    = $sealed . $header . pack( 'V', strlen( $header ) );
		$name                                    = hash( 'sha256', $body );
		$this->backend->objects['data'][ $name ] = $body;
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $name => [ new PackEntry( $type, $id, 0, strlen( $sealed ), strlen( $first . $content ) ) ] ] ) );
		return $name;
	}

	/**
	 * The repository of the fixture as one of format 2, whose files may be compressed.
	 */
	private function format_2( ?Backend $backend = null ): Repository {
		$config = $this->repository->config();
		$this->backend->objects[ ObjectType::Config->value ]['config'] = $this->repository->cipher()->seal( ( new Config( Config::VERSION_2, $config->id, $config->chunker_polynomial ) )->to_json() );
		return Repository::open( $backend ?? $this->backend, $this->repository->master_key(), new SystemRandom() );
	}

	private function work_dir(): string {
		$this->cleanup[] = $path = TempDir::create( 'work' );
		return $path . '/run';
	}

	private function back_up(): void {
		$run = BackupRun::start( $this->repository, new BackupPlan( [ $this->site ], [ 'backups-for-restic' ] ), $this->work_dir(), $this->identity, new SystemClock(), null, 1048576 );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
	}

	/**
	 * Runs a check to the end.
	 *
	 * @return array{errors: int, warnings: int, counts: array<string, int>, findings: list<array{severity: string, code: string, object: string, message: string}>, stats: array<string, int>}
	 */
	private function check( int $percent = 100, bool $interrupt = false ): array {
		$work  = $this->work_dir();
		$run   = CheckRun::start( $this->repository, $work, $this->identity, new SystemClock(), new SystemRandom(), $percent );
		$ticks = 0;
		while ( ! $run->advance( $interrupt ? 0.0 : INF ) ) {
			if ( $interrupt ) {
				$run = CheckRun::resume( $this->repository, $work, $this->identity, new SystemClock() );
			}
			self::assertLessThan( 100000, ++$ticks );
		}
		self::assertSame( [], $this->backend->list( ObjectType::Locks ), 'The lock is released.' );
		return $run->result();
	}

	/**
	 * Codes of the findings.
	 *
	 * @param array{findings: list<array{severity: string, code: string, object: string, message: string}>} $result Result.
	 * @return list<string> severity:code per finding.
	 */
	private static function codes( array $result ): array {
		return array_values( array_unique( array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'], $result['findings'] ) ) );
	}

	private function any_pack(): string {
		$packs = array_keys( $this->backend->list( ObjectType::Data ) );
		self::assertNotSame( [], $packs );
		return $packs[0];
	}

	public function test_a_healthy_repository_has_no_findings_and_every_pack_is_read(): void {
		$result = $this->check();

		self::assertSame( 0, $result['errors'], (string) json_encode( $result['findings'] ) );
		self::assertSame( 0, $result['warnings'] );
		self::assertSame( count( $this->backend->list( ObjectType::Data ) ), $result['stats']['packs_read'] );
		self::assertSame( 2, $result['stats']['snapshots'] );
		self::assertGreaterThan( 10, $result['stats']['blobs_verified'] ?? 0 );
	}

	public function test_rebuilding_a_readable_index_obeys_the_memory_budget(): void {
		$this->backend->objects['index'][ hash( 'sha256', 'damaged index' ) ] = 'damaged index';
		$run = CheckRun::start( $this->repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0 );
		while ( 'trees' !== $run->progress()['phase'] ) {
			self::assertFalse( $run->advance( 0.0 ) );
		}
		$this->repository->limit_memory( new MemoryBudget( 1 ) );
		try {
			$run->advance( INF );
			self::fail( 'A check must refuse an index that does not fit.' );
		} catch ( IndexTooLarge ) {
			self::assertArrayNotHasKey( 'error:tree_unreadable', $run->result()['counts'], 'Insufficient memory is not repository damage.' );
		} finally {
			$run->abort();
		}
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	public function test_a_cache_memory_refusal_does_not_start_an_uncached_fallback(): void {
		$listings   = 0;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$listings ): void {
				if ( 'list' === $method && ObjectType::Index === $type ) {
					++$listings;
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$cache      = new IndexCache( $this->work_dir() );
		$cache->load( $repository );
		$run = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0, $cache );
		while ( 'trees' !== $run->progress()['phase'] ) {
			self::assertFalse( $run->advance( 0.0 ) );
		}
		$before = $listings;
		$repository->limit_memory( new MemoryBudget( 1 ) );
		try {
			$run->advance( INF );
			self::fail( 'The cache cannot fit.' );
		} catch ( IndexTooLarge ) {
			self::assertSame( $before + 1, $listings, 'Only the cache lists the indexes; a fallback would list them again.' );
		} finally {
			$run->abort();
		}
	}

	public function test_an_empty_rebuilt_index_also_needs_working_memory(): void {
		foreach ( array_keys( $this->backend->list( ObjectType::Index ) ) as $name ) {
			$this->backend->delete( ObjectType::Index, $name );
		}
		$this->repository->limit_memory( new MemoryBudget( 1 ) );
		$run = CheckRun::start( $this->repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0 );
		try {
			$this->expectException( IndexTooLarge::class );
			$run->advance( INF );
		} finally {
			$run->abort();
		}
	}

	public function test_an_interrupted_check_after_every_tick_gives_the_same_result(): void {
		$whole       = $this->check();
		$interrupted = $this->check( 100, true );

		self::assertSame( $whole['counts'], $interrupted['counts'] );
		self::assertSame( $whole['stats'], $interrupted['stats'] );
	}

	public function test_reads_only_the_requested_share_of_packs(): void {
		self::assertArrayNotHasKey( 'packs_read', $this->check( 0 )['stats'] );
		$one = $this->check( 1 )['stats']['packs_read'] ?? 0;
		self::assertSame( 1, $one, 'Any share above zero reads at least one pack.' );
	}

	public function test_rejects_a_share_outside_0_to_100(): void {
		$this->expectException( InvalidArgument::class );
		CheckRun::start( $this->repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 101 );
	}

	public function test_finds_a_missing_pack(): void {
		$pack = $this->any_pack();
		$this->backend->delete( ObjectType::Data, $pack );

		$result = $this->check();

		self::assertContains( 'error:pack_missing', self::codes( $result ) );
		self::assertSame( $pack, $result['findings'][0]['object'] );
	}

	/**
	 * A pack that is gone once its size was read, as another client's prune can remove it while
	 * the check runs: the download of its first piece finds it missing, the pack is a finding and
	 * the check goes on, and the private file is removed.
	 */
	public function test_a_pack_that_disappears_while_it_is_read_is_a_finding_and_the_check_goes_on(): void {
		$pack     = $this->any_pack();
		$work     = $this->work_dir();
		$range    = $work . '/' . CheckRun::RANGE_FILE;
		$inner    = $this->backend;
		$gone     = false;
		$unstable = Repository::open(
			new HookedBackend(
				$this->backend,
				static function ( string $method, ?ObjectType $type, string $name = '', int $offset = 0 ) use ( $pack, $range, $inner, &$gone ): void {
					clearstatcache();
					// The first piece of the pack's blobs, after its size and header were read.
					if ( ! $gone && 'load' === $method && ObjectType::Data === $type && $pack === $name && 0 === $offset && is_file( $range ) ) {
						$gone = true;
						$inner->delete( ObjectType::Data, $pack );
					}
				}
			),
			$this->repository->master_key(),
			new SystemRandom()
		);
		$run = CheckRun::start( $unstable, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		$result = $run->result();
		self::assertTrue( $gone );
		self::assertSame( [ 'error:pack_missing:' . $pack ], array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'] . ':' . $finding['object'], $result['findings'] ) );
		self::assertSame( count( $this->backend->list( ObjectType::Data ) ), $result['stats']['packs_read'] ?? 0, 'The other packs were read.' );
		self::assertFileDoesNotExist( $range );
	}

	public function test_a_missing_pack_with_trees_is_a_finding_and_the_check_goes_on(): void {
		$root = array_values( $this->repository->snapshots() )[0]->tree;
		$pack = $this->repository->load_index()->find( $root, BlobType::Tree )?->pack->hex();
		self::assertNotNull( $pack );
		$this->backend->delete( ObjectType::Data, $pack );

		$codes = self::codes( $this->check() );

		self::assertContains( 'error:pack_missing', $codes );
		self::assertContains( 'error:tree_unreadable', $codes );
	}

	public function test_finds_a_truncated_pack(): void {
		$pack                                    = $this->any_pack();
		$this->backend->objects['data'][ $pack ] = substr( $this->backend->objects['data'][ $pack ], 0, -100 );

		$codes = self::codes( $this->check() );

		self::assertContains( 'error:pack_size', $codes );
		self::assertContains( 'error:pack_hash', $codes );
	}

	public function test_finds_a_blob_whose_content_does_not_match_its_id(): void {
		$claimed = Id::of( 'what the index claims' );
		$writer  = new PackWriter( $this->repository->cipher() );
		$writer->add( BlobType::Data, $claimed, 'something else' );
		$pack = $writer->finish();
		$this->backend->save( ObjectType::Data, $pack->id->hex(), $pack->bytes );
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $pack->id->hex() => $pack->entries ] ) );

		$result = $this->check();

		self::assertSame( [ 'error:blob_corrupt' ], self::codes( $result ) );
		self::assertSame( $claimed->hex(), $result['findings'][0]['object'] );
	}

	public function test_a_tree_with_unordered_names_is_reported_as_damaged(): void {
		$tree   = '{"nodes":[{"name":"b","type":"file"},{"name":"a","type":"file"}]}';
		$id     = Id::of( $tree );
		$writer = new PackWriter( $this->repository->cipher() );
		$writer->add( BlobType::Tree, $id, $tree );
		$pack = $writer->finish();
		$this->backend->save( ObjectType::Data, $pack->id->hex(), $pack->bytes );
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $pack->id->hex() => $pack->entries ] ) );
		$this->repository->save_unpacked( ObjectType::Snapshots, ( new Snapshot( '2026-11-12T00:00:00Z', $id, [ '/site' ] ) )->to_json() );

		$result = $this->check();

		self::assertContains( 'error:tree_unreadable', self::codes( $result ) );
		$findings = array_values( array_filter( $result['findings'], static fn ( array $finding ): bool => 'tree_unreadable' === $finding['code'] ) );
		self::assertSame( $id->hex(), $findings[0]['object'] );
		self::assertSame( 'Tree nodes must be sorted by name and unique.', $findings[0]['message'] );
	}

	public function test_finds_blobs_missing_from_the_index_and_unindexed_packs(): void {
		foreach ( array_keys( $this->backend->list( ObjectType::Index ) ) as $index ) {
			$this->backend->delete( ObjectType::Index, $index );
		}

		$result = $this->check();

		self::assertContains( 'error:blob_missing', self::codes( $result ) );
		self::assertContains( 'warning:pack_unindexed', self::codes( $result ) );
		self::assertSame( count( $this->backend->list( ObjectType::Data ) ), $result['counts']['warning:pack_unindexed'] );
	}

	public function test_finds_an_unreadable_snapshot(): void {
		$snapshot = array_key_first( $this->backend->list( ObjectType::Snapshots ) );
		$this->backend->objects['snapshots'][ $snapshot ] = 'not an encrypted snapshot';

		$result = $this->check();

		self::assertSame( [ 'error:snapshot_unreadable' ], self::codes( $result ) );
		self::assertSame( 1, $result['counts']['error:snapshot_unreadable'] );
	}

	public function test_an_unindexed_pack_is_only_a_warning(): void {
		$this->backend->save( ObjectType::Data, Id::of( 'stray' )->hex(), 'stray' );

		$result = $this->check();

		self::assertSame( 0, $result['errors'] );
		self::assertSame( [ 'warning:pack_unindexed' ], self::codes( $result ) );
	}

	public function test_keeps_details_of_the_first_findings_and_counts_all(): void {
		for ( $i = 0; $i < CheckRun::MAX_FINDINGS + 10; $i++ ) {
			$this->backend->save( ObjectType::Data, Id::of( 'stray ' . $i )->hex(), 'stray ' . $i );
		}

		$result = $this->check( 0 );

		self::assertCount( CheckRun::MAX_FINDINGS, $result['findings'] );
		self::assertSame( CheckRun::MAX_FINDINGS + 10, $result['warnings'] );
	}

	public function test_errors_are_kept_when_earlier_warnings_filled_the_list(): void {
		for ( $i = 0; $i < CheckRun::MAX_FINDINGS + 10; $i++ ) {
			$this->backend->save( ObjectType::Data, Id::of( 'stray ' . $i )->hex(), 'stray ' . $i );
		}
		$snapshots = array_keys( $this->backend->list( ObjectType::Snapshots ) );
		sort( $snapshots, SORT_STRING );
		foreach ( $snapshots as $snapshot ) {
			$this->backend->objects['snapshots'][ $snapshot ] = 'not an encrypted snapshot';
		}

		$result = $this->check( 0 );

		self::assertSame( CheckRun::MAX_FINDINGS + 10, $result['warnings'], 'The packs are compared before the snapshots are read.' );
		self::assertSame( count( $snapshots ), $result['errors'] );
		self::assertCount( CheckRun::MAX_FINDINGS, $result['findings'] );
		$errors = array_values( array_filter( $result['findings'], static fn ( array $finding ): bool => 'error' === $finding['severity'] ) );
		self::assertSame( $snapshots, array_column( $errors, 'object' ), 'Every error kept its details, in the order found.' );
		self::assertSame( 'warning', $result['findings'][0]['severity'], 'The oldest warnings stay; the newest made room.' );
	}

	public function test_a_damaged_index_file_is_a_finding_and_the_check_goes_on(): void {
		$name                                     = array_key_first( $this->backend->list( ObjectType::Index ) );
		$this->backend->objects['index'][ $name ] = 'not an encrypted index file';

		$result = $this->check();

		self::assertContains( 'error:index_unreadable', self::codes( $result ) );
		self::assertSame( 1, $result['counts']['error:index_unreadable'] );
		self::assertGreaterThan( 0, $result['stats']['packs_read'] ?? 0, 'The packs listed in readable index files were still read.' );
	}

	public function test_a_damaged_index_file_that_the_cache_meets_is_a_finding_and_the_check_goes_on(): void {
		$name                                     = array_key_first( $this->backend->list( ObjectType::Index ) );
		$this->backend->objects['index'][ $name ] = 'not an encrypted index file';

		$run = CheckRun::start( $this->repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 100, new IndexCache( $this->work_dir() ) );
		while ( ! $run->advance( INF ) ) {
			continue;
		}

		$result = $run->result();
		self::assertSame( 1, $result['counts']['error:index_unreadable'] );
		self::assertGreaterThan( 0, $result['stats']['packs_read'] ?? 0, 'The cache gave way to the readable index files.' );
	}

	/**
	 * A file that disappears from the server while the check runs, at the given load of it.
	 *
	 * @return iterable<string, array{ObjectType, int, list<string>}>
	 */
	public static function disappearing_files(): iterable {
		yield 'an index file, before the check reads it' => [ ObjectType::Index, 1, [ 'error:index_unreadable' ] ];
		yield 'a snapshot, before the check reads it' => [ ObjectType::Snapshots, 1, [ 'error:snapshot_unreadable' ] ];
		// Read and checked once, the file is left out of the index for the trees.
		yield 'an index file, before the index for the trees is loaded' => [ ObjectType::Index, 2, [] ];
	}

	/**
	 * @param list<string> $codes Findings that the file's loss leaves.
	 */
	#[DataProvider( 'disappearing_files' )]
	public function test_a_file_that_disappears_during_the_check_does_not_stop_it( ObjectType $type, int $load, array $codes ): void {
		$name    = (string) array_key_first( $this->backend->list( $type ) );
		$loads   = 0;
		$backend = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $kind, string $requested = '' ) use ( $type, $name, $load, &$loads ): void {
				if ( 'load' === $method && $type === $kind && $name === $requested && $load === ++$loads ) {
					throw new NotFound( 'The file is gone.' );
				}
			}
		);
		$run     = CheckRun::start( Repository::open( $backend, $this->repository->master_key(), new SystemRandom() ), $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0 );
		while ( ! $run->advance( INF ) ) {
			continue;
		}

		self::assertGreaterThanOrEqual( $load, $loads );
		$found = self::codes( $run->result() );
		foreach ( $codes as $code ) {
			self::assertContains( $code, $found );
		}
		// A file that was read is not reported as unreadable when it is gone afterwards.
		foreach ( [ 'error:index_unreadable', 'error:snapshot_unreadable' ] as $code ) {
			if ( ! in_array( $code, $codes, true ) ) {
				self::assertNotContains( $code, $found );
			}
		}
	}

	/**
	 * A server that fails while the check reads a file, at the given load of it.
	 *
	 * @return iterable<string, array{ObjectType, int, bool}>
	 */
	public static function failing_loads(): iterable {
		yield 'a snapshot' => [ ObjectType::Snapshots, 1, false ];
		yield 'an index file, for the trees' => [ ObjectType::Index, 2, false ];
		yield 'an index file, for the trees through the cache' => [ ObjectType::Index, 2, true ];
	}

	#[DataProvider( 'failing_loads' )]
	public function test_a_server_failure_while_a_file_is_read_stops_the_check_and_is_no_damage( ObjectType $type, int $load, bool $cached ): void {
		$name    = (string) array_key_first( $this->backend->list( $type ) );
		$loads   = 0;
		$backend = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $kind, string $requested = '' ) use ( $type, $name, $load, &$loads ): void {
				if ( 'load' === $method && $type === $kind && $name === $requested && $load === ++$loads ) {
					throw new BackendException( 'The server failed.' );
				}
			}
		);
		$run     = CheckRun::start( Repository::open( $backend, $this->repository->master_key(), new SystemRandom() ), $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0, $cached ? new IndexCache( $this->work_dir() ) : null );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			self::fail( 'A transport error stops the check.' );
		} catch ( BackendException $error ) {
			self::assertSame( 'The server failed.', $error->getMessage() );
			self::assertSame( [], $run->result()['findings'], 'A transport error is no damage.' );
		} finally {
			$run->abort();
		}
	}

	public function test_an_index_file_that_does_not_fit_the_memory_budget_is_no_damage(): void {
		$this->repository->limit_memory( new MemoryBudget( 1 ) );
		$run = CheckRun::start( $this->repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0 );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			self::fail( 'A check must refuse an index that does not fit.' );
		} catch ( IndexTooLarge ) {
			self::assertSame( 'index', $run->progress()['phase'] );
			self::assertSame( [], $run->result()['findings'], 'Insufficient memory is not repository damage.' );
		} finally {
			$run->abort();
		}
	}

	public function test_reads_one_snapshot_per_unit_of_work(): void {
		$this->back_up();
		$this->back_up();
		$snapshots = count( $this->backend->list( ObjectType::Snapshots ) );
		self::assertSame( 4, $snapshots );

		$run  = CheckRun::start( $this->repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0 );
		$read = 0;
		while ( ! $run->advance( 0.0 ) ) {
			$now = $run->result()['stats']['snapshots'] ?? 0;
			self::assertLessThanOrEqual( $read + 1, $now, 'At most one snapshot per unit of work.' );
			$read = $now;
		}
		self::assertSame( $snapshots, $run->result()['stats']['snapshots'] ?? 0 );
	}

	public function test_repeated_pack_entries_in_one_index_keep_their_combined_size_and_count(): void {
		$before = $this->check();
		foreach ( $this->repository->names( ObjectType::Index ) as $name ) {
			$document = json_decode( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) ), true, flags: JSON_THROW_ON_ERROR );
			$split    = [];
			foreach ( $document['packs'] as $pack ) {
				foreach ( $pack['blobs'] as $blob ) {
					$split[] = [
						'id'    => $pack['id'],
						'blobs' => [ $blob ],
					];
				}
			}
			$this->repository->save_unpacked( ObjectType::Index, json_encode( [ 'packs' => $split ], JSON_THROW_ON_ERROR ) );
			$this->backend->delete( ObjectType::Index, $name );
		}
		$after = $this->check();
		self::assertSame( 0, $after['errors'] );
		self::assertSame( 0, $after['warnings'] );
		self::assertSame( $before['stats'], $after['stats'] );
	}

	public function test_a_late_invalid_pack_discards_the_entire_index_in_both_check_phases(): void {
		$packs = [];
		foreach ( $this->repository->names( ObjectType::Index ) as $name ) {
			$document = json_decode( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) ), true, flags: JSON_THROW_ON_ERROR );
			array_push( $packs, ...$document['packs'] );
			$this->backend->delete( ObjectType::Index, $name );
		}
		$packs[] = [
			'id'    => Id::of( 'invalid tail' )->hex(),
			'blobs' => [ [ 'invalid' => true ] ],
		];
		$this->repository->save_unpacked( ObjectType::Index, json_encode( [ 'packs' => $packs ], JSON_THROW_ON_ERROR ) );
		$result = $this->check();
		self::assertSame( 1, $result['counts']['error:index_unreadable'] );
		self::assertSame( 0, $result['stats']['packs'], 'The earlier valid packs were not committed.' );
		self::assertSame( count( $this->repository->snapshots() ), $result['counts']['error:blob_missing'], 'The tree walk must not find roots in the earlier valid part either.' );
	}

	public function test_a_transport_error_retries_the_same_index_on_the_same_run(): void {
		$before     = $this->check();
		$failed     = false;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$failed ): void {
				if ( ! $failed && 'load' === $method && ObjectType::Index === $type ) {
					$failed = true;
					throw new BackendException( 'Temporary index transport failure.' );
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 100 );
		try {
			$run->advance( INF );
			self::fail( 'The first index read must fail.' );
		} catch ( BackendException $error ) {
			self::assertSame( 'Temporary index transport failure.', $error->getMessage() );
		}
		self::assertTrue( $run->advance( INF ) );
		self::assertSame( $before['stats'], $run->result()['stats'] );
		self::assertSame( 0, $run->result()['errors'] );
		self::assertSame( 0, $run->result()['warnings'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_large_pack_listings_are_resumed_in_bounded_batches_and_duplicates_count_once(): void {
		$packs                       = $this->backend->list( ObjectType::Data );
		$this->backend->listing_file = static function ( ObjectType $type, string $path ) use ( $packs ): void {
			self::assertSame( ObjectType::Data, $type );
			$file = new \BackupsForRestic\Support\WorkFile( $path, true );
			$file->write( '[' );
			foreach ( $packs as $name => $size ) {
				// A later duplicate supplies the actual size.
				$file->write(
					json_encode(
						[
							'name' => $name,
							'size' => 0,
						],
						JSON_THROW_ON_ERROR
					) . ','
				);
				$file->write(
					json_encode(
						[
							'name' => $name,
							'size' => $size,
						],
						JSON_THROW_ON_ERROR
					) . ','
				);
			}
			for ( $i = 0; $i < 60000; ++$i ) {
				$entry = '{"name":"' . hash( 'sha256', 'check-unindexed:' . $i ) . '","size":1}';
				$file->write( ( $i > 0 ? ',' : '' ) . $entry . ',' . $entry );
			}
			$file->write( ']' );
			$file->close();
		};
		$work                        = $this->work_dir();
		$clock                       = new FrozenClock( time() );
		$run                         = CheckRun::start( $this->repository, $work, $this->identity, $clock, new SystemRandom(), 0 );
		$original                    = ini_get( 'memory_limit' );
		$baseline                    = memory_get_usage( true );
		// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Isolated regression: repository bytes are not part of the downloaded listing.
		self::assertNotFalse( ini_set( 'memory_limit', (string) ( $baseline + 12 * 1048576 ) ) );
		try {
			$steps = 0;
			while ( ! $run->advance( 0.0 ) ) {
				self::assertLessThan( 10000, ++$steps );
				$run = CheckRun::resume( $this->repository, $work, $this->identity, $clock );
			}
			self::assertGreaterThan( 1000, $steps );
			self::assertSame( 0, $run->result()['errors'] );
			self::assertSame( 60000, $run->result()['counts']['warning:pack_unindexed'] );
			self::assertSame( count( $packs ), $run->result()['stats']['packs'] );
			self::assertLessThan( 131072, filesize( $work . '/state.json' ) );
		} finally {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restore the isolated process's original setting.
			ini_set( 'memory_limit', $original );
			$run->abort();
		}
	}

	/**
	 * Answers that are stored as the pack listing although they are not one.
	 *
	 * @return array<string, array{string}> The stored answer.
	 */
	public static function invalid_listings(): array {
		$names = '';
		for ( $i = 0; $i < 300; ++$i ) {
			$names .= '"' . hash( 'sha256', 'listed only once:' . $i ) . '",';
		}
		return [
			'an error page instead of a listing'    => [ '<html><body>502 Bad Gateway</body></html>' ],
			'a negative size after the first batch' => [ '[' . $names . '{"name":"' . hash( 'sha256', 'negative' ) . '","size":-1}]' ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_listings' )]
	public function test_an_invalid_stored_pack_listing_is_downloaded_again_and_the_check_completes( string $invalid ): void {
		$entries = [];
		foreach ( $this->backend->list( ObjectType::Data ) as $name => $size ) {
			$entries[] = [
				'name' => (string) $name,
				'size' => $size,
			];
		}
		$downloads                   = 0;
		$this->backend->listing_file = static function ( ObjectType $type, string $path ) use ( &$downloads, $invalid, $entries ): void {
			self::assertSame( ObjectType::Data, $type );
			file_put_contents( $path, 1 === ++$downloads ? $invalid : json_encode( $entries, JSON_THROW_ON_ERROR ) );
		};
		$work                        = $this->work_dir();
		$run                         = CheckRun::start( $this->repository, $work, $this->identity, new SystemClock(), new SystemRandom(), 0 );
		$failures                    = 0;
		$ticks                       = 0;
		do {
			try {
				$done = $run->advance( 0.0 );
			} catch ( BackendException ) {
				// The job treats this as a transport error and resumes from the checkpoint.
				self::assertSame( 1, ++$failures, 'Only the tick that parsed the invalid answer fails.' );
				$done = false;
			}
			if ( ! $done ) {
				$run = CheckRun::resume( $this->repository, $work, $this->identity, new SystemClock() );
			}
			self::assertLessThan( 100000, ++$ticks );
		} while ( ! $done );

		self::assertSame( 1, $failures );
		self::assertSame( 2, $downloads, 'The next tick asks the server again instead of parsing the stored answer.' );
		self::assertSame( [], $run->result()['findings'], 'Nothing of the invalid answer reaches the comparison.' );
		self::assertSame( count( $entries ), $run->result()['stats']['packs'] );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ), 'The lock is released.' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_listings' )]
	public function test_a_pack_listing_that_stays_invalid_is_downloaded_a_bounded_number_of_times( string $invalid ): void {
		$downloads                   = 0;
		$this->backend->listing_file = static function ( ObjectType $type, string $path ) use ( &$downloads, $invalid ): void {
			self::assertSame( ObjectType::Data, $type );
			++$downloads;
			file_put_contents( $path, $invalid );
		};
		$work                        = $this->work_dir();
		$run                         = CheckRun::start( $this->repository, $work, $this->identity, new SystemClock(), new SystemRandom(), 0 );
		// The job gives up after failures that follow each other; a call that ends normally,
		// as the one that only downloads does, starts its count again.
		$consecutive = 0;
		$ticks       = 0;
		while ( $consecutive < 5 ) {
			try {
				self::assertFalse( $run->advance( 0.0 ), 'A check without a valid listing never completes.' );
				$consecutive = 0;
			} catch ( BackendException ) {
				++$consecutive;
			}
			$run = CheckRun::resume( $this->repository, $work, $this->identity, new SystemClock() );
			self::assertLessThan( 2000, ++$ticks, 'The failures must follow each other once the run stops asking again.' );
		}

		self::assertSame( 1 + CheckRun::MAX_LISTING_RETRIES, $downloads );
		self::assertSame( 'parse_packs', $run->progress()['phase'], 'The checkpoint stays at the batch that fails.' );
	}

	public function test_a_missing_pack_is_not_read_again_when_the_findings_list_is_full(): void {
		for ( $i = 0; $i <= CheckRun::MAX_FINDINGS; $i++ ) {
			$this->backend->objects['index'][ hash( 'sha256', 'damaged ' . $i ) ] = 'damaged ' . $i;
		}
		$this->backend->delete( ObjectType::Data, $this->any_pack() );

		$result = $this->check();

		self::assertSame( CheckRun::MAX_FINDINGS + 1, $result['counts']['error:index_unreadable'] );
		self::assertSame( 1, $result['counts']['error:pack_missing'], 'Counted once, not again when the sample is read.' );
	}

	/**
	 * A transport error ends the tick, the lock stays, and the next tick goes on: once for a tree
	 * that the walk loads, once for a range of a pack that the read downloads into the private
	 * file, which is made before the download and removed when it fails.
	 */
	public function test_a_transport_error_ends_the_tick_and_the_check_resumes(): void {
		$flaky    = new class( $this->backend ) implements Backend {
			private bool $failed = false;

			/** Whether a range failed, and whether its file was there when it did. */
			public ?bool $range_file_made = null;

			public function __construct( private readonly Backend $inner ) {
			}

			public function create(): void {
				$this->inner->create();
			}

			public function size( ObjectType $type, string $name ): ?int {
				return $this->inner->size( $type, $name );
			}

			public function load( ObjectType $type, string $name, int $offset = 0, ?int $length = null ): string {
				if ( ObjectType::Data === $type && ! $this->failed ) {
					$this->failed = true;
					throw new BackendException( 'Connection reset by peer.' );
				}
				return $this->inner->load( $type, $name, $offset, $length );
			}

			public function load_to_file( ObjectType $type, string $name, int $offset, int $length, string $file ): void {
				if ( ObjectType::Data === $type && null === $this->range_file_made ) {
					$this->range_file_made = is_file( $file );
					throw new BackendException( 'Connection reset by peer.' );
				}
				$this->inner->load_to_file( $type, $name, $offset, $length, $file );
			}

			public function save( ObjectType $type, string $name, string $body ): void {
				$this->inner->save( $type, $name, $body );
			}

			public function delete( ObjectType $type, string $name ): void {
				$this->inner->delete( $type, $name );
			}

			public function list( ObjectType $type ): array {
				return $this->inner->list( $type );
			}

			/** Downloads the listing to a file. */
			public function list_to_file( ObjectType $type, string $file ): void {
				$this->inner->list_to_file( $type, $file );
			}
		};
		$work     = $this->work_dir();
		$range    = $work . '/' . CheckRun::RANGE_FILE;
		$unstable = Repository::open( $flaky, $this->repository->master_key(), new SystemRandom() );
		$run      = CheckRun::start( $unstable, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		for ( $tick = 0; $tick < 2; ++$tick ) {
			try {
				$run->advance( INF );
				self::fail( 'The transport error ends the tick.' );
			} catch ( BackendException ) {
				self::assertCount( 1, $this->backend->list( ObjectType::Locks ), 'The lock stays for the next tick.' );
				self::assertFileDoesNotExist( $range, 'The private file of the range is removed when its download fails.' );
			}
			$run = CheckRun::resume( $unstable, $work, $this->identity, new SystemClock() );
		}
		self::assertTrue( $flaky->range_file_made, 'A range failed, after its file was made.' );

		// What a killed request left in place of the file, here a link, is removed and not followed.
		$outside = dirname( $work ) . '/outside';
		file_put_contents( $outside, 'not to be written' );
		symlink( $outside, $range );
		$run = CheckRun::resume( $this->repository, $work, $this->identity, new SystemClock() );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		self::assertSame( 'not to be written', file_get_contents( $outside ) );
		self::assertFalse( is_link( $range ) );
		self::assertFileDoesNotExist( $range, 'Removed once the pack was read.' );
		$result = $run->result();
		self::assertSame( 0, $result['errors'] );
		self::assertSame( [], $result['findings'] );
		self::assertSame( count( $this->backend->list( ObjectType::Data ) ), $result['stats']['packs_read'] ?? 0 );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	/**
	 * A range's download fails, and the private file cannot be removed either, here because a
	 * directory stands in place of the copy that a chunked answer is decoded into: the tick ends
	 * with the transport error, which the job tries again, not with the storage error of the
	 * removal. The next request finds the directory before it downloads and ends with that error;
	 * once it is gone, the check goes on.
	 */
	public function test_a_failed_download_is_the_error_raised_where_the_private_file_cannot_be_removed_either(): void {
		$work     = $this->work_dir();
		$range    = $work . '/' . CheckRun::RANGE_FILE;
		$failed   = false;
		$unstable = Repository::open(
			new HookedBackend(
				$this->backend,
				static function ( string $method, ?ObjectType $type, string $name = '', int $offset = 0 ) use ( &$failed, $range ): void {
					clearstatcache();
					// The first piece of a pack's blobs, downloaded into the private file.
					if ( ! $failed && 'load' === $method && ObjectType::Data === $type && 0 === $offset && is_file( $range ) ) {
						$failed = true;
						mkdir( $range . StreamedBody::DECODED, 0700 );
						throw new BackendException( 'Connection reset by peer.' );
					}
				}
			),
			$this->repository->master_key(),
			new SystemRandom()
		);
		$run = CheckRun::start( $unstable, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		try {
			$run->advance( INF );
			self::fail( 'The download fails.' );
		} catch ( BackendException $error ) {
			self::assertSame( 'Connection reset by peer.', $error->getMessage(), 'The transport error, which the job tries again.' );
		}
		self::assertTrue( $failed );
		self::assertDirectoryExists( $range . StreamedBody::DECODED, 'The removal failed.' );
		$run = CheckRun::resume( $unstable, $work, $this->identity, new SystemClock() );
		try {
			$run->advance( INF );
			self::fail( 'The directory is still there.' );
		} catch ( StorageFailed $error ) {
			self::assertSame( RangeFile::WRITE_FAILED, JobError::from_throwable( $error )->code );
			self::assertSame( 'The file of an earlier range of a pack cannot be removed.', $error->getMessage() );
		}
		rmdir( $range . StreamedBody::DECODED );
		$run = CheckRun::resume( $unstable, $work, $this->identity, new SystemClock() );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		self::assertSame( [], $run->result()['findings'] );
		self::assertFileDoesNotExist( $range );
	}

	/**
	 * A pack is read and verified, and only then its private file cannot be removed, here because
	 * a directory stands in place of the copy that a chunked answer is decoded into: the request
	 * ends with the storage error of the file, as a failed removal always did.
	 */
	public function test_a_private_file_that_cannot_be_removed_once_the_pack_is_read_ends_the_request_as_a_storage_error(): void {
		$work     = $this->work_dir();
		$range    = $work . '/' . CheckRun::RANGE_FILE;
		$placed   = false;
		$pack     = '';
		$later    = [];
		$inner    = $this->backend;
		$unstable = Repository::open(
			new HookedBackend(
				$this->backend,
				static function ( string $method, ?ObjectType $type, string $name = '', int $offset = 0, ?int $length = null ) use ( &$placed, &$pack, &$later, $range, $inner ): void {
					clearstatcache();
					if ( $placed && ObjectType::Data === $type && $pack !== $name ) {
						$later[] = $method . ' ' . $name;
					}
					// The last piece of a pack, the header and its length after the blobs; not the
					// four bytes of the length that are read first.
					if ( ! $placed && 'load' === $method && ObjectType::Data === $type && 4 !== $length && $offset + (int) $length === $inner->size( ObjectType::Data, $name ) && is_file( $range ) ) {
						$placed = true;
						$pack   = $name;
						mkdir( $range . StreamedBody::DECODED, 0700 );
					}
				}
			),
			$this->repository->master_key(),
			new SystemRandom()
		);
		$run = CheckRun::start( $unstable, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			self::fail( 'The file cannot be removed.' );
		} catch ( StorageFailed $error ) {
			self::assertSame( RangeFile::WRITE_FAILED, JobError::from_throwable( $error )->code, 'The disk of the site, not damage of the pack.' );
			self::assertSame( 'The file of an earlier range of a pack cannot be removed.', $error->getMessage() );
		}
		self::assertTrue( $placed );
		self::assertSame( [], $later, 'The request ended at that pack: no other pack was asked for.' );
		self::assertSame( [], $run->result()['findings'], 'No pack is reported.' );
		rmdir( $range . StreamedBody::DECODED );
	}

	public function test_a_first_call_that_cannot_list_the_index_files_keeps_a_lock_the_run_knows(): void {
		$fail       = true;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$fail ): void {
				if ( $fail && 'list' === $method && ObjectType::Index === $type ) {
					throw new BackendException( 'The server answered 503.' );
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$work       = $this->work_dir();

		$run = CheckRun::start( $repository, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ), 'Starting sends nothing to the server.' );
		try {
			$run->advance( 0.0 );
			self::fail( 'The index files cannot be listed.' );
		} catch ( BackendException ) {
			$state = json_decode( (string) file_get_contents( $work . '/state.json' ), true );
			self::assertIsArray( $state );
			self::assertSame( [ $state['lock'] ], array_keys( $this->backend->list( ObjectType::Locks ) ), 'The checkpoint names the lock, so the next call or abort() finds it.' );
		}

		$fail = false;
		$run  = CheckRun::resume( $repository, $work, $this->identity, new SystemClock() );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		self::assertSame( 0, $run->result()['errors'] );
		self::assertGreaterThan( 0, $run->result()['stats']['index_files'] ?? 0, 'The check began with the listing it could not get before.' );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	public function test_reads_packs_in_small_pieces_with_the_same_result(): void {
		$whole   = $this->check();
		$longest = 0;
		foreach ( array_keys( $this->backend->list( ObjectType::Index ) ) as $name ) {
			foreach ( IndexFile::decode( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) ) ) as $entries ) {
				foreach ( $entries as $entry ) {
					$longest = max( $longest, $entry->length );
				}
			}
		}
		$largest = 0;
		$backend = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type, string $name, int $offset = 0, ?int $length = null ) use ( &$largest ): void {
				if ( 'load' === $method && ObjectType::Data === $type ) {
					self::assertNotNull( $length, 'Packs are only read in ranges.' );
					$largest = max( $largest, $length );
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 100, null, 4096 );
		while ( ! $run->advance( INF ) ) {
			continue;
		}

		self::assertSame( $whole['counts'], $run->result()['counts'] );
		self::assertSame( $whole['stats'], $run->result()['stats'] );
		self::assertLessThanOrEqual( max( 4096, $longest ), $largest );
		self::assertGreaterThan( 4096, $longest, 'The fixture has blobs larger than a piece.' );
	}

	public function test_a_pack_whose_reads_keep_ending_the_request_becomes_a_warning(): void {
		$work = $this->work_dir();
		$run  = CheckRun::start( $this->repository, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		while ( 'read' !== $run->progress()['phase'] ) {
			$run->advance( 0.0 );
		}
		$state = json_decode( (string) file_get_contents( $work . '/state.json' ), true );
		self::assertIsArray( $state );
		self::assertIsArray( $state['sample'] );
		$pack = $state['sample'][0];
		self::assertIsString( $pack );
		// Requests that the host killed while they read this pack left only the marker behind.
		file_put_contents(
			$work . '/reading.json',
			json_encode(
				[
					'pack'     => $pack,
					'attempts' => CheckRun::READ_ATTEMPTS,
				]
			)
		);

		$run = CheckRun::resume( $this->repository, $work, $this->identity, new SystemClock() );
		while ( ! $run->advance( INF ) ) {
			continue;
		}

		$result = $run->result();
		self::assertSame( [ 'warning:pack_unverified' ], self::codes( $result ) );
		self::assertSame( $pack, $result['findings'][0]['object'] );
		self::assertSame( count( $this->backend->list( ObjectType::Data ) ) - 1, $result['stats']['packs_read'] ?? 0 );
		self::assertFileDoesNotExist( $work . '/reading.json' );
	}

	public function test_transport_errors_while_reading_a_pack_do_not_count_as_attempts(): void {
		$failures = CheckRun::READ_ATTEMPTS + 2;
		$backend  = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type, string $name, int $offset = 0, ?int $length = null ) use ( &$failures ): void {
				// The first request for a pack header: only the read phase asks for four bytes.
				if ( 'load' === $method && ObjectType::Data === $type && 4 === $length && $failures-- > 0 ) {
					throw new BackendException( 'Connection reset by peer.' );
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$work       = $this->work_dir();
		$run        = CheckRun::start( $repository, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		$done       = false;
		for ( $tick = 0; $tick < 20 && ! $done; ++$tick ) {
			try {
				$done = $run->advance( INF );
			} catch ( BackendException ) {
				$run = CheckRun::resume( $repository, $work, $this->identity, new SystemClock() );
			}
		}

		self::assertTrue( $done );
		self::assertSame( [], $run->result()['findings'] );
		self::assertSame( count( $this->backend->list( ObjectType::Data ) ), $run->result()['stats']['packs_read'] ?? 0 );
	}

	public function test_backups_may_run_while_a_check_holds_its_shared_lock(): void {
		$run = CheckRun::start( $this->repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0 );
		$run->advance( 0.0 );

		$other = ( new Locking( $this->repository, new Identity( 'laptop', 'admin' ), new SystemClock(), 4711 ) )->acquire( false );

		self::assertCount( 2, $this->backend->list( ObjectType::Locks ) );
		$run->abort();
		self::assertSame( [ $other->hex() ], array_keys( $this->backend->list( ObjectType::Locks ) ) );
	}

	public function test_a_call_that_fails_while_reading_packs_keeps_the_phases_before_it(): void {
		$work    = $this->work_dir();
		$run     = null;
		$backend = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$run ): void {
				if ( 'load' === $method && ObjectType::Data === $type && 'read' === $run?->progress()['phase'] ) {
					throw new BackendException( 'Connection reset by peer.' );
				}
			}
		);
		$run     = CheckRun::start( Repository::open( $backend, $this->repository->master_key(), new SystemRandom() ), $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		try {
			// One call does every phase up to reading the packs, where the first request fails.
			$run->advance( INF );
			self::fail( 'The transport error ends the call.' );
		} catch ( BackendException ) {
			$trees = $run->progress()['trees'];
		}
		self::assertGreaterThan( 0, $trees );

		$run = CheckRun::resume( $this->repository, $work, $this->identity, new SystemClock() );
		self::assertSame( 'read', $run->progress()['phase'], 'The checkpoint is from the phase that was reached.' );
		self::assertSame( $trees, $run->progress()['trees'], 'The walked trees are not walked again.' );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		self::assertSame( 0, $run->result()['errors'] );
		self::assertSame( count( $this->backend->list( ObjectType::Data ) ), $run->result()['stats']['packs_read'] ?? 0 );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	public function test_a_long_call_writes_checkpoints_while_it_works(): void {
		$work    = $this->work_dir();
		$clock   = new FrozenClock( time() );
		$loads   = 0;
		$backend = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( $clock, &$loads ): void {
				if ( 'load' === $method && ObjectType::Data === $type ) {
					$clock->advance( 2 ); // Every tree takes a while, as on a slow server.
					if ( 8 === ++$loads ) {
						throw new BackendException( 'Connection reset by peer.' );
					}
				}
			}
		);
		$run     = CheckRun::start( Repository::open( $backend, $this->repository->master_key(), new SystemRandom() ), $work, $this->identity, $clock, new SystemRandom(), 0 );
		try {
			$run->advance( INF );
			self::fail( 'The transport error ends the call.' );
		} catch ( BackendException ) {
			self::assertSame( 'trees', $run->progress()['phase'] );
		}

		$resumed = CheckRun::resume( $this->repository, $work, $this->identity, $clock );
		self::assertSame( 'trees', $resumed->progress()['phase'] );
		self::assertGreaterThan( 0, $resumed->progress()['trees'], 'Trees walked before the failure are in the checkpoint.' );
		$resumed->abort();
	}

	public function test_a_repository_this_php_cannot_read_is_not_reported_as_damaged(): void {
		if ( Compression::available() ) {
			self::markTestSkipped( 'The zstd extension is installed.' );
		}
		// A format 2 repository with a compressed index file, on a PHP without zstd.
		$config = $this->repository->config();
		$this->backend->objects[ ObjectType::Config->value ]['config'] = $this->repository->cipher()->seal( ( new Config( Config::VERSION_2, $config->id, $config->chunker_polynomial ) )->to_json() );
		$repository = Repository::open( $this->backend, $this->repository->master_key(), new SystemRandom() );
		$repository->save_unpacked( ObjectType::Index, "\x02" . 'compressed with zstd' );

		$run = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0 );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			self::fail( 'The check cannot read this repository.' );
		} catch ( UnsupportedRepository ) {
			self::assertSame( 0, $run->result()['errors'], 'Nothing was reported as damage.' );
			self::assertSame( [], $run->result()['findings'] );
		}
		$run->abort();
	}

	public function test_refreshes_its_lock_during_a_long_check(): void {
		$clock = new FrozenClock( time() );
		$run   = CheckRun::start( $this->repository, $this->work_dir(), $this->identity, $clock, new SystemRandom(), 0 );
		$run->advance( 0.0 );
		$first = array_keys( $this->backend->list( ObjectType::Locks ) );
		self::assertCount( 1, $first, 'The first call took the lock.' );

		$clock->advance( Locking::REFRESH_AFTER_SECONDS );
		$run->advance( 0.0 );

		$second = array_keys( $this->backend->list( ObjectType::Locks ) );
		self::assertCount( 1, $second );
		self::assertNotSame( $first, $second, 'A fresh lock replaced the old one.' );
		$run->abort();
	}

	public function test_takes_a_new_lock_when_its_lock_was_removed(): void {
		$work = $this->work_dir();
		$run  = CheckRun::start( $this->repository, $work, $this->identity, new SystemClock(), new SystemRandom(), 0 );
		$run->advance( 0.0 );
		foreach ( array_keys( $this->backend->list( ObjectType::Locks ) ) as $lock ) {
			$this->backend->delete( ObjectType::Locks, $lock );
		}

		$run = CheckRun::resume( $this->repository, $work, $this->identity, new SystemClock() );
		$run->advance( 0.0 );

		self::assertCount( 1, $this->backend->list( ObjectType::Locks ) );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		self::assertSame( 0, $run->result()['errors'] );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	public function test_a_check_paused_for_too_long_waits_for_an_exclusive_lock(): void {
		$work  = $this->work_dir();
		$clock = new FrozenClock( time() );
		$run   = CheckRun::start( $this->repository, $work, $this->identity, $clock, new SystemRandom(), 0 );
		$run->advance( 0.0 );

		// The lock is stale by now, so another client's maintenance ignored it.
		$clock->advance( Lock::STALE_AFTER_SECONDS + 1 );
		$other     = new Locking( $this->repository, new Identity( 'laptop', 'admin' ), $clock, 4711 );
		$exclusive = $other->acquire( true );

		try {
			CheckRun::resume( $this->repository, $work, $this->identity, $clock )->advance( 0.0 );
			self::fail( 'The check must wait for the exclusive lock.' );
		} catch ( LockConflict ) {
			self::assertSame( [ $exclusive->hex() ], array_keys( $this->backend->list( ObjectType::Locks ) ) );
		}
		$other->release( $exclusive );
		CheckRun::resume( $this->repository, $work, $this->identity, $clock )->abort();
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	public function test_requests_that_end_in_a_later_pack_of_the_same_call_still_count_as_attempts(): void {
		$work            = $this->work_dir();
		$this->cleanup[] = $aside = TempDir::create( 'killed' );
		$run             = null;
		$first           = null;
		$victim          = null;
		$kills           = 0;
		$backend         = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type, string $name ) use ( &$run, &$first, &$victim, &$kills, $work, $aside ): void {
				if ( 'load' !== $method || ObjectType::Data !== $type || 'read' !== $run?->progress()['phase'] ) {
					return;
				}
				$first ??= $name;
				if ( $name === $first ) {
					return;
				}
				$victim ??= $name;
				if ( $name === $victim && $kills < CheckRun::READ_ATTEMPTS ) {
					// The host kills the request while it reads the second pack of this call. What is
					// on disk at this moment is what the next request finds.
					++$kills;
					copy( $work . '/state.json', $aside . '/state.json' );
					copy( $work . '/reading.json', $aside . '/reading.json' );
					throw new \RuntimeException( 'The request was killed.' );
				}
			}
		);
		$repository      = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run             = CheckRun::start( $repository, $work, $this->identity, new FrozenClock( time() ), new SystemRandom(), 100 );

		for ( $request = 0; $request < CheckRun::READ_ATTEMPTS; $request++ ) {
			try {
				$run->advance( INF );
				self::fail( 'The request must end while it reads the pack.' );
			} catch ( \RuntimeException $killed ) {
				self::assertSame( 'The request was killed.', $killed->getMessage() );
			}
			// A killed request runs no handler: put back what was on disk when it ended.
			copy( $aside . '/state.json', $work . '/state.json' );
			copy( $aside . '/reading.json', $work . '/reading.json' );
			$run = CheckRun::resume( $repository, $work, $this->identity, new FrozenClock( time() ) );
		}
		while ( ! $run->advance( INF ) ) {
			continue;
		}

		self::assertSame( CheckRun::READ_ATTEMPTS, $kills );
		self::assertNotNull( $victim );
		$result = $run->result();
		self::assertSame( 0, $result['errors'] );
		self::assertSame( [ 'warning:pack_unverified' ], self::codes( $result ) );
		self::assertSame( $victim, $result['findings'][0]['object'] );
		self::assertSame( count( $this->backend->list( ObjectType::Data ) ) - 1, $result['stats']['packs_read'] ?? 0, 'Every other pack was read.' );
		self::assertSame( [], $this->backend->list( ObjectType::Locks ) );
	}

	/**
	 * Runs a check whose repository gets a memory budget before each pack it reads, and counts
	 * the ranges it reads from packs.
	 *
	 * @param \Closure(): ?MemoryBudget $budget Gives the budget when the size of a pack is asked for in the read phase.
	 * @return array{array{errors: int, warnings: int, counts: array<string, int>, findings: list<array{severity: string, code: string, object: string, message: string}>, stats: array<string, int>}, int} Result and ranges read.
	 */
	private function check_with_budget( \Closure $budget ): array {
		$reading    = false;
		$ranges     = 0;
		$repository = null;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$reading, &$ranges, &$repository, $budget ): void {
				if ( ! $reading || ObjectType::Data !== $type ) {
					return;
				}
				if ( 'size' === $method ) {
					// Right before the pack is read, so that the budget sees the memory as it is then.
					$repository?->limit_memory( $budget() );
				} elseif ( 'load' === $method ) {
					++$ranges;
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 100 );
		while ( 'read' !== $run->progress()['phase'] ) {
			self::assertFalse( $run->advance( 0.0 ) );
		}
		$reading = true;
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		return [ $run->result(), $ranges ];
	}

	/**
	 * What opening the largest blob of the repository takes (MemoryBudget::blob()).
	 */
	private function largest_blob(): int {
		$largest = 0;
		foreach ( array_keys( $this->backend->list( ObjectType::Index ) ) as $name ) {
			foreach ( IndexFile::decode( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) ) ) as $entries ) {
				foreach ( $entries as $entry ) {
					$largest = max( $largest, MemoryBudget::blob( $entry ) );
				}
			}
		}
		return $largest;
	}

	/**
	 * A budget that leaves the given bytes for reading packs: MemoryBudget::measure() sees the
	 * memory reserved now, and keeps its margin beside them.
	 */
	private static function leaving( int $bytes ): MemoryBudget {
		gc_mem_caches();
		return new MemoryBudget( memory_get_usage( true ) + $bytes + MemoryBudget::MARGIN );
	}

	/**
	 * Checks the repository once with a budget of room enough, so that the code of the check and
	 * of its reads is compiled, which with opcache off takes memory, before a test shapes PHP's
	 * heap and measures it.
	 */
	private function warm_up(): void {
		$this->check_with_budget( static fn (): MemoryBudget => new MemoryBudget( 1073741824 ) );
	}

	public function test_with_memory_enough_the_packs_are_read_in_the_pieces_they_were_read_in_before(): void {
		[ $unlimited, $before ] = $this->check_with_budget( static fn (): ?MemoryBudget => null );
		[ $result, $ranges ]    = $this->check_with_budget( static fn (): MemoryBudget => new MemoryBudget( 1073741824 ) );
		self::assertSame( $before, $ranges );
		self::assertSame( $unlimited['stats'], $result['stats'] );
		self::assertSame( [], $result['findings'] );
	}

	/**
	 * With room for the largest blob by itself, every pack is read in the requests it is read in
	 * with memory enough, and with the same result: a pack goes into the private file in pieces of
	 * the check's size, and memory decides only whether a blob is opened. The check read such packs
	 * in more pieces, as small as the memory left could hold three copies of.
	 */
	public function test_with_room_for_the_largest_blob_the_packs_are_read_in_the_same_requests_and_with_the_same_result(): void {
		// A pack of five blobs of 600 KiB beside the fixture's.
		$packs = array_keys( $this->backend->list( ObjectType::Data ) );
		$store = new BlobStore( $this->repository, new IndexSet(), 8388608 );
		for ( $blob = 0; $blob < 5; ++$blob ) {
			$store->save( BlobType::Data, random_bytes( 614400 ) );
		}
		$store->flush();
		$store->write_index();
		try {
			[ $unlimited, $before ] = $this->check_with_budget( static fn (): ?MemoryBudget => null );
			$largest                = $this->largest_blob();
			[ $result, $ranges ]    = $this->check_with_budget( static fn (): MemoryBudget => self::leaving( $largest ) );
			self::assertSame( $before, $ranges, 'The same requests as with memory enough.' );
			self::assertSame( $unlimited['counts'], $result['counts'] );
			self::assertSame( $unlimited['stats'], $result['stats'] );
			self::assertSame( [], $result['findings'] );
		} finally {
			foreach ( array_diff( array_keys( $this->backend->list( ObjectType::Data ) ), $packs ) as $pack ) {
				unset( $this->backend->objects['data'][ $pack ] );
			}
		}
	}

	public function test_a_blob_that_does_not_fit_the_memory_left_is_not_opened_but_its_pack_is_read(): void {
		// A blob of 3 MiB takes more than the largest one of the fixture, of at most 1 MiB.
		$large = $this->add_pack( [ 3 * 1048576 ] );
		try {
			$packs = count( $this->backend->list( ObjectType::Data ) );
			// Less than the blob of 3 MiB takes in any heap: its copies of their own, without the block
			// that Poly1305's pages take where PHP's free pages do not.
			$largest             = $this->largest_blob() - MemoryBudget::BLOCK;
			[ $result, $ranges ] = $this->check_with_budget( static fn (): MemoryBudget => self::leaving( $largest - 1 ) );
			$unverified          = array_values( array_filter( $result['findings'], static fn ( array $finding ): bool => 'pack_memory' === $finding['code'] ) );
			self::assertSame( 0, $result['errors'], 'Memory that is short is no damage.' );
			self::assertSame( [ $large ], array_column( $unverified, 'object' ), 'The blob of 3 MiB is not verified.' );
			self::assertSame( 1, $result['warnings'] );
			self::assertSame( 'warning', $unverified[0]['severity'] );
			self::assertSame( 'The only blob of the pack could not be opened in the memory that PHP has left and was not verified; the pack matches its name, and its header matches the index. Raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.', $unverified[0]['message'] );
			self::assertSame( $packs, $result['stats']['packs_read'], 'Every pack is read, that one for its hash and its header.' );
			self::assertSame( array_sum( array_map( 'strlen', $this->backend->objects['data'] ) ), $result['stats']['bytes_read'], 'Every byte of every pack.' );
			self::assertGreaterThan( 2 * $packs, $ranges );
		} finally {
			unset( $this->backend->objects['data'][ $large ] );
		}
	}

	/**
	 * Damage to a sampled pack, of the review of 2026-11-27: a pack of small blobs, and one of
	 * small blobs and a full chunk that does not fit the memory left; each with the room that
	 * the budget leaves while it is read, and what the check found before it had a budget.
	 *
	 * @return iterable<string, array{string, string, int, list<string>}>
	 */
	public static function damaged_packs(): iterable {
		yield 'small blobs, undamaged' => [ 'small', 'none', 12, [] ];
		yield 'small blobs, a bit flipped in the sealed header' => [ 'small', 'header', 12, [ 'error:pack_hash' ] ];
		yield 'small blobs, a wrong header length' => [ 'small', 'length', 12, [ 'error:pack_hash' ] ];
		yield 'small blobs, the pack cut short' => [ 'small', 'truncated', 12, [ 'error:pack_size', 'error:pack_hash' ] ];
		yield 'small blobs, 8 MiB appended' => [ 'small', 'appended', 12, [ 'error:pack_size', 'error:pack_hash' ] ];
		yield 'small blobs, a bit flipped in a blob' => [ 'small', 'blob', 12, [ 'error:pack_hash' ] ];
		yield 'with a full chunk, undamaged' => [ 'mixed', 'none', 20, [ 'warning:pack_memory' ] ];
		yield 'with a full chunk, a bit flipped in a small blob' => [ 'mixed', 'blob', 20, [ 'error:pack_hash' ] ];
		yield 'with a full chunk, a bit flipped in the sealed header' => [ 'mixed', 'header', 20, [ 'error:pack_hash' ] ];
	}

	/**
	 * Memory that is short keeps the check from opening a blob, never from reading the pack: the
	 * damage that the pack's hash and header show is found with any room in which a piece of it
	 * fits, and a pack that is not damaged reports only the blobs it could not open.
	 *
	 * @param list<string> $expected Severity:code of the findings about the pack.
	 */
	#[DataProvider( 'damaged_packs' )]
	public function test_damage_to_a_sampled_pack_is_found_whatever_memory_is_left( string $shape, string $damage, int $room, array $expected ): void {
		$sizes = 'small' === $shape ? array_fill( 0, 20, 409600 ) : [ ...array_fill( 0, 10, 409600 ), 8388608 ];
		$name  = $this->add_pack( $sizes );
		try {
			$stored = $this->backend->objects['data'][ $name ];
			$header = strlen( $stored ) - 4 - unpack( 'V', substr( $stored, -4 ) )[1];
			// The pack keeps its name: only its content changed, as damage on the server changes it.
			$this->backend->objects['data'][ $name ] = match ( $damage ) {
				'none'      => $stored,
				'header'    => substr_replace( $stored, chr( ord( $stored[ $header + 20 ] ) ^ 1 ), $header + 20, 1 ),
				'length'    => substr( $stored, 0, -4 ) . "\xff\xff\xff\xff",
				'truncated' => substr( $stored, 0, -64 ),
				'blob'      => substr_replace( $stored, chr( ord( $stored[ 2 * 409632 + 100 ] ) ^ 1 ), 2 * 409632 + 100, 1 ),
				'appended'  => $stored . str_repeat( "\0", 8388608 ),
			};
			unset( $stored );
			[ $result ] = $this->check_with_budget( static fn (): MemoryBudget => self::leaving( $room * 1048576 ) );
			// Every finding of the check, also those about the pack's blobs: the other packs are
			// sound, and their blobs fit.
			$found = array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'] . ( $name === $finding['object'] ? '' : ' of a blob' ), $result['findings'] );
			self::assertSame( $expected, $found );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * The IDs of the blobs that the index lists in a pack.
	 *
	 * @return list<string> Blob IDs (hex).
	 */
	private function blobs_of( string $pack ): array {
		$ids = [];
		foreach ( array_keys( $this->backend->list( ObjectType::Index ) ) as $index ) {
			foreach ( IndexFile::decode( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $index ) ) )[ $pack ] ?? [] as $entry ) {
				$ids[] = $entry->id->hex();
			}
		}
		return $ids;
	}

	/**
	 * Stores a pack whose blobs the index lists, and gives its name. The blobs are random bytes
	 * of the given sizes, or, with $text, words that zstd compresses, stored compressed. Blobs
	 * after the first $indexed ones are in the pack's header but not in the index. The header and
	 * the index can give the content of a compressed blob a length that is longer by some bytes.
	 *
	 * @param list<int> $sizes Blob sizes.
	 */
	private function add_pack( array $sizes, bool $text = false, ?int $indexed = null, int $header_more = 0, int $index_more = 0 ): string {
		$cipher  = $this->repository->cipher();
		$body    = '';
		$header  = '';
		$entries = [];
		foreach ( $sizes as $number => $size ) {
			$content = $text ? substr( str_repeat( 'blob ' . $number . ' of a text that compresses well ', intdiv( $size, 20 ) + 1 ), 0, $size ) : random_bytes( $size );
			$id      = Id::of( $content );
			$sealed  = $cipher->seal( $text ? (string) zstd_compress( $content, 3 ) : $content );
			$header .= $text ? chr( 2 ) . pack( 'VV', strlen( $sealed ), $size + $header_more ) . $id->bytes() : chr( 0 ) . pack( 'V', strlen( $sealed ) ) . $id->bytes();
			$entry   = new PackEntry( BlobType::Data, $id, strlen( $body ), strlen( $sealed ), $text ? $size + $index_more : 0 );
			if ( null === $indexed || $number < $indexed ) {
				$entries[] = $entry;
			}
			$body .= $sealed;
		}
		$header                                  = $cipher->seal( $header );
		$body                                   .= $header . pack( 'V', strlen( $header ) );
		$name                                    = hash( 'sha256', $body );
		$this->backend->objects['data'][ $name ] = $body;
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $name => $entries ] ) );
		return $name;
	}

	/**
	 * Runs a whole check and looks at one pack: what was found about it and its blobs, how many
	 * ranges were read from it, and the most memory in use while it was read, above the memory in
	 * use when its size was asked for. The budget, if any, is given right then, as
	 * check_with_budget() gives it, and only for that pack. With $after_header it has 8 MiB more of
	 * room while the header is read, and its own room from the pack's third download on, its first
	 * piece: a string of 8 MiB is held while the budget is made, let go for the header and held
	 * again for the pieces, so that a header that the check counts before it reads it (since
	 * 2026-12) is read where the pieces' blobs face the budget's room.
	 *
	 * @param (\Closure(): MemoryBudget)|null $budget       Budget for the pack.
	 * @param bool                            $after_header Whether the budget is given once the header is read.
	 * @return array{list<string>, int, int, list<string>, list<int>, int, array<string, int>, string} Severity:code of the findings about it and its blobs, ranges read, peak, the findings' messages, the lengths of the ranges, the blobs verified in the whole check, the statistics of the whole check, and its working directory.
	 */
	private function read_one_pack( string $name, ?\Closure $budget = null, int $piece = CheckRun::READ_PIECE, bool $after_header = false ): array {
		$before  = null;
		$peak    = null;
		$ranges  = 0;
		$lengths = [];
		$within  = false;
		$held    = null;
		$backend = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type, string $requested = '', int $offset = 0, ?int $length = null ) use ( $name, $budget, $after_header, &$repository, &$before, &$peak, &$ranges, &$lengths, &$within, &$held ): void {
				if ( ObjectType::Data !== $type ) {
					return;
				}
				if ( 'load' === $method && $within ) {
					++$ranges;
					$lengths[] = (int) $length;
					if ( $after_header && 3 === $ranges ) {
						$held = str_repeat( 'h', 8 * 1048576 );
					}
				}
				if ( 'size' !== $method ) {
					return;
				}
				if ( $within ) {
					$peak   = memory_get_peak_usage() - (int) $before;
					$within = false;
				}
				// The other packs are read without a budget, so that what is counted is this pack's.
				$held = $after_header && $name === $requested ? str_repeat( 'h', 8 * 1048576 ) : null;
				$repository?->limit_memory( $name === $requested && null !== $budget ? $budget() : null );
				$held = null;
				if ( $name === $requested ) {
					memory_reset_peak_usage();
					$before = memory_get_usage();
					$within = true;
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$work       = $this->work_dir();
		$run        = CheckRun::start( $repository, $work, $this->identity, new SystemClock(), new SystemRandom(), 100, null, $piece );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		if ( $within ) {
			$peak = memory_get_peak_usage() - (int) $before;
		}
		self::assertNotNull( $peak, 'The pack was read.' );
		// The findings about the pack, and about its blobs, whose object is the blob's ID.
		$blobs = [];
		foreach ( array_keys( $this->backend->list( ObjectType::Index ) ) as $file ) {
			foreach ( IndexFile::decode( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $file ) ) ) as $pack => $entries ) {
				if ( $name === $pack ) {
					foreach ( $entries as $entry ) {
						$blobs[ $entry->id->hex() ] = true;
					}
				}
			}
		}
		$about = array_values( array_filter( $run->result()['findings'], static fn ( array $finding ): bool => $name === $finding['object'] || isset( $blobs[ $finding['object'] ] ) ) );
		return [ array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'], $about ), $ranges, $peak, array_column( $about, 'message' ), $lengths, $run->result()['stats']['blobs_verified'] ?? 0, $run->result()['stats'], $work ];
	}

	/**
	 * Words of a small vocabulary, which zstd compresses about three times.
	 */
	private static function text( int $size, int $seed ): string {
		// A generator of its own: reseeding PHP's shared one would change what other tests draw.
		$random = new Randomizer( new Mt19937( $seed ) );
		$words  = [];
		for ( $i = 0; $i < 4096; ++$i ) {
			$words[] = bin2hex( random_bytes( 1 + $i % 6 ) );
		}
		$text   = '';
		$length = 0;
		while ( $length < $size ) {
			$word    = $words[ $random->getInt( 0, 4095 ) ] . ' ';
			$text   .= $word;
			$length += strlen( $word );
		}
		return substr( $text, 0, $size );
	}

	/**
	 * Stores a pack of the given contents, each compressed with zstd, indexed, and gives its name.
	 *
	 * @param list<string> $contents Contents.
	 */
	private function compressed_pack( array $contents ): string {
		$cipher  = $this->repository->cipher();
		$body    = '';
		$header  = '';
		$entries = [];
		foreach ( $contents as $content ) {
			$id        = Id::of( $content );
			$sealed    = $cipher->seal( (string) zstd_compress( $content, 3 ) );
			$header   .= chr( 2 ) . pack( 'VV', strlen( $sealed ), strlen( $content ) ) . $id->bytes();
			$entries[] = new PackEntry( BlobType::Data, $id, strlen( $body ), strlen( $sealed ), strlen( $content ) );
			$body     .= $sealed;
		}
		$header                                  = $cipher->seal( $header );
		$body                                   .= $header . pack( 'V', strlen( $header ) );
		$name                                    = hash( 'sha256', $body );
		$this->backend->objects['data'][ $name ] = $body;
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $name => $entries ] ) );
		return $name;
	}

	/**
	 * A pack whose header cannot be read is read in pieces without a blob to open, and so is the
	 * rest of every pack after its blobs. Each piece is let go before the next one arrives: the
	 * check held the last one beside the next response before.
	 */
	public function test_a_piece_without_a_blob_to_open_is_let_go_before_the_next_one_arrives(): void {
		$piece                                   = 262144;
		$name                                    = $this->add_pack( array_fill( 0, 6, $piece ) );
		$this->backend->objects['data'][ $name ] = substr( $this->backend->objects['data'][ $name ], 0, -4 ) . "\xff\xff\xff\xff";
		try {
			// The pack's name is no longer the hash of its content, and its header length is wrong.
			[ $findings, , $peak ] = $this->read_one_pack( $name, null, $piece );
			self::assertSame( [ 'error:pack_hash' ], $findings );
			// One piece of 256 KiB, read by the backend as a copy of the stored pack, and little else.
			self::assertLessThan( 1.5 * $piece, $peak );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	public function test_a_pack_whose_header_cannot_be_read_is_read_in_the_same_pieces_whatever_memory_is_left_and_is_damage(): void {
		$name                                    = $this->add_pack( array_fill( 0, 6, 1048576 ) );
		$damaged                                 = substr( $this->backend->objects['data'][ $name ], 0, -4 ) . "\xff\xff\xff\xff";
		$this->backend->objects['data'][ $name ] = $damaged;
		try {
			// Without a header the pack is read whole in pieces of the check's size, 8 MiB.
			[ $findings, $ranges ] = $this->read_one_pack( $name );
			self::assertSame( [ 'error:pack_hash' ], $findings );
			self::assertSame( 2, $ranges, 'The length of the header, and the pack in one piece.' );
			// Into the private file: with a block left, as with no room at all, the same requests.
			foreach ( [ MemoryBudget::BLOCK, 0 ] as $room ) {
				[ $findings, $ranges ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( $room ) );
				self::assertSame( [ 'error:pack_hash' ], $findings, 'Damage, not memory.' );
				self::assertSame( 2, $ranges, 'The pack of 6 MiB in one piece.' );
			}
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	public function test_a_blob_is_opened_beside_none_of_its_piece(): void {
		// A large blob first, opened while the other blobs of its piece are still to come, when
		// a piece held in memory would still be held; then a small one, and one that the index
		// does not list here.
		$name = $this->add_pack( [ 1048576, 65536, 65536 ], false, 2 );
		try {
			[ $findings, , $peak ] = $this->read_one_pack( $name );
			self::assertContains( 'error:pack_header', $findings );
			// The large blob takes three times its size by itself: stored bytes, ciphertext and
			// plaintext; the piece of 1.13 MiB is in the private file, not in memory.
			self::assertLessThan( 3.5 * 1048576, $peak );
			self::assertGreaterThan( 3 * 1048576, $peak );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	public function test_a_piece_holds_whole_blobs_up_to_its_size_whatever_memory_is_left(): void {
		// Blobs of 2.5 MiB, whose copies have memory of their own.
		$name   = $this->add_pack( array_fill( 0, 4, 2621440 ) );
		$stored = 2621440 + 32;
		try {
			// Two header reads, the blobs in pieces, and the header as the rest of the pack.
			[ , $ranges ] = $this->read_one_pack( $name, null, 2 * $stored );
			self::assertSame( 2 + 2 + 1, $ranges, 'Two blobs fill a piece exactly.' );
			[ , $ranges ] = $this->read_one_pack( $name, null, 2 * $stored - 1 );
			self::assertSame( 2 + 4 + 1, $ranges );
			// With room for one blob at a time, the pieces are the same: the check read two blobs in
			// a piece of their own then, as their response held three times did not fit.
			$one                   = MemoryBudget::blob( new PackEntry( BlobType::Data, Id::of( 'blob' ), 0, $stored ) );
			[ $findings, $ranges ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( $one ), 2 * $stored );
			self::assertSame( [], $findings );
			self::assertSame( 2 + 2 + 1, $ranges, 'Two blobs in a piece, as with memory enough.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * Blobs of 50, 500 and 50 KB in one pack, with room for the middle one by itself: the three are
	 * one piece, and every blob is verified. The check ended the piece before the third blob, as
	 * the middle one counted beside the piece took more than was left, and read the rest of the
	 * pack only when PHP had not kept a block in its cache meanwhile (pack_unread).
	 */
	public function test_blobs_of_50_500_and_50_kb_are_one_piece_with_room_for_the_largest_by_itself(): void {
		$name = $this->add_pack( [ 51168, 511968, 51168 ] );
		try {
			$middle = MemoryBudget::blob( new PackEntry( BlobType::Data, Id::of( 'middle' ), 51200, 512000 ) );
			self::assertSame( MemoryBudget::BLOCK, $middle );
			// Two header reads, the blobs in one piece, and the header as the rest of the pack.
			[ $findings, $ranges, , , $lengths ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( $middle ) );
			self::assertSame( [], $findings );
			self::assertSame( 2 + 1 + 1, $ranges );
			self::assertSame( 614400, $lengths[2] );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * Stores a pack of tiny blobs as restic 0.20.0 writes a blob below 256 bytes: a zstd frame
	 * without a declared size, with a window of 1 KiB and one raw block; indexed, and gives its name.
	 */
	private function tiny_pack( int $count ): string {
		$cipher  = $this->repository->cipher();
		$body    = '';
		$header  = '';
		$entries = [];
		for ( $number = 0; $number < $count; ++$number ) {
			$content   = 'tiny blob ' . $number . ' ' . random_bytes( 180 );
			$size      = strlen( $content );
			$id        = Id::of( $content );
			$sealed    = $cipher->seal( "\x28\xb5\x2f\xfd\x00\x00" . substr( pack( 'V', $size << 3 | 1 ), 0, 3 ) . $content );
			$header   .= chr( 2 ) . pack( 'VV', strlen( $sealed ), $size ) . $id->bytes();
			$entries[] = new PackEntry( BlobType::Data, $id, strlen( $body ), strlen( $sealed ), $size );
			$body     .= $sealed;
		}
		$header                                  = $cipher->seal( $header );
		$body                                   .= $header . pack( 'V', strlen( $header ) );
		$name                                    = hash( 'sha256', $body );
		$this->backend->objects['data'][ $name ] = $body;
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $name => $entries ] ) );
		return $name;
	}

	/**
	 * Packs of many small blobs, as a site of many small files has them: 3,000 compressed blobs of
	 * 4 KiB, half of them random, and 8,000 tiny ones without a declared size. Each takes a block
	 * and the decoder's 2 MiB in the count, more than 3 MiB: with that room the budget asks PHP,
	 * whose free pages take their strings.
	 *
	 * @return iterable<string, array{string, int}>
	 */
	public static function many_small_blobs(): iterable {
		foreach ( [ 3, 5, 6 ] as $mib ) {
			yield '3,000 compressed blobs of 4 KiB, ' . $mib . ' MiB of room' => [ 'compressed', $mib ];
			yield '8,000 tiny blobs, ' . $mib . ' MiB of room' => [ 'tiny', $mib ];
		}
	}

	/**
	 * With 3, 5 and 6 MiB of room every blob of such a pack is verified, in the requests of a check
	 * without a budget: the length of the header, the header, and the pack in pieces of 8 MiB. The
	 * pack goes into the private file whatever room is left, and memory decides only whether a
	 * blob is opened. The check read such a pack in as many pieces as the room let a range and its
	 * copies take, and reported it as not read when not even its smallest piece fitted.
	 */
	#[DataProvider( 'many_small_blobs' )]
	public function test_every_blob_of_a_pack_of_many_small_blobs_is_verified_in_the_same_requests_whatever_room_is_left( string $kind, int $mib ): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$name = 'compressed' === $kind
			? $this->compressed_pack( array_map( static fn ( int $number ): string => random_bytes( 2048 ) . substr( str_repeat( 'blob ' . $number . ' ', 400 ), 0, 2048 ), range( 0, 2999 ) ) )
			: $this->tiny_pack( 8000 );
		try {
			$size                             = strlen( $this->backend->objects['data'][ $name ] );
			[ $without, $before, , , , $all ] = $this->read_one_pack( $name );
			[ $findings, $ranges, , $messages, , $verified ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( $mib * 1048576 ) );
			self::assertSame( [], $without );
			self::assertSame( [], $findings, implode( ' ', $messages ) );
			self::assertSame( $all, $verified, 'Every blob verified, as without a budget.' );
			self::assertGreaterThanOrEqual( 'compressed' === $kind ? 3000 : 8000, $verified, 'The blobs of the pack among them.' );
			self::assertSame( $before, $ranges, 'The requests of a check without a budget.' );
			self::assertSame( 2 + intdiv( $size + CheckRun::READ_PIECE - 1, CheckRun::READ_PIECE ) + 1, $ranges, 'The length of the header, the header, the blobs in pieces of 8 MiB and the header as the rest of the pack.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * @return iterable<string, array{string, int}>
	 */
	public static function content_lengths(): iterable {
		foreach ( [ 'index', 'header' ] as $wrong ) {
			yield 'the ' . $wrong . ' wrong, memory enough' => [ $wrong, 64 ];
			yield 'the ' . $wrong . ' wrong, memory short' => [ $wrong, 6 ];
		}
	}

	/**
	 * A pack whose header gives a compressed blob of 3 MiB another content length than the index,
	 * both authenticated, as a writer that records wrong lengths makes them; its name matches its
	 * content. restic compares the whole entry. The check compared offset and stored length only:
	 * it found nothing when the index was wrong, a damaged blob when the header was, and with
	 * memory short the warning pack_memory, which says that the header matches the index. The
	 * pack's header is the error now, whatever memory is left, and the blob is not opened.
	 */
	#[DataProvider( 'content_lengths' )]
	public function test_a_content_length_that_differs_in_header_and_index_is_a_header_error_whatever_memory_is_left( string $wrong, int $room ): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$name = $this->add_pack( [ 3 * 1048576 ], true, null, 'header' === $wrong ? 1 : 0, 'index' === $wrong ? 1 : 0 );
		try {
			[ $result ] = $this->check_with_budget( static fn (): MemoryBudget => self::leaving( $room * 1048576 ) );
			self::assertSame( [ 'error:pack_header:' . $name ], array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'] . ':' . $finding['object'], $result['findings'] ), 'Nothing else is found, about the blob neither.' );
			self::assertMatchesRegularExpression( '/^A blob in the pack header is not indexed as the header lists it: [0-9a-f]{64}$/', $result['findings'][0]['message'], 'The finding names the blob.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * Two blobs of one stored length whose index entries give each the other's offset: the
	 * lengths agree with the header, the offsets do not. restic compares the whole entry; the
	 * pack's header is the error, for each of the two, and neither blob is read from the index's
	 * offset.
	 */
	public function test_an_offset_that_differs_in_header_and_index_is_a_header_error(): void {
		$cipher = $this->repository->cipher();
		$values = [ random_bytes( 1000 ), random_bytes( 1000 ) ];
		$sealed = array_map( static fn ( string $value ): string => $cipher->seal( $value ), $values );
		$header = '';
		foreach ( $values as $number => $value ) {
			$header .= chr( 0 ) . pack( 'V', strlen( $sealed[ $number ] ) ) . Id::of( $value )->bytes();
		}
		$header = $cipher->seal( $header );
		$body   = $sealed[0] . $sealed[1] . $header . pack( 'V', strlen( $header ) );
		$name   = hash( 'sha256', $body );
		$length = strlen( $sealed[0] );

		$this->backend->objects['data'][ $name ] = $body;
		$this->repository->save_unpacked(
			ObjectType::Index,
			IndexFile::encode(
				[
					$name => [
						new PackEntry( BlobType::Data, Id::of( $values[1] ), 0, $length ),
						new PackEntry( BlobType::Data, Id::of( $values[0] ), $length, $length ),
					],
				]
			)
		);
		try {
			[ $result ] = $this->check_with_budget( static fn (): ?MemoryBudget => null );
			$messages   = [];
			foreach ( $result['findings'] as $finding ) {
				self::assertSame( 'error:pack_header:' . $name, $finding['severity'] . ':' . $finding['code'] . ':' . $finding['object'] );
				$messages[] = $finding['message'];
			}
			sort( $messages, SORT_STRING );
			$expected = array_map( static fn ( string $value ): string => 'A blob in the pack header is not indexed as the header lists it: ' . Id::of( $value )->hex(), $values );
			sort( $expected, SORT_STRING );
			self::assertSame( $expected, $messages );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * The length of a pack's header cannot be written to the private file, as on a disk that is
	 * full for a moment: the check ends with the storage error of the file, not with a finding
	 * about the pack's header, and the next request reads the pack.
	 */
	/**
	 * The private file cannot be read back once its piece was hashed, here because it is cut
	 * short meanwhile, as a disk that fails or another process can do it. That is the storage
	 * error of the file, not damage of the pack's blobs: the request ends with it, and no blob
	 * is reported as damaged. The file is cut when the first blob does not fit and PHP is asked
	 * to give back what it keeps, which here lets go of memory that other code held.
	 */
	public function test_a_piece_that_cannot_be_read_back_after_its_hash_ends_the_request_as_a_storage_error(): void {
		$work       = $this->work_dir();
		$range      = $work . '/' . CheckRun::RANGE_FILE;
		$held       = str_repeat( 'h', 16 * 1048576 );
		$cut        = false;
		$budget     = static function () use ( &$held, &$cut, $range ): MemoryBudget {
			return new MemoryBudget(
				memory_get_usage( true ) - 16 * 1048576 + 12 * 1048576 + MemoryBudget::MARGIN,
				static function () use ( &$held, &$cut, $range ): void {
					if ( ! $cut ) {
						$cut    = true;
						$held   = null;
						$handle = fopen( $range, 'r+b' );
						self::assertNotFalse( $handle );
						self::assertTrue( ftruncate( $handle, 0 ) );
						fclose( $handle );
					}
				}
			);
		};
		$repository = null;
		$loads      = 0;
		$extra      = null;
		// The header, which the check counts before it reads it since 2026-12, has 8 MiB more of
		// room than the pieces: a string of 8 MiB is held while the budget is made, let go for the
		// header and held again from the first piece on, so that the giving back that cuts the file
		// is the piece's.
		$counted    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$repository, &$loads, &$extra, $budget ): void {
				if ( ObjectType::Data !== $type ) {
					return;
				}
				if ( 'size' === $method ) {
					$loads = 0;
					$extra = str_repeat( 'e', 8 * 1048576 );
					$repository?->limit_memory( $budget() );
					$extra = null;
				} elseif ( 'load' === $method && 3 === ++$loads ) {
					$extra = str_repeat( 'e', 8 * 1048576 );
				}
			}
		);
		$repository = Repository::open( $counted, $this->repository->master_key(), new SystemRandom() );
		$run        = CheckRun::start( $repository, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			self::fail( 'The piece cannot be read back.' );
		} catch ( StorageFailed $error ) {
			self::assertSame( RangeFile::WRITE_FAILED, JobError::from_throwable( $error )->code, 'The disk of the site, not damage of the pack.' );
			self::assertSame( 'The downloaded range cannot be read back.', $error->getMessage() );
		}
		self::assertTrue( $cut );
		self::assertSame( [], $run->result()['findings'], 'No blob is reported as damaged.' );
		self::assertFileDoesNotExist( $range );
	}

	public function test_a_header_that_cannot_be_written_to_the_private_file_ends_the_request_as_a_storage_error(): void {
		$full     = true;
		$unstable = Repository::open(
			new HookedBackend(
				$this->backend,
				static function ( string $method, ?ObjectType $type, string $name = '', int $offset = 0, ?int $length = null ) use ( &$full ): void {
					// The length of a header is the only download of four bytes.
					if ( $full && 'load' === $method && ObjectType::Data === $type && 4 === $length ) {
						$full = false;
						StorageFailed::raise( 'The downloaded answer could not be written completely.' );
					}
				}
			),
			$this->repository->master_key(),
			new SystemRandom()
		);
		$work = $this->work_dir();
		$run  = CheckRun::start( $unstable, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			self::fail( 'The header cannot be written.' );
		} catch ( StorageFailed $error ) {
			self::assertSame( RangeFile::WRITE_FAILED, JobError::from_throwable( $error )->code, 'The disk of the site, not damage of the pack.' );
			self::assertSame( 'The next range of the pack could not be written to the private working directory.', $error->getMessage() );
		}
		self::assertFalse( $full );
		self::assertFileDoesNotExist( $work . '/' . CheckRun::RANGE_FILE );
		$run = CheckRun::resume( $unstable, $work, $this->identity, new SystemClock() );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		self::assertSame( [], $run->result()['findings'], 'No finding about the pack.' );
	}

	public function test_a_compressed_blob_needs_room_for_twice_its_content_before_the_check_opens_it(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		// Text that compresses about three times. Each frame of 7 MiB of text is larger than a
		// block and takes memory of its own.
		$name = $this->compressed_pack( [ self::text( 7 * 1048576, 1 ), self::text( 7 * 1048576, 2 ) ] );
		try {
			$entries = PackReader::read_header( $this->repository->cipher(), substr( $this->backend->objects['data'][ $name ], -4 - unpack( 'V', substr( $this->backend->objects['data'][ $name ], -4 ) )[1], -4 ), strlen( $this->backend->objects['data'][ $name ] ) );
			$needs   = array_map( static fn ( PackEntry $entry ): int => MemoryBudget::blob( $entry ), $entries );
			foreach ( $entries as $number => $entry ) {
				self::assertGreaterThan( MemoryBudget::BLOCK, $entry->length );
				// The block that Poly1305's pages took while the blob was decrypted, the frame, and
				// what the decoder requires for twice the content; far more than the stored bytes.
				self::assertSame( MemoryBudget::BLOCK + MemoryBudget::own( $entry->length - 31 ) + MemoryBudget::decoding( 7 * 1048576 ), $needs[ $number ], 'Decoding takes twice the content.' );
			}
			[ $findings ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( max( $needs ) ) );
			self::assertSame( [], $findings );
			// Where PHP's free pages take Poly1305's pages and the decoder's first buffer, a blob takes
			// the frame and what decoding takes without blocks; with one byte less than that, no blob
			// is opened in any heap.
			$least                              = min( array_map( static fn ( PackEntry $entry ): int => MemoryBudget::own( $entry->length - 31 ) + MemoryBudget::decoding( 7 * 1048576, null, false ), $entries ) );
			[ $findings, $ranges, , $messages ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( $least - 1 ) );
			self::assertSame( [ 'warning:pack_memory' ], $findings );
			self::assertStringStartsWith( '2 of the 2 blobs of the pack could not be opened', $messages[0] );
			self::assertSame( 2 + 2, $ranges, 'The pack was read as with memory enough: its blobs in one piece, and the rest.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	public function test_a_blob_that_the_decoder_cannot_decode_in_the_memory_left_is_a_warning_and_no_damage(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$name = $this->wide_pack( BlobType::Data, random_bytes( 1000 ) );
		try {
			self::leave_64_mib();
			// The budget does not count the window of a frame; the decoder refuses it after the download.
			[ $findings, $ranges ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( 16 * 1048576 ) );
			self::assertSame( [ 'warning:pack_memory' ], $findings, 'A refusal for memory is no damage.' );
			self::assertSame( 4, $ranges, 'The length of the header, the header, the blob and the rest of the pack were read.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * A blob of two frames, which restic does not write: the first declares its size, the second
	 * does not and has a window of 64 MiB. The count before the download is that of a blob as
	 * restic writes it, one frame that declares its size, and fits; the decoder's own guard
	 * decides for the second frame once the piece is there, and refuses it: the blob is reported
	 * as not verified, and no damage is reported.
	 */
	public function test_a_blob_of_two_frames_whose_second_does_not_fit_is_a_warning_and_no_damage(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$name = $this->wide_pack( BlobType::Data, random_bytes( 1000 ), random_bytes( 1000 ) );
		try {
			self::leave_64_mib();
			[ $findings, $ranges ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( 16 * 1048576 ) );
			self::assertSame( [ 'warning:pack_memory' ], $findings, 'A refusal for memory is no damage.' );
			self::assertSame( 4, $ranges, 'The length of the header, the header, the blob and the rest of the pack were read.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * @return iterable<string, array{int, int}>
	 */
	public static function oversized_blobs(): iterable {
		yield 'content beyond the largest chunk' => [ 1000, 8388609 ];
		yield 'stored beyond the largest chunk' => [ 8388641, 0 ];
	}

	/**
	 * A data blob whose header entry gives it a length that restic never writes is damage, not a
	 * blob too large for the memory left: restic's chunks are at most 8 MiB.
	 */
	#[DataProvider( 'oversized_blobs' )]
	public function test_a_data_blob_that_claims_more_than_restic_writes_is_damage( int $stored, int $content ): void {
		$cipher                                  = $this->repository->cipher();
		$sealed                                  = $cipher->seal( random_bytes( $stored - 32 ) );
		$id                                      = Id::of( 'claimed' );
		$header                                  = $cipher->seal( ( 0 === $content ? chr( 0 ) . pack( 'V', $stored ) : chr( 2 ) . pack( 'VV', $stored, $content ) ) . $id->bytes() );
		$body                                    = $sealed . $header . pack( 'V', strlen( $header ) );
		$name                                    = hash( 'sha256', $body );
		$this->backend->objects['data'][ $name ] = $body;
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $name => [ new PackEntry( BlobType::Data, $id, 0, $stored, $content ) ] ] ) );
		try {
			$result = $this->check();
			$found  = array_values( array_filter( $result['findings'], static fn ( array $finding ): bool => $id->hex() === $finding['object'] || $name === $finding['object'] ) );
			self::assertSame( [ 'error:blob_corrupt' ], array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'], $found ) );
			self::assertSame( 'The pack header gives the data blob a length that restic never writes.', $found[0]['message'] );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	public function test_a_refusal_for_memory_keeps_the_damage_found_before_it_in_the_same_pack(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		// A blob whose content does not match the ID that the header and the index give it, as a
		// writer that records a wrong ID leaves it, then a blob in a frame whose decoding does not
		// fit (wide_frame()). The pack matches its name and its header the index.
		$cipher                                  = $this->repository->cipher();
		$wrong                                   = $cipher->seal( random_bytes( 1000 ) );
		$content                                 = random_bytes( 1000 );
		$wide                                    = $cipher->seal( self::wide_frame( $content ) );
		$entries                                 = [ new PackEntry( BlobType::Data, Id::of( 'another content' ), 0, strlen( $wrong ) ), new PackEntry( BlobType::Data, Id::of( $content ), strlen( $wrong ), strlen( $wide ), strlen( $content ) ) ];
		$header                                  = $cipher->seal( chr( 0 ) . pack( 'V', strlen( $wrong ) ) . $entries[0]->id->bytes() . chr( 2 ) . pack( 'VV', strlen( $wide ), strlen( $content ) ) . $entries[1]->id->bytes() );
		$body                                    = $wrong . $wide . $header . pack( 'V', strlen( $header ) );
		$name                                    = hash( 'sha256', $body );
		$this->backend->objects['data'][ $name ] = $body;
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $name => $entries ] ) );
		try {
			self::leave_64_mib();
			$result = $this->check();
			$found  = array_values( array_filter( $result['findings'], static fn ( array $finding ): bool => in_array( $finding['object'], [ $name, $entries[0]->id->hex() ], true ) ) );
			self::assertSame( [ 'error:blob_corrupt', 'warning:pack_memory' ], array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'], $found ) );
			self::assertSame( $entries[0]->id->hex(), $found[0]['object'] );
			self::assertStringStartsWith( '1 of the 2 blobs of the pack could not be opened', $found[1]['message'] );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	public function test_a_pack_whose_header_cannot_be_read_is_damage_also_with_no_room_left(): void {
		$name                                    = $this->add_pack( array_fill( 0, 2, 65536 ) );
		$this->backend->objects['data'][ $name ] = substr( $this->backend->objects['data'][ $name ], 0, -4 ) . "\xff\xff\xff\xff";
		try {
			// A limit of one byte: no blob could be opened, but the pack is read into the file whole.
			[ $findings, $ranges ] = $this->read_one_pack( $name, static fn (): MemoryBudget => new MemoryBudget( 1 ) );
			self::assertSame( [ 'error:pack_hash' ], $findings, 'Damage, not memory.' );
			self::assertSame( 2, $ranges, 'The length of the header, and the pack in one piece.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * Memory that other code takes while a pack is read keeps the check from opening its later
	 * blobs, never from reading the pack: its hash is read from the private file. A damaged pack
	 * is reported as damaged. The check ended such a pack as pack_unread, with the damage of the
	 * blobs it had opened.
	 */
	public function test_a_damaged_pack_is_reported_as_damaged_whatever_memory_other_code_takes_while_it_is_read(): void {
		// Two blobs of 2.5 MiB, which take memory of their own, the first with a bit flipped.
		$name                                    = $this->add_pack( array_fill( 0, 2, 2621440 ) );
		$stored                                  = 2621440 + 32;
		$pack                                    = $this->backend->objects['data'][ $name ];
		$this->backend->objects['data'][ $name ] = substr_replace( $pack, chr( ord( $pack[100] ) ^ 1 ), 100, 1 );
		unset( $pack );
		$kept       = [];
		$budget     = null;
		$repository = null;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type, string $requested = '', int $offset = 0 ) use ( $name, $stored, &$kept, &$budget, &$repository ): void {
				if ( ObjectType::Data !== $type || $name !== $requested ) {
					return;
				}
				if ( 'size' === $method ) {
					// Room for one blob at a time.
					$budget = self::leaving( MemoryBudget::blob( new PackEntry( BlobType::Data, Id::of( 'blob' ), 0, $stored ) ) );
					$repository?->limit_memory( $budget );
				} elseif ( 'load' === $method && 0 === $offset && null !== $budget && [] === $kept ) {
					// While the blobs arrive, other code keeps more than the memory left.
					$kept[] = str_repeat( 'k', $budget->measure() + MemoryBudget::BLOCK );
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 100 );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			// The findings about the pack and every blob in it: no blob is reported beside the
			// pack's hash, damaged or not verified. (Packs that the check reads after it meet the
			// memory that other code keeps, and may report their blobs as not verified.)
			$objects = [ $name, ...$this->blobs_of( $name ) ];
			$found   = array_values( array_filter( $run->result()['findings'], static fn ( array $finding ): bool => in_array( $finding['object'], $objects, true ) ) );
			self::assertSame( [ 'error:pack_hash:' . $name ], array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'] . ':' . $finding['object'], $found ) );
			self::assertCount( 3, $objects, 'The pack and its two blobs.' );
			self::assertCount( 1, $kept );
		} finally {
			$kept = [];
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	public function test_a_blob_that_fits_the_memory_left_exactly_is_opened(): void {
		// A blob of 2.5 MiB: its stored bytes, ciphertext and plaintext have memory of their own,
		// and Poly1305's pages take a new block, unless PHP's free pages take them (MemoryBudget::
		// blob() asks): then the blob takes that block less.
		$name  = $this->add_pack( [ 2621440 ] );
		$need  = MemoryBudget::blob( new PackEntry( BlobType::Data, Id::of( 'blob' ), 0, 2621472 ) );
		$least = MemoryBudget::own( 2621472 ) + MemoryBudget::own( 2621440 ) + MemoryBudget::own( 2621441 );
		self::assertSame( $least + MemoryBudget::BLOCK, $need );
		try {
			[ $findings ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( $need ) );
			self::assertSame( [], $findings, 'With exactly its need left, the blob is verified.' );
			[ $findings ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( $least - 1 ) );
			self::assertSame( [ 'warning:pack_memory' ], $findings );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * A blob that does not fit until PHP has given back what it keeps, and then fits exactly:
	 * here what PHP gives back is a string of 4 MiB, let go when the budget asks.
	 */
	public function test_a_blob_that_fits_the_memory_left_exactly_once_php_has_given_back_is_opened(): void {
		$name  = $this->add_pack( [ 2621440 ] );
		$need  = MemoryBudget::blob( new PackEntry( BlobType::Data, Id::of( 'blob' ), 0, 2621472 ) );
		$least = MemoryBudget::own( 2621472 ) + MemoryBudget::own( 2621440 ) + MemoryBudget::own( 2621441 );
		$held  = [];
		try {
			// With what the blob takes left, it is verified; with one byte less than what it takes
			// in any heap, it is not.
			$outcomes = [
				0                  => [],
				$least - $need - 1 => [ 'warning:pack_memory' ],
			];
			foreach ( $outcomes as $less => $expected ) {
				[ $findings ] = $this->read_one_pack(
					$name,
					static function () use ( $need, $less, &$held ): MemoryBudget {
						gc_mem_caches();
						$reserved = memory_get_usage( true );
						$held[]   = str_repeat( 'h', 4 * 1048576 );
						return new MemoryBudget(
							$reserved + $need + $less + MemoryBudget::MARGIN,
							static function () use ( &$held ): void {
								$held = [];
							}
						);
					}
				);
				self::assertSame( $expected, $findings, 0 === $less ? 'With exactly its need left once PHP gave back, the blob is verified.' : 'Less than it takes in any heap, and it is not.' );
				self::assertSame( [], $held, 'PHP was asked to give back.' );
			}
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * A pack whose header lists a blob as the index does not, beside a blob that does not fit
	 * the memory left: the header is the error, and no warning says that the header matches the
	 * index, which pack_memory would.
	 */
	public function test_a_pack_whose_header_does_not_match_the_index_is_no_pack_memory_beside_it(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$cipher  = $this->repository->cipher();
		$large   = random_bytes( 3 * 1048576 );
		$text    = str_repeat( 'a text that compresses ', 4000 );
		$sealed  = [ $cipher->seal( $large ), $cipher->seal( (string) zstd_compress( $text, 3 ) ) ];
		$header  = $cipher->seal( chr( 0 ) . pack( 'V', strlen( $sealed[0] ) ) . Id::of( $large )->bytes() . chr( 2 ) . pack( 'VV', strlen( $sealed[1] ), strlen( $text ) ) . Id::of( $text )->bytes() );
		$body    = $sealed[0] . $sealed[1] . $header . pack( 'V', strlen( $header ) );
		$name    = hash( 'sha256', $body );
		$entries = [
			new PackEntry( BlobType::Data, Id::of( $large ), 0, strlen( $sealed[0] ) ),
			// The index gives the compressed blob one byte more of content than the header.
			new PackEntry( BlobType::Data, Id::of( $text ), strlen( $sealed[0] ), strlen( $sealed[1] ), strlen( $text ) + 1 ),
		];

		$this->backend->objects['data'][ $name ] = $body;
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $name => $entries ] ) );
		try {
			// Room for pieces of 1 MiB, also beside a block that PHP keeps cached, not for the blob of 3 MiB.
			[ $findings ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( 3 * MemoryBudget::BLOCK ) );
			self::assertSame( [ 'error:pack_header' ], $findings, 'The blob of 3 MiB was not opened, and the header is not right.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * Stores a pack of data blobs of the given contents with its header, and gives its name and the
	 * header's entries; no index file lists it. With $framed each blob is stored compressed, as a
	 * zstd frame of one raw block that declares its size, which needs no extension to write.
	 *
	 * @param list<string> $contents Contents of the blobs, up to 128 KiB each.
	 * @return array{string, list<PackEntry>} Name and the entries of its header.
	 */
	private function unindexed_pack( array $contents, bool $framed = false ): array {
		$cipher  = $this->repository->cipher();
		$body    = '';
		$header  = '';
		$entries = [];
		foreach ( $contents as $content ) {
			$id        = Id::of( $content );
			$sealed    = $cipher->seal( $framed ? "\x28\xb5\x2f\xfd\xa0" . pack( 'V', strlen( $content ) ) . substr( pack( 'V', strlen( $content ) << 3 | 1 ), 0, 3 ) . $content : $content );
			$header   .= $framed ? chr( 2 ) . pack( 'VV', strlen( $sealed ), strlen( $content ) ) . $id->bytes() : chr( 0 ) . pack( 'V', strlen( $sealed ) ) . $id->bytes();
			$entries[] = new PackEntry( BlobType::Data, $id, strlen( $body ), strlen( $sealed ), $framed ? strlen( $content ) : 0 );
			$body     .= $sealed;
		}
		$header                                  = $cipher->seal( $header );
		$body                                   .= $header . pack( 'V', strlen( $header ) );
		$name                                    = hash( 'sha256', $body );
		$this->backend->objects['data'][ $name ] = $body;
		return [ $name, $entries ];
	}

	/**
	 * The third review's finding 5: the header of a pack lists a blob that the index has in
	 * another pack, and the index lists another blob at its place in this one. The numbers of
	 * entries agree, and the header's entry was compared only with the location that the index
	 * keeps, in the other pack: the check reported nothing, while a restore of the other blob
	 * refused it as damage. The header and the index's entries for the pack are compared as sets
	 * now, from both sides, as restic compares them.
	 */
	public function test_a_header_entry_whose_place_the_index_gives_another_blob_is_a_header_error(): void {
		$listed            = random_bytes( 1000 );
		[ $first, $kept ]  = $this->unindexed_pack( [ $listed ] );
		[ $second, $head ] = $this->unindexed_pack( [ $listed ] );
		$other             = new PackEntry( BlobType::Data, Id::of( random_bytes( 1000 ) ), $head[0]->offset, $head[0]->length );
		$this->repository->save_unpacked(
			ObjectType::Index,
			IndexFile::encode(
				[
					$first  => $kept,
					$second => [ $other ],
				]
			)
		);
		try {
			[ $findings, , , $messages ] = $this->read_one_pack( $second );
			self::assertSame( [ 'error:pack_header' ], $findings );
			self::assertSame( [ 'The pack header and the index list different blobs.' ], $messages );
			[ $findings ] = $this->read_one_pack( $first );
			self::assertSame( [], $findings, 'The first pack is as its index entries say.' );
		} finally {
			unset( $this->backend->objects['data'][ $first ], $this->backend->objects['data'][ $second ] );
		}
	}

	/**
	 * A blob that the index lists in two packs is compared with the header of each: the index
	 * keeps one location of a blob (ADR 0031), and the header's entry was compared only in the
	 * pack of that location. Here the index gives the blob another place in the second pack than
	 * that pack's header gives it.
	 */
	public function test_a_blob_in_two_packs_is_compared_with_the_header_of_each(): void {
		$shared            = random_bytes( 2000 );
		[ $first, $kept ]  = $this->unindexed_pack( [ $shared ] );
		[ $second, $head ] = $this->unindexed_pack( [ random_bytes( 1000 ), $shared ] );
		$moved             = new PackEntry( BlobType::Data, $head[1]->id, $head[1]->offset - 1, $head[1]->length );
		$this->repository->save_unpacked(
			ObjectType::Index,
			IndexFile::encode(
				[
					$first  => $kept,
					$second => [ $head[0], $moved ],
				]
			)
		);
		try {
			[ $findings ] = $this->read_one_pack( $second );
			self::assertSame( [ 'error:pack_header' ], $findings );
			[ $findings ] = $this->read_one_pack( $first );
			self::assertSame( [], $findings );
		} finally {
			unset( $this->backend->objects['data'][ $first ], $this->backend->objects['data'][ $second ] );
		}
	}

	/**
	 * Index entries for the second pack of two that hold the same blobs, which differ from that
	 * pack's header in one field: the index lists the first pack first and keeps its locations.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function changed_index_entries(): iterable {
		yield 'none' => [ 'none' ];
		yield 'the type of a blob' => [ 'type' ];
		yield 'the stored lengths of two blobs, swapped' => [ 'lengths' ];
		yield 'the content length of a compressed blob' => [ 'content' ];
	}

	/**
	 * Every field of the index's entries for a pack is compared with the pack's header, also for
	 * blobs whose location that the index keeps is another pack, as restic compares each header
	 * entry with all of the index's locations of its blob: a blob listed as a tree where the header
	 * has a data blob, two stored lengths swapped, which keeps the size of the pack, and a content
	 * length one byte longer are each the error pack_header in the second pack, and the first pack
	 * stays without a finding. Until 2026-12 the check compared such entries only by their number.
	 */
	#[DataProvider( 'changed_index_entries' )]
	public function test_every_field_of_the_index_entries_for_a_pack_is_compared_with_its_header( string $change ): void {
		if ( 'content' === $change ) {
			$this->repository = $this->format_2();
		}
		$contents          = [ random_bytes( 1000 ), random_bytes( 3000 ) ];
		[ $first, $kept ]  = $this->unindexed_pack( $contents, 'content' === $change );
		[ $second, $head ] = $this->unindexed_pack( $contents, 'content' === $change );
		$listed            = match ( $change ) {
			'type'    => [ new PackEntry( BlobType::Tree, $head[0]->id, $head[0]->offset, $head[0]->length ), $head[1] ],
			'lengths' => [ new PackEntry( BlobType::Data, $head[0]->id, $head[0]->offset, $head[1]->length ), new PackEntry( BlobType::Data, $head[1]->id, $head[1]->offset, $head[0]->length ) ],
			'content' => [ new PackEntry( BlobType::Data, $head[0]->id, $head[0]->offset, $head[0]->length, $head[0]->uncompressed_length + 1 ), $head[1] ],
			default   => $head,
		};
		$this->repository->save_unpacked(
			ObjectType::Index,
			IndexFile::encode(
				[
					$first  => $kept,
					$second => $listed,
				]
			)
		);
		try {
			// Only the comparison is asked about: without zstd the compressed blobs are not opened.
			[ $findings, , , $messages ] = $this->read_one_pack( $second );
			$header                      = array_values( array_filter( array_map( null, $findings, $messages ), static fn ( array $finding ): bool => 'error:pack_header' === $finding[0] ) );
			self::assertSame( 'none' === $change ? [] : [ [ 'error:pack_header', 'The pack header and the index list different blobs.' ] ], $header );
			self::assertNotContains( 'error:pack_size', $findings, 'The pack has the size that the index gives it.' );
			[ $findings ] = $this->read_one_pack( $first );
			self::assertSame( [], array_values( array_filter( $findings, static fn ( string $finding ): bool => str_starts_with( $finding, 'error:' ) ) ), 'The first pack is as its index entries say.' );
		} finally {
			unset( $this->backend->objects['data'][ $first ], $this->backend->objects['data'][ $second ] );
		}
	}

	/**
	 * What must stay without a finding where restic finds none: a blob in two packs whose index
	 * entries are right, and a pack that two index files list alike, of which the check warns that
	 * several index files list it (pack_in_several_indexes) and compares the header with the first.
	 */
	public function test_a_blob_in_two_packs_and_a_pack_in_two_index_files_are_no_header_error(): void {
		$shared            = random_bytes( 2000 );
		[ $first, $kept ]  = $this->unindexed_pack( [ $shared ] );
		[ $second, $head ] = $this->unindexed_pack( [ random_bytes( 1000 ), $shared ] );
		$listing           = [
			$first  => $kept,
			$second => $head,
		];
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( $listing ) );
		$this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $second => array_reverse( $head ) ] ) );
		try {
			[ $findings, , , , , $verified ] = $this->read_one_pack( $second );
			self::assertSame( [ 'warning:pack_in_several_indexes' ], $findings );
			[ $findings ] = $this->read_one_pack( $first );
			self::assertSame( [], $findings );
			self::assertGreaterThanOrEqual( 3, $verified );
		} finally {
			unset( $this->backend->objects['data'][ $first ], $this->backend->objects['data'][ $second ] );
		}
	}

	/**
	 * A check begun before the digests of the packs' entries (2026-12) resumes with a checkpoint
	 * that has none: it compares the number of a pack's entries as before, and reports nothing
	 * about a sound pack.
	 */
	public function test_a_checkpoint_without_digests_compares_the_number_of_entries(): void {
		$work = $this->work_dir();
		$run  = CheckRun::start( $this->repository, $work, $this->identity, new SystemClock(), new SystemRandom(), 100 );
		while ( 'read' !== $run->progress()['phase'] ) {
			self::assertFalse( $run->advance( 0.0 ) );
		}
		$state = json_decode( (string) file_get_contents( $work . '/state.json' ), true, flags: JSON_THROW_ON_ERROR );
		self::assertIsArray( $state );
		foreach ( $state['packs'] as $pack => $values ) {
			self::assertCount( 3, $values, 'Size, number and digest of the entries.' );
			$state['packs'][ $pack ] = array_slice( $values, 0, 2 );
		}
		file_put_contents( $work . '/state.json', json_encode( $state, JSON_THROW_ON_ERROR ) );
		$run = CheckRun::resume( $this->repository, $work, $this->identity, new SystemClock() );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		self::assertSame( [], $run->result()['findings'] );
		self::assertGreaterThan( 0, $run->result()['stats']['blobs_verified'] ?? 0 );
	}

	/**
	 * A sound pack whose header does not fit into the memory left is not read for its header: its
	 * pieces are downloaded and hashed as for a header that cannot be read, and the pack is the
	 * warning pack_header_memory, which says that it matches its name and that its blobs were not
	 * verified. Until 2026-12 the header and its entries were read outside the budget, and with
	 * less left than they take PHP ended the request (the third review's finding 3). With memory
	 * enough the same pack is verified.
	 */
	public function test_a_sound_pack_whose_header_does_not_fit_is_hashed_and_the_warning_pack_header_memory(): void {
		$name = $this->add_pack( array_fill( 0, 3000, 100 ) );
		try {
			// 1 MiB of room: less than a block, where PHP is not asked about its free pages and each
			// string of the header's opening counts a block.
			[ $findings, $ranges, , $messages, , $verified ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( 1048576 ) );
			self::assertSame( [ 'warning:pack_header_memory' ], $findings );
			self::assertStringStartsWith( 'The header of the pack does not fit into the memory that PHP has left and was not read', $messages[0] );
			self::assertStringContainsString( 'the pack matches its name', $messages[0] );
			self::assertSame( 2, $ranges, 'The length of the header, and the pack in one piece; the header itself is not downloaded.' );
			[ $findings, $ranges, , , , $all ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( 64 * 1048576 ) );
			self::assertSame( [], $findings );
			self::assertSame( 4, $ranges, 'The length of the header, the header, its blobs in one piece and the rest after them in another.' );
			self::assertSame( $verified + 3000, $all, 'With memory enough its 3,000 blobs are verified.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * What reading a header takes is counted from the length that the pack's last four bytes claim,
	 * before the header is downloaded: an entry for every 37 bytes that so many bytes can hold, 352
	 * bytes each (CheckRun::ENTRY_MEMORY), beside the opening of that many stored bytes. A claim of
	 * 7.5 MiB, room for 212,548 entries, is not downloaded with less room than its entries take, also
	 * where the opening and half of the entries would plainly fit, and is downloaded with room for
	 * four strings of its length and the entries. Either way the pack is damage.
	 */
	public function test_what_a_header_takes_is_counted_from_the_length_that_the_pack_claims(): void {
		// Not the length of a piece, in which a pack whose header is not read is read.
		$claim   = 7864320;
		$entries = intdiv( $claim - 32, 37 ) * 352;
		$name    = $this->add_pack( array_fill( 0, 140, 65536 ) );
		$packed  = $this->backend->objects['data'][ $name ];
		// The last four bytes claim the header; the pack keeps its size, which holds the claim.
		$this->backend->objects['data'][ $name ] = substr( $packed, 0, -4 ) . pack( 'V', $claim );
		try {
			// Less than the entries alone take: no asking of PHP lets the header fit.
			[ $findings, , , , $lengths ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( $entries - 1048576 ) );
			self::assertSame( [ 'error:pack_hash' ], $findings );
			self::assertNotContains( $claim, $lengths, 'The header that the pack claims was not downloaded.' );
			[ $findings, , , , $lengths ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( 4 * ( $claim + MemoryBudget::BLOCK ) + $entries ) );
			self::assertSame( [ 'error:pack_hash' ], $findings );
			self::assertContains( $claim, $lengths, 'The header that the pack claims was downloaded.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * A header that fits only once PHP has given back what it keeps is read, as a piece's blobs
	 * are: here what PHP gives back is a string of 16 MiB, let go when the budget asks, and the
	 * room left then is what the opening of the header counts at most, four blocks, its 3,000
	 * entries and 4 MiB, more than a block that PHP may take before the header is counted. Before
	 * PHP gives back, the room is less than the entries alone take.
	 */
	public function test_a_header_that_fits_once_php_has_given_back_is_read(): void {
		$name = $this->add_pack( array_fill( 0, 3000, 100 ) );
		$room = 4 * MemoryBudget::BLOCK + 3000 * 352 + 4 * 1048576;
		$held = [];
		try {
			[ $findings ] = $this->read_one_pack(
				$name,
				static function () use ( $room, &$held ): MemoryBudget {
					gc_mem_caches();
					$reserved = memory_get_usage( true );
					$held[]   = str_repeat( 'h', 16 * 1048576 );
					return new MemoryBudget(
						$reserved + $room + MemoryBudget::MARGIN,
						static function () use ( &$held ): void {
							$held = [];
						}
					);
				}
			);
			self::assertSame( [], $findings, 'The header and the blobs were read once PHP gave back.' );
			self::assertSame( [], $held, 'PHP was asked to give back.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * The length of a header comes from the last four bytes of the pack, before anything is
	 * authenticated. A pack whose last four bytes claim a large header is read for its hash
	 * whether that header fits or not, and is damage (pack_hash), never the warning.
	 */
	public function test_a_pack_whose_last_bytes_claim_a_large_header_is_damage_whether_or_not_the_header_fits(): void {
		$name   = $this->add_pack( array_fill( 0, 30, 65536 ) );
		$packed = $this->backend->objects['data'][ $name ];
		// The last four bytes claim a header of 1 MiB; the pack keeps its size.
		$this->backend->objects['data'][ $name ] = substr( $packed, 0, -4 ) . pack( 'V', 1048576 );
		try {
			foreach ( [ MemoryBudget::BLOCK, 64 * 1048576 ] as $room ) {
				[ $findings ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( $room ) );
				self::assertSame( [ 'error:pack_hash' ], $findings, 'Room for ' . $room . ' bytes.' );
			}
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * What memory kept from being verified is counted apart from the other warnings, in packs and
	 * in blobs (ADR 0022): a pack whose header was not read with the blobs that the index lists
	 * for it, a pack of which some blobs were not opened with those blobs. A check that verified
	 * all it sampled counts none.
	 */
	public function test_what_memory_kept_from_being_verified_is_counted_in_packs_and_blobs(): void {
		$header = $this->add_pack( array_fill( 0, 3000, 100 ) );
		$blobs  = $this->add_pack( [ 3 * 1048576, 3 * 1048576 + 1, 100 ] );
		try {
			[ $findings, , , , , , $stats ] = $this->read_one_pack( $header, static fn (): MemoryBudget => self::leaving( 1048576 ) );
			self::assertSame( [ 'warning:pack_header_memory' ], $findings );
			self::assertSame( [ 1, 3000 ], [ $stats['packs_unverified_memory'], $stats['blobs_unverified_memory'] ], 'The pack, and every blob the index lists for it.' );
			[ $findings, , , $messages, , , $stats ] = $this->read_one_pack( $blobs, static fn (): MemoryBudget => self::leaving( 4 * 1048576 ) );
			self::assertSame( [ 'warning:pack_memory' ], $findings );
			self::assertStringStartsWith( '2 of the 3 blobs of the pack could not be opened', $messages[0] );
			self::assertSame( [ 1, 2 ], [ $stats['packs_unverified_memory'], $stats['blobs_unverified_memory'] ], 'The pack, and its two blobs that were not opened.' );
			[ $findings, , , , , , $stats ] = $this->read_one_pack( $blobs, static fn (): MemoryBudget => self::leaving( 64 * 1048576 ) );
			self::assertSame( [], $findings );
			self::assertSame( [ 0, 0 ], [ $stats['packs_unverified_memory'], $stats['blobs_unverified_memory'] ], 'Everything sampled was verified.' );
			self::assertArrayNotHasKey( 'packs_blobs_counted_memory', $stats, 'What the check counts for itself stays with it.' );
		} finally {
			unset( $this->backend->objects['data'][ $header ], $this->backend->objects['data'][ $blobs ] );
		}
	}

	/**
	 * A check that the version before began, and that met a pack which memory kept from being
	 * verified before it was resumed, knows that pack from its findings but not the blobs that
	 * were not opened in it: their number is left out rather than given too low.
	 */
	public function test_a_check_begun_before_the_blobs_were_counted_gives_no_number_of_blobs(): void {
		$header = $this->add_pack( array_fill( 0, 3000, 100 ) );
		try {
			[ $findings, , , , , , $stats, $work ] = $this->read_one_pack( $header, static fn (): MemoryBudget => self::leaving( 1048576 ) );
			self::assertSame( [ 'warning:pack_header_memory' ], $findings );
			self::assertSame( [ 1, 3000 ], [ $stats['packs_unverified_memory'], $stats['blobs_unverified_memory'] ] );
			// One memory warning more than packs whose blobs were counted: the blobs that were
			// counted are not all of them.
			$state = json_decode( (string) file_get_contents( $work . '/state.json' ), true, flags: JSON_THROW_ON_ERROR );
			self::assertIsArray( $state );
			self::assertSame( 1, $state['stats']['packs_blobs_counted_memory'] ?? null );
			unset( $state['stats']['packs_blobs_counted_memory'] );
			file_put_contents( $work . '/state.json', json_encode( $state, JSON_THROW_ON_ERROR ) );
			$stats = CheckRun::resume( $this->repository, $work, $this->identity, new SystemClock() )->result()['stats'];
			self::assertSame( 1, $stats['packs_unverified_memory'] );
			self::assertArrayNotHasKey( 'blobs_unverified_memory', $stats, 'Not known, so not given.' );
		} finally {
			unset( $this->backend->objects['data'][ $header ] );
		}
	}

	/**
	 * With no room left a pack is still read whole for its hash. Since 2026-12 its header is not
	 * read either, as what reading it takes is counted first: the pack is the warning
	 * pack_header_memory, read in the requests of a pack whose header cannot be read; once the
	 * header is read, its blob alone is not opened (pack_memory).
	 */
	public function test_a_pack_is_read_whole_with_no_room_left_and_neither_its_header_nor_its_blobs_are_opened(): void {
		$name = $this->add_pack( [ 65536 ] );
		try {
			// A limit of one byte: neither the header nor the blob fits, but the pack is read for its hash.
			[ $findings, $ranges, , $messages ] = $this->read_one_pack( $name, static fn (): MemoryBudget => new MemoryBudget( 1 ) );
			self::assertSame( [ 'warning:pack_header_memory' ], $findings, 'Memory, not damage.' );
			self::assertStringStartsWith( 'The header of the pack does not fit into the memory that PHP has left', $messages[0] );
			self::assertSame( 1 + 1, $ranges, 'The length of the header, and the pack in one piece.' );
			[ $findings, $ranges, , $messages ] = $this->read_one_pack( $name, static fn (): MemoryBudget => self::leaving( 0 ), CheckRun::READ_PIECE, true );
			self::assertSame( [ 'warning:pack_memory' ], $findings, 'Memory, not damage.' );
			self::assertStringStartsWith( 'The only blob of the pack could not be opened', $messages[0] );
			self::assertSame( 2 + 2, $ranges, 'The length of the header, the header, the blob, and the rest.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * Packs, the MiB that other code keeps while a piece arrives, the offset of that piece, and
	 * what the warning pack_memory says.
	 *
	 * @return iterable<string, array{list<int>, int, int, string}>
	 */
	public static function kept_while_a_piece_arrives(): iterable {
		$mib = 1048576;
		yield 'one blob' => [ [ 3 * $mib ], 4, 0, 'The only blob' ];
		yield 'two blobs' => [ [ 3 * $mib, 3 * $mib ], 4, 0, '2 of the 2 blobs' ];
		// Of 2.5 MiB, so that three fit into a piece of 8 MiB.
		yield 'three blobs' => [ [ 2621440, 2621440, 2621440 ], 10, 0, '3 of the 3 blobs' ];
		yield 'the blob of a second piece' => [ [ 3 * $mib, 3 * $mib, 40000, 3 * $mib ], 10, 2 * ( 3 * $mib + 32 ) + 40032, '1 of the 4 blobs' ];
	}

	/**
	 * Memory that other code keeps while a piece arrives, as a plugin that keeps the HTTP API's
	 * answers would, is noticed before a blob is opened: each blob is counted against the memory
	 * left right before it is opened, a blob that no longer fits is left unverified instead of
	 * running into PHP's limit, and the pack is still read for its hash and its header. The large
	 * blobs and the memory kept have memory of their own, so what is left is exact.
	 *
	 * @param list<int> $sizes Blob sizes.
	 */
	#[DataProvider( 'kept_while_a_piece_arrives' )]
	public function test_memory_that_other_code_keeps_while_a_piece_arrives_leaves_its_blobs_unverified( array $sizes, int $mib, int $at, string $message ): void {
		$name       = $this->add_pack( $sizes );
		$need       = MemoryBudget::blob( new PackEntry( BlobType::Data, Id::of( 'blob' ), 0, max( $sizes ) + 32 ) );
		$kept       = [];
		$repository = null;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type, string $requested = '', int $offset = 0 ) use ( $name, $need, $mib, $at, &$kept, &$repository ): void {
				if ( ObjectType::Data !== $type || $name !== $requested ) {
					return;
				}
				if ( 'size' === $method ) {
					$repository?->limit_memory( self::leaving( $need ) );
				} elseif ( 'load' === $method && $at === $offset && [] === $kept ) {
					$kept[] = str_repeat( 'k', $mib * 1048576 );
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 100 );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			$found = array_values( array_filter( $run->result()['findings'], static fn ( array $finding ): bool => $name === $finding['object'] ) );
			self::assertSame( [ 'warning:pack_memory' ], array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'], $found ) );
			self::assertStringStartsWith( $message . ' of the pack could not be opened', $found[0]['message'] );
			self::assertStringEndsWith( str_starts_with( $message, '1 ' ) || str_starts_with( $message, 'The only' ) ? 'to verify it.' : 'to verify them.', $found[0]['message'], 'One blob is it, more are them.' );
			self::assertCount( 1, $kept );
		} finally {
			$kept = [];
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	public function test_a_compressed_chunk_of_restics_largest_size_is_no_damage(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$name = $this->compressed_pack( [ self::text( RabinChunker::MAX_SIZE, 4 ) ] );
		try {
			$result = $this->check();
			self::assertSame( [], $result['findings'], 'A chunk of 8 MiB is what restic writes.' );
			self::assertSame( 0, $result['errors'] );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * PHP gives back the pages that let-go strings keep only when a blob or a piece would not fit
	 * otherwise. In a process of its own: the small strings must take blocks of their own.
	 *
	 * @return array{\Closure(): void, int} The churn, and what giving back frees after it.
	 */
	private static function churn(): array {
		$churn = static function (): void {
			$small = [];
			for ( $i = 0; $i < 100000; ++$i ) {
				$small[] = str_repeat( 's', 60 ) . $i;
			}
		};
		$churn();
		$kept = memory_get_usage( true );
		gc_mem_caches();
		$freed = $kept - memory_get_usage( true );
		self::assertGreaterThanOrEqual( 4 * MemoryBudget::BLOCK, $freed, 'The strings took blocks of their own.' );
		return [ $churn, $freed ];
	}

	/**
	 * Rooms beside the block kept free, the stored bytes of a blob, how often PHP is to give back
	 * for it, and whether it fits.
	 *
	 * @return iterable<string, array{int, int, int, bool}>
	 */
	public static function rooms_of_a_piece(): iterable {
		yield 'less than a block' => [ 1048576, 300032, 1, true ];
		yield 'a block' => [ MemoryBudget::BLOCK, 300032, 0, true ];
		yield 'less than a block, a blob that does not fit after giving back' => [ 1048576, 8388640, 1, false ];
	}

	/**
	 * With less than a block of room, the check gives back before it asks PHP about the blocks
	 * that PHP holds (MemoryBudget::kept()), once for the piece. Other code made small strings
	 * after the read's mark and let them go: kept() takes their pages for whole blocks, and an
	 * asking with nothing but the block kept free beside it could leave the count's own small
	 * allocations a block short (MemoryBudget::MARGIN; a heap with no free slot and no free page
	 * made such an asking end in PHP's fatal error). Here the asking would succeed in a hole of
	 * 1.9 MB that other code let go, so that until 2026-12 PHP was not asked to give back at all;
	 * now it gives back first, and the blob still fits. With a block of room the blob's count
	 * fits as it is, and PHP is not asked; a blob that does not fit once PHP gave back is not
	 * opened, PHP having given back once for the piece. In a process of its own, whose blocks the
	 * small strings must take; the code of the check runs once before.
	 */
	#[DataProvider( 'rooms_of_a_piece' )]
	#[RunInSeparateProcess]
	public function test_with_less_than_a_block_of_room_php_gives_back_before_it_is_asked( int $room, int $stored, int $asked, bool $fit ): void {
		set_time_limit( 30 );
		$entry = new PackEntry( BlobType::Data, Id::of( 'blob' ), 0, $stored );
		$fits  = new \ReflectionMethod( CheckRun::class, 'fits' );
		$this->warm_up();
		gc_mem_caches();
		$hole  = str_repeat( 'h', 1900000 );
		$since = MemoryBudget::mark();
		$small = [];
		for ( $i = 0; $i < 100000; ++$i ) {
			$small[] = str_repeat( 's', 60 ) . $i;
		}
		$small = [];
		unset( $hole );
		$gives  = new GiveBacks();
		$budget = $gives->budget( memory_get_usage( true ) + MemoryBudget::MARGIN + $room );
		self::assertGreaterThanOrEqual( 2 * MemoryBudget::BLOCK, $budget->kept( $since ), 'The pages of the small strings are taken for blocks.' );
		self::assertSame( $room, $budget->measure() );
		$given = false;
		self::assertSame( $fit, $fits->invokeArgs( null, [ $budget, $entry, &$given, &$since ] ), 'Whether the blob fits.' );
		self::assertSame( $asked, $gives->asked, 'How often PHP gave back before the check decided.' );
		self::assertSame( 1 === $asked, $given, 'Whether the piece gave back.' );
	}

	/**
	 * In a process of its own, whose blocks the small strings of churn() must take; the code of
	 * the check runs once before. The asks to PHP are counted where the budget makes them.
	 */
	#[RunInSeparateProcess]
	public function test_php_gives_back_what_it_keeps_when_a_blob_would_not_fit_otherwise(): void {
		$name = $this->add_pack( [ 3 * 1048576 ] );
		$need = MemoryBudget::blob( new PackEntry( BlobType::Data, Id::of( 'blob' ), 0, 3 * 1048576 + 32 ) );
		$this->warm_up();
		[ $churn, $freed ] = self::churn();
		$gives             = new GiveBacks();
		[ $findings ]      = $this->read_one_pack(
			$name,
			static function () use ( $churn, $need, $freed, $gives ): MemoryBudget {
				// Small strings made and let go: PHP keeps their blocks until it gives them back.
				$churn();
				return $gives->budget( memory_get_usage( true ) + $need + MemoryBudget::MARGIN - intdiv( $freed, 2 ) );
			}
		);
		self::assertSame( [], $findings, 'Once PHP gave back what it kept, the blob fitted and was verified.' );
		self::assertSame( 1, $gives->asked, 'PHP was asked once, for the blob that did not fit otherwise.' );
	}

	/**
	 * In a process of its own, whose blocks the small strings must take; the code of the check
	 * runs once before. A pack of a chunk of 8 MiB, which does not fit into the 6 MiB left, and
	 * eight blobs of 400 KiB, which do. PHP is asked to give back what it keeps for the chunk, and
	 * again for a later blob that small strings, which other code made and let go while the piece
	 * before arrived, left short of room: they are made until PHP keeps three blocks more for them
	 * and less than a block is left below the limit, wherever its free slots lie. With less than a
	 * block left, PHP's free pages are not asked about (MemoryBudget::kept()), in every history of
	 * the blocks that the check took before.
	 */
	#[RunInSeparateProcess]
	public function test_php_is_asked_to_give_back_for_each_blob_that_would_not_fit_otherwise(): void {
		$name = $this->add_pack( [ 8388608, ...array_fill( 0, 8, 409600 ) ] );
		$this->warm_up();
		$gives      = new GiveBacks();
		$loads      = 0;
		$limit      = 0;
		$repository = null;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type, string $requested = '', int $offset = 0, ?int $length = null ) use ( $name, $gives, &$loads, &$limit, &$repository ): void {
				if ( ObjectType::Data !== $type || $name !== $requested ) {
					return;
				}
				if ( 'size' === $method ) {
					gc_mem_caches();
					$limit = memory_get_usage( true ) + 6 * 1048576 + MemoryBudget::MARGIN;
					$repository?->limit_memory( $gives->budget( $limit ) );
				} elseif ( 'load' === $method && null !== $length && $length > 4096 && ++$loads > 1 ) {
					// The holder is made first: an array that grows while it is filled takes memory of
					// its own, which goes with it, and only the strings' blocks are to stay kept. Its
					// memory is not counted against the limit, as it is gone when the blob is counted.
					$start  = memory_get_usage( true );
					$small  = array_fill( 0, 600000, '' );
					$before = memory_get_usage( true );
					$holder = $before - $start;
					$made   = 0;
					while ( ( memory_get_usage( true ) - $before < 3 * MemoryBudget::BLOCK || $limit - memory_get_usage( true ) + $holder >= MemoryBudget::BLOCK ) && $made < 600000 ) {
						$small[ $made ] = str_repeat( 's', 60 ) . $made;
						++$made;
					}
				}
			}
		);
		$repository = Repository::open( $backend, $this->repository->master_key(), new SystemRandom() );
		$run        = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 100 );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		$found = array_values( array_filter( $run->result()['findings'], static fn ( array $finding ): bool => $name === $finding['object'] ) );
		self::assertSame( [ 'warning:pack_memory' ], array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'], $found ) );
		self::assertStringStartsWith( '1 of the 9 blobs of the pack could not be opened', $found[0]['message'], 'Only the chunk.' );
		self::assertGreaterThan( 1, $gives->asked, 'Asked for the chunk and again for a later blob.' );
	}

	/**
	 * Twenty blobs of 4 KiB in one piece, with less than a block left: none fits, and PHP is asked
	 * to give back what it keeps once for the piece, not once for each blob. That call walks every
	 * free slot of the heap, and a piece of thousands of blobs asked for it thousands of times.
	 */
	public function test_php_is_asked_to_give_back_once_for_a_piece_whose_blobs_do_not_fit(): void {
		$name  = $this->add_pack( array_fill( 0, 20, 4096 ) );
		$asked = 0;
		// What is asked is counted and nothing is given back, so that the room stays what it is
		// whatever PHP would find to give back in this process.
		$budget = static function () use ( &$asked ): MemoryBudget {
			return new MemoryBudget(
				memory_get_usage( true ) + MemoryBudget::BLOCK - 1 + MemoryBudget::MARGIN,
				static function () use ( &$asked ): void {
					++$asked;
				}
			);
		};
		try {
			// Given once the header is read: with less than a block of room the header, counted as a
			// blob of its length is since 2026-12, would not be read either.
			[ $findings, $ranges, , $messages ] = $this->read_one_pack( $name, $budget, CheckRun::READ_PIECE, true );
			self::assertSame( [ 'warning:pack_memory' ], $findings );
			self::assertStringStartsWith( '20 of the 20 blobs of the pack could not be opened', $messages[0] );
			self::assertSame( 2 + 1 + 1, $ranges, 'The length of the header, the header, the blobs in one piece, and the rest.' );
			self::assertSame( 1, $asked, 'Once for the piece.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * In a process of its own. Right before the pack is read, PHP's blocks are filled so that no
	 * free page is left in them: the strings of opening the blob, which is read from the private
	 * file, take a new block, which is what the count says, and the blob is opened with exactly
	 * that left.
	 */
	#[RunInSeparateProcess]
	public function test_a_blob_is_opened_with_exactly_its_count_left_in_a_heap_without_a_free_page(): void {
		$name = $this->add_pack( [ 600000 ] );
		$need = MemoryBudget::blob( new PackEntry( BlobType::Data, Id::of( 'blob' ), 0, 600032 ) );
		self::assertSame( MemoryBudget::BLOCK, $need );
		$this->warm_up();
		$fill = array_fill( 0, 60000, '' );
		$made = 0;
		try {
			[ $findings ] = $this->read_one_pack(
				$name,
				static function () use ( &$fill, &$made, $need ): MemoryBudget {
					// Strings of one page until PHP takes a new block for one, then the rest of it.
					$was = memory_get_usage( true );
					while ( $made < 59000 && memory_get_usage( true ) === $was ) {
						$fill[ $made++ ] = str_repeat( 'f', 4096 - 32 );
					}
					for ( $page = 1; $page < MemoryBudget::BLOCK_PAGES; ++$page ) {
						$fill[ $made++ ] = str_repeat( 'f', 4096 - 32 );
					}
					return self::leaving( $need );
				}
			);
			self::assertSame( [], $findings, 'The blob was opened and verified.' );
			self::assertLessThan( 59000, $made, 'PHP took a new block before the room for the strings ran out.' );
		} finally {
			unset( $this->backend->objects['data'][ $name ] );
		}
	}

	/**
	 * What the check cannot go on without.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function undecodable(): iterable {
		yield 'an index file' => [ 'index' ];
		yield 'a snapshot' => [ 'snapshot' ];
		yield 'a tree' => [ 'tree' ];
	}

	/**
	 * An index file, a snapshot or a tree that the decoder cannot decode in the memory that PHP's
	 * limit leaves ends the check, as an index that does not fit does: it is no damage, and a
	 * job reports the decoder's refusal as decompression_limit, and that of a tree as a folder
	 * listing that does not fit, with the tree's ID (tree_memory).
	 */
	#[DataProvider( 'undecodable' )]
	public function test_what_the_check_cannot_decode_in_the_memory_left_ends_it_and_is_no_damage( string $kind ): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$repository = $this->format_2();
		$snapshot   = static fn ( Id $tree ): string => ( new Snapshot( '2026-01-01T00:00:00Z', $tree, [ '/' ] ) )->to_json();
		// A tree that the fixture does not have, so that the check walks it.
		$tree = TreeCodec::encode( [ new Node( 'wide.txt', NodeType::File, 0644, '2026-01-01T00:00:00Z', size: 0, content: [] ) ] );
		$pack = '';
		if ( 'index' === $kind ) {
			$repository->save_unpacked( ObjectType::Index, "\x02" . self::wide_frame( IndexFile::encode( [] ) ) );
		} elseif ( 'snapshot' === $kind ) {
			$repository->save_unpacked( ObjectType::Snapshots, "\x02" . self::wide_frame( $snapshot( Id::of( $tree ) ) ) );
		} else {
			$pack = $this->wide_pack( BlobType::Tree, $tree );
			$repository->save_unpacked( ObjectType::Snapshots, $snapshot( Id::of( $tree ) ) );
		}
		self::leave_64_mib();
		$run = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0 );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			self::fail( 'The check cannot go on without it.' );
		} catch ( InsufficientDecodingMemory | IndexTooLarge $refusal ) {
			if ( 'tree' === $kind ) {
				self::assertInstanceOf( IndexTooLarge::class, $refusal );
				self::assertInstanceOf( InsufficientDecodingMemory::class, $refusal->getPrevious() );
				self::assertSame( 'tree_memory', JobError::from_throwable( $refusal )->code );
				self::assertSame( Id::of( $tree )->hex(), $refusal->context()['tree'] ?? null );
				self::assertSame( 'decoding', $refusal->context()['moment'] ?? null );
			} else {
				self::assertInstanceOf( InsufficientDecodingMemory::class, $refusal );
				self::assertSame( 'decompression_limit', JobError::from_throwable( $refusal )->code );
			}
			self::assertSame( [], $run->result()['findings'], 'Nothing was reported as damage.' );
		} finally {
			unset( $this->backend->objects['data'][ $pack ] );
		}
		$run->abort();
	}

	/**
	 * @return iterable<string, array{bool}>
	 */
	public static function index_loads(): iterable {
		yield 'from the index files' => [ false ];
		yield 'through the cache' => [ true ];
	}

	/**
	 * The check loads the index once more for the trees, from the index files or through the
	 * cache. An index file that decodes when the check reads it, but not then, ends the check as
	 * well: left out, its blobs would be reported as missing.
	 */
	#[DataProvider( 'index_loads' )]
	public function test_an_index_file_that_cannot_be_decoded_when_the_index_is_loaded_ends_the_check( bool $cached ): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		// The whole index of the fixture in one compressed index file.
		$packs = [];
		foreach ( array_keys( $this->backend->list( ObjectType::Index ) ) as $name ) {
			$packs += IndexFile::decode( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( (string) $name ) ) );
			$this->backend->delete( ObjectType::Index, (string) $name );
		}
		$loads      = 0;
		$backend    = new HookedBackend(
			$this->backend,
			static function ( string $method, ?ObjectType $type ) use ( &$loads ): void {
				if ( 'load' === $method && ObjectType::Index === $type ) {
					// The check of the file reads it first; the index for the trees reads it next.
					2 === ++$loads ? self::leave_64_mib() : self::limit_php( '-1' );
				}
			}
		);
		$repository = $this->format_2( $backend );
		$repository->save_unpacked( ObjectType::Index, "\x02" . self::wide_frame( IndexFile::encode( $packs ) ) );
		$this->cleanup[] = $cache = TempDir::create( 'cache' );
		$run             = CheckRun::start( $repository, $this->work_dir(), $this->identity, new SystemClock(), new SystemRandom(), 0, $cached ? new IndexCache( $cache ) : null );
		try {
			while ( ! $run->advance( INF ) ) {
				continue;
			}
			self::fail( 'The check cannot go on without the index.' );
		} catch ( InsufficientDecodingMemory ) {
			self::assertSame( 2, $loads );
			self::assertSame( [], $run->result()['findings'], 'No blob was reported as missing.' );
		}
		$run->abort();
	}
}
