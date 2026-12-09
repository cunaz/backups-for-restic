<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Jobs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Exception\AppendOnlyRefused;
use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Exception\LockConflict;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Exception\RepositoryChanged;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Exception\WrongPassword;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Settings\Settings;

/**
 * Step lists of every job type and the error codes jobs report.
 */
final class JobTypeAndErrorTest extends TestCase {

	/**
	 * @return iterable<string, array{JobType}>
	 */
	public static function types(): iterable {
		foreach ( JobType::cases() as $type ) {
			yield $type->value => [ $type ];
		}
	}

	#[DataProvider( 'types' )]
	public function test_every_type_ends_with_cleanup_and_walks_its_steps_in_order( JobType $type ): void {
		$all = array_merge( $type->steps(), $type->cleanup_steps() );
		self::assertSame( 'cleaning_up', end( $all ) );
		self::assertCount( count( $all ), array_unique( $all ), 'No step appears twice.' );
		$walk = [ $all[0] ];
		$next = $type->next_step( $all[0] );
		while ( null !== $next ) {
			$walk[] = $next;
			$next   = $type->next_step( $next );
		}
		self::assertSame( $all, $walk );
	}

	public function test_maintenance_types_detect_append_only_before_deleting(): void {
		self::assertSame( [ 'preflight', 'unlocking', 'detecting', 'forgetting', 'recording' ], JobType::Forget->steps() );
		self::assertSame( [ 'preflight', 'unlocking', 'detecting', 'pruning', 'recording' ], JobType::Prune->steps() );
		self::assertSame( [ 'preflight', 'unlocking', 'checking', 'recording' ], JobType::Check->steps() );
		self::assertTrue( JobType::Check->is_maintenance() );
		self::assertFalse( JobType::Backup->is_maintenance() );
		self::assertContains( 'releasing', JobType::Prune->cleanup_steps(), 'An aborted prune releases its exclusive lock.' );
	}

	public function test_backups_and_maintenance_wait_for_the_completed_setup(): void {
		$repository = [ 'repository.url' => 'https://backup.example.net/' ];
		$during     = Settings::from_stored( $repository );
		foreach ( [ JobType::Backup, JobType::Forget, JobType::Prune, JobType::Check ] as $type ) {
			self::assertSame( 'setup_incomplete', $type->refusal( $during ), $type->value . ': no job before the recovery kit is acknowledged.' );
		}
		self::assertNull( JobType::Unlock->refusal( $during ), 'The wizard unlocks an existing repository before the setup is complete.' );

		$after = Settings::from_stored( $repository + [ 'setup.completed' => true ] );
		foreach ( JobType::cases() as $type ) {
			self::assertNull( $type->refusal( $after ), $type->value );
		}
	}

	public function test_no_job_starts_while_a_constant_fails_the_checks_of_its_setting(): void {
		$constants = [
			'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => 'https://backup.example.net/',
			'BACKUPS_FOR_RESTIC_REST_USERNAME'  => "backup\nuser",
		];
		$during    = Settings::from_stored( [], $constants );
		$after     = Settings::from_stored( [ 'setup.completed' => true ], $constants );
		foreach ( JobType::cases() as $type ) {
			self::assertSame( 'constant_invalid', $type->refusal( $during ), $type->value . ' during the setup, unlocking included.' );
			self::assertSame( 'constant_invalid', $type->refusal( $after ), $type->value . ' after the setup.' );
		}

		$valid = Settings::from_stored( [ 'setup.completed' => true ], [ 'BACKUPS_FOR_RESTIC_REST_USERNAME' => 'backup' ] + $constants );
		foreach ( JobType::cases() as $type ) {
			self::assertNull( $type->refusal( $valid ), $type->value );
		}
	}

	public function test_a_completed_setup_still_needs_a_repository_and_respects_external_retention(): void {
		self::assertSame( 'configuration', JobType::Backup->refusal( Settings::from_stored( [ 'setup.completed' => true ] ) ) );

		$external = Settings::from_stored(
			[
				'repository.url'  => 'https://backup.example.net/',
				'setup.completed' => true,
				'retention.mode'  => 'external',
			]
		);
		self::assertSame( 'retention_external', JobType::Forget->refusal( $external ) );
		self::assertSame( 'retention_external', JobType::Prune->refusal( $external ) );
		self::assertNull( JobType::Check->refusal( $external ), 'The check never deletes.' );
		self::assertNull( JobType::Backup->refusal( $external ) );
	}

