<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Engine\Backup\BackupRun;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Check\CheckRun;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\IndexCache;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Support\PageSpace;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Config;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Format\Pack\PackReader;
use BackupsForRestic\Support\SystemClock;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\CountingBackend;
use BackupsForRestic\Tests\Support\FileBackend;
use BackupsForRestic\Tests\Support\ResticIndexFile;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\GiveBacks;

/**
 * PHP's memory limit decides how large an index may be and how large packs are (ADR 0031).
 */
final class MemoryBudgetTest extends TestCase {

	private const int MIB = 1048576;

	/** What the smallest backup needs besides the index. */
	private const int SMALLEST_JOB = MemoryBudget::WORKING_BYTES + MemoryBudget::PACK_COPIES * MemoryBudget::SMALLEST_PACK;

	/** PHP reserves memory in blocks of this size, so the reserved figure moves in such steps. */
	private const int BLOCK = 2 * self::MIB;

	/**
	 * What WordPress 7.1.5 on PHP 8.3 had reserved once it was loaded, in every tick of the CI
	 * memory runs (ADR 0019).
	 */
	private const int WORDPRESS = 34 * self::MIB;

	/** @var list<string> */
	private array $cleanup = [];

	/**
	 * PHP's memory limit when the test started.
	 *
	 * @var string
	 */
	private string $memory_limit = '';

	protected function setUp(): void {
		$this->memory_limit = (string) ini_get( 'memory_limit' );
	}

	protected function tearDown(): void {
		self::limit_memory( $this->memory_limit );
		foreach ( $this->cleanup as $path ) {
			TempDir::remove( $path );
		}
	}

	/**
	 * Sets PHP's memory limit; tearDown() restores it.
	 *
	 * @param int|string $value Bytes.
	 */
	private static function limit_memory( int|string $value ): void {
		// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The decoder reads PHP's own limit; this test without WordPress sets it as a host would.
		if ( false === ini_set( 'memory_limit', (string) $value ) ) {
			throw new \LogicException( 'PHP did not accept the memory limit.' );
		}
	}

	/**
	 * The memory PHP holds against its limit, as the budget measures it.
	 */
	private static function reserved(): int {
		gc_mem_caches();
		return memory_get_usage( true );
	}

	/**
	 * @return iterable<string, array{string, int|null}>
	 */
	public static function limits(): iterable {
		yield 'megabytes' => [ '128M', 134217728 ];
		yield 'lower case' => [ '256m', 268435456 ];
		yield 'gigabytes' => [ '1G', 1073741824 ];
		yield 'kilobytes' => [ '65536K', 67108864 ];
		yield 'bytes' => [ '100663296', 100663296 ];
		yield 'spaces around and inside' => [ ' 128 M ', 134217728 ];
		yield 'no limit' => [ '-1', null ];
		yield 'zero' => [ '0', null ];
		yield 'nothing' => [ '', null ];
		yield 'a word' => [ 'unlimited', null ];
		yield 'an unknown unit' => [ '128X', null ];
		yield 'a fraction' => [ '1.5G', null ];
		yield 'a unit without a number' => [ 'M', null ];
	}

	#[DataProvider( 'limits' )]
	public function test_the_limit_is_read_as_php_writes_it( string $value, ?int $bytes ): void {
		self::assertSame( $bytes, MemoryBudget::from_ini( $value )?->limit );
	}

	public function test_the_smallest_job_is_twenty_megabytes_and_three_packs_of_four(): void {
		self::assertSame( 32 * self::MIB, self::SMALLEST_JOB );
		self::assertSame( 4 * self::MIB, MemoryBudget::SMALLEST_PACK );
	}

	public function test_an_index_may_grow_until_the_smallest_backup_no_longer_fits_beside_it(): void {
		( new MemoryBudget( memory_get_usage() + self::SMALLEST_JOB + self::MIB ) )->check_index();

		$limit = memory_get_usage() + self::SMALLEST_JOB - self::MIB;
		try {
			( new MemoryBudget( $limit ) )->check_index();
			self::fail( 'A megabyte is missing.' );
		} catch ( IndexTooLarge $e ) {
			self::assertSame( 'The index of the repository does not fit into the memory this host allows.', $e->getMessage() );
			self::assertSame( [ 'memory_limit', 'in_use', 'room' ], array_keys( $e->context() ) );
			self::assertSame( $limit, $e->context()['memory_limit'] );
			self::assertSame( $limit - self::SMALLEST_JOB, $e->context()['room'] );
			self::assertGreaterThan( $e->context()['room'], $e->context()['in_use'] );
		}
	}

	/**
	 * In a process of its own: PHP reserves an allocation above a block by the page, so that one
	 * that another test of the run still holds leaves the reserved memory off a whole number of
	 * blocks. Run after 2,051 other tests of the unit suite, it found 512 KiB more and failed,
	 * although the budget measured what PHP had reserved. The figure of the refusal is compared
	 * with an independent reading taken right before the budget's own, and with the memory in use,
	 * which differs from it; before, the test asked for whole blocks, which holds only while no
	 * allocation above a block is alive.
	 */
	#[RunInSeparateProcess]
	public function test_a_loaded_index_is_measured_by_the_memory_php_has_reserved(): void {
		( new MemoryBudget( self::reserved() + self::SMALLEST_JOB + 2 * self::BLOCK ) )->check_loaded_index();

		$limit  = self::reserved() + self::SMALLEST_JOB - 2 * self::BLOCK;
		$budget = new MemoryBudget( $limit );
		// Read as the budget reads it, right before: nothing between the two takes a block.
		$reserved = self::reserved();
		$in_use   = memory_get_usage();
		try {
			$budget->check_loaded_index();
			self::fail( 'Two blocks are missing.' );
		} catch ( IndexTooLarge $e ) {
			self::assertSame( 'The index of the repository does not fit into the memory this host allows.', $e->getMessage() );
			self::assertSame( [ 'memory_limit', 'reserved', 'room' ], array_keys( $e->context() ) );
			self::assertSame( $limit, $e->context()['memory_limit'] );
			self::assertSame( $limit - self::SMALLEST_JOB, $e->context()['room'] );
			self::assertGreaterThan( $e->context()['room'], $e->context()['reserved'] );
			self::assertSame( $reserved, $e->context()['reserved'], 'What PHP has reserved, as an independent reading gives it.' );
			self::assertNotSame( $in_use, $e->context()['reserved'], 'Not the memory in use, which differs from it.' );
		}
	}

	public function test_packs_are_as_large_as_asked_for_when_three_of_them_fit(): void {
		$budget = new MemoryBudget( self::reserved() + MemoryBudget::WORKING_BYTES + 3 * 16 * self::MIB + 2 * self::BLOCK );
		self::assertSame( 16 * self::MIB, $budget->pack_size( 16 * self::MIB ) );
		self::assertSame( 8 * self::MIB, $budget->pack_size( 8 * self::MIB ), 'Never larger than asked for.' );
	}

	public function test_encrypted_index_input_needs_room_for_transport_and_decryption_copies(): void {
		$budget = new MemoryBudget( self::reserved() + 20 * self::MIB );
		$budget->check_index_input( 4 * self::MIB );
		$this->expectException( IndexTooLarge::class );
		$budget->check_index_input( 6 * self::MIB );
	}

