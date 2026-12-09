<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\WordPress;

use BackupsForRestic\Doctor\Check;
use BackupsForRestic\Engine\RangeFile;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\WordPress\Messages;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Every code that ends a job has a message and a hint of its own, and the texts of file
 * previews, applies and undos say what happened to the files and what to do next. Messages
 * calls WordPress's __(), so each test loads a stub in a process of its own.
 */
final class JobMessagesTest extends TestCase {

	/**
	 * Message and hint of a job error, joined.
	 *
	 * @param string $code Job error code.
	 */
	private static function text( string $code ): string {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/WordPress/translate.php';
		$texts = Messages::job_error( $code );
		return $texts['message'] . ' ' . $texts['hint'];
	}

	/**
	 * Every code that JobError can give: the codes of the exception classes, the codes it
	 * takes from a context, and the codes of a failed file job.
	 *
	 * @return list<string> Codes.
	 */
	private static function codes(): array {
		$codes = array_values( JobError::FILE_JOB_CODES );
		foreach ( (array) ( new \ReflectionClassConstant( JobError::class, 'CONTEXT_CODES' ) )->getValue() as $code ) {
			$codes[] = (string) $code;
		}
		foreach ( (array) glob( dirname( __DIR__, 3 ) . '/src/Exception/*.php' ) as $file ) {
			$class = new \ReflectionClass( 'BackupsForRestic\\Exception\\' . basename( $file, '.php' ) );
			if ( $class->isSubclassOf( PluginException::class ) && ! $class->isAbstract() ) {
				$codes[] = JobError::from_throwable( $class->newInstance( 'Some failure.' ) )->code;
			}
		}
		return array_values( array_diff( array_unique( $codes ), [ 'internal' ] ) );
	}

	#[RunInSeparateProcess]
	public function test_every_code_of_a_job_error_has_a_message_and_a_hint_of_its_own(): void {
		$unexpected = self::text( 'internal' );
		$codes      = self::codes();
		self::assertGreaterThan( 50, count( $codes ) );
		foreach ( $codes as $code ) {
			$texts = Messages::job_error( $code );
			self::assertNotSame( $unexpected, $texts['message'] . ' ' . $texts['hint'], $code . ' has no text of its own.' );
			self::assertNotSame( '', $texts['hint'], $code );
		}
	}

	#[RunInSeparateProcess]
	public function test_file_jobs_say_what_happened_to_the_files_and_never_speak_of_a_backup(): void {
		foreach ( [ 'file_changed_after_review', 'file_apply_failed', 'file_undo_failed', 'file_preview_failed', 'file_staging_gone', 'file_preview_expired', 'undo_unavailable', 'maintenance_busy', 'maintenance_failed', 'maintenance_stuck' ] as $code ) {
			$text = self::text( $code );
			self::assertDoesNotMatchRegularExpression( '/backup job|run the backup/i', $text, $code );
		}
		self::assertStringContainsString( 'changed after the review, so the apply stopped', self::text( 'file_changed_after_review' ) );
		self::assertStringContainsString( 'Open a new preview and confirm it again.', self::text( 'file_changed_after_review' ) );
		self::assertStringContainsString( 'can be undone on the Restores tab', self::text( 'file_changed_after_review' ) );
		self::assertStringContainsString( 'The log of the job names the reason.', self::text( 'file_apply_failed' ) );
		self::assertStringContainsString( 'can be undone on the Restores tab', self::text( 'file_apply_failed' ) );
		self::assertStringContainsString( 'What the undo reverted stays reverted.', self::text( 'file_undo_failed' ) );
		self::assertStringContainsString( 'Nothing on the live site was changed.', self::text( 'file_preview_failed' ) );
		self::assertStringContainsString( 'Restore the snapshot to staging again', self::text( 'file_staging_gone' ) );
		self::assertStringContainsString( 'one hour after it was finished', self::text( 'file_preview_expired' ) );
		self::assertStringContainsString( '24 hours after it ended', self::text( 'undo_unavailable' ) );
		self::assertStringContainsString( 'did not start', self::text( 'maintenance_busy' ) );
		self::assertStringContainsString( 'delete the file .maintenance', self::text( 'maintenance_busy' ) );
		self::assertStringContainsString( 'could not leave maintenance mode', self::text( 'maintenance_stuck' ) );
		self::assertStringContainsString( 'at most ten minutes', self::text( 'maintenance_stuck' ) );
	}