	/**
	 * @return iterable<string, array{\Throwable, string}>
	 */
	public static function errors(): iterable {
		yield 'append-only' => [ new AppendOnlyRefused( 'refused' ), 'repository_append_only' ];
		yield 'an index beyond the memory limit' => [ new IndexTooLarge( 'too large' ), 'index_too_large' ];
		yield 'damage' => [ new FormatException( 'damaged', [ 'code' => 'repository_damaged' ] ), 'repository_damaged' ];
		yield 'online file review capacity' => [ new InvalidArgument( 'too large', [ 'code' => 'file_plan_too_large' ] ), 'file_plan_too_large' ];
		yield 'no snapshots' => [ new InvalidArgument( 'empty', [ 'code' => 'no_snapshots' ] ), 'no_snapshots' ];
		yield 'a protected location without a plain path' => [ new InvalidArgument( 'invalid', [ 'code' => 'protected_path_invalid' ] ), 'protected_path_invalid' ];
		yield 'other context codes do not override' => [ new InvalidArgument( 'bad', [ 'code' => 'something_else' ] ), 'configuration' ];
	}

	#[DataProvider( 'errors' )]
	public function test_error_codes( \Throwable $error, string $code ): void {
		self::assertSame( $code, JobError::from_throwable( $error )->code );
	}

	/**
	 * One exception of every concrete class of the plugin, without a code in its context.
	 *
	 * @return list<PluginException>
	 */
	private static function every_exception(): array {
		$found = [];
		foreach ( (array) glob( dirname( __DIR__, 3 ) . '/src/Exception/*.php' ) as $file ) {
			$class = 'BackupsForRestic\\Exception\\' . basename( $file, '.php' );
			$type  = new \ReflectionClass( $class );
			if ( $type->isSubclassOf( PluginException::class ) && ! $type->isAbstract() ) {
				$found[] = $type->newInstance( 'Some failure.' );
			}
		}
		self::assertGreaterThan( 20, count( $found ) );
		return $found;
	}

	public function test_no_exception_without_a_code_ends_a_file_job_with_the_text_of_a_backup_failure(): void {
		$expected = [
			'file_plan' => 'file_preview_failed',
			'apply'     => 'file_apply_failed',
			'undo'      => 'file_undo_failed',
		];
		self::assertSame( $expected, JobError::FILE_JOB_CODES );
		foreach ( [ JobType::FilePlan, JobType::Apply, JobType::Undo ] as $type ) {
			foreach ( self::every_exception() as $error ) {
				self::assertSame( $expected[ $type->value ], JobError::from_throwable( $error, $type )->code, $type->value . ': ' . $error::class );
			}
		}
		// Before: "Another backup job is still running" and "This server cannot run the backup".
		self::assertSame( 'job_conflict', JobError::from_throwable( new JobConflict( 'changed' ) )->code );
		self::assertSame( 'environment', JobError::from_throwable( new StorageFailed( 'changed' ) )->code );
		// The other jobs keep the codes of the classes.
		foreach ( [ JobType::Backup, JobType::Restore, JobType::DatabaseApply ] as $type ) {
			self::assertSame( 'job_conflict', JobError::from_throwable( new JobConflict( 'busy' ), $type )->code, $type->value );
			self::assertSame( 'environment', JobError::from_throwable( new StorageFailed( 'full' ), $type )->code, $type->value );
		}
		// An error that is no exception of the plugin is a bug, in any job.
		self::assertSame( 'internal', JobError::from_throwable( new \TypeError( 'bug' ), JobType::Apply )->code );
	}

