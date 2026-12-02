<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage\Zip;

use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Storage\Zip\ZipWriter;
use BackupsForRestic\Tests\Support\ParentSwap;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The zip writer refuses an archive inside the tree that it reads, by the real paths of both.
 * PHP keeps the real paths that it resolved for two minutes: a folder of the archive that another
 * process replaced with a link into the tree after this process resolved it must be refused, or
 * the archive would become an entry of itself.
 */
final class ZipWriterStaleParentPathTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'zip-stale-parent' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	public function test_an_archive_whose_folder_became_a_link_into_the_tree_is_refused(): void {
		$tree = $this->directory . '/staging/files';
		mkdir( $tree . '/inside', 0700, true );
		file_put_contents( $tree . '/page.html', 'restored' );
		$downloads = $this->directory . '/downloads';
		mkdir( $downloads, 0700 );
		self::assertTrue( ( new ZipWriter( $tree, $downloads . '/one.zip' ) )->advance( PHP_FLOAT_MAX ) );
		// The archive's last rename() cleared this process's cache; a later request resolves the
		// tree and the folder of the archives again, as here.
		self::assertSame( $tree, realpath( $tree ) );
		self::assertSame( $downloads, realpath( $downloads ) );
		ParentSwap::replace_with_link( $downloads, $tree . '/inside' );

		try {
			( new ZipWriter( $tree, $downloads . '/two.zip' ) )->advance( PHP_FLOAT_MAX );
			self::fail( 'An archive in its own tree would be an entry of itself.' );
		} catch ( InvalidArgument $refused ) {
			self::assertSame( 'A zip archive needs an existing directory to read and a place outside it to be written to.', $refused->getMessage() );
		}
		self::assertSame( [ '.', '..' ], scandir( $tree . '/inside' ) );
	}
}