	/**
	 * A search for the key that met key files that it could not try, or more key files than it
	 * tries, says so and what to do, apart from a wrong password (#95).
	 */
	#[RunInSeparateProcess]
	public function test_a_key_search_that_could_not_try_the_key_files_says_why(): void {
		$untried = self::text( 'keys_untried' );
		self::assertStringContainsString( 'one whose scrypt parameters are beyond what the plugin computes on a web server, and a damaged one.', $untried );
		self::assertStringContainsString( 'add a key for this password with "restic key add" on another computer', $untried );
		$many = self::text( 'too_many_keys' );
		self::assertStringContainsString( 'the plugin tries the password on at most 20 key files, in the order in which the server lists them', $many );
		self::assertStringContainsString( 'remove keys that are no longer used with "restic key remove" on another computer', $many );
		$wrong = self::text( 'wrong_password' );
		self::assertNotSame( $wrong, $untried );
		self::assertNotSame( $wrong, $many );
	}

	#[RunInSeparateProcess]
	public function test_a_locked_or_unreachable_repository_promises_no_retry_that_the_runner_does_not_make(): void {
		foreach ( [ 'repository_locked', 'repository_unreachable', 'range_unverified' ] as $code ) {
			// A job's error is shown once the runner has stopped: after its last attempt, at once
			// in a cleanup step, and never while it waits for the next attempt.
			$job = self::text( $code );
			self::assertDoesNotMatchRegularExpression( '/tries again automatically|will try again|next attempt/i', $job, $code );
			self::assertStringContainsString( 'The job has stopped and does not try again by itself.', $job, $code );
			// A request, such as reading the snapshots or testing a server, is not tried again either.
			$request = Messages::snapshot_error( $code );
			$request = $request['message'] . ' ' . $request['hint'];
			self::assertDoesNotMatchRegularExpression( '/tries again automatically|The job/i', $request, $code );
			self::assertStringContainsStringIgnoringCase( 'try again', $request, $code );
		}
		self::assertStringContainsString( 'a stale lock expires 30 minutes after it was last refreshed', self::text( 'repository_locked' ) );
		self::assertStringContainsString( 'outgoing HTTPS connections to the server and its port', self::text( 'repository_unreachable' ) );
		// What the server did, and where the answer can be put right (#95).
		self::assertStringContainsString( 'with the whole file, or with a part that it did not name in a Content-Range header', self::text( 'range_unverified' ) );
		self::assertStringContainsString( 'rest-server and rclone serve restic answer as required, a proxy or a web server in front of the repository may not.', self::text( 'range_unverified' ) );
	}

	/**
	 * A request has no log: one that a folder listing did not fit into PHP's memory for names the
	 * listing in its message, and its text points to no log, as a job's does.
	 */
	#[RunInSeparateProcess]
	public function test_a_request_names_the_folder_listing_that_did_not_fit(): void {
		self::assertStringContainsString( 'The log names the listing by its ID.', self::text( 'tree_memory' ) );
		$tree  = str_repeat( '0a', 32 );
		$named = Messages::snapshot_error( 'tree_memory', $tree );
		self::assertStringContainsString( 'the listing ' . $tree . '.', $named['message'] );
		$unnamed = Messages::snapshot_error( 'tree_memory' );
		self::assertStringNotContainsString( $tree, $unnamed['message'] );
		foreach ( [ $named, $unnamed ] as $texts ) {
			self::assertStringNotContainsStringIgnoringCase( 'log', $texts['message'] . ' ' . $texts['hint'] );
			self::assertStringContainsString( 'WP_MAX_MEMORY_LIMIT', $texts['hint'] );
		}
		self::assertSame( Messages::snapshot_error( 'repository_damaged' ), Messages::snapshot_error( 'repository_damaged', $tree ), 'Other codes name no listing.' );
	}

