<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Restore\LiveSpellings;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\UserSpaceFiles;
use PHPUnit\Framework\TestCase;

/**
 * How the live writer's name index lists a folder (LiveSpellings): a folder with more names than the
 * index has room for is read to its end for every check, a folder that is gone after the writer's
 * own change is forgotten, and the count of listings is that of each folder.
 */
final class LiveSpellingsListingTest extends TestCase {

	private string $root;

	protected function setUp(): void {
		$this->root = TempDir::create( 'live-spellings-listing' );
	}

	protected function tearDown(): void {
		UserSpaceFiles::disable();
		TempDir::remove( $this->root );
	}

	public function test_a_folder_with_more_names_than_the_room_of_the_index_is_read_to_its_end(): void {
		$folder = $this->root . '/wide';
		mkdir( $folder );
		for ( $number = 0; $number < 10; ++$number ) {
			touch( $folder . '/a' . $number );
		}
		touch( $folder . '/zZ' );
		// The folder lists its names in byte order, whatever the file system's: the other spelling
		// of the name comes last, long after the room of an index without room is full.
		UserSpaceFiles::enable();
		UserSpaceFiles::order(
			static function ( array $names ): array {
				sort( $names, SORT_STRING );
				return $names;
			}
		);
		$index = new LiveSpellings( 0 );
		try {
			$other = $index->unique( $folder, 'zz' );
			$own   = $index->unique( $folder, 'a0' );
		} finally {
			UserSpaceFiles::disable();
		}
		self::assertFalse( $other );
		self::assertTrue( $own );
		self::assertSame( 2, $index->listings( $folder ), 'Nothing of the folder is kept.' );
	}

	public function test_a_folder_that_is_gone_after_the_writer_s_own_change_is_forgotten(): void {
		$folder = $this->root . '/folder';
		mkdir( $folder );
		touch( $folder . '/one' );
		touch( $folder . '/two' );
		// Every folder of more than one name learns the writer's own changes.
		$index = new LiveSpellings( LiveSpellings::MAX_NAMES, 1 );
		self::assertTrue( $index->unique( $folder, 'one' ) );
		rename( $folder, $folder . '-moved' );
		$index->changed( $folder . '/one', false );
		self::assertFalse( $index->unique( $folder, 'one' ), 'A path that is no folder has no name of its own.' );
		rename( $folder . '-moved', $folder );
		self::assertTrue( $index->unique( $folder, 'one' ) );
		self::assertSame( 2, $index->listings( $folder ) );
	}

	public function test_a_folder_that_was_never_listed_counts_no_listing(): void {
		$folder = $this->root . '/folder';
		mkdir( $folder );
		$index = new LiveSpellings();
		self::assertSame( 0, $index->listings( $folder ) );
		self::assertSame( 0, $index->listings() );
		self::assertTrue( $index->unique( $folder, 'name' ) );
		self::assertSame( 0, $index->listings( $this->root . '/other' ) );
		self::assertSame( 1, $index->listings() );
	}
}
