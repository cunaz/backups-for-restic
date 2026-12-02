<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Storage\Files;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * An atomic write in the private directory (Storage\Files) as its caller sees it: the process
 * keeps its umask, the limit counts every piece written so far, and a write that the file system
 * refuses leaves the target as it was and no temporary file.
 */
final class FilesWriteTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'files-write' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	public function test_a_write_gives_the_process_its_umask_back(): void {
		$umask = umask( 0022 );
		try {
			Files::write_atomic( $this->directory . '/one', 'one' );
			self::assertSame( 0022, umask() );
			umask( 0002 );
			Files::write_durable( $this->directory . '/two', 'two' );
			self::assertSame( 0002, umask() );
		} finally {
			umask( $umask );
		}
		self::assertSame( 0600, fileperms( $this->directory . '/two' ) & 0777 );
	}

	public function test_the_limit_counts_every_piece_written_so_far(): void {
		$file = $this->directory . '/index.bin';
		file_put_contents( $file, 'previous' );
		// Three pieces of five bytes in all, each shorter than the limit of four.
		self::assertFalse( Files::write_atomic_pieces( $file, [ 'ab', 'cd', 'e' ], 4 ) );
		self::assertSame( 'previous', file_get_contents( $file ) );
		self::assertSame( [], glob( $file . '.*.tmp' ) );
		self::assertTrue( Files::write_atomic_pieces( $file, [ 'ab', 'cd' ], 4 ) );
		self::assertSame( 'abcd', file_get_contents( $file ) );
	}

	public function test_a_write_into_a_folder_that_is_not_there_is_refused_with_the_name_of_its_file(): void {
		try {
			Files::write_atomic( $this->directory . '/missing/state.json', '{}' );
			self::fail( 'A write into a folder that is not there was not refused.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file in the private directory could not be written.', $refused->getMessage() );
			self::assertSame( 'state.json', $refused->context()['file'] ?? null );
		}
		self::assertDirectoryDoesNotExist( $this->directory . '/missing' );
	}

	public function test_a_copy_that_cannot_be_opened_for_its_synchronisation_is_named(): void {
		try {
			Files::sync_file( $this->directory . '/candidate' );
			self::fail( 'A copy that is not there was synchronised.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file in the private directory could not be opened for synchronisation.', $refused->getMessage() );
			self::assertSame( 'candidate', $refused->context()['file'] ?? null );
		}
	}

	public function test_a_write_whose_rename_is_refused_leaves_the_target_and_no_temporary_file(): void {
		// A folder with a name in it holds the target's name: no file can be renamed over it.
		$target = $this->directory . '/entry.json';
		mkdir( $target );
		touch( $target . '/inside' );
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			Files::write_durable( $target, '{"phase":"done"}' );
			self::fail( 'A refused rename counted as a write.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file in the private directory could not be replaced.', $refused->getMessage() );
			self::assertSame( 'entry.json', $refused->context()['file'] ?? null );
		} finally {
			restore_error_handler();
		}
		self::assertFileExists( $target . '/inside' );
		self::assertSame( [], glob( $target . '.*.tmp' ) );
	}
}
