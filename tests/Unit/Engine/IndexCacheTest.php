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
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\IndexCache;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Engine\TreeCache;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Tests\Support\CountingBackend;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * The index cache as a file of sealed pieces (ADR 0031): what it looks like, and that a
 * file someone changed is thrown away instead of believed.
 */
final class IndexCacheTest extends TestCase {

	private const string MAGIC = "backups-for-restic index 2\n";

	private CountingBackend $backend;

	private Repository $repository;

	private string $directory;

	protected function setUp(): void {
		$this->backend    = new CountingBackend();
		$this->repository = Repository::initialize( $this->backend, 'cache password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$this->directory  = TempDir::create( 'index-cache' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/**
	 * Stores an index file with made-up packs and returns its name.
	 */
	private function index_file( string $seed, int $packs, int $blobs_per_pack ): string {
		$content = [];
		for ( $pack = 0; $pack < $packs; $pack++ ) {
			$entries = [];
			for ( $i = 0; $i < $blobs_per_pack; $i++ ) {
				$entries[] = new PackEntry( 0 === $i % 9 ? BlobType::Tree : BlobType::Data, Id::from_bytes( hash( 'sha256', $seed . $pack . ':' . $i, true ) ), 1000 * $i, 1000, $i % 3 );
			}
			$content[ hash( 'sha256', $seed . 'pack' . $pack ) ] = $entries;
		}
		return $this->repository->save_unpacked( ObjectType::Index, IndexFile::encode( $content ) )->hex();
	}

	/**
	 * Every blob of an index as one line, sorted.
	 *
	 * @return list<string>
	 */
	private static function blobs( IndexSet $index ): array {
		$lines = [];
		foreach ( $index->locations() as $location ) {
			$entry   = $location->entry;
			$lines[] = implode( ' ', [ $entry->type->value, $entry->id->hex(), $location->pack->hex(), $entry->offset, $entry->length, $entry->uncompressed_length ] );
		}
		sort( $lines, SORT_STRING );
		return $lines;
	}

	/**
	 * The sealed pieces of the cache file, without their length fields.
	 *
	 * @return list<string>
	 */
	private function sealed_pieces(): array {
		$file   = (string) file_get_contents( $this->directory . '/index.bin' );
		$pieces = [];
		$offset = 0;
		$length = strlen( $file );
		while ( $offset < $length ) {
			$fields = unpack( 'Vlength', $file, $offset );
			self::assertIsArray( $fields );
			$pieces[] = substr( $file, $offset + 4, $fields['length'] );
			$offset  += 4 + $fields['length'];
		}
		self::assertSame( $length, $offset, 'The file ends with its last piece.' );
		return $pieces;
	}

	/**
	 * Writes a cache file from sealed pieces.
	 *
	 * @param list<string> $pieces Sealed pieces.
	 */
	private function write_pieces( array $pieces ): void {
		file_put_contents( $this->directory . '/index.bin', implode( '', array_map( static fn ( string $piece ): string => pack( 'V', strlen( $piece ) ) . $piece, $pieces ) ) );
	}

	public function test_the_file_is_a_row_of_sealed_pieces_that_carry_one_mark_and_their_number(): void {
		$names = [ $this->index_file( 'a', 3, 40 ), $this->index_file( 'b', 2, 10 ) ];
		sort( $names, SORT_STRING );
		( new IndexCache( $this->directory ) )->load( $this->repository );

		$plain = array_map( $this->repository->cipher()->open( ... ), $this->sealed_pieces() );
		self::assertGreaterThan( 3, count( $plain ) );
		$mark = substr( $plain[0], 0, 16 );
		foreach ( $plain as $number => $piece ) {
			self::assertSame( $mark, substr( $piece, 0, 16 ), 'Every piece carries the mark of its file.' );
			self::assertSame( pack( 'V', $number ), substr( $piece, 16, 4 ), 'Pieces are numbered from zero.' );
		}
		self::assertSame( 'N' . implode( '', array_map( 'hex2bin', $names ) ), substr( $plain[0], 20 ), 'The first piece names the index files the cache covers, sorted.' );
		self::assertSame( self::MAGIC, substr( $plain[1], 20, strlen( self::MAGIC ) ), 'The index follows as IndexSet exports it.' );
		self::assertSame( 'P', $plain[2][20] );
		self::assertSame( 0600, fileperms( $this->directory . '/index.bin' ) & 0777 );
		self::assertSame( [ $this->directory . '/index.bin' ], glob( $this->directory . '/*' ), 'No temporary file is left.' );
	}

	public function test_two_files_of_the_same_index_have_different_marks_and_nonces(): void {
		$this->index_file( 'a', 2, 10 );
		( new IndexCache( $this->directory ) )->load( $this->repository );
		$first = $this->sealed_pieces();
		unlink( $this->directory . '/index.bin' );
		( new IndexCache( $this->directory ) )->load( $this->repository );
		$second = $this->sealed_pieces();

		self::assertNotSame( $first[0], $second[0] );
		self::assertNotSame( substr( $this->repository->cipher()->open( $first[0] ), 0, 16 ), substr( $this->repository->cipher()->open( $second[0] ), 0, 16 ) );
	}

	public function test_an_unchanged_repository_reads_the_cache_and_writes_nothing(): void {
		$this->index_file( 'a', 4, 25 );
		$cache = new IndexCache( $this->directory );
		$first = $cache->load( $this->repository );
		$bytes = file_get_contents( $this->directory . '/index.bin' );

		$this->backend->loads = [];
		$second               = ( new IndexCache( $this->directory ) )->load( $this->repository );

		self::assertSame( self::blobs( $first ), self::blobs( $second ) );
		self::assertSame( 100, $second->count() );
		self::assertArrayNotHasKey( 'index', $this->backend->loads, 'No index file was downloaded.' );
		self::assertSame( $bytes, file_get_contents( $this->directory . '/index.bin' ), 'The file was not written again.' );
	}

	/**
	 * Ways to change a cache file without the key.
	 *
	 * @return iterable<string, array{\Closure(list<string>, list<string>): (list<string>|string)}>
	 */
	public static function manipulations(): iterable {
		yield 'two pieces swapped' => [ static fn ( array $pieces ): array => [ $pieces[0], $pieces[1], $pieces[3], $pieces[2], ...array_slice( $pieces, 4 ) ] ];
		yield 'a piece left out' => [ static fn ( array $pieces ): array => [ ...array_slice( $pieces, 0, 3 ), ...array_slice( $pieces, 4 ) ] ];
		yield 'the last piece left out' => [ static fn ( array $pieces ): array => array_slice( $pieces, 0, -1 ) ];
		yield 'a piece twice' => [ static fn ( array $pieces ): array => [ ...array_slice( $pieces, 0, 4 ), $pieces[3], ...array_slice( $pieces, 4 ) ] ];
		yield 'the last piece twice' => [ static fn ( array $pieces ): array => [ ...$pieces, $pieces[ count( $pieces ) - 1 ] ] ];
		yield 'only the names' => [ static fn ( array $pieces ): array => [ $pieces[0] ] ];
		yield 'no names' => [ static fn ( array $pieces ): array => array_slice( $pieces, 1 ) ];
		yield 'a piece of another file of the same repository' => [ static fn ( array $pieces, array $other ): array => [ ...array_slice( $pieces, 0, 3 ), $other[3], ...array_slice( $pieces, 4 ) ] ];
		yield 'the names of another file' => [ static fn ( array $pieces, array $other ): array => [ $other[0], ...array_slice( $pieces, 1 ) ] ];
		yield 'one bit changed' => [
			static function ( array $pieces ): array {
				$pieces[2][40] = $pieces[2][40] ^ "\x01";
				return $pieces;
			},
		];
		yield 'a file cut off inside a piece' => [ static fn ( array $pieces ): string => substr( implode( '', array_map( static fn ( string $piece ): string => pack( 'V', strlen( $piece ) ) . $piece, $pieces ) ), 0, -9 ) ];
		yield 'a file cut off inside a length' => [ static fn ( array $pieces ): string => implode( '', array_map( static fn ( string $piece ): string => pack( 'V', strlen( $piece ) ) . $piece, $pieces ) ) . "\x10\0" ];
		yield 'a length of nothing' => [ static fn ( array $pieces ): string => pack( 'V', 0 ) . implode( '', array_map( static fn ( string $piece ): string => pack( 'V', strlen( $piece ) ) . $piece, $pieces ) ) ];
		yield 'a length beyond any piece' => [ static fn ( array $pieces ): string => pack( 'V', 0xFFFFFFF0 ) . $pieces[0] ];
		yield 'an empty file' => [ static fn (): string => '' ];
		yield 'the format before this one: one sealed block' => [ static fn ( array $pieces ): string => $pieces[1] ];
	}

	/**
	 * @param \Closure(list<string>, list<string>): (list<string>|string) $change
	 */
	#[DataProvider( 'manipulations' )]
	public function test_a_changed_file_is_thrown_away_and_the_index_read_from_the_server( \Closure $change ): void {
		$this->index_file( 'a', 3, 30 );
		$this->index_file( 'b', 3, 30 );
		$cache    = new IndexCache( $this->directory );
		$expected = self::blobs( $cache->load( $this->repository ) );
		$pieces   = $this->sealed_pieces();
		self::assertGreaterThan( 4, count( $pieces ), 'Enough pieces to rearrange.' );
		unlink( $this->directory . '/index.bin' );
		$cache->load( $this->repository );
		$other = $this->sealed_pieces();

		$changed = $change( $pieces, $other );
		if ( is_string( $changed ) ) {
			file_put_contents( $this->directory . '/index.bin', $changed );
		} else {
			$this->write_pieces( $changed );
		}
		$this->backend->loads = [];
		$index                = ( new IndexCache( $this->directory ) )->load( $this->repository );

		self::assertSame( $expected, self::blobs( $index ) );
		self::assertSame( 2, $this->backend->loads['index'] ?? 0, 'Both index files were read again.' );
		$this->backend->loads = [];
		self::assertSame( $expected, self::blobs( ( new IndexCache( $this->directory ) )->load( $this->repository ) ) );
		self::assertArrayNotHasKey( 'index', $this->backend->loads, 'The cache was written anew and is used again.' );
	}

	public function test_a_file_of_another_repository_is_not_read(): void {
		$this->index_file( 'a', 2, 10 );
		$expected = self::blobs( ( new IndexCache( $this->directory ) )->load( $this->repository ) );
		$stranger = Repository::initialize( new CountingBackend(), 'another password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$foreign  = TempDir::create( 'foreign-cache' );
		try {
			$stranger->save_unpacked( ObjectType::Index, IndexFile::encode( [ hash( 'sha256', 'x' ) => [ new PackEntry( BlobType::Data, Id::of( 'x' ), 0, 40 ) ] ] ) );
			( new IndexCache( $foreign ) )->load( $stranger );
			copy( $foreign . '/index.bin', $this->directory . '/index.bin' );
		} finally {
			TempDir::remove( $foreign );
		}

		self::assertSame( $expected, self::blobs( ( new IndexCache( $this->directory ) )->load( $this->repository ) ), 'Sealed with another key, the file counts for nothing.' );
	}

	#[RunInSeparateProcess]
	public function test_a_truncated_large_piece_is_rebuilt_under_the_memory_limit(): void {
		// The limit of a small host, which the unit suite's process no longer has (tests/bootstrap-unit.php).
		self::assertNotFalse( ini_set( 'memory_limit', '128M' ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The test runs in a process of its own.
		$this->index_file( 'a', 2, 10 );
		$cache    = new IndexCache( $this->directory );
		$expected = self::blobs( $cache->load( $this->repository ) );
		$file     = $this->directory . '/index.bin';
		file_put_contents( $file, pack( 'V', 64 * 1048576 ) . 'short body' );
		$this->repository->limit_memory( new MemoryBudget( 128 * 1048576 ) );
		$this->backend->loads = [];

		self::assertSame( $expected, self::blobs( $cache->load( $this->repository ) ) );
		self::assertSame( 1, $this->backend->loads['index'] ?? 0, 'A truncated cache is rebuilt from the repository.' );
		$this->backend->loads = [];
		self::assertSame( $expected, self::blobs( $cache->load( $this->repository ) ) );
		self::assertArrayNotHasKey( 'index', $this->backend->loads, 'The repaired cache is reused on the next load.' );
	}

	/**
	 * Which length field of a cache file is damaged.
	 *
	 * @return array<string, array{int}> Number of the piece.
	 */
	public static function pieces_with_a_damaged_length(): array {
		return [
			'the piece of names'   => [ 0 ],
			'a piece of the index' => [ 2 ],
		];
	}

	#[RunInSeparateProcess]
	#[DataProvider( 'pieces_with_a_damaged_length' )]
	public function test_a_length_no_piece_can_have_is_damage_and_the_cache_is_rebuilt( int $damaged ): void {
		// The limit of a small host, which the unit suite's process no longer has (tests/bootstrap-unit.php).
		self::assertNotFalse( ini_set( 'memory_limit', '128M' ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The test runs in a process of its own.
		$this->index_file( 'a', 2, 10 );
		$cache    = new IndexCache( $this->directory );
		$expected = self::blobs( $cache->load( $this->repository ) );
		$pieces   = $this->sealed_pieces();
		self::assertGreaterThan( $damaged, count( $pieces ) );
		// Far above what a writer produces, below the hard maximum, and not beyond the end of
		// the file: only the length itself tells that the piece is not one.
		$length = 48 * 1048576;
		$before = implode( '', array_map( static fn ( string $piece ): string => pack( 'V', strlen( $piece ) ) . $piece, array_slice( $pieces, 0, $damaged ) ) );
		$file   = $this->directory . '/index.bin';
		$handle = fopen( $file, 'wb' );
		self::assertNotFalse( $handle );
		try {
			self::assertSame( strlen( $before ) + 4, fwrite( $handle, $before . pack( 'V', $length ) ) );
			self::assertTrue( ftruncate( $handle, strlen( $before ) + 4 + $length ) );
		} finally {
			fclose( $handle );
		}
		$this->repository->limit_memory( new MemoryBudget( 128 * 1048576 ) );
		$this->backend->loads = [];

		self::assertSame( $expected, self::blobs( $cache->load( $this->repository ) ), 'The memory budget is not asked about a piece that cannot exist.' );
		self::assertSame( 1, $this->backend->loads['index'] ?? 0, 'A damaged cache is rebuilt from the repository.' );
		$this->backend->loads = [];
		self::assertSame( $expected, self::blobs( $cache->load( $this->repository ) ) );
		self::assertArrayNotHasKey( 'index', $this->backend->loads, 'The repaired cache is reused on the next load.' );
	}

	#[RunInSeparateProcess]
	public function test_a_piece_of_names_longer_than_the_listed_names_is_damage_before_the_budget_is_asked(): void {
		$this->index_file( 'a', 2, 10 );
		$cache    = new IndexCache( $this->directory );
		$expected = self::blobs( $cache->load( $this->repository ) );
		// A length a piece of the index may have, and the longest of them. The piece of names
		// holds 32 bytes for each listed index file, so for it this length is damage.
		$length = Cipher::OVERHEAD + 16 + 4 + IndexSet::MAX_PIECE_BYTES;
		$file   = $this->directory . '/index.bin';
		$handle = fopen( $file, 'wb' );
		self::assertNotFalse( $handle );
		try {
			self::assertSame( 4, fwrite( $handle, pack( 'V', $length ) ) );
			self::assertTrue( ftruncate( $handle, 4 + $length ) );
		} finally {
			fclose( $handle );
		}
		// The budget would refuse a piece of this length: it wants four times the input free
		// besides the two megabytes it always keeps. So little room also keeps the index files
		// from being read again, which is the refusal expected here: the one that does not
		// name the damaged length as an input.
		gc_mem_caches();
		$this->repository->limit_memory( new MemoryBudget( memory_get_usage( true ) + 8 * 1048576 ) );
		try {
			$cache->load( $this->repository );
			self::fail( 'No index fits into this budget.' );
		} catch ( IndexTooLarge $error ) {
			self::assertArrayNotHasKey( 'input_bytes', $error->context(), 'The memory budget is not asked about names that no listed index file has.' );
		}
		$this->repository->limit_memory( new MemoryBudget( 128 * 1048576 ) );
		$this->backend->loads = [];

		self::assertSame( $expected, self::blobs( $cache->load( $this->repository ) ) );
		self::assertSame( 1, $this->backend->loads['index'] ?? 0, 'A damaged cache is rebuilt from the repository.' );
		$this->backend->loads = [];
		self::assertSame( $expected, self::blobs( $cache->load( $this->repository ) ) );
		self::assertArrayNotHasKey( 'index', $this->backend->loads, 'The repaired cache is reused on the next load.' );
	}

	#[RunInSeparateProcess]
	public function test_a_complete_large_piece_still_refuses_the_memory_budget_before_reading(): void {
		$this->index_file( 'a', 2, 10 );
		( new IndexCache( $this->directory ) )->load( $this->repository );
		$names = $this->sealed_pieces()[0];
		// The longest sealed piece of an exported index: its content, the mark and the number.
		$length = Cipher::OVERHEAD + 16 + 4 + IndexSet::MAX_PIECE_BYTES;
		$head   = pack( 'V', strlen( $names ) ) . $names . pack( 'V', $length );
		$file   = $this->directory . '/index.bin';
		$handle = fopen( $file, 'wb' );
		self::assertNotFalse( $handle );
		try {
			self::assertSame( strlen( $head ), fwrite( $handle, $head ) );
			self::assertTrue( ftruncate( $handle, strlen( $head ) + $length ) );
		} finally {
			fclose( $handle );
		}
		// Room to read the names, but not to open two megabytes: the budget wants four times
		// the input free besides the two megabytes it always keeps.
		gc_mem_caches();
		$this->repository->limit_memory( new MemoryBudget( memory_get_usage( true ) + 8 * 1048576 ) );
		try {
			( new IndexCache( $this->directory ) )->load( $this->repository );
			self::fail( 'A complete piece must pass the budget before it can be read or authenticated.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( $length, $error->context()['input_bytes'] );
			self::assertSame( strlen( $head ) + $length, filesize( $file ), 'A capacity refusal does not discard the cache.' );
		}
	}

	public function test_a_replacement_over_the_limit_keeps_the_smaller_cache(): void {
		$this->index_file( 'old', 2, 20 );
		( new IndexCache( $this->directory ) )->load( $this->repository );
		$file = $this->directory . '/index.bin';
		$old  = file_get_contents( $file );
		self::assertIsString( $old );
		$cache = new IndexCache( $this->directory, strlen( $old ) );
		$this->index_file( 'new', 2, 20 );
		self::assertSame( 80, $cache->load( $this->repository )->count() );
		self::assertFileExists( $file, 'Refusing a replacement must preserve the useful cache.' );
		self::assertSame( $old, file_get_contents( $file ) );
		self::assertSame( [ $file ], glob( $this->directory . '/*' ), 'No refused temporary file remains.' );
		$this->backend->loads = [];

		self::assertSame( 80, $cache->load( $this->repository )->count() );
		self::assertSame( 1, $this->backend->loads['index'] ?? 0, 'Only the new index file is downloaded again.' );
	}

	public function test_a_cache_beyond_its_limit_leaves_no_file_behind(): void {
		$this->index_file( 'a', 10, 300 );
		$limited = $this->directory . '/limited';

		$index = ( new IndexCache( $limited, 100000 ) )->load( $this->repository );

		self::assertSame( 3000, $index->count(), 'The index itself is complete.' );
		self::assertDirectoryDoesNotExist( $limited, 'Neither the file nor the temporary file it was written to is kept.' );

		( new IndexCache( $limited, 1000000 ) )->load( $this->repository );
		self::assertFileExists( $limited . '/index.bin' );
		self::assertLessThan( 1000000, filesize( $limited . '/index.bin' ) );
		self::assertGreaterThan( 100000, filesize( $limited . '/index.bin' ) );
	}

	public function test_an_index_beyond_the_limit_leaves_the_tree_cache_of_the_same_directory(): void {
		$this->index_file( 'a', 10, 300 );
		( new IndexCache( $this->directory, 1000000 ) )->load( $this->repository );
		self::assertGreaterThan( 100000, filesize( $this->directory . '/index.bin' ) );
		$plain = 'tree bytes';
		$tree  = $this->directory . '/trees/' . Id::of( $plain )->hex() . '.bin';
		( new TreeCache( $this->directory, 1000000 ) )->write( $this->repository, Id::of( $plain ), $plain );
		self::assertFileExists( $tree );

		// The first load finds an index file above the lowered limit, the second finds none.
		for ( $load = 0; $load < 2; ++$load ) {
			self::assertSame( 3000, ( new IndexCache( $this->directory, 100000 ) )->load( $this->repository )->count() );
			self::assertSame( [ $this->directory . '/trees' ], glob( $this->directory . '/*' ), 'Only the index file and its temporary file are removed.' );
			self::assertFileExists( $tree, 'A cached tree is not the index writer\'s to delete.' );
		}
	}

	public function test_an_index_beyond_the_limit_removes_the_temporary_files_of_ended_requests(): void {
		$this->index_file( 'a', 10, 300 );
		$limited = $this->directory . '/limited';
		mkdir( $limited, 0700 );
		$ended   = $limited . '/index.bin.0123abcd.tmp';
		$writing = $limited . '/index.bin.89abcdef.tmp';
		$other   = $limited . '/index.bin.backup.tmp';
		foreach ( [ $ended, $writing, $other ] as $file ) {
			file_put_contents( $file, 'sealed pieces' );
		}
		touch( $ended, time() - 90 );
		touch( $other, time() - 90 );
		touch( $writing, time() - 30 );

		self::assertSame( 3000, ( new IndexCache( $limited, 100000 ) )->load( $this->repository )->count() );
		self::assertSame( [ $writing, $other ], glob( $limited . '/*' ), 'Only a temporary index file older than a minute is a leftover.' );

		unlink( $other );
		touch( $writing, time() - 90 );
		( new IndexCache( $limited, 100000 ) )->load( $this->repository );
		self::assertDirectoryDoesNotExist( $limited, 'Without leftovers the directory of an index that is not kept is empty and goes.' );
	}

	public function test_an_unchanged_cache_removes_the_temporary_file_of_an_ended_request(): void {
		$this->index_file( 'a', 2, 3 );
		$cache = new IndexCache( $this->directory );
		$cache->load( $this->repository );
		$ended = $this->directory . '/index.bin.0123abcd.tmp';
		file_put_contents( $ended, 'sealed pieces' );
		touch( $ended, time() - 90 );

		$cache->load( $this->repository );
		self::assertSame( [ $this->directory . '/index.bin' ], glob( $this->directory . '/*' ), 'A load that writes nothing removes the leftover as well.' );
	}

	/**
	 * In a process of its own: what the tests before it left reserved would count against the
	 * suite's memory limit, and against the figures measured here.
	 */
	#[RunInSeparateProcess]
	public function test_reading_the_cache_needs_little_more_memory_than_the_index(): void {
		for ( $file = 0; $file < 10; $file++ ) {
			$this->index_file( 'file' . $file, 10, 1000 );
		}
		( new IndexCache( $this->directory ) )->load( $this->repository );
		$size = (int) filesize( $this->directory . '/index.bin' );

		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$index  = ( new IndexCache( $this->directory ) )->load( $this->repository );
		$peak   = memory_get_peak_usage() - $before;
		$held   = memory_get_usage() - $before;

		self::assertSame( 100000, $index->count() );
		self::assertGreaterThan( 4500000, $size );
		self::assertLessThan( $held + 6000000, $peak, 'A piece or two besides the index, not the file again.' );
		self::assertLessThan( 160, $peak / $index->count(), 'Before, reading took about 316 bytes per blob: the file three times and an index three times this size.' );
	}
}
