<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage;

use BackupsForRestic\Storage\Files;
use BackupsForRestic\Tests\Support\ParentSwap;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * Files::marker() and Files::missing() decide whether a name lies in a folder at its canonical
 * path, and Files::real_path() gives the real path that the checks of other classes compare.
 * PHP keeps the real path of every folder that it resolved for two minutes
 * (realpath_cache_ttl), and clearing the cache for one path leaves the real paths of its
 * parents. A parent that another process replaced with a link after this process resolved the
 * folder must count as what it is now: a name below it is neither there nor missing, as the
 * folder that holds it may be anywhere, and its real path is the one through the link.
 */
final class FilesStaleParentPathTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'files-stale-parent' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	public function test_a_name_below_a_parent_that_became_a_link_is_not_missing(): void {
		$parent = $this->directory . '/apply';
		$folder = $parent . '/undo';
		mkdir( $folder, 0700, true );
		// This process resolves the folder, its parent with it.
		self::assertTrue( Files::missing( $folder . '/attempted' ) );
		self::assertSame( $folder, realpath( $folder ) );
		ParentSwap::replace_with_link( $parent );

		self::assertFalse( Files::missing( $folder . '/attempted' ), 'A name below a link may be anywhere.' );
		self::assertNull( Files::marker( $folder . '/attempted' ) );
	}

	public function test_a_marker_below_a_parent_that_became_a_link_is_neither_there_nor_missing(): void {
		$parent = $this->directory . '/jobs';
		$folder = $parent . '/job';
		mkdir( $folder, 0700, true );
		file_put_contents( $folder . '/job.json', '{}' );
		self::assertTrue( Files::marker( $folder . '/job.json' ) );
		ParentSwap::replace_with_link( $parent );

		self::assertNull( Files::marker( $folder . '/job.json' ), 'A file below a link may be anywhere.' );
		self::assertFalse( Files::missing( $folder . '/job.json' ) );
	}

	public function test_a_name_whose_parents_are_where_they_were_keeps_its_answers(): void {
		$folder = $this->directory . '/jobs/job';
		mkdir( $folder, 0700, true );
		file_put_contents( $folder . '/job.json', '{}' );
		self::assertTrue( Files::marker( $folder . '/job.json' ) );
		self::assertTrue( Files::marker( $folder . '/job.json' ) );
		self::assertTrue( Files::missing( $folder . '/attempted' ) );
		self::assertTrue( Files::missing( $folder . '/attempted' ) );
		self::assertFalse( Files::marker( $folder . '/attempted' ) );
	}

	public function test_a_real_path_is_read_through_a_parent_that_became_a_link(): void {
		$parent = $this->directory . '/private';
		$file   = $parent . '/restores/job.json';
		mkdir( dirname( $file ), 0700, true );
		file_put_contents( $file, '{}' );
		self::assertSame( $file, Files::real_path( $file ) );
		self::assertSame( $file, realpath( $file ) );
		ParentSwap::replace_with_link( $parent );

		self::assertSame( $parent . '.moved/restores/job.json', Files::real_path( $file ) );
		self::assertSame( $parent . '.moved/restores', Files::real_path( dirname( $file ) ) );
		self::assertFalse( Files::real_path( $parent . '/restores/missing' ) );
	}
}
