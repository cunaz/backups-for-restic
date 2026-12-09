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
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Support\PageSpace;
use BackupsForRestic\Tests\Support\GiveBacks;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a backup counts before it writes the listing of a folder (MemoryBudget::tree_write()), how
 * it measures that against the memory left (MemoryBudget::fit_folder()), and the open pack that it
 * uploads before it makes the listing (BlobStore::make_room()).
 */
final class FolderListingBudgetTest extends TestCase {

	/**
	 * What strings of the given lengths, held at once, take as the budget counts them: those that go
	 * into blocks in new blocks, with the pages of small allocations beside them, the others as
	 * memory of their own.
	 *
	 * @param list<int> $lengths Lengths of the strings.
	 * @param int       $pages   Pages of small allocations.
	 */
	private static function held( array $lengths, int $pages = 0 ): int {
		$space = new PageSpace();
		$own   = 0;
		foreach ( $lengths as $length ) {
			if ( MemoryBudget::in_block( $length ) ) {
				$space->put( MemoryBudget::pages( $length ) );
			} else {
				$own += MemoryBudget::own( $length );
			}
		}
		if ( $pages > 0 ) {
			$space->put( $pages );
		}
		return $own + $space->blocks() * MemoryBudget::BLOCK;
	}

	/**
	 * The page-rounded memory of its own of a string of the given length.
	 */
	private static function own( int $length ): int {
		$page = MemoryBudget::page();
		return intdiv( $length + 32 + $page - 1, $page ) * $page;
	}

	/**
	 * Sealing a listing holds four strings at once beside Poly1305's pages: the listing, its
	 * ciphertext and one byte, the ciphertext behind the nonce, and that with the tag. Small ones
	 * take pages of one new block, those of 1 MiB a block each, the large ones memory of their own
	 * and the block of Poly1305's pages.
	 */
	public function test_writing_a_listing_counts_what_sealing_it_holds_at_once(): void {
		self::assertSame( MemoryBudget::BLOCK, MemoryBudget::tree_write( 1000 ) );
		self::assertSame( 4 * MemoryBudget::BLOCK, MemoryBudget::tree_write( 1048576 ) );
		$large = 8388608 - 100;
		self::assertSame( self::own( $large ) + self::own( $large + 1 ) + self::own( $large + 16 ) + self::own( $large + 32 ) + MemoryBudget::BLOCK, MemoryBudget::tree_write( $large ) );
		// Where the tag takes the sealed listing onto a new page.
		$crossing = 8388608 - 63;
		self::assertSame( 8388608, self::own( $crossing + 16 ) );
		self::assertSame( 8388608 + MemoryBudget::page(), self::own( $crossing + 32 ) );
		self::assertSame( 3 * 8388608 + 8388608 + MemoryBudget::page() + MemoryBudget::BLOCK, MemoryBudget::tree_write( $crossing ) );
	}

	/**
	 * Lengths of listings around the edges of the count: small ones, those that fill a block's pages,
	 * the largest string that goes into a block, and larger ones.
	 *
	 * @return iterable<string, array{int}>
	 */
	public static function lengths(): iterable {
		foreach ( [ 13, 4000, 4064, 4065, 100000, 516000, 700000, 1048576, 1048600, PageSpace::LARGEST - 32 - 33, PageSpace::LARGEST - 32, PageSpace::LARGEST - 31, 8388608 - 100, 67108864 ] as $length ) {
			yield $length . ' bytes' => [ $length ];
		}
	}

	/**
	 * The other moments of writing a listing take no more than sealing it: the entries as saved
	 * beside the listing made of them, and the listing beside PACK_COPIES copies of a pack that holds
	 * it alone (its sealed bytes, a header entry, the sealed header and its length).
	 */
	#[DataProvider( 'lengths' )]
	public function test_making_and_uploading_a_listing_take_no_more_than_sealing_it( int $length ): void {
		$count = MemoryBudget::tree_write( $length );
		self::assertGreaterThanOrEqual( self::held( [ $length - 12, $length ] ), $count );
		$pack = $length + Cipher::OVERHEAD + 37 + Cipher::OVERHEAD + 4;
		self::assertGreaterThanOrEqual( self::held( array_merge( [ $length ], array_fill( 0, MemoryBudget::PACK_COPIES, $pack ) ) ), $count );
		self::assertSame( self::held( [ $length, $length + 1, $length + 16, $length + 32 ], MemoryBudget::POLY1305_PAGES ), $count );
	}