	/**
	 * The codes that each kind of job can end with, by what its steps can raise: the table of
	 * the codes against the kinds of jobs. A file preview, apply and undo end with codes of
	 * their context or their own (JobError::FILE_JOB_CODES), never with a code of a class; a
	 * database exchange wraps the database's errors in codes of its own.
	 */
	private const array KINDS = [
		'backup'         => [ 'wrong_password', 'authentication_failed', 'repository_unsupported_version', 'repository_locked', 'repository_changed', 'index_too_large', 'quota_exceeded', 'upload_rejected', 'unauthorized', 'repository_missing', 'repository_exists', 'repository_unreachable', 'secrets_undecryptable', 'environment', 'database_dump_failed', 'configuration', 'repository_damaged', 'decompression_limit', 'key_missing', 'database_dump_session', 'database_dump_unstable', 'database_dump_row_memory', 'database_dump_locked', 'internal', 'constant_invalid', 'backup_folder_too_large', 'backup_folder_memory', 'range_unverified', 'keys_untried', 'too_many_keys' ],
		'unlock'         => [ 'wrong_password', 'authentication_failed', 'repository_unsupported_version', 'upload_rejected', 'unauthorized', 'repository_missing', 'repository_unreachable', 'secrets_undecryptable', 'environment', 'configuration', 'repository_damaged', 'internal', 'constant_invalid', 'keys_untried', 'too_many_keys' ],
		'forget'         => [ 'wrong_password', 'authentication_failed', 'repository_unsupported_version', 'repository_locked', 'index_too_large', 'quota_exceeded', 'upload_rejected', 'unauthorized', 'repository_missing', 'repository_exists', 'repository_unreachable', 'secrets_undecryptable', 'environment', 'configuration', 'repository_damaged', 'decompression_limit', 'key_missing', 'internal', 'constant_invalid', 'keys_untried', 'too_many_keys' ],
		'prune'          => [ 'wrong_password', 'authentication_failed', 'repository_unsupported_version', 'repository_locked', 'repository_changed', 'no_snapshots', 'index_too_large', 'quota_exceeded', 'upload_rejected', 'unauthorized', 'repository_missing', 'repository_exists', 'repository_unreachable', 'secrets_undecryptable', 'environment', 'configuration', 'repository_damaged', 'decompression_limit', 'key_missing', 'internal', 'constant_invalid', 'blob_too_large', 'tree_memory', 'range_unverified', 'keys_untried', 'too_many_keys' ],
		'check'          => [ 'wrong_password', 'authentication_failed', 'repository_unsupported_version', 'repository_locked', 'repository_changed', 'index_too_large', 'quota_exceeded', 'upload_rejected', 'unauthorized', 'repository_missing', 'repository_exists', 'repository_unreachable', 'secrets_undecryptable', 'environment', 'configuration', 'repository_damaged', 'decompression_limit', 'key_missing', 'internal', 'download_write', 'constant_invalid', 'tree_memory', 'range_unverified', 'keys_untried', 'too_many_keys' ],
		'restore'        => [ 'wrong_password', 'authentication_failed', 'repository_unsupported_version', 'repository_locked', 'repository_changed', 'index_too_large', 'quota_exceeded', 'upload_rejected', 'unauthorized', 'repository_missing', 'repository_exists', 'repository_unreachable', 'secrets_undecryptable', 'environment', 'database_dump_failed', 'configuration', 'repository_damaged', 'decompression_limit', 'key_missing', 'setup_incomplete', 'restore_snapshot_missing', 'staging_unverified', 'staging_space', 'staging_write', 'restore_path_missing', 'database_preview_missing', 'database_restore_prefix', 'database_restore_collation', 'database_restore_privilege', 'database_restore_format', 'database_restore_failed', 'database_restore_packet', 'database_restore_busy', 'database_restore_too_large', 'database_restore_packet_limit', 'database_restore_duplicate', 'database_restore_name', 'database_restore_line_break', 'database_restore_default', 'database_not_in_snapshot', 'database_restore_notes', 'internal', 'restore_blob_memory', 'download_write', 'staging_names_equated', 'staging_folder_unread', 'constant_invalid', 'database_server_unsupported', 'blob_too_large', 'tree_memory', 'range_unverified', 'keys_untried', 'too_many_keys' ],
		'file_plan'      => [ 'file_preview_failed', 'file_staging_gone', 'file_plan_too_large', 'file_folder_changing', 'protected_path_invalid', 'internal' ],
		'undo_review'    => [ 'file_preview_failed', 'file_staging_gone', 'file_plan_too_large', 'protected_path_invalid', 'undo_unavailable', 'undo_records_unreadable', 'internal' ],
		'apply'          => [ 'file_apply_failed', 'file_changed_after_review', 'file_staging_gone', 'file_plan_too_large', 'file_folder_changing', 'file_space', 'file_writes_refused', 'maintenance_opcache', 'maintenance_busy', 'maintenance_failed', 'maintenance_stuck', 'protected_path_invalid', 'internal' ],
		'undo'           => [ 'file_undo_failed', 'file_staging_gone', 'file_writes_refused', 'maintenance_opcache', 'maintenance_busy', 'maintenance_failed', 'maintenance_stuck', 'protected_path_invalid', 'undo_unavailable', 'undo_records_unreadable', 'undo_review_required', 'internal' ],
		'database_apply' => [ 'database_exchange_failed', 'database_exchange_cleanup', 'database_exchange_changed', 'database_exchange_sessions', 'performance_schema', 'database_exchange_foreign', 'database_review_required', 'database_restore_packet', 'database_restore_busy', 'database_restore_too_large', 'database_restore_packet_limit', 'database_restore_duplicate', 'database_restore_name', 'database_restore_line_break', 'database_restore_default', 'database_restore_prefix', 'database_preview_missing', 'database_admin_collision', 'database_admin_capabilities', 'database_admin_capabilities_unreadable', 'database_roles_invalid', 'database_roles_too_large', 'database_plugins_invalid', 'database_plugins_too_large', 'database_charset_lossy', 'database_wordpress_version', 'environment', 'configuration', 'database_restore_notes', 'database_exchange_unadmitted', 'database_exchange_lapsed', 'internal', 'database_server_unsupported' ],
		'database_undo'  => [ 'database_exchange_failed', 'database_exchange_cleanup', 'database_exchange_changed', 'database_exchange_sessions', 'database_exchange_unadmitted', 'database_exchange_lapsed', 'performance_schema', 'database_exchange_foreign', 'database_restore_busy', 'database_admin_collision', 'database_admin_capabilities', 'database_admin_capabilities_unreadable', 'database_roles_invalid', 'database_roles_too_large', 'database_plugins_invalid', 'database_plugins_too_large', 'database_charset_lossy', 'environment', 'configuration', 'internal' ],
	];

