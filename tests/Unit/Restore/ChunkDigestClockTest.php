<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ChunkDigest;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The block digest against the worker's clock. PHP gives a file's change time in whole seconds,
 * so a prefix read in the second of the file's last change is not trusted by a later tick: that
 * tick waits for the second to pass and then reads from the start. A change time more than a
 * second ahead of the worker's clock, as a file system with a clock of its own can give, is
 * refused.
 *
 * Each test runs in a process of its own, whose worker clock is the second the test sets
 * (tests/Fixtures/restore-file-host.php): the file system's clock cannot be set.
 */
final class ChunkDigestClockTest extends TestCase {

	private string $directory;
	private string $path;
	private int $changed;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'chunk-clock' );
		$this->path      = $this->directory . '/file';
		file_put_contents( $this->path, str_repeat( 'a', 2 * ChunkDigest::BLOCK + 1 ) );
		clearstatcache();
		$this->changed = (int) filectime( $this->path );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/** Sets the second that the worker's clock shows in this process. */
	private static function clock( int $second ): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/restore-file-host.php';
		// Infection ends a mutant's PHPUnit process at its timeout, but not this process of the
		// test's own: a loop that a mutant makes endless ends here after 10 s of CPU time.
		set_time_limit( 10 );
		$GLOBALS['backups_for_restic_file_host']['time'] = $second;
	}

	/**
	 * The cursor of a first block read in the second of the file's last change.
	 *
	 * @return array<string, mixed>
	 */
	private function prefix(): array {
		self::clock( $this->changed );
		$cursor = [];
		self::assertNull( ChunkDigest::advance( $this->path, 0.0, $cursor ) );
		self::assertSame( ChunkDigest::BLOCK, $cursor['offset'] );
		return $cursor;
	}

	#[RunInSeparateProcess]
	public function test_a_prefix_read_in_the_second_of_the_last_change_waits_for_that_second_to_pass(): void {
		$cursor = $this->prefix();
		// A later change in the same second would keep every value that PHP reports.
		self::assertFalse( $cursor['stable'] );
		// A tick in that second neither reads on nor starts over.
		$waiting = $cursor;
		self::assertNull( ChunkDigest::advance( $this->path, INF, $waiting ) );
		self::assertSame( $cursor, $waiting );
		// Once it has passed, the next tick reads the file from its start.
		self::clock( $this->changed + 1 );
		$fresh  = [];
		$digest = ChunkDigest::advance( $this->path, INF, $fresh );
		self::assertTrue( $fresh['stable'] );
		self::assertSame( $digest, ChunkDigest::advance( $this->path, INF, $cursor ) );
	}

	#[RunInSeparateProcess]
	public function test_a_change_time_more_than_a_second_ahead_of_the_worker_clock_is_refused(): void {
		$cursor = $this->prefix();
		// One second ahead: as within the second of the change, the tick waits.
		self::clock( $this->changed - 1 );
		$waiting = $cursor;
		self::assertNull( ChunkDigest::advance( $this->path, INF, $waiting ) );
		self::assertSame( $cursor, $waiting );
		// Two seconds ahead: the clocks disagree, and nothing tells when the prefix is stable.
		self::clock( $this->changed - 2 );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'The file change timestamp is ahead of the worker clock.' );
		ChunkDigest::advance( $this->path, INF, $cursor );
	}
}
