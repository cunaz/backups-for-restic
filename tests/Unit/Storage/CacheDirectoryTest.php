<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage;

use PHPUnit\Framework\TestCase;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Storage\CacheDirectory;
use BackupsForRestic\Tests\Support\TempDir;

final class CacheDirectoryTest extends TestCase {

	private string $root;

	protected function setUp(): void {
		$this->root = TempDir::create( 'cache' );
		foreach ( [
			'current'          => 300,
			'old-repository'   => 200,
			'older-repository' => 100,
		] as $name => $bytes ) {
			mkdir( $this->root . '/cache/' . $name, 0700, true );
			file_put_contents( $this->root . '/cache/' . $name . '/index.bin', str_repeat( 'x', $bytes ) );
		}
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	public function test_measures_every_file(): void {
		self::assertSame( 600, ( new CacheDirectory( $this->root . '/cache' ) )->size() );
		self::assertSame( 0, ( new CacheDirectory( $this->root . '/missing' ) )->size() );
	}

	public function test_removes_the_caches_of_other_repositories(): void {
		$cache = new CacheDirectory( $this->root . '/cache' );
		self::assertSame( 0, $cache->remove_others( '' ), 'Without a current repository nothing is removed.' );
		self::assertSame( 2, $cache->remove_others( 'current' ) );
		self::assertSame( 300, $cache->size() );
		self::assertDirectoryExists( $this->root . '/cache/current' );
	}

	public function test_a_cache_that_could_not_be_removed_is_reported(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Root ignores the permissions used to refuse deletion.' );
		}
		// The folder of the caches may not be changed: what a cache holds can be removed, the
		// cache's own folder cannot.
		chmod( $this->root . '/cache', 0500 );
		$cache = new CacheDirectory( $this->root . '/cache' );

		// rmdir() warns about the directory that it may not remove.
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			$cache->remove_others( 'current' );
			self::fail( 'Cleanup must report the directory that could not be removed.' );
		} catch ( StorageFailed $error ) {
			self::assertSame( 'old-repository', $error->context()['file'] ?? null );
		} finally {
			restore_error_handler();
			chmod( $this->root . '/cache', 0700 );
		}

		self::assertDirectoryExists( $this->root . '/cache/old-repository' );
		self::assertDirectoryExists( $this->root . '/cache/current' );
	}

	public function test_clears_everything(): void {
		$cache = new CacheDirectory( $this->root . '/cache' );
		$cache->clear();
		self::assertSame( 0, $cache->size() );
		self::assertDirectoryDoesNotExist( $this->root . '/cache' );
	}
}