	/**
	 * @return iterable<string, array{PluginException, JobType, string}>
	 */
	public static function file_job_codes(): iterable {
		yield 'a file changed after the review' => [ new JobConflict( 'A destination or staged file changed after confirmation.', [ 'code' => 'file_changed_after_review' ] ), JobType::Apply, 'file_changed_after_review' ];
		yield 'a live file changed during the apply' => [ new StorageFailed( 'The live file no longer matches the reviewed original.', [ 'code' => 'file_changed_after_review' ] ), JobType::Apply, 'file_changed_after_review' ];
		yield 'the staging is gone' => [ new InvalidArgument( 'This restore has no eligible staged files.', [ 'code' => 'file_staging_gone' ] ), JobType::FilePlan, 'file_staging_gone' ];
		yield 'the undo window has ended' => [ new JobConflict( 'This apply has no available undo.', [ 'code' => 'undo_unavailable' ] ), JobType::FilePlan, 'undo_unavailable' ];
		yield 'another updater holds the maintenance mode' => [ new StorageFailed( 'Another updater owns the maintenance marker.', [ 'code' => 'maintenance_busy' ] ), JobType::Apply, 'maintenance_busy' ];
		yield 'the maintenance mode cannot be kept' => [ new StorageFailed( 'The active WordPress maintenance marker has changed.', [ 'code' => 'maintenance_failed' ] ), JobType::Undo, 'maintenance_failed' ];
		yield 'the site stays in maintenance mode' => [ new StorageFailed( 'The site could not leave maintenance mode.', [ 'code' => 'maintenance_stuck' ] ), JobType::Undo, 'maintenance_stuck' ];
		yield 'a preview that expired' => [ new JobConflict( 'This file preview is unavailable, expired or has a different scope.', [ 'code' => 'file_preview_expired' ] ), JobType::Apply, 'file_preview_expired' ];
		yield 'the file modification policy' => [ new JobConflict( 'refused', [ 'code' => 'file_writes_refused' ] ), JobType::Undo, 'file_writes_refused' ];
	}

	#[DataProvider( 'file_job_codes' )]
	public function test_a_code_in_the_context_names_what_ended_a_file_job( PluginException $error, JobType $type, string $code ): void {
		$classified = JobError::from_throwable( $error, $type );
		self::assertSame( $code, $classified->code );
		self::assertFalse( $classified->retryable );
		self::assertSame( $error->getMessage(), $classified->message );
	}

	public function test_the_code_of_a_file_job_does_not_change_whether_the_runner_tries_again(): void {
		foreach ( [ new BackendException( 'timeout' ), new LockConflict( 'held' ) ] as $error ) {
			$plain = JobError::from_throwable( $error );
			$file  = JobError::from_throwable( $error, JobType::Apply );
			self::assertTrue( $plain->retryable );
			self::assertSame( $plain->retryable, $file->retryable, $error::class );
			self::assertSame( 'file_apply_failed', $file->code );
		}
	}

