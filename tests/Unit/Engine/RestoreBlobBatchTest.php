<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\RangeFile;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Engine\Restore\BlobBatch;
use BackupsForRestic\Exception\AuthenticationFailed;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\InsufficientDecodingMemory;
use BackupsForRestic\Exception\UnsupportedRepository;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Chunker\RabinChunker;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackWriter;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Tests\Support\CountingBackend;
use BackupsForRestic\Tests\Support\GiveBacks;
use BackupsForRestic\Tests\Support\HookedBackend;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class RestoreBlobBatchTest extends TestCase {

	private const int MIB = 1048576;

	private InMemoryBackend $backend;
	private CountingBackend $counted;
	private Repository $repository;
	private IndexSet $index;
	private string $work;
	private RangeFile $file;

	protected function setUp(): void {
		$this->backend    = new InMemoryBackend();
		$this->counted    = new CountingBackend( $this->backend );
		$this->repository = Repository::initialize( $this->counted, 'test password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$this->index      = new IndexSet();
		$this->work       = TempDir::create( 'blob-batch' );
		$this->file       = new RangeFile( $this->work . '/pack-range' );
	}

	protected function tearDown(): void {
		// PHPUnit keeps each test object to the end of the run; its packs go with the test.
		$this->file->remove();
		TempDir::remove( $this->work );
		unset( $this->backend, $this->counted, $this->repository, $this->index, $this->file );
	}

	/** @param list<string> $values @return list<Id> */
	private function pack( array $values ): array {
		$writer = new PackWriter( $this->repository->cipher() );
		$ids    = [];
		foreach ( $values as $value ) {
			$id    = Id::of( $value );
			$ids[] = $id;
			$writer->add( BlobType::Data, $id, $value );
		}
		$pack = $writer->finish();
		$this->backend->save( ObjectType::Data, $pack->id->hex(), $pack->bytes );
		$this->index->add_pack( $pack->id, $pack->entries );
		return $ids;
	}

	/**
	 * Stores blobs compressed, back to back in one pack, as restic stores them in format 2.
	 *
	 * @param list<string> $values Contents.
	 * @return list<Id>
	 */
	private function compressed_pack( array $values ): array {
		$body    = '';
		$entries = [];
		foreach ( $values as $value ) {
			$sealed    = $this->repository->cipher()->seal( zstd_compress( $value, 3 ) );
			$entries[] = new PackEntry( BlobType::Data, Id::of( $value ), strlen( $body ), strlen( $sealed ), strlen( $value ) );
			$body     .= $sealed;
		}
		$pack = Id::of( $body );
		$this->backend->save( ObjectType::Data, $pack->hex(), $body );
		$this->index->add_pack( $pack, $entries );
		return array_map( static fn ( PackEntry $entry ): Id => $entry->id, $entries );
	}

	/**
	 * The index entries of blobs.
	 *
	 * @param list<Id> $ids Blob IDs.
	 * @return list<PackEntry>
	 */
	private function entries( array $ids ): array {
		return array_map(
			function ( Id $id ): PackEntry {
				$location = $this->index->find( $id, BlobType::Data );
				self::assertNotNull( $location );
				return $location->entry;
			},
			$ids
		);
	}

	/**
	 * Gives the repository a budget that leaves exactly the given bytes for reading blobs:
	 * MemoryBudget::measure() sees the memory reserved now, and keeps its margin beside them.
	 */
	private function leave( int $bytes ): void {
		do {
			gc_mem_caches();
			$reserved = memory_get_usage( true );
			$this->repository->limit_memory( new MemoryBudget( $reserved + $bytes + MemoryBudget::MARGIN ) );
			gc_mem_caches();
		} while ( memory_get_usage( true ) !== $reserved );
	}

	/**
	 * Reads the blobs once with a budget of room enough, so that the code of a read is compiled,
	 * which with opcache off takes memory, before a test shapes PHP's heap and measures it.
	 *
	 * @param list<Id> $ids The file's ordered content IDs.
	 */
	private function warm_up( array $ids ): void {
		$this->leave( 64 * self::MIB );
		$this->read_digests( $ids, 0 );
		$this->repository->limit_memory( null );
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
	 * Reads one group as RestoreRun does and collects what the writer is handed.
	 *
	 * @param list<Id> $content The file's ordered content IDs.
	 * @return array<int, string> Blob ordinal to authenticated bytes.
	 */
	private function read( array $content, int $first ): array {
		$read = [];
		BlobBatch::read(
			$this->repository,
			$this->index,
			$content,
			$first,
			static function ( int $number, string $plain ) use ( &$read ): void {
				$read[ $number ] = $plain;
			},
			$this->file
		);
		return $read;
	}

	/**
	 * Reads one group as RestoreRun does, with a writer that keeps no reference to what it is
	 * handed, as BlobBatch::read() requires, and gives the SHA-256 of each blob.
	 *
	 * @param list<Id> $content The file's ordered content IDs.
	 * @return array<int, string> Blob ordinal to the SHA-256 of its authenticated bytes.
	 */
	private function read_digests( array $content, int $first ): array {
		$read = [];
		BlobBatch::read(
			$this->repository,
			$this->index,
			$content,
			$first,
			static function ( int $number, string $plain ) use ( &$read ): void {
				$read[ $number ] = hash( 'sha256', $plain );
			},
			$this->file
		);
		return $read;
	}

	/**
	 * The SHA-256 of each value, by the same keys.
	 *
	 * @param array<int, string> $values Values.
	 * @return array<int, string>
	 */
	private static function digests( array $values ): array {
		return array_map( static fn ( string $value ): string => hash( 'sha256', $value ), $values );
	}

	public function test_adjacent_blobs_use_one_request_and_keep_file_order(): void {
		$values = [ 'first', 'second', 'third' ];
		$ids    = $this->pack( $values );
		self::assertSame( $values, $this->read( $ids, 0 ) );
		self::assertSame( 1, $this->counted->loads['data'] );
	}

	public function test_repeated_or_nonadjacent_blobs_stop_the_group_without_reordering(): void {
		$ids = $this->pack( [ 'first', 'middle', 'last' ] );
		self::assertSame( [ 'first' ], $this->read( [ $ids[0], $ids[0], $ids[2] ], 0 ) );
		self::assertSame( [ 1 => 'first' ], $this->read( [ $ids[0], $ids[0], $ids[2] ], 1 ) );
		self::assertSame( 2, $this->counted->loads['data'] );
	}

	public function test_a_blob_of_another_pack_between_two_adjacent_ones_ends_the_group(): void {
		$ids     = $this->pack( [ 'first', 'second' ] );
		$other   = $this->pack( [ 'elsewhere' ] );
		$content = [ $ids[0], $other[0], $ids[1] ];
		// The second blob follows the first in its pack, but not in the file.
		self::assertSame( [ 'first' ], $this->read( $content, 0 ) );
		self::assertSame( [ 1 => 'elsewhere' ], $this->read( $content, 1 ) );
		self::assertSame( [ 2 => 'second' ], $this->read( $content, 2 ) );
	}

	public function test_cross_pack_groups_resume_at_the_next_blob(): void {
		$first = $this->pack( [ 'first' ] );
		$next  = $this->pack( [ 'second', 'third' ] );
		$ids   = [ ...$first, ...$next ];
		self::assertSame( [ 'first' ], $this->read( $ids, 0 ) );
		self::assertSame(
			[
				1 => 'second',
				2 => 'third',
			],
			$this->read( $ids, 1 )
		);
		self::assertSame( 2, $this->counted->loads['data'] );
	}

	public function test_every_group_member_authenticates_before_it_is_written(): void {
		$ids      = $this->pack( [ 'first', 'second' ] );
		$location = $this->index->find( $ids[1], BlobType::Data );
		self::assertNotNull( $location );
		$pack   = $location->pack->hex();
		$offset = $location->entry->offset + 20;
		$this->backend->objects['data'][ $pack ][ $offset ] = chr( ord( $this->backend->objects['data'][ $pack ][ $offset ] ) ^ 1 );
		$written = [];
		try {
			BlobBatch::read(
				$this->repository,
				$this->index,
				$ids,
				0,
				static function ( int $number, string $plain ) use ( &$written ): void {
					$written[ $number ] = $plain;
				},
				$this->file
			);
			self::fail( 'The second blob does not authenticate.' );
		} catch ( AuthenticationFailed ) {
			self::assertSame( [ 'first' ], $written, 'The first blob was written, the second one not.' );
		}
	}

	public function test_an_absent_blob_is_not_treated_as_an_empty_file(): void {
		$this->expectException( FormatException::class );
		$this->read( [ Id::of( 'absent' ) ], 0 );
	}

	public function test_tiny_blobs_still_yield_after_the_group_work_limit(): void {
		$values = [];
		for ( $i = 0; $i < BlobBatch::MAX_BLOBS + 1; ++$i ) {
			$values[] = 'blob-' . $i;
		}
		$ids   = $this->pack( $values );
		$first = $this->read( $ids, 0 );
		self::assertSame( array_slice( $values, 0, BlobBatch::MAX_BLOBS ), $first );
		self::assertSame( [ BlobBatch::MAX_BLOBS => 'blob-' . BlobBatch::MAX_BLOBS ], $this->read( $ids, BlobBatch::MAX_BLOBS ) );
		self::assertSame( 2, $this->counted->loads['data'] );
	}

	public function test_oversized_blob_metadata_is_refused_before_a_download(): void {
		$id = Id::of( 'oversized' );
		$this->index->add_pack( Id::of( 'pack' ), [ new PackEntry( BlobType::Data, $id, 0, RabinChunker::MAX_SIZE + Cipher::OVERHEAD + 1 ) ] );
		try {
			$this->read( [ $id ], 0 );
			self::fail( 'An oversized data blob cannot consume remote bytes or memory.' );
		} catch ( FormatException ) {
			self::assertSame( 0, $this->counted->loads['data'] ?? 0 );
		}
	}

	public function test_memory_does_not_cut_a_group_that_the_transfer_allows(): void {
		$values  = [ random_bytes( 3 * self::MIB ), random_bytes( 3 * self::MIB ), random_bytes( self::MIB ) ];
		$ids     = $this->pack( $values );
		$entries = $this->entries( $ids );
		// The range goes into the private file, not into memory: with room for the largest blob
		// alone, the group is the whole range in one request, and every blob is opened.
		$largest = max( array_map( static fn ( PackEntry $entry ): int => MemoryBudget::blob( $entry ), $entries ) );
		self::assertSame( MemoryBudget::blob( $entries[0] ), $largest );
		$this->leave( $largest );
		self::assertSame( self::digests( $values ), $this->read_digests( $ids, 0 ) );
		self::assertSame( 1, $this->counted->loads['data'], 'One request for the three blobs.' );
	}

	public function test_a_later_blob_that_does_not_fit_ends_the_group_before_it(): void {
		$values  = [ random_bytes( 600000 ), random_bytes( 3 * self::MIB ) ];
		$ids     = $this->pack( $values );
		$entries = $this->entries( $ids );
		$first   = MemoryBudget::blob( $entries[0] );
		self::assertGreaterThan( $first, MemoryBudget::blob( $entries[1] ) );
		$this->leave( $first );
		self::assertSame( self::digests( [ $values[0] ] ), $this->read_digests( $ids, 0 ), 'The group ends before the blob that does not fit.' );
		try {
			$this->read_digests( $ids, 1 );
			self::fail( 'As the first blob of the next group, it is refused.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'restore_blob_memory', $error->context()['code'] );
		}
		self::assertSame( 1, $this->counted->loads['data'], 'Nothing was downloaded for the blob that does not fit.' );
	}

	public function test_a_first_blob_that_does_not_fit_the_memory_left_is_refused_before_a_download(): void {
		$values  = [ random_bytes( 600000 ), random_bytes( 3 * self::MIB ) ];
		$ids     = $this->pack( $values );
		$entries = $this->entries( $ids );
		// A blob of 600,000 bytes: its stored bytes, ciphertext, Poly1305's pages and plaintext go
		// into one new block. The next blob, of 3 MiB, has memory of its own and does not fit.
		$alone = MemoryBudget::blob( $entries[0] );
		self::assertSame( MemoryBudget::BLOCK, $alone );

		$this->leave( $alone );
		self::assertSame( self::digests( [ $values[0] ] ), $this->read_digests( $ids, 0 ), 'With exactly its need left, the blob is read by itself.' );
		self::assertSame( 1, $this->counted->loads['data'] );
		$this->leave( $alone - 1 );
		$written = [];
		try {
			BlobBatch::read(
				$this->repository,
				$this->index,
				$ids,
				0,
				static function ( int $number ) use ( &$written ): void {
					$written[] = $number;
				},
				$this->file
			);
			self::fail( 'One byte less than the blob needs is not enough.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'The next blob of the restore does not fit beside the memory already in use.', $error->getMessage() );
			self::assertSame( 'restore_blob_memory', $error->context()['code'] );
			self::assertSame( $alone, $error->context()['blob_bytes'] );
			self::assertSame( $alone - 1, $error->context()['available'] );
			self::assertSame( $this->repository->memory()?->limit, $error->context()['memory_limit'] );
			self::assertSame( 'before_download', $error->context()['moment'], 'Refused at the plan, before the download.' );
		}
		self::assertSame( [], $written );
		self::assertSame( 1, $this->counted->loads['data'], 'Nothing more was downloaded.' );
	}

	/**
	 * Groups of blobs of 3 MiB, and the MiB that other code keeps while the group arrives.
	 *
	 * @return iterable<string, array{int, int}>
	 */
	public static function kept_while_a_group_arrives(): iterable {
		yield 'one blob' => [ 1, 4 ];
		yield 'two blobs' => [ 2, 4 ];
		yield 'three blobs' => [ 3, 10 ];
	}

	/**
	 * Memory that other code keeps while a group arrives, as a plugin that keeps the HTTP API's
	 * answers would, is noticed before a blob is opened: each blob is counted against the memory
	 * left right before it is opened, and the restore refuses it instead of running into PHP's
	 * limit. The blobs and the memory kept have memory of their own, so what is left is counted
	 * exactly.
	 */
	#[DataProvider( 'kept_while_a_group_arrives' )]
	public function test_memory_that_other_code_keeps_while_a_group_arrives_is_refused_before_a_blob_is_opened( int $blobs, int $mib ): void {
		$values     = array_map( static fn (): string => random_bytes( 3 * self::MIB ), range( 1, $blobs ) );
		$ids        = $this->pack( $values );
		$need       = MemoryBudget::blob( $this->entries( $ids )[0] );
		$kept       = [];
		$repository = Repository::open(
			new HookedBackend(
				$this->backend,
				static function ( string $method, ?ObjectType $type ) use ( &$kept, $mib ): void {
					if ( 'load' === $method && ObjectType::Data === $type ) {
						$kept[] = str_repeat( 'k', $mib * self::MIB );
					}
				}
			),
			$this->repository->master_key(),
			new SystemRandom()
		);
		gc_mem_caches();
		$repository->limit_memory( new MemoryBudget( memory_get_usage( true ) + $need + MemoryBudget::MARGIN ) );
		$written = [];
		try {
			BlobBatch::read(
				$repository,
				$this->index,
				$ids,
				0,
				static function ( int $number ) use ( &$written ): void {
					$written[] = $number;
				},
				$this->file
			);
			self::fail( 'Opening the first blob no longer fits beside what other code kept.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'restore_blob_memory', $error->context()['code'] );
			self::assertSame( [ 'memory_limit', 'available', 'blob_bytes', 'moment', 'code' ], array_keys( $error->context() ) );
			self::assertSame( 'after_download', $error->context()['moment'], 'Refused once the group had arrived.' );
		}
		self::assertSame( [], $written, 'No blob was opened.' );
		self::assertCount( 1, $kept, 'The group was downloaded in one range.' );
	}

	/**
	 * Memory that other code took while the group arrived, and that PHP gives back when it is
	 * asked: the blob is counted again before it is opened, it no longer fits, PHP is asked to
	 * give back, and then it fits and is opened. What was taken has memory of its own, so that
	 * giving it back shows in what PHP has reserved.
	 */
	public function test_memory_that_php_gives_back_once_the_group_has_arrived_does_not_end_the_restore(): void {
		$values     = [ random_bytes( 3 * self::MIB ) ];
		$ids        = $this->pack( $values );
		$need       = MemoryBudget::blob( $this->entries( $ids )[0] );
		$taken      = null;
		$asked      = 0;
		$repository = Repository::open(
			new HookedBackend(
				$this->backend,
				static function ( string $method, ?ObjectType $type ) use ( &$taken ): void {
					if ( 'load' === $method && ObjectType::Data === $type ) {
						$taken = str_repeat( 't', 8 * self::MIB );
					}
				}
			),
			$this->repository->master_key(),
			new SystemRandom()
		);
		gc_mem_caches();
		$repository->limit_memory(
			new MemoryBudget(
				memory_get_usage( true ) + $need + MemoryBudget::MARGIN + 4 * self::MIB,
				static function () use ( &$taken, &$asked ): void {
					++$asked;
					$taken = null;
				}
			)
		);
		$written = [];
		BlobBatch::read(
			$repository,
			$this->index,
			$ids,
			0,
			static function ( int $number, string $plain ) use ( &$written ): void {
				$written[ $number ] = hash( 'sha256', $plain );
			},
			$this->file
		);
		self::assertSame( [ hash( 'sha256', $values[0] ) ], $written );
		self::assertSame( 1, $asked, 'PHP was asked once, after the group had arrived.' );
		self::assertNull( $taken );
	}

	/**
	 * As above, with the room that PHP's giving back leaves equal to the blob's count to the byte:
	 * a blob that fits by zero bytes is opened, once the group has arrived as at the plan.
	 */
	public function test_a_blob_that_fits_by_zero_bytes_once_php_gave_back_after_the_download_is_opened(): void {
		$values     = [ random_bytes( 3 * self::MIB ) ];
		$ids        = $this->pack( $values );
		$need       = MemoryBudget::blob( $this->entries( $ids )[0] );
		$taken      = null;
		$asked      = 0;
		$repository = Repository::open(
			new HookedBackend(
				$this->backend,
				static function ( string $method, ?ObjectType $type ) use ( &$taken ): void {
					if ( 'load' === $method && ObjectType::Data === $type ) {
						$taken = str_repeat( 't', 8 * self::MIB );
					}
				}
			),
			$this->repository->master_key(),
			new SystemRandom()
		);
		gc_mem_caches();
		$repository->limit_memory(
			new MemoryBudget(
				memory_get_usage( true ) + $need + MemoryBudget::MARGIN,
				static function () use ( &$taken, &$asked ): void {
					++$asked;
					$taken = null;
				}
			)
		);
		$written = [];
		BlobBatch::read(
			$repository,
			$this->index,
			$ids,
			0,
			static function ( int $number, string $plain ) use ( &$written ): void {
				$written[ $number ] = hash( 'sha256', $plain );
			},
			$this->file
		);
		self::assertSame( [ hash( 'sha256', $values[0] ) ], $written );
		self::assertSame( 1, $asked, 'PHP was asked once, after the group had arrived.' );
		self::assertNull( $taken );
	}

	/**
	 * While a group is planned, PHP is asked to give back at most once: here it gives back what
	 * other code had kept, and the first blob fits; the second, larger one does not fit even
	 * then and ends the group without asking again. The next group begins with it, and asks.
	 */
	public function test_php_is_asked_to_give_back_at_most_once_while_a_group_is_planned(): void {
		$values  = [ random_bytes( 3 * self::MIB ), random_bytes( 6 * self::MIB ) ];
		$ids     = $this->pack( $values );
		$entries = $this->entries( $ids );
		$need    = MemoryBudget::blob( $entries[0] );
		self::assertGreaterThan( $need + 4 * self::MIB, MemoryBudget::blob( $entries[1] ) );
		$kept  = str_repeat( 'k', 8 * self::MIB );
		$asked = 0;
		gc_mem_caches();
		$this->repository->limit_memory(
			new MemoryBudget(
				memory_get_usage( true ) - 8 * self::MIB + $need + MemoryBudget::MARGIN + 4 * self::MIB,
				static function () use ( &$kept, &$asked ): void {
					++$asked;
					$kept = null;
				}
			)
		);
		$written = [];
		BlobBatch::read(
			$this->repository,
			$this->index,
			$ids,
			0,
			static function ( int $number ) use ( &$written ): void {
				$written[] = $number;
			},
			$this->file
		);
		self::assertSame( [ 0 ], $written, 'The second blob ended the group.' );
		self::assertSame( 1, $asked, 'Asked once, for the first blob.' );
		self::assertNull( $kept );
		try {
			BlobBatch::read(
				$this->repository,
				$this->index,
				$ids,
				1,
				static function (): void {
				},
				$this->file
			);
			self::fail( 'The second blob does not fit.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'restore_blob_memory', $error->context()['code'] );
		}
		self::assertSame( 2, $asked, 'The next group asked again, for its first blob.' );
	}

	/**
	 * A frame without a declared size and with a window of 64 MiB, as a streaming encoder may
	 * write it: the decoder counts four times its window (Format\Compression), which the budget
	 * does not count for a blob of 1000 bytes and PHP's limit does not leave. That is a limit of
	 * the host, not damage, and the restore says so.
	 */
	public function test_a_blob_that_the_decoder_finds_too_large_for_the_memory_left_is_refused_as_restore_blob_memory(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$content = random_bytes( 1000 );
		$sealed  = $this->repository->cipher()->seal( "\x28\xb5\x2f\xfd\x00\x80" . substr( pack( 'V', strlen( $content ) << 3 | 1 ), 0, 3 ) . $content );
		$entry   = new PackEntry( BlobType::Data, Id::of( $content ), 0, strlen( $sealed ), strlen( $content ) );
		$pack    = Id::of( $sealed );
		$this->backend->save( ObjectType::Data, $pack->hex(), $sealed );
		$this->index->add_pack( $pack, [ $entry ] );
		$limit = (string) ini_get( 'memory_limit' );
		try {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The decoder reads PHP's own limit; this test without WordPress sets it as a host would.
			self::assertNotFalse( ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 64 * self::MIB ) ) );
			$this->leave( 16 * self::MIB );
			$this->read( [ $entry->id ], 0 );
			self::fail( 'The decoder refuses the frame.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'The next blob of the restore does not fit beside the memory already in use.', $error->getMessage() );
			self::assertSame( [ 'blob_bytes', 'moment', 'code' ], array_keys( $error->context() ) );
			self::assertSame( MemoryBudget::blob( $entry ), $error->context()['blob_bytes'], 'What opening the blob takes.' );
			self::assertSame( 'decoding', $error->context()['moment'], 'The decoder refused.' );
			self::assertSame( 'restore_blob_memory', $error->context()['code'] );
			self::assertInstanceOf( InsufficientDecodingMemory::class, $error->getPrevious() );
		} finally {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restores the limit of the test run.
			ini_set( 'memory_limit', $limit );
		}
		self::assertSame( 1, $this->counted->loads['data'], 'The decoder measures once the blob is downloaded.' );
	}

	/**
	 * A blob of two frames, which restic does not write: the first declares its size, the second
	 * does not and has a window of 64 MiB. The count before the download is that of a blob as
	 * restic writes it, one frame that declares its size, and fits; the decoder's own guard
	 * decides for the second frame once the group is there, and refuses it: restore_blob_memory
	 * with the decoder's refusal as its cause, not damage.
	 */
	public function test_a_blob_of_two_frames_whose_second_does_not_fit_is_refused_by_the_decoder_as_restore_blob_memory(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$first   = random_bytes( 1000 );
		$second  = random_bytes( 1000 );
		$sealed  = $this->repository->cipher()->seal( (string) zstd_compress( $first, 3 ) . "\x28\xb5\x2f\xfd\x00\x80" . substr( pack( 'V', strlen( $second ) << 3 | 1 ), 0, 3 ) . $second );
		$entry   = new PackEntry( BlobType::Data, Id::of( $first . $second ), 0, strlen( $sealed ), 2000 );
		$pack    = Id::of( $sealed );
		$counted = MemoryBudget::blob( $entry );
		$this->backend->save( ObjectType::Data, $pack->hex(), $sealed );
		$this->index->add_pack( $pack, [ $entry ] );
		$limit = (string) ini_get( 'memory_limit' );
		try {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The decoder reads PHP's own limit; this test without WordPress sets it as a host would.
			self::assertNotFalse( ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 64 * self::MIB ) ) );
			$this->leave( 16 * self::MIB );
			self::assertLessThan( 16 * self::MIB - MemoryBudget::MARGIN, $counted, 'The count of one frame that declares its size fits.' );
			$this->read( [ $entry->id ], 0 );
			self::fail( 'The decoder refuses the second frame.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'restore_blob_memory', $error->context()['code'] );
			self::assertSame( 'decoding', $error->context()['moment'], 'The decoder refused, once the group was there.' );
			self::assertInstanceOf( InsufficientDecodingMemory::class, $error->getPrevious() );
		} finally {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restores the limit of the test run.
			ini_set( 'memory_limit', $limit );
		}
		self::assertSame( 1, $this->counted->loads['data'], 'The group was downloaded once.' );
	}

	/**
	 * The frame of the test above in a restore without a budget: the decoder's refusal is still
	 * restore_blob_memory, and it says that nothing was counted for the blob.
	 */
	public function test_without_a_budget_the_decoders_refusal_says_that_nothing_was_counted(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$content = random_bytes( 1000 );
		$sealed  = $this->repository->cipher()->seal( "\x28\xb5\x2f\xfd\x00\x80" . substr( pack( 'V', strlen( $content ) << 3 | 1 ), 0, 3 ) . $content );
		$entry   = new PackEntry( BlobType::Data, Id::of( $content ), 0, strlen( $sealed ), strlen( $content ) );
		$pack    = Id::of( $sealed );
		$this->backend->save( ObjectType::Data, $pack->hex(), $sealed );
		$this->index->add_pack( $pack, [ $entry ] );
		self::assertNull( $this->repository->memory() );
		$limit = (string) ini_get( 'memory_limit' );
		try {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The decoder reads PHP's own limit; this test without WordPress sets it as a host would.
			self::assertNotFalse( ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 64 * self::MIB ) ) );
			$this->read( [ $entry->id ], 0 );
			self::fail( 'The decoder refuses the frame.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame(
				[
					'blob_bytes' => 0,
					'moment'     => 'decoding',
					'code'       => 'restore_blob_memory',
				],
				$error->context()
			);
			self::assertInstanceOf( InsufficientDecodingMemory::class, $error->getPrevious() );
		} finally {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restores the limit of the test run.
			ini_set( 'memory_limit', $limit );
		}
	}

	/**
	 * The decoder refuses the second blob of a group, a frame as in the test above, after the raw
	 * blob of 3 MiB before it: that blob was written, and the refusal says what the second takes.
	 */
	public function test_the_decoders_refusal_of_a_later_blob_of_a_group_comes_after_the_blobs_before_it(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$raw     = random_bytes( 3 * self::MIB );
		$content = random_bytes( 1000 );
		$sealed  = [ $this->repository->cipher()->seal( $raw ), $this->repository->cipher()->seal( "\x28\xb5\x2f\xfd\x00\x80" . substr( pack( 'V', strlen( $content ) << 3 | 1 ), 0, 3 ) . $content ) ];
		$entries = [
			new PackEntry( BlobType::Data, Id::of( $raw ), 0, strlen( $sealed[0] ) ),
			new PackEntry( BlobType::Data, Id::of( $content ), strlen( $sealed[0] ), strlen( $sealed[1] ), strlen( $content ) ),
		];
		$pack    = Id::of( $sealed[0] . $sealed[1] );
		$this->backend->save( ObjectType::Data, $pack->hex(), $sealed[0] . $sealed[1] );
		$this->index->add_pack( $pack, $entries );
		$limit   = (string) ini_get( 'memory_limit' );
		$written = [];
		try {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The decoder reads PHP's own limit; this test without WordPress sets it as a host would.
			self::assertNotFalse( ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 64 * self::MIB ) ) );
			$this->leave( 16 * self::MIB );
			BlobBatch::read(
				$this->repository,
				$this->index,
				[ $entries[0]->id, $entries[1]->id ],
				0,
				static function ( int $number ) use ( &$written ): void {
					$written[] = $number;
				},
				$this->file
			);
			self::fail( 'The decoder refuses the frame.' );
		} catch ( IndexTooLarge $error ) {
			self::assertSame( 'restore_blob_memory', $error->context()['code'] );
			self::assertSame( MemoryBudget::blob( $entries[1] ), $error->context()['blob_bytes'] );
			self::assertSame( 'decoding', $error->context()['moment'] );
			self::assertInstanceOf( InsufficientDecodingMemory::class, $error->getPrevious() );
		} finally {
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restores the limit of the test run.
			ini_set( 'memory_limit', $limit );
		}
		self::assertSame( [ 0 ], $written, 'The blob before was written.' );
		self::assertSame( 1, $this->counted->loads['data'], 'Both were one group.' );
	}

	public function test_without_zstd_a_compressed_blob_is_refused_as_such_before_its_decoding_is_counted(): void {
		if ( Compression::available() ) {
			self::markTestSkipped( 'The zstd extension is installed.' );
		}
		$entry = new PackEntry( BlobType::Data, Id::of( 'compressed' ), 0, 1000, 4000 );
		$this->index->add_pack( Id::of( 'pack' ), [ $entry ] );
		$this->leave( 0 );
		try {
			$this->read( [ $entry->id ], 0 );
			self::fail( 'PHP cannot decode the blob.' );
		} catch ( UnsupportedRepository $error ) {
			self::assertSame( 'repository_unsupported_version', JobError::from_throwable( $error )->code, 'Not a lack of memory.' );
		}
		self::assertSame( 0, $this->counted->loads['data'] ?? 0 );
	}

	/**
	 * PHP is asked to give back what it keeps for reuse only when a blob would not fit otherwise:
	 * that costs time in a heap of many small strings. What it keeps here are the blocks of small
	 * strings that were made and let go, in a process of its own, whose blocks they must take;
	 * the code of the read runs once before. The asks are counted where the budget makes them.
	 */
	#[RunInSeparateProcess]
	public function test_php_gives_back_what_it_keeps_only_when_a_blob_would_not_fit_otherwise(): void {
		$values = [ random_bytes( 3 * self::MIB ), random_bytes( 3 * self::MIB ) ];
		$ids    = $this->pack( $values );
		$need   = MemoryBudget::blob( $this->entries( $ids )[0] );
		$churn  = static function (): void {
			$small = [];
			for ( $i = 0; $i < 100000; ++$i ) {
				$small[] = str_repeat( 's', 60 ) . $i;
			}
		};
		$this->warm_up( $ids );
		$gives = new GiveBacks();
		$churn();
		$this->repository->limit_memory( $gives->budget( memory_get_usage( true ) + $need + MemoryBudget::MARGIN ) );
		self::assertSame( self::digests( $values ), $this->read_digests( $ids, 0 ) );
		self::assertSame( 0, $gives->asked, 'Each blob fitted beside what PHP kept: PHP was not asked to give it back.' );
		// The blocks that giving back frees.
		$kept = memory_get_usage( true );
		gc_mem_caches();
		$freed = $kept - memory_get_usage( true );
		self::assertGreaterThanOrEqual( 2 * MemoryBudget::BLOCK, $freed, 'The strings took blocks of their own.' );
		$churn();
		$this->repository->limit_memory( $gives->budget( memory_get_usage( true ) + $need + MemoryBudget::MARGIN - intdiv( $freed, 2 ) ) );
		self::assertSame( self::digests( $values ), $this->read_digests( $ids, 0 ), 'Without what PHP kept, both blobs fit.' );
		self::assertSame( 1, $gives->asked, 'PHP was asked once, for the first blob, which would not have fitted.' );
		self::assertSame( 3, $this->counted->loads['data'], 'Each read was one group.' );
	}

	/**
	 * Rooms beside the block kept free, the stored bytes of a blob, how often PHP is to give back
	 * for it, and whether it fits.
	 *
	 * @return iterable<string, array{int, int, int, bool}>
	 */
	public static function rooms_of_a_group(): iterable {
		yield 'less than a block' => [ 1048576, 300032, 1, true ];
		yield 'a block' => [ MemoryBudget::BLOCK, 300032, 0, true ];
		yield 'less than a block, a blob that does not fit after giving back' => [ 1048576, 8388640, 1, false ];
	}

	/**
	 * With less than a block of room, a restore gives back before it asks PHP about the blocks
	 * that PHP holds (MemoryBudget::kept()) for the next blob of a group that has arrived. Other
	 * code made small strings after the group was planned and let them go: kept() takes their
	 * pages for whole blocks, and an asking with nothing but the block kept free beside it could
	 * leave the count's own small allocations a block short (MemoryBudget::MARGIN; a heap with no
	 * free slot and no free page made such an asking end in PHP's fatal error). Here the asking
	 * would succeed in a hole of 1.9 MB that other code let go, so that until 2026-12 PHP was not
	 * asked to give back at all; now it gives back first, and the blob is read. With a block of
	 * room the blob's count fits as it is, and PHP is not asked; a blob that does not fit once PHP
	 * gave back is refused after the one giving back. In a process of its own, whose blocks the
	 * small strings must take.
	 */
	#[DataProvider( 'rooms_of_a_group' )]
	#[RunInSeparateProcess]
	public function test_with_less_than_a_block_of_room_php_gives_back_before_it_is_asked( int $room, int $stored, int $asked, bool $fit ): void {
		set_time_limit( 30 );
		$entry = new PackEntry( BlobType::Data, Id::of( 'blob' ), 0, $stored );
		$fits  = new \ReflectionMethod( BlobBatch::class, 'still_fits' );
		// The code of the decision compiled before the heap is measured.
		$warm = MemoryBudget::mark();
		$fits->invokeArgs( null, [ new MemoryBudget( 1073741824 ), $entry, &$warm ] );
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
		$refused = false;
		try {
			$fits->invokeArgs( null, [ $budget, $entry, &$since ] );
		} catch ( IndexTooLarge $error ) {
			$refused = 'restore_blob_memory' === JobError::from_throwable( $error )->code;
		}
		self::assertSame( ! $fit, $refused, 'Whether the blob is refused.' );
		self::assertSame( $asked, $gives->asked, 'How often PHP gave back before the restore decided.' );
	}

	public function test_with_memory_enough_a_group_is_as_large_as_without_a_budget(): void {
		$values = [];
		for ( $i = 0; $i < BlobBatch::MAX_BLOBS + 1; ++$i ) {
			$values[] = random_bytes( 1000 + $i );
		}
		$ids = $this->pack( $values );
		$this->repository->limit_memory( new MemoryBudget( 1073741824 ) );
		self::assertSame( array_slice( $values, 0, BlobBatch::MAX_BLOBS ), $this->read( $ids, 0 ) );
		self::assertSame( 1, $this->counted->loads['data'] );
	}

	/**
	 * In a process of its own: the group of 16 MiB and its blobs do not stay beside later tests.
	 */
	#[RunInSeparateProcess]
	public function test_a_group_holds_blobs_up_to_sixteen_mib_and_no_more(): void {
		// Two blobs of exactly 8 MiB stored fill a group; the third one starts the next.
		$chunk  = intdiv( BlobBatch::MAX_BYTES, 2 ) - Cipher::OVERHEAD;
		$values = [ random_bytes( $chunk ), random_bytes( $chunk ), random_bytes( 1000 ) ];
		$ids    = $this->pack( $values );
		self::assertSame( BlobBatch::MAX_BYTES, array_sum( array_map( static fn ( PackEntry $entry ): int => $entry->length, array_slice( $this->entries( $ids ), 0, 2 ) ) ) );
		self::assertSame( [ $values[0], $values[1] ], $this->read( $ids, 0 ) );
		self::assertSame( [ 2 => $values[2] ], $this->read( $ids, 2 ) );
		self::assertSame( 2, $this->counted->loads['data'] );
	}
}
