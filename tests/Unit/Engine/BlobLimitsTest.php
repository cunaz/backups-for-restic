<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\NotFound;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Format\Pack\PackReader;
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
		$this->asked      = new \ArrayObject();
		$asked            = $this->asked;
		$backend          = new HookedBackend(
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
	 * Lengths beyond what the plugin reads: stored bytes beyond PackReader::MAX_BLOB_LENGTH, and
	 * content beyond Compression::MAX_DECOMPRESSED_SIZE.
	 *
	 * @return iterable<string, array{BlobType, int, int}>
	 */
	public static function oversized(): iterable {
		yield 'a tree a byte beyond 64 MiB as stored' => [ BlobType::Tree, PackReader::MAX_BLOB_LENGTH + 1, 0 ];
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
		yield 'a tree of 64 MiB as stored' => [ BlobType::Tree, PackReader::MAX_BLOB_LENGTH, 0 ];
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
}
