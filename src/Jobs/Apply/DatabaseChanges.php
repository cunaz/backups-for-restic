<?php
/**
 * Confirmed database apply and undo jobs.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Jobs\Apply;

use BackupsForRestic\Crypto\RandomSource;
use BackupsForRestic\Database\Dump\SqlFormatter;
use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\Continuity;
use BackupsForRestic\Database\Restore\ExchangePlan;
use BackupsForRestic\Database\Restore\Session;
use BackupsForRestic\Database\Restore\SessionDrain;
use BackupsForRestic\Database\Restore\SwapCatalog;
use BackupsForRestic\Database\Restore\TableExchange;
use BackupsForRestic\Database\Restore\TableImporter;
use BackupsForRestic\Database\Restore\WordPressState;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\ClosureStep;
use BackupsForRestic\Jobs\EventLog;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Jobs\Restore\StagedDatabase;
use BackupsForRestic\Jobs\Step;
use BackupsForRestic\Jobs\StepProvider;
use BackupsForRestic\Restore\FileMaintenance;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Support\Clock;
use BackupsForRestic\Support\Decoded;
use BackupsForRestic\Support\GoQuote;

defined( 'ABSPATH' ) || exit;

/**
 * Each transition from a harmless import into a live operation binds durable filesystem
 * state first. The MySQL witness records the outcome even if the request is then killed.
 *
 * @phpstan-import-type Preview from DatabaseReview
 * @phpstan-import-type Facts from SwapCatalog
 * @phpstan-type Binding array{job:string,database:string,server:string,tables:list<string>}
 * @phpstan-type Forgotten array{job:string,database:string,server:string,tables:list<string>,until:int}
 * @phpstan-type Discarded array{job:string,restore:string,at:int,via:string,database:string,server:string,tables:list<string>,until:int}
 * @phpstan-type Foreign array{job:string,restore:string,generation:'applied'|'undone'|null,retained_until:int|null}
 * @phpstan-type Left array{job:string,restore:string,database:string,server:string,tables:list<string>,digest:string}
 * @phpstan-type DiscardReview array{job:string,restore:string,database:string,server:string,connected:array{database:string,server:string},tables:list<string>,generation:'applied'|'undone'|null,retained_until:int|null,undo_until:int|null,kept:list<string>,digest:string,applicable:true}
 */
