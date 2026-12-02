<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use BackupsForRestic\Database\Restore\TableFile;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Tests\Support\ParentSwap;
use BackupsForRestic\Tests\Support\StagedDump;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * A table of a staged database is opened only in a staging directory at its canonical path. An
 * import reads one table after another for up to 20 seconds of a tick after the staged database
 * was checked, and PHP keeps the real paths that it resolved for two minutes: a parent of the
 * staging that another process replaced with a link in the meantime must stop the import before
 * it reads a dump through the link. An ordinal that the manifest does not name is refused by
 * the same condition.
 */
final class TableFileStaleParentPathTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'table-stale-parent' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	public function test_a_table_below_a_parent_that_became_a_link_is_not_opened(): void {
		$staging = $this->directory . '/restores/job/files/database';
		mkdir( $staging, 0700, true );
		$manifest = StagedDump::write( $staging );
		$file     = new TableFile( $staging, $manifest, 0, 'shadow', 'owner' );
		$file->close();
		ParentSwap::replace_with_link( $this->directory . '/restores' );

		try {
			new TableFile( $staging, $manifest, 0, 'shadow', 'owner' );
			self::fail( 'A dump below a link may be anywhere.' );
		} catch ( FormatException $refused ) {
			self::assertSame( 'The database staging directory or table ordinal is invalid.', $refused->getMessage() );
		}
	}

	public function test_a_table_that_the_manifest_does_not_name_is_not_opened(): void {
		$staging = $this->directory . '/restores/job/files/database';
		mkdir( $staging, 0700, true );
		$manifest = StagedDump::write( $staging );

		try {
			new TableFile( $staging, $manifest, 1, 'shadow', 'owner' );
			self::fail( 'The manifest names one table.' );
		} catch ( FormatException $refused ) {
			self::assertSame( 'The database staging directory or table ordinal is invalid.', $refused->getMessage() );
		}
	}
}
