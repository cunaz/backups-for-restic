<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage;

use BackupsForRestic\Storage\Files;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * Files::marker() and Files::missing() decide whether a name lies in a folder at its canonical
 * path. PHP keeps the real path of every folder that it resolved for two minutes
 * (realpath_cache_ttl), and clearing the cache for one path leaves the real paths of its
 * parents. A parent that another process replaced with a link after this process resolved the
 * folder must not leave a name below it there or missing: the folder that holds it may be
 * anywhere. Only another process can make that change here, as PHP's own rename() and
 * symlink() clear the cache of the process that calls them.
 */
final class FilesStaleParentPathTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'files-stale-parent' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/**
	 * Runs PHP code in another process, which writes to this test's own output, not to a pipe:
	 * reading a pipe would make this process forget the status of the last path it looked at.
	 */
	private static function elsewhere( string $code ): void {
		$process = proc_open( [ PHP_BINARY, '-n', '-r', $code ], [], $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ), 'The other process could not change the folder.' );
	}

	/**
	 * Moves a folder aside and links its name to it, in another process.
	 */
	private static function replace_with_link( string $folder ): void {
		$quoted = var_export( $folder, true );
		self::elsewhere( 'exit( rename( ' . $quoted . ', ' . $quoted . ' . ".moved" ) && symlink( ' . $quoted . ' . ".moved", ' . $quoted . ' ) ? 0 : 1 );' );
		clearstatcache();
		self::assertTrue( is_link( $folder ), 'The parent is a link now.' );
	}

	public function test_a_name_below_a_parent_that_became_a_link_is_not_missing(): void {
		$parent = $this->directory . '/apply';
		$folder = $parent . '/undo';
		mkdir( $folder, 0700, true );
		// This process resolves the folder, its parent with it.
		self::assertTrue( Files::missing( $folder . '/attempted' ) );
		self::assertSame( $folder, realpath( $folder ) );
		self::replace_with_link( $parent );

		self::assertFalse( Files::missing( $folder . '/attempted' ), 'A name below a link may be anywhere.' );
		self::assertNull( Files::marker( $folder . '/attempted' ) );
	}

	public function test_a_marker_below_a_parent_that_became_a_link_is_neither_there_nor_missing(): void {
		$parent = $this->directory . '/jobs';
		$folder = $parent . '/job';
		mkdir( $folder, 0700, true );
		file_put_contents( $folder . '/job.json', '{}' );
		self::assertTrue( Files::marker( $folder . '/job.json' ) );
		self::replace_with_link( $parent );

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
}