	/**
	 * What the text of a code must not say for a kind of job: the backup or another job, or an
	 * action that the job does not have.
	 *
	 * @return list<string> Phrases, compared without case.
	 */
	private static function foreign( string $kind ): array {
		$phrases = [ 'creating a new one' ];
		if ( 'restore' !== $kind ) {
			$phrases[] = 'and restore the snapshot';
		}
		if ( 'backup' !== $kind ) {
			array_push( $phrases, 'the backup is not configured', 'cannot run the backup', 'the next backup', 'another backup job' );
		}
		if ( 'restore' === $kind ) {
			$phrases[] = 'started over';
		}
		if ( 'undo' === $kind ) {
			array_push( $phrases, 'changes already made can be undone', 'so the apply stopped', 'restore the snapshot to staging again' );
		}
		if ( 'undo_review' === $kind ) {
			array_push( $phrases, 'restore the snapshot to staging again', 'review a smaller selection' );
		}
		if ( 'database_undo' === $kind ) {
			array_push( $phrases, 'staged sql files', 'manual sql restore', 'before another database restore', 'new rehearsal' );
		}
		return $phrases;
	}

	#[RunInSeparateProcess]
	public function test_the_text_of_a_failed_job_names_that_job_and_no_other(): void {
		self::text( 'internal' );
		$kinds = array_map( static fn ( JobType $type ): string => $type->value, JobType::cases() );
		self::assertSame( [], array_values( array_diff( [ ...$kinds, 'undo_review' ], array_keys( self::KINDS ) ) ), 'Every kind of job is in the table.' );
		$unexpected = Messages::job_error( 'internal' );
		$wrong      = [];
		foreach ( self::KINDS as $kind => $codes ) {
			foreach ( $codes as $code ) {
				$texts = Messages::job_error( $code, $kind );
				$text  = strtolower( $texts['message'] . ' ' . $texts['hint'] );
				if ( 'internal' !== $code && $texts === $unexpected ) {
					$wrong[] = $kind . ' × ' . $code . ': no text of its own';
				}
				foreach ( self::foreign( $kind ) as $phrase ) {
					if ( str_contains( $text, $phrase ) ) {
						$wrong[] = $kind . ' × ' . $code . ': "' . $phrase . '"';
					}
				}
			}
		}
		self::assertSame( [], $wrong );
		// Without a kind of job, the texts of a request and of a backup stay as they were.
		self::assertSame( 'The backup is not configured completely.', Messages::job_error( 'configuration' )['message'] );
		self::assertSame( Messages::job_error( 'environment' ), Messages::job_error( 'environment', 'backup' ) );
		self::assertStringContainsString( 'Connect to it with its password instead of creating a new one.', Messages::job_error( 'repository_exists' )['hint'] );
	}

	#[RunInSeparateProcess]
	public function test_an_apply_whose_undo_records_cannot_be_read_is_not_said_to_be_past_its_window(): void {
		self::text( 'internal' );
		$texts = Messages::job_error( 'undo_records_unreadable' );
		self::assertSame( 'The plugin cannot tell whether this apply can still be undone.', $texts['message'] );
		self::assertStringContainsString( 'keeps the saved original files and the staged files', $texts['hint'] );
		self::assertStringContainsString( 'once it can read the records, it offers the undo again if they show that the apply can still be undone.', $texts['hint'] );
		self::assertNotSame( Messages::job_error( 'undo_unavailable' ), $texts );
		self::assertSame( $texts, Messages::job_error( 'undo_records_unreadable', 'undo' ) );
	}

