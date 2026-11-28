<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Connection\RepositoryAccess;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Database\Dump\Table;
use BackupsForRestic\Database\Restore\MysqliConnection as RestoreConnection;
use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Jobs\Backup\BackupServices;
use BackupsForRestic\Jobs\Backup\BackupSteps;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobSteps;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Jobs\Restore\DatabasePreview;
use BackupsForRestic\Jobs\Restore\RestoreRequest;
use BackupsForRestic\Jobs\Restore\RestoreServices;
use BackupsForRestic\Jobs\Restore\RestoreSteps;
use BackupsForRestic\Jobs\Runner;
use BackupsForRestic\Jobs\RunnerLock;
use BackupsForRestic\Secrets\EncryptedOptionStore;
use BackupsForRestic\Secrets\Secret;
use BackupsForRestic\Settings\SettingsStore;
use BackupsForRestic\Storage\PrivateDirectory;
use BackupsForRestic\Storage\SiteState;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\InMemoryOptions;
use BackupsForRestic\Tests\Support\InMemoryRestServer;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\RefusesTimestampSwitch;
use BackupsForRestic\Tests\Support\StagedDump;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * A request to cancel that reaches a restore during its database rehearsal, after every file
 * was staged (ADR 0037): the rehearsal stops, its tables go, and the staged files stay with a
 * job that succeeded. A real server, because the tables are real.
 */
final class RestoreRehearsalCancelTest extends TestCase {

	/** Where the staged dump lies in the snapshot; its manifest is one level above. */
	private const string SPOOL = '/site/spool';

	private static ?MysqliConnection $admin = null;

	private MysqliConnection $db;

	private string $database = '';

	private string $directory = '';

	private InMemoryOptions $options;

	private JobStore $jobs;

	private FrozenClock $clock;

	public static function setUpBeforeClass(): void {
		self::$admin = MysqliConnection::connect();
		if ( null === self::$admin ) {
			self::markTestSkipped( 'No MySQL or MariaDB server is reachable.' );
		}
	}

