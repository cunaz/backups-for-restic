<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\DirectorySpellings;
use BackupsForRestic\Restore\FileWorkPending;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The reading of a wide folder's names against the worker's clock (DirectorySpellings). PHP gives
 * a folder's change time in whole seconds, so a reading begins only once the second of the last
 * change has passed: a worker in that second sleeps through what is left of it where its tick has
 * time for that, at most a second, and otherwise waits for the next tick, a change time a second
 * ahead of its clock as well, and one more than a second ahead, as a file system with a clock of
 * its own can give, is refused. A tick reads 64 names at a time until its deadline.
 *
 * Each test runs in a process of its own, whose worker clock is the time that the test sets
 * (tests/Fixtures/restore-file-host.php): the file system's clock cannot be set. There a sleep
 * moves the worker's clock on instead of passing time, and the test reads the sleeps asked for.
 */
final class DirectorySpellingsHostTest extends TestCase {

	private string $root;
	private string $folder;
	private string $workspace;
	private int $changed;

	protected function setUp(): void {
		$this->root      = TempDir::create( 'directory-spellings-host' );
		$this->folder    = $this->root . '/names';
		$this->workspace = $this->root . '/private';
		mkdir( $this->folder, 0700 );
		mkdir( $this->workspace, 0700 );
		for ( $number = 0; $number < 130; ++$number ) {
			touch( $this->folder . '/photo-' . $number );
		}
		clearstatcache();
		$this->changed = (int) filectime( $this->folder );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/**
	 * Sets the worker's clock in this process: the second that time() shows and, if given, the time
	 * that microtime( true ) shows.
	 */
	private static function clock( int $second, ?float $micro = null ): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/restore-file-host.php';
		// Infection ends a mutant's PHPUnit process at its timeout, but not this process of the
		// test's own: a loop that a mutant makes endless ends here after 10 s of CPU time.
		set_time_limit( 10 );
		$GLOBALS['backups_for_restic_file_host']['time'] = $second;
		if ( null !== $micro ) {
			$GLOBALS['backups_for_restic_file_host']['microtime'] = $micro;
		}
	}

	#[RunInSeparateProcess]
	public function test_a_change_time_more_than_a_second_ahead_of_the_worker_clock_is_refused(): void {
		self::clock( $this->changed - 2 );
		try {
			( new DirectorySpellings( $this->workspace, 0 ) )->unique( $this->folder, 'photo-1' );
			self::fail( 'A folder whose change time is ahead of the worker clock was read.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The directory change timestamp is unavailable or ahead of the worker clock.', $refused->getMessage() );
		}
		// An undo review keeps the entry instead: another spelling may be there.
		self::assertFalse( ( new DirectorySpellings( $this->workspace, 0, true ) )->unique( $this->folder, 'photo-1' ) );
	}

	#[RunInSeparateProcess]
	public function test_a_change_time_a_second_ahead_of_the_worker_clock_waits_for_the_next_tick(): void {
		self::clock( $this->changed - 1 );
		try {
			( new DirectorySpellings( $this->workspace, 0 ) )->unique( $this->folder, 'photo-1' );
			self::fail( 'A folder was read before the second of its last change had passed.' );
		} catch ( FileWorkPending ) {
			// A tick whose deadline has passed does not sleep.
			self::assertSame( [], $GLOBALS['backups_for_restic_file_host']['sleeps'] ?? [] );
			self::assertTrue( ( new DirectorySpellings( $this->workspace, 0 ) )->known( $this->folder ) );
		}
		self::clock( $this->changed + 1 );
		self::assertTrue( ( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, 'photo-1' ) );
	}

	#[RunInSeparateProcess]
	public function test_a_reading_in_the_second_of_the_last_change_waits_for_the_next_tick_without_sleeping_past_that_second(): void {
		// The worker's clock shows the second of the folder's last change, and to the microtime the
		// end of that second; the tick has time for every name.
		self::clock( $this->changed, $this->changed + 1.0 );
		try {
			( new DirectorySpellings( $this->workspace, $this->changed + 100.0 ) )->unique( $this->folder, 'photo-1' );
			self::fail( 'A folder was read in the second of its last change.' );
		} catch ( FileWorkPending ) {
			// Nothing is left of that second to sleep through, and nothing of the folder was read.
			self::assertSame( 0, array_sum( $GLOBALS['backups_for_restic_file_host']['sleeps'] ?? [] ) );
			$checkpoint = glob( $this->workspace . '/spell-*.head' );
			self::assertIsArray( $checkpoint );
			self::assertSame( 0, unpack( 'V', (string) file_get_contents( $checkpoint[0] ), 10 + 32 + 16 )[1] ?? null );
		}
		self::clock( $this->changed + 1 );
		self::assertTrue( ( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, 'photo-1' ) );
		self::assertFalse( ( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, 'PHOTO-1' ) );
	}

	#[RunInSeparateProcess]
	public function test_a_reading_late_in_the_second_of_the_last_change_sleeps_to_its_end_and_reads_in_that_tick(): void {
		// A quarter of the second is left, and the tick has time for it and for every name.
		self::clock( $this->changed, $this->changed + 0.75 );
		self::assertTrue( ( new DirectorySpellings( $this->workspace, $this->changed + 100.0 ) )->unique( $this->folder, 'photo-1' ) );
		self::assertSame( [ 250000 ], $GLOBALS['backups_for_restic_file_host']['sleeps'] ?? null );
	}

	#[RunInSeparateProcess]
	public function test_a_change_time_a_second_ahead_of_the_worker_clock_sleeps_at_most_a_second(): void {
		// The worker's clock shows half a second before the second of the change, a second and a
		// half before its end: the worker sleeps a second and then waits for the next tick.
		self::clock( $this->changed - 1, $this->changed - 0.5 );
		try {
			( new DirectorySpellings( $this->workspace, $this->changed + 100.0 ) )->unique( $this->folder, 'photo-1' );
			self::fail( 'A folder was read before the second of its last change had passed.' );
		} catch ( FileWorkPending ) {
			self::assertSame( [ 1000000 ], $GLOBALS['backups_for_restic_file_host']['sleeps'] ?? null );
		}
	}

	#[RunInSeparateProcess]
	public function test_a_tick_ends_at_its_deadline_after_64_names(): void {
		// The worker's clock stands at the deadline.
		self::clock( $this->changed + 1, 1767225600.5 );
		try {
			( new DirectorySpellings( $this->workspace, 1767225600.5 ) )->unique( $this->folder, 'photo-1' );
			self::fail( 'A tick whose deadline had come read all 132 names.' );
		} catch ( FileWorkPending ) {
			$checkpoint = glob( $this->workspace . '/spell-*.head' );
			self::assertIsArray( $checkpoint );
			self::assertCount( 1, $checkpoint );
			// 64 names are counted in the checkpoint, after the magic, the identity and the salt.
			self::assertSame( 64, unpack( 'V', (string) file_get_contents( $checkpoint[0] ), 10 + 32 + 16 )[1] ?? null );
		}
		self::assertTrue( ( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, 'photo-1' ) );
	}
}