final readonly class DatabaseChanges implements StepProvider {

	/**
	 * What a discard of a binding leaves as it is: the database that the site uses now, whose
	 * tables it does not touch; the private tables wherever they are, of which it drops none; and
	 * the job of the database restore with its log, which record the discard.
	 */
	public const array DISCARD_KEPT = [ 'live_database', 'private_tables', 'job_record' ];

	/** Codes of a refused review or discard of a binding, or of the end of its listing, which say what is the case. */
	public const array DISCARD_REFUSALS = [ 'database_binding_missing', 'database_binding_discarded', 'database_binding_verified', 'database_binding_unverified', 'database_binding_busy', 'database_discard_changed', 'database_discarded_missing', 'database_left_missing', 'database_left_changed', 'job_unreadable', 'job_inaccessible' ];

	/**
	 * Codes of a review or discard of a binding that failed, which say what failed: any other
	 * failure is unexpected, and nothing records it.
	 */
	public const array DISCARD_FAILURES = [ 'database_binding_unreadable', 'database_cleanup_unreadable', 'database_discard_failed', 'database_discard_storage' ];

	/**
	 * Version of what the review of a discard shows and of what its digest covers besides
	 * (DatabaseReview::digest()). Version 2 (2026-11-28) covers the binding's saved table prefix
	 * and fingerprint as well, which the review does not show in full; a review of version 1 is
	 * no longer confirmed (database_discard_changed) and has to be opened again.
	 */
	private const int DISCARD_VERSION = 2;

	/**
	 * Version of what the digest of an entry of the tables that a cleanup left covers
	 * (DatabaseReview::digest()): the job, the database and the server that held them, and their
	 * names. The mark names it (left_done()), so that it covers what the list showed.
	 */
	private const int LEFT_VERSION = 1;

	/**
	 * Seconds after its last renewal at which the marker of an exchange no longer holds the site
	 * in maintenance, nor admits a request (FileMaintenanceGate::stamp()). The tick that enters
	 * maintenance renews it, and the admitted request renews it when it begins and about once a
	 * second while it waits for the requests from before maintenance (SessionDrain::wait()), so
	 * that only the arrival of that request has to fit in it. Each renewal is one step with a look
	 * at the marker, which answers that it held only where the renewal came within the window
	 * of the last (FileMaintenance::renews()); the same step comes before the wait accepts a
	 * quiet interval and under the write barrier right before the RENAME. An admitted request held
	 * up for longer than the window, whose marker lapsed meanwhile, ends its attempt at the first
	 * of them without an exchange (database_exchange_lapsed), and the job tries again.
	 * The plugin brings that request at once (DRIVERS); a minute leaves room for a host whose few
	 * PHP workers are still busy with the requests before it. Where it never comes, the site
	 * leaves maintenance a minute after the entry, and the next tick of the job ends it with
	 * database_exchange_unadmitted.
	 */
	public const int WINDOW = 60;

	/**
	 * The requests that the plugin starts at once in the maintenance of an exchange, which run
	 * it there (ExchangeSite::$driver): the next tick of the admin page with the job's control
	 * token, the plugin's WP-CLI command run again at a terminal, and the WP-Cron request that the
	 * site sends to itself where it requests itself. The entry sends that request whatever its
	 * driver (ExchangeSite::$chain), so that one is on its way also when the page is closed in
	 * that second or the command is not run again.
	 */
	public const array DRIVERS = [ 'page', 'command', 'loopback' ];

	/**
	 * Seconds that a database apply or undo waits before its exchange, with the site up, for a
	 * request that can start the one that runs it: the Restores tab in the browser that confirmed
	 * it, or the plugin's WP-CLI command at a terminal, where the site does not request itself.
	 * After them the job ends with database_exchange_unadmitted at its next tick, whatever driver
	 * that tick has (end_of_wait()): no live table was changed, and the site is up, also where an
	 * entry whose request could not be sent held it in maintenance for a moment.
	 */
	public const int WAIT = 900;

	/**
	 * Errors after which a session is gone and its last statement's outcome unknown: the
	 * client's lost connection, and the server closing it for a packet that is too large.
	 */
	private const array LOST = [ 1153, 2006, 2013, 2055 ];

	/**
	 * Checked source and live review builder.
	 *
	 * @var DatabaseReview
	 */
	private DatabaseReview $reviews;

	/**
	 * Jobs whose database session was lost in this request, by job ID. Their cleanup waits
	 * for a later tick, which works on a new session.
	 *
	 * @var \ArrayObject<string,true>
	 */
	private \ArrayObject $interrupted;

	/**
	 * Builds a worker on the checked target and directory-local stores.
	 *
	 * @param JobStore                   $jobs Directory-local jobs.
	 * @param Staging                    $staging Retained restore source.
	 * @param Clock                      $clock Current time.
	 * @param RandomSource               $random Private namespace allocation.
	 * @param int                        $hours Staging TTL.
	 * @param string                     $prefix Current site prefix.
	 * @param \Closure():Connection      $connection Non-reconnecting SQL handle.
	 * @param \Closure(int):list<string> $policy Current site, cache and initiating user eligibility.
	 * @param FileMaintenance            $maintenance Scoped WordPress maintenance marker.
	 * @param \Closure():void            $refresh Clear WordPress caches and roles and reschedule heartbeat.
	 * @param ExchangeSite               $site This plugin's path, the capabilities a restore needs and the plugin file check.
	 * @param SessionDrain               $drain Wait for requests from before maintenance.
	 */
	public function __construct(
		private JobStore $jobs,
		private Staging $staging,
		private Clock $clock,
		private RandomSource $random,
		private int $hours,
		private string $prefix,
		private \Closure $connection,
		private \Closure $policy,
		private FileMaintenance $maintenance,
		private \Closure $refresh,
		private ExchangeSite $site,
		private SessionDrain $drain = new SessionDrain()
	) {
		/**
		 * No session was lost yet in this request.
		 *
		 * @var \ArrayObject<string,true> $interrupted
		 */
		$interrupted       = new \ArrayObject();
		$this->reviews     = new DatabaseReview( $jobs, $staging, $hours, $prefix, $site );
		$this->interrupted = $interrupted;
	}

	/**
	 * Previews an unexpired, completed database rehearsal for one administrator.
	 *
	 * @param string $restore Restore job ID.
	 * @param int    $user Confirming user.
	 * @return Preview Review.
	 * @throws DatabaseFailed With the code database_binding_unasked if the server cannot be asked about a finished binding.
	 */
	public function preview( string $restore, int $user ): array {
		$connection = ( $this->connection )();
		return $this->reviews->read( $connection, $restore, $user, $this->blockers( $connection, $user ), false )['preview'];
	}

	/**
	 * Site blockers of a new database apply, from what the connected server says now about each
	 * finished binding, whatever an earlier request recorded of it (`database_foreign`), so that
	 * the block agrees with the list of bindings to discard and with the review of a discard:
	 * one of another server or database waits for the administrator's decision
	 * (`database_exchange_foreign`); one that a server without a readable UUID cannot place
	 * waits too (`database_binding_unverified`); an interrupted import on this server waits for
	 * the heartbeat to remove its tables (`database_exchange_cleanup`); and one whose record
	 * cannot be read, which no decision of the plugin can settle, waits for that record
	 * (`database_binding_unreadable`). One identity serves every binding, asked only where
	 * there is one. A server that cannot be asked who it is ends the review with a refusal of
	 * its own (`database_binding_unasked`): the tables may be on it, so nothing may start, and
	 * the review has no job whose log could name the database error.
	 *
	 * @param Connection $connection Current SQL session.
	 * @param int        $user Confirming user.
	 * @return list<string> Blocker codes.
	 * @throws DatabaseFailed With the code database_binding_unasked if the connected server cannot be identified.
	 */
	private function blockers( Connection $connection, int $user ): array {
		$blockers = ( $this->policy )( $user );
		$owners   = [];
		foreach ( $this->jobs->database_owners() as $owner ) {
			if ( $owner->state->is_terminal() ) {
				$owners[] = $owner;
			}
		}
		if ( [] === $owners ) {
			return array_values( array_unique( $blockers ) );
		}
		try {
			$facts = ( new SwapCatalog( $connection ) )->facts();
		} catch ( DatabaseFailed $error ) {
			DatabaseFailed::raise( 'The database server could not be asked whether it holds the private tables of a finished database restore.', [ 'code' => 'database_binding_unasked' ], $error );
		}
		foreach ( $owners as $owner ) {
			if ( ! DatabaseGeneration::readable( $owner ) ) {
				$blockers[] = 'database_binding_unreadable';
				continue;
			}
			$place = DatabaseGeneration::place( $facts, $owner );
			if ( 'foreign' === $place ) {
				$blockers[] = 'database_exchange_foreign';
			} elseif ( 'unknown' === $place ) {
				// The record names a server; this one does not say whether it is that one.
				$blockers[] = 'database_binding_unverified';
			} elseif ( ! DatabaseGeneration::cleanable( $owner ) || isset( $owner->data['database_unreadable'] ) ) {
				// Its cleanup cannot go on from its record (DatabaseGeneration::clean()).
				$blockers[] = 'database_cleanup_unreadable';
			} elseif ( ! isset( $owner->data['retained_until'] ) ) {
				$blockers[] = 'database_exchange_cleanup';
			}
		}
		return array_values( array_unique( $blockers ) );
	}

	/**
	 * Queues only the exact user-bound review. Retention cannot remove staging between
	 * the successful check and the durable job pin.
	 *
	 * @param string $restore Rehearsal ID.
	 * @param int    $user Confirming WordPress user.
	 * @param string $digest Confirmed digest.
	 * @param string $grant SHA-256 of the control token that maintenance admits to this job's routes, empty for none.
	 * @return Job Queued job.
	 */
	public function start_apply( string $restore, int $user, string $digest, string $grant = '' ): Job {
		return $this->staging->guard(
			function () use ( $restore, $user, $digest, $grant ): Job {
				self::confirmed( $this->preview( $restore, $user ), $digest );
				return $this->jobs->create(
					JobType::DatabaseApply,
					'manual',
					$this->clock->now()[0],
					[
						'restore'           => $restore,
						'user'              => $user,
						'digest'            => $digest,
						'maintenance_grant' => $grant,
						'database_since'    => microtime( true ),
					]
				);
			}
		);
	}

	/**
	 * Lists valid undo windows without visiting SQL or staging on ordinary admin polls.
	 *
	 * @return list<array{job:string,restore:string,expires:int}> Candidates checked again on review.
	 */
	public function undoable(): array {
		$rows = [];
		$now  = $this->clock->now()[0];
		foreach ( $this->jobs->database_owners() as $job ) {
			if ( $this->eligible( $job, $now ) && is_int( $job->data['retained_until'] ) ) {
				$rows[] = [
					'job'     => $job->id,
					'restore' => self::field( $job, 'restore' ),
					'expires' => $job->data['retained_until'],
				];
			}
		}
		return $rows;
	}

	/**
	 * Validates the native generation and administrator again before reviewing an undo.
	 *
	 * @param string $apply Original apply job.
	 * @param int    $user Confirming administrator.
	 * @return Preview Current undo plan.
	 */
	public function preview_undo( string $apply, int $user ): array {
		return $this->undo_review( $this->original( $apply ), $user, false )['preview'];
	}

	/**
	 * Queues the reviewed undo under the same guard used for expiry.
	 *
	 * @param string $apply Original apply ID.
	 * @param int    $user Confirming administrator.
	 * @param string $digest Confirmed digest.
	 * @param string $grant SHA-256 of the control token that maintenance admits to this job's routes, empty for none.
	 * @return Job Queued undo.
	 */
	public function start_undo( string $apply, int $user, string $digest, string $grant = '' ): Job {
		return $this->staging->guard(
			function () use ( $apply, $user, $digest, $grant ): Job {
				$preview = $this->preview_undo( $apply, $user );
				self::confirmed( $preview, $digest );
				return $this->jobs->create(
					JobType::DatabaseUndo,
					'manual',
					$this->clock->now()[0],
					[
						'apply'             => $apply,
						'restore'           => $preview['restore'],
						'user'              => $user,
						'digest'            => $digest,
						'maintenance_grant' => $grant,
						'database_since'    => microtime( true ),
					]
				);
			}
		);
	}

	/**
	 * Whether a database apply or undo has put the site into maintenance for its exchange and
	 * waits for a request that WordPress boots in that maintenance, which this request is not:
	 * WP-CLI ends a run that cannot go on in its own process (CliCommand::run_until_idle()).
	 *
	 * @param Job $job Active job.
	 * @return bool Whether the job waits for another request.
	 */
	public function awaits_admission( Job $job ): bool {
		return in_array( $job->type, [ JobType::DatabaseApply, JobType::DatabaseUndo ], true ) && ! $job->state->is_terminal() && 'swapping_database' === $job->step && isset( $job->data['database_maintenance'] ) && ! ( $this->site->admitted )( $job->id );
	}

	/**
	 * The finished database applies whose binding the connected server positively disowns: what
	 * the Restores tab offers to discard. Each binding is asked about as its review asks
	 * (discard_review()). One whose server cannot be asked or identified now is listed if its job
	 * recorded that its tables were found on another server or in another database
	 * (`database_foreign`), and the list says that it may be incomplete. A binding whose record
	 * cannot be read is not listed: its review names that, and the heartbeat reports it on its
	 * job. Nothing is asked of the database beyond its identity, once for all of them.
	 *
	 * The discarded bindings whose tables are still listed (discarded_bindings()) come from the
	 * same reading of each job, which is made before the server is asked: a discard that another
	 * request records meanwhile leaves its binding in one of the two lists, never in neither. So
	 * do the tables that cleanups left (left_listed()).
	 *
	 * @return array{jobs:list<Foreign>,complete:bool,discarded:list<Discarded>,left:list<Left>} The bindings, whether every one could be asked about, the discarded ones, and the tables that cleanups left.
	 * @throws StorageFailed With the code database_discard_storage if the jobs could not be read.
	 */
	public function foreign_bindings(): array {
		$now       = $this->clock->now()[0];
		$owners    = [];
		$discarded = [];
		$left      = [];
		try {
			foreach ( $this->jobs->file_changes() as $job ) {
				$entry = self::listed( $job, $now );
				if ( null !== $entry ) {
					$discarded[] = $entry;
				}
				$kept = self::left_entry( $job );
				if ( null !== $kept ) {
					$left[] = $kept;
				}
				if ( JobType::DatabaseApply === $job->type && isset( $job->data['database_owner'] ) && $job->state->is_terminal() ) {
					$owners[] = $job;
				}
			}
		} catch ( StorageFailed $error ) {
			self::storage_failed( $error );
		}
		$listed   = [];
		$complete = true;
		if ( [] === $owners ) {
			return [
				'jobs'      => $listed,
				'complete'  => $complete,
				'discarded' => $discarded,
				'left'      => $left,
			];
		}
		try {
			// One identity of the server for every binding: the list is read on each load of the page.
			$facts = ( new SwapCatalog( ( $this->connection )() ) )->facts();
		} catch ( DatabaseFailed ) {
			$facts = null;
		}
		foreach ( $owners as $owner ) {
			if ( ! DatabaseGeneration::readable( $owner ) ) {
				// Its review refuses it as a record that cannot be read, whatever the server says.
				continue;
			}
			$foreign = null;
			if ( null !== $facts ) {
				$place   = DatabaseGeneration::place( $facts, $owner );
				$foreign = 'unknown' === $place ? null : 'foreign' === $place;
			}
			if ( null === $foreign ) {
				$complete = false;
				$foreign  = isset( $owner->data['database_foreign'] );
			}
			if ( $foreign ) {
				$listed[] = [
					'job'            => $owner->id,
					'restore'        => self::text( $owner, 'restore' ),
					'generation'     => self::generation( $owner ),
					'retained_until' => is_int( $owner->data['retained_until'] ?? null ) ? $owner->data['retained_until'] : null,
				];
			}
		}
		return [
			'jobs'      => $listed,
			'complete'  => $complete,
			'discarded' => $discarded,
			'left'      => $left,
		];
	}

	/**
	 * Reviews the discard of a binding whose private tables the connected server positively
	 * identifies as another server's or another database's (ADR 0043): the job, the database
	 * and the server UUID that the binding names, the database and server that the site uses
	 * now, the private table names to remove by hand where they are, whether the undo of that
	 * exchange ends with it, and what stays. Its digest covers all of it and the confirming user,
	 * built as the digest of an exchange's review (DatabaseReview::digest()); the discard names
	 * it (discard()). Nothing is asked of the database beyond its identity, and nothing is
	 * changed. The discard has no job of its own: a database failure is written to the log of
	 * the job that holds the binding, which the refusal points to.
	 *
	 * @param string $apply Owning database apply.
	 * @param int    $user Confirming WordPress user, 0 for WP-CLI without a selected user.
	 * @return DiscardReview Review.
	 * @throws JobConflict With the code database_binding_missing if no database apply with this ID holds a binding, job_unreadable or job_inaccessible (JobStore::refuse_unreadable()) if the job's document or that of any other stored job cannot be read, database_binding_discarded if its binding was discarded already, database_binding_busy while the job or an undo of it is queued or running, database_binding_verified if the connected database holds its tables, database_binding_unverified if the connected server does not say which server it is, and database_binding_unreadable if the record of the binding cannot be read.
	 * @throws DatabaseFailed With the code database_discard_failed if the database server could not be asked.
	 * @throws StorageFailed With the code database_discard_storage if the jobs in the private directory could not be read.
	 */
	public function discard_review( string $apply, int $user ): array {
		try {
			return $this->discard_facts( $apply, $user )[1];
		} catch ( StorageFailed $error ) {
			self::storage_failed( $error );
		}
	}

	/**
	 * Forgets a binding whose private tables are on another server or in another database,
	 * after the administrator confirmed the review of its discard by that review's digest.
	 * Under staging's guard, which keeps an undo of this binding from being queued at the same
	 * time, the review is made again; a binding that changed since, or a digest of another
	 * review, is refused. Nothing is dropped anywhere: the job records the decision, who
	 * confirmed it, the digest and the table names to remove by hand where they are. The caller
	 * holds the runner lock.
	 *
	 * @param string $apply Owning database apply.
	 * @param int    $user Confirming WordPress user, 0 from WP-CLI without a user.
	 * @param string $via Where it was confirmed: rest or wp-cli.
	 * @param string $digest Digest of the confirmed review (discard_review()).
	 * @return Forgotten The discarded binding, and until when the Restores tab and WP-CLI list its tables (JobStore::discard_listed_until()).
	 * @throws JobConflict With the codes of discard_review(), and database_discard_changed if the binding is no longer as the confirmed review showed it.
	 * @throws DatabaseFailed With the code database_discard_failed if the database server could not be asked.
	 * @throws StorageFailed With the code database_discard_storage if the jobs could not be read or the decision could not be recorded; the binding stays.
	 */
	public function discard( string $apply, int $user, string $via, string $digest ): array {
		try {
			return $this->staging->guard(
				function () use ( $apply, $user, $via, $digest ): array {
					[ $owner, $review ] = $this->discard_facts( $apply, $user );
					if ( ! hash_equals( $review['digest'], $digest ) ) {
						JobConflict::raise( 'The binding is no longer as the confirmed review showed it.', [ 'code' => 'database_discard_changed' ] );
					}
					$binding = [
						'job'      => $review['job'],
						'database' => $review['database'],
						'server'   => $review['server'],
						'tables'   => $review['tables'],
					];
					DatabaseGeneration::forget( $owner );
					$at = $this->clock->now()[0];
					// The confirmed digest goes with the decision: the log is written at best effort.
					$owner->data['database_discarded'] = [
						'at'     => $at,
						'user'   => $user,
						'via'    => $via,
						'digest' => $digest,
					] + $binding;
					// The names are what is left to do by hand: the limit of a job's warnings must not drop them.
					$owner->warn_kept( sprintf( 'The binding to %1$d private table names in the database %2$s on the server %3$s was discarded. Nothing was dropped. Remove by hand only those that exist there and that you can verify as this restore\'s copies: a table with one of these names may be another one, such as a copy of the site\'s data on a new server: %4$s', count( $binding['tables'] ), self::printable( $binding['database'] ), self::printable( $binding['server'] ), implode( ', ', $binding['tables'] ) ) );
					$this->jobs->save( $owner );
					$this->jobs->log( $owner )->write(
						'warning',
						'Database restore binding discarded.',
						[
							'user'   => $user,
							'via'    => $via,
							'digest' => $digest,
							'code'   => 'database_exchange_foreign',
						]
					);
					return $binding + [ 'until' => $at + JobStore::DISCARD_LISTED_DAYS * 86400 ];
				}
			);
		} catch ( StorageFailed $error ) {
			// The jobs, staging's lock or the job document: the document still holds the binding.
			self::storage_failed( $error );
		}
	}

	/**
	 * Refuses a review, a discard, the list of discarded bindings or the end of a listing for
	 * which the private directory could not be read or written: the jobs could not be listed or
	 * read, staging's lock could not be taken, or a decision could not be recorded. The text
	 * says what failed and where to see what is recorded, as it fits each of them.
	 *
	 * @param StorageFailed $error What failed.
	 * @throws StorageFailed Always, with the code database_discard_storage.
	 */
	private static function storage_failed( StorageFailed $error ): never {
		StorageFailed::raise( 'The jobs in the private directory could not be read or written.', [ 'code' => 'database_discard_storage' ], $error );
	}

	/**
	 * The discarded bindings whose private tables are still listed for removal by hand, newest
	 * first: for JobStore::DISCARD_LISTED_DAYS after each discard, unless the administrator
	 * marked them as taken care of (discarded_done()). The job history keeps their jobs until
	 * then, whatever else it prunes; the Restores tab and WP-CLI read them here.
	 *
	 * @return list<Discarded> The discarded bindings with their table names.
	 * @throws StorageFailed With the code database_discard_storage if the jobs could not be read.
	 */
	public function discarded_bindings(): array {
		$now    = $this->clock->now()[0];
		$listed = [];
		try {
			foreach ( $this->jobs->file_changes() as $job ) {
				$entry = self::listed( $job, $now );
				if ( null !== $entry ) {
					$listed[] = $entry;
				}
			}
		} catch ( StorageFailed $error ) {
			self::storage_failed( $error );
		}
		return $listed;
	}

	/**
	 * Ends the listing of the private tables of a discarded binding: the administrator says
	 * that they are taken care of. The job records who said so and when; after that the job
	 * history prunes the job as any other, with its record of the discard and its log. The
	 * caller holds the runner lock, so that the pruning, which runs under it, cannot remove the
	 * job between the check and the save, which would leave a job folder with the document alone.
	 *
	 * @param string $apply Database apply whose binding was discarded.
	 * @param int    $user Confirming WordPress user, 0 from WP-CLI without a user.
	 * @param string $via Where it was confirmed: rest or wp-cli.
	 * @return Discarded The entry that is no longer listed.
	 * @throws JobConflict With the code database_discarded_missing if the job lists no such tables.
	 * @throws StorageFailed With the code database_discard_storage if the jobs could not be read or the decision could not be recorded.
	 */
	public function discarded_done( string $apply, int $user, string $via ): array {
		try {
			return $this->staging->guard(
				function () use ( $apply, $user, $via ): array {
					$job   = $this->jobs->get( $apply );
					$entry = null === $job ? null : self::listed( $job, $this->clock->now()[0] );
					if ( null === $job || null === $entry ) {
						JobConflict::raise( 'This job lists no private tables of a discarded binding.', [ 'code' => 'database_discarded_missing' ] );
					}
					$record                          = $job->data['database_discarded'];
					$job->data['database_discarded'] = [
						'done' => [
							'at'   => $this->clock->now()[0],
							'user' => $user,
							'via'  => $via,
						],
					] + ( is_array( $record ) ? $record : [] );
					$this->jobs->save( $job );
					$this->jobs->log( $job )->write(
						'info',
						'The private tables of the discarded binding were marked as taken care of.',
						[
							'user' => $user,
							'via'  => $via,
						]
					);
					return $entry;
				}
			);
		} catch ( StorageFailed $error ) {
			self::storage_failed( $error );
		}
	}

	/**
	 * The entry of a database apply in the list of discarded bindings: while it lists the tables
	 * of its discarded binding (JobStore::discard_listed_until()), and if its record names the
	 * database, the server and at least one table; an entry of the list that is no table name is
	 * left out.
	 *
	 * @param Job $job Database apply.
	 * @param int $now Unix time.
	 * @return Discarded|null The entry, or null if the job lists no such tables now.
	 */
	private static function listed( Job $job, int $now ): ?array {
		$until  = JobStore::discard_listed_until( $job );
		$record = $job->data['database_discarded'] ?? null;
		if ( null === $until || $until <= $now || ! is_array( $record ) || ! is_string( $record['database'] ?? null ) || ! is_string( $record['server'] ?? null ) || ! is_array( $record['tables'] ?? null ) ) {
			return null;
		}
		// A record that names no table leaves nothing to remove by hand and nothing to mark.
		$tables = array_values( array_filter( $record['tables'], static fn ( mixed $name ): bool => is_string( $name ) && '' !== $name ) );
		if ( [] === $tables ) {
			return null;
		}
		return [
			'job'      => $job->id,
			'restore'  => self::text( $job, 'restore' ),
			// The time that the record states: an end without a date is no time to count back from.
			'at'       => Decoded::int( $record['at'] ),
			'via'      => is_string( $record['via'] ?? null ) ? $record['via'] : '',
			'database' => $record['database'],
			'server'   => $record['server'],
			'tables'   => $tables,
			'until'    => $until,
		];
	}

	/**
	 * The private tables that cleanups left on the server and that their jobs still name
	 * (JobStore::left_tables()), newest first: the Restores tab and WP-CLI list them until the
	 * heartbeat has seen them gone from the database and the server that held them, or until
	 * the administrator marks them as taken care of (left_done()). Unlike the tables of a
	 * discarded binding, which are on a server that the site no longer uses, they have no
	 * period: the plugin can see whether they are there where they were left, and where the site
	 * has moved to another server, only the administrator can tell.
	 *
	 * @return list<Left> The tables, by job.
	 * @throws StorageFailed With the code database_discard_storage if the jobs could not be read.
	 */
	public function left_listed(): array {
		$listed = [];
		try {
			foreach ( $this->jobs->file_changes() as $job ) {
				$entry = self::left_entry( $job );
				if ( null !== $entry ) {
					$listed[] = $entry;
				}
			}
		} catch ( StorageFailed $error ) {
			self::storage_failed( $error );
		}
		return $listed;
	}

	/**
	 * Ends the listing of the private tables that the cleanup of a database apply left: the
	 * administrator says that they are taken care of, for example dropped by hand on a server
	 * that the site no longer uses. The job records who said so and when, and the job history
	 * prunes it as any other; a later cleanup that names more tables lists them again. The
	 * caller holds the runner lock, as for discarded_done(). The mark covers what the list
	 * showed: it names the digest of the entry that was shown (left_entry()), and where the
	 * entry is no longer that one, it is refused, and nothing is marked. A cleanup that runs over
	 * several ticks adds names to its job while the job is listed, under the runner lock, so a
	 * digest compared under that lock covers no name that the list did not show; until
	 * 2026-11-30 the mark covered whatever the job named when it arrived.
	 *
	 * @param string $apply Database apply whose cleanup left the tables.
	 * @param int    $user Confirming WordPress user, 0 from WP-CLI without a user.
	 * @param string $via Where it was confirmed: rest or wp-cli.
	 * @param string $digest Digest of the entry that the list showed.
	 * @return Left The entry that is no longer listed.
	 * @throws JobConflict With the code database_left_missing if the job lists no such tables, database_left_changed if the entry is no longer the one that the digest names.
	 * @throws StorageFailed With the code database_discard_storage if the jobs could not be read or the decision could not be recorded.
	 */
	public function left_done( string $apply, int $user, string $via, string $digest ): array {
		try {
			return $this->staging->guard(
				function () use ( $apply, $user, $via, $digest ): array {
					$job   = $this->jobs->get( $apply );
					$entry = null === $job ? null : self::left_entry( $job );
					if ( null === $job || null === $entry ) {
						JobConflict::raise( 'This job lists no private tables that its cleanup left.', [ 'code' => 'database_left_missing' ] );
					}
					if ( ! hash_equals( $entry['digest'], $digest ) ) {
						JobConflict::raise( 'The private tables that this job names are no longer those that were listed.', [ 'code' => 'database_left_changed' ] );
					}
					$job->data['database_left_done'] = [
						'at'   => $this->clock->now()[0],
						'user' => $user,
						'via'  => $via,
					];
					$this->jobs->save( $job );
					$this->jobs->log( $job )->write(
						'info',
						'The private tables that the cleanup left were marked as taken care of.',
						[
							'user' => $user,
							'via'  => $via,
						]
					);
					return $entry;
				}
			);
		} catch ( StorageFailed $error ) {
			self::storage_failed( $error );
		}
	}

	/**
	 * The entry of a database apply in the list of tables that cleanups left: while its job
	 * names any (JobStore::left_tables()), with the database and the server that held them, or
	 * empty strings where no record says (DatabaseGeneration::left_place()), and the digest over
	 * the job, the database, the server and the names that the mark names (left_done()).
	 *
	 * @param Job $job Job.
	 * @return Left|null The entry, or null if the job lists no such tables.
	 */
	private static function left_entry( Job $job ): ?array {
		$tables = JobStore::left_tables( $job );
		if ( [] === $tables ) {
			return null;
		}
		$place    = DatabaseGeneration::left_place( $job );
		$database = $place['database'] ?? '';
		$server   = $place['server'] ?? '';
		return [
			'job'      => $job->id,
			'restore'  => self::text( $job, 'restore' ),
			'database' => $database,
			'server'   => $server,
			'tables'   => $tables,
			'digest'   => DatabaseReview::digest( self::LEFT_VERSION, [ 'left', $job->id, $database, $server, $tables ] ),
		];
	}

	/**
	 * The finished database apply that holds a binding to another server or database, and the
	 * review of its discard (discard_review()).
	 *
	 * @param string $apply Owning database apply.
	 * @param int    $user Confirming WordPress user.
	 * @return array{Job,DiscardReview} The job and the review.
	 * @throws JobConflict With the codes of discard_review().
	 * @throws DatabaseFailed With the code database_discard_failed if the database server could not be asked.
	 * @throws StorageFailed If the jobs in the private directory cannot be listed.
	 */
	private function discard_facts( string $apply, int $user ): array {
		$owner = $this->jobs->get( $apply );
		if ( null === $owner && $this->jobs->has_document( $apply ) ) {
			// With its code, job_unreadable or job_inaccessible, and the job's ID.
			$this->jobs->refuse_unreadable( $apply );
		}
		if ( null === $owner || JobType::DatabaseApply !== $owner->type ) {
			JobConflict::raise( 'This job holds no database restore binding.', [ 'code' => 'database_binding_missing' ] );
		}
		if ( ! isset( $owner->data['database_owner'] ) ) {
			if ( isset( $owner->data['database_discarded'] ) ) {
				JobConflict::raise( 'The binding of this database restore was discarded already.', [ 'code' => 'database_binding_discarded' ] );
			}
			JobConflict::raise( 'This job holds no database restore binding.', [ 'code' => 'database_binding_missing' ] );
		}
		// A stored job whose state cannot be established may be a queued undo of this binding,
		// which the discard would take away: nothing is reviewed or discarded while there is one.
		$active = $this->jobs->active_or_refuse();
		if ( ! $owner->state->is_terminal() || ( JobType::DatabaseUndo === $active?->type && $apply === ( $active->data['apply'] ?? null ) ) ) {
			JobConflict::raise( 'The database restore that holds this binding, or an undo of it, is still queued or running.', [ 'code' => 'database_binding_busy' ] );
		}
		try {
			$connection = ( $this->connection )();
			$facts      = ( new SwapCatalog( $connection ) )->facts();
		} catch ( DatabaseFailed $error ) {
			$this->discard_failed( $owner, $error );
		}
		try {
			// From the identity read above: a second reading could fail where the first answered.
			DatabaseGeneration::load( $connection, $owner, $facts );
		} catch ( DatabaseFailed $error ) {
			$code = $error->context()['code'] ?? null;
			if ( 'database_exchange_foreign' === $code ) {
				// Offered whatever the record says of how far the cleanup got: no cleanup runs here
				// for tables of another server, and the names that the review lists and the discard
				// records come from the binding's prefix, token and count alone (names()), never
				// from the cursor or the cleanup's generation. So it names every table that the
				// binding can own and loses nothing that means anything on another server. A
				// refusal would leave only uninstall, which forgets such a binding and names nothing.
				return [ $owner, $this->discard_summary( $owner, $user, $connection, $facts ) ];
			}
			if ( 'database_binding_unreadable' === $code ) {
				// The saved identity is gone: its tables may be on this server, so nothing is discarded.
				JobConflict::raise( 'The record of the private tables of this database restore cannot be read.', [ 'code' => 'database_binding_unreadable' ] );
			}
			if ( null !== $code ) {
				$this->discard_failed( $owner, $error );
			}
			// A refusal without a code is that of a server that does not say which one it is
			// (DatabaseGeneration::place()): it cannot be told apart from the original one.
			JobConflict::raise( 'The connected database server does not report a server UUID.', [ 'code' => 'database_binding_unverified' ] );
		}
		if ( ! DatabaseGeneration::cleanable( $owner ) || isset( $owner->data['database_unreadable'] ) ) {
			// Its tables are here, but the heartbeat cannot remove them: the record says so.
			JobConflict::raise( 'This binding belongs to the connected database, and the record of how far its cleanup got cannot be read.', [ 'code' => 'database_cleanup_unreadable' ] );
		}
		JobConflict::raise( 'This binding belongs to the connected database. The heartbeat removes its private tables when they expire.', [ 'code' => 'database_binding_verified' ] );
	}

	/**
	 * The review of a discard, with its digest. The digest covers what the review shows, the
	 * confirming user and the binding's saved table prefix and fingerprint, which the review does
	 * not show in full: a fingerprint is in the comment that proves a table to be the restore's
	 * copy and names none, and a prefix shows in the names only by whether it begins with an
	 * underscore. Until 2026-11-28 (version 1) a fingerprint changed to another valid one after the
	 * review left the names and the digest as they were, and the discard of that review forgot a
	 * binding that was no longer the reviewed one.
	 *
	 * @param Job        $owner Owning database apply, whose binding the connected server disowns.
	 * @param int        $user Confirming WordPress user.
	 * @param Connection $connection Current SQL session; only names are derived from it.
	 * @param Facts      $facts Identity of the connected server.
	 * @return DiscardReview Review.
	 * @throws JobConflict With the code database_binding_unreadable if the binding's record cannot be read.
	 */
	private function discard_summary( Job $owner, int $user, Connection $connection, array $facts ): array {
		try {
			$binding = DatabaseGeneration::names( $connection, $owner );
		} catch ( FormatException ) {
			JobConflict::raise( 'The record of the private tables of this database restore cannot be read.', [ 'code' => 'database_binding_unreadable' ] );
		}
		$retained = is_int( $owner->data['retained_until'] ?? null ) ? $owner->data['retained_until'] : null;
		$review   = [
			'job'            => $owner->id,
			'restore'        => self::text( $owner, 'restore' ),
			'database'       => $binding['database'],
			'server'         => $binding['server'],
			'connected'      => [
				'database' => $facts['database'],
				'server'   => $facts['uuid'],
			],
			'tables'         => $binding['tables'],
			'generation'     => self::generation( $owner ),
			'retained_until' => $retained,
			// The undo that a discard ends for good: one that the site could still review once it
			// uses the database that holds these tables again.
			'undo_until'     => $this->eligible( $owner, $this->clock->now()[0] ) ? $retained : null,
			'kept'           => self::DISCARD_KEPT,
		];
		$saved = [
			'prefix'      => $binding['prefix'],
			'fingerprint' => $binding['fingerprint'],
		];
		return $review + [
			'digest'     => DatabaseReview::digest( self::DISCARD_VERSION, [ 'discard', $user, $review, $saved ] ),
			'applicable' => true,
		];
	}

	/**
	 * Refuses a review or a discard whose database server could not be asked, after writing what
	 * the database raised to the log of the job that holds the binding: the discard has no job of
	 * its own, and the administrator reads the error there.
	 *
	 * @param Job             $owner Owning database apply.
	 * @param PluginException $error What the database raised.
	 * @throws DatabaseFailed Always, with the code database_discard_failed.
	 */
	private function discard_failed( Job $owner, PluginException $error ): never {
		$this->jobs->log( $owner )->write(
			'error',
			'The database server could not be asked whether it holds the private tables of this database restore, so their binding was not discarded.',
			[
				'code'  => 'database_discard_failed',
				'cause' => $error->getMessage(),
				'error' => $error->context()['code'] ?? null,
			]
		);
		DatabaseFailed::raise( 'The database server could not be asked whether it holds the private tables of this database restore.', [ 'code' => 'database_discard_failed' ], $error );
	}

	/**
	 * Which generation a database apply recorded as live: applied or undone, or none.
	 *
	 * @param Job $owner Database apply.
	 * @return 'applied'|'undone'|null Generation.
	 */
	private static function generation( Job $owner ): ?string {
		$generation = $owner->data['database_generation'] ?? null;
		return 'applied' === $generation || 'undone' === $generation ? $generation : null;
	}

	/**
	 * An optional text field of a job, empty if it has none.
	 *
	 * @param Job    $job Job.
	 * @param string $name Field.
	 * @return string Its value.
	 */
	private static function text( Job $job, string $name ): string {
		$value = $job->data[ $name ] ?? null;
		return is_string( $value ) ? $value : '';
	}

	/**
	 * A name that another database or server chose, as a log line or a warning shows it: as it is
	 * when every character prints, otherwise in double quotes with Go's escapes.
	 *
	 * @param string $name Name.
	 * @return string What to show.
	 */
	private static function printable( string $name ): string {
		$quoted = GoQuote::quote( $name );
		return $quoted === $name ? $name : '"' . $quoted . '"';
	}

	/**
	 * Revalidates the current objects and opening of the undo window.
	 *
	 * The confirmation covers the identities observed now. After a rebuild of a live table
	 * or of the witness these differ from the recorded ones; the undo job keeps the change.
	 *
	 * @param Job  $owner Owning apply.
	 * @param int  $user Initiating administrator.
	 * @param bool $pinned A queued undo pins the original window.
	 * @return array{preview:Preview,authority:string,rebound:array{after:array<int,string>,witness:string|null},capabilities:list<string>,copies:list<string>} Undo review, private binding, the capabilities checked and the copies of this plugin that the undo leaves out.
	 * @throws JobConflict If the recovery window expired.
	 */
	private function undo_review( Job $owner, int $user, bool $pinned ): array {
		if ( ! $this->eligible( $owner, $pinned ? 0 : $this->clock->now()[0] ) ) {
			JobConflict::raise( 'This database undo window is no longer available.', [ 'code' => 'database_exchange_changed' ] );
		}
		$connection = ( $this->connection )();
		$recorded   = DatabaseGeneration::load( $connection, $owner )->exchange();
		$plan       = $recorded;
		$entries    = [];
		foreach ( $plan->document['pairs'] as $pair ) {
			$entries[] = [
				'table'  => $pair['name'],
				'action' => null === $pair['before'] ? 'remove_from_live' : 'replace',
			];
		}
		$blockers  = ( $this->policy )( $user );
		$authority = '';
		$state     = DatabaseReview::blank( $this->site->plugin );
		$required  = [];
		$copies    = [];
		if ( $this->prefix !== $plan->document['prefix'] ) {
			$blockers[] = 'wordpress_environment';
		}
		// A review that the site's policy blocks cannot be confirmed: it answers with its
		// blockers, as the apply review does, and does not ask the retained tables, whose
		// refusal, such as another request working on them, would hide those blockers.
		if ( [] === $blockers ) {
			// As in the apply review: the comparison first, then the authority if nothing blocks,
			// so that both reviews answer the same for the same account.
			try {
				[ $plan, $retained ] = ( new TableExchange( $connection ) )->review_undo( $recorded, $user );
				// The undo brings back the retained generation's own roles and active plugins.
				$facts    = $this->reviews->state( $connection, $user, $retained['roles'], $retained['plugins'] );
				$state    = $facts['state'];
				$required = $facts['capabilities'];
				$copies   = $facts['copies'];
				$blockers = [ ...$blockers, ...$facts['blockers'] ];
				if ( [] === $blockers ) {
					$authority = ( new WordPressState( $connection ) )->authority( $this->prefix, $user );
				}
			} catch ( DatabaseFailed | FormatException $error ) {
				$code       = $error->context()['code'] ?? null;
				$blockers[] = is_string( $code ) ? $code : 'database_exchange_changed';
			}
		}
		$after = [];
		foreach ( $plan->document['pairs'] as $number => $pair ) {
			if ( $pair['after'] !== $recorded->document['pairs'][ $number ]['after'] ) {
				$after[ $number ] = $pair['after'];
			}
		}
		return [
			'preview'      => DatabaseReview::summary( self::field( $owner, 'restore' ), $user, $entries, $blockers, [], [ 'undo', $owner->id, $owner->data['retained_until'], $plan->document, $authority, $required, $copies ], $state ),
			'authority'    => $authority,
			'rebound'      => [
				'after'   => $after,
				'witness' => $plan->document['witness'] !== $recorded->document['witness'] ? $plan->document['witness'] : null,
			],
			'capabilities' => $required,
			'copies'       => $copies,
		];
	}

	/**
	 * Applies the identities that the administrator confirmed for an undo to the recorded
	 * plan. Only identities of the applied generation and of the witness can change.
	 *
	 * @param Job          $undo Database undo.
	 * @param ExchangePlan $plan Recorded plan of the owning apply.
	 * @return ExchangePlan The plan to exchange.
	 * @throws FormatException If the confirmed identities are unreadable.
	 */
	private static function confirmed_plan( Job $undo, ExchangePlan $plan ): ExchangePlan {
		$rebound = $undo->data['rebound'] ?? null;
		$witness = is_array( $rebound ) ? ( $rebound['witness'] ?? null ) : null;
		if ( ! is_array( $rebound ) || ! is_array( $rebound['after'] ?? null ) || ( null !== $witness && ! is_string( $witness ) ) ) {
			throw new FormatException( 'The confirmed database undo lost its table identities.' );
		}
		$after = [];
		foreach ( $rebound['after'] as $number => $id ) {
			if ( ! is_int( $number ) || ! is_string( $id ) ) {
				throw new FormatException( 'The confirmed database undo has an invalid table identity.' );
			}
			$after[ $number ] = $id;
		}
		return $plan->rebind( $after, $witness );
	}

	/**
	 * Routes one runner step; SQL diagnostics are safe and classified as restore errors.
	 *
	 * @param JobType $type Database apply or undo.
	 * @param string  $name Step name.
	 * @return Step Runnable operation.
	 */
	public function step( JobType $type, string $name ): Step {
		$error_code = 'cleaning_up' === $name ? 'database_exchange_cleanup' : 'database_exchange_failed';
		return new ClosureStep(
			function ( Job $job, EventLog $log, float $deadline ) use ( $name, $error_code ): bool {
				try {
					return match ( $name ) {
						'preflight'          => $this->preflight( $job ),
						'importing_database' => $this->import( $job, $deadline ),
						'preparing_database' => $this->prepare( $job, $deadline ),
						'swapping_database'  => $this->swap( $job, $deadline ),
						'recording'          => true,
						'cleaning_up'        => $this->cleanup( $job, $deadline ),
						default              => throw new InvalidArgument( 'Unknown database change step.' ),
					};
				} catch ( DatabaseFailed | FormatException $error ) {
					$code = $error->context()['code'] ?? null;
					if ( in_array( $code, self::LOST, true ) ) {
						$this->interrupted[ $job->id ] = true;
						$this->renew();
					}
					if ( 1153 === $code ) {
						DatabaseFailed::raise( 'A statement of the snapshot is larger than the database server\'s max_allowed_packet.', [ 'code' => 'database_restore_packet' ] );
					}
					if ( in_array( $code, [ 1205, 1213, 2006, 2013, 2055 ], true ) ) {
						DatabaseFailed::raise( 'The database restore is waiting for a lock or a fresh connection.', [ 'code' => 'database_restore_busy' ] );
					}
					if ( is_string( $code ) ) {
						throw $error;
					}
					DatabaseFailed::raise( $error->getMessage(), [ 'code' => $error_code ] );
				}
			}
		);
	}

	/**
	 * Asks for a session again after a lost one, so that WordPress can go on in this
	 * request. The cleanup still waits for a later tick before it reads the outcome.
	 */
	private function renew(): void {
		try {
			( $this->connection )();
		} catch ( PluginException ) {
			// The next tick tries again with the connection WordPress has then.
			return;
		}
	}

	/**
	 * Validates the original review and saves the SQL ownership token before the first
	 * CREATE. No queued-and-cancelled job has a cleanup obligation.
	 *
	 * @param Job $job Current job.
	 * @return bool Whether preflight finished.
	 */
	private function preflight( Job $job ): bool {
		$user   = self::user( $job );
		$digest = self::field( $job, 'digest' );
		if ( JobType::DatabaseUndo === $job->type ) {
			$review = $this->undo_review( $this->original( self::field( $job, 'apply' ) ), $user, true );
			self::confirmed( $review['preview'], $digest );
			$job->data['authority']     = $review['authority'];
			$job->data['rebound']       = $review['rebound'];
			$job->data['capabilities']  = $review['capabilities'];
			$job->data['plugin_copies'] = $review['copies'];
			return true;
		}
		$connection = ( $this->connection )();
		$review     = $this->reviews->read( $connection, self::field( $job, 'restore' ), $user, $this->blockers( $connection, $user ), true );
		self::confirmed( $review['preview'], $digest );
		if ( ! isset( $job->data['database_owner'] ) ) {
			$job->data['database_owner'] = [
				'version'     => 1,
				'prefix'      => $this->prefix,
				'fingerprint' => $review['source']->manifest->fingerprint,
				'count'       => count( $review['source']->manifest->tables ),
				'token'       => bin2hex( $this->random->bytes( 16 ) ),
				'database'    => $review['target']['database'],
				'uuid'        => $review['target']['uuid'],
			];
			$job->data['authority']      = $review['authority'];
			$job->data['capabilities']   = $review['capabilities'];
			$job->data['plugin_copies']  = $review['copies'];
			$job->data['source_path']    = $review['path'];
			$job->data['content']        = $review['content'];
			$job->data['ids']            = $review['target']['ids'];
			$job->data['schemas']        = $review['target']['schemas'];
			$this->jobs->save( $job );
		}
		return true;
	}

	/**
	 * Opens only this job's pinned and originally signed inventory.
	 *
	 * @param Job $job Database apply.
	 * @return StagedDatabase Source.
	 * @throws JobConflict If staging or its binding was lost.
	 */
	private function source( Job $job ): StagedDatabase {
		$files = $this->staging->files_directory( self::field( $job, 'restore' ), $this->hours, true );
		if ( null === $files ) {
			JobConflict::raise( 'The staged database required for the apply is unavailable.', [ 'code' => 'database_review_required' ] );
		}
		$source = StagedDatabase::open( $files, self::field( $job, 'source_path' ), $this->prefix );
		$owner  = $job->data['database_owner'] ?? null;
		if ( ! is_array( $owner ) || $source->manifest->fingerprint !== ( $owner['fingerprint'] ?? null ) || $this->prefix !== ( $owner['prefix'] ?? null ) ) {
			JobConflict::raise( 'The database source changed after the approved review.', [ 'code' => 'database_exchange_changed' ] );
		}
		return $source;
	}

	/**
	 * Imports a bounded batch of rows into the durable operation-owned namespace.
	 *
	 * @param Job   $job Current apply.
	 * @param float $deadline End of tick.
	 * @return bool Whether the full import has committed.
	 */
	private function import( Job $job, float $deadline ): bool {
		$connection = ( $this->connection )();
		DatabaseGeneration::load( $connection, $job );
		$source                           = $this->source( $job );
		$owner                            = $job->data['database_owner'];
		$importer                         = new TableImporter( $connection, $source->manifest, $source->directory, is_array( $owner ) && is_string( $owner['token'] ?? null ) ? $owner['token'] : '' );
		$progress                         = $importer->tick( 16, max( 0.001, min( 20.0, $deadline - microtime( true ) ) ) );
		$job->progress['database_tables'] = $progress['tables'];
		$job->progress['database_total']  = $progress['total_tables'];
		return $progress['done'];
	}

	/**
	 * Matches the newly imported transcript to the rehearsal and persists native identities
	 * before making any shadow indistinguishable by its original table comment.
	 *
	 * @param Job   $job Current apply job.
	 * @param float $deadline End of this tick.
	 * @return bool Whether all comments are finalized.
	 * @throws FormatException If a saved binding is incomplete.
	 */
	private function prepare( Job $job, float $deadline ): bool {
		$connection = ( $this->connection )();
		$generation = DatabaseGeneration::load( $connection, $job );
		$plan       = $generation->plan;
		if ( null === $plan ) {
			$source                     = $this->source( $job );
			$ids                        = self::strings( $job->data['ids'] ?? null );
			$schemas                    = self::strings( $job->data['schemas'] ?? null );
			$plan                       = ExchangePlan::prepare( $connection, $source->manifest, $generation->owned, self::field( $job, 'content' ), $ids, $schemas, self::user( $job ) );
			$job->data['exchange_plan'] = $plan->document;
			$this->jobs->save( $job );
		}
		$cursor = $job->data['database_finalized'] ?? 0;
		if ( ! is_int( $cursor ) || $cursor < 0 || $cursor > $generation->count ) {
			throw new FormatException( 'The database preparation cursor is unreadable.' );
		}
		$worker = new TableExchange( $connection );
		$end    = min( $cursor + 8, $generation->count );
		while ( $cursor < $end ) {
			$worker->finalize( $plan, $cursor );
			$job->data['database_finalized'] = ++$cursor;
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		return $cursor === $generation->count;
	}

	/**
	 * Adds this plugin to the generation that the exchange brings live, then puts the site into
	 * maintenance and ends the tick, but only where the plugin starts at once a request that
	 * runs the exchange there (ExchangeSite::$driver): the next tick of the admin page that
	 * carries the job's control token, the plugin's WP-CLI command run again at a terminal, or
	 * the WP-Cron request that the site sends to itself where it requests itself, which the entry
	 * sends whatever the driver (ExchangeSite::$chain). Without one the job waits with the site up
	 * (wait_for_driver()). The exchange runs only in a request that WordPress booted in that
	 * maintenance and that the maintenance gate admitted: it loads only this plugin and releases
	 * only its events, so nothing of the other generation's plugins runs after the exchange in
	 * it. It waits for the requests from before maintenance, the one that
	 * entered maintenance among them, checks the administrator again and performs the one live
	 * RENAME. Where no such request begins the exchange while the marker holds the site, WINDOW
	 * seconds after its last renewal, the next tick leaves maintenance and ends the job; where one
	 * began it and stopped, killed or held up, before the exchange, that tick leaves maintenance,
	 * counts the attempt as failed, and the job tries again. A tick in the maintenance that fails
	 * before an attempt begins, as at the read of whether the exchange ran, ends that entry too
	 * (unentered()). Retry a committed operation by refreshing caches and recording its witness.
	 * A lost SQL reply triggers the same reconciliation in cleanup.
	 *
	 * @param Job   $job Active apply or undo.
	 * @param float $deadline End of this tick.
	 * @return bool Whether the swap has finished.
	 * @throws JobConflict If the user or host no longer permits the operation, or no admitted request came in time.
	 * @throws DatabaseFailed With the code database_exchange_lapsed if the attempt that an admitted request began stopped before the exchange, after it was counted.
	 * @throws PluginException Any failure of an attempt in an admitted request, and any failure in the maintenance before an attempt, after it was counted.
	 */
	private function swap( Job $job, float $deadline ): bool {
		$undo      = JobType::DatabaseUndo === $job->type;
		$directory = $this->jobs->directory( $job );
		$entered   = $job->data['database_maintenance'] ?? null;
		try {
			$owner      = $undo ? $this->original( self::field( $job, 'apply' ) ) : $job;
			$connection = ( $this->connection )();
			$plan       = DatabaseGeneration::load( $connection, $owner )->exchange();
			$plan       = $undo ? self::confirmed_plan( $job, $plan ) : $plan;
			$exchange   = new TableExchange( $connection );
			$witness    = $exchange->status( $plan );
		} catch ( PluginException $failure ) {
			$this->unentered( $job, $directory, $entered );
			throw $failure;
		}
		$user  = self::user( $job );
		$state = $undo ? 'undone' : 'applied';
		// An earlier version deferred a swap late in a tick; the tick that enters maintenance waits no more.
		unset( $job->data['database_swap_deferred'] );
		if ( $witness === $state ) {
			// An earlier attempt committed, and its reply was lost.
			try {
				DatabaseGeneration::record( $owner, $job, $state );
				$this->jobs->save( $owner );
				( $this->refresh )();
			} finally {
				self::leave( $job );
				$this->maintenance->release( $job->id, $directory );
			}
			return true;
		}
		if ( ! is_float( $entered ) && ! is_int( $entered ) ) {
			// A job whose wait for a driver is over ends, whatever driver this tick has.
			$this->end_of_wait( $job );
			// Asked once for this entry: its driver and the request that it sends rest on the answer.
			$requests = ( $this->site->requests )( $job );
			$driver   = ( $this->site->driver )( $job, true === $requests );
			if ( ! in_array( $driver, self::DRIVERS, true ) ) {
				// Nothing that the plugin starts would come to run the exchange: the site stays up.
				return $this->wait_for_driver( $job, $requests );
			}
			// On the private target only; the live tables are neither locked nor written.
			$exchange->activate( $plan, $undo, $this->continuity( $job ), $this->site->copies( ... ) );
			$this->permitted( $plan, $user );
			$this->maintenance->enter( $job->id, $directory, self::grant( $job ), self::WINDOW );
			// The time since which the job waits, which a sending that fails under loopback below gives
			// back to the job, so that its wait goes on from there (end_of_wait()).
			$waiting = $job->data['database_waiting_since'] ?? null;
			unset( $job->data['database_waiting_since'] );
			$job->data['database_maintenance'] = microtime( true );
			// Whatever the driver: where the site requests itself, a request that WordPress starts
			// in this maintenance is on its way also when the page is closed in this second or the
			// command is not run again. No other request of the plugin's goes while the site is in
			// maintenance for it (Cron::chain()), and the request that finds the runner busy waits
			// for it (Cron::run()).
			// Its key goes into the job with the entry, before the request goes: whether it came is
			// known by its key alone (Cron::missed()), also where this tick dies after the sending,
			// as the transport can hold it there for seconds. Until 2026-11-30 the key reached the
			// job only when the tick ended, which such a tick never reached.
			$key = true === $requests ? sprintf( '%.22F', microtime( true ) ) : null;
			if ( null !== $key ) {
				$job->data['database_chain'] = $key;
			}
			// The request that the site sends to itself reads the job when it arrives.
			$this->jobs->save( $job );
			$this->jobs->log( $job )->write(
				'info',
				'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.',
				[
					'driver'  => $driver,
					'chained' => null !== $key,
				]
			);
			if ( null === $key || ( $this->site->chain )( $job, $key ) ) {
				return false;
			}
			// Not sent: a filter pointed it away, or WordPress answered with an error. Nothing is on
			// its way, and its key counts for nothing.
			unset( $job->data['database_chain'] );
			if ( 'loopback' !== $driver ) {
				// The page's next tick, or the command run again, brings the request that runs it.
				$this->jobs->log( $job )->write( 'info', 'The request that the site sends to itself for the database exchange could not be sent.', [ 'driver' => $driver ] );
				return false;
			}
			// The one request that this entry counted on was not sent, so none is on its way: the
			// site leaves maintenance in this tick, and the job waits with the site up, from the time
			// since which it waited before this entry, if it did. Until 2026-11-30 such an entry began
			// the wait of WAIT seconds again, so that the job did not stop at the end of its first.
			self::leave( $job );
			$this->maintenance->release( $job->id, $directory );
			if ( is_int( $waiting ) ) {
				$job->data['database_waiting_since'] = $waiting;
			}
			$this->jobs->log( $job )->write( 'info', 'The request that the site sends to itself for the database exchange could not be sent, so the site left maintenance at once.', [ 'driver' => $driver ] );
			return $this->wait_for_driver( $job, false );
		}
		$admitted = ( $this->site->admitted )( $job->id );
		if ( ! $admitted ) {
			if ( $this->maintenance->holds( $job->id, $directory, self::WINDOW ) ) {
				// This request holds the plugins of the generation that is live now.
				return false;
			}
			// The marker no longer holds the site, nor admits a request: ordinary requests may have
			// booted with every plugin since it stopped, and it is not renewed for them.
			$begun = self::begun( $job );
			$chain = $job->data['database_chain'] ?? null;
			self::leave( $job );
			$this->maintenance->release( $job->id, $directory );
			if ( $begun ) {
				// An admitted request began the attempt and stopped before the RENAME, killed or held
				// up for longer than the window: the exchange has not run (status() above), and a
				// new entry with a new wait is safe. Counted as any failed attempt.
				self::counted( $job );
				DatabaseFailed::raise( 'The request that began the database exchange stopped, or was held up, before it ran the exchange, and the maintenance for it ended.', [ 'code' => 'database_exchange_lapsed' ] );
			}
			// Where the request that the entry sent to the site itself has not arrived, no later entry
			// counts on one until one arrives again, and the next review says so.
			if ( is_string( $chain ) && ! ( $this->site->missed )( $chain, (float) $entered ) ) {
				// It came, but began no attempt while the marker held the site: it stopped before it
				// could, or the runner stayed held until the maintenance ended, as by a tick that died
				// right after its entry and whose lease outlasts the window. A request came, so the
				// attempt counts, and the job tries again.
				self::counted( $job );
				DatabaseFailed::raise( 'The request that the site sent to itself for the database exchange came, but did not begin the exchange before the maintenance for it ended.', [ 'code' => 'database_exchange_lapsed' ] );
			}
			JobConflict::raise( 'No request that WordPress started in maintenance came to run the database exchange in time.', [ 'code' => 'database_exchange_unadmitted' ] );
		}
		if ( self::begun( $job ) ) {
			// An attempt is the only attempt of its maintenance. One began in this entry and has not
			// ended, so its process stopped: the runner lock keeps a live attempt to itself, and a
			// request that waits for the runner ends once one has begun (Cron::run()). Its last
			// renewal may have come too late, and a process stopped before its second reading of
			// the clock leaves a fresh marker and no record of the lapse (FileMaintenance::renews()).
			// This request neither renews that marker nor waits nor exchanges: it ends the
			// maintenance, counted, and the job tries again from a new entry, whose grace and wait
			// have everything from before it behind them. An attempt that stopped after its RENAME
			// committed was recorded above (status()), and is not counted.
			self::leave( $job );
			$this->release_own( $job, $directory, (float) $entered );
			self::counted( $job );
			DatabaseFailed::raise( 'An earlier request began the database exchange in this maintenance and stopped before it ran the exchange: the maintenance ends without the exchange, and the job tries again.', [ 'code' => 'database_exchange_lapsed' ] );
		}
		// The attempt renews the marker only in one step with a look at it, and only while the job's
		// maintenance is the entry that the attempt began in (kept()): first now, then about once a
		// second while it waits for earlier requests and once more before the wait accepts a quiet
		// interval (SessionDrain::wait()), and last under the write barrier right before the RENAME.
		// Where a renewal comes too late, as after a hold-up of this request for longer than the
		// window, requests may have booted with every plugin meanwhile: the attempt ends there,
		// without the exchange, and the job tries again.
		$keep      = fn (): bool => $this->kept( $job, $directory, (float) $entered );
		$attempted = false;
		$refreshed = false;
		try {
			// The attempt of this maintenance has begun, and is saved so before any step of it can
			// touch the marker: another request that the maintenance admitted ends instead of
			// waiting for the runner (Cron::run()), and one that comes after this process stopped,
			// also in its first renewal right after a late touch, ends the maintenance (begun()).
			// Until 2026-11-30 the attempt saved this after its first renewal.
			$job->data['database_swapping_at'] = $this->clock->now()[0];
			$job->data['database_admitted']    = $entered;
			$this->jobs->save( $job );
			// The first renewal is a step of the attempt as every later one: whatever ends it, the
			// attempt is counted and leaves its own maintenance (finally).
			if ( ! $keep() ) {
				DatabaseFailed::raise( 'The maintenance for the database exchange had ended when the request that WordPress started in it was to begin the exchange: it came, or was held up, too late.', [ 'code' => 'database_exchange_lapsed' ] );
			}
			if ( $undo ) {
				// The heartbeat can then recognise a committed undo after a lost reply, and
				// every later step works with the identities that the undo moves.
				$owner->data['exchange_plan']         = $plan->document;
				$owner->data['database_undo_attempt'] = [
					'job' => $job->id,
					'at'  => $job->data['database_swapping_at'],
				];
				$this->jobs->save( $owner );
			}
			// Only a few statements separate the quiet interval from the table locks: the check of
			// the confirming administrator, as late as WordPress can make it, and under the locks the
			// exchange's own check of the account, the roles and the plugins in the database. Until
			// 2026-12-07 the first check came before the wait, up to a minute before the RENAME.
			$this->drain->wait( $connection, $plan->document['database'], (float) $entered, $deadline, $keep );
			$this->permitted( $plan, $user );
			$attempted = true;
			$exchange->run(
				$plan,
				$user,
				$undo,
				$this->continuity( $job ),
				$this->site->copies( ... ),
				self::field( $job, 'authority' ),
				static function () use ( $keep ): void {
					// The same step: where it holds, the stretch to the RENAME and the flush of the
					// caches after it has a whole window.
					if ( ! $keep() ) {
						DatabaseFailed::raise( 'The maintenance for the database exchange ended before the exchange: this request was held up for longer than the maintenance lasts.', [ 'code' => 'database_exchange_lapsed' ] );
					}
				}
			);
			DatabaseGeneration::record( $owner, $job, $state );
			$this->jobs->save( $owner );
			( $this->refresh )();
			$refreshed = true;
			$this->jobs->log( $job )->write( 'info', 'The database exchange ran in a request that WordPress started in maintenance.', [ 'seconds' => round( microtime( true ) - $entered, 3 ) ] );
		} catch ( PluginException $failure ) {
			self::counted( $job );
			throw $failure;
		} finally {
			if ( $attempted && ! $refreshed ) {
				// The RENAME may have committed: nothing that this request cached of the options
				// and accounts, such as the cron array, may be written back into the generation
				// that is live now.
				self::forget( $this->refresh );
			}
			self::leave( $job );
			$this->release_own( $job, $directory, (float) $entered );
		}
		return true;
	}

	/**
	 * Renews the marker of the job's maintenance in one step with the look at it
	 * (FileMaintenance::renews()), where the job's maintenance is still the entry that this
	 * attempt began in. On hosts where the runner lock does not hold, the process of an attempt
	 * held up beyond its lease and the back-off would find the marker of the next attempt, which
	 * links the same private file, holding the site: it ends there, and neither renews that marker
	 * nor takes the next attempt's maintenance for its own. Where the job's document cannot be
	 * read, nothing says which entry holds the marker: the attempt ends there too, and the marker
	 * goes when it leaves (release_own()). Until 2026-11-30 that case said that another attempt
	 * had taken over, and the marker stayed until the window ended.
	 *
	 * @param Job    $job Database apply or undo.
	 * @param string $directory Private job directory.
	 * @param float  $entered The entry that the attempt began in.
	 * @return bool Whether the marker held the site without a gap until this renewal.
	 * @throws DatabaseFailed With the code database_exchange_lapsed where another attempt's maintenance holds the site, or where the job cannot be read.
	 */
	private function kept( Job $job, string $directory, float $entered ): bool {
		$stored = $this->jobs->get( $job->id );
		if ( null === $stored ) {
			DatabaseFailed::raise( 'The job could not be read when this request was to renew the maintenance for the database exchange: it ends without the exchange, and the site leaves maintenance.', [ 'code' => 'database_exchange_lapsed' ] );
		}
		if ( ! self::entered_in( $stored, $entered ) ) {
			DatabaseFailed::raise( 'Another attempt of the database exchange took the site into maintenance while this request was held up: it ends without the exchange.', [ 'code' => 'database_exchange_lapsed' ] );
		}
		return $this->maintenance->renews( $job->id, $directory, self::WINDOW );
	}

	/**
	 * Whether the job's maintenance, as the given document of it holds it, is the given entry. An
	 * entry made at an exact second comes back from the document as an integer.
	 *
	 * @param Job   $stored The job as stored.
	 * @param float $entered Entry.
	 * @return bool Whether it is.
	 */
	private static function entered_in( Job $stored, float $entered ): bool {
		$recorded = $stored->data['database_maintenance'] ?? null;
		return ( is_float( $recorded ) || is_int( $recorded ) ) && (float) $recorded === $entered;
	}

	/**
	 * Releases the marker of the job's maintenance unless the job's document names another entry
	 * than the one that the attempt began in: another attempt's marker stays. Where the document
	 * cannot be read, it names none, and the marker goes: on one server the runner lock keeps
	 * every other attempt of the job out, and on a host where it does not hold, another attempt's
	 * next step finds the marker gone and ends, or, past its last step, exchanges with the site
	 * out of maintenance, which is harmless where no persistent object cache is in use, the only
	 * sites where the plugin exchanges (ADR 0043).
	 *
	 * @param Job    $job Database apply or undo.
	 * @param string $directory Private job directory.
	 * @param float  $entered The entry that the attempt began in.
	 */
	private function release_own( Job $job, string $directory, float $entered ): void {
		$stored = $this->jobs->get( $job->id );
		if ( null === $stored || self::entered_in( $stored, $entered ) ) {
			$this->maintenance->release( $job->id, $directory );
		}
	}

	/**
	 * Ends the job's maintenance where a tick in it failed before it began an attempt of its own:
	 * at the read of whether the exchange ran (status()), at the plan before it, or at the
	 * connection. That is a failure of the entry, in a request that the maintenance admitted or
	 * in one from before it while its marker holds the site: the site leaves maintenance at once,
	 * the attempt is counted as any failed attempt, and the job tries again from a new entry after
	 * the runner's back-off, which so never stands inside a maintenance. A request that the
	 * maintenance admitted is then never told to wait in it, and Cron::run() asks the runner again
	 * only where it is busy. Where no driver is there after the back-off, the job waits for one with
	 * the site up, as after every failed attempt (wait_for_driver()). Until 2026-12-07 the entry
	 * stood through the back-off: the site stayed in maintenance for a request that the runner
	 * told to wait, and where the back-off outlasted the window, with chaining off, the next tick
	 * ended the job as if no request had come (database_exchange_unadmitted). A tick that the
	 * maintenance did not admit and that finds its marker lapsed leaves the entry to the next
	 * tick, which ends it as it finds it (swap()); nor is the cleanup's completion of a committed
	 * exchange an attempt (reconcile()).
	 *
	 * @param Job    $job Database apply or undo.
	 * @param string $directory Private job directory.
	 * @param mixed  $entered The job's entry into maintenance, as this tick read it.
	 */
	private function unentered( Job $job, string $directory, mixed $entered ): void {
		if ( 'swapping_database' !== $job->step || ( ! is_float( $entered ) && ! is_int( $entered ) ) ) {
			return;
		}
		if ( ! ( $this->site->admitted )( $job->id ) && ! $this->maintenance->holds( $job->id, $directory, self::WINDOW ) ) {
			return;
		}
		self::leave( $job );
		$this->release_own( $job, $directory, (float) $entered );
		self::counted( $job );
	}

	/**
	 * Counts a failed attempt of the exchange. The runner retries a failure as often as the job's
	 * consecutive failures allow, and the tick that entered maintenance for this attempt reset
	 * them: the attempts of the exchange carry them over, so that the job ends after as many as
	 * any step's.
	 *
	 * @param Job $job Database apply or undo.
	 */
	private static function counted( Job $job ): void {
		$failures                                = $job->data['database_exchange_failures'] ?? 0;
		$job->consecutive_failures               = max( $job->consecutive_failures, is_int( $failures ) ? $failures : 0 );
		$job->data['database_exchange_failures'] = $job->consecutive_failures + 1;
	}

	/**
	 * Forgets the maintenance of the job's exchange, as it ends: its entry, whether an admitted
	 * request began its attempt, and the key of the request that the entry sent to the site
	 * itself.
	 *
	 * @param Job $job Database apply or undo.
	 */
	private static function leave( Job $job ): void {
		unset( $job->data['database_maintenance'], $job->data['database_admitted'], $job->data['database_chain'] );
	}

	/**
	 * Whether a request that the maintenance admitted began the attempt of the maintenance that
	 * holds the site now: before its wait it saved that maintenance's entry as its own.
	 *
	 * @param Job $job Database apply or undo.
	 * @return bool Whether the attempt began.
	 */
	private static function begun( Job $job ): bool {
		$entered = $job->data['database_maintenance'] ?? null;
		$begun   = $job->data['database_admitted'] ?? null;
		return ( is_float( $entered ) || is_int( $entered ) ) && ( is_float( $begun ) || is_int( $begun ) ) && (float) $begun === (float) $entered;
	}

	/**
	 * Waits before the exchange for a request that starts the one that runs it, where this
	 * request starts none: a cron service's request to a site that does not request itself, for
	 * example, or to one whose requests to itself have not been seen to arrive during the job yet.
	 * The site does not go into maintenance for it. The job says so once, with what is known of the
	 * site's requests to itself, and ends after WAIT seconds without one (end_of_wait(), which the
	 * tick asks before it asks for a driver). Where one of those requests arrives meanwhile, the
	 * next tick takes the site into maintenance (swap()).
	 *
	 * @param Job       $job Active apply or undo, in the step of its exchange.
	 * @param bool|null $requests What the entry found of the site's requests to itself: false where it does not request itself, null where none arrived during the job yet.
	 * @return bool Always false: the swap has not finished.
	 */
	private function wait_for_driver( Job $job, ?bool $requests ): bool {
		$now   = $this->clock->now()[0];
		$since = $job->data['database_waiting_since'] ?? null;
		if ( ! is_int( $since ) || $since > $now ) {
			$job->data['database_waiting_since'] = $now;
			$this->jobs->log( $job )->write(
				'info',
				false === $requests
					? 'The database exchange waits for the Restores tab, open in the browser that confirmed it, or for "wp backups-for-restic tick" at a terminal: the site does not request itself, and no other request starts the one that runs the exchange. The site stays up meanwhile.'
					: 'The database exchange waits for the Restores tab, open in the browser that confirmed it, or for "wp backups-for-restic tick" at a terminal: no request that the site sent to itself has arrived during the job yet, and no other request starts the one that runs the exchange. The site stays up meanwhile.',
				[ 'until' => $now + self::WAIT ]
			);
		}
		return false;
	}

	/**
	 * Ends a job whose wait for a request that can run its exchange (wait_for_driver()) lasted
	 * WAIT seconds, before the tick asks for a driver: the page, the command and the operator were
	 * told that it ends after that, so a driver that comes later starts nothing, as the tab that
	 * confirmed it opened again an hour later on a site where nothing else ticked the job. Until
	 * 2026-11-30 only a tick without a driver looked at the wait, and such a tick took the site into
	 * maintenance and exchanged.
	 *
	 * @param Job $job Database apply or undo at its exchange, outside maintenance.
	 * @throws JobConflict With the code database_exchange_unadmitted where the wait is over.
	 */
	private function end_of_wait( Job $job ): void {
		$now   = $this->clock->now()[0];
		$since = $job->data['database_waiting_since'] ?? null;
		if ( ! is_int( $since ) || $since > $now || $now - $since < self::WAIT ) {
			return;
		}
		unset( $job->data['database_waiting_since'] );
		// None of the requests that the site sent to itself for the job arrived, or the last that it
		// sent for an exchange did not: the next review says so.
		( $this->site->missed )( null, self::since( $job ) );
		JobConflict::raise( 'No request that could run the database exchange came in time; no live table was changed, and the site is up.', [ 'code' => 'database_exchange_unadmitted' ] );
	}

	/**
	 * Where a database apply or undo stands with its exchange, for the page and the command:
	 * waiting, with the site up, for a request that can start the one that runs it; in
	 * maintenance while the request that runs it is on its way; or exchanging, once such a
	 * request began the attempt, which waits for the requests from before maintenance and runs
	 * the exchange.
	 *
	 * @param Job $job Any job.
	 * @return 'waiting'|'maintenance'|'exchanging'|null The state, or null for every other job and step.
	 */
	public static function exchange( Job $job ): ?string {
		if ( ! in_array( $job->type, [ JobType::DatabaseApply, JobType::DatabaseUndo ], true ) || $job->state->is_terminal() || 'swapping_database' !== $job->step ) {
			return null;
		}
		if ( isset( $job->data['database_maintenance'] ) ) {
			return self::begun( $job ) ? 'exchanging' : 'maintenance';
		}
		return isset( $job->data['database_waiting_since'] ) ? 'waiting' : null;
	}

	/**
	 * From when on a request that the site sent to itself counts for a database apply or undo
	 * (Cron::requests_itself()): the moment of its confirmation, to the microsecond and on the
	 * clock of those requests, since one that arrived earlier in the same second, for an earlier
	 * job, says nothing of this one's; for a job that an earlier version confirmed, the second
	 * after the one in which it was created.
	 *
	 * @param Job $job Database apply or undo.
	 * @return float Unix time.
	 */
	public static function since( Job $job ): float {
		$since = $job->data['database_since'] ?? null;
		return is_float( $since ) || is_int( $since ) ? (float) $since : (float) $job->created_at + 1.0;
	}

	/**
	 * Whether a request that the maintenance of the job's exchange admitted is to run its
	 * attempt, which none has begun: the job is a database apply or undo at its exchange, also
	 * in the moment before the tick that put the site into maintenance saved it. A request that
	 * finds the runner busy then asks again (Cron::run()); once an attempt has begun, or the job
	 * went on, it ends.
	 *
	 * @param Job|null $job The job of the maintenance, as stored now, or null if it is gone.
	 * @return bool Whether the job waits for an attempt.
	 */
	public static function awaits_attempt( ?Job $job ): bool {
		return null !== $job && in_array( $job->type, [ JobType::DatabaseApply, JobType::DatabaseUndo ], true ) && ! $job->state->is_terminal() && 'swapping_database' === $job->step && ! self::begun( $job );
	}

	/**
	 * Refreshes this request after an exchange that may have committed and failed afterwards,
	 * as far as it can: the object cache first, which needs no database; what needs it waits
	 * for a session that a later statement opens again.
	 *
	 * @param \Closure():void $refresh WordPress's refresh after an exchange.
	 */
	private static function forget( \Closure $refresh ): void {
		try {
			$refresh();
		} catch ( \Throwable ) {
			// The session may be the one whose reply was lost; the cache was flushed first.
			return;
		}
	}

	/**
	 * Checks that the destination and the confirming administrator still permit the exchange.
	 *
	 * @param ExchangePlan $plan Plan to exchange.
	 * @param int          $user Confirming administrator.
	 * @throws JobConflict If they no longer do.
	 */
	private function permitted( ExchangePlan $plan, int $user ): void {
		if ( $plan->document['prefix'] !== $this->prefix || [] !== ( $this->policy )( $user ) ) {
			JobConflict::raise( 'The destination or confirming administrator no longer permits this exchange.', [ 'code' => 'database_exchange_changed' ] );
		}
	}

	/**
	 * The SHA-256 of the control token that the job's maintenance admits, empty for none.
	 *
	 * @param Job $job Database apply or undo.
	 * @return string Grant.
	 */
	private static function grant( Job $job ): string {
		$grant = $job->data['maintenance_grant'] ?? '';
		return is_string( $grant ) ? $grant : '';
	}

	/**
	 * Reconciles an unknown RENAME outcome before cancellation or error cleanup. A committed
	 * exchange is recorded as completed, including its original 24-hour retention window.
	 * After a lost session the reconciliation waits for a later tick and a new session, and
	 * while the old session still holds its locks, for at most ten minutes. The heartbeat
	 * reconciles from the durable records after that.
	 *
	 * @param Job   $job Current worker.
	 * @param float $deadline End of tick.
	 * @return bool Whether cleanup is complete.
	 * @throws DatabaseFailed If the connected server cannot be identified.
	 * @throws JobConflict If a lock stays held beyond the bound.
	 */
	private function cleanup( Job $job, float $deadline ): bool {
		$this->maintenance->release( $job->id, $this->jobs->directory( $job ) );
		if ( $this->interrupted->offsetExists( $job->id ) ) {
			$this->interrupted->offsetUnset( $job->id );
			return false;
		}
		try {
			return $this->reconcile( $job, $deadline );
		} catch ( DatabaseFailed | JobConflict $error ) {
			$code = $error->context()['code'] ?? null;
			if ( ! in_array( $code, [ ...self::LOST, 1205, 1213, 'database_restore_busy' ], true ) ) {
				throw $error;
			}
			$now   = $this->clock->now()[0];
			$until = $job->data['database_reconcile_until'] ?? null;
			if ( ! is_int( $until ) ) {
				$until                                 = $now + 600;
				$job->data['database_reconcile_until'] = $until;
			}
			if ( $now >= $until ) {
				throw $error;
			}
			return false;
		}
	}

	/**
	 * Records a committed exchange of this job, or removes an unfinished import.
	 *
	 * @param Job   $job Current worker.
	 * @param float $deadline End of tick.
	 * @return bool Whether cleanup is complete.
	 * @throws DatabaseFailed If the connected server cannot be identified.
	 * @throws JobConflict If the owning apply is gone or another session holds its tables.
	 */
	private function reconcile( Job $job, float $deadline ): bool {
		$undo  = JobType::DatabaseUndo === $job->type;
		$owner = $undo ? $this->original( self::field( $job, 'apply' ) ) : $job;
		if ( ! isset( $owner->data['database_owner'] ) ) {
			return true;
		}
		$connection = ( $this->connection )();
		try {
			$generation = DatabaseGeneration::load( $connection, $owner );
		} catch ( DatabaseFailed $error ) {
			if ( 'database_exchange_foreign' !== ( $error->context()['code'] ?? null ) ) {
				throw $error;
			}
			// Nothing on this server belongs to the binding, so nothing is removed or recorded
			// here. A retained window stays as it is; an unfinished import awaits a decision.
			if ( ! isset( $owner->data['retained_until'] ) ) {
				$this->unverified( $owner );
			}
			return true;
		}
		if ( null !== $generation->plan && isset( $job->data['database_swapping_at'] ) && ! isset( $owner->data['database_cleanup_generation'] ) ) {
			$state = $undo ? 'undone' : 'applied';
			if ( ( new TableExchange( $connection ) )->status( $generation->plan ) === $state ) {
				if ( ( $job->result['database_generation'] ?? null ) !== $state || null !== $job->outcome ) {
					$this->swap( $job, $deadline );
					$job->outcome = JobState::Succeeded;
					$job->error   = null;
				}
				return true;
			}
		}
		return $undo || DatabaseGeneration::clean( $connection, $this->jobs, $owner, $deadline, $this->clock->now()[0], false );
	}

	/**
	 * Expires database generations under the directory-specific runner lock. Staging's
	 * short guard serializes undo creation and the durable start of expiry. A generation
	 * whose cleanup fails is reported on its job, and the older ones are still expired. Then
	 * the tables that cleanups left and their jobs name are looked for: uninstall is refused
	 * while one of them is in the connected database (left_refusal()), and the heartbeat lets
	 * the names go where it sees them gone before the end of its tick (left_gone()).
	 *
	 * @param bool  $uninstall Remove owned generations, including active ones.
	 * @param float $deadline End of request.
	 * @return bool Whether all cleanup due in this directory has completed.
	 * @throws PluginException The first cleanup failure, after every other due generation had its turn; for uninstall, a JobConflict with the code database_tables_left while a table that a cleanup left is there.
	 */
	public function expire( bool $uninstall, float $deadline ): bool {
		return $this->staging->guard(
			function () use ( $uninstall, $deadline ): bool {
				$active  = $this->jobs->active();
				$failure = null;
				foreach ( $this->jobs->database_owners() as $job ) {
					if ( ! $uninstall && ( ! $job->state->is_terminal() || ( JobType::DatabaseUndo === $active?->type && ( $active->data['apply'] ?? null ) === $job->id ) ) ) {
						continue;
					}
					$now = $this->clock->now()[0];
					if ( ! $uninstall && is_int( $job->data['retained_until'] ?? null ) && $job->data['retained_until'] > $now && ! isset( $job->data['database_cleanup_generation'] ) ) {
						continue;
					}
					try {
						do {
							$done = DatabaseGeneration::clean( ( $this->connection )(), $this->jobs, $job, $deadline, $now, $uninstall );
							unset( $job->data['database_foreign'] );
							if ( $done ) {
								unset( $job->result['database_cleanup_pending'] );
							}
							$this->jobs->save( $job );
						} while ( ! $done && microtime( true ) < $deadline );
					} catch ( DatabaseFailed $error ) {
						$code = $error->context()['code'] ?? null;
						if ( 'database_binding_unreadable' === $code ) {
							// Recorded also after an earlier generation failed: `??=` would not call it then.
							$refusal   = $this->unreadable( $job, $code, $uninstall );
							$failure ??= $refusal;
						} elseif ( 'database_exchange_foreign' !== $code && DatabaseGeneration::disowned( $this->connection, $job ) ) {
							// The witness names another owner: the record no longer proves its tables.
							// Not asked for a binding of another server, whose load() refuses it first.
							$refusal   = $this->unreadable( $job, 'database_cleanup_unreadable', $uninstall );
							$failure ??= $refusal;
						} elseif ( 'database_exchange_foreign' !== $code ) {
							$this->deferred( $job );
							$failure ??= $error;
						} elseif ( $uninstall ) {
							// The tables are not on this server: uninstall must neither drop nor wait for them.
							DatabaseGeneration::forget( $job );
							$this->jobs->save( $job );
						} else {
							$this->unverified( $job );
						}
					} catch ( PluginException $error ) {
						if ( 'database_cleanup_unreadable' === ( $error->context()['code'] ?? null ) ) {
							$refusal   = $this->unreadable( $job, 'database_cleanup_unreadable', $uninstall );
							$failure ??= $refusal;
						} else {
							$this->deferred( $job );
							$failure ??= $error;
						}
					}
					if ( microtime( true ) >= $deadline ) {
						return null === $failure ? false : throw $failure;
					}
				}
				// After every binding had its turn, so that the names that a cleanup has just
				// recorded count. Uninstall asks only where nothing refused it yet: it is refused
				// either way, and the first refusal says why.
				if ( $uninstall ) {
					$failure ??= $this->left_refusal();
				} else {
					$this->left_gone( $deadline );
				}
				return null === $failure ? true : throw $failure;
			}
		);
	}

	/**
	 * The jobs that name private tables that a cleanup left (JobStore::left_tables()), newest
	 * first, with their names.
	 *
	 * @return list<array{Job,list<string>}> Jobs and names.
	 * @throws StorageFailed If the jobs cannot be listed.
	 */
	private function left_jobs(): array {
		$named = [];
		foreach ( $this->jobs->file_changes() as $job ) {
			$tables = JobStore::left_tables( $job );
			if ( [] !== $tables ) {
				$named[] = [ $job, $tables ];
			}
		}
		return $named;
	}

	/**
	 * Which of the given tables are in the connected database, with one query for all of them. The
	 * query has a limit of its own, the number of the names, each of which is at most one table:
	 * the site's session can carry a row limit (sql_select_limit) from the server's settings or
	 * from code that ran before, and until 2026-11-29 a limit below the number of tables that are
	 * there hid the others, whose names the heartbeat then let go while they were there.
	 *
	 * @param Connection         $connection Current SQL session.
	 * @param array<int, string> $tables Names of private tables, each once.
	 * @return array<string,true> The names of those that are there.
	 * @throws DatabaseFailed If the server cannot list its tables.
	 */
	private static function present( Connection $connection, array $tables ): array {
		$rows    = $connection->rows( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode( ', ', array_map( Session::literal( ... ), $tables ) ) . ') LIMIT ' . count( $tables ) );
		$present = [];
		foreach ( $rows as $row ) {
			if ( is_string( $row['TABLE_NAME'] ?? null ) ) {
				$present[ $row['TABLE_NAME'] ] = true;
			}
		}
		return $present;
	}

	/**
	 * Whether the connected database says of each of these tables, none of which the listing of
	 * its tables showed (present()), that it does not exist (ER_NO_SUCH_TABLE, 1146). The listing
	 * shows only the tables that the session's account has a privilege on: an account whose
	 * grants are on single tables sees none of the others, and the server refuses it a query of
	 * such a table with another error (ER_TABLEACCESS_DENIED_ERROR, 1142), whether or not the
	 * table is there. A query that answers, or fails otherwise, says nothing of the kind, and the
	 * table may be there. Until 2026-11-30 a listing that showed none of them was taken for their
	 * absence. Each table costs a query, so the heartbeat gives the end of its tick: a table
	 * that is not asked about before then is not known to be gone, and a later heartbeat asks
	 * again.
	 *
	 * @param Connection   $connection Current SQL session.
	 * @param list<string> $tables Names of private tables, none of which the listing showed.
	 * @param float|null   $deadline End of the tick, after which no table is asked about; null to ask about every one.
	 * @return bool Whether the server says of every one that it does not exist.
	 */
	private static function gone( Connection $connection, array $tables, ?float $deadline = null ): bool {
		foreach ( $tables as $table ) {
			if ( null !== $deadline && microtime( true ) >= $deadline ) {
				return false;
			}
			try {
				$connection->rows( 'SELECT 1 FROM ' . SqlFormatter::identifier( $table ) . ' LIMIT 0' );
				return false;
			} catch ( DatabaseFailed $refused ) {
				// The connection of the restore side (MysqliConnection, on the site over WordPress's
				// own handle) names the server's error number code. A number under another key,
				// which no connection that reaches this gives, says nothing either.
				if ( 1146 !== ( $refused->context()['code'] ?? null ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Refuses uninstall while a private table that a cleanup left and that its job names is in
	 * the connected database, or may be: deleting the plugin would leave it with no record that
	 * names it. The refusal names the newest such job. Where none of them is there, uninstall
	 * goes on, also where the site is connected to another database or server than the one that
	 * held them: their names are deleted with the plugin's files. The listing counts for every
	 * job, so a table that is seen in the connected database refuses uninstall wherever its
	 * record puts it. A table that the listing does not show is there no longer only where the
	 * server says so (gone()), which it is asked for every job whose tables are not positively
	 * elsewhere (DatabaseGeneration::left_elsewhere()): one whose recorded place is the
	 * connected database and server, one that records none, and one on a server whose UUID
	 * cannot be read, which cannot be told apart from the recorded one. In each of them an
	 * account that cannot see the tables may well be in their database. It is not asked for a
	 * job of another database name or another valid server UUID, or on a MariaDB server:
	 * absence from another place proves nothing either way, and an account whose grants are on
	 * single tables gets 1142 for any table that it has no grant on, so asking about the tables
	 * of another place refused uninstall there, where it goes on. Until 2026-11-30 such an
	 * account, which sees none of the tables, let uninstall go on while they were here. Until
	 * 2026-11-29 uninstall refused only while the binding of such tables was there, which the
	 * heartbeat's expiry forgets in the save that names them.
	 *
	 * @return JobConflict|null The refusal, with the job and the code database_tables_left, or null.
	 * @throws DatabaseFailed If the server cannot list its tables.
	 * @throws StorageFailed If the jobs cannot be listed.
	 */
	private function left_refusal(): ?JobConflict {
		$named = $this->left_jobs();
		if ( [] === $named ) {
			return null;
		}
		$connection = ( $this->connection )();
		$present    = self::present( $connection, array_unique( array_merge( ...array_column( $named, 1 ) ) ) );
		$facts      = ( new SwapCatalog( $connection ) )->facts();
		foreach ( $named as [ $job, $tables ] ) {
			if ( [] !== array_intersect_key( array_flip( $tables ), $present ) || ( ! DatabaseGeneration::left_elsewhere( $facts, $job ) && ! self::gone( $connection, $tables ) ) ) {
				return new JobConflict(
					'Private tables that the cleanup of a database restore left are still in the database.',
					[
						'job'  => $job->id,
						'code' => 'database_tables_left',
					]
				);
			}
		}
		return null;
	}

	/**
	 * Lets the names of the tables that a cleanup left go once the heartbeat has seen that none
	 * of them is in the database and on the server that held them (DatabaseGeneration::
	 * left_place()), so that the job history can prune their job again: the job records when.
	 * A job whose tables were in another database or on another server keeps their names, since
	 * absence from here proves nothing, and so does every job where the server cannot be asked
	 * now, or does not say that its tables are gone (gone()): a later heartbeat looks again. So
	 * does a job that the look does not reach before the end of the tick: a table that the
	 * listing does not show costs a query of its own, and until 2026-11-30 the look asked about
	 * all of them however long that took, under the runner lock.
	 *
	 * @param float $deadline End of the tick.
	 * @throws StorageFailed If the jobs cannot be listed or a job cannot be saved.
	 */
	private function left_gone( float $deadline ): void {
		$named = $this->left_jobs();
		if ( [] === $named ) {
			return;
		}
		try {
			$connection = ( $this->connection )();
			$facts      = ( new SwapCatalog( $connection ) )->facts();
			$place      = [
				'database' => $facts['database'],
				'server'   => $facts['uuid'],
			];
			$here       = $facts['mariadb'] ? [] : array_filter( $named, static fn ( array $entry ): bool => DatabaseGeneration::left_place( $entry[0] ) === $place );
			if ( [] === $here ) {
				return;
			}
			$present = self::present( $connection, array_unique( array_merge( ...array_column( $here, 1 ) ) ) );
		} catch ( DatabaseFailed ) {
			return;
		}
		foreach ( $here as [ $job, $tables ] ) {
			if ( microtime( true ) >= $deadline ) {
				return;
			}
			if ( [] !== array_intersect_key( array_flip( $tables ), $present ) || ! self::gone( $connection, $tables, $deadline ) ) {
				continue;
			}
			$job->data['database_left_done'] = [
				'at'   => $this->clock->now()[0],
				'user' => 0,
				'via'  => 'heartbeat',
			];
			$this->jobs->save( $job );
			$this->jobs->log( $job )->write( 'info', 'The private tables that the cleanup left are no longer in the database: the job no longer names them.' );
		}
	}

	/**
	 * Reports once on the owning job that its cleanup failed and the heartbeat retries.
	 * One stuck generation must not keep older ones from expiring.
	 *
	 * @param Job $job Owning apply.
	 */
	private function deferred( Job $job ): void {
		if ( true !== ( $job->result['database_cleanup_pending'] ?? false ) ) {
			$job->result['database_cleanup_pending'] = true;
			$job->warn( 'Database generation cleanup is overdue. Restore the original database connection and permissions so that the heartbeat can finish.' );
			$this->jobs->save( $job );
			$this->jobs->log( $job )->write( 'warning', 'Database generation cleanup was deferred.', [ 'code' => 'database_exchange_cleanup' ] );
		}
	}

	/**
	 * Records once on the owning job that its cleanup cannot go on because its record cannot
	 * be read: the binding (database_binding_unreadable), or how far the cleanup got
	 * (database_cleanup_unreadable). The record was changed outside the plugin, so no later
	 * heartbeat gets further, and the binding cannot be discarded either: its tables may be on
	 * this server. The mark (`database_unreadable`) lets every other job start again, as for a
	 * binding of another server (JobStore::require_idle()), while a new database apply waits
	 * (blockers()); the warning, which the limit of a job's warnings keeps, says what is the case
	 * and how to end it by hand. Uninstall is refused with the job and the code: deleting the
	 * plugin would leave the tables on the server with no record that names them. Until
	 * 2026-11-28 such a cleanup was deferred like one that met a database failure: an
	 * interrupted import held every new job for good, and its warning sent the administrator to
	 * the database connection. A cleanup that an earlier heartbeat deferred for a database
	 * failure (`database_cleanup_pending`) is pending no longer: no later heartbeat gets further,
	 * and until 2026-11-29 the job kept saying that its cleanup was pending, also where the mark
	 * was there already.
	 *
	 * @param Job    $owner Owning apply.
	 * @param string $code database_binding_unreadable or database_cleanup_unreadable.
	 * @param bool   $uninstall Whether uninstall asked for the cleanup.
	 * @return JobConflict|null The refusal of uninstall, or null.
	 */
	private function unreadable( Job $owner, string $code, bool $uninstall ): ?JobConflict {
		$pending = isset( $owner->result['database_cleanup_pending'] );
		unset( $owner->result['database_cleanup_pending'] );
		if ( ! isset( $owner->data['database_unreadable'] ) ) {
			$owner->data['database_unreadable'] = $this->clock->now()[0];
			$owner->warn_kept( $this->unreadable_warning( $owner, $code ) );
			$this->jobs->save( $owner );
			$this->jobs->log( $owner )->write( 'warning', 'database_cleanup_unreadable' === $code ? 'The cleanup of the database restore cannot go on: its record cannot be read or no longer matches its tables.' : 'The cleanup of the database restore cannot go on: its record cannot be read.', [ 'code' => $code ] );
		} elseif ( $pending ) {
			$this->jobs->save( $owner );
		}
		return $uninstall ? new JobConflict(
			'The record of the private tables of a database restore cannot be read.',
			[
				'job'  => $owner->id,
				'code' => $code,
			]
		) : null;
	}

	/**
	 * What the warning of unreadable() says: what is the case, and how to end it. The way that
	 * drops nothing comes first: an unchanged copy of the job document, put back, lets the
	 * heartbeat's cleanup go on. Otherwise a database administrator drops by hand only the tables
	 * that they have verified to be this restore's, and the job's folder is moved out of jobs/.
	 * Where the binding can be read, the warning names every table that it can own; otherwise it
	 * says how to find them: by their names, with the token where the record has one of its form.
	 * The ownership comment is no way to find them: the site's earlier tables that an applied
	 * exchange retains keep their own comments, and the comment of another restore's tables has
	 * the same beginning. Until 2026-11-29 the warning said to find them by their names and their
	 * comment, and a search by the comment missed the whole earlier database.
	 *
	 * @param Job    $owner Owning apply.
	 * @param string $code database_binding_unreadable or database_cleanup_unreadable.
	 * @return string Warning.
	 */
	private function unreadable_warning( Job $owner, string $code ): string {
		$after   = 'Backups and other jobs go on; no other database restore can start, and the plugin cannot be deleted, while this job holds the record. If you have an unchanged copy of this job\'s document, job.json in its folder under jobs/ in the private working directory, put it back: the heartbeat then goes on removing the tables itself and drops nothing that it cannot prove. Otherwise, once a database administrator has dropped by hand only the tables that they have verified to be this restore\'s, move this job\'s folder, which has its ID as its name, out of jobs/ and keep that copy.';
		$kept    = 'Those whose names end in _b and a number are the site\'s earlier tables that an applied exchange kept for its undo, with the site\'s own comments; the others carry an ownership comment that begins with backups-for-restic-restore/1: and the restore\'s token, unless it was changed since.';
		$binding = null;
		if ( 'database_cleanup_unreadable' === $code ) {
			try {
				// Only the names are derived, from a binding that load() accepted: the cleanup that
				// was refused has just used a connection, which may not open again.
				$binding = DatabaseGeneration::names( ( $this->connection )(), $owner );
			} catch ( DatabaseFailed ) {
				$binding = null;
			}
		}
		if ( null !== $binding ) {
			return sprintf( 'The record of the cleanup of the private tables of this database restore cannot be read or no longer matches those tables: its job document was changed outside the plugin, how far the cleanup got, the generation that it removes or the owner that the comments of the tables name, or its witness, the table whose name ends in _p, _a or _u and that says which of the tables are live, was converted to another engine, so the heartbeat cannot go on removing them, and their binding cannot be discarded. If the witness was converted, convert it back to InnoDB, which keeps its comment: the heartbeat then goes on removing the tables itself. %1$s %2$s Its private tables in the database %3$s are those of these that exist: %4$s', $after, $kept, self::printable( $binding['database'] ), implode( ', ', $binding['tables'] ) );
		}
		$data  = is_array( $owner->data['database_owner'] ?? null ) ? $owner->data['database_owner'] : [];
		$token = is_string( $data['token'] ?? null ) && 1 === preg_match( '/\A[0-9a-f]{32}\z/', $data['token'] ) ? $data['token'] : null;
		$names = null === $token ? 'Their names begin with _bfr_r_ or bfr_r_ and the token of this restore, 32 characters, which its record no longer gives: leave alone the tables of every token that another stored job names, a rehearsal\'s or another database restore\'s, since their own cleanups remove them.' : sprintf( 'Their names begin with _bfr_r_%1$s_ or bfr_r_%1$s_.', $token );
		return sprintf( 'The record of the private tables of this database restore cannot be read: its job document was changed or damaged outside the plugin, so the heartbeat cannot remove those tables, and their binding cannot be discarded. %1$s A database administrator finds them on the server that holds them by their names: %2$s %3$s', $after, $names, $kept );
	}

	/**
	 * Records once that the connected server positively is not the one holding the owning
	 * job's private tables. Other jobs go on; only a new database apply waits for the
	 * administrator to remove those tables there and discard the binding.
	 *
	 * @param Job $owner Owning apply.
	 */
	private function unverified( Job $owner ): void {
		if ( isset( $owner->data['database_foreign'] ) ) {
			return;
		}
		$owner->data['database_foreign'] = $this->clock->now()[0];
		$owner->warn( sprintf( 'The private tables of this database restore are on another database server or in another database. Review the discard of its binding on the Restores tab, or run "wp backups-for-restic database-discard %s": both show the database, the server UUID and the table names, and confirming forgets the binding and drops nothing. Drop the tables by hand only where you can verify them.', $owner->id ) );
		$this->jobs->save( $owner );
		$this->jobs->log( $owner )->write( 'warning', 'The database restore binding belongs to another server or database.', [ 'code' => 'database_exchange_foreign' ] );
	}

	/**
	 * Checks whether the owning apply exposes an undo window at this time.
	 *
	 * @param Job $job Candidate apply.
	 * @param int $now Eligibility time.
	 * @return bool Whether its original generation is still available for review.
	 */
	private function eligible( Job $job, int $now ): bool {
		return $job->state->is_terminal() && 'applied' === ( $job->data['database_generation'] ?? null ) && is_int( $job->data['retained_until'] ?? null ) && $job->data['retained_until'] > $now && ! isset( $job->data['database_cleanup_generation'] );
	}

	/**
	 * Loads the owning apply by its validated job identifier.
	 *
	 * @param string $id Owner ID.
	 * @return Job Original apply.
	 * @throws JobConflict If the owner is unavailable.
	 */
	private function original( string $id ): Job {
		$owner = $this->jobs->get( $id );
		if ( null === $owner || JobType::DatabaseApply !== $owner->type ) {
			JobConflict::raise( 'The database apply that owns the recovery window is unavailable.', [ 'code' => 'database_exchange_changed' ] );
		}
		return $owner;
	}

	/**
	 * Requires approval of this exact applicable plan.
	 *
	 * @param Preview $preview Current preview.
	 * @param string  $digest User's confirmed SHA-256.
	 * @throws JobConflict If staging, policy, live schema or the account changed.
	 */
	private static function confirmed( array $preview, string $digest ): void {
		if ( ! $preview['applicable'] || ! hash_equals( $preview['digest'], $digest ) ) {
			JobConflict::raise( 'The reviewed database plan changed or has unresolved compatibility blockers.', [ 'code' => 'database_exchange_changed' ] );
		}
	}

	/**
	 * The capabilities that the review checked for the approving administrator, from the job,
	 * with this plugin's path and the other copies of this plugin that the review found in the
	 * list of active plugins of the generation that becomes live, which the exchange leaves out
	 * of it. A job confirmed before the review compared the roles and plugins
	 * of both generations has none and has to be reviewed again. So does one whose capabilities
	 * are no longer those that the site requires: a filter of the backup capability may have
	 * changed since the review, and the exchange checks the administrator under the other
	 * generation's roles with the capabilities that it gets here.
	 *
	 * @param Job $job Database apply or undo.
	 * @return Continuity What the exchange has to leave working.
	 * @throws JobConflict If the job lacks valid capabilities or the site requires others now.
	 */
	private function continuity( Job $job ): Continuity {
		try {
			// A job confirmed before the review named other copies of this plugin has none stored:
			// the exchange then finds any such copy changed since the review.
			$reviewed = Continuity::of( $job->data['capabilities'] ?? null, $this->site->plugin, $job->data['plugin_copies'] ?? [] );
		} catch ( InvalidArgument ) {
			JobConflict::raise( 'This database change was confirmed before its review compared the roles and active plugins of both generations.', [ 'code' => 'database_exchange_changed' ] );
		}
		try {
			$required = $this->site->continuity()->capabilities;
		} catch ( InvalidArgument ) {
			$required = [];
		}
		sort( $required, SORT_STRING );
		$checked = $reviewed->capabilities;
		sort( $checked, SORT_STRING );
		if ( $required !== $checked ) {
			JobConflict::raise( 'The capabilities that a database restore requires changed after the review.', [ 'code' => 'database_exchange_changed' ] );
		}
		return $reviewed;
	}

	/**
	 * Reads a required private job field.
	 *
	 * @param Job    $job Database worker.
	 * @param string $name Required key.
	 * @return string Stored string.
	 * @throws FormatException If required state was lost.
	 */
	private static function field( Job $job, string $name ): string {
		$value = $job->data[ $name ] ?? null;
		if ( ! is_string( $value ) || '' === $value ) {
			throw new FormatException( 'The database restore job lost a required field.' );
		}
		return $value;
	}

	/**
	 * Reads the original confirming WordPress user identifier.
	 *
	 * @param Job $job Worker job.
	 * @return int Authenticated administrator that confirmed this job.
	 * @throws FormatException If the administrator binding is absent.
	 */
	private static function user( Job $job ): int {
		$user = $job->data['user'] ?? null;
		if ( ! is_int( $user ) || $user < 1 ) {
			throw new FormatException( 'The database restore requires a specific confirming administrator.' );
		}
		return $user;
	}

	/**
	 * Validates the stored schema or physical ID mapping.
	 *
	 * @param mixed $data Decoded site names mapped to native IDs or schema digests.
	 * @return array<string,string> Bindings.
	 * @throws FormatException If the stored target mapping is malformed.
	 */
	private static function strings( mixed $data ): array {
		if ( ! is_array( $data ) ) {
			throw new FormatException( 'The saved database review has no live identity mapping.' );
		}
		$out = [];
		foreach ( $data as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) ) {
				throw new FormatException( 'The saved database review contains an invalid live identity.' );
			}
			$out[ $key ] = $value;
		}
		return $out;
	}
}