	#[RunInSeparateProcess]
	public function test_undo_records_that_cannot_be_read_name_both_causes_and_what_to_do_about_each(): void {
		self::text( 'internal' );
		$hint = Messages::job_error( 'undo_records_unreadable' )['hint'];
		// A record below a folder that the PHP user cannot search: ownership and permissions.
		self::assertStringContainsString( 'If the PHP user does not own the private working directory or cannot read and open every folder in it, for example after a WP-CLI command that ran as root, give it back ownership and those permissions.', $hint );
		// A link or a folder at the record's name, where ownership is in order: before, the hint said
		// only to check ownership, which does not help there.
		self::assertStringContainsString( 'If they are in order, something that is not a regular file, such as a link or a folder, is in the place of a record in the folder undo/ of the apply, or a link is in the place of a folder that leads to it; the plugin reads neither:', $hint );
		self::assertStringContainsString( 'leave the apply\'s files as they are, since they hold the saved original files', $hint );
		self::assertStringContainsString( 'restore what the apply changed from a backup', $hint );
		// The check is one of the lookup and the file type, not of who wrote the file.
		self::assertStringNotContainsString( 'that the plugin wrote', $hint );
	}

	#[RunInSeparateProcess]
	public function test_a_stored_job_that_the_php_user_cannot_open_is_named_with_its_cause_and_way_out(): void {
		self::text( 'internal' );
		$id    = '20260101T000000Z-0a1b2c';
		$named = Messages::stored_job( 'job_inaccessible', $id );
		// Before, this job was refused as job_unreadable, which neither named it nor said what to do.
		self::assertSame( 'The PHP user cannot open the stored job 20260101T000000Z-0a1b2c in the private working directory.', $named['message'] );
		foreach ( [ 'belongs to another user or lacks read or search permission', 'WP-CLI command that ran as root', 'Give the PHP user back ownership of that folder', 'a link is in the place of the folder, or something other than a regular file is in the place of job.json', 'where they cannot be put back, move what is in their place out of jobs/ once the job cannot be running any more, and keep that copy.', 'Meanwhile, new jobs and scheduled backups wait, and so do the removal of staged files, on request and at their expiry, and the pruning of the job history.' ] as $part ) {
			self::assertStringContainsString( $part, $named['hint'] );
		}
		self::assertStringNotContainsString( 'plugin version', $named['message'] . ' ' . $named['hint'] );
		$general = Messages::job_error( 'job_inaccessible' );
		self::assertSame( 'The PHP user cannot open a stored job in the private working directory.', $general['message'] );
		self::assertSame( $named['hint'], $general['hint'] );
		// A document that this version cannot parse keeps its code, and its message names the job
		// too. Before, it named none.
		$parse = Messages::stored_job( 'job_unreadable', $id );
		self::assertSame( 'This version of the plugin cannot read the stored job 20260101T000000Z-0a1b2c.', $parse['message'] );
		self::assertSame( Messages::job_error( 'job_unreadable' )['hint'], $parse['hint'] );
		// A newer layout is only one reason: a document that no version reads has a way out too, and
		// both say what waits meanwhile. Before, they named only another version.
		foreach ( [ 'A newer version of the plugin may have written it: install that version.', 'If no version reads it, its document is damaged: once the job cannot be running any more, move its folder', 'Meanwhile, new jobs and scheduled backups wait, and so do the removal of staged files, on request and at their expiry, and the pruning of the job history.' ] as $part ) {
			self::assertStringContainsString( $part, $parse['hint'] );
		}
	}

	#[RunInSeparateProcess]
	public function test_a_folder_that_keeps_changing_is_named_in_the_log_and_paused_for_a_new_review(): void {
		self::text( 'internal' );
		$preview = Messages::job_error( 'file_folder_changing', 'file_plan' );
		self::assertSame( 'A folder kept changing while the preview read its names.', $preview['message'] );
		self::assertStringContainsString( 'The log of the job names the folder.', $preview['hint'] );
		self::assertStringContainsString( 'Nothing on the live site was changed.', $preview['hint'] );
		$apply = Messages::job_error( 'file_folder_changing', 'apply' );
		self::assertSame( 'A folder kept changing while the apply checked the reviewed changes again.', $apply['message'] );
		self::assertStringContainsString( 'open a new preview and confirm it again', $apply['hint'] );
		self::assertStringContainsString( 'Nothing on the live site was changed.', $apply['hint'] );
	}