	/**
	 * A listing may take the room left, and not a byte more; the refusal names the folder and what
	 * was measured.
	 */
	public function test_a_listing_may_take_the_room_left_and_no_more(): void {
		$budget = ( new GiveBacks() )->budget( memory_get_usage( true ) + MemoryBudget::MARGIN + 8388608 );
		$budget->measure( true );
		$room = $budget->measure();
		$budget->fit_folder( '/site/wide', $room );
		try {
			$budget->fit_folder( '/site/wide', $room + 1 );
			self::fail( 'A byte more than the room was taken.' );
		} catch ( IndexTooLarge $refused ) {
			self::assertSame( 'The listing of a folder does not fit beside the memory already in use.', $refused->getMessage() );
			self::assertSame(
				[
					'folder'       => '/site/wide',
					'memory_limit' => $budget->limit,
					'available'    => $room,
					'tree_bytes'   => $room + 1,
					'moment'       => 'writing',
					'code'         => 'backup_folder_memory',
				],
				$refused->context()
			);
		}
	}

	/**
	 * PHP is asked to give back what it keeps only where the listing does not fit otherwise, and
	 * where that makes room, the listing is written.
	 */
	public function test_php_gives_back_only_where_a_listing_would_not_fit_otherwise(): void {
		$held   = str_repeat( 'h', 16 * 1048576 );
		$asked  = 0;
		$budget = new MemoryBudget(
			memory_get_usage( true ) + MemoryBudget::MARGIN + 4194304,
			static function () use ( &$held, &$asked ): void {
				++$asked;
				$held = null;
			}
		);
		$budget->fit_folder( '/site', 1024 );
		self::assertSame( 0, $asked, 'A listing that fits asks nothing.' );
		$budget->fit_folder( '/site', 8388608 );
		self::assertSame( 1, $asked, 'The listing fitted once PHP gave back.' );
		self::assertNull( $held );
	}

	private static function store( InMemoryBackend $backend, int $pack_size ): BlobStore {
		$repository = Repository::initialize( $backend, 'listing budget password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		return new BlobStore( $repository, new IndexSet(), $pack_size );
	}

	/**
	 * An open pack of listings is uploaded before a listing is made that it would not hold, from the
	 * size that the pack would reach with it; one that holds it, a pack of another type and an empty
	 * store upload nothing.
	 */
	public function test_an_open_pack_is_uploaded_before_a_blob_that_it_would_not_hold_is_made(): void {
		$backend = new InMemoryBackend();
		// An open pack of one listing of 100 bytes: its blob, its entry, the sealed header and its length.
		$open  = 100 + Cipher::OVERHEAD + 37 + Cipher::OVERHEAD + 4;
		$store = self::store( $backend, $open + 50 + Cipher::OVERHEAD + 37 );
		$store->make_room( BlobType::Tree, 1000 );
		$store->save( BlobType::Tree, str_repeat( 't', 100 ) );
		$store->save( BlobType::Data, str_repeat( 'd', 100 ) );
		$store->make_room( BlobType::Tree, 49 );
		self::assertSame( [], $backend->list( ObjectType::Data ), 'The pack holds a listing of 49 bytes.' );
		$store->make_room( BlobType::Data, 49 );
		self::assertSame( [], $backend->list( ObjectType::Data ) );
		$store->make_room( BlobType::Tree, 50 );
		self::assertCount( 1, $backend->list( ObjectType::Data ), 'It would reach its size with one of 50 bytes.' );
		self::assertSame( [ $open ], array_values( $backend->list( ObjectType::Data ) ) );
		$store->make_room( BlobType::Tree, 1000 );
		self::assertCount( 1, $backend->list( ObjectType::Data ), 'Nothing is open any more.' );
		$store->flush();
		self::assertCount( 2, $backend->list( ObjectType::Data ), 'The pack of the data blob.' );
	}
}
