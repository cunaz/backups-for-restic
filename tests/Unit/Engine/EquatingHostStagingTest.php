<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Tests\Support\EquatingHost;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Staging into a folder that takes several spellings for one name (EquatingStagingTestCase) on
 * any file system, with the rule of ext4's casefolding in PHP (EquatingHost). Each test runs in
 * a process of its own, which stands in for the functions by which the restore finds an entry.
 */
#[RunTestsInSeparateProcesses]
final class EquatingHostStagingTest extends EquatingStagingTestCase {

	private string $host;

	protected function folders(): array {
		[ $equating, $apart, $this->host ] = EquatingHost::create( 'staging', EquatingHost::casefold() );
		return [ $equating, $apart ];
	}

	protected function remove_folders(): void {
		TempDir::remove( $this->host );
	}

	public function test_an_entry_that_went_before_the_restore_read_its_folder_is_no_other_spelling(): void {
		$snapshot = $this->snapshot( [ $this->directory( 'album', [ $this->file( 'Photo.jpg', 'first' ), $this->file( 'photo.jpg', 'second' ) ] ) ] );
		// The file system finds an entry under the second name, which is gone when the restore
		// looks for it in the folder's names: it stops as at any unexpected entry.
		EquatingHost::$gone[ $this->target . '/album/photo.jpg' ] = true;
		$run = $this->start( $snapshot );
		$this->expectException( FormatException::class );
		$this->expectExceptionMessage( 'An unexpected entry exists at a restore file destination.' );
		$this->finish( $run );
	}
}