	#[RunInSeparateProcess]
	public function test_a_restore_that_loses_its_key_its_snapshot_or_its_setup_says_so(): void {
		self::text( 'internal' );
		$key = Messages::job_error( 'key_missing', 'restore' );
		self::assertSame( 'The repository key that this job unlocked is no longer stored.', $key['message'] );
		self::assertStringContainsString( 'Start the job again: it unlocks the repository with the stored password.', $key['hint'] );
		self::assertSame( $key, Messages::job_error( 'key_missing', 'prune' ) );
		$snapshot = Messages::job_error( 'restore_snapshot_missing', 'restore' );
		self::assertSame( 'The snapshot of this restore is not in the repository.', $snapshot['message'] );
		self::assertStringContainsString( 'The restore stopped and kept no files.', $snapshot['hint'] );
		self::assertStringContainsString( 'Backups, restores and maintenance start after that.', Messages::job_error( 'setup_incomplete', 'restore' )['hint'] );
		// A restore that cannot read the next part of a file in the memory left says what to raise.
		$memory = Messages::job_error( 'restore_blob_memory', 'restore' );
		self::assertSame( 'PHP has too little memory left to restore the next part of a file.', $memory['message'] );
		self::assertStringContainsString( 'Raise the memory limit for WordPress (WP_MAX_MEMORY_LIMIT) or ask your host to increase memory_limit, then start the restore again.', $memory['hint'] );
		self::assertStringContainsString( 'restore the snapshot with restic on another computer', $memory['hint'] );
		self::assertStringContainsString( 'which are downloaded into a private file and opened one at a time', $memory['hint'], 'No part is held in memory while it arrives.' );
		self::assertStringContainsString( 'so even a part of a few kilobytes can need a block, and a compressed one about 4 MiB', $memory['hint'], 'What a small part takes, which is what refuses it.' );
		self::assertStringContainsString( 'three times its decoded size with version 0.15 of PHP\'s zstd extension', $memory['hint'] );
		// A part of a pack that cannot be written to the private file: the disk, not memory.
		foreach ( [ 'restore', 'check' ] as $kind ) {
			$download = Messages::job_error( RangeFile::WRITE_FAILED, $kind );
			self::assertSame( 'The data downloaded from the repository could not be written to the plugin\'s private working directory, read back from it, or removed from it.', $download['message'] );
			// A private file that cannot be removed ends the job with this code too (RangeFile::discard()).
			self::assertStringContainsString( 'or PHP may not write, read or delete there.', $download['hint'] );
			self::assertStringContainsString( 'up to 16 MiB at a time for a restore, about 8 MiB for a check, or one blob where a blob is larger: up to 64 MiB of a file\'s data, up to 128 MiB of a folder\'s listing.', $download['hint'] );
			// What is asked for before every download, whichever way the answer then comes.
			self::assertStringContainsString( 'Before each download the plugin asks for a little more than twice that of free space there, because an answer that the server sends in chunks is decoded into a second copy for a moment.', $download['hint'] );
			self::assertStringContainsString( 'Check the free disk space and the quota with your host', $download['hint'] );
		}
		self::assertStringContainsString( 'the restore keeps one more block free for what PHP and other code take meanwhile', $memory['hint'], 'The block that a read keeps beyond what it counts.' );
		// A restore takes up its work again after a lock that did not hold; it never starts over.
		self::assertStringContainsString( 'took up its work again three times', Messages::job_error( 'repository_changed', 'restore' )['hint'] );
		self::assertStringContainsString( 'started over three times', Messages::job_error( 'repository_changed', 'prune' )['hint'] );
		// A file of the private directory or the site's database, not a server that cannot run a backup.
		self::assertSame( 'This job could not store or read its working data.', Messages::job_error( 'environment', 'restore' )['message'] );
		self::assertSame( 'This server cannot run this job right now.', Messages::job_error( 'environment', 'check' )['message'] );
	}

	/**
	 * database_restore_packet_limit comes from the check of each table's largest statement before
	 * the first statement of a tick, and from the check of a CREATE just before it is sent, after
	 * the tables before it were imported (TableImporter): its texts hold for both, in the
	 * rehearsal and in the database change.
	 */
	public function test_a_statement_beyond_the_packet_limit_is_described_for_both_of_its_checks(): void {
		self::text( 'internal' );
		foreach ( [ 'restore', 'database_apply' ] as $kind ) {
			$text = Messages::job_error( 'database_restore_packet_limit', $kind );
			self::assertSame( 'A statement of the database dump of this backup is larger than the database server takes in one statement (max_allowed_packet), so the database import stopped and did not send it.', $text['message'] );
			self::assertStringContainsString( 'The job log names the table and the max_allowed_packet that the statement needs.', $text['hint'] );
			self::assertStringContainsString( 'Tables that the import created before it are private copies, which the job’s cleanup removes.', $text['hint'] );
			self::assertStringContainsString( 'For an import by hand, stage the snapshot’s database directory again', $text['hint'] );
		}
	}

