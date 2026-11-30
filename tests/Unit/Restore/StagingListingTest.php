<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\StagedRestore;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * How the list of stagings describes a finished restore (ADR 0040): the hours it is kept, its
 * end, the sole file of a selection, the counts of its result and the time in its ID, and which
 * names of restores/ the list and the expiry take for theirs.
 */
final class StagingListingTest extends TestCase {

	private const float NO_DEADLINE = PHP_FLOAT_MAX;

	private string $directory;

	private string $restores;

	private JobStore $jobs;

	private FrozenClock $clock;

	private Staging $staging;

	/** Unix time at which the next job of a test is created; every job gets a minute of its own. */
	private int $created;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'staging-listing' );
		$this->restores  = $this->directory . '/private/restores';
		mkdir( $this->restores, 0700, true );
		$this->clock   = new FrozenClock();
		$this->created = $this->clock->seconds - 3 * 86400;
		$this->jobs    = new JobStore( $this->directory . '/private/jobs', new Redactor(), new SystemRandom() );
		$this->staging = new Staging( $this->restores, $this->jobs, $this->clock );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/**
	 * A job in a state, with a staging directory unless it is not a restore.
	 *
	 * @param array<string, int|string|bool|null> $result
	 * @param array<string, mixed>                $data
	 */
	private function restore( JobState $state, int $finished, array $result = [], array $data = [] ): Job {
		$job              = $this->jobs->create( JobType::Restore, 'manual', $this->created );
		$this->created   += 60;
		$job->state       = $state;
		$job->finished_at = $finished;
		$job->result      = $result;
		$job->data        = $data;
		$this->jobs->save( $job );
		$this->stage( $job->id );
		return $job;
	}

	/** A staging directory with two files and the report. */
	private function stage( string $id ): void {
		mkdir( $this->restores . '/' . $id . '/files/site', 0700, true );
		file_put_contents( $this->restores . '/' . $id . '/files/site/one.txt', 'one!' );
		file_put_contents( $this->restores . '/' . $id . '/files/site/two.txt', 'two!' );
		file_put_contents( $this->restores . '/' . $id . '/entries.jsonl', "{}\n" );
	}

	/** @return list<string> Job IDs that the list shows. */
	private function listed( int $hours = 24 ): array {
		return array_map( static fn ( StagedRestore $restore ): string => $restore->job, $this->staging->listing( $hours ) );
	}

	/** @return list<string> Names in restores/, sorted. */
	private function names(): array {
		$names = array_values( array_diff( (array) scandir( $this->restores ), [ '.', '..' ] ) );
		sort( $names, SORT_STRING );
		return $names;
	}

	public function test_an_hour_count_below_one_keeps_a_staging_for_one_hour(): void {
		$job = $this->restore( JobState::Succeeded, $this->clock->seconds - 60 );
		foreach ( [ 0, -24 ] as $hours ) {
			$listed = $this->staging->listing( $hours );
			self::assertSame( [ $job->id ], array_map( static fn ( StagedRestore $restore ): string => $restore->job, $listed ), (string) $hours );
			self::assertSame( $this->clock->seconds - 60 + 3600, $listed[0]->expires, (string) $hours );
		}
		$this->clock->advance( 3600 );
		self::assertSame( [], $this->listed( 0 ) );
	}

	public function test_a_restore_whose_document_names_no_end_expires_by_the_time_in_its_id(): void {
		$job = $this->restore( JobState::Succeeded, 0 );
		// Created three days before the frozen clock: listed only with hours that reach past that.
		self::assertSame( [], $this->listed( 24 ) );
		$listed = $this->staging->listing( 96 );
		self::assertCount( 1, $listed );
		self::assertSame( $job->id, $listed[0]->job );
		self::assertNull( $listed[0]->finished );
		self::assertSame( $this->clock->seconds - 3 * 86400 + 96 * 3600, $listed[0]->expires );
	}

	public function test_only_a_selection_of_one_path_names_its_sole_file(): void {
		$one   = $this->restore( JobState::Succeeded, $this->clock->seconds - 60, [], [ 'paths' => [ '/site/one.txt' ] ] );
		$two   = $this->restore( JobState::Succeeded, $this->clock->seconds - 60, [], [ 'paths' => [ '/site/one.txt', '/site/two.txt' ] ] );
		$files = [];
		foreach ( $this->staging->listing( 24 ) as $restore ) {
			$files[ $restore->job ] = $restore->file;
		}
		self::assertSame( '/site/one.txt', $files[ $one->id ] );
		self::assertArrayHasKey( $two->id, $files );
		self::assertNull( $files[ $two->id ] );
	}

	public function test_a_restore_that_staged_nothing_is_listed_with_counts_of_zero(): void {
		$this->restore(
			JobState::Succeeded,
			$this->clock->seconds - 60,
			[
				'files' => 0,
				'bytes' => 0,
			]
		);
		$listed = $this->staging->listing( 24 );
		self::assertCount( 1, $listed );
		self::assertSame( 0, $listed[0]->files );
		self::assertSame( 0, $listed[0]->bytes );
	}

	public function test_a_staging_whose_job_document_is_gone_expires_by_the_time_in_its_id_to_the_second(): void {
		// Created at 2025-12-31T22:13:45Z, 1 h 46 min 15 s before the frozen clock's
		// 2026-01-01T00:00:00Z: hours, minutes and seconds each have digits of their own.
		$id = '20251231T221345Z-0a1b2c';
		$this->stage( $id );
		$listed = $this->staging->listing( 24 );
		self::assertCount( 1, $listed );
		self::assertSame( $this->clock->seconds - ( 3600 + 46 * 60 + 15 ) + 24 * 3600, $listed[0]->expires );
	}

	public function test_names_that_only_look_like_removals_or_jobs_are_not_this_class_s_to_judge(): void {
		$id = '20251231T221345Z-0a1b2c';
		foreach ( [ Staging::REMOVING . 'notes', Staging::REMOVING . $id . '.old', '0123456789' . $id, 'removing-' . $id ] as $name ) {
			mkdir( $this->restores . '/' . $name . '/files', 0700, true );
		}
		$before = $this->names();

		self::assertSame( 0, $this->staging->removing( 24 ) );
		self::assertSame(
			[
				'removed' => 0,
				'pending' => 0,
				'failed'  => 0,
			],
			$this->staging->remove_due( 24, self::NO_DEADLINE )
		);
		self::assertSame( $before, $this->names() );
	}

	public function test_every_removal_that_has_begun_is_finished_in_one_pass(): void {
		foreach ( [ '20251231T221345Z-0a1b2c', '20251230T101010Z-0a1b2d' ] as $id ) {
			mkdir( $this->restores . '/' . Staging::REMOVING . $id . '/files/site', 0700, true );
			file_put_contents( $this->restores . '/' . Staging::REMOVING . $id . '/files/site/left.txt', 'left' );
		}
		self::assertSame( 2, $this->staging->removing( 24 ) );
		self::assertSame(
			[
				'removed' => 2,
				'pending' => 0,
				'failed'  => 0,
			],
			$this->staging->remove_due( 24, self::NO_DEADLINE )
		);
		self::assertSame( [], $this->names() );
	}

	public function test_an_active_restore_keeps_no_older_staging_from_the_list_or_the_expiry(): void {
		$expired = $this->restore( JobState::Succeeded, $this->clock->seconds - 2 * 86400 );
		$kept    = $this->restore( JobState::Succeeded, $this->clock->seconds - 60 );
		// The newest job, which the list meets first, is a restore at work.
		$active = $this->restore( JobState::Running, 0 );

		self::assertSame( [ $kept->id ], $this->listed() );
		self::assertSame( 1, $this->staging->removing( 24 ) );
		self::assertSame(
			[
				'removed' => 1,
				'pending' => 0,
				'failed'  => 0,
			],
			$this->staging->remove_due( 24, self::NO_DEADLINE )
		);
		$left = [ $active->id, $kept->id ];
		sort( $left, SORT_STRING );
		self::assertSame( $left, $this->names() );
		self::assertDirectoryDoesNotExist( $this->restores . '/' . $expired->id );
	}
}
