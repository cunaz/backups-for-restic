<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Tests\Support\EquatingHost;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Staging into a folder that takes several spellings for one name (EquatingStagingTestCase) on
 * any file system, with the rule of ext4's casefolding in PHP (EquatingHost). Each test runs in
 * a process of its own, which stands in for the functions by which the restore finds an entry,
 * and in some for the worker's clock, by which it reads a folder only until the deadline of
 * its tick.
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

	public function test_a_reading_of_the_folder_that_the_deadline_of_the_tick_ends_stops_the_restore_with_a_code_of_its_own(): void {
		$snapshot = $this->snapshot( [ $this->directory( 'album', [ $this->file( '0.jpg', 'zero' ), $this->file( 'Photo.jpg', 'first' ), $this->file( 'photo.jpg', 'second' ) ] ) ] );
		// The worker's clock shows the deadline of each tick: each tick runs one step, and the
		// reading of the folder for another spelling of photo.jpg ends before it reads an entry.
		$deadline                = microtime( true ) + 60.0;
		EquatingHost::$microtime = $deadline;
		$run                     = $this->start( $snapshot );
		try {
			for ( $ticks = 0; $ticks < 1000; ++$ticks ) {
				self::assertFalse( $run->advance( $deadline ), 'The restore staged both names.' );
			}
			self::fail( 'The restore did not make bounded forward progress.' );
		} catch ( StorageFailed $stopped ) {
			self::assertSame( 'staging_folder_unread', $stopped->context()['code'] ?? null );
			self::assertSame( 'staging_folder_unread', JobError::from_throwable( $stopped, JobType::Restore )->code );
			self::assertSame( 'An entry exists at the snapshot path "/album/photo.jpg" in the staging directory before the restore wrote it, and its folder could not be read to its end in this tick to find whether the file system takes that path for another of the snapshot.', $stopped->getMessage() );
		}
		// Nothing was written over the first file.
		self::assertSame( 'first', file_get_contents( $this->target . '/album/Photo.jpg' ) );
	}

	public function test_an_entry_that_a_reading_finds_before_the_deadline_of_the_tick_is_named(): void {
		$snapshot = $this->snapshot( [ $this->directory( 'album', [ $this->file( '0.jpg', 'zero' ), $this->file( 'Photo.jpg', 'first' ), $this->file( 'photo.jpg', 'second' ) ] ) ] );
		// The worker's clock shows a second before the deadline of the tick, which runs every
		// step and reads the folder to its end.
		$deadline                = microtime( true ) + 60.0;
		EquatingHost::$microtime = $deadline - 1.0;
		$run                     = $this->start( $snapshot );
		try {
			$run->advance( $deadline );
			self::fail( 'The restore staged both names.' );
		} catch ( StorageFailed $stopped ) {
			self::assertSame( 'staging_names_equated', $stopped->context()['code'] ?? null );
			self::assertSame( 'The file system of the staging directory takes the snapshot paths "/album/Photo.jpg" and "/album/photo.jpg" for one name.', $stopped->getMessage() );
		}
	}
}