	#[RunInSeparateProcess]
	public function test_a_failed_job_is_described_as_its_kind_and_a_background_undo_review_as_one(): void {
		self::text( 'internal' );
		$job        = new Job( '20261126T120000Z-0c0e10', JobType::FilePlan, 'manual', 1_800_000_000 );
		$job->state = JobState::Failed;
		$job->error = new JobError( 'file_staging_gone', 'This restore has no eligible staged files.', false );
		// The preview of an apply: restoring the snapshot again is the way on.
		self::assertSame( 'file_plan', Messages::kind( $job ) );
		self::assertStringContainsString( 'Restore the snapshot to staging again', Messages::job_failure( $job )['hint'] );
		// The review of an undo: a new restore would not be the one that the apply came from.
		$job->data = [ 'undo' => true ];
		self::assertSame( 'undo_review', Messages::kind( $job ) );
		self::assertStringContainsString( 'Without them this apply cannot be undone.', Messages::job_failure( $job )['hint'] );
		$job->error = null;
		self::assertSame( Messages::job_error( 'internal' ), Messages::job_failure( $job ) );
	}

	/**
	 * A check reads every sampled pack whole once its header is read, whatever memory is left:
	 * only blobs that cannot be opened are left unverified, and the finding of a pack that could
	 * not be read at all (pack_unread) is gone.
	 */
	#[RunInSeparateProcess]
	public function test_blobs_that_a_check_could_not_open_in_the_memory_left_have_a_label_of_their_own(): void {
		self::text( 'internal' );
		$label = Messages::check_finding( 'pack_memory' );
		self::assertNotSame( Messages::check_finding( 'some_other_finding' ), $label );
		self::assertSame( 'Some blobs of a sampled pack could not be verified in the memory that PHP has left. The pack matches its name, but those blobs may still be damaged. Raise PHP\'s memory limit and check again, or verify them with "restic check --read-data" on another computer.', $label );
		self::assertSame( Messages::check_finding( 'some_other_finding' ), Messages::check_finding( 'pack_unread' ) );
	}

	/**
	 * A sampled pack whose header does not fit into the memory left is read for its hash alone: its
	 * label says that the pack matches its name and that its blobs were not verified, and what to
	 * do, as the label of blobs not opened does.
	 */
	#[RunInSeparateProcess]
	public function test_a_pack_whose_header_a_check_could_not_read_in_the_memory_left_has_a_label_of_its_own(): void {
		self::text( 'internal' );
		$label = Messages::check_finding( 'pack_header_memory' );
		self::assertNotSame( Messages::check_finding( 'some_other_finding' ), $label );
		self::assertNotSame( Messages::check_finding( 'pack_memory' ), $label );
		self::assertSame( 'The header of a sampled pack does not fit into the memory that PHP has left, so its blobs were not verified. The pack matches its name, but its blobs may still be damaged. Raise PHP\'s memory limit and check again, or verify it with "restic check --read-data" on another computer.', $label );
	}

	/**
	 * The findings of a check that have a label have one of their own, not the one of an unknown
	 * code, and no two share one.
	 */
	#[RunInSeparateProcess]
	public function test_the_findings_of_a_check_have_labels_of_their_own(): void {
		self::text( 'internal' );
		$unknown = Messages::check_finding( 'some_other_finding' );
		$labels  = [];
		foreach ( [ 'index_unreadable', 'pack_in_several_indexes', 'pack_missing', 'pack_size', 'pack_unindexed', 'snapshot_unreadable', 'blob_missing', 'tree_unreadable', 'pack_hash', 'pack_header', 'blob_corrupt', 'compressed_unverified', 'pack_memory', 'pack_header_memory' ] as $code ) {
			$labels[ $code ] = Messages::check_finding( $code );
			self::assertNotSame( $unknown, $labels[ $code ], $code );
		}
		self::assertSame( $labels, array_unique( $labels ), 'No two findings share a label.' );
	}