	protected function setUp(): void {
		$this->database = 'bfr_cancel_' . bin2hex( random_bytes( 6 ) );
		self::$admin?->execute( 'CREATE DATABASE `' . $this->database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
		$db = MysqliConnection::connect( $this->database );
		self::assertNotNull( $db );
		$this->db        = $db;
		$this->directory = (string) realpath( TempDir::create( 'rehearsal-cancel' ) );
		$this->options   = new InMemoryOptions();
		$this->clock     = new FrozenClock();
		( new PrivateDirectory( $this->directory . '/private' ) )->ensure();
		$this->jobs = new JobStore( $this->directory . '/private/jobs', new Redactor(), new SystemRandom() );
		( new SettingsStore( $this->options ) )->update(
			[
				'repository.url'  => 'https://backup.example.net:8000/site/',
				'setup.completed' => true,
			]
		);
	}

	protected function tearDown(): void {
		self::$admin?->execute( 'DROP DATABASE IF EXISTS `' . $this->database . '`' );
		TempDir::remove( $this->directory );
	}

	/**
	 * The services of a restore on the test's connection.
	 *
	 * @param bool $refusing Whether the site's connection refuses the switch of explicit_defaults_for_timestamp, as an older server does.
	 */
	private function services( bool $refusing = false ): RestoreServices {
		$private = new PrivateDirectory( $this->directory . '/private' );
		$secrets = new EncryptedOptionStore( $this->options, new Secret( 'salts' ), new SystemRandom() );
		$access  = new RepositoryAccess( ( new SettingsStore( $this->options ) )->load(), $secrets, new InMemoryRestServer(), new SystemRandom(), 'backups-for-restic-tests' );
		$mysqli  = $this->db->mysqli;
		return new RestoreServices(
			new BackupServices(
				( new SettingsStore( $this->options ) )->load(),
				$access,
				$private,
				$this->jobs,
				new SiteState( $this->options ),
				$this->clock,
				new SystemRandom(),
				new Identity( 'example.com', 'www-data' ),
				static fn ( Job $job ): BackupPlan => new BackupPlan( [] )
			),
			static fn (): DatabasePreview => new DatabasePreview( $refusing ? new RefusesTimestampSwitch( new RestoreConnection( $mysqli ) ) : new RestoreConnection( $mysqli ), 'wp_' )
		);
	}

	private function runner( RestoreServices $services ): Runner {
		$backup = new BackupSteps( $services->common );
		return new Runner( $this->jobs, new RunnerLock( $this->directory . '/runner.lock' ), new JobSteps( $backup, $backup, new RestoreSteps( $services, $backup ) ), $this->clock, new SystemRandom() );
	}

	/**
	 * A dump of twenty tables in the staging of a job, more than one tick of the rehearsal imports.
	 */
	private function stage( Job $job ): string {
		$dump = $this->directory . '/private/restores/' . $job->id . '/files' . self::SPOOL . '/database';
		mkdir( $dump, 0700, true );
		StagedDump::write( $dump );
		$tables = [];
		for ( $number = 0; $number < 20; ++$number ) {
			$name     = sprintf( 'wp_rows_%02d', $number );
			$sql      = StagedDump::with_updated_trailer( str_replace( '`wp_rows`', '`' . $name . '`', StagedDump::table() ) );
			$file     = ( new Table( $name, '', [], null, [] ) )->file();
			$tables[] = [
				'name'  => $name,
				'file'  => $file,
				'rows'  => 4,
				'bytes' => strlen( $sql ),
			];
			file_put_contents( $dump . '/' . $file, $sql );
		}
		unlink( $dump . '/' . ( new Table( 'wp_rows', '', [], null, [] ) )->file() );
		$manifest           = json_decode( (string) file_get_contents( $dump . '/manifest.json' ), true );
		$manifest['tables'] = $tables;
		file_put_contents( $dump . '/manifest.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
		file_put_contents( $this->directory . '/private/restores/' . $job->id . '/files' . self::SPOOL . '/manifest.json', '{}' );
		return $dump;
	}

	/**
	 * @return list<string> Tables that a rehearsal owns, by the mark in their comment.
	 */
	private function rehearsal_tables(): array {
		return array_column( $this->db->rows( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_COMMENT LIKE 'backups-for-restic-restore/1:%'" ), 'name' );
	}

	public function test_a_cancel_during_the_rehearsal_removes_its_tables_and_keeps_the_staged_files(): void {
		$request = RestoreRequest::from_input( str_repeat( 'ab', 32 ), [ '/site' ], true, true );
		$job     = $this->jobs->create( JobType::Restore, 'manual', $this->clock->seconds, $request->to_data() );
		$dump    = $this->stage( $job );
		// As the step restoring leaves the job once every file is staged and the rehearsal began.
		$services   = $this->services();
		$job->state = JobState::Running;
		$job->step  = 'restoring';
		$preview    = ( $services->preview ?? self::fail( 'No preview.' ) )();
		$preview->bind( $services, $job, self::SPOOL . '/manifest.json', 'https://example.com', null );
		$job->progress = [ 'phase' => 'database_import' ];
		self::assertFalse( $preview->advance( $services, $job, 0.0 ), 'The rehearsal is not done after one short tick.' );
		self::assertNotSame( [], $this->rehearsal_tables(), 'It has tables of its own by now.' );
		mkdir( $this->directory . '/private/jobs/' . $job->id . '/restore', 0700 );
		file_put_contents( $this->directory . '/private/jobs/' . $job->id . '/restore/entries.jsonl', "{}\n" );
		$this->jobs->save( $job );

		$this->runner( $services )->cancel( $job->id );
		for ( $tick = 0; $tick < 20; ++$tick ) {
			$this->runner( $this->services() )->tick( 5.0 );
			$done = $this->jobs->get( $job->id );
			if ( null === $done || $done->state->is_terminal() ) {
				break;
			}
		}
		$done = $this->jobs->get( $job->id );

		self::assertNotNull( $done );
		self::assertSame( JobState::Succeeded, $done->state, (string) $done->error?->message );
		self::assertSame( [], $this->rehearsal_tables(), 'The tables of the rehearsal are gone.' );
		self::assertArrayNotHasKey( 'database_binding', $done->data );
		self::assertArrayNotHasKey( 'database_report', $done->result );
		self::assertFileDoesNotExist( $this->directory . '/private/restores/' . $job->id . '/' . DatabasePreview::REPORT );
		self::assertFileDoesNotExist( $this->directory . '/private/restores/' . $job->id . '/' . RestoreServices::ARCHIVE, 'The archive that was asked for is not built either.' );
		self::assertFileExists( $dump . '/manifest.json', 'The staged files stay.' );
		self::assertCount( 2, $done->warnings );
		self::assertStringContainsString( 'database rehearsal stopped', $done->warnings[0] );
		self::assertStringContainsString( 'the ZIP was not built', $done->warnings[1] );
	}

	/**
	 * A rehearsal of the staged dump, bound and saved as the step restoring leaves it once every
	 * file is staged.
	 */
	private function bound( RestoreServices $services ): Job {
		$request = RestoreRequest::from_input( str_repeat( 'ab', 32 ), [ '/site' ], false, true );
		$job     = $this->jobs->create( JobType::Restore, 'manual', $this->clock->seconds, $request->to_data() );
		$this->stage( $job );
		$job->state = JobState::Running;
		$job->step  = 'restoring';
		( $services->preview ?? self::fail( 'No preview.' ) )()->bind( $services, $job, self::SPOOL . '/manifest.json', 'https://example.com', null );
		$job->progress = [ 'phase' => 'database_import' ];
		mkdir( $this->directory . '/private/jobs/' . $job->id . '/restore', 0700 );
		file_put_contents( $this->directory . '/private/jobs/' . $job->id . '/restore/entries.jsonl', "{}\n" );
		$this->jobs->save( $job );
		return $job;
	}

	/**
	 * Ticks the runner until the job ends.
	 *
	 * @param Job  $job      The restore.
	 * @param bool $refusing As for services().
	 */
	private function drive( Job $job, bool $refusing = false ): Job {
		for ( $tick = 0; $tick < 40; ++$tick ) {
			$this->runner( $this->services( $refusing ) )->tick( 5.0 );
			$done = $this->jobs->get( $job->id );
			if ( null === $done || $done->state->is_terminal() ) {
				break;
			}
		}
		$done = $this->jobs->get( $job->id );
		self::assertNotNull( $done );
		return $done;
	}

	/**
	 * No table and no binding of the rehearsal is left, so that the job store lets every other job
	 * start: a binding that stays refuses each of them with database_exchange_cleanup.
	 */
	private function assert_nothing_left( Job $done ): void {
		self::assertSame( [], $this->rehearsal_tables(), 'The tables of the rehearsal are gone.' );
		self::assertArrayNotHasKey( 'database_binding', $done->data );
		try {
			$this->jobs->create( JobType::Backup, 'schedule', $this->clock->seconds );
		} catch ( JobConflict $refused ) {
			self::fail( 'A backup job was refused: ' . $refused->getMessage() );
		}
	}

	/** As a server's configuration, its init_connect or a plugin earlier in the request leaves it. */
	private function notes_off(): void {
		self::assertTrue( $this->db->mysqli->query( 'SET SESSION sql_notes = 0' ), 'MariaDB 11.4 warns that sql_notes is deprecated, and sets it.' );
		self::assertSame( '0', $this->db->rows( 'SELECT @@SESSION.sql_notes AS notes' )[0]['notes'] );
	}

	/**
	 * On a session with sql_notes off. Before, on MariaDB the Session refused the first tick with
	 * database_restore_notes and then the cleanup, which drops tables only: the job kept its
	 * binding, and every later job, scheduled backups included, was refused.
	 */
	public function test_a_rehearsal_on_a_session_with_sql_notes_off_imports_and_leaves_nothing_behind(): void {
		$services = $this->services();
		$job      = $this->bound( $services );
		$this->notes_off();

		$done = $this->drive( $job );

		self::assertSame( JobState::Succeeded, $done->state, (string) $done->error?->message );
		self::assertSame( 20, $done->result['database_tables'] ?? null, 'Every table was imported and reported.' );
		$this->assert_nothing_left( $done );
		self::assertSame( '0', $this->db->rows( 'SELECT @@SESSION.sql_notes AS notes' )[0]['notes'], 'The session has its own setting back.' );
	}

	/**
	 * A rehearsal that created tables while notes counted, then is cancelled and cleaned up in a
	 * request with sql_notes off. Before, on MariaDB its tables stayed, with the binding.
	 */
	public function test_a_cleanup_on_a_session_with_sql_notes_off_removes_the_tables_and_the_binding(): void {
		$services = $this->services();
		$job      = $this->bound( $services );
		self::assertFalse( ( $services->preview ?? self::fail( 'No preview.' ) )()->advance( $services, $job, 0.0 ) );
		self::assertNotSame( [], $this->rehearsal_tables(), 'It has tables of its own by now.' );
		$this->jobs->save( $job );
		$this->runner( $services )->cancel( $job->id );
		$this->notes_off();

		$done = $this->drive( $job );

		self::assertSame( JobState::Succeeded, $done->state, (string) $done->error?->message );
		$this->assert_nothing_left( $done );
	}

	/**
	 * A row limit of 0 for every read of the site's session, as the server's init_connect can
	 * set it: the rehearsal's own reads have a LIMIT of their own or run in a Session, which lifts
	 * it, also the destination that every tick and every cleanup compares.
	 */
	public function test_a_rehearsal_and_its_cleanup_under_a_row_limit_of_0_leave_nothing_behind(): void {
		$this->db->execute( 'SET SESSION sql_select_limit = 0' );
		try {
			$services = $this->services();
			$job      = $this->bound( $services );
			$done     = $this->drive( $job );
			$limit    = $this->db->rows( 'SELECT @@SESSION.sql_select_limit AS rows_limit LIMIT 1' )[0]['rows_limit'];
		} finally {
			$this->db->execute( 'SET SESSION sql_select_limit = DEFAULT' );
		}
		self::assertSame( '0', $limit, 'The session has its own limit back.' );
		self::assertSame( JobState::Succeeded, $done->state, (string) $done->error?->message );
		self::assertSame( 20, $done->result['database_tables'] ?? null );
		$this->assert_nothing_left( $done );
	}

	/** @return iterable<string, array{string}> */
	public static function sessions_that_refuse_an_import(): iterable {
		yield 'autocommit off' => [ 'SET SESSION autocommit = 0' ];
		yield 'a transaction of someone else' => [ 'START TRANSACTION' ];
	}

	/**
	 * A condition of the session that refuses an import ends the rehearsal before it records its
	 * binding: nothing is left that its cleanup would have to remove, under the condition or later.
	 *
	 * @param string $statement Leaves the condition on the site's session.
	 */
	#[DataProvider( 'sessions_that_refuse_an_import' )]
	public function test_a_rehearsal_that_meets_a_session_that_refuses_an_import_records_no_binding( string $statement ): void {
		$request    = RestoreRequest::from_input( str_repeat( 'ab', 32 ), [ '/site' ], false, true );
		$job        = $this->jobs->create( JobType::Restore, 'manual', $this->clock->seconds, $request->to_data() );
		$services   = $this->services();
		$job->state = JobState::Running;
		$job->step  = 'restoring';
		$this->stage( $job );
		$this->db->execute( $statement );
		try {
			( $services->preview ?? self::fail( 'No preview.' ) )()->bind( $services, $job, self::SPOOL . '/manifest.json', 'https://example.com', null );
			self::fail( 'A rehearsal was bound on a session that refuses an import.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_restore_failed', $refused->context()['code'] ?? null, $refused->getMessage() );
		} finally {
			$this->db->execute( 'ROLLBACK' );
			$this->db->execute( 'SET SESSION autocommit = 1' );
		}
		self::assertArrayNotHasKey( 'database_binding', $job->data );
		$job->state = JobState::Failed;
		$this->jobs->save( $job );
		$this->assert_nothing_left( $job );
	}

	/**
	 * A cleanup that meets autocommit off, which a site's writes do not survive, so that it is of
	 * the moment, as code earlier in the request leaves it: the cleanup of that request is refused
	 * and keeps the binding, and the heartbeat's next request removes the tables and the binding.
	 */
	public function test_a_cleanup_that_meets_autocommit_off_goes_through_in_the_next_request(): void {
		$services = $this->services();
		$job      = $this->bound( $services );
		self::assertFalse( ( $services->preview ?? self::fail( 'No preview.' ) )()->advance( $services, $job, 0.0 ) );
		$this->jobs->save( $job );
		$this->runner( $services )->cancel( $job->id );
		$this->db->execute( 'SET SESSION autocommit = 0' );
		try {
			$done = $this->drive( $job );
		} finally {
			$this->db->execute( 'SET SESSION autocommit = 1' );
		}
		self::assertSame( JobState::Failed, $done->state );
		self::assertArrayHasKey( 'database_binding', $done->data, 'The cleanup of that request was refused.' );
		// As Container::clean_database_previews() does, until the cleanup reaches its end.
		$preview = ( $this->services()->preview ?? self::fail( 'No preview.' ) )();
		$tick    = 0;
		do {
			$cleaned = $preview->clean( $done, microtime( true ) + 5.0 );
			$this->jobs->save( $done );
		} while ( ! $cleaned && ++$tick < 20 );
		$this->assert_nothing_left( $done );
	}

	/**
	 * A server that does not let the session switch explicit_defaults_for_timestamp on, as MariaDB
	 * 10.6.8 (read only, 1238) and MySQL 5.7.37 (1227) answer with their default settings, here
	 * the site's connection that refuses it as they do: the rehearsal goes on with the server's
	 * implicit TIMESTAMP defaults, as an import by hand there would, and its log and its report say
	 * so; the report holds up no exchange for it. Before, its first step refused every import.
	 */
	public function test_a_rehearsal_on_a_server_that_refuses_the_timestamp_switch_goes_on_and_says_so(): void {
		$before = $this->db->rows( "SHOW SESSION VARIABLES LIKE 'explicit_defaults_for_timestamp'" )[0]['Value'] ?? null;
		if ( 'ON' === $before && true !== $this->db->mysqli->query( 'SET SESSION explicit_defaults_for_timestamp = 0' ) ) {
			self::markTestSkipped( 'The server does not let this account switch explicit_defaults_for_timestamp off for its session (' . $this->db->mysqli->errno . ').' );
		}
		try {
			$services = $this->services( true );
			$job      = $this->bound( $services );
			$done     = $this->drive( $job, true );
			$after    = $this->db->rows( "SHOW SESSION VARIABLES LIKE 'explicit_defaults_for_timestamp'" )[0]['Value'] ?? null;
		} finally {
			if ( 'ON' === $before ) {
				$this->db->execute( 'SET SESSION explicit_defaults_for_timestamp = 1' );
			}
		}
		self::assertSame( JobState::Succeeded, $done->state, (string) $done->error?->message );
		self::assertSame( 20, $done->result['database_tables'] ?? null, 'Every table was imported and reported.' );
		self::assertSame( 'OFF', $after, 'Nothing was given back that the server refused.' );
		$said = array_filter( $this->jobs->log( $done )->read( 200 ), static fn ( array $entry ): bool => 'implicit_timestamp_defaults' === ( $entry['context']['finding'] ?? null ) );
		self::assertCount( 1, $said, 'The log says so, once.' );
		$report = json_decode( (string) file_get_contents( $this->directory . '/private/' . ( $done->result['database_report'] ?? '' ) ), true, flags: JSON_THROW_ON_ERROR );
		self::assertContains(
			[
				'code'  => 'implicit_timestamp_defaults',
				'table' => '',
			],
			$report['findings']
		);
		self::assertNotContains( 'implicit_timestamp_defaults', $report['swap_preflight']['blockers'] );
		$this->assert_nothing_left( $done );
	}
}
