<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\NotFound;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Format\Pack\PackReader;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Tests\Support\GiveBacks;
use BackupsForRestic\Tests\Support\HookedBackend;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The numbers of a blob's index entry come from the repository (threat T-19): Repository::load_blob()
 * checks them against what the plugin reads before it asks the server for the blob.
 */
final class BlobLimitsTest extends TestCase {

	/**
	 * The ranges of packs that the server was asked for.
	 *
	 * @var \ArrayObject<int, array{int, int|null}>
	 */
	private \ArrayObject $asked;

	private Repository $repository;

	protected function setUp(): void {
		$this->asked = new \ArrayObject();
		$asked       = $this->asked;
		$backend     = new HookedBackend(
			new InMemoryBackend(),
			static function ( string $method, ?ObjectType $type, string $name = '', int $offset = 0, ?int $length = null ) use ( $asked ): void {
				if ( 'load' === $method && ObjectType::Data === $type ) {
					$asked->append( [ $offset, $length ] );
				}
			}
		);
		$this->repository = Repository::initialize( $backend, 'secret', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
	}

	/**
	 * An index that names one blob of the given lengths in a pack that the server does not have.
	 *
	 * @return array{IndexSet, Id}
	 */
	private static function index( BlobType $type, int $length, int $uncompressed ): array {
		$id    = Id::of( 'a blob of ' . $length . ' bytes' );
		$index = new IndexSet();
		$index->add_pack( Id::of( 'a pack' ), [ new PackEntry( $type, $id, 0, $length, $uncompressed ) ] );
		return [ $index, $id ];
	}

	/**
	 * Lengths beyond what the plugin reads: stored bytes beyond PackReader::max_length() of the
	 * type, and content beyond Compression::MAX_DECOMPRESSED_SIZE.
	 *
	 * @return iterable<string, array{BlobType, int, int}>
	 */
	public static function oversized(): iterable {
		yield 'a tree a byte beyond 128 MiB as stored' => [ BlobType::Tree, PackReader::MAX_TREE_LENGTH + 1, 0 ];
		yield 'a tree of 4 GiB as stored' => [ BlobType::Tree, 4294967295, 0 ];
		yield 'a tree that claims a byte beyond 128 MiB of content' => [ BlobType::Tree, 1048576, Compression::MAX_DECOMPRESSED_SIZE + 1 ];
		yield 'a tree that claims 4 GiB of content' => [ BlobType::Tree, 1048576, 4294967295 ];
		yield 'a data blob a byte beyond 64 MiB as stored' => [ BlobType::Data, PackReader::MAX_BLOB_LENGTH + 1, 0 ];
		yield 'a data blob that claims a byte beyond 128 MiB of content' => [ BlobType::Data, 4096, Compression::MAX_DECOMPRESSED_SIZE + 1 ];
	}

	/**
	 * A blob beyond the limits is refused with a code of its own and its ID, and nothing is asked
	 * for: neither the range of the pack, nor any memory for it.
	 */
	#[DataProvider( 'oversized' )]
	public function test_a_blob_larger_than_the_plugin_reads_is_refused_before_it_is_asked_for( BlobType $type, int $length, int $uncompressed ): void {
		[ $index, $id ] = self::index( $type, $length, $uncompressed );
		try {
			$this->repository->load_blob( $index, $type, $id );
			self::fail( 'The blob was read.' );
		} catch ( FormatException $refused ) {
			self::assertSame( 'The index names a blob larger than the plugin reads.', $refused->getMessage() );
			self::assertSame(
				[
					'code'                => 'blob_too_large',
					'blob'                => $id->hex(),
					'length'              => $length,
					'uncompressed_length' => $uncompressed,
				],
				$refused->context()
			);
		}
		self::assertCount( 0, $this->asked, 'Nothing was asked of the server.' );
	}

	/**
	 * At the limits the blob is asked for: here the pack is not on the server, which is another
	 * refusal, after the request.
	 *
	 * @return iterable<string, array{BlobType, int, int}>
	 */
	public static function at_the_limits(): iterable {
		yield 'a tree of 128 MiB as stored' => [ BlobType::Tree, PackReader::MAX_TREE_LENGTH, 0 ];
		yield 'a tree a byte beyond 64 MiB as stored, longer than a data blob may be' => [ BlobType::Tree, PackReader::MAX_BLOB_LENGTH + 1, 0 ];
		yield 'a tree that claims 128 MiB of content' => [ BlobType::Tree, 1048576, Compression::MAX_DECOMPRESSED_SIZE ];
		yield 'a data blob of 64 MiB as stored' => [ BlobType::Data, PackReader::MAX_BLOB_LENGTH, 0 ];
		yield 'the shortest sealed tree' => [ BlobType::Tree, Cipher::OVERHEAD, 0 ];
	}

	#[DataProvider( 'at_the_limits' )]
	public function test_a_blob_at_the_limits_is_asked_for( BlobType $type, int $length, int $uncompressed ): void {
		[ $index, $id ] = self::index( $type, $length, $uncompressed );
		try {
			$this->repository->load_blob( $index, $type, $id );
			self::fail( 'The pack is not on the server.' );
		} catch ( NotFound $missing ) {
			self::assertSame( 'The object does not exist on the server.', $missing->getMessage() );
		}
		self::assertSame( [ [ 0, $length ] ], $this->asked->getArrayCopy() );
	}

	/**
	 * A budget that leaves the given room (MemoryBudget::measure()) beside the memory reserved once
	 * PHP gave back what it keeps (GiveBacks::reserved()), whose asks to give back are counted.
	 */
	private static function budget( GiveBacks $gives, int $room ): MemoryBudget {
		return $gives->budget( GiveBacks::reserved() + MemoryBudget::MARGIN + $room );
	}

	/**
	 * Which blob type refuses with which code, and under which key of the context it names the blob.
	 *
	 * @return iterable<string, array{BlobType, string, string}>
	 */
	public static function kinds(): iterable {
		yield 'a tree' => [ BlobType::Tree, 'tree_memory', 'tree' ];
		yield 'a data blob' => [ BlobType::Data, 'restore_blob_memory', 'blob' ];
	}

	/**
	 * A blob whose download and opening do not fit into the room left is refused before it is
	 * asked for, after PHP gave back what it keeps, once: a tree as a folder listing that does not
	 * fit, with its ID, a data blob as a restore's data blobs are.
	 */
	#[DataProvider( 'kinds' )]
	public function test_a_blob_that_does_not_fit_into_the_memory_left_is_refused_before_it_is_asked_for( BlobType $type, string $code, string $key ): void {
		[ $index, $id ] = self::index( $type, 8388608, 0 );
		$gives          = new GiveBacks();
		$this->repository->limit_memory( self::budget( $gives, 4194304 ) );
		try {
			$this->repository->load_blob( $index, $type, $id );
			self::fail( 'The blob was read.' );
		} catch ( IndexTooLarge $refused ) {
			$context = $refused->context();
			self::assertSame( $code, $context['code'] ?? null );
			self::assertSame( $id->hex(), $context[ $key ] ?? null );
			self::assertSame( 'before_download', $context['moment'] ?? null );
			self::assertGreaterThanOrEqual( 3 * 8388608, $context['blob_bytes'] ?? 0, 'The download alone holds the bytes three times.' );
			self::assertLessThan( $context['blob_bytes'] ?? 0, $context['available'] ?? PHP_INT_MAX );
		}
		self::assertSame( 1, $gives->asked, 'PHP gave back what it keeps, once, before the refusal.' );
		self::assertCount( 0, $this->asked, 'Nothing was asked of the server.' );
	}

	/**
	 * Three copies of the download need more than opening a blob counts where the stored bytes go
	 * into blocks of their own; and the plain bound of a blob that plainly fits holds them.
	 */
	public function test_the_download_of_a_blob_is_counted_three_times_and_within_the_plain_bound(): void {
		foreach ( [ 1, 4096, 1048576, 2093000, 2097152, 8388608, PackReader::MAX_BLOB_LENGTH ] as $length ) {
			$entry = new PackEntry( BlobType::Tree, Id::of( 'a tree' ), 0, $length, 0 );
			self::assertGreaterThanOrEqual( 3 * $length, MemoryBudget::download( $length ), (string) $length );
			self::assertSame( max( MemoryBudget::download( $length ), MemoryBudget::blob( $entry ) ), MemoryBudget::loaded_blob( $entry ), (string) $length );
			$plain = new \ReflectionMethod( MemoryBudget::class, 'plain' );
			self::assertGreaterThanOrEqual( MemoryBudget::loaded_blob( $entry ), $plain->invoke( null, $entry ), (string) $length );
		}
		// Strings that go into blocks take runs of pages there: three of almost a block take three blocks.
		self::assertSame( 3 * MemoryBudget::BLOCK, MemoryBudget::download( 2093000 ) );
		self::assertSame( MemoryBudget::BLOCK, MemoryBudget::download( 4096 ) );
		self::assertSame( 3 * MemoryBudget::own( 8388608 + MemoryBudget::BLOCK_PAGE ), MemoryBudget::download( 8388608 ) );
	}

	/**
	 * A tree that fits is read, with the budget asked and nothing given back; one that fits only
	 * once PHP gave back is read as well.
	 */
	public function test_a_tree_that_fits_into_the_memory_left_is_read(): void {
		$nodes = [];
		for ( $number = 0; $number < 2000; ++$number ) {
			$nodes[] = new Node( sprintf( 'image-%06d-1024x768-scaled.jpg', $number ), NodeType::File, 0644, '2026-01-01T00:00:00Z', size: 12, content: [ Id::of( (string) $number ) ] );
		}
		$tree  = TreeCodec::encode( $nodes );
		$store = new BlobStore( $this->repository, new IndexSet() );
		$id    = $store->save( BlobType::Tree, $tree );
		$store->flush();
		$store->write_index();
		$index = $this->repository->load_index();
		$gives = new GiveBacks();
		$this->repository->limit_memory( self::budget( $gives, 64 * 1048576 ) );
		self::assertSame( $tree, $this->repository->load_blob( $index, BlobType::Tree, $id ) );
		self::assertSame( 0, $gives->asked );
		self::assertCount( 2000, $this->repository->load_tree( $index, $id ) );
	}
}
