<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * What the staging of finished restores refuses (ADR 0040): a staging root that is a link, a
 * name that is not the ID of a job, a restore whose job document cannot be read, a files/ folder
 * that is not a directory of its own, staged files past their hours where retained files were not
 * asked for, and a removal that cannot take the lock that serialises it with the file jobs.
 */
final class StagingRefusalTest extends TestCase {

	private const float NO_DEADLINE = PHP_FLOAT_MAX;

	private string $directory;

	private string $restores;

	private JobStore $jobs;

	private FrozenClock $clock;

	private Staging $staging;

	/** Unix time at which the next job of a test is created; every job gets a minute of its own. */
	private int $created;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'staging-refusal' );
		$this->restores  = $this->directory . '/private/restores';
		mkdir( $this->restores, 0700, true );
		$this->clock   = new FrozenClock();
		$this->created = $this->clock->seconds - 3600;
		$this->jobs    = new JobStore( $this->directory . '/private/jobs', new Redactor(), new SystemRandom() );
		$this->staging = new Staging( $this->restores, $this->jobs, $this->clock );
	}

	protected function tearDown(): void {
		if ( is_link( $this->restores ) ) {
			unlink( $this->restores );
		}
		TempDir::remove( $this->directory );
	}

	/** A job that has ended, or with a state that is not terminal the one active job. */
	private function job( JobState $state, int $finished = 0, JobType $type = JobType::Restore ): Job {
		$job              = $this->jobs->create( $type, 'manual', $this->created );
		$this->created   += 60;
		$job->state       = $state;
		$job->finished_at = $finished;
		$this->jobs->save( $job );
		return $job;
	}

	/** A restore that ended at the given time in the given state, with its staging directory and report. */
	private function restored( int $finished, JobState $state = JobState::Succeeded ): Job {
		$job = $this->job( $state, $finished );
		mkdir( $this->restores . '/' . $job->id . '/files/site', 0700, true );
		file_put_contents( $this->restores . '/' . $job->id . '/files/site/one.txt', 'one!' );
		file_put_contents( $this->restores . '/' . $job->id . '/entries.jsonl', "{}\n" );
		return $job;
	}

	/** Reads and closes what open_download() opened. */
	private static function read( mixed $handle ): string {
		self::assertIsResource( $handle );
		$content = (string) stream_get_contents( $handle );
		fclose( $handle );
		return $content;
	}

	public function test_a_staging_root_that_is_a_link_is_neither_listed_nor_offered_nor_removed(): void {
		$job = $this->restored( $this->clock->seconds - 60 );
		// The folder of the stagings is moved aside, and a link to it takes its name.
		rename( $this->restores, $this->restores . '-real' );
		symlink( $this->restores . '-real', $this->restores );
		$calls = [
			'listing'    => fn () => $this->staging->listing( 24 ),
			'removing'   => fn () => $this->staging->removing( 24 ),
			'remove'     => fn () => $this->staging->remove( $job->id, self::NO_DEADLINE ),
			'remove_due' => fn () => $this->staging->remove_due( 24, self::NO_DEADLINE ),
		];
		foreach ( $calls as $name => $call ) {
			try {
				$call();
				self::fail( $name . ' went through a staging root that is a link.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'The staging root is a symbolic link.', $refused->getMessage(), $name );
			}
		}
		self::assertNull( $this->staging->files_directory( $job->id, 24 ) );
		self::assertNull( $this->staging->files_directory( $job->id, 24, true ) );
		self::assertNull( $this->staging->open_download( $job->id, 24, 'file', '/site/one.txt' ) );
		self::assertNull( $this->staging->open_download( $job->id, 24, 'report', '' ) );
		self::assertFileExists( $this->restores . '-real/' . $job->id . '/files/site/one.txt' );
	}

	public function test_a_staging_root_replaced_by_a_link_after_this_request_looked_at_it_offers_nothing(): void {
		$job = $this->restored( $this->clock->seconds - 60 );
		self::assertSame( realpath( $this->restores . '/' . $job->id . '/files' ), $this->staging->files_directory( $job->id, 24 ) );
		// This request looks at the folder, and another one replaces it with a link right after,
		// as a deploy script would: PHP's own rename() and unlink() would make this process
		// forget what it saw, another process's do not.
		self::assertFalse( is_link( $this->restores ) );
		$root = var_export( $this->restores, true );
		self::elsewhere( 'exit( rename( ' . $root . ', ' . $root . ' . "-real" ) && symlink( ' . $root . ' . "-real", ' . $root . ' ) ? 0 : 1 );' );

		self::assertNull( $this->staging->files_directory( $job->id, 24 ) );
	}

	public function test_a_staging_root_replaced_by_a_link_after_this_request_looked_at_it_is_not_listed(): void {
		// A staging whose job document was pruned with the old jobs, and no job document at all:
		// the list reads none before it looks at the staging root.
		$id = '20251231T230000Z-0a1b2c';
		mkdir( $this->restores . '/' . $id . '/files', 0700, true );
		file_put_contents( $this->restores . '/' . $id . '/entries.jsonl', "{}\n" );
		self::assertCount( 1, $this->staging->listing( 24 ) );
		self::assertFalse( is_link( $this->restores ) );
		$root = var_export( $this->restores, true );
		self::elsewhere( 'exit( rename( ' . $root . ', ' . $root . ' . "-real" ) && symlink( ' . $root . ' . "-real", ' . $root . ' ) ? 0 : 1 );' );

		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'The staging root is a symbolic link.' );
		$this->staging->listing( 24 );
	}

	/**
	 * Runs PHP code in a process of its own, as another request, and waits for it. The process
	 * writes to the test's own output, which it leaves empty unless it fails: reading a pipe of
	 * it, or opening a file for it, would make this process forget the status of the last path
	 * that it looked at, which these tests need it to keep.
	 */
	private static function elsewhere( string $code ): void {
		$process = proc_open( [ PHP_BINARY, '-n', '-r', $code ], [], $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ), 'The other process could not change the folder.' );
	}

	public function test_a_name_that_is_not_the_id_of_a_job_names_no_staging(): void {
		// A restore that failed leaves a tree with its report, which is no staging.
		$failed = $this->restored( $this->clock->seconds - 60, JobState::Failed );
		self::assertNull( $this->staging->files_directory( $failed->id, 48 ) );
		foreach ( [ $failed->id . '/.', $failed->id . '/files/..', $failed->id . '/', '../restores/' . $failed->id ] as $name ) {
			self::assertNull( $this->staging->files_directory( $name, 48 ), $name );
			self::assertNull( $this->staging->files_directory( $name, 48, true ), $name );
			self::assertNull( $this->staging->open_download( $name, 48, 'file', '/site/one.txt' ), $name );
			self::assertNull( $this->staging->open_download( $name, 48, 'report', '' ), $name );
		}
	}

	public function test_a_restore_whose_job_document_cannot_be_read_offers_nothing_and_one_whose_document_is_gone_offers_its_files(): void {
		$unreadable = $this->restored( $this->clock->seconds - 60 );
		$pruned     = $this->restored( $this->clock->seconds - 60 );
		// As a newer version of the plugin writes it: nothing proves how this restore ended.
		file_put_contents( $this->directory . '/private/jobs/' . $unreadable->id . '/job.json', (string) json_encode( [ 'schema' => Job::SCHEMA + 1 ] + $unreadable->to_array() ) );
		self::assertNull( $this->jobs->get( $unreadable->id ) );
		self::assertTrue( $this->jobs->has_document( $unreadable->id ) );
		self::assertNull( $this->staging->files_directory( $unreadable->id, 48 ) );
		self::assertNull( $this->staging->open_download( $unreadable->id, 48, 'report', '' ) );
		self::assertNull( $this->staging->open_download( $unreadable->id, 48, 'file', '/site/one.txt' ) );

		// A job document that was pruned with the old jobs: the report says that every file is
		// staged, and the staging is offered until the hours after the time in its ID are over.
		TempDir::remove( $this->directory . '/private/jobs/' . $pruned->id );
		self::assertFalse( $this->jobs->has_document( $pruned->id ) );
		self::assertSame( realpath( $this->restores . '/' . $pruned->id . '/files' ), $this->staging->files_directory( $pruned->id, 48 ) );
		self::assertSame( 'one!', self::read( $this->staging->open_download( $pruned->id, 48, 'file', '/site/one.txt' ) ) );
	}

	public function test_a_files_folder_that_is_a_link_or_a_file_is_not_offered(): void {
		$plain = $this->restored( $this->clock->seconds - 60 );
		self::assertSame( realpath( $this->restores . '/' . $plain->id . '/files' ), $this->staging->files_directory( $plain->id, 24 ) );

		$linked = $this->restored( $this->clock->seconds - 60 );
		$folder = $this->restores . '/' . $linked->id;
		rename( $folder . '/files', $folder . '/elsewhere' );
		symlink( $folder . '/elsewhere', $folder . '/files' );
		self::assertNull( $this->staging->files_directory( $linked->id, 24 ) );
		self::assertNull( $this->staging->files_directory( $linked->id, 24, true ) );

		$file = $this->restored( $this->clock->seconds - 60 );
		TempDir::remove( $this->restores . '/' . $file->id . '/files' );
		file_put_contents( $this->restores . '/' . $file->id . '/files', 'not a folder' );
		self::assertNull( $this->staging->files_directory( $file->id, 24 ) );
	}

	public function test_staged_files_past_their_hours_that_an_undo_keeps_are_offered_only_where_retained_files_are_asked_for(): void {
		$restore = $this->restored( $this->clock->seconds - 25 * 3600 );
		// An apply of it that ended a moment ago and attempted a change: its undo needs the files.
		$apply       = $this->job( JobState::Succeeded, $this->clock->seconds - 30, JobType::Apply );
		$apply->data = [ 'restore' => $restore->id ];
		$this->jobs->save( $apply );
		mkdir( $this->jobs->directory( $apply ) . '/undo', 0700 );
		file_put_contents( $this->jobs->directory( $apply ) . '/undo/attempted', '1' );

		// The command line's preview asks without the retained files: none are offered.
		self::assertNull( $this->staging->files_directory( $restore->id, 24 ) );
		self::assertNull( $this->staging->open_download( $restore->id, 24, 'report', '' ) );
		self::assertSame( realpath( $this->restores . '/' . $restore->id . '/files' ), $this->staging->files_directory( $restore->id, 24, true ) );
		self::assertSame( "{}\n", self::read( $this->staging->open_download( $restore->id, 24, 'report', '', true ) ) );
	}

	public function test_a_removal_that_cannot_take_the_staging_lock_removes_nothing(): void {
		$expired = $this->restored( $this->clock->seconds - 25 * 3600 );
		mkdir( $this->restores . '/' . $expired->id . '/plans/20260101T000000Z-0a1b2c', 0700, true );
		// The name of the lock that serialises removals with the start of the file jobs is taken
		// by a folder: no request can hold it.
		mkdir( $this->directory . '/private/staging.lock' );
		$calls = [
			'remove'      => fn () => $this->staging->remove( $expired->id, self::NO_DEADLINE ),
			'remove_due'  => fn () => $this->staging->remove_due( 24, self::NO_DEADLINE ),
			'remove_plan' => fn () => $this->staging->remove_plan( $expired->id, '20260101T000000Z-0a1b2c', self::NO_DEADLINE ),
		];
		foreach ( $calls as $name => $call ) {
			try {
				$call();
				self::fail( $name . ' ran without the staging lock.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'The exclusive file lock could not be acquired.', $refused->getMessage(), $name );
			}
		}
		self::assertFileExists( $this->restores . '/' . $expired->id . '/files/site/one.txt' );
		self::assertDirectoryExists( $this->restores . '/' . $expired->id . '/plans/20260101T000000Z-0a1b2c' );
	}

	public function test_the_refusal_to_remove_the_staging_of_a_running_restore_names_the_job(): void {
		$job = $this->job( JobState::Running );
		mkdir( $this->restores . '/' . $job->id . '/files', 0700, true );
		try {
			$this->staging->remove( $job->id, self::NO_DEADLINE );
			self::fail( 'The staging of a running restore was removed.' );
		} catch ( JobConflict $conflict ) {
			self::assertSame( [ 'job' => $job->id ], $conflict->context() );
		}
		self::assertDirectoryExists( $this->restores . '/' . $job->id . '/files' );
	}

	public function test_a_job_whose_document_cannot_be_read_is_named_also_where_nothing_is_staged_for_it(): void {
		$job = $this->job( JobState::Succeeded, $this->clock->seconds );
		file_put_contents( $this->directory . '/private/jobs/' . $job->id . '/job.json', '{' );
		try {
			$this->staging->remove( $job->id, self::NO_DEADLINE );
			self::fail( 'A job that cannot be read was answered as one without staging.' );
		} catch ( JobConflict $conflict ) {
			self::assertSame( [ 'job_unreadable', $job->id ], [ JobError::from_throwable( $conflict )->code, $conflict->context()['job'] ?? null ] );
		}
	}

	public function test_without_the_private_directory_nothing_is_removed_and_a_malformed_id_is_still_refused(): void {
		$staging = new Staging( $this->directory . '/absent/restores', $this->jobs, $this->clock );
		self::assertSame(
			[
				'removed' => 0,
				'pending' => 0,
				'failed'  => 0,
			],
			$staging->remove_due( 24, self::NO_DEADLINE )
		);
		try {
			$staging->remove( 'latest', self::NO_DEADLINE );
			self::fail( 'Only the ID of a job names a staging directory.' );
		} catch ( InvalidArgument $refused ) {
			self::assertSame( 'invalid_job_id', $refused->context()['code'] ?? null );
		}
	}

	public function test_a_staging_root_that_cannot_be_listed_is_a_failure_of_its_own(): void {
		$this->restored( $this->clock->seconds - 60 );
		chmod( $this->restores, 0300 );
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			if ( is_readable( $this->restores ) ) {
				self::markTestSkipped( 'This user bypasses directory permissions.' );
			}
			$calls = [
				'listing'    => fn () => $this->staging->listing( 24 ),
				'remove_due' => fn () => $this->staging->remove_due( 24, self::NO_DEADLINE ),
			];
			foreach ( $calls as $name => $call ) {
				try {
					$call();
					self::fail( $name . ' took a folder that cannot be listed for an empty one.' );
				} catch ( StorageFailed $refused ) {
					self::assertSame( 'The staging directories could not be listed.', $refused->getMessage(), $name );
				}
			}
		} finally {
			restore_error_handler();
			chmod( $this->restores, 0700 );
		}
	}
}
