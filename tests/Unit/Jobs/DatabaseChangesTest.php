<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Jobs;

use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\SwapCatalog;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\Apply\DatabaseChanges;
use BackupsForRestic\Jobs\Apply\DatabaseGeneration;
use BackupsForRestic\Jobs\Apply\DatabaseReview;
use BackupsForRestic\Jobs\Apply\ExchangeSite;
use BackupsForRestic\Jobs\EventLog;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\FileMaintenance;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FixedRandom;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Job-level recovery of database generations. The server here only identifies itself;
 * every other statement fails the test, so nothing can be dropped or changed by mistake.
 */
final class DatabaseChangesTest extends TestCase {

	private const string UUID = '08a6c803-e508-11f1-b766-1a4b24ab2573';

	private string $directory;

	private JobStore $jobs;

	private FrozenClock $clock;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'database-changes' );
		$this->clock     = new FrozenClock();
		$this->jobs      = new JobStore( $this->directory . '/jobs', new Redactor(), new FixedRandom() );
		mkdir( $this->directory . '/site' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/** A MySQL server that answers only who it is. */
	private function server( string $uuid = self::UUID, string $database = 'site' ): Connection {
		return new class( $uuid, $database ) implements Connection {
			public function __construct( private string $uuid, private string $database ) {}

			public function rows( string $sql ): array {
				if ( str_starts_with( $sql, 'SELECT DATABASE() AS db' ) ) {
					return [
						[
							'db'        => $this->database,
							'version'   => '8.4.11',
							'read_only' => '0',
							'name_case' => '0',
						],
					];
				}
				if ( "SHOW VARIABLES LIKE 'server_uuid'" === $sql ) {
					return [ [ 'Value' => $this->uuid ] ];
				}
				throw new \LogicException( 'Unexpected query: ' . $sql );
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'No statement may change this server: ' . $sql );
			}
		};
	}

	/**
	 * The service on one connection.
	 *
	 * @param \Closure(string):bool|null $admitted Whether the maintenance of a job admitted this request; by default it did.
	 */
	private function changes( Connection $server, ?\Closure $admitted = null ): DatabaseChanges {
		return $this->changes_through( static fn (): Connection => $server, $admitted );
	}

	/**
	 * The private tables of an import that one server holds.
	 *
	 * @return array<string,int|string>
	 */
	private static function binding( string $token, string $uuid = self::UUID, string $database = 'site' ): array {
		return [
			'version'     => 1,
			'prefix'      => 'wp_',
			'fingerprint' => str_repeat( 'f', 64 ),
			'count'       => 2,
			'token'       => $token,
			'database'    => $database,
			'uuid'        => $uuid,
		];
	}

	/**
	 * A finished database apply with its saved data.
	 *
	 * @param array<string,mixed> $data Job data.
	 */
	private function owner( string $id, array $data, JobState $state = JobState::Failed ): Job {
		$job        = new Job( $id, JobType::DatabaseApply, 'manual', $this->clock->seconds );
		$job->state = $state;
		$job->data  = [
			'restore' => '20251231T000000Z-000000',
			'user'    => 1,
			'digest'  => str_repeat( 'd', 64 ),
		] + $data;
		$this->jobs->save( $job );
		return $job;
	}

	public function test_only_a_database_job_whose_exchange_waits_in_its_maintenance_waits_for_a_request_that_it_admitted(): void {
		$admitted = new \ArrayObject( [ 'job' => null ] );
		$changes  = $this->changes( $this->server(), static fn ( string $job ): bool => $admitted['job'] === $job );
		$job      = static function ( JobType $type, JobState $state = JobState::Running, string $step = 'swapping_database', bool $maintenance = true ): Job {
			$job        = new Job( '20260101T000000Z-' . substr( hash( 'sha256', $type->value . $state->value . $step . ( $maintenance ? '1' : '0' ) ), 0, 6 ), $type, 'manual', 1 );
			$job->state = $state;
			$job->step  = $step;
			$job->data  = $maintenance ? [ 'database_maintenance' => 1767225600.5 ] : [];
			return $job;
		};
		self::assertTrue( $changes->awaits_admission( $job( JobType::DatabaseApply ) ) );
		self::assertTrue( $changes->awaits_admission( $job( JobType::DatabaseUndo ) ) );
		self::assertFalse( $changes->awaits_admission( $job( JobType::Apply ) ), 'A file apply has its own maintenance.' );
		self::assertFalse( $changes->awaits_admission( $job( JobType::DatabaseApply, JobState::Failed ) ) );
		self::assertFalse( $changes->awaits_admission( $job( JobType::DatabaseApply, JobState::Running, 'preparing_database' ) ) );
		self::assertFalse( $changes->awaits_admission( $job( JobType::DatabaseApply, JobState::Running, 'swapping_database', false ) ), 'The exchange has not put the site into maintenance yet.' );
		$waiting         = $job( JobType::DatabaseApply );
		$admitted['job'] = $waiting->id;
		self::assertFalse( $changes->awaits_admission( $waiting ), 'This request runs the exchange.' );
		self::assertTrue( $changes->awaits_admission( $job( JobType::DatabaseUndo ) ), 'The maintenance of another job admitted this request.' );
	}

	public function test_only_a_database_job_at_its_exchange_says_whether_it_waits_or_holds_the_site(): void {
		$job         = static function ( JobType $type, array $data, JobState $state = JobState::Running, string $step = 'swapping_database' ): Job {
			$job        = new Job( '20260101T000000Z-' . substr( hash( 'sha256', $type->value . $state->value . $step . json_encode( $data ) ), 0, 6 ), $type, 'manual', 1 );
			$job->state = $state;
			$job->step  = $step;
			$job->data  = $data;
			return $job;
		};
		$waiting     = [ 'database_waiting_since' => 1767225600 ];
		$maintenance = [ 'database_maintenance' => 1767225600.5 ];
		self::assertSame( 'waiting', DatabaseChanges::exchange( $job( JobType::DatabaseApply, $waiting ) ) );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $job( JobType::DatabaseUndo, $maintenance ) ) );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $job( JobType::DatabaseApply, $waiting + $maintenance ) ), 'Maintenance comes first.' );
		self::assertNull( DatabaseChanges::exchange( $job( JobType::DatabaseApply, [] ) ) );
		self::assertNull( DatabaseChanges::exchange( $job( JobType::Apply, $maintenance ) ), 'A file apply has its own maintenance.' );
		self::assertNull( DatabaseChanges::exchange( $job( JobType::DatabaseApply, $maintenance, JobState::Failed ) ) );
		self::assertNull( DatabaseChanges::exchange( $job( JobType::DatabaseUndo, $waiting, JobState::Running, 'recording' ) ) );
	}

	public function test_a_request_that_the_site_sent_to_itself_counts_for_a_job_from_its_confirmation_on(): void {
		$job = new Job( '20260101T000000Z-abcdef', JobType::DatabaseApply, 'manual', 1767225600 );
		// A job that an earlier version confirmed: from the second after its creation.
		self::assertSame( 1767225601.0, DatabaseChanges::since( $job ) );
		$job->data['database_since'] = 1767225600.731248;
		self::assertSame( 1767225600.731248, DatabaseChanges::since( $job ) );
		$job->data['database_since'] = 1767225600;
		self::assertSame( 1767225600.0, DatabaseChanges::since( $job ) );
		$job->data['database_since'] = '1767225600.5';
		self::assertSame( 1767225601.0, DatabaseChanges::since( $job ), 'A value that is no number counts as none.' );
	}

	public function test_a_database_job_whose_admitted_request_began_the_attempt_of_its_maintenance_is_exchanging(): void {
		$job         = static function ( JobType $type, array $data, JobState $state = JobState::Running, string $step = 'swapping_database' ): Job {
			$job        = new Job( '20260101T000000Z-' . substr( hash( 'sha256', $type->value . $state->value . $step . json_encode( $data ) ), 0, 6 ), $type, 'manual', 1 );
			$job->state = $state;
			$job->step  = $step;
			$job->data  = $data;
			return $job;
		};
		$maintenance = [ 'database_maintenance' => 1767225600.5 ];
		$begun       = $maintenance + [ 'database_admitted' => 1767225600.5 ];
		self::assertSame( 'exchanging', DatabaseChanges::exchange( $job( JobType::DatabaseApply, $begun ) ) );
		self::assertSame( 'exchanging', DatabaseChanges::exchange( $job( JobType::DatabaseUndo, $begun ) ) );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $job( JobType::DatabaseApply, $maintenance + [ 'database_admitted' => 1767225540.25 ] ) ), 'An attempt of an earlier maintenance is not this one\'s.' );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $job( JobType::DatabaseApply, $maintenance + [ 'database_admitted' => '1767225600.5' ] ) ) );
		// A request that is admitted waits for the runner while no attempt began, also before the
		// entry was saved, and ends once one began or the job went on.
		self::assertTrue( DatabaseChanges::awaits_attempt( $job( JobType::DatabaseApply, $maintenance ) ) );
		self::assertTrue( DatabaseChanges::awaits_attempt( $job( JobType::DatabaseUndo, [] ) ) );
		self::assertFalse( DatabaseChanges::awaits_attempt( $job( JobType::DatabaseApply, $begun ) ) );
		self::assertFalse( DatabaseChanges::awaits_attempt( $job( JobType::DatabaseApply, [], JobState::Running, 'recording' ) ) );
		self::assertFalse( DatabaseChanges::awaits_attempt( $job( JobType::DatabaseApply, $maintenance, JobState::Failed ) ) );
		self::assertFalse( DatabaseChanges::awaits_attempt( $job( JobType::Apply, $maintenance ) ), 'A file apply has its own maintenance.' );
		self::assertFalse( DatabaseChanges::awaits_attempt( null ), 'A job that is gone.' );
	}

	public function test_a_stuck_generation_does_not_keep_older_ones_from_their_cleanup(): void {
		$older = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( '1', 32 ) ) ] );
		$newer = $this->owner( '20260101T000002Z-bbbbbb', [ 'database_owner' => self::binding( str_repeat( '2', 32 ) ) ] );
		try {
			$this->changes( $this->refusing() )->expire( false, microtime( true ) + 5 );
			self::fail( 'A stuck cleanup was not reported.' );
		} catch ( DatabaseFailed $stuck ) {
			self::assertSame( 1142, $stuck->context()['code'] ?? null );
		}
		foreach ( [ $newer, $older ] as $job ) {
			$saved = $this->jobs->get( $job->id );
			self::assertNotNull( $saved );
			self::assertTrue( $saved->result['database_cleanup_pending'] ?? false, 'Every due generation gets its turn: ' . $job->id );
			self::assertCount( 1, $saved->warnings );
		}
	}

	public function test_a_spent_request_reports_the_failure_it_met_and_leaves_the_rest_for_later(): void {
		$older = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( '1', 32 ) ) ] );
		$this->owner( '20260101T000002Z-bbbbbb', [ 'database_owner' => self::binding( str_repeat( '2', 32 ) ) ] );
		try {
			$this->changes( $this->refusing() )->expire( false, microtime( true ) - 1 );
			self::fail( 'A stuck cleanup was not reported.' );
		} catch ( DatabaseFailed ) {
			self::assertArrayNotHasKey( 'database_cleanup_pending', $this->jobs->get( $older->id )?->result ?? [] );
		}
	}

	private const string OTHER = '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002';

	/** The applied-and-failed import of another server, as a failover leaves it behind. */
	private function stranded( string $id = '20260101T000001Z-aaaaaa', string $uuid = self::OTHER ): Job {
		return $this->owner( $id, [ 'database_owner' => self::binding( str_repeat( 'c', 32 ), $uuid ) ] );
	}

	/**
	 * Expects one refusal code, or a refusal without a code.
	 *
	 * @param \Closure():mixed $work Work that must be refused.
	 */
	private static function refused( ?string $code, \Closure $work ): void {
		try {
			$work();
			self::fail( 'Expected the refusal ' . ( $code ?? 'without a code' ) );
		} catch ( JobConflict | DatabaseFailed $refusal ) {
			self::assertSame( $code, $refusal->context()['code'] ?? null, $refusal->getMessage() );
		}
	}

	public function test_a_binding_of_another_server_lets_backups_start_and_holds_only_a_new_database_apply(): void {
		$owner = $this->stranded();
		self::refused( 'database_exchange_cleanup', fn () => $this->jobs->create( JobType::Backup, 'schedule', $this->clock->seconds ) );
		self::assertTrue( $this->changes( $this->server() )->expire( false, microtime( true ) + 5 ) );
		$saved = $this->jobs->get( $owner->id );
		self::assertNotNull( $saved );
		self::assertSame( $this->clock->seconds, $saved->data['database_foreign'] ?? null );
		self::assertArrayHasKey( 'database_owner', $saved->data, 'Nothing is forgotten without a decision.' );
		self::assertCount( 1, $saved->warnings );
		self::assertStringContainsString( 'database-discard ' . $owner->id, $saved->warnings[0] );
		// The command shows what to drop; it drops nothing itself, so it comes first.
		self::assertStringContainsString( 'drops nothing', $saved->warnings[0] );
		self::assertLessThan( strpos( $saved->warnings[0], 'by hand' ), strpos( $saved->warnings[0], 'database-discard' ) );
		// Whether a new database apply waits is for its review, which asks the server
		// (DatabaseExchangeTest); the mark of another server holds no other job.
		self::assertTrue( $this->jobs->while_idle( static fn (): bool => true ) );
		$backup = $this->jobs->create( JobType::Backup, 'schedule', $this->clock->seconds );
		self::assertSame( JobState::Queued, $backup->state );
		self::assertSame( [], DatabaseGeneration::exclusions( $this->server(), $saved ), 'Nothing here can be proven to be one of its tables.' );
		// The heartbeat reports the binding once.
		$backup->state = JobState::Succeeded;
		$this->jobs->save( $backup );
		self::assertTrue( $this->changes( $this->server() )->expire( false, microtime( true ) + 5 ) );
		self::assertCount( 1, $this->jobs->get( $owner->id )?->warnings ?? [] );
	}

	public function test_a_failed_import_on_another_server_marks_its_binding_in_cleanup(): void {
		$owner       = $this->stranded();
		$owner->step = 'cleaning_up';
		$this->jobs->save( $owner );
		self::assertTrue( $this->changes( $this->server() )->step( JobType::DatabaseApply, 'cleaning_up' )->advance( $owner, $this->jobs->log( $owner ), microtime( true ) + 5 ) );
		self::assertIsInt( $this->jobs->get( $owner->id )?->data['database_foreign'] ?? null );
		$backup = $this->jobs->create( JobType::Backup, 'schedule', $this->clock->seconds );
		self::assertSame( JobState::Queued, $backup->state );
	}

	public function test_uninstall_forgets_a_binding_of_another_server_without_touching_any_table(): void {
		$owner = $this->stranded();
		self::assertTrue( $this->changes( $this->server() )->expire( true, microtime( true ) + 5 ) );
		self::assertArrayNotHasKey( 'database_owner', $this->jobs->get( $owner->id )?->data ?? [ 'database_owner' => true ] );
	}

	public function test_a_server_that_names_another_database_or_no_uuid(): void {
		$moved = $this->stranded( '20260101T000001Z-aaaaaa', self::UUID );
		self::assertTrue( $this->changes( $this->server( self::UUID, 'renamed' ) )->expire( false, microtime( true ) + 5 ) );
		self::assertArrayHasKey( 'database_foreign', $this->jobs->get( $moved->id )?->data ?? [] );
		// Without a readable UUID the server cannot be told apart from the original one.
		$unknown = $this->stranded( '20260101T000002Z-bbbbbb', self::UUID );
		self::refused( null, fn () => $this->changes( $this->server( '' ) )->expire( false, microtime( true ) + 5 ) );
		$saved = $this->jobs->get( $unknown->id );
		self::assertArrayNotHasKey( 'database_foreign', $saved?->data ?? [] );
		self::assertTrue( $saved?->result['database_cleanup_pending'] ?? false );
		self::refused( 'database_exchange_cleanup', fn () => $this->jobs->create( JobType::Backup, 'schedule', $this->clock->seconds ) );
	}

	public function test_the_review_and_the_apply_of_a_restore_whose_snapshot_holds_no_database_say_so(): void {
		$restore        = $this->jobs->create( JobType::Restore, 'manual', $this->clock->seconds, [ 'snapshot' => str_repeat( 'a', 64 ) ] );
		$restore->state = JobState::Failed;
		$restore->error = new JobError( 'database_not_in_snapshot', 'The snapshot has no site manifest, so it holds no database dump of this plugin to rehearse.', false );
		$this->jobs->save( $restore );
		$changes = $this->changes( $this->server() );
		// As the rehearsal said: a new rehearsal would find the same, so none is asked for.
		self::refused( 'database_not_in_snapshot', fn () => $changes->preview( $restore->id, 1 ) );
		self::refused( 'database_not_in_snapshot', fn () => $changes->start_apply( $restore->id, 1, str_repeat( 'b', 64 ) ) );
		self::assertSame( 'database_not_in_snapshot', JobError::from_throwable( new JobConflict( 'Refused.', [ 'code' => 'database_not_in_snapshot' ] ) )->code, 'The routes answer with the code.' );
		// A restore that does not exist still asks for one with a rehearsal.
		self::refused( 'database_review_required', fn () => $changes->preview( '20990101T000000Z-ffffff', 1 ) );
	}

	public function test_a_foreign_binding_is_discarded_with_its_private_names_and_nothing_is_dropped(): void {
		$owner     = $this->stranded();
		$preview   = $this->changes( $this->server() )->discard_review( $owner->id, 7 );
		$discarded = $this->changes( $this->server() )->discard( $owner->id, 7, 'rest', $preview['digest'] );
		self::assertSame( array_intersect_key( $preview, $discarded ) + [ 'until' => $this->clock->seconds + JobStore::DISCARD_LISTED_DAYS * 86400 ], $discarded );
		$base = '_bfr_r_' . str_repeat( 'c', 32 );
		self::assertSame(
			[
				'job'      => $owner->id,
				'database' => 'site',
				'server'   => self::OTHER,
				'tables'   => [ $base . '_p', $base . '_a', $base . '_u', $base . '_t0', $base . '_b0', $base . '_t1', $base . '_b1' ],
				// The Restores tab and WP-CLI list them until then.
				'until'    => $this->clock->seconds + JobStore::DISCARD_LISTED_DAYS * 86400,
			],
			$discarded
		);
		$saved = $this->jobs->get( $owner->id );
		self::assertNotNull( $saved );
		self::assertArrayNotHasKey( 'database_owner', $saved->data );
		// The confirmed digest is kept with the decision, not only in the log, which is written at best effort.
		self::assertSame(
			[
				'at'     => $this->clock->seconds,
				'user'   => 7,
				'via'    => 'rest',
				'digest' => $preview['digest'],
			] + array_diff_key( $discarded, [ 'until' => true ] ),
			$saved->data['database_discarded'] ?? null
		);
		self::assertStringContainsString( 'Nothing was dropped', $saved->warnings[0] ?? '' );
		self::assertContains( 'database_exchange_foreign', array_column( array_column( $this->jobs->log( $saved )->read( 5 ), 'context' ), 'code' ) );
		$backup = $this->jobs->create( JobType::DatabaseApply, 'manual', $this->clock->seconds );
		self::assertSame( JobState::Queued, $backup->state, 'Once discarded, another database apply may start.' );
		self::refused( 'database_binding_discarded', fn () => $this->changes( $this->server() )->discard( $owner->id, 7, 'rest', $preview['digest'] ) );
	}

	public function test_only_a_finished_binding_that_this_server_disowns_can_be_discarded(): void {
		$here = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( 'c', 32 ) ) ] );
		self::refused( 'database_binding_verified', fn () => $this->changes( $this->server() )->discard( $here->id, 1, 'wp-cli', str_repeat( 'd', 64 ) ) );
		self::assertArrayHasKey( 'database_owner', $this->jobs->get( $here->id )?->data ?? [] );
		self::refused( 'database_binding_missing', fn () => $this->changes( $this->server() )->discard( '20260101T000009Z-cccccc', 1, 'wp-cli', str_repeat( 'd', 64 ) ) );
		self::refused( 'database_binding_missing', fn () => $this->changes( $this->server() )->discard( 'not-a-job', 1, 'wp-cli', str_repeat( 'd', 64 ) ) );
		$running        = $this->stranded( '20260101T000002Z-bbbbbb' );
		$running->state = JobState::Running;
		$this->jobs->save( $running );
		self::refused( 'database_binding_busy', fn () => $this->changes( $this->server() )->discard( $running->id, 1, 'wp-cli', str_repeat( 'd', 64 ) ) );
		$running->state = JobState::Failed;
		$this->jobs->save( $running );
		$undo       = new Job( '20260101T000003Z-dddddd', JobType::DatabaseUndo, 'manual', $this->clock->seconds );
		$undo->data = [ 'apply' => $running->id ];
		$this->jobs->save( $undo );
		self::refused( 'database_binding_busy', fn () => $this->changes( $this->server() )->discard( $running->id, 1, 'wp-cli', str_repeat( 'd', 64 ) ) );
		self::refused( 'database_binding_unverified', fn () => $this->changes( $this->server( '' ) )->discard_review( $here->id, 1 ) );
	}

	/**
	 * A server whose replies are lost: every statement fails as after a dropped session.
	 *
	 * @param \ArrayObject<int,string> $queries Statements that reached it.
	 */
	private function lost( \ArrayObject $queries ): Connection {
		return new class( $queries ) implements Connection {
			/** @param \ArrayObject<int,string> $queries */
			public function __construct( private \ArrayObject $queries ) {}

			public function rows( string $sql ): array {
				$this->queries[] = $sql;
				throw new DatabaseFailed( 'Lost connection to the server.', [ 'code' => 2013 ] );
			}

			public function execute( string $sql ): int {
				$this->queries[] = $sql;
				throw new DatabaseFailed( 'Lost connection to the server.', [ 'code' => 2013 ] );
			}
		};
	}

	public function test_cleanup_after_a_lost_session_waits_for_a_later_tick_and_a_bound(): void {
		$job       = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( 'c', 32 ) ) ], JobState::Running );
		$job->step = 'swapping_database';
		$queries   = new \ArrayObject();
		$changes   = $this->changes( $this->lost( $queries ) );
		$log       = $this->jobs->log( $job );
		try {
			$changes->step( JobType::DatabaseApply, 'swapping_database' )->advance( $job, $log, microtime( true ) + 30 );
			self::fail( 'A lost session was not reported.' );
		} catch ( DatabaseFailed $busy ) {
			self::assertSame( 'database_restore_busy', $busy->context()['code'] ?? null );
		}
		$asked   = count( $queries );
		$cleanup = $changes->step( JobType::DatabaseApply, 'cleaning_up' );
		self::assertFalse( $cleanup->advance( $job, $log, microtime( true ) + 5 ), 'The cleanup of that request does not use the lost session.' );
		self::assertCount( $asked, $queries );
		// A later tick tries again; while the server stays unreachable it waits ten minutes at most.
		self::assertFalse( $cleanup->advance( $job, $log, microtime( true ) + 5 ) );
		self::assertGreaterThan( $asked, count( $queries ) );
		self::assertSame( $this->clock->seconds + 600, $job->data['database_reconcile_until'] ?? null );
		$this->clock->seconds += 599;
		self::assertFalse( $cleanup->advance( $job, $log, microtime( true ) + 5 ) );
		$this->clock->seconds += 1;
		try {
			$cleanup->advance( $job, $log, microtime( true ) + 5 );
			self::fail( 'The cleanup waited beyond its bound.' );
		} catch ( DatabaseFailed $busy ) {
			self::assertSame( 'database_restore_busy', $busy->context()['code'] ?? null );
		}
	}

	public function test_cleanup_reports_other_failures_at_once(): void {
		$job       = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => array_replace( self::binding( str_repeat( 'c', 32 ) ), [ 'version' => 2 ] ) ], JobState::Running );
		$job->step = 'cleaning_up';
		try {
			$this->changes( $this->server() )->step( JobType::DatabaseApply, 'cleaning_up' )->advance( $job, $this->jobs->log( $job ), microtime( true ) + 5 );
			self::fail( 'A damaged binding was not reported.' );
		} catch ( DatabaseFailed $failed ) {
			// Until 2026-11-28 a binding of another layout was refused with a FormatException
			// and reported as database_exchange_cleanup, whose text sends the administrator to
			// the database connection.
			self::assertSame( 'database_binding_unreadable', $failed->context()['code'] ?? null );
		}
		self::assertArrayNotHasKey( 'database_reconcile_until', $job->data );
	}

	public function test_a_packet_the_server_refused_is_reported_as_such_and_ends_the_session(): void {
		$job       = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( 'c', 32 ) ) ], JobState::Running );
		$job->step = 'importing_database';
		$server    = new class() implements Connection {
			public int $asked = 0;

			public function rows( string $sql ): array {
				++$this->asked;
				throw new DatabaseFailed( 'Got a packet bigger than max_allowed_packet bytes.', [ 'code' => 1153 ] );
			}

			public function execute( string $sql ): int {
				++$this->asked;
				throw new DatabaseFailed( 'Got a packet bigger than max_allowed_packet bytes.', [ 'code' => 1153 ] );
			}
		};
		$changes   = $this->changes( $server );
		try {
			$changes->step( JobType::DatabaseApply, 'importing_database' )->advance( $job, $this->jobs->log( $job ), microtime( true ) + 5 );
			self::fail( 'The refused packet was not reported.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_restore_packet', $refused->context()['code'] ?? null );
		}
		$asked = $server->asked;
		self::assertFalse( $changes->step( JobType::DatabaseApply, 'cleaning_up' )->advance( $job, $this->jobs->log( $job ), microtime( true ) + 5 ), 'The server closed that session.' );
		self::assertSame( $asked, $server->asked );
	}

	/** A third server, to which the site could move after the review. */
	private const string THIRD = '3f2504e0-4f89-11d3-9a0c-0305e82c3301';

	/**
	 * The service on a connection that a closure gives, as WordPress gives it.
	 *
	 * @param \Closure():Connection      $connection Connection.
	 * @param \Closure(string):bool|null $admitted Whether the maintenance of a job admitted this request; by default it did.
	 */
	private function changes_through( \Closure $connection, ?\Closure $admitted = null ): DatabaseChanges {
		$site = realpath( $this->directory . '/site' );
		self::assertIsString( $site );
		return new DatabaseChanges(
			$this->jobs,
			new Staging( $this->directory . '/restores', $this->jobs, $this->clock ),
			$this->clock,
			new FixedRandom(),
			24,
			'wp_',
			$connection,
			static fn ( int $user ): array => [],
			new FileMaintenance( $site ),
			static function (): void {},
			new ExchangeSite( 'backups-for-restic/backups-for-restic.php', static fn (): array => [ 'manage_options' ], static fn ( string $plugin ): bool => true, static fn ( string $path ): bool => false, $admitted ?? static fn ( string $job ): bool => true, static fn ( Job $job ): ?bool => true, static fn ( Job $job, bool $requests ): ?string => 'loopback', static fn ( Job $job, string $key ): bool => true, static fn ( ?string $key, float $since ): bool => true )
		);
	}

	/**
	 * A finished database apply whose binding names another server, with what its exchange recorded.
	 *
	 * @param array<string,mixed> $data Further job data.
	 */
	private function moved( string $id, array $data = [], JobState $state = JobState::Succeeded ): Job {
		return $this->owner( $id, [ 'database_owner' => self::binding( str_repeat( 'c', 32 ), self::OTHER ) ] + $data, $state );
	}

	/**
	 * What a review of a discard shows, without its digest.
	 *
	 * @param array<string,mixed> $review Review.
	 * @return array<string,mixed> Shown facts.
	 */
	private static function shown( array $review ): array {
		return array_diff_key( $review, array_flip( [ 'digest', 'applicable' ] ) );
	}

	public function test_the_review_of_a_discard_names_what_it_forgets_and_what_stays(): void {
		$until   = $this->clock->seconds + 3600;
		$applied = $this->moved(
			'20260101T000001Z-aaaaaa',
			[
				'database_generation' => 'applied',
				'retained_until'      => $until,
			]
		);
		// The server answers who it is and nothing else; it would refuse any other statement.
		$review = $this->changes( $this->server( self::UUID, 'moved' ) )->discard_review( $applied->id, 7 );
		$base   = '_bfr_r_' . str_repeat( 'c', 32 );
		self::assertSame(
			[
				'job'            => $applied->id,
				'restore'        => '20251231T000000Z-000000',
				'database'       => 'site',
				'server'         => self::OTHER,
				'connected'      => [
					'database' => 'moved',
					'server'   => self::UUID,
				],
				'tables'         => [ $base . '_p', $base . '_a', $base . '_u', $base . '_t0', $base . '_b0', $base . '_t1', $base . '_b1' ],
				'generation'     => 'applied',
				'retained_until' => $until,
				'undo_until'     => $until,
				'kept'           => DatabaseChanges::DISCARD_KEPT,
			],
			self::shown( $review )
		);
		self::assertSame( [ 'live_database', 'private_tables', 'job_record' ], DatabaseChanges::DISCARD_KEPT );
		self::assertTrue( $review['applicable'] );
		// Versioned and keyed to the confirming user as the review of an exchange is, by the same
		// function, and to the saved prefix and fingerprint of the binding, which it does not show.
		self::assertSame(
			DatabaseReview::digest(
				2,
				[
					'discard',
					7,
					self::shown( $review ),
					[
						'prefix'      => 'wp_',
						'fingerprint' => str_repeat( 'f', 64 ),
					],
				]
			),
			$review['digest']
		);
		self::assertSame( $applied->data, $this->jobs->get( $applied->id )?->data, 'A review changes nothing.' );
		self::assertSame( [], $this->jobs->log( $applied )->read(), 'A review writes nothing to the log.' );
		// An undo whose window has ended, or whose expiry has begun, no longer ends with the discard.
		$ended = $this->jobs->get( $applied->id );
		self::assertNotNull( $ended );
		$ended->data['retained_until'] = $this->clock->seconds;
		$this->jobs->save( $ended );
		$late = $this->changes( $this->server() )->discard_review( $applied->id, 7 );
		self::assertSame( [ 'applied', $this->clock->seconds, null ], [ $late['generation'], $late['retained_until'], $late['undo_until'] ] );
		$ended->data['retained_until']              = $until;
		$ended->data['database_cleanup_generation'] = 'applied';
		$this->jobs->save( $ended );
		self::assertNull( $this->changes( $this->server() )->discard_review( $applied->id, 7 )['undo_until'] );
		// An undone exchange keeps the generation that its undo replaced; an unfinished import has none.
		$undone = $this->moved(
			'20260101T000002Z-bbbbbb',
			[
				'database_generation' => 'undone',
				'retained_until'      => $until,
			]
		);
		$review = $this->changes( $this->server() )->discard_review( $undone->id, 7 );
		self::assertSame( [ 'undone', $until, null ], [ $review['generation'], $review['retained_until'], $review['undo_until'] ] );
		$review = $this->changes( $this->server() )->discard_review( $this->stranded( '20260101T000003Z-cccccc' )->id, 7 );
		self::assertSame( [ null, null, null ], [ $review['generation'], $review['retained_until'], $review['undo_until'] ] );
		self::assertSame( 'site', $review['connected']['database'] );
		// A generation that the plugin does not record is shown as none.
		$unknown = $this->moved( '20260101T000004Z-dddddd', [ 'database_generation' => 'prepared' ] );
		self::assertNull( $this->changes( $this->server() )->discard_review( $unknown->id, 7 )['generation'] );
	}

	public function test_the_digest_of_a_discard_covers_everything_that_its_review_shows(): void {
		$until  = $this->clock->seconds + 3600;
		$job    = $this->moved(
			'20260101T000001Z-aaaaaa',
			[
				'database_generation' => 'applied',
				'retained_until'      => $until,
			]
		);
		$digest = fn ( int $user = 7, ?Connection $server = null ): string => $this->changes( $server ?? $this->server() )->discard_review( $job->id, $user )['digest'];
		$first  = $digest();
		self::assertSame( $first, $digest(), 'The same facts give the same digest.' );
		$digests = [
			'first'              => $first,
			'user'               => $digest( 8 ),
			'connected database' => $digest( 7, $this->server( self::UUID, 'moved' ) ),
			'connected server'   => $digest( 7, $this->server( self::THIRD ) ),
		];
		$changes = [
			'database'    => static function ( Job $changed ): void {
				$changed->data['database_owner']['database'] = 'elsewhere';
			},
			'server'      => static function ( Job $changed ): void {
				$changed->data['database_owner']['uuid'] = self::THIRD;
			},
			'tables'      => static function ( Job $changed ): void {
				$changed->data['database_owner']['count'] = 3;
			},
			'names'       => static function ( Job $changed ): void {
				$changed->data['database_owner']['token'] = str_repeat( 'e', 32 );
			},
			// Neither changes a name: the fingerprint is in the comment that proves a table to be
			// the restore's, and a prefix of the same first character gives the same names.
			'fingerprint' => static function ( Job $changed ): void {
				$changed->data['database_owner']['fingerprint'] = str_repeat( 'e', 64 );
			},
			'prefix'      => static function ( Job $changed ): void {
				$changed->data['database_owner']['prefix'] = 'xy_';
			},
			'restore'     => static function ( Job $changed ): void {
				$changed->data['restore'] = '20251231T000000Z-111111';
			},
			'generation'  => static function ( Job $changed ): void {
				$changed->data['database_generation'] = 'undone';
			},
			'window'      => static function ( Job $changed ) use ( $until ): void {
				$changed->data['retained_until'] = $until + 1;
			},
		];
		foreach ( $changes as $name => $change ) {
			$changed = $this->jobs->get( $job->id );
			self::assertNotNull( $changed );
			$change( $changed );
			$this->jobs->save( $changed );
			$digests[ $name ] = $digest();
			$this->jobs->save( $job );
		}
		$this->clock->seconds  = $until;
		$digests['undo ended'] = $digest();
		self::assertSame( array_keys( $digests ), array_keys( array_unique( $digests ) ), 'Each fact that the review shows is in its digest.' );
	}

	public function test_a_discard_needs_the_digest_of_its_review_and_refuses_a_binding_that_changed_since(): void {
		$until  = $this->clock->seconds + 3600;
		$job    = $this->moved(
			'20260101T000001Z-aaaaaa',
			[
				'database_generation' => 'applied',
				'retained_until'      => $until,
			]
		);
		$review = $this->changes( $this->server() )->discard_review( $job->id, 7 );
		$kept   = function () use ( $job ): void {
			$saved = $this->jobs->get( $job->id );
			self::assertNotNull( $saved );
			self::assertSame( $job->data, $saved->data, 'Nothing is forgotten.' );
			self::assertSame( [], $saved->warnings );
			self::assertSame( [], $this->jobs->log( $saved )->read() );
		};
		// Another review's digest, and this review confirmed by another user.
		self::refused( 'database_discard_changed', fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'rest', str_repeat( '0', 64 ) ) );
		self::refused( 'database_discard_changed', fn () => $this->changes( $this->server() )->discard( $job->id, 8, 'rest', $review['digest'] ) );
		$kept();
		// The heartbeat recorded an undo after the review.
		$undone = $this->jobs->get( $job->id );
		self::assertNotNull( $undone );
		$undone->data['database_generation'] = 'undone';
		$this->jobs->save( $undone );
		self::refused( 'database_discard_changed', fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'rest', $review['digest'] ) );
		$this->jobs->save( $job );
		// The site moved on to a third server, and the undo window ended.
		self::refused( 'database_discard_changed', fn () => $this->changes( $this->server( self::THIRD ) )->discard( $job->id, 7, 'rest', $review['digest'] ) );
		$this->clock->seconds = $until;
		self::refused( 'database_discard_changed', fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'wp-cli', $review['digest'] ) );
		$this->clock->seconds = $until - 3600;
		$kept();
		$discarded = $this->changes( $this->server() )->discard( $job->id, 7, 'rest', $review['digest'] );
		self::assertSame( array_intersect_key( $review, $discarded ) + [ 'until' => $this->clock->seconds + JobStore::DISCARD_LISTED_DAYS * 86400 ], $discarded );
		$saved = $this->jobs->get( $job->id );
		self::assertNotNull( $saved );
		foreach ( [ 'database_owner', 'database_generation', 'retained_until' ] as $forgotten ) {
			self::assertArrayNotHasKey( $forgotten, $saved->data );
		}
		// The job keeps the names where the administrator finds them again, with who confirmed which review.
		self::assertCount( 1, $saved->warnings );
		foreach ( [ 'database site on the server ' . self::OTHER, 'Nothing was dropped', implode( ', ', $review['tables'] ) ] as $part ) {
			self::assertStringContainsString( $part, $saved->warnings[0] );
		}
		$entries = $this->jobs->log( $saved )->read();
		self::assertSame(
			[
				'user'   => 7,
				'via'    => 'rest',
				'digest' => $review['digest'],
				'code'   => 'database_exchange_foreign',
			],
			end( $entries )['context'] ?? null
		);
	}

	public function test_the_review_and_the_discard_answer_a_binding_that_cannot_be_discarded_with_what_is_the_case(): void {
		$review = fn ( string $id, ?Connection $server = null ): \Closure => fn () => $this->changes( $server ?? $this->server() )->discard_review( $id, 7 );
		self::refused( 'database_binding_missing', $review( '20260101T000009Z-cccccc' ) );
		self::refused( 'database_binding_missing', $review( 'not-a-job' ) );
		$backup        = new Job( '20260101T000008Z-eeeeee', JobType::Backup, 'manual', $this->clock->seconds );
		$backup->state = JobState::Succeeded;
		$this->jobs->save( $backup );
		self::refused( 'database_binding_missing', $review( $backup->id ) );
		self::refused( 'database_binding_missing', $review( $this->owner( '20260101T000007Z-ffffff', [] )->id ) );
		// A document that this version cannot read is a job all the same.
		mkdir( $this->directory . '/jobs/20260101T000006Z-abcabc' );
		file_put_contents( $this->directory . '/jobs/20260101T000006Z-abcabc/job.json', '{' );
		self::refused( 'job_unreadable', $review( '20260101T000006Z-abcabc' ) );
		// One that the PHP user cannot open is refused with its own code and the job's ID, as
		// every other request is: a link in the place of the document is such a job.
		mkdir( $this->directory . '/jobs/20260101T000005Z-abcabc' );
		symlink( $this->directory . '/jobs/20260101T000006Z-abcabc/job.json', $this->directory . '/jobs/20260101T000005Z-abcabc/job.json' );
		try {
			$review( '20260101T000005Z-abcabc' )();
			self::fail( 'A job that cannot be opened was reviewed.' );
		} catch ( JobConflict $refusal ) {
			self::assertSame( [ 'job_inaccessible', '20260101T000005Z-abcabc' ], [ $refusal->context()['code'] ?? null, $refusal->context()['job'] ?? null ] );
		}
		// While a stored job cannot be read, no binding is reviewed at all: the cases below need them gone.
		unlink( $this->directory . '/jobs/20260101T000005Z-abcabc/job.json' );
		rmdir( $this->directory . '/jobs/20260101T000005Z-abcabc' );
		TempDir::remove( $this->directory . '/jobs/20260101T000006Z-abcabc' );
		// A binding of this database, and a server that does not say which one it is.
		$here = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( 'c', 32 ) ) ] );
		self::refused( 'database_binding_verified', $review( $here->id ) );
		self::refused( 'database_binding_unverified', $review( $here->id, $this->server( '' ) ) );
		self::refused( 'database_binding_unverified', $review( $here->id, $this->server( 'not-a-uuid' ) ) );
		// Records of a binding that cannot be read: on another server, and on the recorded one.
		$token = $this->owner( '20260101T000002Z-bbbbbb', [ 'database_owner' => array_replace( self::binding( str_repeat( 'c', 32 ), self::OTHER ), [ 'token' => 'not-a-token' ] ) ] );
		self::refused( 'database_binding_unreadable', $review( $token->id ) );
		$version = $this->owner( '20260101T000003Z-dddddd', [ 'database_owner' => array_replace( self::binding( str_repeat( 'c', 32 ), self::OTHER ), [ 'version' => 2 ] ) ] );
		self::refused( 'database_binding_unreadable', $review( $version->id ) );
		$pair    = static fn ( string $name, int $id ): array => [
			'name'          => $name,
			'before'        => (string) $id,
			'after'         => (string) ( $id + 1 ),
			'before_schema' => str_repeat( 'a', 64 ),
			'after_schema'  => str_repeat( 'b', 64 ),
		];
		$planned = $this->owner(
			'20260101T000004Z-aaaaab',
			[
				'database_owner' => self::binding( str_repeat( 'c', 32 ) ),
				'exchange_plan'  => [
					'version'  => 1,
					'database' => 'site',
					'uuid'     => self::UUID,
					'prefix'   => 'wp_',
					'witness'  => '1',
					'pairs'    => [ $pair( 'wp_options', 2 ), $pair( 'wp_users', 4 ), $pair( 'wp_usermeta', 6 ) ],
				],
			]
		);
		self::refused( 'database_binding_unreadable', $review( $planned->id ) );
		// The job, or an undo of it, has not ended.
		$running        = $this->stranded( '20260101T000005Z-aaaaac' );
		$running->state = JobState::Running;
		$this->jobs->save( $running );
		self::refused( 'database_binding_busy', $review( $running->id ) );
		$running->state = JobState::Failed;
		$this->jobs->save( $running );
		self::assertIsArray( $review( $running->id )() );
		$undo       = new Job( '20260101T000010Z-aaaaad', JobType::DatabaseUndo, 'manual', $this->clock->seconds );
		$undo->data = [ 'apply' => $running->id ];
		$this->jobs->save( $undo );
		self::refused( 'database_binding_busy', $review( $running->id ) );
		$undo->state = JobState::Cancelled;
		$this->jobs->save( $undo );
		// Discarded already: said as such, also to a confirmation that arrives twice.
		$digest = $this->changes( $this->server() )->discard_review( $running->id, 7 )['digest'];
		$this->changes( $this->server() )->discard( $running->id, 7, 'rest', $digest );
		self::refused( 'database_binding_discarded', $review( $running->id ) );
		self::refused( 'database_binding_discarded', fn () => $this->changes( $this->server() )->discard( $running->id, 7, 'rest', $digest ) );
	}

	public function test_a_binding_whose_saved_plan_names_another_place_than_its_owner_is_not_offered_for_a_discard(): void {
		$pair = static fn ( string $name, int $id ): array => [
			'name'          => $name,
			'before'        => (string) $id,
			'after'         => (string) ( $id + 1 ),
			'before_schema' => str_repeat( 'a', 64 ),
			'after_schema'  => str_repeat( 'b', 64 ),
		];
		$plan = static fn ( string $database, string $uuid, int $tables = 3 ): array => [
			'version'  => 1,
			'database' => $database,
			'uuid'     => $uuid,
			'prefix'   => 'wp_',
			'witness'  => '1',
			'pairs'    => array_slice( [ $pair( 'wp_options', 2 ), $pair( 'wp_users', 4 ), $pair( 'wp_usermeta', 6 ), $pair( 'wp_posts', 8 ) ], 0, $tables ),
		];
		// An exchange in another database of this server, as the plugin saves it: the plan names
		// the database, the server and the number of tables that the owner names.
		$job     = $this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_owner' => array_replace( self::binding( str_repeat( 'c', 32 ), self::UUID, 'other' ), [ 'count' => 3 ] ),
				'exchange_plan'  => $plan( 'other', self::UUID ),
			]
		);
		$changes = $this->changes( $this->server() );
		$review  = $changes->discard_review( $job->id, 7 );
		self::assertSame( [ 'other', self::UUID, true ], [ $review['database'], $review['server'], $review['applicable'] ], 'A plan that agrees with its owner is reviewed.' );
		self::assertSame( [ $job->id ], array_column( $changes->foreign_bindings()['jobs'], 'job' ) );
		self::assertTrue( DatabaseGeneration::readable( $job ) );
		$home = $this->server( self::UUID, 'other' );
		self::assertSame( 'other', DatabaseGeneration::load( $home, $job )->plan?->document['database'], 'Where the site uses that database, the binding is its own.' );
		// Records that only a change outside the plugin leaves.
		foreach ( [
			'the connected database'   => $plan( 'site', self::UUID ),
			'another server'           => $plan( 'other', self::OTHER ),
			'another number of tables' => $plan( 'other', self::UUID, 4 ),
			'no list of tables'        => [ 'pairs' => 3 ] + $plan( 'other', self::UUID ),
			'no database'              => array_diff_key( $plan( 'other', self::UUID ), [ 'database' => true ] ),
			'no server'                => array_diff_key( $plan( 'other', self::UUID ), [ 'uuid' => true ] ),
			'no tables'                => array_diff_key( $plan( 'other', self::UUID ), [ 'pairs' => true ] ),
			'no plan that can be read' => 'lost',
		] as $case => $saved ) {
			$damaged                        = clone $job;
			$damaged->data['exchange_plan'] = $saved;
			$this->jobs->save( $damaged );
			self::assertFalse( DatabaseGeneration::readable( $damaged ), $case );
			// Before, the first of them counted as another database's, because the plan was never
			// compared with the owner: its review was offered, and the discard forgot the owner
			// and the plan, whose tables the connected database may hold.
			self::refused( 'database_binding_unreadable', fn () => $changes->discard_review( $job->id, 7 ) );
			self::refused( 'database_binding_unreadable', fn () => $changes->discard( $job->id, 7, 'rest', $review['digest'] ) );
			self::assertSame( [], $changes->foreign_bindings()['jobs'], $case );
			self::assertSame( $damaged->data, $this->jobs->get( $job->id )?->data, $case . ': nothing was forgotten.' );
			// Where the owner's database is connected, the record is refused for the same reason,
			// before the server is asked, and a backup excludes none of its tables.
			self::refused( 'database_binding_unreadable', static fn () => DatabaseGeneration::load( $home, $damaged ) );
			self::assertSame( [], DatabaseGeneration::exclusions( $home, $damaged ), $case );
		}
		$this->jobs->save( $job );
		self::assertSame( $review, $changes->discard_review( $job->id, 7 ) );
	}

	public function test_a_database_failure_is_written_to_the_log_of_the_job_that_holds_the_binding(): void {
		$job = $this->stranded();
		// The server does not answer at all, and one that fails while it says who it is: it names
		// its database and then refuses the statement that asks for its UUID. One that answers who
		// it is is asked nothing more (test_the_review_and_the_discard_ask_the_server_who_it_is_once).
		$once     = new class( self::UUID ) implements Connection {
			private int $asked = 0;

			public function __construct( private string $uuid ) {}

			public function rows( string $sql ): array {
				if ( ++$this->asked > 1 ) {
					throw new DatabaseFailed( 'The database refused a restore statement.', [ 'code' => 1142 ] );
				}
				return str_starts_with( $sql, 'SELECT DATABASE() AS db' ) ? [
					[
						'db'        => 'site',
						'version'   => '8.4.11',
						'read_only' => '0',
						'name_case' => '0',
					],
				] : [ [ 'Value' => $this->uuid ] ];
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'No statement may change this server: ' . $sql );
			}
		};
		$failures = [
			2013                    => $this->changes( $this->lost( new \ArrayObject() ) ),
			1142                    => $this->changes( $once ),
			'database_restore_busy' => $this->changes_through( static fn (): Connection => throw new DatabaseFailed( 'The database connection could not be opened again.', [ 'code' => 'database_restore_busy' ] ) ),
		];
		foreach ( $failures as $error => $changes ) {
			foreach ( [ fn () => $changes->discard_review( $job->id, 7 ), fn () => $changes->discard( $job->id, 7, 'rest', str_repeat( 'd', 64 ) ) ] as $work ) {
				self::refused( 'database_discard_failed', $work );
				$entries = $this->jobs->log( $job )->read();
				self::assertSame( 'error', end( $entries )['level'] ?? null );
				self::assertSame(
					[
						'code'  => 'database_discard_failed',
						'cause' => 'database_restore_busy' === $error ? 'The database connection could not be opened again.' : ( 2013 === $error ? 'Lost connection to the server.' : 'The database refused a restore statement.' ),
						'error' => $error,
					],
					end( $entries )['context'] ?? null
				);
			}
		}
		self::assertSame( $job->data, $this->jobs->get( $job->id )?->data, 'Nothing was discarded.' );
		self::assertCount( 6, $this->jobs->log( $job )->read() );
	}

	public function test_a_discard_that_cannot_be_recorded_keeps_the_binding_and_says_so(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Directory permissions do not bind root.' );
		}
		$job       = $this->stranded();
		$review    = $this->changes( $this->server() )->discard_review( $job->id, 7 );
		$directory = $this->jobs->directory( $job );
		chmod( $directory, 0500 );
		try {
			$this->changes( $this->server() )->discard( $job->id, 7, 'rest', $review['digest'] );
			self::fail( 'A discard was recorded in a read-only directory.' );
		} catch ( StorageFailed $unsaved ) {
			self::assertSame( 'database_discard_storage', $unsaved->context()['code'] ?? null );
		} finally {
			chmod( $directory, 0700 );
		}
		self::assertSame( $job->data, $this->jobs->get( $job->id )?->data, 'The binding stays.' );
		self::assertSame( $review, $this->changes( $this->server() )->discard_review( $job->id, 7 ) );
	}

	public function test_the_list_of_bindings_to_discard_asks_about_each_finished_binding_as_its_review_does(): void {
		// Without a binding the database is not asked, nor its connection opened, also not for a
		// finished database restore whose binding has ended.
		$this->owner( '20251231T000001Z-0f0f0f', [], JobState::Succeeded );
		self::assertSame(
			[
				'jobs'      => [],
				'complete'  => true,
				'discarded' => [],
				'left'      => [],
			],
			$this->changes_through( static fn (): Connection => throw new \LogicException( 'The connection was asked for without a binding.' ) )->foreign_bindings()
		);
		$until  = $this->clock->seconds + 3600;
		$moved  = $this->moved(
			'20260101T000001Z-aaaaaa',
			[
				'database_generation' => 'applied',
				'retained_until'      => $until,
			]
		);
		$failed = $this->stranded( '20260101T000002Z-bbbbbb' );
		$this->owner( '20260101T000003Z-cccccc', [ 'database_owner' => self::binding( str_repeat( 'd', 32 ) ) ] );
		$this->moved( '20260101T000004Z-dddddd', [], JobState::Running );
		$this->owner( '20260101T000005Z-eeeeee', [ 'database_owner' => array_replace( self::binding( str_repeat( 'e', 32 ), self::OTHER ), [ 'version' => 2 ] ) ] );
		$listed = [
			[
				'job'            => $failed->id,
				'restore'        => '20251231T000000Z-000000',
				'generation'     => null,
				'retained_until' => null,
			],
			[
				'job'            => $moved->id,
				'restore'        => '20251231T000000Z-000000',
				'generation'     => 'applied',
				'retained_until' => $until,
			],
		];
		self::assertSame(
			[
				'jobs'      => $listed,
				'complete'  => true,
				'discarded' => [],
				'left'      => [],
			],
			$this->changes( $this->server() )->foreign_bindings()
		);
		// A server that cannot be identified or asked: what the jobs recorded, and the list says so.
		$flagged = $this->jobs->get( $failed->id );
		self::assertNotNull( $flagged );
		$flagged->data['database_foreign'] = $this->clock->seconds;
		$this->jobs->save( $flagged );
		$unknown = [
			'jobs'      => [ $listed[0] ],
			'complete'  => false,
			'discarded' => [],
			'left'      => [],
		];
		self::assertSame( $unknown, $this->changes( $this->server( '' ) )->foreign_bindings() );
		self::assertSame( $unknown, $this->changes( $this->lost( new \ArrayObject() ) )->foreign_bindings() );
		self::assertSame( $unknown, $this->changes_through( static fn (): Connection => throw new DatabaseFailed( 'The database connection could not be opened again.', [ 'code' => 'database_restore_busy' ] ) )->foreign_bindings() );
	}

	public function test_the_warning_of_a_discard_is_kept_in_a_job_that_holds_as_many_warnings_as_it_keeps(): void {
		$job = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( 'c', 32 ), self::OTHER ) ] );
		for ( $number = 1; $number <= Job::MAX_WARNINGS + 1; ++$number ) {
			$job->warn( 'Warning ' . $number );
		}
		self::assertCount( Job::MAX_WARNINGS, $job->warnings );
		$this->jobs->save( $job );
		$review = $this->changes( $this->server() )->discard_review( $job->id, 7 );
		$this->changes( $this->server() )->discard( $job->id, 7, 'rest', $review['digest'] );
		$warnings = $this->jobs->get( $job->id )?->warnings ?? [];
		// Before, the limit dropped the one warning that names what is left to remove by hand.
		// It comes after the limit, and takes the place of no other warning.
		self::assertCount( Job::MAX_WARNINGS + 1, $warnings );
		self::assertSame( 'Warning ' . Job::MAX_WARNINGS, $warnings[ Job::MAX_WARNINGS - 1 ] );
		self::assertStringContainsString( " was discarded. Nothing was dropped. Remove by hand only those that exist there and that you can verify as this restore's copies: a table with one of these names may be another one, such as a copy of the site's data on a new server: " . implode( ', ', $review['tables'] ), $warnings[ Job::MAX_WARNINGS ] );
	}

	public function test_a_warning_of_what_is_left_to_do_by_hand_never_takes_the_place_of_another(): void {
		$job = new Job( '20260101T000001Z-aaaaaa', JobType::DatabaseApply, 'manual', $this->clock->seconds );
		for ( $number = 1; $number <= Job::MAX_WARNINGS; ++$number ) {
			$job->warn( 'Warning ' . $number );
		}
		// The tables that an expiry kept, then those of a discard: both lists stay, and so do the others.
		$job->warn_kept( 'Rebuilt tables to drop by hand: a' );
		$job->warn_kept( 'Discarded tables to remove by hand: b' );
		$job->warn( 'Beyond the limit' );
		self::assertSame( [ ...array_map( static fn ( int $number ): string => 'Warning ' . $number, range( 1, Job::MAX_WARNINGS ) ), 'Rebuilt tables to drop by hand: a', 'Discarded tables to remove by hand: b' ], $job->warnings );
	}

	public function test_a_kept_warning_takes_no_place_of_a_later_one_also_after_the_job_was_saved(): void {
		$job = $this->owner( '20260101T000001Z-aaaaaa', [] );
		for ( $number = 1; $number < Job::MAX_WARNINGS; ++$number ) {
			$job->warn( 'Warning ' . $number );
		}
		// The rebuilt tables that an expiry keeps, then, after a save, the warning of a cleanup that fails.
		$job->warn_kept( 'Rebuilt tables to drop by hand: a' );
		$this->jobs->save( $job );
		$saved = $this->jobs->get( $job->id );
		self::assertNotNull( $saved );
		$saved->warn( 'Cleanup is overdue.' );
		$saved->warn( 'Beyond the limit' );
		// Before, the kept warning counted against the limit of the others, and the overdue cleanup was dropped.
		self::assertSame( [ ...array_map( static fn ( int $number ): string => 'Warning ' . $number, range( 1, Job::MAX_WARNINGS - 1 ) ), 'Rebuilt tables to drop by hand: a', 'Cleanup is overdue.' ], $saved->warnings );
		self::assertSame( 1, $saved->warnings_kept );
		// A document that says more were kept than it has warnings counts no more than it has.
		$document                  = $saved->to_array();
		$document['warnings_kept'] = 99;
		self::assertSame( Job::MAX_WARNINGS + 1, Job::from_array( $document )->warnings_kept );
	}

	public function test_the_list_of_bindings_asks_the_server_who_it_is_once_for_all_of_them(): void {
		$this->moved( '20260101T000001Z-aaaaaa' );
		$this->stranded( '20260101T000002Z-bbbbbb' );
		$this->owner( '20260101T000003Z-cccccc', [ 'database_owner' => self::binding( str_repeat( 'd', 32 ) ) ] );
		$asked  = new \ArrayObject();
		$server = new class( $this->server(), $asked ) implements Connection {
			/** @param \ArrayObject<int,string> $asked */
			public function __construct( private Connection $server, private \ArrayObject $asked ) {}

			public function rows( string $sql ): array {
				$this->asked[] = $sql;
				return $this->server->rows( $sql );
			}

			public function execute( string $sql ): int {
				return $this->server->execute( $sql );
			}
		};
		self::assertSame( [ '20260101T000002Z-bbbbbb', '20260101T000001Z-aaaaaa' ], array_column( $this->changes( $server )->foreign_bindings()['jobs'], 'job' ) );
		// Before, each of the three bindings asked again, on each load of the Restores tab.
		self::assertCount( 2, $asked, implode( "\n", (array) $asked ) );
	}

	public function test_a_connected_database_whose_name_is_not_utf8_is_reviewed_and_the_binding_discarded(): void {
		// A connection in latin1 to a database with a name that is not ASCII.
		$job    = $this->stranded();
		$server = $this->server( self::UUID, "m\xF6bel" );
		$review = $this->changes( $server )->discard_review( $job->id, 7 );
		self::assertSame( "m\xF6bel", $review['connected']['database'], 'The review gives the bytes; the REST answer and the page escape them.' );
		self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $review['digest'] );
		self::assertNotSame( $review['digest'], $this->changes( $this->server( self::UUID, "m\xF7bel" ) )->discard_review( $job->id, 7 )['digest'] );
		self::refused( 'database_discard_changed', fn () => $this->changes( $this->server( self::UUID, "m\xF7bel" ) )->discard( $job->id, 7, 'rest', $review['digest'] ) );
		self::assertSame( 'site', $this->changes( $server )->discard( $job->id, 7, 'rest', $review['digest'] )['database'] );
		self::assertArrayNotHasKey( 'database_owner', $this->jobs->get( $job->id )?->data ?? [ 'database_owner' => true ] );
	}

	public function test_a_review_or_discard_whose_jobs_cannot_be_listed_says_so_and_points_to_no_log(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Directory permissions do not bind root.' );
		}
		$job    = $this->stranded();
		$review = $this->changes( $this->server() )->discard_review( $job->id, 7 );
		// The job's own document can still be read; the list of the jobs cannot, and PHP warns about it.
		chmod( $this->directory . '/jobs', 0300 );
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			foreach ( [ fn () => $this->changes( $this->server() )->discard_review( $job->id, 7 ), fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'rest', $review['digest'] ), fn () => $this->changes( $this->server() )->discarded_bindings(), fn () => $this->changes( $this->server() )->foreign_bindings() ] as $work ) {
				try {
					$work();
					self::fail( 'An answer was made without the list of the jobs.' );
				} catch ( StorageFailed $failure ) {
					// Before, this was answered as a database failure that the log of the job names.
					self::assertSame( 'database_discard_storage', $failure->context()['code'] ?? null );
					self::assertContains( 'database_discard_storage', DatabaseChanges::DISCARD_FAILURES );
				}
			}
		} finally {
			restore_error_handler();
			chmod( $this->directory . '/jobs', 0700 );
		}
		self::assertSame( [], $this->jobs->log( $job )->read(), 'Nothing was written to a log, and no answer points to one.' );
		self::assertSame( $job->data, $this->jobs->get( $job->id )?->data, 'The binding stays.' );
	}

	public function test_the_tables_of_a_discarded_binding_stay_listed_and_its_job_kept_until_they_are_taken_care_of(): void {
		$job   = $this->stranded();
		$older = $this->stranded( '20251201T000001Z-aaaaab' );
		// 30 later jobs, as backups leave them: advanced.keep_jobs is 30 by default.
		for ( $number = 0; $number < 30; ++$number ) {
			$backup        = new Job( sprintf( '20260102T0000%02dZ-bbbb%02d', $number, $number ), JobType::Backup, 'schedule', $this->clock->seconds );
			$backup->state = JobState::Succeeded;
			$this->jobs->save( $backup );
		}
		$changes = $this->changes( $this->server() );
		self::assertSame( [], $changes->discarded_bindings() );
		$review    = $changes->discard_review( $job->id, 7 );
		$at        = $this->clock->seconds;
		$discarded = $changes->discard( $job->id, 7, 'rest', $review['digest'] );
		$until     = $at + JobStore::DISCARD_LISTED_DAYS * 86400;
		self::assertSame( $until, $discarded['until'] );
		$this->clock->advance( 86400 );
		$changes->discard( $older->id, 7, 'wp-cli', $changes->discard_review( $older->id, 7 )['digest'] );
		$entry = [
			'job'      => $job->id,
			'restore'  => '20251231T000000Z-000000',
			'at'       => $at,
			'via'      => 'rest',
			'database' => $review['database'],
			'server'   => $review['server'],
			'tables'   => $review['tables'],
			'until'    => $until,
		];
		self::assertSame( [ $entry, $older->id ], [ $changes->discarded_bindings()[0], $changes->discarded_bindings()[1]['job'] ] );
		// Before, the next backup's cleanup deleted the job with its record of the discard and its log.
		self::assertSame( 0, $this->jobs->prune( 30, $this->clock->seconds ), 'The job history keeps both jobs while they list their tables.' );
		self::refused( 'database_binding_discarded', fn () => $changes->discard_review( $job->id, 7 ) );
		// The administrator says that the tables of one are taken care of.
		self::assertSame( $entry, $changes->discarded_done( $job->id, 9, 'rest' ) );
		self::assertSame(
			[
				'at'   => $this->clock->seconds,
				'user' => 9,
				'via'  => 'rest',
			],
			$this->jobs->get( $job->id )?->data['database_discarded']['done'] ?? null
		);
		self::assertSame( $review['tables'], $this->jobs->get( $job->id )?->data['database_discarded']['tables'] ?? null, 'The record of the discard stays as it was.' );
		self::assertSame( [ $older->id ], array_column( $changes->discarded_bindings(), 'job' ) );
		$logged = $this->jobs->log( $job )->read();
		self::assertSame(
			[
				'The private tables of the discarded binding were marked as taken care of.',
				[
					'user' => 9,
					'via'  => 'rest',
				],
			],
			[ end( $logged )['message'] ?? null, end( $logged )['context'] ?? null ]
		);
		self::refused( 'database_discarded_missing', fn () => $changes->discarded_done( $job->id, 9, 'rest' ) );
		self::refused( 'database_discarded_missing', fn () => $changes->discarded_done( '20991231T235959Z-ffffff', 9, 'rest' ) );
		self::assertSame( 1, $this->jobs->prune( 30, $this->clock->seconds ), 'Then the job history prunes it as any other.' );
		self::assertNull( $this->jobs->get( $job->id ) );
		// The other is listed until its stated time has passed.
		$this->clock->advance( JobStore::DISCARD_LISTED_DAYS * 86400 - 1 );
		self::assertSame( [ $older->id ], array_column( $changes->discarded_bindings(), 'job' ) );
		// The Restores tab reads the same list, with the bindings to discard.
		self::assertSame( $changes->discarded_bindings(), $changes->foreign_bindings()['discarded'] );
		self::assertSame( 0, $this->jobs->prune( 30, $this->clock->seconds ) );
		$this->clock->advance( 1 );
		self::assertSame( [], $changes->discarded_bindings() );
		self::assertSame( [], $changes->foreign_bindings()['discarded'] );
		self::refused( 'database_discarded_missing', fn () => $changes->discarded_done( $older->id, 9, 'rest' ) );
		self::assertSame( 1, $this->jobs->prune( 30, $this->clock->seconds ) );
	}

	public function test_a_discard_recorded_without_its_listing_time_is_listed_from_the_time_it_records(): void {
		// The record as a discard wrote it before the listing existed: no time of its own for the list.
		$job                             = $this->stranded();
		$job->data['database_discarded'] = [
			'at'       => $this->clock->seconds - 86400,
			'user'     => 1,
			'via'      => 'rest',
			'job'      => $job->id,
			'database' => 'site',
			'server'   => self::OTHER,
			'tables'   => [ 'bfr_r_x', 'bfr_r_y' ],
		];
		unset( $job->data['database_owner'] );
		$this->jobs->save( $job );
		self::assertSame( [ [ $job->id, $this->clock->seconds - 86400 + JobStore::DISCARD_LISTED_DAYS * 86400, [ 'bfr_r_x', 'bfr_r_y' ] ] ], array_map( static fn ( array $entry ): array => [ $entry['job'], $entry['until'], $entry['tables'] ], $this->changes( $this->server() )->discarded_bindings() ) );
		// A record without its time or names lists nothing and keeps nothing.
		$job->data['database_discarded'] = [ 'tables' => [ 'bfr_r_x' ] ];
		$this->jobs->save( $job );
		self::assertSame( [], $this->changes( $this->server() )->discarded_bindings() );
		self::assertNull( JobStore::discard_listed_until( $job ) );
	}

	public function test_a_discard_time_too_late_for_the_days_of_the_listing_lists_its_tables_with_no_end(): void {
		$listed = JobStore::DISCARD_LISTED_DAYS * 86400;
		$record = [
			'user'     => 1,
			'via'      => 'rest',
			'database' => 'site',
			'server'   => self::OTHER,
			'tables'   => [ 'bfr_r_x' ],
		];
		// The older job has the time of a discard as the plugin writes it, the newer one a time
		// that only a change outside the plugin leaves: the days no longer fit into an integer.
		$older                             = $this->stranded( '20251201T000001Z-aaaaab' );
		$older->data['database_discarded'] = [ 'at' => $this->clock->seconds ] + $record;
		$job                               = $this->stranded();
		foreach ( [ $older, $job ] as $discarded ) {
			unset( $discarded->data['database_owner'] );
			$this->jobs->save( $discarded );
		}
		$backup        = new Job( '20260102T000000Z-bbbbbb', JobType::Backup, 'schedule', $this->clock->seconds );
		$backup->state = JobState::Succeeded;
		$this->jobs->save( $backup );
		$changes = $this->changes( $this->server() );
		foreach ( [ PHP_INT_MAX - $listed, PHP_INT_MAX - $listed + 1, PHP_INT_MAX ] as $at ) {
			$job->data['database_discarded'] = [ 'at' => $at ] + $record;
			$this->jobs->save( $job );
			self::assertSame( PHP_INT_MAX, JobStore::discard_listed_until( $job ), 'No end, as an integer.' );
			// Before, the sum was a float: a TypeError ended the lists at this job, before the older one.
			$entries = $changes->discarded_bindings();
			self::assertSame( [ [ $job->id, $at, PHP_INT_MAX ], [ $older->id, $this->clock->seconds, $this->clock->seconds + $listed ] ], array_map( static fn ( array $entry ): array => [ $entry['job'], $entry['at'], $entry['until'] ], $entries ) );
			self::assertSame( $entries, $changes->foreign_bindings()['discarded'] );
			// Nor did the cleanup of the job history get past it; it keeps both records.
			self::assertSame( 0, $this->jobs->prune( 1, $this->clock->seconds ) );
		}
		// The listing ends as any other: the administrator says that the tables are taken care of.
		self::assertSame( [ $job->id, PHP_INT_MAX ], array_values( array_intersect_key( $changes->discarded_done( $job->id, 9, 'rest' ), array_flip( [ 'job', 'until' ] ) ) ) );
		self::assertSame( [ $older->id ], array_column( $changes->discarded_bindings(), 'job' ) );
		self::assertSame( 1, $this->jobs->prune( 1, $this->clock->seconds ), 'Then the job history prunes it, and keeps the one still listed.' );
		self::assertNull( $this->jobs->get( $job->id ) );
		self::assertNotNull( $this->jobs->get( $older->id ) );
	}

	public function test_a_discarded_binding_whose_record_does_not_name_its_tables_is_not_listed_and_cannot_be_marked(): void {
		$record = [
			'at'       => $this->clock->seconds,
			'user'     => 1,
			'via'      => 'rest',
			'database' => 'site',
			'server'   => self::OTHER,
			'tables'   => [ 'bfr_r_x', 5, 'bfr_r_y' ],
		];
		$broken = [];
		foreach ( [
			[ 'database', 7 ],
			[ 'server', null ],
			[ 'tables', 'bfr_r_x' ],
			// Before, a list of entries that are no table names was listed empty, and could be marked.
			[ 'tables', [ null, 5 ] ],
			[ 'tables', [ '' ] ],
		] as [ $field, $value ] ) {
			$job = $this->stranded( sprintf( '20260101T00000%dZ-cccccc', count( $broken ) + 2 ) );
			unset( $job->data['database_owner'] );
			$job->data['database_discarded'] = [ $field => $value ] + $record;
			$this->jobs->save( $job );
			$broken[] = $job->id;
		}
		// A record without the way it was confirmed, and with a table entry that is no name.
		$job = $this->stranded();
		unset( $job->data['database_owner'] );
		$job->data['database_discarded'] = array_diff_key( $record, [ 'via' => true ] );
		$this->jobs->save( $job );
		$changes = $this->changes( $this->server() );
		self::assertSame( [ [ $job->id, '', [ 'bfr_r_x', 'bfr_r_y' ] ] ], array_map( static fn ( array $entry ): array => [ $entry['job'], $entry['via'], $entry['tables'] ], $changes->discarded_bindings() ) );
		foreach ( $broken as $id ) {
			self::refused( 'database_discarded_missing', fn () => $changes->discarded_done( $id, 9, 'rest' ) );
		}
		self::assertSame( [ 'bfr_r_x', 'bfr_r_y' ], $changes->discarded_done( $job->id, 9, 'rest' )['tables'] );
	}

	public function test_the_end_of_a_listing_that_cannot_be_recorded_keeps_it_listed_and_says_so(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Directory permissions do not bind root.' );
		}
		$job     = $this->stranded();
		$changes = $this->changes( $this->server() );
		$changes->discard( $job->id, 7, 'rest', $changes->discard_review( $job->id, 7 )['digest'] );
		$directory = $this->jobs->directory( $job );
		chmod( $directory, 0500 );
		try {
			$changes->discarded_done( $job->id, 9, 'rest' );
			self::fail( 'The end of a listing was recorded in a read-only directory.' );
		} catch ( StorageFailed $unsaved ) {
			self::assertSame( 'database_discard_storage', $unsaved->context()['code'] ?? null );
		} finally {
			chmod( $directory, 0700 );
		}
		self::assertSame( [ $job->id ], array_column( $changes->discarded_bindings(), 'job' ), 'It is still listed.' );
	}

	public function test_a_binding_is_neither_reviewed_nor_discarded_while_a_stored_job_cannot_be_read(): void {
		$job    = $this->stranded();
		$review = $this->changes( $this->server() )->discard_review( $job->id, 7 );
		// A queued undo of this apply, whose document can no longer be read after the review.
		$undo       = new Job( '20260101T000002Z-bbbbbb', JobType::DatabaseUndo, 'manual', $this->clock->seconds );
		$undo->data = [ 'apply' => $job->id ];
		$this->jobs->save( $undo );
		$document = $this->jobs->directory( $undo ) . '/job.json';
		$readable = (string) file_get_contents( $document );
		file_put_contents( $document, '{"schema":9999}' );
		$refusal = function ( \Closure $work ): array {
			try {
				$work();
			} catch ( JobConflict $refused ) {
				return [ $refused->context()['code'] ?? null, $refused->context()['job'] ?? null ];
			}
			return [];
		};
		// Before, JobStore::active() did not see the undo, and the discard forgot the binding that it needs.
		foreach ( [ fn () => $this->changes( $this->server() )->discard_review( $job->id, 7 ), fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'rest', $review['digest'] ) ] as $work ) {
			self::assertSame( [ 'job_unreadable', $undo->id ], $refusal( $work ) );
		}
		self::assertArrayHasKey( 'database_owner', $this->jobs->get( $job->id )?->data ?? [] );
		if ( ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) {
			// A document that the PHP user cannot open is refused the same way, with its own code.
			file_put_contents( $document, $readable );
			chmod( $document, 0000 );
			set_error_handler( static fn (): bool => true, E_WARNING );
			try {
				self::assertSame( [ 'job_inaccessible', $undo->id ], $refusal( fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'rest', $review['digest'] ) ) );
			} finally {
				restore_error_handler();
				chmod( $document, 0600 );
			}
		}
		// Once it can be read again, the undo of this binding is what keeps it.
		file_put_contents( $document, $readable );
		self::refused( 'database_binding_busy', fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'rest', $review['digest'] ) );
		self::assertArrayHasKey( 'database_owner', $this->jobs->get( $job->id )?->data ?? [] );
	}

	public function test_a_binding_without_a_complete_saved_identity_is_never_foreign(): void {
		$number = 2;
		foreach ( [
			'no server UUID'                    => [ 'uuid' => null ],
			'a server UUID that is no string'   => [ 'uuid' => 5 ],
			'a malformed server UUID'           => [ 'uuid' => 'not-a-uuid' ],
			'no database name'                  => [ 'database' => null ],
			'an empty database name'            => [ 'database' => '' ],
			'a database name that is no string' => [ 'database' => 5 ],
		] as $case => $change ) {
			$binding = array_filter( $change + self::binding( str_repeat( 'c', 32 ) ), static fn ( mixed $value ): bool => null !== $value );
			$job     = $this->owner( sprintf( '20260101T00000%dZ-aaaaaa', $number++ ), [ 'database_owner' => $binding ] );
			// The server and the database that made it are connected; another server would be no different.
			foreach ( [ self::UUID, self::OTHER ] as $uuid ) {
				self::refused( 'database_binding_unreadable', fn () => $this->changes( $this->server( $uuid ) )->discard_review( $job->id, 7 ) );
				self::assertSame( [], $this->changes( $this->server( $uuid ) )->foreign_bindings()['jobs'], $case );
				self::assertSame( 'unknown', DatabaseGeneration::place( ( new SwapCatalog( $this->server( $uuid ) ) )->facts(), $job ), $case );
			}
			self::assertFalse( DatabaseGeneration::readable( $job ), $case );
			TempDir::remove( $this->jobs->directory( $job ) );
		}
		// A complete identity of another server is foreign, and one of this server is here.
		$foreign = $this->stranded();
		self::assertTrue( DatabaseGeneration::readable( $foreign ) );
		self::assertSame( [ $foreign->id ], array_column( $this->changes( $this->server() )->foreign_bindings()['jobs'], 'job' ) );
		self::assertSame( [], $this->changes( $this->server( self::OTHER ) )->foreign_bindings()['jobs'] );
	}

	public function test_only_mariadb_another_database_or_another_valid_server_uuid_place_a_binding_elsewhere(): void {
		$job = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( 'c', 32 ) ) ] );
		foreach ( [
			'its server and database'                    => [ self::UUID, 'site', false, 'here' ],
			'another database on its server'             => [ self::UUID, 'other', false, 'foreign' ],
			'another server'                             => [ self::OTHER, 'site', false, 'foreign' ],
			'a server that does not say which one it is' => [ '', 'site', false, 'unknown' ],
			'another database on such a server'          => [ '', 'other', false, 'foreign' ],
			'MariaDB'                                    => [ '', 'site', true, 'foreign' ],
			'another database on MariaDB'                => [ '', 'other', true, 'foreign' ],
		] as $case => [ $uuid, $database, $mariadb, $place ] ) {
			$facts            = ( new SwapCatalog( $this->server( $uuid, $database ) ) )->facts();
			$facts['mariadb'] = $mariadb;
			self::assertSame( $place, DatabaseGeneration::place( $facts, $job ), $case );
		}
	}

	public function test_a_new_database_apply_waits_with_a_refusal_of_its_own_while_the_server_cannot_be_asked_about_a_binding(): void {
		$this->stranded();
		foreach ( [
			'a lost connection'                       => $this->lost( new \ArrayObject() ),
			'a server that names no current database' => $this->server( self::UUID, '' ),
		] as $case => $server ) {
			try {
				$this->changes( $server )->preview( '20251231T000000Z-000000', 1 );
				self::fail( 'A new database apply was reviewed without asking the server about the binding.' );
			} catch ( DatabaseFailed $refused ) {
				// Before, the failure had no code of its own, and the review was answered with the
				// text of a failed dump, which points to the log of a job that a review does not have.
				self::assertSame( 'database_binding_unasked', JobError::from_throwable( $refused )->code, $case );
			}
		}
	}

	public function test_a_binding_whose_record_cannot_name_its_tables_is_not_offered_for_a_discard(): void {
		$number = 2;
		foreach ( [
			'a token of another form'       => [ 'token' => 'not-a-token' ],
			'a fingerprint of another form' => [ 'fingerprint' => 'not-a-fingerprint' ],
			'another layout'                => [ 'version' => 2 ],
		] as $case => $change ) {
			$job = $this->owner( sprintf( '20260101T00000%dZ-aaaaaa', $number++ ), [ 'database_owner' => array_replace( self::binding( str_repeat( 'c', 32 ), self::OTHER ), $change ) ] );
			// Before, the list offered a record of another server whose token or fingerprint its review refuses.
			self::assertSame( [], $this->changes( $this->server() )->foreign_bindings()['jobs'], $case );
			self::refused( 'database_binding_unreadable', fn () => $this->changes( $this->server() )->discard_review( $job->id, 7 ) );
			self::assertFalse( DatabaseGeneration::readable( $job ), $case );
			TempDir::remove( $this->jobs->directory( $job ) );
		}
	}

	public function test_both_lists_of_bindings_come_from_one_reading_of_the_jobs(): void {
		$job                                   = $this->stranded();
		$discarded                             = clone $job;
		$discarded->data['database_discarded'] = [
			'at'       => $this->clock->seconds,
			'user'     => 1,
			'via'      => 'rest',
			'job'      => $job->id,
			'database' => 'site',
			'server'   => self::OTHER,
			'tables'   => [ '_bfr_r_' . str_repeat( 'c', 32 ) . '_p' ],
		];
		unset( $discarded->data['database_owner'] );
		$inner = $this->server();
		$jobs  = $this->jobs;
		// Another request records the discard while the list asks the server who it is.
		$server = new class( $inner, static fn () => $jobs->save( $discarded ) ) implements Connection {
			private bool $asked = false;

			public function __construct( private Connection $inner, private \Closure $meanwhile ) {}

			public function rows( string $sql ): array {
				if ( ! $this->asked ) {
					$this->asked = true;
					( $this->meanwhile )();
				}
				return $this->inner->rows( $sql );
			}

			public function execute( string $sql ): int {
				return $this->inner->execute( $sql );
			}
		};
		$lists  = $this->changes( $server )->foreign_bindings();
		// Read before the discard: still to discard, not yet discarded. The route read the two
		// lists in two passes before, so that a discard between them could leave it in neither.
		self::assertSame( [ [ $job->id ], [] ], [ array_column( $lists['jobs'], 'job' ), array_column( $lists['discarded'], 'job' ) ] );
		$next = $this->changes( $this->server() )->foreign_bindings();
		self::assertSame( [ [], [ $job->id ] ], [ array_column( $next['jobs'], 'job' ), array_column( $next['discarded'], 'job' ) ] );
	}

	/** A MySQL server that answers who it is and refuses every other statement, as one without the DROP privilege. */
	private function refusing(): Connection {
		$identity = $this->server();
		return new class( $identity ) implements Connection {
			public function __construct( private Connection $identity ) {}

			public function rows( string $sql ): array {
				if ( str_starts_with( $sql, 'SELECT DATABASE() AS db' ) || "SHOW VARIABLES LIKE 'server_uuid'" === $sql ) {
					return $this->identity->rows( $sql );
				}
				throw new DatabaseFailed( 'Access denied.', [ 'code' => 1142 ] );
			}

			public function execute( string $sql ): int {
				throw new DatabaseFailed( 'Access denied.', [ 'code' => 1142 ] );
			}
		};
	}

	public function test_a_binding_that_names_a_database_whose_name_does_not_print_is_neither_reviewed_nor_discarded(): void {
		// A right-to-left override would turn the warning of a discard around. The apply saves only
		// a database name that the review takes (dictionary_names), so such a record was changed
		// outside the plugin. Until 2026-11-28 its discard was offered, and the warning quoted it.
		$job = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( 'c', 32 ), self::OTHER, "bfr_\u{202E}site" ) ] );
		self::refused( 'database_binding_unreadable', fn () => $this->changes( $this->server() )->discard_review( $job->id, 7 ) );
		self::refused( 'database_binding_unreadable', fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'rest', str_repeat( 'd', 64 ) ) );
		self::assertSame( [], $this->changes( $this->server() )->foreign_bindings()['jobs'] );
		$saved = $this->jobs->get( $job->id );
		self::assertSame( [ [], $job->data ], [ $saved?->warnings, $saved?->data ], 'Nothing is forgotten, and no warning quotes the name.' );
	}

	/**
	 * A MySQL server that answers who it is and which of the tables asked about it holds, at most
	 * as many as the query's limit, and records the names that it was asked about. A query of a
	 * table that it does not hold fails as the connection of the restore side (MysqliConnection)
	 * reports a table that is not there; the names of the tables queried so are recorded too, where
	 * the caller asks.
	 *
	 * @param list<string>                   $present Tables that it holds.
	 * @param \ArrayObject<int, string>      $asked Names asked about, in order.
	 * @param \ArrayObject<int, string>|null $queried Names of the tables queried one by one, in order.
	 */
	private function holding( array $present, \ArrayObject $asked, ?\ArrayObject $queried = null ): Connection {
		$identity = $this->server();
		return new class( $identity, $present, $asked, $queried ?? new \ArrayObject() ) implements Connection {
			/**
			 * @param list<string>              $present Tables.
			 * @param \ArrayObject<int, string> $asked Names asked about.
			 * @param \ArrayObject<int, string> $queried Tables queried.
			 */
			public function __construct( private Connection $identity, private array $present, private \ArrayObject $asked, private \ArrayObject $queried ) {}

			public function rows( string $sql ): array {
				if ( 1 === preg_match( '/\ASELECT TABLE_NAME FROM information_schema\.TABLES WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME IN \(([^)]*)\) LIMIT ([0-9]+)\z/', $sql, $in ) ) {
					$names = array_map( static fn ( string $literal ): string => (string) hex2bin( substr( trim( $literal ), 2 ) ), explode( ',', $in[1] ) );
					foreach ( $names as $name ) {
						$this->asked[] = $name;
					}
					return array_slice( array_map( static fn ( string $name ): array => [ 'TABLE_NAME' => $name ], array_values( array_intersect( $names, $this->present ) ) ), 0, (int) $in[2] );
				}
				if ( 1 === preg_match( '/\ASELECT 1 FROM `([^`]+)` LIMIT 0\z/', $sql, $probe ) ) {
					$this->queried[] = $probe[1];
					if ( in_array( $probe[1], $this->present, true ) ) {
						return [];
					}
					DatabaseFailed::raise( "Table 'site." . $probe[1] . "' doesn't exist", [ 'code' => 1146 ] );
				}
				return $this->identity->rows( $sql );
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'No statement may change this server: ' . $sql );
			}
		};
	}

	public function test_the_tables_that_a_cleanup_left_are_listed_until_they_are_marked_or_seen_gone_where_they_were(): void {
		$here  = '_bfr_r_' . str_repeat( 'a', 32 ) . '_t0';
		$also  = '_bfr_r_' . str_repeat( 'a', 32 ) . '_p';
		$moved = 'bfr_r_' . str_repeat( 'b', 32 ) . '_b1';
		// A cleanup that left two tables on the server that the site uses, and one that kept a
		// rebuilt table on a server that it no longer uses, after a failover.
		$left      = $this->owner(
			'20260101T000002Z-bbbbbb',
			[
				'database_left'    => [ $here, $also ],
				'database_left_on' => [
					'database' => 'site',
					'server'   => self::UUID,
				],
			]
		);
		$elsewhere = $this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_rebuilt' => [ $moved ],
				'database_left_on' => [
					'database' => 'site',
					'server'   => self::OTHER,
				],
			],
			JobState::Succeeded
		);
		$asked     = new \ArrayObject();
		$changes   = $this->changes( $this->holding( [ $also, $moved ], $asked ) );
		$entries   = [
			[
				'job'      => $left->id,
				'restore'  => '20251231T000000Z-000000',
				'database' => 'site',
				'server'   => self::UUID,
				'tables'   => [ $here, $also ],
				'digest'   => self::left_digest( $left->id, 'site', self::UUID, [ $here, $also ] ),
			],
			[
				'job'      => $elsewhere->id,
				'restore'  => '20251231T000000Z-000000',
				'database' => 'site',
				'server'   => self::OTHER,
				'tables'   => [ $moved ],
				'digest'   => self::left_digest( $elsewhere->id, 'site', self::OTHER, [ $moved ] ),
			],
		];
		self::assertSame( $entries, $changes->left_listed() );
		self::assertSame( $entries, $changes->foreign_bindings()['left'], 'The Restores tab reads them with the bindings.' );
		// One table is still there: the heartbeat keeps the names. It asks only about the tables
		// of the server that it is connected to: absence elsewhere would prove nothing.
		self::assertTrue( $changes->expire( false, microtime( true ) + 5 ) );
		self::assertSame( [ $here, $also ], $asked->getArrayCopy() );
		self::assertSame( $entries, $changes->left_listed() );
		// Uninstall asks about every name, wherever it was left, and refuses while one is there.
		$asked->exchangeArray( [] );
		self::refused( 'database_tables_left', fn () => $changes->expire( true, microtime( true ) + 5 ) );
		self::assertSame( [ $here, $also, $moved ], $asked->getArrayCopy() );
		// Once the heartbeat sees both gone from where they were, it lets their names go.
		$gone = $this->changes( $this->holding( [ $moved ], new \ArrayObject() ) );
		self::assertTrue( $gone->expire( false, microtime( true ) + 5 ) );
		self::assertSame(
			[
				'at'   => $this->clock->seconds,
				'user' => 0,
				'via'  => 'heartbeat',
			],
			$this->jobs->get( $left->id )?->data['database_left_done'] ?? null
		);
		self::assertSame( [ $entries[1] ], $gone->left_listed() );
		self::refused( 'database_left_missing', fn () => $gone->left_done( $left->id, 9, 'rest', $entries[0]['digest'] ) );
		// The other only an administrator can let go, as after dropping it on the other server.
		self::assertSame( $entries[1], $gone->left_done( $elsewhere->id, 9, 'wp-cli', $entries[1]['digest'] ) );
		self::assertSame(
			[
				'at'   => $this->clock->seconds,
				'user' => 9,
				'via'  => 'wp-cli',
			],
			$this->jobs->get( $elsewhere->id )?->data['database_left_done'] ?? null
		);
		$logged = $this->jobs->log( $elsewhere )->read();
		self::assertSame(
			[
				'The private tables that the cleanup left were marked as taken care of.',
				[
					'user' => 9,
					'via'  => 'wp-cli',
				],
			],
			[ end( $logged )['message'] ?? null, end( $logged )['context'] ?? null ]
		);
		self::assertSame( [], $gone->left_listed() );
		self::refused( 'database_left_missing', fn () => $gone->left_done( $elsewhere->id, 9, 'rest', $entries[1]['digest'] ) );
		self::refused( 'database_left_missing', fn () => $gone->left_done( '20991231T235959Z-ffffff', 9, 'rest', $entries[1]['digest'] ) );
		self::assertTrue( $gone->expire( true, microtime( true ) + 5 ), 'Uninstall goes on.' );
		// The job history prunes both as any other.
		$backup        = new Job( '20260102T000000Z-cccccc', JobType::Backup, 'schedule', $this->clock->seconds );
		$backup->state = JobState::Succeeded;
		$this->jobs->save( $backup );
		self::assertSame( 2, $this->jobs->prune( 1, $this->clock->seconds ) );
	}

	/**
	 * The digest of an entry of the tables that cleanups left, over what the list shows of it and
	 * the mark names: the job, the database, the server and the names.
	 *
	 * @param list<string> $tables Names.
	 */
	private static function left_digest( string $job, string $database, string $server, array $tables ): string {
		return DatabaseReview::digest( 1, [ 'left', $job, $database, $server, $tables ] );
	}

	public function test_the_mark_of_left_tables_covers_only_what_the_list_showed(): void {
		$first   = '_bfr_r_' . str_repeat( 'a', 32 ) . '_b0';
		$later   = '_bfr_r_' . str_repeat( 'a', 32 ) . '_b4';
		$place   = [
			'database' => 'site',
			'server'   => self::OTHER,
		];
		$job     = $this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_rebuilt' => [ $first ],
				'database_left_on' => $place,
			],
			JobState::Succeeded
		);
		$changes = $this->changes( $this->server() );
		$shown   = $changes->left_listed()[0];
		self::assertSame( self::left_digest( $job->id, 'site', self::OTHER, [ $first ] ), $shown['digest'] );
		// The cleanup, still running, names another table after the list was read, as its end adds
		// the tables rebuilt since it began. Before, the mark took the job alone and let go of both.
		$saved = $this->jobs->get( $job->id );
		self::assertNotNull( $saved );
		$saved->data['database_rebuilt'] = [ $first, $later ];
		$this->jobs->save( $saved );
		self::refused( 'database_left_changed', fn () => $changes->left_done( $job->id, 9, 'rest', $shown['digest'] ) );
		self::refused( 'database_left_changed', fn () => $changes->left_done( $job->id, 9, 'rest', '' ) );
		self::assertArrayNotHasKey( 'database_left_done', $this->jobs->get( $job->id )?->data ?? [] );
		$now = $changes->left_listed();
		self::assertSame( [ [ $first, $later ] ], array_column( $now, 'tables' ), 'Both are still listed.' );
		self::assertSame( self::left_digest( $job->id, 'site', self::OTHER, [ $first, $later ] ), $now[0]['digest'] );
		// The same names in another database, or on another server, are another entry.
		foreach ( [ [ 'site2', self::OTHER ], [ 'site', self::UUID ] ] as [ $database, $server ] ) {
			$moved = $this->jobs->get( $job->id );
			self::assertNotNull( $moved );
			$moved->data['database_left_on'] = [
				'database' => $database,
				'server'   => $server,
			];
			$this->jobs->save( $moved );
			self::assertSame( self::left_digest( $job->id, $database, $server, [ $first, $later ] ), $changes->left_listed()[0]['digest'] );
			self::refused( 'database_left_changed', fn () => $changes->left_done( $job->id, 9, 'rest', $now[0]['digest'] ) );
		}
		$back = $this->jobs->get( $job->id );
		self::assertNotNull( $back );
		$back->data['database_left_on'] = $place;
		$this->jobs->save( $back );
		// The entry as it is now, which the list read again shows, is marked.
		self::assertSame( $now[0], $changes->left_done( $job->id, 9, 'rest', $now[0]['digest'] ) );
		self::assertSame(
			[
				'at'   => $this->clock->seconds,
				'user' => 9,
				'via'  => 'rest',
			],
			$this->jobs->get( $job->id )?->data['database_left_done'] ?? null
		);
		self::assertSame( [], $changes->left_listed() );
	}

	/**
	 * What a server answers to a query of a table that the listing of its tables did not show, as
	 * the connection of the restore side (MysqliConnection) gives it: the server's error number as
	 * `code`.
	 *
	 * @return iterable<string,array{\Closure():array<int,mixed>,bool}>
	 */
	public static function unlisted_tables(): iterable {
		yield 'it is not there' => [ static fn (): array => DatabaseFailed::raise( 'Table doesn\'t exist', [ 'code' => 1146 ] ), true ];
		yield 'the account may not query it' => [ static fn (): array => DatabaseFailed::raise( 'SELECT command denied', [ 'code' => 1142 ] ), false ];
		// No connection that reaches the question names a number so; it says nothing of the table.
		yield 'the number of a missing table under another key' => [ static fn (): array => DatabaseFailed::raise( 'Table doesn\'t exist', [ 'errno' => 1146 ] ), false ];
		yield 'a failure that names no error' => [ static fn (): array => DatabaseFailed::raise( 'The database restore connection is no longer usable.' ), false ];
		yield 'it answers' => [ static fn (): array => [], false ];
	}

	/**
	 * @param \Closure():array<int,mixed> $answer What the server answers to the query of the table.
	 * @param bool                        $gone Whether that says that the table is not there.
	 */
	#[DataProvider( 'unlisted_tables' )]
	public function test_a_table_that_the_listing_does_not_show_is_gone_only_where_the_server_says_so( \Closure $answer, bool $gone ): void {
		$table = '_bfr_r_' . str_repeat( 'a', 32 ) . '_t0';
		$job   = $this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_left'    => [ $table ],
				'database_left_on' => [
					'database' => 'site',
					'server'   => self::UUID,
				],
			]
		);
		// The listing shows none of the tables, as for an account whose grants are on single tables.
		$identity = $this->server();
		$server   = new class( $identity, $table, $answer ) implements Connection {
			public function __construct( private Connection $identity, private string $table, private \Closure $answer ) {}

			public function rows( string $sql ): array {
				if ( str_starts_with( $sql, 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' ) ) {
					return [];
				}
				if ( 'SELECT 1 FROM `' . $this->table . '` LIMIT 0' === $sql ) {
					return ( $this->answer )();
				}
				return $this->identity->rows( $sql );
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'No statement may change this server: ' . $sql );
			}
		};
		$changes  = $this->changes( $server );
		self::assertTrue( $changes->expire( false, microtime( true ) + 5 ) );
		$saved = $this->jobs->get( $job->id );
		self::assertNotNull( $saved );
		// Before, a listing that showed none of them let their names go, and uninstall went on.
		self::assertSame( $gone, isset( $saved->data['database_left_done'] ) );
		if ( $gone ) {
			self::assertTrue( $changes->expire( true, microtime( true ) + 5 ) );
			return;
		}
		self::assertSame( [ $job->id ], array_column( $changes->left_listed(), 'job' ) );
		try {
			$changes->expire( true, microtime( true ) + 5 );
			self::fail( 'Uninstall went on while the tables may be there.' );
		} catch ( JobConflict $refused ) {
			self::assertSame(
				[
					'job'  => $job->id,
					'code' => 'database_tables_left',
				],
				$refused->context()
			);
		}
	}

	public function test_only_the_tables_that_the_listing_does_not_show_are_queried_one_by_one(): void {
		$name  = static fn ( string $character ): string => '_bfr_r_' . str_repeat( $character, 32 ) . '_t0';
		$place = [
			'database' => 'site',
			'server'   => self::UUID,
		];
		// Newest first: two jobs whose tables are there, and between them one whose table is gone.
		foreach ( [
			'20260101T000003Z-cccccc' => 'c',
			'20260101T000002Z-bbbbbb' => 'b',
			'20260101T000001Z-aaaaaa' => 'a',
		] as $id => $character ) {
			$this->owner(
				$id,
				[
					'database_left'    => [ $name( $character ) ],
					'database_left_on' => $place,
				]
			);
		}
		$queried = new \ArrayObject();
		$changes = $this->changes( $this->holding( [ $name( 'c' ), $name( 'a' ) ], new \ArrayObject(), $queried ) );
		// A table that the listing shows is there: querying it would add a query for each such
		// table on every heartbeat, and one that waits where another session holds a lock on it.
		self::refused( 'database_tables_left', fn () => $changes->expire( true, microtime( true ) + 5 ) );
		self::assertSame( [], $queried->getArrayCopy(), 'Uninstall refuses for the newest job, whose table the listing shows.' );
		self::assertTrue( $changes->expire( false, microtime( true ) + 5 ) );
		self::assertSame( [ $name( 'b' ) ], $queried->getArrayCopy() );
		self::assertSame( [ '20260101T000003Z-cccccc', '20260101T000001Z-aaaaaa' ], array_column( $changes->left_listed(), 'job' ) );
	}

	/**
	 * The server that the site is connected to, for a job whose left tables are recorded in the
	 * database `site` of the server self::UUID, and whether uninstall asks about them: not where
	 * they are elsewhere for certain, by another database name or another valid server UUID. A
	 * server whose UUID cannot be read cannot be told apart from the recorded one.
	 *
	 * @return iterable<string,array{string,string,bool}>
	 */
	public static function connected_servers(): iterable {
		yield 'the recorded server and database' => [ self::UUID, 'site', true ];
		yield 'a server that tells no UUID, the same database' => [ '', 'site', true ];
		yield 'a server whose UUID is not one, the same database' => [ 'unknown', 'site', true ];
		yield 'a server that tells no UUID, another database' => [ '', 'moved', false ];
		yield 'another server, the same database' => [ self::OTHER, 'site', false ];
	}

	/**
	 * @param string $uuid What the connected server gives as its UUID.
	 * @param string $database The connected database.
	 * @param bool   $asked Whether uninstall asks the server about the tables.
	 */
	#[DataProvider( 'connected_servers' )]
	public function test_uninstall_asks_about_left_tables_unless_they_are_elsewhere_for_certain( string $uuid, string $database, bool $asked ): void {
		$table = '_bfr_r_' . str_repeat( 'a', 32 ) . '_t0';
		$this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_left'    => [ $table ],
				'database_left_on' => [
					'database' => 'site',
					'server'   => self::UUID,
				],
			]
		);
		// An account whose grants are on single tables: the listing shows none of the tables, and
		// the server refuses the query of any of them, whether or not it is there.
		$identity = $this->server( $uuid, $database );
		$queried  = new \ArrayObject();
		$server   = new class( $identity, $queried ) implements Connection {
			/**
			 * @param \ArrayObject<int, string> $queried Tables queried.
			 */
			public function __construct( private Connection $identity, private \ArrayObject $queried ) {}

			public function rows( string $sql ): array {
				if ( str_starts_with( $sql, 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' ) ) {
					return [];
				}
				if ( 1 === preg_match( '/\ASELECT 1 FROM `([^`]+)` LIMIT 0\z/', $sql, $probe ) ) {
					$this->queried[] = $probe[1];
					DatabaseFailed::raise( 'SELECT command denied', [ 'code' => 1142 ] );
				}
				return $this->identity->rows( $sql );
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'No statement may change this server: ' . $sql );
			}
		};
		$changes  = $this->changes( $server );
		if ( ! $asked ) {
			self::assertTrue( $changes->expire( true, microtime( true ) + 5 ) );
			self::assertSame( [], $queried->getArrayCopy() );
			return;
		}
		// Before, a server without a readable UUID counted as another one than the recorded:
		// nothing was asked, and uninstall went on while the table may be there.
		self::refused( 'database_tables_left', fn () => $changes->expire( true, microtime( true ) + 5 ) );
		self::assertSame( [ $table ], $queried->getArrayCopy() );
	}

	public function test_the_look_for_left_tables_that_are_gone_ends_with_the_tick(): void {
		$name  = static fn ( string $character, string $suffix ): string => '_bfr_r_' . str_repeat( $character, 32 ) . '_' . $suffix;
		$place = [
			'database' => 'site',
			'server'   => self::UUID,
		];
		// Newest first: a job that names two tables, and an older one. The listing shows none.
		$newer = $this->owner(
			'20260101T000002Z-bbbbbb',
			[
				'database_left'    => [ $name( 'b', 't0' ), $name( 'b', 't1' ) ],
				'database_left_on' => $place,
			]
		);
		$older = $this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_left'    => [ $name( 'a', 't0' ) ],
				'database_left_on' => $place,
			]
		);
		// The server takes until the end of the tick, half a second from now, to say that the
		// first table does not exist.
		$deadline = microtime( true ) + 0.5;
		$identity = $this->server();
		$queried  = new \ArrayObject();
		$server   = new class( $identity, $queried, $deadline ) implements Connection {
			/**
			 * @param \ArrayObject<int, string> $queried Tables queried.
			 */
			public function __construct( private Connection $identity, private \ArrayObject $queried, private float $deadline ) {}

			public function rows( string $sql ): array {
				if ( str_starts_with( $sql, 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' ) ) {
					return [];
				}
				if ( 1 === preg_match( '/\ASELECT 1 FROM `([^`]+)` LIMIT 0\z/', $sql, $probe ) ) {
					$this->queried[] = $probe[1];
					while ( microtime( true ) < $this->deadline ) {
						usleep( 1000 );
					}
					DatabaseFailed::raise( "Table 'site." . $probe[1] . "' doesn't exist", [ 'code' => 1146 ] );
				}
				return $this->identity->rows( $sql );
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'No statement may change this server: ' . $sql );
			}
		};
		$changes  = $this->changes( $server );
		self::assertTrue( $changes->expire( false, $deadline ) );
		// Before, the look asked about every table however long that took, under the runner lock.
		self::assertSame( [ $name( 'b', 't0' ) ], $queried->getArrayCopy(), 'No table is asked about after the end of the tick.' );
		// A table that was not asked about is not known to be gone: both jobs keep their names.
		self::assertSame( [ $newer->id, $older->id ], array_column( $changes->left_listed(), 'job' ) );
		// The next heartbeat asks again, about all of them, and lets the names go.
		$queried->exchangeArray( [] );
		self::assertTrue( $changes->expire( false, microtime( true ) + 5 ) );
		self::assertSame( [ $name( 'b', 't0' ), $name( 'b', 't1' ), $name( 'a', 't0' ) ], $queried->getArrayCopy() );
		self::assertSame( [], $changes->left_listed() );
	}

	public function test_each_job_that_names_left_tables_is_let_go_or_refuses_uninstall_by_its_own_tables(): void {
		$name = static fn ( string $character, string $suffix ): string => '_bfr_r_' . str_repeat( $character, 32 ) . '_' . $suffix;
		$here = [
			'database' => 'site',
			'server'   => self::UUID,
		];
		// Newest first: none of the first job's tables is there; one of the second's is; the third
		// shares a name with the second, none of its own is there; one of the fourth's is; and the
		// fifth was left on another server, where its table is there too.
		$jobs = [];
		foreach ( [
			'20260101T000005Z-eeeeee' => [ [ $name( 'a', 't0' ) ], $here ],
			'20260101T000004Z-dddddd' => [ [ $name( 'b', 't0' ), $name( '9', 'p' ) ], $here ],
			'20260101T000003Z-cccccc' => [ [ $name( 'c', 't0' ), $name( '9', 'p' ) ], $here ],
			'20260101T000002Z-bbbbbb' => [ [ $name( 'e', 't0' ) ], $here ],
			'20260101T000001Z-aaaaaa' => [
				[ $name( 'd', 't0' ) ],
				[
					'database' => 'site',
					'server'   => self::OTHER,
				],
			],
		] as $id => [ $tables, $place ] ) {
			$jobs[ $id ] = $this->owner(
				$id,
				[
					'database_left'    => $tables,
					'database_left_on' => $place,
				]
			);
		}
		$present = [ $name( 'b', 't0' ), $name( 'e', 't0' ), $name( 'd', 't0' ) ];
		// Uninstall asks once for every name, each once, and names the newest job whose own table
		// is there, not the newest job.
		$asked = new \ArrayObject();
		try {
			$this->changes( $this->holding( $present, $asked ) )->expire( true, microtime( true ) + 5 );
			self::fail( 'Uninstall went on while tables that a cleanup left are there.' );
		} catch ( JobConflict $refused ) {
			self::assertSame(
				[
					'job'  => '20260101T000004Z-dddddd',
					'code' => 'database_tables_left',
				],
				$refused->context()
			);
		}
		self::assertSame( [ $name( 'a', 't0' ), $name( 'b', 't0' ), $name( '9', 'p' ), $name( 'c', 't0' ), $name( 'e', 't0' ), $name( 'd', 't0' ) ], $asked->getArrayCopy() );
		// The heartbeat asks once for the names of this server, each once, and lets go the names of
		// every job none of whose tables is there, also after one whose table is.
		$asked->exchangeArray( [] );
		self::assertTrue( $this->changes( $this->holding( $present, $asked ) )->expire( false, microtime( true ) + 5 ) );
		self::assertSame( [ $name( 'a', 't0' ), $name( 'b', 't0' ), $name( '9', 'p' ), $name( 'c', 't0' ), $name( 'e', 't0' ) ], $asked->getArrayCopy() );
		$released = [];
		foreach ( array_keys( $jobs ) as $id ) {
			// A record that expiry deleted would read as one without the mark: each is still there.
			$kept = $this->jobs->get( $id );
			self::assertNotNull( $kept, $id );
			$released[ $id ] = isset( $kept->data['database_left_done'] );
		}
		self::assertSame(
			[
				'20260101T000005Z-eeeeee' => true,
				'20260101T000004Z-dddddd' => false,
				'20260101T000003Z-cccccc' => true,
				'20260101T000002Z-bbbbbb' => false,
				'20260101T000001Z-aaaaaa' => false,
			],
			$released
		);
	}

	public function test_the_list_and_the_mark_of_left_tables_say_so_where_the_jobs_cannot_be_read_or_written(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Directory permissions do not bind root.' );
		}
		$job     = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_left' => [ '_bfr_r_' . str_repeat( 'a', 32 ) . '_t0' ] ] );
		$changes = $this->changes( $this->server() );
		chmod( $this->directory . '/jobs', 0300 );
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			self::refused_storage( fn () => $changes->left_listed() );
		} finally {
			restore_error_handler();
			chmod( $this->directory . '/jobs', 0700 );
		}
		// The digest is read first: with the job's folder read-only only the mark's write is refused.
		$digest    = $changes->left_listed()[0]['digest'];
		$directory = $this->jobs->directory( $job );
		chmod( $directory, 0500 );
		try {
			self::refused_storage( fn () => $changes->left_done( $job->id, 9, 'rest', $digest ) );
		} finally {
			chmod( $directory, 0700 );
		}
		self::assertSame( [ $job->id ], array_column( $changes->left_listed(), 'job' ), 'It is still listed.' );
	}

	/**
	 * Expects the refusal of a list or a mark whose jobs could not be read or written.
	 *
	 * @param \Closure():mixed $work Work.
	 */
	private static function refused_storage( \Closure $work ): void {
		try {
			$work();
			self::fail( 'The jobs were read or written where they could not be.' );
		} catch ( StorageFailed $failure ) {
			self::assertSame( 'database_discard_storage', $failure->context()['code'] ?? null );
		}
	}

	public function test_names_of_left_tables_without_a_place_are_let_go_only_by_a_mark_and_one_that_cannot_be_asked_changes_nothing(): void {
		$table = '_bfr_r_' . str_repeat( 'a', 32 ) . '_t0';
		// Names that an earlier version recorded without the place, whose binding is forgotten.
		$job = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_rebuilt' => [ $table ] ] );
		self::assertNull( DatabaseGeneration::left_place( $job ) );
		self::assertSame( [ '', '' ], [ $this->changes( $this->server() )->left_listed()[0]['database'], $this->changes( $this->server() )->left_listed()[0]['server'] ] );
		$asked = new \ArrayObject();
		self::assertTrue( $this->changes( $this->holding( [], $asked ) )->expire( false, microtime( true ) + 5 ) );
		self::assertSame( [], $asked->getArrayCopy(), 'Nothing says where they are, so nothing is asked.' );
		// The job is still there, without the mark; before, a job that expire() removed passed too.
		$kept = $this->jobs->get( $job->id );
		self::assertNotNull( $kept, 'The job that names the tables is still there.' );
		self::assertArrayNotHasKey( 'database_left_done', $kept->data );
		// An administrator lets them go with the mark, by the digest that the list shows, although
		// nothing says where they are; then they are listed no more. Before, the test showed only
		// that the expiry kept them.
		$changes = $this->changes( $this->server() );
		$listed  = $changes->left_listed();
		self::assertCount( 1, $listed );
		self::assertSame( [ $job->id, '', '', [ $table ] ], [ $listed[0]['job'], $listed[0]['database'], $listed[0]['server'], $listed[0]['tables'] ] );
		self::assertSame( $listed[0], $changes->left_done( $job->id, 9, 'rest', $listed[0]['digest'] ) );
		self::assertSame( [ 9, 'rest' ], [ $this->jobs->get( $job->id )?->data['database_left_done']['user'] ?? null, $this->jobs->get( $job->id )?->data['database_left_done']['via'] ?? null ] );
		self::assertSame( [], $changes->left_listed() );
		// While the binding is still there, its place is the binding's.
		$job->data['database_owner'] = self::binding( str_repeat( 'a', 32 ) );
		self::assertSame(
			[
				'database' => 'site',
				'server'   => self::UUID,
			],
			DatabaseGeneration::left_place( $job )
		);
		// A place of another form is no place.
		unset( $job->data['database_owner'] );
		foreach ( [ 'site/', 5 ] as $database ) {
			$job->data['database_left_on'] = [
				'database' => $database,
				'server'   => self::UUID,
			];
			self::assertNull( DatabaseGeneration::left_place( $job ) );
		}
		// A server that cannot be asked changes nothing for the heartbeat, and refuses uninstall.
		$recorded = $this->owner(
			'20260101T000002Z-bbbbbb',
			[
				'database_left'    => [ $table ],
				'database_left_on' => [
					'database' => 'site',
					'server'   => self::UUID,
				],
			]
		);
		self::assertTrue( $this->changes( $this->refusing() )->expire( false, microtime( true ) + 5 ) );
		$kept = $this->jobs->get( $recorded->id );
		self::assertNotNull( $kept, 'The job that names the tables is still there.' );
		self::assertArrayNotHasKey( 'database_left_done', $kept->data );
		try {
			$this->changes( $this->refusing() )->expire( true, microtime( true ) + 5 );
			self::fail( 'Uninstall went on although the server could not say whether the tables are there.' );
		} catch ( DatabaseFailed $failed ) {
			self::assertSame( 1142, $failed->context()['code'] ?? null );
		}
	}

	/**
	 * The saved exchange plan of three tables of a table prefix, in a database of a server, as
	 * the plugin saves it for a binding (ExchangePlan::prepare()).
	 *
	 * @return array<string,mixed>
	 */
	private static function plan( string $prefix, string $database = 'site', string $uuid = self::OTHER ): array {
		$pairs = [];
		foreach ( [ 'options', 'users', 'usermeta' ] as $number => $table ) {
			$pairs[] = [
				'name'          => $prefix . $table,
				'before'        => (string) ( 2 * $number + 2 ),
				'after'         => (string) ( 2 * $number + 3 ),
				'before_schema' => str_repeat( 'a', 64 ),
				'after_schema'  => str_repeat( 'b', 64 ),
			];
		}
		return [
			'version'  => 1,
			'database' => $database,
			'uuid'     => $uuid,
			'prefix'   => $prefix,
			'witness'  => '1',
			'pairs'    => $pairs,
		];
	}

	public function test_a_binding_of_another_server_whose_cleanup_record_cannot_be_read_is_discarded_with_the_names_of_an_intact_one(): void {
		$token = str_repeat( 'c', 32 );
		foreach ( [
			'without a plan' => [],
			'with a plan'    => [
				'exchange_plan'       => self::plan( 'wp_' ),
				'database_generation' => 'applied',
				'retained_until'      => $this->clock->seconds - 1,
			],
		] as $case => $plan ) {
			$intact = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => array_replace( self::binding( $token, self::OTHER ), [ 'count' => 3 ] ) ] + $plan );
			$review = $this->changes( $this->server() )->discard_review( $intact->id, 7 );
			self::assertCount( 9, $review['tables'], $case );
			// No cleanup runs here for tables of another server: what its record says of how far
			// the cleanup got, which the plugin would refuse on the tables' own server, changes
			// neither the names nor the digest, and the discard records every one of them.
			foreach ( [
				'a cursor past the count'           => [ 'database_cleanup' => 4 ],
				'a cursor that is not a number'     => [ 'database_cleanup' => 'unreadable' ],
				'a generation that no exchange has' => [ 'database_cleanup_generation' => 'swapped' ],
			] as $record => $cleanup ) {
				$damaged       = clone $intact;
				$damaged->data = $cleanup + $intact->data;
				$this->jobs->save( $damaged );
				self::assertFalse( DatabaseGeneration::cleanable( $damaged ), $case . ', ' . $record );
				self::assertContains( $intact->id, array_column( $this->changes( $this->server() )->foreign_bindings()['jobs'], 'job' ), $case . ', ' . $record );
				self::assertSame( $review, $this->changes( $this->server() )->discard_review( $intact->id, 7 ), $case . ', ' . $record );
			}
			$discarded = $this->changes( $this->server() )->discard( $intact->id, 7, 'rest', $review['digest'] );
			self::assertSame( $review['tables'], $discarded['tables'], $case );
			$saved = $this->jobs->get( $intact->id );
			self::assertNotNull( $saved );
			self::assertArrayNotHasKey( 'database_owner', $saved->data, $case );
			self::assertSame( $review['tables'], $saved->data['database_discarded']['tables'] ?? null, $case );
			TempDir::remove( $this->jobs->directory( $saved ) );
		}
	}

	public function test_a_binding_whose_saved_plan_names_another_table_prefix_than_its_owner_is_not_offered_for_a_discard(): void {
		$token = str_repeat( 'c', 32 );
		// An exchange on another server as the plugin saves it: the owner and its plan name one prefix.
		$job     = $this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_owner' => array_replace( self::binding( $token, self::OTHER ), [ 'count' => 3 ] ),
				'exchange_plan'  => self::plan( 'wp_' ),
			]
		);
		$changes = $this->changes( $this->server() );
		$home    = $this->server( self::OTHER );
		$review  = $changes->discard_review( $job->id, 7 );
		self::assertSame( '_bfr_r_' . $token . '_p', $review['tables'][0], 'The private tables of the prefix wp_ begin with _bfr_r_.' );
		self::assertTrue( DatabaseGeneration::readable( $job ) );
		self::assertSame( 'wp_', DatabaseGeneration::load( $home, $job )->plan?->document['prefix'], 'Where the site uses that database, the binding is its own.' );
		// Records that only a change outside the plugin leaves: the private tables of the prefix
		// _wp_ begin with bfr_r_, so the owner and the plan name two sets of tables.
		foreach ( [
			'a plan of the prefix _wp_'           => [ 'exchange_plan' => self::plan( '_wp_' ) ],
			'an owner of the prefix _wp_'         => [ 'database_owner' => [ 'prefix' => '_wp_' ] + $job->data['database_owner'] ],
			'a plan of another prefix'            => [ 'exchange_plan' => self::plan( 'xy_' ) ],
			'a plan that names no prefix'         => [ 'exchange_plan' => array_diff_key( self::plan( 'wp_' ), [ 'prefix' => true ] ) ],
			'a plan whose prefix is not a string' => [ 'exchange_plan' => [ 'prefix' => 5 ] + self::plan( 'wp_' ) ],
		] as $case => $change ) {
			$damaged       = clone $job;
			$damaged->data = $change + $job->data;
			$this->jobs->save( $damaged );
			self::assertFalse( DatabaseGeneration::readable( $damaged ), $case );
			// Before, the plan was compared with the owner in its database, server and number of
			// tables, not in its prefix: the review listed the names of the owner's prefix while
			// the plan was made for another, and the discard forgot both.
			self::refused( 'database_binding_unreadable', fn () => $changes->discard_review( $job->id, 7 ) );
			self::refused( 'database_binding_unreadable', fn () => $changes->discard( $job->id, 7, 'rest', $review['digest'] ) );
			self::assertSame( [], $changes->foreign_bindings()['jobs'], $case );
			self::assertSame( $damaged->data, $this->jobs->get( $job->id )?->data, $case . ': nothing was forgotten.' );
			// Where its server is connected, the record is refused for the same reason before the
			// server is asked, and a backup excludes none of its tables. Before, the plan's own
			// check refused it there with a FormatException, which ended a backup.
			self::refused( 'database_binding_unreadable', static fn () => DatabaseGeneration::load( $home, $damaged ) );
			self::assertSame( [], DatabaseGeneration::exclusions( $home, $damaged ), $case );
		}
		$this->jobs->save( $job );
		self::assertSame( $review, $changes->discard_review( $job->id, 7 ) );
	}

	public function test_a_binding_whose_saved_plan_is_not_one_that_the_plugin_saves_for_it_is_neither_reviewed_nor_discarded(): void {
		$token   = str_repeat( 'c', 32 );
		$plan    = self::plan( 'wp_' );
		$owner   = array_replace( self::binding( $token, self::OTHER ), [ 'count' => 3 ] );
		$job     = $this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_owner' => $owner,
				'exchange_plan'  => $plan,
			]
		);
		$changes = $this->changes( $this->server() );
		$home    = $this->server( self::OTHER );
		$review  = $changes->discard_review( $job->id, 7 );
		self::assertTrue( DatabaseGeneration::readable( $job ) );
		// A plan of the current version is one that the plugin saves as well; until 2026-12-07 it
		// saved version 1 only, which an exchange begun or applied before still holds.
		$current                                   = clone $job;
		$current->data['exchange_plan']['version'] = 2;
		self::assertTrue( DatabaseGeneration::readable( $current ) );
		$pair = static fn ( int $number, array $change ): array => [ 'pairs' => array_replace( $plan['pairs'], [ $number => $change + $plan['pairs'][ $number ] ] ) ] + $plan;
		// Records that only a change outside the plugin leaves, beside a binding of the same
		// database, server and number of tables: the plan's own check (ExchangePlan::load())
		// refuses each of them, which until 2026-11-28 ran only on the binding's own server.
		foreach ( [
			// The case of the review: binding and plan say _wp_, whose private tables begin
			// with bfr_r_, while the plan's tables are those of wp_, whose begin with _bfr_r_.
			'tables of another prefix than binding and plan' => [ [ 'prefix' => '_wp_' ] + $owner, [ 'prefix' => '_wp_' ] + $plan ],
			// Versions 1 and 2 are the plans' readings (ExchangePlan::VERSION, CreateStatement::READINGS).
			'a version of the plan that no build saves' => [ $owner, [ 'version' => 3 ] + $plan ],
			'a table of another prefix'                 => [ $owner, $pair( 2, [ 'name' => 'xy_usermeta' ] ) ],
			'a table name of another form'              => [ $owner, $pair( 2, [ 'name' => 'wp_user-meta' ] ) ],
			'a table twice'                             => [ $owner, $pair( 2, [ 'name' => 'wp_users' ] ) ],
			'a state table that was not there before'   => [
				$owner,
				$pair(
					0,
					[
						'before'        => null,
						'before_schema' => null,
					]
				),
			],
			'one table fewer, the state table usermeta' => [ [ 'count' => 2 ] + $owner, [ 'pairs' => array_slice( $plan['pairs'], 0, 2 ) ] + $plan ],
			'an identity of another form'               => [ $owner, $pair( 1, [ 'after' => 'x' ] ) ],
			'an identity twice'                         => [ $owner, $pair( 1, [ 'after' => $plan['pairs'][0]['before'] ] ) ],
			'a schema digest of another form'           => [ $owner, $pair( 0, [ 'after_schema' => 'b' ] ) ],
			'a witness of another form'                 => [ $owner, [ 'witness' => '0' ] + $plan ],
			'tables that are not a list'                => [ $owner, [ 'pairs' => array_combine( array_column( $plan['pairs'], 'name' ), $plan['pairs'] ) ] + $plan ],
		] as $case => [ $binding, $saved ] ) {
			$damaged       = clone $job;
			$damaged->data = [
				'database_owner' => $binding,
				'exchange_plan'  => $saved,
			] + $job->data;
			$this->jobs->save( $damaged );
			self::assertFalse( DatabaseGeneration::readable( $damaged ), $case );
			// Before, it was readable as another server's binding and listed: its review listed
			// the names of the binding's tables, and the discard forgot a binding whose tables
			// the plan names otherwise.
			self::assertSame( [], $changes->foreign_bindings()['jobs'], $case );
			self::refused( 'database_binding_unreadable', fn () => $changes->discard_review( $job->id, 7 ) );
			self::refused( 'database_binding_unreadable', fn () => $changes->discard( $job->id, 7, 'rest', $review['digest'] ) );
			self::assertSame( $damaged->data, $this->jobs->get( $job->id )?->data, $case . ': nothing was forgotten.' );
			// On its own server it is refused before the server is asked, and a backup of all
			// tables excludes none of its tables. Before, the plan's check refused it there with a
			// FormatException, which ended every such backup.
			self::refused( 'database_binding_unreadable', static fn () => DatabaseGeneration::load( $home, $damaged ) );
			self::assertSame( [], DatabaseGeneration::exclusions( $home, $damaged ), $case );
		}
		$this->jobs->save( $job );
		self::assertSame( $review, $changes->discard_review( $job->id, 7 ) );
	}

	public function test_an_interrupted_import_whose_cleanup_cannot_go_on_from_its_record_holds_no_other_job_and_says_how_to_end_it(): void {
		$token   = str_repeat( 'c', 32 );
		$number  = 2;
		$names   = '_bfr_r_' . $token . '_p, _bfr_r_' . $token . '_a, _bfr_r_' . $token . '_u, _bfr_r_' . $token . '_t0, _bfr_r_' . $token . '_b0';
		$tokened = 'by their names: Their names begin with _bfr_r_' . $token . '_ or bfr_r_' . $token . '_.';
		$generic = 'by their names: Their names begin with _bfr_r_ or bfr_r_ and the token of this restore, 32 characters, which its record no longer gives: leave alone the tables of every token that another stored job names';
		foreach ( [
			'a cursor past the count'                  => [ 'database_cleanup_unreadable', [], [ 'database_cleanup' => 4 ], $names ],
			'a cursor that is not a number'            => [ 'database_cleanup_unreadable', [], [ 'database_cleanup' => 'unreadable' ], $names ],
			'a cursor that is a number in a string'    => [ 'database_cleanup_unreadable', [], [ 'database_cleanup' => '1' ], $names ],
			'a cursor before the first table'          => [ 'database_cleanup_unreadable', [], [ 'database_cleanup' => -1 ], $names ],
			'a generation that no exchange has'        => [ 'database_cleanup_unreadable', [], [ 'database_cleanup_generation' => 'swapped' ], $names ],
			'a database name of another form'          => [ 'database_binding_unreadable', [ 'database' => 'site/' ], [], $tokened ],
			'another version of the binding'           => [ 'database_binding_unreadable', [ 'version' => 2 ], [], $tokened ],
			'another server, a plan of another prefix' => [ 'database_binding_unreadable', [ 'uuid' => self::OTHER ], [ 'exchange_plan' => self::plan( 'xy_' ) ], $tokened ],
			// Its tables cannot be named by the token: the warning says how to find them all the same.
			'a token of another form'                  => [ 'database_binding_unreadable', [ 'token' => 'not-a-token-' . $token ], [], $generic ],
		] as $case => [ $code, $binding, $data, $named ] ) {
			$id  = sprintf( '20260101T0000%02dZ-aaaaaa', $number++ );
			$job = $this->owner( $id, [ 'database_owner' => $binding + array_replace( self::binding( $token ), [ 'count' => 3 ] ) ] + $data );
			// Until the heartbeat has looked at it, it holds every new job, as an interrupted import does.
			self::refused( 'database_exchange_cleanup', fn () => $this->jobs->create( JobType::Backup, 'schedule', $this->clock->seconds ) );
			// Its record says what is the case already, before the heartbeat has marked it.
			self::refused( $code, fn () => $this->changes( $this->server() )->discard_review( $id, 7 ) );
			// The heartbeat cannot clean it up, as often as it tries, and says so once. Before, each
			// expiry was refused, the record held every new job for good, and its warning sent the
			// administrator to the database connection.
			for ( $expiry = 0; $expiry < 3; ++$expiry ) {
				self::assertTrue( $this->changes( $this->server() )->expire( false, microtime( true ) + 5 ), $case );
			}
			$saved = $this->jobs->get( $id );
			self::assertNotNull( $saved );
			self::assertSame( $job->data['database_owner'], $saved->data['database_owner'] ?? null, $case . ': nothing is forgotten.' );
			self::assertSame( $this->clock->seconds, $saved->data['database_unreadable'] ?? null, $case );
			self::assertArrayNotHasKey( 'database_cleanup_pending', $saved->result, $case );
			self::assertCount( 1, $saved->warnings, $case );
			self::assertSame( 1, $saved->warnings_kept, $case );
			self::assertStringContainsString( 'Backups and other jobs go on; no other database restore can start, and the plugin cannot be deleted', $saved->warnings[0], $case );
			// The way that drops nothing first, then the one by hand, for tables that were verified.
			self::assertStringContainsString( "If you have an unchanged copy of this job's document, job.json in its folder under jobs/ in the private working directory, put it back: the heartbeat then goes on removing the tables itself and drops nothing that it cannot prove.", $saved->warnings[0], $case );
			self::assertStringContainsString( "once a database administrator has dropped by hand only the tables that they have verified to be this restore's, move this job's folder, which has its ID as its name, out of jobs/ and keep that copy.", $saved->warnings[0], $case );
			// The ownership comment tells an import's tables apart, but the earlier tables that an
			// exchange kept carry the site's own: until 2026-11-29 the warning said to find the
			// tables by their names and their comment.
			self::assertStringContainsString( "Those whose names end in _b and a number are the site's earlier tables that an applied exchange kept for its undo, with the site's own comments", $saved->warnings[0], $case );
			self::assertStringNotContainsString( 'and their comment', $saved->warnings[0], $case );
			self::assertStringNotContainsString( 'database connection', $saved->warnings[0], $case );
			// Where the binding can be read, the warning names every table that it can own;
			// otherwise how to find them, by its token where it has one of its form.
			self::assertStringContainsString( $named, $saved->warnings[0], $case );
			self::assertStringNotContainsString( 'not-a-token', $saved->warnings[0], $case );
			self::assertSame( [ $code ], array_column( array_column( $this->jobs->log( $saved )->read(), 'context' ), 'code' ), $case );
			// Every other job starts now; a new database apply waits (DatabaseExchangeTest).
			$backup = $this->jobs->create( JobType::Backup, 'schedule', $this->clock->seconds );
			self::assertSame( JobState::Queued, $backup->state, $case );
			TempDir::remove( $this->jobs->directory( $backup ) );
			// The review of its discard says what is the case. Before, a cursor past the count
			// was called the connected database's, which the heartbeat would clean up.
			self::refused( $code, fn () => $this->changes( $this->server() )->discard_review( $id, 7 ) );
			// Uninstall refuses with the job and the code, which its text names.
			try {
				$this->changes( $this->server() )->expire( true, microtime( true ) + 5 );
				self::fail( 'Uninstall forgot a binding whose tables it cannot remove: ' . $case );
			} catch ( JobConflict $refused ) {
				self::assertSame(
					[
						'job'  => $id,
						'code' => $code,
					],
					$refused->context(),
					$case
				);
			}
			self::assertSame( $job->data['database_owner'], $this->jobs->get( $id )?->data['database_owner'] ?? null, $case );
			TempDir::remove( $this->jobs->directory( $job ) );
		}
	}

	public function test_a_cleanup_that_cannot_go_on_from_its_record_is_no_longer_pending_also_where_it_was_marked_before(): void {
		$token = str_repeat( 'c', 32 );
		// An earlier heartbeat deferred both for a database failure. One record cannot be read now;
		// the other was marked as one that cannot be read before, and is deferred still.
		$fresh  = $this->owner(
			'20260101T000002Z-bbbbbb',
			[
				'database_owner'   => self::binding( $token ),
				'database_cleanup' => 5,
			]
		);
		$marked = $this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_owner'      => self::binding( str_repeat( 'd', 32 ) ),
				'database_cleanup'    => 5,
				'database_unreadable' => $this->clock->seconds - 600,
			]
		);
		foreach ( [ $fresh, $marked ] as $job ) {
			$job->result['database_cleanup_pending'] = true;
			$this->jobs->save( $job );
		}
		self::assertTrue( $this->changes( $this->server() )->expire( false, microtime( true ) + 5 ) );
		foreach ( [ $fresh, $marked ] as $job ) {
			$saved = $this->jobs->get( $job->id );
			self::assertNotNull( $saved );
			// Before, both kept saying that their cleanup was pending.
			self::assertArrayNotHasKey( 'database_cleanup_pending', $saved->result, $job->id );
			self::assertIsInt( $saved->data['database_unreadable'] ?? null, $job->id );
		}
		self::assertCount( 1, $this->jobs->get( $fresh->id )?->warnings ?? [] );
		self::assertSame( [], $this->jobs->get( $marked->id )?->warnings, 'A record that was marked before is not warned about again.' );
		self::assertSame( $this->clock->seconds - 600, $this->jobs->get( $marked->id )?->data['database_unreadable'] ?? null );
	}

	public function test_the_warning_of_a_cleanup_that_cannot_go_on_says_how_to_find_the_tables_where_the_connection_does_not_open_again(): void {
		$token = str_repeat( 'c', 32 );
		$job   = $this->owner(
			'20260101T000001Z-aaaaaa',
			[
				'database_owner'   => self::binding( $token ),
				'database_cleanup' => 5,
			]
		);
		// The cleanup has the connection, and it does not open again for the names of the warning.
		$opened  = 0;
		$server  = $this->server();
		$changes = $this->changes_through(
			static function () use ( &$opened, $server ): Connection {
				if ( ++$opened > 1 ) {
					throw new DatabaseFailed( 'Lost connection to the server.', [ 'code' => 2013 ] );
				}
				return $server;
			}
		);
		self::assertTrue( $changes->expire( false, microtime( true ) + 5 ) );
		$saved = $this->jobs->get( $job->id );
		self::assertNotNull( $saved );
		self::assertSame( 2, $opened );
		self::assertIsInt( $saved->data['database_unreadable'] ?? null );
		self::assertStringContainsString( 'Their names begin with _bfr_r_' . $token . '_ or bfr_r_' . $token . '_.', $saved->warnings[0] ?? '' );
	}

	public function test_a_binding_whose_saved_database_name_the_plugin_cannot_have_saved_is_never_foreign(): void {
		$number = 2;
		foreach ( [
			'a slash after the name'     => 'site/',
			'a space after the name'     => 'site ',
			'a line break after it'      => "site\n",
			'a hyphen'                   => 'my-site',
			'a dot'                      => 'site.db',
			'a letter that is not ASCII' => "s\u{00EF}te",
			'65 characters'              => str_repeat( 's', 65 ),
		] as $case => $database ) {
			foreach ( [
				'without a plan'                    => [],
				'with a plan that names it as well' => [ 'exchange_plan' => self::plan( 'wp_', $database, self::UUID ) ],
			] as $planned => $plan ) {
				$job = $this->owner( sprintf( '20260101T0000%02dZ-aaaaaa', $number++ ), [ 'database_owner' => array_replace( self::binding( str_repeat( 'c', 32 ), self::UUID, $database ), [ 'count' => 3 ] ) ] + $plan );
				// The server and the database that made it are connected. A review only takes a
				// database whose name has the form of the plan's (dictionary_names), so the apply
				// never saves another. Before, place() found the two names unequal and called the
				// binding another database's: its discard was offered for the tables here.
				foreach ( [ 'site', $database ] as $connected ) {
					self::assertSame( 'unknown', DatabaseGeneration::place( ( new SwapCatalog( $this->server( self::UUID, $connected ) ) )->facts(), $job ), $case . ', ' . $planned );
				}
				self::assertFalse( DatabaseGeneration::readable( $job ), $case . ', ' . $planned );
				self::refused( 'database_binding_unreadable', fn () => $this->changes( $this->server() )->discard_review( $job->id, 7 ) );
				self::refused( 'database_binding_unreadable', fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'rest', str_repeat( 'd', 64 ) ) );
				self::assertSame( [], $this->changes( $this->server() )->foreign_bindings()['jobs'], $case . ', ' . $planned );
				self::refused( 'database_binding_unreadable', fn () => DatabaseGeneration::load( $this->server(), $job ) );
				self::assertArrayHasKey( 'database_owner', $this->jobs->get( $job->id )?->data ?? [], $case . ', ' . $planned );
				TempDir::remove( $this->jobs->directory( $job ) );
			}
		}
		// The longest name of that form is a name.
		$long = $this->owner( '20260101T000099Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( 'c', 32 ), self::UUID, str_repeat( 's', 64 ) ) ] );
		self::assertTrue( DatabaseGeneration::readable( $long ) );
		self::assertSame( [ $long->id ], array_column( $this->changes( $this->server() )->foreign_bindings()['jobs'], 'job' ) );
	}

	public function test_a_binding_record_of_another_kind_cannot_be_read_and_one_at_its_bounds_can(): void {
		$number = 2;
		foreach ( [
			'a job of another type'      => [ JobType::DatabaseUndo, [] ],
			'a prefix of another form'   => [ JobType::DatabaseApply, [ 'prefix' => 'wp-' ] ],
			'a fingerprint not a string' => [ JobType::DatabaseApply, [ 'fingerprint' => 5 ] ],
			'a token not a string'       => [ JobType::DatabaseApply, [ 'token' => 5 ] ],
			'a count not an integer'     => [ JobType::DatabaseApply, [ 'count' => '2' ] ],
			'no table'                   => [ JobType::DatabaseApply, [ 'count' => 0 ] ],
			'more tables than an import' => [ JobType::DatabaseApply, [ 'count' => SwapCatalog::MAX_TABLES + 1 ] ],
			'as many as an import takes' => [ JobType::DatabaseApply, [ 'count' => SwapCatalog::MAX_TABLES ] ],
			'one table'                  => [ JobType::DatabaseApply, [ 'count' => 1 ] ],
		] as $case => [ $type, $change ] ) {
			$job        = new Job( sprintf( '20260101T00000%dZ-aaaaaa', $number++ ), $type, 'manual', $this->clock->seconds );
			$job->state = JobState::Failed;
			$job->data  = [ 'database_owner' => $change + self::binding( str_repeat( 'c', 32 ), self::OTHER ) ];
			$readable   = in_array( $case, [ 'as many as an import takes', 'one table' ], true );
			self::assertSame( $readable, DatabaseGeneration::readable( $job ), $case );
			if ( $readable ) {
				// It names its tables, of every ordinal, as any other record of another server.
				self::assertSame( 'foreign', DatabaseGeneration::place( ( new SwapCatalog( $this->server() ) )->facts(), $job ) );
				self::assertCount( 3 + 2 * $job->data['database_owner']['count'], DatabaseGeneration::names( $this->server(), $job )['tables'] );
			}
		}
	}

	public function test_a_binding_whose_fingerprint_or_prefix_changed_after_the_review_of_its_discard_is_not_discarded(): void {
		$job    = $this->moved( '20260101T000001Z-aaaaaa' );
		$review = $this->changes( $this->server() )->discard_review( $job->id, 7 );
		foreach ( [
			'another fingerprint'                  => [ 'fingerprint' => str_repeat( 'e', 64 ) ],
			'a prefix of the same first character' => [ 'prefix' => 'xy_' ],
		] as $case => $change ) {
			$changed                         = clone $job;
			$changed->data['database_owner'] = $change + $job->data['database_owner'];
			$this->jobs->save( $changed );
			$again = $this->changes( $this->server() )->discard_review( $job->id, 7 );
			// The review shows the same facts: the fingerprint names no table, and the prefix names
			// the same ones. Before, the digest stayed the same as well, and the discard of the
			// earlier review forgot a binding that had changed since.
			self::assertSame( self::shown( $review ), self::shown( $again ), $case );
			self::assertNotSame( $review['digest'], $again['digest'], $case );
			self::refused( 'database_discard_changed', fn () => $this->changes( $this->server() )->discard( $job->id, 7, 'rest', $review['digest'] ) );
			self::assertSame( $changed->data, $this->jobs->get( $job->id )?->data, $case . ': nothing was forgotten.' );
		}
		$this->jobs->save( $job );
		self::assertSame( $review['digest'], $this->changes( $this->server() )->discard_review( $job->id, 7 )['digest'] );
	}

	public function test_a_database_failure_of_a_discard_whose_log_is_full_is_recorded_nowhere_but_in_its_answer(): void {
		$job = $this->stranded();
		// The log has reached its size limit: it says so in its last line and takes nothing more.
		$log = $this->jobs->directory( $job ) . '/events.log';
		file_put_contents( $log, str_repeat( '{"level":"info","message":"x"}' . "\n", intdiv( EventLog::MAX_BYTES, 31 ) ) );
		$this->jobs->log( $job )->write( 'info', str_repeat( 'y', 64 ) );
		$full = (string) file_get_contents( $log );
		self::assertStringEndsWith( '{"level":"warning","message":"The log reached its size limit; later entries are dropped."}' . "\n", $full );
		foreach ( [ fn () => $this->changes( $this->lost( new \ArrayObject() ) )->discard_review( $job->id, 7 ), fn () => $this->changes( $this->lost( new \ArrayObject() ) )->discard( $job->id, 7, 'rest', str_repeat( 'd', 64 ) ) ] as $work ) {
			try {
				$work();
				self::fail( 'A review was made without the server.' );
			} catch ( DatabaseFailed $failed ) {
				// The answer names the failure and carries what the database raised, which WP-CLI
				// prints; the log and the job hold nothing of it.
				self::assertSame( 'database_discard_failed', $failed->context()['code'] ?? null );
				self::assertSame( [ 'Lost connection to the server.', 2013 ], [ $failed->getPrevious()?->getMessage(), $failed->getPrevious() instanceof DatabaseFailed ? $failed->getPrevious()->context()['code'] ?? null : null ] );
			}
			self::assertSame( $full, file_get_contents( $log ) );
			self::assertSame( $job->data, $this->jobs->get( $job->id )?->data, 'Nothing was discarded or recorded in the job.' );
		}
	}

	public function test_a_window_whose_start_is_too_late_for_its_hours_to_fit_after_it_is_recorded_with_no_end(): void {
		// Times that only a change outside the plugin leaves, so late that the 24 hours of a
		// window no longer fit into an integer after them. Before, the end was a float in the
		// job document, which every later reading refused to take as a time: the window could
		// neither be offered nor expire.
		$late  = PHP_INT_MAX - 60;
		$owner = $this->owner( '20260101T000001Z-aaaaaa', [ 'database_owner' => self::binding( str_repeat( 'c', 32 ) ) ], JobState::Succeeded );
		// The exchange's own record of its outcome, from the time that it saved before its RENAME.
		$owner->data['database_swapping_at'] = $late;
		DatabaseGeneration::record( $owner, $owner, 'applied' );
		self::assertSame( [ PHP_INT_MAX, PHP_INT_MAX ], [ $owner->data['retained_until'], $owner->result['retained_until'] ] );
		// The heartbeat's record of an undo that committed although its request lost the reply.
		$undo        = new Job( '20260101T000002Z-bbbbbb', JobType::DatabaseUndo, 'manual', $this->clock->seconds );
		$undo->state = JobState::Failed;
		$this->jobs->save( $undo );
		$owner->data['database_undo_attempt'] = [
			'job' => $undo->id,
			'at'  => $late,
		];
		$this->jobs->save( $owner );
		$undone = new \ReflectionMethod( DatabaseGeneration::class, 'undone' );
		$undone->invoke( null, $this->jobs, $owner );
		self::assertSame( [ 'undone', PHP_INT_MAX ], [ $this->jobs->get( $owner->id )?->data['database_generation'] ?? null, $this->jobs->get( $owner->id )?->data['retained_until'] ?? null ] );
		self::assertSame( [ 'undone', PHP_INT_MAX ], [ $this->jobs->get( $undo->id )?->result['database_generation'] ?? null, $this->jobs->get( $undo->id )?->result['retained_until'] ?? null ] );
	}

	public function test_the_review_and_the_discard_ask_the_server_who_it_is_once(): void {
		$job      = $this->stranded();
		$expected = $this->changes( $this->server() )->discard_review( $job->id, 7 );
		// A connection that answers who it is once, then refuses a statement or names no database.
		foreach ( [
			'a refused statement' => static fn ( string $sql ): array => throw new DatabaseFailed( 'The database refused a restore statement.', [ 'code' => 1142 ] ),
			'no current database' => static fn ( string $sql ): array => str_starts_with( $sql, 'SELECT DATABASE() AS db' ) ? [
				[
					'db'        => '',
					'version'   => '8.4.11',
					'read_only' => '0',
					'name_case' => '0',
				],
			] : [ [ 'Value' => self::UUID ] ],
		] as $case => $then ) {
			$server = new class( $this->server(), $then ) implements Connection {
				public int $asked = 0;

				public function __construct( private Connection $inner, private \Closure $then ) {}

				public function rows( string $sql ): array {
					return ++$this->asked > 2 ? ( $this->then )( $sql ) : $this->inner->rows( $sql );
				}

				public function execute( string $sql ): int {
					return $this->inner->execute( $sql );
				}
			};
			// Before, the review read the identity for itself and the generation read it again: the
			// refused statement ended the review with database_discard_failed, and a second answer
			// without a database with database_binding_unreadable, as if the record were damaged.
			$review = $this->changes( $server )->discard_review( $job->id, 7 );
			self::assertSame( $expected, $review, $case );
			self::assertSame( 2, $server->asked, $case . ': one reading of the identity, two statements.' );
			$server->asked = 0;
			$discarded     = $this->changes( $server )->discard( $job->id, 7, 'rest', $review['digest'] );
			self::assertSame( $review['tables'], $discarded['tables'], $case );
			self::assertSame( 2, $server->asked, $case );
			self::assertSame( [ 'warning' ], array_column( $this->jobs->log( $job )->read(), 'level' ), $case . ': nothing failed.' );
			TempDir::remove( $this->jobs->directory( $job ) );
			$job = $this->stranded();
		}
	}
}
