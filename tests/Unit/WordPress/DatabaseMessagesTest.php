<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\WordPress;

use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Jobs\Apply\DatabaseChanges;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\WordPress\Messages;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Texts of the database restore that say what happened and what to do next. Messages calls
 * WordPress's __(), so each test loads a stub in a process of its own.
 */
final class DatabaseMessagesTest extends TestCase {

	/**
	 * Message and hint of a job error, joined.
	 *
	 * @param string $code Job error code.
	 */
	private static function text( string $code, string $type = '' ): string {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/WordPress/translate.php';
		$texts = Messages::job_error( $code, $type );
		return $texts['message'] . ' ' . $texts['hint'];
	}

	#[RunInSeparateProcess]
	public function test_errors_that_are_retried_are_shown_only_after_the_last_attempt_and_say_so(): void {
		foreach ( [ 'database_exchange_sessions', 'database_exchange_lapsed', 'database_restore_busy' ] as $code ) {
			$text = self::text( $code );
			self::assertStringContainsString( 'stopped', $text, $code );
			self::assertDoesNotMatchRegularExpression( '/tries again|retries|next attempt/', $text, $code );
		}
		// What is known is the last attempt: an earlier one may have failed for another reason.
		foreach ( [ 'database_exchange_sessions', 'database_exchange_lapsed' ] as $code ) {
			self::assertStringContainsString( 'in the last of the job\'s attempts', self::text( $code ), $code );
			self::assertDoesNotMatchRegularExpression( '/several attempts|each time/', self::text( $code ), $code );
		}
		self::assertStringContainsString( 'review and confirm the database change again', self::text( 'database_exchange_sessions' ) );
		self::assertStringContainsString( 'review and confirm the database change again', self::text( 'database_exchange_lapsed' ) );
	}

	#[RunInSeparateProcess]
	public function test_a_lapsed_exchange_points_to_the_jobs_log_and_names_a_slow_host_as_one_cause_among_others(): void {
		// The code ends an attempt as lapsed where its request stopped or was held up, also where it
		// came and began none before the maintenance ended, and where the job's record could not be
		// read at a renewal. The hint sends the operator to the log, which can have dropped an
		// entry, and promises no cause there. Before, the hint named the host alone, and the message
		// spoke only of an attempt that ended.
		require_once dirname( __DIR__, 2 ) . '/Fixtures/WordPress/translate.php';
		$texts = Messages::job_error( 'database_exchange_lapsed' );
		$hint  = $texts['hint'];
		self::assertStringStartsWith( 'The request that was to run the table exchange came, and stopped or was held up before the exchange,', $texts['message'] );
		self::assertStringStartsWith( 'See the job\'s log for the cause:', $hint );
		self::assertStringContainsString( 'as on a host that holds up or ends PHP requests', $hint );
		self::assertStringContainsString( 'the job\'s record could not be read while the site was in maintenance', $hint );
		self::assertStringNotContainsString( 'Ask the host about it', $hint );
	}

	#[RunInSeparateProcess]
	public function test_the_hint_after_no_request_came_names_the_run_up_to_the_exchange_first_and_what_the_plugin_counts_on(): void {
		// A single tick may not bring the job to its exchange; the run until idle does, and says when
		// to run the command again. The plugin counts on its own requests to the site itself only.
		$text = self::text( 'database_exchange_unadmitted' );
		// What every path to it has in common, also the entry under loopback whose request could not
		// be sent, which left maintenance in its own tick. Before, the message said that the site
		// stayed up or left maintenance, one way for each path, and the job's error that the site was
		// not in maintenance for the exchange.
		self::assertStringStartsWith( 'No request that could run the table exchange came in time, so the job stopped: no live table was changed, and the site is up.', $text );
		self::assertStringNotContainsString( 'stayed up', $text );
		self::assertStringContainsString( 'Or run "wp backups-for-restic tick --until-idle" at a terminal, and "wp backups-for-restic tick" again when it says so.', $text );
		self::assertStringNotContainsString( 'twice', $text );
		self::assertStringContainsString( 'where the one that the plugin sent for the exchange did not, the plugin counts on none until one of its own arrives again', $text );
	}

