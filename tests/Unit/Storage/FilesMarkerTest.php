<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage;

use BackupsForRestic\Storage\Files;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\UserSpaceFiles;
use PHPUnit\Framework\TestCase;

/**
 * Whether a marker is there or missing (Storage\Files), decided from the file system as it is when
 * the question is asked: another request, or a deploy script, may have changed the path since this
 * process looked at it, and PHP keeps the status of the last path that it looked at and every real
 * path that it resolved. Only a change by another process leaves them stale; PHP's own rename(),
 * unlink() and rmdir() make this process forget them.
 */
final class FilesMarkerTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'files-marker' );
	}

	protected function tearDown(): void {
		UserSpaceFiles::disable();
		TempDir::remove( $this->directory );
	}

	/**
	 * Runs PHP code in a process of its own, as another request, and waits for it. The process
	 * writes to the test's own output, which it leaves empty unless it fails: reading a pipe of
	 * it, or opening a file for it, would make this process forget the status of the last path
	 * that it looked at, which these tests need it to keep.
	 */
	private static function elsewhere( string $code ): void {
		$process = proc_open( [ PHP_BINARY, '-n', '-r', $code ], [], $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ), 'The other process could not change the folder.' );
	}

	public function test_a_marker_that_another_request_removed_after_this_one_looked_at_it_is_missing(): void {
		$marker = $this->directory . '/reverted';
		file_put_contents( $marker, '1' );
		self::assertTrue( Files::marker( $marker ) );
		// This process looks at the marker; another one removes it right after.
		self::assertFalse( is_link( $marker ) );
		self::elsewhere( 'exit( unlink( ' . var_export( $marker, true ) . ' ) ? 0 : 1 );' );
		self::assertFalse( Files::marker( $marker ) );
		self::assertTrue( Files::missing( $marker ) );
	}

	public function test_a_name_that_another_request_removed_after_this_one_looked_at_it_is_missing(): void {
		$name = $this->directory . '/attempted';
		file_put_contents( $name, '1' );
		self::assertFalse( Files::missing( $name ) );
		self::assertNotFalse( lstat( $name ) );
		self::elsewhere( 'exit( unlink( ' . var_export( $name, true ) . ' ) ? 0 : 1 );' );
		self::assertTrue( Files::missing( $name ) );
	}

	public function test_a_folder_that_another_request_replaced_with_a_link_after_this_one_resolved_it_holds_no_marker(): void {
		$folder = $this->directory . '/undo';
		mkdir( $folder );
		file_put_contents( $folder . '/attempted', '1' );
		self::assertTrue( Files::marker( $folder . '/attempted' ) );
		// This process resolves the folder; another one moves it and puts a link in its place.
		self::assertSame( $folder, realpath( $folder ) );
		$quoted = var_export( $folder, true );
		self::elsewhere( 'exit( rename( ' . $quoted . ', ' . $quoted . ' . ".moved" ) && symlink( ' . $quoted . ' . ".moved", ' . $quoted . ' ) ? 0 : 1 );' );
		self::assertNull( Files::marker( $folder . '/attempted' ) );
		self::assertNull( Files::marker( $folder . '/missing' ) );
	}

	public function test_a_link_that_another_request_replaced_with_a_folder_after_this_one_resolved_it_holds_a_missing_name(): void {
		$folder = $this->directory . '/undo';
		mkdir( $folder . '.elsewhere' );
		symlink( $folder . '.elsewhere', $folder );
		// Below a link the name may be anywhere: neither there nor missing.
		self::assertFalse( Files::missing( $folder . '/attempted' ) );
		self::assertNull( Files::marker( $folder . '/attempted' ) );
		// This process resolved the link; another one puts a folder of its own in its place.
		self::assertSame( $folder . '.elsewhere', realpath( $folder ) );
		$quoted = var_export( $folder, true );
		self::elsewhere( 'exit( unlink( ' . $quoted . ' ) && mkdir( ' . $quoted . ' ) && touch( ' . $quoted . ' . "/present" ) ? 0 : 1 );' );
		self::assertTrue( Files::missing( $folder . '/attempted' ) );
		self::assertFalse( Files::marker( $folder . '/attempted' ) );
		self::assertTrue( Files::marker( $folder . '/present' ) );
	}

	public function test_a_name_that_appears_while_its_folder_is_looked_at_is_not_missing(): void {
		$folder = $this->directory . '/undo';
		mkdir( $folder );
		$name    = $folder . '/attempted';
		$created = false;
		UserSpaceFiles::enable(
			'',
			'',
			null,
			null,
			static function ( string $path ) use ( $folder, $name, &$created ): void {
				if ( ! $created && $path === $folder ) {
					// Another request writes the name right after this one found it missing and
					// looked at its folder.
					$created = false !== file_put_contents( $name, '1' );
				}
			}
		);
		try {
			$missing = Files::missing( $name );
		} finally {
			UserSpaceFiles::disable();
		}
		self::assertTrue( $created );
		self::assertFalse( $missing );
	}
}