	/**
	 * Refusals that carry a code of their own, the job that raises each and the code of their
	 * class, which they were reported with before.
	 *
	 * @return iterable<string, array{PluginException, JobType, string, string}>
	 */
	public static function own_codes(): iterable {
		yield 'a restore whose key is gone' => [ new InvalidArgument( 'The repository key is no longer available; the restore must unlock again.', [ 'code' => 'key_missing' ] ), JobType::Restore, 'key_missing', 'configuration' ];
		yield 'a prune whose key is gone' => [ new InvalidArgument( 'The repository key is no longer available; the job must unlock again.', [ 'code' => 'key_missing' ] ), JobType::Prune, 'key_missing', 'configuration' ];
		yield 'a backup whose key is gone' => [ new InvalidArgument( 'The repository key is no longer available; the backup must unlock again.', [ 'code' => 'key_missing' ] ), JobType::Backup, 'key_missing', 'configuration' ];
		yield 'a restore before the setup is completed' => [ new InvalidArgument( 'The setup is not completed.', [ 'code' => 'setup_incomplete' ] ), JobType::Restore, 'setup_incomplete', 'configuration' ];
		yield 'a restore whose snapshot is gone' => [ new RepositoryChanged( 'The selected snapshot no longer exists.', [ 'code' => 'restore_snapshot_missing' ] ), JobType::Restore, 'restore_snapshot_missing', 'repository_changed' ];
		yield 'a backup of which a wp-config.php constant fails its checks' => [ new InvalidArgument( 'A constant in wp-config.php fails the checks of its setting.', [ 'code' => 'constant_invalid' ] ), JobType::Backup, 'constant_invalid', 'configuration' ];
		yield 'a check of which a wp-config.php constant fails its checks' => [ new InvalidArgument( 'A constant in wp-config.php fails the checks of its setting.', [ 'code' => 'constant_invalid' ] ), JobType::Check, 'constant_invalid', 'configuration' ];
		yield 'a restore whose next blob does not fit the memory left' => [ new IndexTooLarge( 'The next blob of the restore does not fit beside the memory already in use.', [ 'code' => 'restore_blob_memory' ] ), JobType::Restore, 'restore_blob_memory', 'index_too_large' ];
		yield 'a restore whose folder listing does not fit the memory left' => [ new IndexTooLarge( 'A folder listing of the snapshot does not fit beside the memory already in use.', [ 'code' => 'tree_memory' ] ), JobType::Restore, 'tree_memory', 'index_too_large' ];
		yield 'a restore whose index names a blob larger than the plugin reads' => [ new FormatException( 'The index names a blob larger than the plugin reads.', [ 'code' => 'blob_too_large' ] ), JobType::Restore, 'blob_too_large', 'repository_damaged' ];
		// The key search (#95): what it met where no key file opened.
		yield 'an unlock whose key files the plugin cannot use' => [ new WrongPassword( 'No key file that the plugin can use accepts the password (key files: 2 listed, 1 tried, 1 damaged).', [ 'code' => 'keys_untried' ] ), JobType::Unlock, 'keys_untried', 'wrong_password' ];
		yield 'a backup in a repository with more key files than are tried' => [ new WrongPassword( 'None of the first 20 key files that the server lists accepts the password (key files: 21 listed, 20 tried, 1 not read).', [ 'code' => 'too_many_keys' ] ), JobType::Backup, 'too_many_keys', 'wrong_password' ];
	}

	#[DataProvider( 'own_codes' )]
	public function test_a_refusal_with_a_code_of_its_own_is_reported_with_it_and_tried_again_as_before( PluginException $error, JobType $type, string $code, string $class_code ): void {
		$classified = JobError::from_throwable( $error, $type );
		self::assertSame( $code, $classified->code );
		self::assertSame( $error->getMessage(), $classified->message );
		// Without its code the class decides, as it did for these before: the runner tries again
		// exactly as often either way.
		$plain = JobError::from_throwable( new ( $error::class )( 'The same failure.' ), $type );
		self::assertSame( $class_code, $plain->code );
		self::assertSame( $plain->retryable, $classified->retryable );
		self::assertFalse( $classified->retryable );
	}

	/**
	 * An answer to a range that does not show that it holds the range is a fault of the
	 * transport (#95): reported with a code of its own and tried again as a network error is,
	 * which its class was reported as before.
	 */
	public function test_an_unverified_range_is_tried_again_as_the_transport_is(): void {
		$classified = JobError::from_throwable( new BackendException( 'The server answered a range with the whole object.', [ 'code' => 'range_unverified' ] ), JobType::Restore );
		$plain      = JobError::from_throwable( new BackendException( 'The same failure.' ), JobType::Restore );
		self::assertSame( [ 'range_unverified', 'repository_unreachable' ], [ $classified->code, $plain->code ] );
		self::assertTrue( $classified->retryable );
		self::assertSame( $plain->retryable, $classified->retryable );
	}

	public function test_sessions_that_outlast_maintenance_are_retried_but_a_hidden_session_list_is_not(): void {
		$sessions = JobError::from_throwable( new DatabaseFailed( 'open', [ 'code' => 'database_exchange_sessions' ] ) );
		self::assertSame( 'database_exchange_sessions', $sessions->code );
		self::assertTrue( $sessions->retryable );
		$hidden = JobError::from_throwable( new DatabaseFailed( 'hidden', [ 'code' => 'performance_schema' ] ) );
		self::assertSame( 'performance_schema', $hidden->code );
		self::assertFalse( $hidden->retryable );
	}
}