	public function test_decoding_a_compressed_index_file_needs_room_beside_the_memory_in_use(): void {
		$budget = new MemoryBudget( self::reserved() + 2 * self::MIB + 20 * self::MIB );
		$budget->check_index_decoding( 20 * self::MIB - self::BLOCK );
		try {
			$budget->check_index_decoding( 20 * self::MIB + self::BLOCK );
			self::fail( 'Decoding takes more than is left.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'The next index file does not fit beside the memory already in use.', $error->getMessage() );
			self::assertSame( [ 'memory_limit', 'reserved', 'decoding_bytes' ], array_keys( $error->context() ) );
			self::assertSame( 20 * self::MIB + self::BLOCK, $error->context()['decoding_bytes'] );
		}
	}

	public function test_an_oversized_index_is_refused_before_the_backend_loads_its_body(): void {
		$backend    = new CountingBackend();
		$repository = Repository::initialize( $backend, 'budget password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$body       = str_repeat( 'x', 10 * self::MIB );
		$id         = Id::of( $body );
		$backend->save( ObjectType::Index, $id->hex(), $body );
		unset( $body );
		$repository->limit_memory( new MemoryBudget( self::reserved() + self::SMALLEST_JOB + self::MIB ) );
		try {
			$repository->load_unpacked( ObjectType::Index, $id );
			self::fail( 'The input and its decryption copies cannot fit.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 10 * self::MIB, $error->context()['input_bytes'] );
			self::assertSame( 0, $backend->loads['index'] ?? 0 );
		}
	}

	public function test_an_index_advertised_as_empty_is_refused_without_an_unbounded_load(): void {
		$backend    = new CountingBackend();
		$repository = Repository::initialize( $backend, 'budget password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$id         = Id::of( '' );
		$backend->save( ObjectType::Index, $id->hex(), '' );
		$repository->limit_memory( new MemoryBudget( self::reserved() + self::SMALLEST_JOB + self::MIB ) );

		try {
			$repository->load_unpacked( ObjectType::Index, $id );
			self::fail( 'An empty encrypted index is invalid.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'The index file is empty.', $error->getMessage() );
			self::assertSame( 0, $backend->loads['index'] ?? 0, 'A zero size must not select the whole-object download.' );
		}
	}

	public function test_packs_shrink_to_a_third_of_what_is_left_after_the_working_memory(): void {
		$budget = new MemoryBudget( self::reserved() + MemoryBudget::WORKING_BYTES + 3 * 8 * self::MIB );
		$size   = $budget->pack_size( 16 * self::MIB );
		// Eight megabytes, give or take a third of a block that PHP reserved or gave back since.
		self::assertGreaterThan( 7 * self::MIB, $size );
		self::assertLessThan( 9 * self::MIB, $size );
	}

	public function test_packs_never_shrink_below_the_smallest_size_but_stay_as_small_as_asked_for(): void {
		$tight = new MemoryBudget( self::reserved() + self::MIB );
		self::assertSame( MemoryBudget::SMALLEST_PACK, $tight->pack_size( 16 * self::MIB ) );
		self::assertSame( 2 * self::MIB, $tight->pack_size( 2 * self::MIB ), 'A size below the smallest was asked for on purpose.' );
	}

	public function test_memory_that_is_reserved_but_not_in_use_does_not_count_as_room_for_packs(): void {
		// Many small strings of which every 400th stays: no block of memory becomes free again.
		$kept    = [];
		$dropped = [];
		for ( $i = 0; $i < 300000; $i++ ) {
			$string = str_repeat( 'x', 96 ) . $i;
			if ( 0 === $i % 400 ) {
				$kept[] = $string;
			} else {
				$dropped[] = $string;
			}
		}
		unset( $dropped );
		$reserved = self::reserved();
		$in_use   = memory_get_usage();
		self::assertGreaterThan( $in_use + 16 * self::MIB, $reserved, 'PHP still holds what the dropped strings took.' );
		self::assertCount( 750, $kept );

		// By the memory in use, three packs of at least 13 MiB would fit under this limit.
		$budget = new MemoryBudget( $reserved + MemoryBudget::WORKING_BYTES + 3 * 8 * self::MIB );
		self::assertGreaterThan( 13 * self::MIB, intdiv( $budget->limit - $in_use - MemoryBudget::WORKING_BYTES, 3 ) );
		self::assertLessThan( 9 * self::MIB, $budget->pack_size( 16 * self::MIB ), 'A pack finds no room in blocks that are partly in use.' );

		$tight = new MemoryBudget( $reserved + self::SMALLEST_JOB - 2 * self::BLOCK );
		$tight->check_index();
		$this->expectException( IndexTooLarge::class );
		$tight->check_loaded_index();
	}

	/**
	 * A repository with 1000 blobs per pack and ten packs per index file.
	 */
	private function repository( int $pack_count = 60 ): Repository {
		$repository = Repository::initialize( new InMemoryBackend(), 'budget password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$packs      = [];
		for ( $pack = 0; $pack < $pack_count; $pack++ ) {
			$entries = [];
			for ( $i = 0; $i < 1000; $i++ ) {
				$entries[] = new PackEntry( BlobType::Data, Id::from_bytes( hash( 'sha256', $pack . ':' . $i, true ) ), 1000 * $i, 1000 );
			}
			$packs[ hash( 'sha256', 'pack' . $pack ) ] = $entries;
			if ( 9 === $pack % 10 ) {
				$repository->save_unpacked( ObjectType::Index, IndexFile::encode( $packs ) );
				$packs = [];
			}
		}
		return $repository;
	}

	/**
	 * A format 2 repository on files with one index file that restic 0.14 to 0.16 could have
	 * written: 150,000 blobs compressed with zstd. Every load from files makes a copy of its
	 * own, as a response from a server does.
	 *
	 * @return array{Repository, int, int} The repository, the length of the JSON and of the stored file.
	 */
	private function compressed_index_repository(): array {
		$directory       = TempDir::create( 'compressed-index' );
		$this->cleanup[] = $directory;
		$backend         = new FileBackend( $directory );
		$repository      = Repository::initialize( $backend, 'budget password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$config          = $repository->config();
		unlink( $directory . '/config' );
		$backend->save( ObjectType::Config, 'config', $repository->cipher()->seal( ( new Config( Config::VERSION_2, $config->id, $config->chunker_polynomial ) )->to_json() ) );
		$repository = Repository::open( $backend, $repository->master_key(), new SystemRandom() );
		$json       = ResticIndexFile::json( ResticIndexFile::COMPRESSED_BLOBS );
		$id         = $repository->save_unpacked( ObjectType::Index, "\x02" . zstd_compress( $json, 3 ) );
		return [ $repository, strlen( $json ), (int) $backend->size( ObjectType::Index, $id->hex() ) ];
	}

	public function test_a_compressed_index_file_of_150000_blobs_loads_in_what_wordpress_leaves_of_128_mib(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		// Building the file needs more than the suite's limit leaves; loading it does not.
		self::limit_memory( self::reserved() + 128 * self::MIB );
		[ $repository, $json, $stored ] = $this->compressed_index_repository();
		$limit                          = self::reserved() + 128 * self::MIB - self::WORDPRESS;
		self::limit_memory( $limit );
		$repository->limit_memory( new MemoryBudget( $limit ) );

		memory_reset_peak_usage();
		$before = memory_get_usage();
		$index  = $repository->load_index();
		$peak   = memory_get_peak_usage() - $before;
		self::assertSame( ResticIndexFile::COMPRESSED_BLOBS, $index->count() );
		// The decoder's copies of the JSON, two or with ext-zstd 0.15 three (Compression::copies()),
		// beside one copy of the stored file: the sealed bytes and the plaintext are let go before
		// decoding starts.
		self::assertLessThan( Compression::copies() * $json + 1.5 * $stored, $peak );
	}

	public function test_a_compressed_index_file_that_cannot_be_decoded_beside_the_memory_in_use_is_an_index_too_large(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		self::limit_memory( self::reserved() + 128 * self::MIB );
		[ $repository, $json, $stored ] = $this->compressed_index_repository();
		// Room for the smallest job and for the stored file with its decryption copies, which the
		// checks before the download ask for, but not for decoding twice the JSON.
		$limit = self::reserved() + max( self::SMALLEST_JOB, 4 * $stored + 2 * self::MIB ) + self::BLOCK;
		self::limit_memory( $limit );
		$repository->limit_memory( new MemoryBudget( $limit ) );

		try {
			$repository->load_index();
			self::fail( 'Decoding the file takes the copies of its JSON.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'The next index file does not fit beside the memory already in use.', $error->getMessage() );
			// What the decoder asks for its one frame: the copies of the JSON at their length.
			self::assertSame( Compression::decoding( $json ), $error->context()['decoding_bytes'] );
			self::assertGreaterThanOrEqual( Compression::copies() * $json, $error->context()['decoding_bytes'] );
		}
	}

	/**
	 * In a process of its own, with version 0.15 of the zstd extension as the repository format
	 * sees it, the budget's check of a compressed index file hears what the decoder asks for:
	 * three copies of the JSON. Under a limit that leaves room for two copies, the stored file and
	 * the memory in use, the file is an index too large for this host before decoding starts,
	 * where with the later versions it loads. What 0.15 itself takes shows only on a build of PHP
	 * with it: there the same file loaded under this limit ran into PHP's limit (ADR 0019).
	 */
	#[RunInSeparateProcess]
	public function test_with_ext_zstd_015_a_compressed_index_file_needs_room_for_three_copies_of_its_json(): void {
		require dirname( __DIR__, 2 ) . '/Fixtures/zstd-0.15.php';
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		set_time_limit( 10 );
		self::limit_memory( self::reserved() + 128 * self::MIB );
		[ $repository, $json, $stored ] = $this->compressed_index_repository();
		self::assertSame( 3, Compression::copies() );
		$limit = self::reserved() + Compression::decoding( $json, '0.18.0' ) + 2 * $stored + 4 * self::MIB;
		self::limit_memory( $limit );
		$repository->limit_memory( new MemoryBudget( $limit ) );

		try {
			$repository->load_index();
			self::fail( 'Decoding the file takes three copies of its JSON with ext-zstd 0.15.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'The next index file does not fit beside the memory already in use.', $error->getMessage() );
			self::assertSame( Compression::decoding( $json, '0.15.2' ), $error->context()['decoding_bytes'] );
		}
	}

	public function test_an_index_that_does_not_fit_stops_loading_from_the_index_files(): void {
		$repository = $this->repository();
		gc_collect_cycles();
		$repository->limit_memory( new MemoryBudget( memory_get_usage() + self::SMALLEST_JOB + self::MIB ) );

		$this->expectException( IndexTooLarge::class );
		$repository->load_index();
	}

	public function test_an_index_that_does_not_fit_stops_loading_through_the_cache(): void {
		$repository      = $this->repository();
		$this->cleanup[] = $directory = TempDir::create( 'budget-cache' );
		gc_collect_cycles();
		$repository->limit_memory( new MemoryBudget( memory_get_usage() + self::SMALLEST_JOB + self::MIB ) );

		try {
			( new IndexCache( $directory ) )->load( $repository );
			self::fail( 'The index needs more than a megabyte.' );
		} catch ( IndexTooLarge ) {
			self::assertFileDoesNotExist( $directory . '/index.bin', 'Nothing is cached of an index that was not loaded.' );
		}
	}

	public function test_an_index_that_does_not_fit_stops_loading_from_the_cache_file(): void {
		$repository      = $this->repository();
		$this->cleanup[] = $directory = TempDir::create( 'budget-cache' );
		self::assertSame( 60000, ( new IndexCache( $directory ) )->load( $repository )->count() );
		$bytes = file_get_contents( $directory . '/index.bin' );
		gc_collect_cycles();
		$repository->limit_memory( new MemoryBudget( memory_get_usage() + self::SMALLEST_JOB + self::MIB ) );

		try {
			( new IndexCache( $directory ) )->load( $repository );
			self::fail( 'The index needs more than a megabyte.' );
		} catch ( IndexTooLarge ) {
			self::assertSame( $bytes, file_get_contents( $directory . '/index.bin' ), 'The cache file is fine and stays.' );
		}

		$repository->limit_memory( new MemoryBudget( self::reserved() + self::SMALLEST_JOB + 64 * self::MIB ) );
		self::assertSame( 60000, ( new IndexCache( $directory ) )->load( $repository )->count(), 'With enough memory the same file loads.' );
	}

	public function test_a_backup_with_little_memory_left_writes_smaller_packs(): void {
		$this->cleanup[] = $site = TempDir::create( 'budget-site' );
		file_put_contents( $site . '/large.bin', random_bytes( 12 * self::MIB ) );
		$backend    = new InMemoryBackend();
		$identity   = new Identity( 'example.com', 'www-data' );
		$repository = Repository::initialize( $backend, 'budget password', $identity, new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		gc_collect_cycles();
		$repository->limit_memory( new MemoryBudget( self::reserved() + MemoryBudget::WORKING_BYTES + 3 * 6 * self::MIB ) );

		$this->cleanup[] = $work = TempDir::create( 'budget-work' );
		$run             = BackupRun::start( $repository, new BackupPlan( [ $site ] ), $work . '/run', $identity, new SystemClock(), null, 16 * self::MIB );
		self::assertFalse( $run->advance( 0.0 ), 'The first tick takes the lock and then chooses the pack size.' );
		self::assertLessThan( 7 * self::MIB, $run->pack_size() );
		self::assertGreaterThan( MemoryBudget::SMALLEST_PACK - 1, $run->pack_size() );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		$data_sizes = [];
		foreach ( $backend->objects['data'] ?? [] as $bytes ) {
			$length  = PackReader::header_length( substr( $bytes, -4 ), strlen( $bytes ) );
			$entries = PackReader::read_header( $repository->cipher(), substr( $bytes, -4 - $length, $length ), strlen( $bytes ) );
			if ( BlobType::Data === $entries[0]->type ) {
				$data_sizes[] = strlen( $bytes );
			}
		}
		self::assertGreaterThanOrEqual( 2, count( $data_sizes ), 'A data pack was uploaded before the final flush.' );
		self::assertLessThan( 16 * self::MIB, max( $data_sizes ), 'The backend received smaller packs, not just a smaller reported target.' );

		$repository->limit_memory( null );
		$check = CheckRun::start( $repository, $work . '/check', $identity, new SystemClock(), new SystemRandom(), 100 );
		while ( ! $check->advance( INF ) ) {
			continue;
		}
		self::assertSame( 0, $check->result()['errors'] );

		$this->cleanup[] = $other = TempDir::create( 'budget-work' );
		$plenty          = BackupRun::start( $repository, new BackupPlan( [ $site ] ), $other . '/run', $identity, new SystemClock(), null, 16 * self::MIB );
		self::assertSame( 16 * self::MIB, $plenty->pack_size(), 'Without a limit the pack size is the one asked for.' );
		$plenty->abort();
	}

	public function test_a_stale_cache_is_discarded_before_its_entries_use_the_memory_budget(): void {
		// Building 200 index files and loading them without a budget takes about 54 MiB, more than
		// the suite's limit leaves once the suite holds 74 MiB before this test. That part is not
		// about a limit, so it gets one of its own, relative to the memory in use; the budget
		// below is what the test is about.
		self::limit_memory( self::reserved() + 128 * self::MIB );
		$repository      = $this->repository( 200 );
		$this->cleanup[] = $directory = TempDir::create( 'budget-cache' );
		$cache           = new IndexCache( $directory );
		self::assertSame( 200000, $cache->load( $repository )->count() );
		foreach ( array_keys( $repository->backend()->list( ObjectType::Index ) ) as $name ) {
			$repository->backend()->delete( ObjectType::Index, $name );
		}
		gc_collect_cycles();
		$repository->limit_memory( new MemoryBudget( self::reserved() + self::SMALLEST_JOB ) );

		self::assertSame( 0, $cache->load( $repository )->count(), 'Only the current, empty index must fit.' );
		self::assertSame( 0, $cache->load( $repository )->count(), 'The stale cache was replaced.' );
	}

	public function test_a_new_blob_does_not_make_an_open_pack_exceed_the_reduced_target(): void {
		$backend    = new InMemoryBackend();
		$repository = Repository::initialize( $backend, 'budget password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$index      = new IndexSet();
		$repository->limit_memory( new MemoryBudget( self::reserved() + self::SMALLEST_JOB ) );
		$store = new BlobStore( $repository, $index );
		self::assertLessThan( 5 * self::MIB, $store->pack_size() );
		$store->save( BlobType::Data, str_repeat( 'a', 3 * self::MIB ) );
		self::assertSame( [], $backend->list( ObjectType::Data ) );
		$store->save( BlobType::Data, str_repeat( 'b', 3 * self::MIB ) );
		$sizes = array_values( $backend->list( ObjectType::Data ) );
		self::assertCount( 1, $sizes, 'The first pack is uploaded before the second blob is appended.' );
		self::assertLessThanOrEqual( $store->pack_size(), $sizes[0] );
		$store->flush();
		self::assertCount( 2, $backend->list( ObjectType::Data ) );
	}

	public function test_the_pack_projection_counts_the_sealed_blob_and_header_entry(): void {
		$backend    = new InMemoryBackend();
		$repository = Repository::initialize( $backend, 'budget password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		// Two one-byte blobs would exceed this target by one byte, including their header.
		$target = 2 * ( 1 + Cipher::OVERHEAD + 37 ) + Cipher::OVERHEAD + 4 - 1;
		$store  = new BlobStore( $repository, new IndexSet(), $target );
		$store->save( BlobType::Data, 'a' );
		$store->save( BlobType::Data, 'b' );
		$sizes = array_values( $backend->list( ObjectType::Data ) );
		self::assertCount( 1, $sizes );
		self::assertLessThan( $target, $sizes[0] );
		$store->flush();
		self::assertCount( 2, $backend->list( ObjectType::Data ) );
	}

	/**
	 * What PHP reserves for a string with memory of its own: its size in the page that
	 * MemoryBudget uses (MemoryBudget::page()).
	 */
	private static function pages( int $bytes ): int {
		$page = MemoryBudget::page();
		return intdiv( MemoryBudget::string_size( $bytes ) + $page - 1, $page ) * $page;
	}

	/**
	 * The longest string that takes no more than the given pages of 4 KiB inside a block.
	 */
	private static function filling( int $pages ): int {
		return $pages * 4096 - 32;
	}

	/**
	 * Makes once what asking PHP (MemoryBudget::blob()) and the assertions below make, so that
	 * the slots of their small allocations are free when they are made again: they then take no
	 * page.
	 */
	private static function warm(): void {
		$entry = new PackEntry( BlobType::Data, Id::of( 'warm' ), 0, self::filling( 150 ), 3 * self::MIB );
		MemoryBudget::blob( $entry, MemoryBudget::blob( $entry ) - 1 );
		self::assertTrue( true );
		self::assertSame( 0, 0 );
	}

	/**
	 * Fills every run of 16 free pages in PHP's blocks with strings of 16 pages, until PHP
	 * reserves a new block for one: that block is then the only one with such a run, of the 495
	 * pages after the string. PHP takes a new block from the system only when it keeps none for
	 * reuse, so it keeps none then.
	 *
	 * @param array<int, string> $fill Room for the strings, made before, so that keeping them takes no page.
	 * @return bool Whether PHP reserved the new block before the room ran out.
	 */
	private static function fill_runs( array &$fill ): bool {
		$before = memory_get_usage( true );
		$made   = 0;
		while ( $made < 4096 && memory_get_usage( true ) === $before ) {
			$fill[ $made ] = str_repeat( 'f', self::filling( 16 ) );
			++$made;
		}
		return memory_get_usage( true ) !== $before;
	}

	public function test_the_page_is_what_php_rounds_memory_of_its_own_up_to(): void {
		$page = MemoryBudget::page();
		self::assertSame( 0, $page & ( $page - 1 ), 'A power of two.' );
		if ( function_exists( 'posix_sysconf' ) && defined( 'POSIX_SC_PAGESIZE' ) && 'Windows' !== PHP_OS_FAMILY ) {
			self::assertSame( posix_sysconf( POSIX_SC_PAGESIZE ), $page );
		}
		gc_mem_caches();
		$before = memory_get_usage( true );
		$string = str_repeat( 'p', 3 * self::MIB + 1 );
		self::assertSame( self::pages( 3 * self::MIB + 1 ), memory_get_usage( true ) - $before, 'What PHP reserved for the string.' );
		unset( $string );
	}

	public function test_without_the_posix_extension_the_page_is_measured_while_two_blocks_are_left(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			self::markTestSkipped( 'PHP on Windows rounds memory of its own to whole blocks.' );
		}
		$measure = new \ReflectionMethod( MemoryBudget::class, 'measure_page' );
		self::limit_memory( -1 );
		self::assertSame( MemoryBudget::page(), $measure->invoke( null ), 'By what a string of a block reserves.' );
		self::limit_memory( memory_get_usage( true ) + 2 * self::BLOCK );
		self::assertSame( MemoryBudget::page(), $measure->invoke( null ), 'Two blocks left take the string.' );
		self::limit_memory( memory_get_usage( true ) + 2 * self::BLOCK - 4096 );
		self::assertSame( 65536, $measure->invoke( null ), 'With less, the largest page that Linux uses is assumed.' );
	}

	/**
	 * A host that lists posix_sysconf() in disable_functions while the POSIX extension is loaded:
	 * the function counts as undefined and is not called, and the page is measured when the budget
	 * is made, so that a count with memory short afterwards still rounds to the system's page.
	 */
	/**
	 * With the POSIX extension the page is the system's figure, read and not measured: also when
	 * memory is short the first time it is asked for, where a measure would assume 64 KiB.
	 */
	#[RunInSeparateProcess]
	public function test_with_the_posix_extension_the_page_is_read_also_where_memory_is_short(): void {
		if ( 'Windows' === PHP_OS_FAMILY || ! function_exists( 'posix_sysconf' ) || ! defined( 'POSIX_SC_PAGESIZE' ) ) {
			self::markTestSkipped( 'Needs the POSIX extension, whose page the test compares.' );
		}
		$system = posix_sysconf( POSIX_SC_PAGESIZE );
		self::limit_memory( memory_get_usage( true ) + 2 * self::BLOCK - 4096 );
		self::assertSame( $system, MemoryBudget::page() );
	}

	/**
	 * Without the POSIX extension, neither its function nor its constant: the page is measured,
	 * and nothing of the extension is called.
	 */
	#[RunInSeparateProcess]
	public function test_without_the_posix_extension_the_page_is_measured(): void {
		if ( 'Windows' === PHP_OS_FAMILY || ! function_exists( 'posix_sysconf' ) || ! defined( 'POSIX_SC_PAGESIZE' ) ) {
			self::markTestSkipped( 'Needs the POSIX extension, whose page the measure is compared with.' );
		}
		$system = posix_sysconf( POSIX_SC_PAGESIZE );
		require dirname( __DIR__, 2 ) . '/Fixtures/without-posix.php';
		self::assertSame( $system, MemoryBudget::page() );
	}

	#[RunInSeparateProcess]
	public function test_where_posix_sysconf_is_disabled_the_page_is_measured_when_the_budget_is_made(): void {
		if ( 'Windows' === PHP_OS_FAMILY || ! function_exists( 'posix_sysconf' ) || ! defined( 'POSIX_SC_PAGESIZE' ) ) {
			self::markTestSkipped( 'Needs the POSIX extension, whose page the measure is compared with.' );
		}
		$system = posix_sysconf( POSIX_SC_PAGESIZE );
		require dirname( __DIR__, 2 ) . '/Fixtures/disabled-functions.php';
		self::limit_memory( '128M' );
		$budget = new MemoryBudget( 134217728 );
		self::limit_memory( memory_get_usage( true ) + 2 * self::BLOCK - 4096 );
		self::assertSame( intdiv( 3000032 + $system - 1, $system ) * $system, MemoryBudget::own( 3000000 ), 'Rounded to the page measured when the budget was made, not to the 64 KiB assumed with memory short.' );
		self::assertSame( $system, MemoryBudget::page() );
		self::assertSame( 134217728, $budget->limit );
	}

	public function test_a_string_counts_as_its_length_and_32_bytes(): void {
		self::assertSame( 32, MemoryBudget::string_size( 0 ) );
		self::assertSame( 39, MemoryBudget::string_size( 7 ) );
		self::assertSame( 40, MemoryBudget::string_size( 8 ) );
		self::assertSame( 8388640, MemoryBudget::string_size( 8388608 ) );
		self::assertTrue( MemoryBudget::in_block( self::filling( 511 ) ), 'The largest string that PHP puts into a block.' );
		self::assertFalse( MemoryBudget::in_block( self::filling( 511 ) + 1 ), 'One byte more, and it has memory of its own.' );
		self::assertSame( 0, MemoryBudget::own( self::filling( 511 ) ) );
		self::assertSame( self::pages( self::filling( 511 ) + 1 ), MemoryBudget::own( self::filling( 511 ) + 1 ) );
		self::assertSame( 1, MemoryBudget::pages( self::filling( 1 ) ) );
		self::assertSame( 2, MemoryBudget::pages( self::filling( 1 ) + 1 ) );
		self::assertSame( 1, MemoryBudget::pages( 0 ), 'A string of a few bytes counts as a page.' );
	}

	/**
	 * The ways in which opening a blob makes its strings (MemoryBudget::string_size()), at lengths
	 * on both sides of the edge of a page and of a block: substr() and str_repeat() ask for the
	 * length and 32 bytes, so a string of 4,065 bytes takes two pages; fread() of a file without
	 * PHP's read buffer and concatenation ask for the length and 25 bytes, aligned to eight;
	 * openssl_decrypt() makes its output one byte longer than the ciphertext.
	 *
	 * @return iterable<string, array{string, int}>
	 */
	public static function made_strings(): iterable {
		foreach ( [ 'substr', 'str_repeat', 'concatenation', 'fread', 'openssl_decrypt' ] as $way ) {
			foreach ( [ 4064, 4065, 4071, 4072, 8161, 8167, 1044455, 1044487, 2093023, 2093024, 2093025, 3000000 ] as $length ) {
				yield $way . ', ' . $length . ' bytes' => [ $way, $length ];
			}
		}
	}

	#[DataProvider( 'made_strings' )]
	public function test_php_reserves_no_more_for_a_string_than_its_count( string $way, int $length ): void {
		$source          = random_bytes( $length + 7 );
		$this->cleanup[] = $directory = TempDir::create( 'budget-string' );
		file_put_contents( $directory . '/source', $source );
		$key  = random_bytes( 32 );
		$make = match ( $way ) {
			'substr'          => static fn (): string => substr( $source, 7, $length ),
			'str_repeat'      => static fn (): string => str_repeat( 's', $length ),
			'concatenation'   => static fn (): string => 'x' . substr( $source, 0, $length - 1 ),
			'fread'           => static function () use ( $directory, $length ): string {
				$handle = fopen( $directory . '/source', 'rb' );
				self::assertNotFalse( $handle );
				stream_set_read_buffer( $handle, 0 );
				fseek( $handle, 7 );
				$bytes = (string) fread( $handle, $length );
				fclose( $handle );
				return $bytes;
			},
			'openssl_decrypt' => static fn (): string => (string) openssl_decrypt( substr( $source, 0, $length ), 'aes-256-ctr', $key, OPENSSL_RAW_DATA, str_repeat( "\1", 16 ) ),
		};
		// A plaintext counts as a string one byte longer than its ciphertext.
		$counted_as = 'openssl_decrypt' === $way ? $length + 1 : $length;
		$make();
		$used     = memory_get_usage();
		$reserved = memory_get_usage( true );
		$string   = $make();
		$taken    = memory_get_usage() - $used;
		$grown    = memory_get_usage( true ) - $reserved;
		self::assertSame( $length, strlen( $string ) );
		if ( MemoryBudget::in_block( $counted_as ) ) {
			self::assertLessThanOrEqual( MemoryBudget::pages( $counted_as ) * MemoryBudget::BLOCK_PAGE, $taken, 'The pages of a block that the string took.' );
			return;
		}
		// With memory of its own, what PHP holds its limit against grows by that memory. PHP also
		// lists such memory in a small allocation of one of its bins, whose size changes with PHP's
		// version; the count leaves it to the block a read keeps free (MemoryBudget::MARGIN).
		self::assertLessThanOrEqual( MemoryBudget::own( $counted_as ), $grown, 'The memory of its own that PHP reserved for the string.' );
	}

	public function test_a_space_of_new_blocks_puts_strings_together_where_they_fit(): void {
		$space = new PageSpace();
		self::assertSame( 503, MemoryBudget::BLOCK_PAGES - MemoryBudget::BIN_PAGES );
		self::assertSame( 0, $space->blocks() );
		self::assertSame( 0, $space->put( 400 ) );
		self::assertSame( 0, $space->put( 103 ), 'The 503 pages of a block that strings share; 8 are left to bins.' );
		self::assertSame( 1, $space->put( 1 ), 'A block whose shared pages are taken takes nothing more.' );
		self::assertSame( 1, $space->put( 502 ) );
		self::assertSame( 2, $space->put( 504 ), 'A string of more pages than a block shares takes one of its own.' );
		self::assertSame( 3, $space->put( 1 ), 'And nothing beside it.' );
		self::assertSame( 4, $space->put( 511 ) );
		self::assertSame( 5, $space->blocks() );
	}

	/**
	 * Pages that need not be one run, such as many small allocations, take what the new blocks
	 * have left, in any of them, and the space gives those that do not fit there without taking a
	 * block for them.
	 */
	public function test_a_space_of_new_blocks_takes_pages_that_need_not_be_one_run_where_it_has_them_left(): void {
		$space = new PageSpace();
		self::assertSame( 10, $space->fill( 10 ), 'Without a block, every page is left over.' );
		self::assertSame( 0, $space->blocks() );
		self::assertSame( 0, $space->put( 400 ) );
		self::assertSame( 0, $space->fill( 100 ), 'The block has 103 pages left.' );
		self::assertSame( 0, $space->put( 3 ), 'And then 3.' );
		self::assertSame( 1, $space->put( 1 ) );
		self::assertSame( 2, $space->fill( 504 ), 'The second block has 502 pages left, the first none.' );
		self::assertSame( 2, $space->blocks() );
		self::assertSame( 2, $space->put( 1 ), 'Both blocks are taken.' );
	}

	/**
	 * What a caller makes beside a blob's strings in small allocations, such as the entries of a
	 * pack's header (Check\CheckRun), takes the pages that the strings leave in their new block and
	 * counts page by page beyond them: the sealed header of three entries takes a page for its
	 * stored bytes, its ciphertext and its plaintext each and Poly1305's 20 pages, so that 480 of
	 * the 503 pages that strings share in the block are left.
	 */
	public function test_what_lies_beside_a_blobs_strings_takes_the_pages_that_they_leave_and_counts_by_the_page_beyond(): void {
		$header = new PackEntry( BlobType::Tree, Id::of( 'header' ), 0, 3 * 37 + Cipher::OVERHEAD, 0 );
		self::assertSame( MemoryBudget::BLOCK, MemoryBudget::blob( $header ) );
		self::assertSame( MemoryBudget::BLOCK, MemoryBudget::blob( $header, PHP_INT_MAX, 0, 3 * 352 ), 'The entries of the three in the block.' );
		self::assertSame( MemoryBudget::BLOCK, MemoryBudget::blob( $header, PHP_INT_MAX, 0, 480 * MemoryBudget::BLOCK_PAGE ) );
		self::assertSame( MemoryBudget::BLOCK + MemoryBudget::BLOCK_PAGE, MemoryBudget::blob( $header, PHP_INT_MAX, 0, 480 * MemoryBudget::BLOCK_PAGE + 1 ), 'A byte more takes a page more.' );
		self::assertSame( MemoryBudget::BLOCK + 100 * MemoryBudget::BLOCK_PAGE, MemoryBudget::blob( $header, PHP_INT_MAX, 0, 580 * MemoryBudget::BLOCK_PAGE ) );
	}

	/**
	 * In a process of its own, whose blocks hold no strings that other tests let go. One block has
	 * 495 free pages in a run, no other a run of 16: a compressed blob of 150 pages counts its
	 * strings in a new block, and the decoder's first buffer in the run that its stored bytes
	 * leave; with less room than that, but a block or more, PHP is asked whether its free pages
	 * take the strings, and they then count no block. A blob of 170 pages does not fit into the
	 * run: PHP takes a block for its plaintext, which counts as one, and the count stays.
	 */
	#[RunInSeparateProcess]
	public function test_php_is_asked_whether_its_free_pages_take_the_strings_of_a_blob(): void {
		self::warm();
		$fits  = new PackEntry( BlobType::Data, Id::of( 'fits' ), 0, self::filling( 150 ), 3 * self::MIB );
		$wider = new PackEntry( BlobType::Data, Id::of( 'wider' ), 0, self::filling( 170 ), 3 * self::MIB );
		$fill  = array_fill( 0, 4096, '' );
		$new   = self::fill_runs( $fill );
		// Stored bytes, ciphertext and plaintext of 150 pages each, and Poly1305's 20 in between.
		$counted = self::BLOCK + MemoryBudget::decoding( 3 * self::MIB, null, false );
		self::assertSame( $counted, MemoryBudget::blob( $fits ), 'Counted in a new block.' );
		self::assertSame( $counted, MemoryBudget::blob( $fits, $counted ), 'It fits: PHP is not asked.' );
		self::assertSame( $counted, MemoryBudget::blob( $fits, self::BLOCK - 1 ), 'Less than a block left: PHP is not asked.' );
		$before = memory_get_usage( true );
		self::assertSame( MemoryBudget::decoding( 3 * self::MIB, null, false ), MemoryBudget::blob( $fits, $counted - 1 ), 'The run takes the strings: what has memory of its own and what the decoder requires.' );
		self::assertSame( MemoryBudget::decoding( 3 * self::MIB, null, false ), MemoryBudget::blob( $fits, self::BLOCK ), 'A block left: PHP is asked.' );
		self::assertSame( $before, memory_get_usage( true ), 'Asking took no block.' );
		self::assertSame( $counted, MemoryBudget::blob( $wider, $counted - 1 ), 'Twenty pages more each: the run takes the stored bytes and the ciphertext, and the plaintext counts in a new block.' );
		self::assertTrue( $new, 'PHP reserved a new block before the room for the strings ran out.' );
	}

	/**
	 * In a process of its own, as above: the run of 495 free pages takes the stored bytes of a blob
	 * of 300 pages but not its ciphertext. Counted in new blocks, the three strings take three, as
	 * no two of them share a block; once PHP has said that its free pages take the stored bytes,
	 * the ciphertext and the plaintext count in two, and the blob fits with a block less.
	 */
	#[RunInSeparateProcess]
	public function test_the_strings_that_phps_free_pages_take_count_no_block_and_the_others_new_ones(): void {
		self::warm();
		$half     = new PackEntry( BlobType::Data, Id::of( 'half' ), 0, self::filling( 300 ), 3 * self::MIB );
		$fill     = array_fill( 0, 4096, '' );
		$new      = self::fill_runs( $fill );
		$decoding = MemoryBudget::decoding( 3 * self::MIB, null, false );
		self::assertSame( 3 * self::BLOCK + $decoding, MemoryBudget::blob( $half ), 'Three new blocks.' );
		self::assertSame( 2 * self::BLOCK + $decoding, MemoryBudget::blob( $half, 3 * self::BLOCK + $decoding - 1 ), 'The stored bytes in the run, the others in two new blocks.' );
		self::assertTrue( $new, 'PHP reserved a new block before the room for the strings ran out.' );
	}

	/**
	 * In a process of its own, as above: the run of 495 free pages takes the four strings of a
	 * blob of 10,000 stored bytes and 1 MB of content, 29 pages, and the decoder's first two
	 * buffers, of 32 and 245 pages, but not its third: that one alone counts in a new block, and
	 * decoding takes what the decoder requires, the copies of the content (two, or three with
	 * ext-zstd 0.15) and 2 MiB, not the two blocks that its three buffers would take.
	 */
	#[RunInSeparateProcess]
	public function test_php_is_asked_whether_its_free_pages_take_the_decoders_buffers(): void {
		self::warm();
		$entry = new PackEntry( BlobType::Data, Id::of( 'buffers' ), 0, 10000, 1000000 );
		$fill  = array_fill( 0, 4096, '' );
		$new   = self::fill_runs( $fill );
		self::assertSame( self::BLOCK + max( 2 * self::BLOCK, Compression::requires( 1000000 ) + Compression::RESERVE ), MemoryBudget::blob( $entry ), 'Counted in new blocks: one for the strings, two for the buffers, or with ext-zstd 0.15 its three copies of the content.' );
		$before = memory_get_usage( true );
		self::assertSame( Compression::requires( 1000000 ) + Compression::RESERVE, MemoryBudget::blob( $entry, self::BLOCK ) );
		self::assertSame( $before, memory_get_usage( true ), 'Asking took no block.' );
		self::assertTrue( $new, 'PHP reserved a new block before the room for the strings ran out.' );
	}

	/**
	 * In a process of its own, as above, with all but 20 pages of the run taken: Poly1305's pages,
	 * the only string of a blob whose stored bytes, ciphertext and plaintext have memory of their
	 * own that goes into a block, fit there, and count no block; with 19 of those taken they do not.
	 */
	#[RunInSeparateProcess]
	public function test_php_is_asked_whether_a_run_of_its_free_pages_takes_poly1305s_pages(): void {
		self::warm();
		$entry   = new PackEntry( BlobType::Tree, Id::of( 'poly' ), 0, 2200000 );
		$fill    = array_fill( 0, 4096, '' );
		$new     = self::fill_runs( $fill );
		$counted = self::BLOCK + MemoryBudget::own( 2200000 ) + MemoryBudget::own( 2199968 ) + MemoryBudget::own( 2199969 );
		self::assertSame( $counted, MemoryBudget::blob( $entry ) );
		$taken = str_repeat( 't', self::filling( 475 ) );
		self::assertSame( $counted - self::BLOCK, MemoryBudget::blob( $entry, $counted - 1 ), 'A run of 20 free pages takes them.' );
		// Only that run takes 19 pages: PHP puts a string into the shortest run that takes it.
		$more = str_repeat( 'm', self::filling( 19 ) );
		self::assertSame( $counted, MemoryBudget::blob( $entry, $counted - 1 ), 'A run of one page does not.' );
		self::assertTrue( $new, 'PHP reserved a new block before the room for the strings ran out.' );
		self::assertSame( strlen( $taken ) + strlen( $more ), self::filling( 475 ) + self::filling( 19 ) );
	}

	/**
	 * Runs of exactly the pages that asking makes: stored bytes, ciphertext and plaintext of 17
	 * pages each beside Poly1305's 20 are 71 pages; the decoder's first buffer has 32.
	 *
	 * @return iterable<string, array{int, int, int, int, int}>
	 */
	public static function exact_runs(): iterable {
		$block = self::BLOCK;
		// Before the buffers, asking lets the stored bytes, the ciphertext and Poly1305's pages go,
		// as opening does, and the first buffer takes the 54 pages they leave. In a run of 103 pages
		// the second, of 245, does not fit: it and the third take one new block, and decoding takes
		// what the decoder requires (with ext-zstd 0.15 its three buffers take two blocks, and what it
		// requires, three copies of the content and its reserve, is more).
		yield 'the strings and the first buffer in a run of 103 pages' => [ 69600, 1000000, 103, 2 * 1000000 + Compression::RESERVE, 3 * 1000000 + Compression::RESERVE ];
		// In a run of 71 pages the same for content of 252 pages: the second buffer of 252 and the
		// third of 253 take two new blocks, more than the decoder requires; with ext-zstd 0.15 its
		// fourth, of 252 pages, takes a third, as no two of them share the 503 pages of a block.
		yield 'the strings in a run of 71 pages' => [ 69600, 1032192, 71, 2 * $block, 3 * $block ];
		// The strings and a run of 252 pages after them: content one byte beyond 252 pages makes a
		// second buffer of 253, which does not fit there, and it and the third take two blocks
		// (with ext-zstd 0.15 three, with its fourth buffer).
		yield 'a buffer a byte beyond its pages' => [ 69600, 1032193, 323, 2 * $block, 3 * $block ];
		// A plaintext of 18 pages, a page beyond its ciphertext of 17, does not fit beside stored
		// bytes of 18 and Poly1305's 20 in a run of 72: it counts in a new block.
		yield 'a plaintext a page beyond its ciphertext' => [ 69632, 0, 72, $block, $block ];
		// A plaintext of 17 pages, as its ciphertext, fits there: nothing counts.
		yield 'a plaintext in the last page of its ciphertext' => [ 69631, 0, 72, 0, 0 ];
	}

	/**
	 * In a process of its own, as above, with the run of free pages taken but for the given pages:
	 * asking PHP makes each string and buffer as long as opening the blob makes it, page by page,
	 * so that a run of exactly its pages takes it and one page less does not. Asked with less
	 * than a block of room, where PHP holds a block free since the read began.
	 *
	 * @param int $expected     What the count is with ext-zstd 0.16 to 0.18, or without it.
	 * @param int $expected_015 What the count is with ext-zstd 0.15.
	 */
	#[RunInSeparateProcess]
	#[DataProvider( 'exact_runs' )]
	public function test_asking_php_makes_each_string_as_long_as_opening_makes_it( int $stored, int $content, int $run, int $expected, int $expected_015 ): void {
		self::warm();
		$entry = new PackEntry( 0 === $content ? BlobType::Tree : BlobType::Data, Id::of( 'run' ), 0, $stored, $content );
		$fill  = array_fill( 0, 4096, '' );
		self::assertTrue( self::fill_runs( $fill ), 'PHP reserved a new block before the room for the strings ran out.' );
		$taken = str_repeat( 't', self::filling( 495 - $run ) );
		self::assertSame( str_starts_with( (string) phpversion( 'zstd' ), '0.15.' ) ? $expected_015 : $expected, MemoryBudget::blob( $entry, self::BLOCK - 1, self::BLOCK ) );
		self::assertSame( self::filling( 495 - $run ), strlen( $taken ) );
	}

	/**
	 * In a process of its own, as above, with the run cut into two runs of free pages, of 32 and of
	 * 37, apart: stored bytes and ciphertext of 16 pages each fill the first, Poly1305's 20 pages
	 * and a plaintext of 17 the second. Once the strings but the plaintext are let go, the first
	 * run takes the decoder's first buffer of exactly 32 pages, and no run takes one more: the
	 * other two buffers, of 245 pages each, take one new block, and decoding takes what the
	 * decoder requires (with ext-zstd 0.15 its three buffers take two blocks, and what it requires,
	 * three copies of the content and its reserve, is more).
	 */
	#[RunInSeparateProcess]
	public function test_asking_php_makes_the_decoders_first_buffer_as_long_as_the_decoder_makes_it(): void {
		self::warm();
		$entry = new PackEntry( BlobType::Data, Id::of( 'first' ), 0, 65504, 1000000 );
		$fill  = array_fill( 0, 4096, '' );
		self::assertTrue( self::fill_runs( $fill ), 'PHP reserved a new block before the room for the strings ran out.' );
		$first   = str_repeat( 'a', self::filling( 32 ) );
		$between = str_repeat( 'x', self::filling( 16 ) );
		$second  = str_repeat( 'b', self::filling( 37 ) );
		$rest    = str_repeat( 'y', self::filling( 410 ) );
		unset( $first, $second );
		self::assertSame( str_starts_with( (string) phpversion( 'zstd' ), '0.15.' ) ? 3 * 1000000 + Compression::RESERVE : 2 * 1000000 + Compression::RESERVE, MemoryBudget::blob( $entry, self::BLOCK - 1, self::BLOCK ) );
		self::assertSame( self::filling( 16 ) + self::filling( 410 ), strlen( $between ) + strlen( $rest ) );
	}

	/**
	 * In a process of its own, as above: no run of PHP's free pages takes the stored bytes of a
	 * blob of 500 pages, so PHP takes a block for them, and the asking stops there: no string of
	 * the blob counts as taken, and the count stays.
	 */
	#[RunInSeparateProcess]
	public function test_the_asking_stops_at_the_first_string_for_which_php_takes_a_block(): void {
		self::warm();
		$large = new PackEntry( BlobType::Data, Id::of( 'large' ), 0, self::filling( 500 ) );
		$fill  = array_fill( 0, 4096, '' );
		$new   = self::fill_runs( $fill );
		self::assertSame( 4 * self::BLOCK, MemoryBudget::blob( $large ), 'Stored bytes, ciphertext and plaintext in a block each, and Poly1305\'s pages in a fourth.' );
		self::assertSame( 4 * self::BLOCK, MemoryBudget::blob( $large, 4 * self::BLOCK - 1 ), 'PHP took a block for the stored bytes: the count stays.' );
		self::assertTrue( $new, 'PHP reserved a new block before the room for the strings ran out.' );
	}

	/**
	 * In a process of its own: every run of 16 free pages filled, and a block emptied five times
	 * at the same count of blocks, after which PHP keeps the next block that is emptied in its
	 * cache, counted in its reserved memory. That block is what kept() reports, and its pages take
	 * a blob's strings that go into blocks: with less than a block of room, PHP is asked about
	 * them once it holds such a block, and not otherwise.
	 */
	#[RunInSeparateProcess]
	public function test_a_block_that_php_keeps_free_since_a_read_began_takes_the_next_blobs_strings(): void {
		self::warm();
		$small = new PackEntry( BlobType::Data, Id::of( 'small' ), 0, self::filling( 100 ) );
		$fill  = array_fill( 0, 4096, '' );
		self::assertTrue( self::fill_runs( $fill ), 'PHP reserved a new block before the room for the strings ran out.' );
		$rest   = str_repeat( 'r', self::filling( 495 ) );
		$budget = new MemoryBudget( memory_get_usage( true ) + 64 * self::MIB );
		for ( $i = 0; $i < 5; ++$i ) {
			$emptied = str_repeat( 'e', self::filling( 500 ) );
			unset( $emptied );
		}
		$since = MemoryBudget::mark();
		self::assertSame( 0, $budget->kept( $since ), 'Nothing reserved since.' );
		self::assertSame( self::BLOCK, MemoryBudget::blob( $small, 0 ), 'Less than a block of room and no block kept: PHP is not asked.' );
		$emptied = str_repeat( 'e', self::filling( 500 ) );
		unset( $emptied );
		self::assertSame( self::BLOCK, memory_get_usage( true ) - $since['reserved'], 'PHP keeps the block it emptied.' );
		self::assertSame( self::BLOCK, $budget->kept( $since ) );
		self::assertSame( 0, MemoryBudget::blob( $small, 0, $budget->kept( $since ) ), 'The kept block takes the stored bytes, the ciphertext, Poly1305\'s pages and the plaintext.' );
		self::assertSame( self::BLOCK, memory_get_usage( true ) - $since['reserved'], 'Asking took no block.' );
		$tight = new MemoryBudget( memory_get_usage( true ) + self::BLOCK - 1 );
		self::assertSame( 0, $tight->kept( $since ), 'Less than a block below the limit: PHP may have to take one when it is asked.' );
		$exact = new MemoryBudget( memory_get_usage( true ) + self::BLOCK );
		self::assertSame( self::BLOCK, $exact->kept( $since ), 'A block below the limit is enough.' );
		// The memory in use grown by a block to the byte: the copy is made first, then the figure.
		$grown         = $since;
		$grown['used'] = 0;
		$grown['used'] = memory_get_usage() - self::BLOCK;
		self::assertSame( 0, $budget->kept( $grown ), 'Memory in use grown by exactly a block: other code may hold it.' );
		$held = str_repeat( 'h', 2 * self::MIB );
		self::assertSame( 0, $budget->kept( $since ), 'Memory in use grew by a block: other code holds it.' );
		self::assertSame( strlen( $rest ), self::filling( 495 ) );
		unset( $held );
	}

	/**
	 * Shapes PHP's heap as a read meets it where kept() lets PHP be asked: every run of 16 free
	 * pages filled, one run of the given pages left free apart from them, and one block that PHP
	 * keeps in its cache, counted in its reserved memory (a block held, and one emptied six times
	 * at that count of blocks). The strings that keep the shape are returned and must be held.
	 *
	 * @param int $run Pages of the free run.
	 * @return list<mixed> What holds the shape.
	 */
	private static function cached_block_heap( int $run ): array {
		$hole = str_repeat( 'h', self::filling( $run ) );
		$wall = str_repeat( 'w', self::filling( 1 ) );
		$fill = array_fill( 0, 4096, '' );
		self::assertTrue( self::fill_runs( $fill ), 'PHP reserved a new block before the room for the strings ran out.' );
		$rest = str_repeat( 'r', self::filling( 495 ) );
		unset( $hole );
		$reserved = memory_get_usage( true );
		$held     = str_repeat( 'k', self::filling( 500 ) );
		for ( $i = 0; $i < 6; ++$i ) {
			$emptied = str_repeat( 'k', self::filling( 500 ) );
			unset( $emptied );
		}
		unset( $held );
		self::assertSame( $reserved + self::BLOCK, memory_get_usage( true ), 'PHP keeps one of the blocks in its cache.' );
		return [ $wall, $fill, $rest ];
	}

	/**
	 * Compressed blobs whose plaintext lies at the edge of what PHP puts into a block, and what
	 * they count when PHP is asked with a block of room in the heap of cached_block_heap(), with
	 * a free run of 300 pages: whichever version of ext-zstd PHP has loaded, or none, but that with
	 * ext-zstd 0.15 the decoder requires a third copy of the content.
	 *
	 * @return iterable<string, array{int, int, int, int}>
	 */
	public static function plaintexts_at_the_edge_of_a_block(): iterable {
		// The plaintext, 2,093,024 bytes, is the largest string of a block: asking makes it, and
		// PHP's free pages and the cached block take it with the other strings.
		yield 'the largest plaintext in a block' => [ 2093055, 131073, 4456450, 4456450 + 131073 ];
		// The plaintext, a byte longer, has memory of its own: asking does not make it, which
		// would reserve that memory and end the asking before the decoder's buffers.
		yield 'a plaintext a byte beyond, with memory of its own' => [ 2093056, 1040000, 6274304, 6274304 + 1040000 ];
		yield 'a plaintext two bytes beyond' => [ 2093057, 2093056, 8380416, 8380416 + 2093056 ];
	}

	/**
	 * In a process of its own: asking PHP makes a blob's plaintext only where opening makes it in
	 * a block (MemoryBudget::in_block() of the frame and a byte), so the asking neither stops at a
	 * plaintext that would have memory of its own nor passes over one that goes into a block.
	 */
	#[RunInSeparateProcess]
	#[DataProvider( 'plaintexts_at_the_edge_of_a_block' )]
	public function test_asking_php_makes_the_plaintext_only_where_it_goes_into_a_block( int $stored, int $content, int $expected, int $expected_015 ): void {
		self::warm();
		$entry = new PackEntry( BlobType::Data, Id::of( 'edge' ), 0, $stored, $content );
		$heap  = self::cached_block_heap( 300 );
		self::assertSame( str_starts_with( (string) phpversion( 'zstd' ), '0.15.' ) ? $expected_015 : $expected, MemoryBudget::blob( $entry, self::BLOCK, self::BLOCK ) );
		self::assertCount( 3, $heap );
	}

	/**
	 * In a process of its own, with version 0.15 of the zstd extension as the engine sees it: its
	 * decoder's second buffer for content of 2,093,056 bytes is the largest string of a block,
	 * which asking makes, so that PHP's free pages and the cached block are asked about it too.
	 * Since 2026-12 what the decoder requires with 0.15, three copies of the content and its
	 * reserve (8,376,320 bytes), is more than the buffers take once PHP's pages take one of them,
	 * so that the count is that whatever the asking finds; until then the count took the decoder's
	 * two copies for every version (6,283,264 bytes), below what 0.15 takes.
	 */
	#[RunInSeparateProcess]
	public function test_asking_php_makes_a_decoders_buffer_that_is_the_largest_string_of_a_block(): void {
		require dirname( __DIR__, 2 ) . '/Fixtures/zstd-0.15.php';
		self::warm();
		self::assertContains( 2093056, Compression::buffers( 2093056 ), 'The content, the largest string of a block.' );
		$entry = new PackEntry( BlobType::Data, Id::of( 'buffer' ), 0, 10000, 2093056 );
		$heap  = self::cached_block_heap( 300 );
		self::assertSame( 3 * 2093056 + Compression::RESERVE, MemoryBudget::blob( $entry, self::BLOCK, self::BLOCK ) );
		self::assertCount( 3, $heap );
	}

	/**
	 * What decoding a compressed blob takes counts what the decoder requires for the zstd extension
	 * of the given version, or of the one PHP has loaded: the copies of the content, two, or three
	 * with ext-zstd 0.15, and the decoder's reserve, where its buffers in new blocks take less. Until
	 * 2026-12 the count took two copies for every version, one copy less than 0.15 holds at once, so
	 * that the decoder's own guard, which now asks for three, could refuse what the count let through.
	 */
	public function test_what_the_decoder_requires_follows_the_version_of_the_zstd_extension(): void {
		self::assertSame( 2 * 40000 + Compression::RESERVE, MemoryBudget::decoding( 40000, '0.18.0' ) );
		self::assertSame( 3 * 40000 + Compression::RESERVE, MemoryBudget::decoding( 40000, '0.15.2' ) );
		self::assertSame( 2 * 600000 + Compression::RESERVE, MemoryBudget::decoding( 600000, '0.18.0', false ) );
		self::assertSame( 3 * 600000 + Compression::RESERVE, MemoryBudget::decoding( 600000, '0.15.2', false ), 'Also where PHP\'s free pages take the buffers.' );
		self::assertSame( MemoryBudget::decoding( 40000, (string) phpversion( 'zstd' ) ), MemoryBudget::decoding( 40000 ), 'Without a version, the one PHP has loaded.' );
	}

	/**
	 * Where a plain bound fits, a reader neither counts nor asks PHP (plainly_fits()), so the bound
	 * must never be less than the count: over stored lengths at the edges of a page, of what a
	 * block shares, of a block and of memory of its own, uncompressed and compressed with contents
	 * at the edges of the decoder's buffers, a room a byte below the count never plainly fits.
	 */
	public function test_a_plain_bound_is_never_below_the_count(): void {
		$id = Id::of( 'plain' );
		foreach ( [ 33, 4064, 4065, 409537, 659424, 659425, 1978369, 2093023, 2093056, 2093057, 4194304, 8388640, 8388842 ] as $length ) {
			foreach ( [ 0, 200, 40000, 131072, 131073, 1929217, 2093056, 2093057, 3 * $length, Compression::MAX_DECOMPRESSED_SIZE, Compression::MAX_DECOMPRESSED_SIZE + 1 ] as $content ) {
				$entry = new PackEntry( BlobType::Data, $id, 0, $length, $content );
				$count = MemoryBudget::blob( $entry );
				self::assertFalse( MemoryBudget::plainly_fits( $entry, $count - 1 ), $length . ' stored bytes, ' . $content . ' of content: counted ' . $count );
				self::assertTrue( MemoryBudget::plainly_fits( $entry, 4 * $count + 64 * self::MIB ), 'Memory enough holds the bound.' );
			}
		}
	}

	/**
	 * The plain bound: four times the memory of the stored bytes, at least a block each, and for a
	 * compressed blob four times that of its content and a page, at least a block each, beside the
	 * reserve that the decoder keeps free. A room of exactly that plainly fits, a byte less not.
	 */
	public function test_the_plain_bound_is_four_copies_of_each_string_and_the_decoders_reserve(): void {
		$id    = Id::of( 'plain' );
		$own   = static fn ( int $bytes ): int => intdiv( $bytes + MemoryBudget::page() - 1, MemoryBudget::page() ) * MemoryBudget::page();
		$cases = [
			'a small blob'                 => [ new PackEntry( BlobType::Data, $id, 0, 1000 ), 4 * self::BLOCK ],
			'a full chunk'                 => [ new PackEntry( BlobType::Data, $id, 0, 8388640 ), 4 * $own( 8388672 ) ],
			'a small compressed blob'      => [ new PackEntry( BlobType::Data, $id, 0, 1000, 40000 ), 8 * self::BLOCK + Compression::RESERVE ],
			'a full chunk that compresses' => [ new PackEntry( BlobType::Data, $id, 0, 2654000, 8388608 ), 4 * $own( 2654032 ) + 4 * $own( 8388640 + 4096 ) + Compression::RESERVE ],
		];
		foreach ( $cases as $name => [ $entry, $bound ] ) {
			self::assertTrue( MemoryBudget::plainly_fits( $entry, $bound ), $name );
			self::assertFalse( MemoryBudget::plainly_fits( $entry, $bound - 1 ), $name );
		}
	}

	public function test_decoding_takes_what_the_decoder_requires_or_what_its_buffers_take(): void {
		$raw = static fn ( int $bytes ): int => intdiv( $bytes + MemoryBudget::page() - 1, MemoryBudget::page() ) * MemoryBudget::page();
		// ext-zstd 0.16 to 0.18: the first output buffer in a block, the output of the content and the
		// smart_str of whole pages, each with memory of its own; a little more than twice the content.
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, 8 * self::MIB, 8 * self::MIB + 4096 ], Compression::buffers( 8 * self::MIB, '0.18.0' ) );
		self::assertSame( self::BLOCK + $raw( 8 * self::MIB ) + $raw( 8 * self::MIB + 4096 ), MemoryBudget::decoding( 8 * self::MIB, '0.18.0' ) );
		self::assertSame( 2 * 8 * self::MIB + Compression::RESERVE, MemoryBudget::decoding( 8 * self::MIB, '0.18.0', false ), 'Where PHP has the block: what the decoder requires.' );
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, 256 ], Compression::buffers( 231, '0.17.0' ), 'A smart_str of a few bytes.' );
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, 4096 ], Compression::buffers( 232, '0.16.0' ) );
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, 8192 ], Compression::buffers( 4072, '0.18.0' ) );
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, 135168 ], Compression::buffers( MemoryBudget::DECODER_BUFFER, '0.18.0' ), 'Content that the first buffer holds: it is not grown.' );
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, MemoryBudget::DECODER_BUFFER + 1, 135168 ], Compression::buffers( MemoryBudget::DECODER_BUFFER + 1, '0.18.0' ) );
		// The first buffer of 32 pages and the content of 471 fill the 503 pages that a block leaves
		// to them; one byte more of content takes a page more, and the buffers then take three
		// blocks, more than the decoder requires.
		self::assertSame( 2 * 1929216 + Compression::RESERVE, MemoryBudget::decoding( 1929216, '0.18.0' ) );
		self::assertSame( 3 * self::BLOCK, MemoryBudget::decoding( 1929217, '0.18.0' ) );
		// Content as long as the largest allocation in a block goes into one; the smart_str has
		// memory of its own.
		self::assertSame( 2 * self::BLOCK + $raw( self::BLOCK ), MemoryBudget::decoding( self::BLOCK - 4096, '0.18.0' ) );
		// ext-zstd 0.15 copies its output once more out of a smart_string: three times the content.
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, 8 * self::MIB, 8 * self::MIB + 4096, 8 * self::MIB + 32 ], Compression::buffers( 8 * self::MIB, '0.15.2' ) );
		self::assertSame( self::BLOCK + $raw( 8 * self::MIB ) + $raw( 8 * self::MIB + 4096 ) + $raw( 8 * self::MIB + 32 ), MemoryBudget::decoding( 8 * self::MIB, '0.15.2' ) );
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, 4096, 4120 ], Compression::buffers( 4095, '0.15.0' ) );
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, 8192, 4128 ], Compression::buffers( 4096, '0.15.2' ), 'One page more for the smart_string.' );
		self::assertSame( [ MemoryBudget::DECODER_BUFFER, 256, 280 ], Compression::buffers( 255, '0.15.2' ) );
		// Content of about 1 MiB: the first buffer and the content share a new block, the smart_str
		// takes another; more than twice the content and the reserve.
		self::assertSame( 2 * self::BLOCK, MemoryBudget::decoding( 1044500, '0.18.0' ) );
		self::assertSame( 3 * self::BLOCK, MemoryBudget::decoding( 1048000, '0.15.2' ), 'The smart_string and the copy take a block each.' );
		// restic writes content below 256 bytes without a declared size and with a window of 1 KiB.
		self::assertSame( 4096 + Compression::RESERVE, MemoryBudget::decoding( 200, '0.18.0' ) );
		self::assertSame( 4096 + Compression::RESERVE, MemoryBudget::decoding( 2048, '0.18.0' ) );
		self::assertSame( 4098 + Compression::RESERVE, MemoryBudget::decoding( 2049, '0.18.0' ) );
		self::assertSame( Compression::buffers( 40000, (string) phpversion( 'zstd' ) ), Compression::buffers( 40000 ), 'Without a version, the one PHP has loaded.' );
	}

	/**
	 * The buffers counted for the zstd extension that PHP has loaded, against the most that its
	 * decoding of frames as restic writes them takes, by the pages PHP counts
	 * (memory_get_peak_usage()), at contents on both sides of the edge of a page.
	 */
	public function test_the_buffers_of_the_loaded_decoder_take_no_more_than_they_count(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		foreach ( [ 4096, 200000, 1044480, 1048000, 4194175, 4194176, 4194279, 4194280, 4194304, 4194305 ] as $content ) {
			$frame = (string) zstd_compress( random_bytes( intdiv( $content, 3 ) ) . str_repeat( 'a', $content - intdiv( $content, 3 ) ), 3 );
			self::assertSame( $content, strlen( Compression::decompress( $frame ) ) );
			$used = memory_get_usage();
			memory_reset_peak_usage();
			$decoded = Compression::decompress( $frame );
			$peak    = memory_get_peak_usage() - $used;
			self::assertSame( $content, strlen( $decoded ) );
			$counted = array_sum( array_map( static fn ( int $bytes ): int => intdiv( $bytes + MemoryBudget::BLOCK_PAGE - 1, MemoryBudget::BLOCK_PAGE ) * MemoryBudget::BLOCK_PAGE, Compression::buffers( $content ) ) );
			self::assertLessThanOrEqual( $counted, $peak, 'What decoding ' . $content . ' bytes took at most, ext-zstd ' . phpversion( 'zstd' ) . '.' );
			unset( $decoded, $frame );
		}
	}

	/**
	 * What opening a blob takes at most: its stored bytes, its ciphertext, Poly1305's pages and its
	 * plaintext while it is decrypted, the frame and what decoding takes while a compressed one is
	 * decoded, with the blocks that decrypting took still counted.
	 *
	 * @return iterable<string, array{PackEntry, \Closure(): int}>
	 */
	public static function openings(): iterable {
		$id    = Id::of( 'blob' );
		$own   = static fn ( int ...$lengths ): int => array_sum( array_map( static fn ( int $length ): int => MemoryBudget::own( $length ), $lengths ) );
		$block = self::BLOCK;
		yield 'a full chunk, uncompressed' => [ new PackEntry( BlobType::Data, $id, 0, 8388640 ), static fn (): int => $block + $own( 8388640, 8388608, 8388609 ) ];
		// restic stores a full chunk that does not compress 202 bytes longer than the chunk.
		yield 'a full chunk in raw zstd blocks' => [ new PackEntry( BlobType::Data, $id, 0, 8388842, 8388608 ), static fn (): int => $block + $own( 8388811 ) + MemoryBudget::decoding( 8388608 ) ];
		yield 'a full chunk that compresses' => [ new PackEntry( BlobType::Data, $id, 0, 2654000, 8388608 ), static fn (): int => $block + $own( 2653969 ) + MemoryBudget::decoding( 8388608 ) ];
		yield 'a small blob, its copies in a new block' => [ new PackEntry( BlobType::Data, $id, 0, 40032 ), static fn (): int => $block ];
		yield 'a small compressed blob, its frame in a new block' => [ new PackEntry( BlobType::Data, $id, 0, 20032, 40000 ), static fn (): int => $block + MemoryBudget::decoding( 40000 ) ];
		// Each of the three strings takes the 511 pages of a block of its own; Poly1305's pages,
		// kept until the plaintext is made, take a fourth.
		yield 'three strings that each fill a block' => [ new PackEntry( BlobType::Data, $id, 0, self::filling( 511 ) ), static fn (): int => 4 * $block ];
		yield 'stored bytes one byte too long for a block' => [ new PackEntry( BlobType::Data, $id, 0, self::filling( 511 ) + 1 ), static fn (): int => 3 * $block + $own( self::filling( 511 ) + 1 ) ];
		// A frame of 387 pages from restic's repository: the stored bytes, the ciphertext and the
		// plaintext take a block each, and the decoder's first buffer the run that the stored
		// bytes left.
		yield 'a decoder buffer in the run that the stored bytes left' => [ new PackEntry( BlobType::Data, $id, 0, 1585082, 4354516 ), static fn (): int => 3 * $block + MemoryBudget::decoding( 4354516, null, false ) ];
		// The plaintext is one byte longer than the ciphertext: with memory of its own, a page more
		// where that byte begins a page, and none where it does not.
		yield 'a plaintext of its own a page beyond the ciphertext' => [ new PackEntry( BlobType::Data, $id, 0, 4194304 ), static fn (): int => $block + $own( 4194304, 4194272, 4194273 ) ];
		yield 'a plaintext of its own in the last page of the ciphertext' => [ new PackEntry( BlobType::Data, $id, 0, 4194303 ), static fn (): int => $block + $own( 4194303, 4194271, 4194272 ) ];
		// In a block: stored bytes, ciphertext and plaintext of 161 pages each and Poly1305's 20,
		// kept until the plaintext is made, fill the 503 pages that a block leaves to strings;
		// stored bytes one byte longer take a page more and a second block.
		yield 'stored bytes a byte beyond what a block shares' => [ new PackEntry( BlobType::Data, $id, 0, 659425 ), static fn (): int => 2 * $block ];
		yield 'the strings of a blob that fill what a block shares' => [ new PackEntry( BlobType::Data, $id, 0, 659424 ), static fn (): int => $block ];
		// Stored bytes and ciphertext of 32 pages each: the decoder's first buffer, 32 pages, takes
		// a run that one of them left, exactly as long.
		yield 'a decoder buffer in a run exactly as long' => [ new PackEntry( BlobType::Data, $id, 0, 130032, 4194304 ), static fn (): int => $block + MemoryBudget::decoding( 4194304, null, false ) ];
		// The plaintext is the largest string that goes into a block and the stored bytes, a byte
		// beyond it, have memory of their own: the ciphertext, Poly1305's pages and the plaintext
		// take a block each.
		yield 'a plaintext that is the largest string in a block' => [ new PackEntry( BlobType::Tree, $id, 0, 2093055 ), static fn (): int => 3 * $block + $own( 2093055 ) ];
		// A blob of 1 MiB that restic stored in raw zstd blocks: the decoder's first buffer takes
		// the run that the stored bytes left, its second the ciphertext's, and its third a new
		// block, so that decoding takes what the decoder requires, beside the three blocks of the
		// strings (ext-zstd 0.15 has a fourth buffer, which takes a second new block, and requires
		// three copies of the content and its reserve, more than the two blocks).
		yield 'decoder buffers in the runs of the stored bytes and the ciphertext' => [ new PackEntry( BlobType::Data, $id, 0, 1048506, 1048461 ), static fn (): int => str_starts_with( (string) phpversion( 'zstd' ), '0.15.' ) ? 3 * $block + 3 * 1048461 + Compression::RESERVE : 3 * $block + 2 * 1048461 + Compression::RESERVE ];
		// Stored bytes of 252 pages and a ciphertext of 251: the decoder's first buffer takes the
		// shorter run, so that its second, of 252 pages, takes the longer one, and only its third a
		// new block (ext-zstd 0.15's fourth buffer takes a second one, and what 0.15 requires, three
		// copies of the content and its reserve, is more than the two blocks).
		yield 'decoder buffers in the shorter run first' => [ new PackEntry( BlobType::Data, $id, 0, 1028065, 1028097 ), static fn (): int => str_starts_with( (string) phpversion( 'zstd' ), '0.15.' ) ? 2 * $block + 3 * 1028097 + Compression::RESERVE : 2 * $block + 2 * 1028097 + Compression::RESERVE ];
		yield 'a blob that claims more than Compression decodes' => [ new PackEntry( BlobType::Tree, $id, 0, 1000, Compression::MAX_DECOMPRESSED_SIZE + 1 ), static fn (): int => $block ];
		yield 'a blob that claims exactly what Compression decodes' => [ new PackEntry( BlobType::Tree, $id, 0, 1000, Compression::MAX_DECOMPRESSED_SIZE ), static fn (): int => $block + MemoryBudget::decoding( Compression::MAX_DECOMPRESSED_SIZE ) ];
	}

	/**
	 * @param \Closure(): int $bytes What it takes.
	 */
	#[DataProvider( 'openings' )]
	public function test_opening_a_blob_takes_three_copies_of_it_or_what_decoding_it_takes( PackEntry $entry, \Closure $bytes ): void {
		self::assertSame( $bytes(), MemoryBudget::blob( $entry ) );
	}

	/**
	 * The strings that PHP's free pages take count nothing, and those after them count as before,
	 * for as many as asking PHP can return (MemoryBudget::blob() with what placed() returns).
	 */
	public function test_what_php_s_free_pages_take_counts_nothing_and_the_strings_after_it_count_as_before(): void {
		$with = new \ReflectionMethod( MemoryBudget::class, 'blob_with' );
		$id   = Id::of( 'blob' );
		// The ciphertext is the largest string that goes into a block, so the plaintext, a byte
		// longer, has memory of its own, as the stored bytes do. With the ciphertext, Poly1305's
		// pages and the decoder's first buffer in PHP's free pages, the plaintext still counts,
		// beside what the decoder requires for 4 KiB of content.
		$edge = new PackEntry( BlobType::Data, $id, 0, 2093056, 4096 );
		self::assertSame( MemoryBudget::own( 2093025 ) + Compression::requires( 4096 ) + Compression::RESERVE, $with->invoke( null, $edge, 3 ) );
		// A small blob of 1 MB of content: with the stored bytes, the ciphertext, Poly1305's pages
		// and the plaintext in PHP's free pages, the decoder's three buffers, of 32, 245 and 245
		// pages, still take two new blocks, more than the decoder requires; with the plaintext
		// not in them, it takes a third. With ext-zstd 0.15 the decoder requires three copies of
		// the content and its reserve, more than the blocks of its buffers.
		$small   = new PackEntry( BlobType::Data, $id, 0, 10000, 1000000 );
		$decoder = max( 2 * self::BLOCK, Compression::requires( 1000000 ) + Compression::RESERVE );
		self::assertSame( $decoder, $with->invoke( null, $small, 4 ) );
		self::assertSame( self::BLOCK + $decoder, $with->invoke( null, $small, 3 ) );
		// With the stored bytes and the ciphertext in PHP's free pages, Poly1305's 20 pages and a
		// plaintext of 483 share the 503 pages of a new block; a plaintext of 484 takes a second.
		self::assertSame( self::BLOCK, $with->invoke( null, new PackEntry( BlobType::Tree, $id, 0, 1978367 ), 2 ) );
		self::assertSame( 2 * self::BLOCK, $with->invoke( null, new PackEntry( BlobType::Tree, $id, 0, 1978368 ), 2 ) );
	}

	public function test_the_room_for_blobs_is_what_the_limit_leaves_beside_the_reserved_memory_and_a_block(): void {
		$reserved = self::reserved();
		$budget   = new MemoryBudget( $reserved + 30 * self::MIB );
		$room     = $budget->measure();
		self::assertSame( 30 * self::MIB - self::BLOCK, $room, 'A read keeps one block free beyond what it counts.' );
		self::assertSame( self::BLOCK, MemoryBudget::MARGIN );
		self::assertSame( 1, ( new MemoryBudget( $reserved + self::BLOCK + 1 ) )->measure() );
		self::assertSame( 0, ( new MemoryBudget( $reserved + self::BLOCK ) )->measure(), 'The block alone leaves nothing.' );
		self::assertSame( 0, ( new MemoryBudget( $reserved - self::BLOCK ) )->measure(), 'Never less than nothing.' );
		try {
			MemoryBudget::refuse_blob(
				[
					'memory_limit' => $budget->limit,
					'available'    => $room,
					'blob_bytes'   => $room + 1,
				]
			);
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'The next blob of the restore does not fit beside the memory already in use.', $error->getMessage() );
			self::assertSame(
				[
					'memory_limit' => $reserved + 30 * self::MIB,
					'available'    => 30 * self::MIB - self::BLOCK,
					'blob_bytes'   => 30 * self::MIB - self::BLOCK + 1,
					'code'         => 'restore_blob_memory',
				],
				$error->context()
			);
		}
	}

	public function test_php_is_asked_to_give_back_what_it_keeps_only_when_a_reader_asks_for_it(): void {
		$gives  = new GiveBacks();
		$budget = $gives->budget( PHP_INT_MAX );
		$budget->measure();
		self::assertSame( 0, $gives->asked, 'Measuring alone asks nothing.' );
		$budget->measure( true );
		self::assertSame( 1, $gives->asked );
	}

	/**
	 * In a process of its own: the let-go strings must take blocks of their own.
	 */
	#[RunInSeparateProcess]
	public function test_a_budget_asks_php_itself_to_give_back_what_it_keeps(): void {
		$budget = new MemoryBudget( PHP_INT_MAX );
		gc_mem_caches();
		$small = [];
		for ( $i = 0; $i < 100000; ++$i ) {
			$small[] = str_repeat( 's', 60 ) . $i;
		}
		unset( $small );
		$kept = memory_get_usage( true );
		$budget->measure( true );
		self::assertLessThan( $kept, memory_get_usage( true ), 'Asked to, PHP gives back the blocks that the let-go strings left.' );
	}
}