	#[RunInSeparateProcess]
	public function test_a_rehearsal_refused_for_a_table_name_names_the_table_escaped_and_says_what_to_do(): void {
		self::text( 'internal' );
		$job        = new Job( '20261127T120000Z-0c0e11', JobType::Restore, 'manual', 1_800_000_000 );
		$job->state = JobState::Failed;
		$job->error = new JobError( 'database_restore_name', 'The database dump contains a table or view whose name has a character that does not print as itself; it is not restored.', false );
		$general    = Messages::job_failure( $job );
		self::assertSame( Messages::job_error( 'database_restore_name', 'restore' ), $general, 'Without the name the general text.' );
		self::assertStringContainsString( 'The job log names the table, escaped.', $general['hint'] );
		self::assertStringContainsString( 'restore the database by hand with the command-line client', $general['hint'] );
		self::assertStringContainsString( 'rename the table on the site, or leave it out of the backup', $general['hint'] );
		$job->data['database_refused_name'] = '"wp_po\\u202ests"';
		$named                              = Messages::job_failure( $job );
		self::assertSame( 'The database dump of this backup has a table or view named "wp_po\\u202ests", with a character that does not print as itself or with a dot, a slash or a backslash, so the database rehearsal did not import it.', $named['message'] );
		self::assertSame( $general['hint'], $named['hint'] );
		// The name of another code's job is not used.
		$job->error = new JobError( 'database_restore_format', 'The SQL dump could not be verified.', false );
		self::assertSame( Messages::job_error( 'database_restore_format', 'restore' ), Messages::job_failure( $job ) );
	}

	/**
	 * A pattern that would leave out a folder of the backup (issue #92): the job says that the
	 * backup stopped and where the pattern comes from, and the settings page names the pattern and
	 * the folder. The job's text does not say that no snapshot was written: a tick that was ended
	 * after it saved the snapshot leaves one, and the job that meets the pattern at its next tick
	 * fails with this code all the same (docs/02 §6.1).
	 */
	#[RunInSeparateProcess]
	public function test_a_refused_exclude_pattern_is_named_with_its_folder_and_what_to_do(): void {
		$job = self::text( 'exclude_too_broad' );
		self::assertStringContainsString( 'The backup stopped: an exclude pattern would leave out a folder of the backup, or everything in it.', $job );
		self::assertStringNotContainsString( 'no snapshot', $job );
		self::assertStringContainsString( 'The log of the job names the pattern and the folder.', $job );
		self::assertStringContainsString( 'under "What to back up" in the settings', $job );
		self::assertStringContainsString( 'the filter backups_for_restic_backup_excludes', $job );
		self::assertSame(
			'The pattern "/*" would leave out /srv/site, or everything in it. A pattern may leave out files and folders inside the WordPress, content and uploads folders and the additional directories, but not one of these folders, nor everything in one. Remove the pattern or make it narrower.',
			Messages::validation(
				[
					'code'    => 'exclude_too_broad',
					'pattern' => '/*',
					'folder'  => '/srv/site',
				]
			)
		);
	}

	#[RunInSeparateProcess]
	public function test_a_constant_that_fails_its_checks_is_named_with_what_is_wrong_and_never_with_its_value(): void {
		$job = self::text( 'constant_invalid' );
		self::assertStringContainsString( 'A constant in wp-config.php is not valid.', $job );
		self::assertStringContainsString( 'The Environment tab names it and says what is wrong with it.', $job );
		self::assertStringContainsString( 'Until then a job that needs the repository is refused, a scheduled one stops at its first step, and the recovery kit is not shown', $job );

		$invalid = Messages::check(
			new Check(
				'constants',
				Check::CRITICAL,
				'invalid',
				[
					'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => 'invalid_characters',
					'BACKUPS_FOR_RESTIC_REST_USERNAME'  => 'too_long',
				]
			)
		);
		self::assertSame( 'A constant in wp-config.php is not valid', $invalid['label'] );
		self::assertSame( 'BACKUPS_FOR_RESTIC_REPOSITORY_URL holds a line break, another control character or bytes that are not UTF-8. BACKUPS_FOR_RESTIC_REST_USERNAME is longer than the setting allows. Correct or remove it in wp-config.php. Until then a job that needs the repository is refused, a scheduled one stops at its first step, and the recovery kit is not shown, as the plugin takes the setting neither from the constant nor from the settings page.', $invalid['description'] );

		$sentences = [
			'not_text'  => 'BACKUPS_FOR_RESTIC_REST_USERNAME is not a text.',
			'something' => 'BACKUPS_FOR_RESTIC_REST_USERNAME is not valid for its setting.',
		];
		foreach ( $sentences as $code => $sentence ) {
			$texts = Messages::check( new Check( 'constants', Check::CRITICAL, 'invalid', [ 'BACKUPS_FOR_RESTIC_REST_USERNAME' => $code ] ) );
			self::assertStringStartsWith( $sentence . ' Correct or remove it', $texts['description'], $code );
		}

		$valid = Messages::check( new Check( 'constants', Check::GOOD, 'valid' ) );
		self::assertSame( 'The constants in wp-config.php are valid', $valid['label'] );
		self::assertSame( '', $valid['description'] );
	}
}
