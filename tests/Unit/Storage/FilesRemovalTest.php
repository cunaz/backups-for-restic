<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage;

use PHPUnit\Framework\TestCase;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Storage\Files;
use BackupsForRestic\Tests\Support\TempDir;

/** Recursive cleanup reports refused operations and never follows a symbolic link. */
final class FilesRemovalTest extends TestCase {

	private string $root;

	protected function setUp(): void {
		$this->root = TempDir::create( 'files-removal' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	private function require_permissions(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Root ignores the permissions used to refuse deletion.' );
		}
	}

	private function assert_refused( string $path ): void {
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			Files::remove_tree( $path );
			self::fail( 'A refused cleanup must report the local storage failure.' );
		} catch ( StorageFailed $error ) {
			self::assertSame( 'environment', JobError::from_throwable( $error )->code );
			self::assertSame( basename( $path ), $error->context()['file'] ?? null );
		} finally {
			restore_error_handler();
		}
	}

	public function test_removes_nested_files_and_links_but_preserves_the_link_target(): void {
		mkdir( $this->root . '/outside' );
		file_put_contents( $this->root . '/outside/keep', 'keep' );
		mkdir( $this->root . '/remove/nested', 0700, true );
		file_put_contents( $this->root . '/remove/nested/drop', 'drop' );
		symlink( $this->root . '/outside', $this->root . '/remove/link' );
		symlink( $this->root . '/absent', $this->root . '/remove/dangling' );

		Files::remove_tree( $this->root . '/remove' );
		Files::remove_tree( $this->root . '/remove' );

		self::assertDirectoryDoesNotExist( $this->root . '/remove' );
		self::assertSame( 'keep', file_get_contents( $this->root . '/outside/keep' ) );
	}

	/**
	 * A FIFO and a socket are neither files nor directories. They were left in place, and the
	 * removal of their folder failed; now they are unlinked, which opens neither: a FIFO, once
	 * opened, would wait for a writer.
	 */
	public function test_a_fifo_and_a_socket_are_removed_with_their_folder(): void {
		if ( ! function_exists( 'posix_mkfifo' ) ) {
			self::markTestSkipped( 'Needs the posix extension for a named pipe.' );
		}
		$folder = $this->root . '/special';
		mkdir( $folder );
		self::assertTrue( posix_mkfifo( $folder . '/fifo', 0600 ) );
		// A socket's path is limited to about a hundred bytes, so it is made with a relative name.
		$directory = (string) getcwd();
		chdir( $folder );
		try {
			$socket = stream_socket_server( 'unix://socket' );
		} finally {
			chdir( $directory );
		}
		self::assertNotFalse( $socket );
		try {
			Files::remove_tree( $folder );
		} finally {
			fclose( $socket );
		}
		clearstatcache();
		self::assertFalse( file_exists( $folder ) );
	}

	public function test_a_fifo_given_by_itself_is_removed(): void {
		if ( ! function_exists( 'posix_mkfifo' ) ) {
			self::markTestSkipped( 'Needs the posix extension for a named pipe.' );
		}
		self::assertTrue( posix_mkfifo( $this->root . '/fifo', 0600 ) );
		Files::remove_tree( $this->root . '/fifo' );
		clearstatcache();
		self::assertSame( [ '.', '..' ], scandir( $this->root ) );
	}

	/**
	 * Another process swaps a folder for a link to another folder after PHP looked at it. PHP's
	 * stat cache still held the folder, so the removal went through the link and deleted what it
	 * found there. It asks lstat() afresh now and removes the link alone.
	 */
	public function test_a_folder_that_another_process_swaps_for_a_link_is_not_followed(): void {
		mkdir( $this->root . '/outside' );
		file_put_contents( $this->root . '/outside/keep', 'keep' );
		$remove = $this->root . '/remove';
		mkdir( $remove );
		// Loading a class clears the stat cache; proc_open() leaves it as it is.
		self::assertTrue( class_exists( Files::class ) && class_exists( StorageFailed::class ) );
		self::assertFalse( is_link( $remove ) );
		self::assertTrue( is_dir( $remove ) );
		$swap  = 'rename( $argv[1], $argv[1] . "-old" ) && symlink( $argv[2], $argv[1] ) || exit( 1 );';
		$child = proc_open( [ PHP_BINARY, '-r', $swap, '--', $remove, $this->root . '/outside' ], [], $pipes );
		self::assertIsResource( $child );
		self::assertSame( 0, proc_close( $child ) );

		$error = null;
		try {
			Files::remove_tree( $remove );
		} catch ( StorageFailed $caught ) {
			$error = $caught;
		}
		self::assertFileExists( $this->root . '/outside/keep', 'The removal went through the link.' );
		self::assertNull( $error );
		clearstatcache();
		self::assertFalse( is_link( $remove ) );
		self::assertDirectoryExists( $remove . '-old' );
	}

	public function test_a_refused_unlink_is_reported(): void {
		$this->require_permissions();
		mkdir( $this->root . '/locked' );
		$file = $this->root . '/locked/keep';
		file_put_contents( $file, 'keep' );
		chmod( $this->root . '/locked', 0500 );
		try {
			$this->assert_refused( $file );
			self::assertSame( 'keep', file_get_contents( $file ) );
		} finally {
			chmod( $this->root . '/locked', 0700 );
		}
	}

	public function test_an_unreadable_directory_is_not_treated_as_empty(): void {
		$this->require_permissions();
		$directory = $this->root . '/unreadable';
		mkdir( $directory );
		file_put_contents( $directory . '/keep', 'keep' );
		chmod( $directory, 0300 );
		try {
			$this->assert_refused( $directory );
			self::assertFileExists( $directory . '/keep' );
		} finally {
			chmod( $directory, 0700 );
		}
	}

	public function test_a_directory_that_cannot_be_listed_is_reported_as_one(): void {
		$this->require_permissions();
		$directory = $this->root . '/unlisted';
		mkdir( $directory );
		file_put_contents( $directory . '/keep', 'keep' );
		chmod( $directory, 0300 );
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			Files::remove_tree( $directory );
			self::fail( 'A directory that cannot be listed was removed.' );
		} catch ( StorageFailed $error ) {
			// Said of the listing, not of the removal that fails once it is taken for an empty one.
			self::assertSame( 'A directory in the private directory could not be listed.', $error->getMessage() );
		} finally {
			restore_error_handler();
			chmod( $directory, 0700 );
		}
		self::assertFileExists( $directory . '/keep' );
	}

	public function test_a_refused_rmdir_is_reported(): void {
		$this->require_permissions();
		mkdir( $this->root . '/locked/empty', 0700, true );
		chmod( $this->root . '/locked', 0500 );
		try {
			$this->assert_refused( $this->root . '/locked/empty' );
			self::assertDirectoryExists( $this->root . '/locked/empty' );
		} finally {
			chmod( $this->root . '/locked', 0700 );
		}
	}
}
