<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackReader;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where the writer closes a pack: at its size, and at its number of entries, which every reader
 * of the pack holds in memory at once (PackEntriesMemoryTest).
 */
final class BlobStoreTest extends TestCase {

	/** One entry of an uncompressed pack's header. */
	private const int ENTRY = 37;

	private InMemoryBackend $backend;

	private Repository $repository;

	protected function setUp(): void {
		$this->backend    = new InMemoryBackend();
		$this->repository = Repository::initialize( $this->backend, 'store password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
	}

	/**
	 * @return iterable<string, array{BlobType}>
	 */
	public static function types(): iterable {
		yield 'data blobs' => [ BlobType::Data ];
		yield 'tree blobs' => [ BlobType::Tree ];
	}

	#[DataProvider( 'types' )]
	public function test_a_pack_closes_at_two_thousand_entries_as_it_closes_at_its_size( BlobType $type ): void {
		$store = new BlobStore( $this->repository, new IndexSet() );
		// 2,000 entries: the bound that BlobStore::MAX_PACK_ENTRIES documents.
		for ( $blob = 1; $blob < 2000; ++$blob ) {
			$store->save( $type, 'blob ' . $blob );
		}
		self::assertSame( [], $this->entries(), 'One entry short of the bound, the pack stays open.' );

		$store->save( $type, 'blob 2000' );
		self::assertSame( [ 2000 ], $this->entries(), 'The pack is uploaded with its last entry, far below its size.' );
		self::assertSame( 2000, BlobStore::MAX_PACK_ENTRIES );

		$store->save( $type, 'the next blob' );
		self::assertSame( [ 2000 ], $this->entries(), 'The next blob opens a pack of its own.' );
		$store->flush();
		self::assertSame( [ 2000, 1 ], $this->entries() );
		self::assertSame( 2001, $store->unindexed_blob_count() );
	}

	public function test_a_pack_that_one_blob_brings_to_its_size_is_uploaded_with_it(): void {
		// The pack's size with one blob of ten bytes: the sealed blob, its header entry, and the
		// sealed header with its length.
		$size  = 10 + Cipher::OVERHEAD + self::ENTRY + Cipher::OVERHEAD + 4;
		$store = new BlobStore( $this->repository, new IndexSet(), $size );
		$store->save( BlobType::Data, str_repeat( 'a', 10 ) );
		self::assertSame( [ 1 ], $this->entries(), 'A pack that reached its size is uploaded at once.' );
		self::assertSame( [ $size ], array_values( $this->backend->list( ObjectType::Data ) ) );

		$store = new BlobStore( $this->repository, new IndexSet(), $size + 1 );
		$store->save( BlobType::Data, str_repeat( 'b', 10 ) );
		self::assertSame( [ 1 ], $this->entries(), 'A byte short of its size, the pack stays open.' );
	}

	/**
	 * The number of entries of every stored pack, as its header lists them, the largest first.
	 *
	 * @return list<int>
	 */
	private function entries(): array {
		$entries = [];
		foreach ( $this->backend->list( ObjectType::Data ) as $name => $size ) {
			$pack      = $this->backend->load( ObjectType::Data, (string) $name );
			$length    = PackReader::header_length( substr( $pack, -4 ), $size );
			$entries[] = count( PackReader::read_header( $this->repository->cipher(), substr( $pack, -4 - $length, $length ), $size ) );
		}
		rsort( $entries, SORT_NUMERIC );
		return $entries;
	}
}