	#[RunInSeparateProcess]
	public function test_the_refusal_of_a_new_job_names_a_database_change_that_waits_for_its_exchange(): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/WordPress/translate.php';
		$job     = static function ( JobType $type, array $data, string $step = 'swapping_database' ): Job {
			$job        = new Job( '20260101T000000Z-' . substr( hash( 'sha256', $type->value . $step . json_encode( $data ) ), 0, 6 ), $type, 'manual', 1 );
			$job->state = JobState::Running;
			$job->step  = $step;
			$job->data  = $data;
			return $job;
		};
		$generic = Messages::job_error( 'job_conflict' );
		$waiting = Messages::job_conflict( $job( JobType::DatabaseApply, [ 'database_waiting_since' => 1767225600 ] ) );
		self::assertStringContainsString( 'which waits for the request that runs its exchange of the live database tables', $waiting['message'] );
		self::assertStringContainsString( 'the Restores tab open in the browser that confirmed it', $waiting['hint'] );
		// Nothing ends the job at the end of its wait: its next run stops it, and until then it keeps
		// other jobs out. Before, the hint said that it ended by itself after 15 minutes.
		self::assertStringContainsString( 'once it has waited for 15 minutes, its next run stops it without changing a table', $waiting['hint'] );
		self::assertStringNotContainsString( 'by itself', $waiting['hint'] );
		self::assertStringEndsWith( 'Open that tab, or cancel the job, then start this one.', $waiting['hint'] );
		// In maintenance, before a request began the attempt, the job waits for that request; once
		// one began it, that is what is known: the state stays so also where that request was
		// killed in its wait, until the next tick finds the marker lapsed. Neither says that the site
		// is in maintenance now: the job's record of its entry can outlast the marker. Before, both
		// said that the job was exchanging the tables while the site was in maintenance, and then
		// that the exchange was under way and that the tables were being switched.
		$maintenance = Messages::job_conflict( $job( JobType::DatabaseUndo, [ 'database_maintenance' => 1767225600.5 ] ) );
		self::assertStringContainsString( 'which waits for the request that WordPress starts in maintenance to run its exchange of the live database tables', $maintenance['message'] );
		$exchanging = Messages::job_conflict(
			$job(
				JobType::DatabaseUndo,
				[
					'database_maintenance' => 1767225600.5,
					'database_admitted'    => 1767225600.5,
				]
			)
		);
		self::assertStringContainsString( 'whose exchange of the live database tables has begun in a request that WordPress started in maintenance. An exchange waits for earlier requests to end before it switches the tables.', $exchanging['message'] );
		self::assertStringNotContainsString( 'under way', $exchanging['message'] );
		foreach ( [ $maintenance, $exchanging ] as $texts ) {
			self::assertStringNotContainsString( 'while the site is in maintenance', $texts['message'] . ' ' . $texts['hint'] );
		}
		// The exchange usually takes seconds, and longer where earlier database sessions stay open,
		// so the blocked job is started again once the database job has ended; the minute stays for
		// a maintenance whose request never comes. Before, both said to start it again in a minute.
		self::assertStringContainsString( 'without that request the maintenance for it ends after a minute', $maintenance['hint'] );
		foreach ( [ $maintenance, $exchanging ] as $texts ) {
			self::assertStringStartsWith( 'The exchange usually takes seconds', $texts['hint'] );
			self::assertStringContainsString( 'and longer where database sessions from before the maintenance stay open, after which the job may try again', $texts['hint'] );
			self::assertStringEndsWith( 'Start this job again once the database job has ended.', $texts['hint'] );
			self::assertStringNotContainsString( 'in a minute', $texts['hint'] );
		}
		self::assertSame( 'Waiting for the request that WordPress starts in maintenance to switch the live database tables', Messages::job_step( $job( JobType::DatabaseApply, [ 'database_maintenance' => 1767225600.5 ] ) ) );
		$step = Messages::job_step(
			$job(
				JobType::DatabaseApply,
				[
					'database_maintenance' => 1767225600.5,
					'database_admitted'    => 1767225600.5,
				]
			)
		);
		self::assertStringStartsWith( 'Exchange of the live database tables begun by a request that WordPress started in maintenance', $step );
		// The state stays after the request that began the attempt stopped, until the next tick sees
		// it: the texts name the wait as a step of an exchange, not as what that request does now.
		foreach ( [ $exchanging['message'], $step ] as $text ) {
			self::assertStringContainsString( 'n exchange waits for earlier requests to end before it switches the tables', $text );
			self::assertStringNotContainsString( 'request waits', $text );
			self::assertStringNotContainsString( 'which waits', $text );
		}
		self::assertSame( $generic, Messages::job_conflict( $job( JobType::DatabaseApply, [], 'importing_database' ) ), 'An import says nothing of waiting.' );
		self::assertSame( $generic, Messages::job_conflict( $job( JobType::Backup, [], 'backing_up' ) ) );
		self::assertSame( $generic, Messages::job_conflict( null ) );
	}

	#[RunInSeparateProcess]
	public function test_a_server_that_cannot_be_asked_about_a_binding_stops_a_new_restore_and_points_to_no_log(): void {
		$text = self::text( 'database_binding_unasked' );
		self::assertStringContainsString( 'so no database restore can start now', $text );
		self::assertStringContainsString( 'Nothing was changed.', $text );
		self::assertStringNotContainsString( 'log', $text );
	}

	#[RunInSeparateProcess]
	public function test_a_failed_discard_says_where_its_database_error_is_also_when_the_log_is_full(): void {
		$text = self::text( 'database_discard_failed' );
		// The log takes nothing more once it reached its size limit (EventLog::MAX_BYTES), so it
		// names the error only where it has room; WP-CLI prints the error itself in any case.
		// Before, the hint said that the log names it, full or not.
		self::assertStringContainsString( 'The log of that database restore job names the database error, unless the log has reached its size limit of 1 MiB and records nothing more', $text );
		self::assertSame( 1048576, \BackupsForRestic\Jobs\EventLog::MAX_BYTES, 'The hint names the size limit of the log.' );
		self::assertStringContainsString( '"wp backups-for-restic database-discard" with that ID prints the error itself in any case.', $text );
		// What the failure leaves as it was meanwhile, and the next step.
		self::assertStringContainsString( 'Nothing was discarded: the binding stays, and so do its private tables, wherever they are, and no other database restore can start while it is there.', $text );
		self::assertStringEndsWith( 'Once the site reaches its database server again, open the review of the discard again.', $text );
	}

	#[RunInSeparateProcess]
	public function test_the_packet_hint_says_how_to_get_the_sql_and_which_limits_count(): void {
		$text = self::text( 'database_restore_packet' );
		self::assertStringContainsString( 'stage the snapshot’s database directory again with the rehearsal switched off', $text );
		self::assertStringContainsString( 'the importing client and the database server both need', $text );
		self::assertStringContainsString( 'When the plugin refused a row batch before sending it, the job log names the limit', $text );
	}

	#[RunInSeparateProcess]
	public function test_the_foreign_binding_hint_names_the_command_first_and_says_it_drops_nothing(): void {
		$text = self::text( 'database_exchange_foreign' );
		self::assertStringContainsString( 'the database, the server UUID and the table names', $text );
		self::assertStringContainsString( 'without dropping anything', $text );
		self::assertLessThan( (int) strpos( $text, 'by hand only where you can verify them' ), (int) strpos( $text, 'database-discard' ) );
	}

	#[RunInSeparateProcess]
	public function test_an_incomplete_session_list_names_what_the_server_needs(): void {
		$text = self::text( 'performance_schema' );
		self::assertStringContainsString( 'does not list every connection', $text );
		self::assertStringContainsString( 'performance_schema_max_thread_instances', $text );
		self::assertStringContainsString( 'PROCESS', $text );
	}

	#[RunInSeparateProcess]
	public function test_an_undo_points_to_the_retained_tables_and_a_restore_to_the_staged_sql(): void {
		foreach ( [ 'database_admin_capabilities', 'database_roles_invalid', 'database_roles_too_large', 'database_plugins_invalid', 'database_plugins_too_large', 'database_charset_lossy' ] as $code ) {
			$undo = self::text( $code, 'database_undo' );
			self::assertStringContainsString( 'the earlier database', $undo, $code );
			self::assertStringContainsString( 'Until the undo window ends, a database administrator can recover the earlier tables', $undo, $code );
			self::assertStringNotContainsString( 'staged SQL', $undo, $code );
			$apply = self::text( $code, 'database_apply' );
			self::assertStringContainsString( 'the backup', $apply, $code );
			self::assertStringContainsString( 'staged SQL files', $apply, $code );
			self::assertSame( $apply, self::text( $code ), $code );
		}
		self::assertStringContainsString( 'Give your account on this site a role that the earlier database also has', self::text( 'database_admin_capabilities', 'database_undo' ) );
		// Codes without an undo text of their own keep the restore's.
		self::assertSame( self::text( 'database_exchange_changed' ), self::text( 'database_exchange_changed', 'database_undo' ) );
	}

	#[RunInSeparateProcess]
	public function test_a_value_beyond_its_bound_is_named_with_the_bound(): void {
		foreach ( [ 'database_apply', 'database_undo' ] as $type ) {
			self::assertStringContainsString( 'larger than 1 MiB', self::text( 'database_roles_too_large', $type ) );
			self::assertStringContainsString( 'larger than 256 KiB', self::text( 'database_plugins_too_large', $type ) );
			// Also refused: a list that this plugin's entry would take beyond the bound.
			self::assertStringContainsString( 'or would be with Backups for restic added to it', self::text( 'database_plugins_too_large', $type ) );
		}
		$record = self::text( 'database_admin_capabilities_unreadable' );
		self::assertStringContainsString( 'stored more than once, longer than 64 KiB', $record );
		self::assertSame( $record, self::text( 'database_admin_capabilities_unreadable', 'database_undo' ) );
	}

	#[RunInSeparateProcess]
	public function test_every_answer_of_a_discard_has_its_own_text_and_only_a_database_failure_points_to_a_log(): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/WordPress/translate.php';
		$general = Messages::job_error( 'internal' );
		// The routes and WP-CLI answer the last three themselves: an unexpected failure, and the
		// runner lock that another request holds for a discard or for the end of a listing.
		// Before, the loop left out both of the lock's answers.
		$answered = [ 'database_discard_unexpected', 'database_discard_busy', 'database_discarded_busy' ];
		foreach ( [ ...DatabaseChanges::DISCARD_REFUSALS, ...DatabaseChanges::DISCARD_FAILURES, ...$answered ] as $code ) {
			$texts = Messages::job_error( $code );
			self::assertNotSame( $general, $texts, $code . ' has a text of its own.' );
			if ( ! in_array( $code, $answered, true ) ) {
				self::assertSame( $code, JobError::from_throwable( new JobConflict( 'Refused.', [ 'code' => $code ] ) )->code, $code . ' reaches the route and WP-CLI as it is.' );
			}
			if ( 'database_discard_failed' !== $code ) {
				self::assertStringNotContainsString( 'names the database error', $texts['message'] . ' ' . $texts['hint'], $code );
				self::assertStringNotContainsString( 'The log of', $texts['message'] . ' ' . $texts['hint'], $code );
			}
		}
		$unexpected = self::text( 'database_discard_unexpected' );
		self::assertStringContainsString( 'recorded nothing', $unexpected );
		self::assertStringContainsString( 'wp backups-for-restic database-discard', $unexpected );
		self::assertStringContainsString( 'Environment tab', self::text( 'database_discard_storage' ) );
		// The list of discarded bindings and the end of a listing answer it too: it claims no discard.
		self::assertStringNotContainsString( 'discarded.', self::text( 'database_discard_storage' ) );
		self::assertStringContainsString( 'show what is recorded', self::text( 'database_discard_storage' ) );
		// A discard, or its record, that met another request at work on the plugin's jobs.
		foreach ( [ 'database_discard_busy', 'database_discarded_busy' ] as $code ) {
			self::assertNotSame( $general, Messages::job_error( $code ), $code . ' has a text of its own.' );
			self::assertStringContainsString( 'Another request is working on the jobs of the plugin right now', self::text( $code ) );
		}
	}
}
