<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\StagedRestore;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Support\Clock;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\SteppingClock;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\UserSpaceFiles;
use PHPUnit\Framework\TestCase;

/**
 * How staging is removed (ADR 0040): the private data of one preview, what a pass of the expiry
 * counts as removed, left for later or failed, what another request removes meanwhile, how a
 * large folder is read, and when a deadline has come.
 */
final class StagingRemovalTest extends TestCase {

	private const float NO_DEADLINE = PHP_FLOAT_MAX;

	private const array NONE = [
		'removed' => 0,
		'pending' => 0,
		'failed'  => 0,
	];

	private string $directory;

	private string $restores;

	private JobStore $jobs;

	private FrozenClock $clock;

	private Staging $staging;

	/** Unix time at which the next job of a test is created; every job gets a minute of its own. */
	private int $created;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'staging-removal' );
		$this->restores  = $this->directory . '/private/restores';
		mkdir( $this->restores, 0700, true );
		$this->clock   = new FrozenClock();
		$this->created = $this->clock->seconds - 3 * 86400;
		$this->jobs    = new JobStore( $this->directory . '/private/jobs', new Redactor(), new SystemRandom() );
		$this->staging = new Staging( $this->restores, $this->jobs, $this->clock );
	}

	protected function tearDown(): void {
		UserSpaceFiles::disable();
		if ( is_dir( $this->restores ) ) {
			chmod( $this->restores, 0700 );
		}
		TempDir::remove( $this->directory );
	}

	/** A job that has ended. */
	private function job( JobState $state, int $finished, JobType $type = JobType::Restore ): Job {
		$job              = $this->jobs->create( $type, 'manual', $this->created );
		$this->created   += 60;
		$job->state       = $state;
		$job->finished_at = $finished;
		$this->jobs->save( $job );
		return $job;
	}

	/** A restore that succeeded at the given time, with its staging directory. */
	private function restored( int $finished ): Job {
		$job = $this->job( JobState::Succeeded, $finished );
		$this->stage( $this->restores . '/' . $job->id );
		return $job;
	}

	/** Three files in two folders and a report, as a restore leaves them. */
	private function stage( string $path ): void {
		mkdir( $path . '/files/site/deep', 0700, true );
		file_put_contents( $path . '/files/site/one.txt', 'one!' );
		file_put_contents( $path . '/files/site/two.txt', 'two!' );
		file_put_contents( $path . '/files/site/deep/three.txt', 'four' );
		file_put_contents( $path . '/entries.jsonl', "{}\n" );
	}

	/** @return list<string> Names in restores/, sorted. */
	private function names(): array {
		$names = array_values( array_diff( (array) scandir( $this->restores ), [ '.', '..' ] ) );
		sort( $names, SORT_STRING );
		return $names;
	}

	/** @return list<string> Job IDs that the list shows. */
	private function listed( int $hours = 24 ): array {
		return array_map( static fn ( StagedRestore $restore ): string => $restore->job, $this->staging->listing( $hours ) );
	}

	public function test_the_removal_of_a_preview_s_data_takes_one_preview_of_one_restore(): void {
		$restore = $this->restored( $this->clock->seconds - 60 );
		$plans   = $this->restores . '/' . $restore->id . '/plans';
		foreach ( [ '20251231T221345Z-0a1b2c', '20251231T221445Z-0a1b2d' ] as $plan ) {
			mkdir( $plans . '/' . $plan, 0700, true );
			file_put_contents( $plans . '/' . $plan . '/plan.bin', 'rows' );
		}
		// What is not the identity of a job is refused before anything is removed, whichever of
		// the two it is: a plan of ".." would be the staging itself.
		$refused = [
			[ '..', '20251231T221345Z-0a1b2c' ],
			[ $restore->id, '..' ],
			[ $restore->id, '' ],
			[ '../jobs', '20251231T221345Z-0a1b2c' ],
			[ $restore->id . '/plans', '20251231T221345Z-0a1b2c' ],
		];
		foreach ( $refused as [ $id, $plan ] ) {
			try {
				$this->staging->remove_plan( $id, $plan, self::NO_DEADLINE );
				self::fail( 'A preview was removed under the identity ' . $id . ' / ' . $plan . '.' );
			} catch ( StorageFailed $refusal ) {
				self::assertSame( 'The preview has an invalid storage identity.', $refusal->getMessage() );
			}
		}
		self::assertFileExists( $this->restores . '/' . $restore->id . '/files/site/one.txt' );
		self::assertFileExists( $plans . '/20251231T221345Z-0a1b2c/plan.bin' );

		self::assertTrue( $this->staging->remove_plan( $restore->id, '20251231T221345Z-0a1b2c', self::NO_DEADLINE ) );
		self::assertDirectoryDoesNotExist( $plans . '/20251231T221345Z-0a1b2c' );
		self::assertFileExists( $plans . '/20251231T221445Z-0a1b2d/plan.bin', 'The other preview of the restore keeps its data.' );
		self::assertFileExists( $this->restores . '/' . $restore->id . '/files/site/one.txt' );

		// A restore without preview data has nothing to remove.
		$other = $this->restored( $this->clock->seconds - 60 );
		self::assertTrue( $this->staging->remove_plan( $other->id, '20251231T221345Z-0a1b2c', self::NO_DEADLINE ) );
	}

	public function test_a_due_staging_waits_while_an_earlier_removal_under_its_name_is_deleted(): void {
		$older = $this->restored( $this->clock->seconds - 2 * 86400 );
		$newer = $this->restored( $this->clock->seconds - 2 * 86400 );
		// What an earlier removal under the newer one's name left, still to be deleted.
		$this->stage( $this->restores . '/' . Staging::REMOVING . $newer->id );

		self::assertSame(
			[
				'removed' => 2,
				'pending' => 1,
				'failed'  => 0,
			],
			$this->staging->remove_due( 24, self::NO_DEADLINE )
		);
		// The newer one is set aside by the next pass, once its place is free.
		self::assertSame( [ $newer->id ], $this->names() );
		self::assertSame( array_merge( self::NONE, [ 'removed' => 1 ] ), $this->staging->remove_due( 24, self::NO_DEADLINE ) );
		self::assertSame( [], $this->names() );
		self::assertNotNull( $this->jobs->get( $older->id ) );
	}

	public function test_a_staging_that_cannot_be_set_aside_is_a_failed_removal_that_names_its_job(): void {
		$expired = $this->restored( $this->clock->seconds - 2 * 86400 );
		// The folder of the stagings may not be written: no name in it can change.
		chmod( $this->restores, 0500 );
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			if ( is_writable( $this->restores ) ) {
				self::markTestSkipped( 'This user bypasses directory permissions.' );
			}
			self::assertSame( array_merge( self::NONE, [ 'failed' => 1 ] ), $this->staging->remove_due( 24, self::NO_DEADLINE ) );
			try {
				$this->staging->remove( $expired->id, self::NO_DEADLINE );
				self::fail( 'A staging that could not be set aside counted as removed.' );
			} catch ( StorageFailed $failure ) {
				self::assertSame( 'A staging directory could not be set aside for its removal.', $failure->getMessage() );
				self::assertSame( $expired->id, $failure->context()['job'] ?? null );
			}
		} finally {
			restore_error_handler();
			chmod( $this->restores, 0700 );
		}
		self::assertSame( [ $expired->id ], $this->names() );
		self::assertFileExists( $this->restores . '/' . $expired->id . '/files/site/one.txt' );
	}

	public function test_a_staging_that_another_request_removed_meanwhile_counts_as_removed(): void {
		$job     = $this->restored( $this->clock->seconds - 60 );
		$aside   = $this->restores . '/' . Staging::REMOVING . $job->id;
		$staging = $this->restores . '/' . $job->id;
		// An earlier removal under its name left a folder, which goes first.
		mkdir( $aside . '/left', 0700, true );
		file_put_contents( $aside . '/left/file.txt', 'left' );
		$removed = false;
		UserSpaceFiles::enable(
			'',
			'',
			static function ( string $path ) use ( $aside, $staging, &$removed ): void {
				if ( ! $removed && $path === $aside . '/left' ) {
					// While this request deletes that folder, another one removes the staging.
					$removed = true;
					TempDir::remove( $staging );
				}
			}
		);
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			$gone = $this->staging->remove( $job->id, self::NO_DEADLINE );
		} finally {
			restore_error_handler();
			UserSpaceFiles::disable();
		}
		self::assertTrue( $removed );
		self::assertTrue( $gone );
		self::assertSame( [], $this->names() );
	}

	public function test_a_removal_that_cannot_finish_an_earlier_one_under_the_same_name_in_time_keeps_the_staging_listed(): void {
		$job   = $this->restored( $this->clock->seconds - 60 );
		$aside = $this->restores . '/' . Staging::REMOVING . $job->id;
		mkdir( $aside, 0700 );
		for ( $number = 0; $number < 30; ++$number ) {
			file_put_contents( $aside . '/left-' . $number . '.txt', 'left' );
		}
		// Every look at this clock takes a second, so a deadline is reached after as many entries.
		$ticking = new class( $this->clock->seconds ) implements Clock {

			public function __construct( public int $seconds ) {
			}

			public function now(): array {
				return [ $this->seconds++, 0 ];
			}
		};
		$staging = new Staging( $this->restores, $this->jobs, $ticking );

		self::assertFalse( $staging->remove( $job->id, (float) ( $ticking->seconds + 10 ) ) );
		self::assertDirectoryExists( $this->restores . '/' . $job->id, 'The staging is not set aside while its place is taken.' );
		self::assertSame( [ $job->id ], $this->listed() );
		self::assertDirectoryExists( $aside );
		self::assertTrue( $this->staging->remove( $job->id, self::NO_DEADLINE ) );
		self::assertSame( [], $this->names() );
	}

	public function test_a_folder_is_read_256_names_at_a_time(): void {
		$job    = $this->restored( $this->clock->seconds - 60 );
		$folder = $this->restores . '/' . $job->id . '/files/many';
		mkdir( $folder, 0700 );
		for ( $number = 0; $number < 257; ++$number ) {
			touch( $folder . '/file-' . $number );
		}
		$listings = 0;
		$aside    = $this->restores . '/' . Staging::REMOVING . $job->id . '/files/many';
		UserSpaceFiles::enable(
			'',
			'',
			static function ( string $path ) use ( $aside, &$listings ): void {
				$listings += $path === $aside ? 1 : 0;
			}
		);
		try {
			self::assertTrue( $this->staging->remove( $job->id, self::NO_DEADLINE ) );
		} finally {
			UserSpaceFiles::disable();
		}
		// 256 names, then the last one, then a reading that finds the folder empty.
		self::assertSame( 3, $listings );
		self::assertSame( [], $this->names() );
	}

	public function test_a_folder_that_another_request_removes_while_it_is_emptied_counts_as_removed(): void {
		$job      = $this->restored( $this->clock->seconds - 60 );
		$deep     = $this->restores . '/' . Staging::REMOVING . $job->id . '/files/site/deep';
		$listings = 0;
		UserSpaceFiles::enable(
			'',
			'',
			static function ( string $path ) use ( $deep, &$listings ): void {
				if ( $path === $deep && 2 === ++$listings ) {
					// Its last name is deleted; before it is read again, another request removes it.
					rmdir( $deep );
				}
			}
		);
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			$gone = $this->staging->remove( $job->id, self::NO_DEADLINE );
		} finally {
			restore_error_handler();
			UserSpaceFiles::disable();
		}
		self::assertSame( 2, $listings );
		self::assertTrue( $gone );
		self::assertSame( [], $this->names() );
	}

	public function test_a_file_that_another_request_removes_right_after_it_was_looked_at_counts_as_removed(): void {
		$job     = $this->restored( $this->clock->seconds - 60 );
		$file    = $this->restores . '/' . Staging::REMOVING . $job->id . '/files/site/one.txt';
		$removed = false;
		UserSpaceFiles::enable(
			'',
			'',
			null,
			null,
			static function ( string $path ) use ( $file, &$removed ): void {
				// PHP keeps what the first look found for the next ones, which do not reach the
				// wrapper: right after that look, another request removes the file.
				if ( ! $removed && $path === $file ) {
					$removed = unlink( $file );
				}
			}
		);
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			$gone = $this->staging->remove( $job->id, self::NO_DEADLINE );
		} finally {
			restore_error_handler();
			UserSpaceFiles::disable();
		}
		self::assertTrue( $removed );
		self::assertTrue( $gone );
		self::assertSame( [], $this->names() );
	}

	public function test_the_count_of_an_apply_that_another_request_removes_right_after_it_was_looked_at_ends_its_window_all_the_same(): void {
		$apply = $this->job( JobState::Succeeded, $this->clock->seconds - 2 * 86400, JobType::Apply );
		$undo  = $this->jobs->directory( $apply ) . '/undo';
		mkdir( $undo . '/item-0', 0700, true );
		file_put_contents( $undo . '/item-0/entry.json', '{}' );
		file_put_contents( $undo . '/attempted', '1' );
		$removed = false;
		UserSpaceFiles::enable(
			'',
			'',
			null,
			null,
			static function ( string $path ) use ( $undo, &$removed ): void {
				// The first look at the count is the expiry's own: right after it, another request
				// removes the count.
				if ( ! $removed && $path === $undo . '/attempted' ) {
					$removed = unlink( $undo . '/attempted' );
				}
			}
		);
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			$report = $this->staging->remove_due( 24, self::NO_DEADLINE );
		} finally {
			restore_error_handler();
			UserSpaceFiles::disable();
		}
		self::assertTrue( $removed );
		self::assertSame( self::NONE, $report );
		self::assertDirectoryDoesNotExist( $undo );
	}

	public function test_the_deadline_counts_the_nanoseconds_of_the_clock(): void {
		$this->restored( $this->clock->seconds - 2 * 86400 );
		// Half a second into the clock's second.
		$clock   = new FrozenClock( $this->clock->seconds, 500000000 );
		$staging = new Staging( $this->restores, $this->jobs, $clock );

		// A deadline a quarter of a second into it has passed: what is due is set aside, and the
		// deletion waits.
		self::assertSame( array_merge( self::NONE, [ 'pending' => 1 ] ), $staging->remove_due( 24, $clock->seconds + 0.25 ) );
		self::assertCount( 1, $this->names() );
		// One three quarters into it has not.
		self::assertSame( array_merge( self::NONE, [ 'removed' => 1 ] ), $staging->remove_due( 24, $clock->seconds + 0.75 ) );
		self::assertSame( [], $this->names() );
	}

	public function test_a_pass_that_runs_out_of_time_with_the_file_jobs_looks_at_no_further_one(): void {
		// Four previews that ended: the expiry looks at each file job until its deadline.
		for ( $number = 0; $number < 4; ++$number ) {
			$this->job( JobState::Succeeded, $this->clock->seconds - 7200, JobType::FilePlan );
		}
		// Every reading of this clock is a second after the one before; the first is T.
		$start = $this->clock->seconds;
		$clock = new SteppingClock( $start - 1.0, 1.0 );
		// A staging whose hours end at T + 4.
		$job     = $this->restored( $start + 4 - 24 * 3600 );
		$staging = new Staging( $this->restores, $this->jobs, $clock );

		// The pass reads the clock at T when it begins, at T + 1 for the first preview and at
		// T + 2 for the second, when its deadline of T + 1.5 has passed: it stops there and finds
		// the staging at T + 3, a second before its end. A pass that went on reading the clock for
		// every later preview would find it at T + 5, expired, and set it aside.
		self::assertSame( self::NONE, $staging->remove_due( 24, $start + 1.5 ) );
		self::assertSame( [ $job->id ], $this->names() );
	}
}
