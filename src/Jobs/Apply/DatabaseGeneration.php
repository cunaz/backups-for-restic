<?php
/**
 * Durable ownership and retention of database restore generations.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Jobs\Apply;

use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\ExchangePlan;
use BackupsForRestic\Database\Restore\OwnedTables;
use BackupsForRestic\Database\Restore\SwapCatalog;
use BackupsForRestic\Database\Restore\TableExchange;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;

defined( 'ABSPATH' ) || exit;

/**
 * A validated operation belongs to a single MySQL server, schema and random namespace.
 *
 * @phpstan-import-type Facts from SwapCatalog
 */
final readonly class DatabaseGeneration {

	public const int WINDOW = 86400;

	/** A MySQL server UUID as SHOW VARIABLES reports it. */
	public const string UUID = '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/';

	/**
	 * A database name or table prefix of the form that the exchange takes: the review of an apply
	 * refuses a database of another name (`dictionary_names`, SwapCatalog::simple()), so a binding
	 * never names one, and a saved exchange plan has this form (ExchangePlan::load()).
	 */
	public const string NAME = '/\A[A-Za-z0-9_]{1,64}\z/';

	/**
	 * Keeps the validated durable ownership binding.
	 *
	 * @param OwnedTables       $owned Generated names.
	 * @param int               $count Verified source table count.
	 * @param string            $prefix Original WP prefix.
	 * @param ExchangePlan|null $plan Full native identity map, saved before changing comments.
	 */
	private function __construct( public OwnedTables $owned, public int $count, public string $prefix, public ?ExchangePlan $plan ) {
	}

	/**
	 * Verifies the server UUID before looking up *or forgetting* retained objects. A
	 * failover to an identically named empty database cannot complete cleanup by mistake.
	 * A server that names itself differently, a MariaDB server or another database is
	 * reported with the code database_exchange_foreign; a server without a readable UUID
	 * cannot be told apart and is reported without it. A binding whose fields are not those that
	 * the plugin saves, whose saved identity is missing or malformed, whose token or fingerprint
	 * cannot name its tables, or whose saved exchange plan is not one that the plugin saves for
	 * them, is reported with the code database_binding_unreadable, before the server is asked:
	 * nothing can tell where its tables are (readable()). Until 2026-11-28 a binding of fields
	 * that the plugin does not save (another version, a count that is not an integer) was refused
	 * with a FormatException instead, which ended every backup of all tables beside it. Until
	 * 2026-11-27 the plan was compared with the connected server, and only for a binding of that
	 * server: one whose owner named another database than its plan counted as another
	 * database's where the plan's was connected, and its discard would have forgotten both. A
	 * caller that has read the identity of the server for its own answer passes it, so that one
	 * reading decides both: the review of a discard read it twice until 2026-11-28, and a
	 * connection that answered the first reading and failed the second ended that review as a
	 * database failure, or as a record that cannot be read where the second answer named no
	 * database.
	 *
	 * @param Connection $connection Current SQL connection.
	 * @param Job        $job Owning apply.
	 * @param Facts|null $facts Identity of the connected server that the caller read (SwapCatalog::facts()), or null to ask it here.
	 * @return self Validated ownership binding.
	 * @throws DatabaseFailed If this is a different server or database, or the record cannot be read.
	 */
	public static function load( Connection $connection, Job $job, ?array $facts = null ): self {
		if ( ! self::readable( $job ) ) {
			DatabaseFailed::raise( 'The record of the database restore does not say where its private tables are: its fields, the identity of their server and database or their names are lost, or its saved exchange plan is not one that the plugin saves for them.', [ 'code' => 'database_binding_unreadable' ] );
		}
		$data    = self::binding( $job );
		$facts ??= ( new SwapCatalog( $connection ) )->facts();
		$place   = self::place( $facts, $job );
		if ( 'here' !== $place ) {
			DatabaseFailed::raise( 'The database restore belongs to another server or database. Reconnect its original database to recover its private tables.', 'foreign' === $place ? [ 'code' => 'database_exchange_foreign' ] : [] );
		}
		$owned = new OwnedTables( $connection, $data['prefix'], $data['fingerprint'], $data['token'] );
		// A plan that is there names this server, this database and the binding's prefix and count (planned()).
		return new self( $owned, $data['count'], $data['prefix'], isset( $job->data['exchange_plan'] ) ? ExchangePlan::load( $job->data['exchange_plan'], $owned, $data['prefix'] ) : null );
	}

	/**
	 * Where the private tables of a binding are, by the identity of the connected server, as
	 * load() decides it: on this server and in this database (`here`); positively elsewhere
	 * (`foreign`: a MariaDB server, another database name, or another valid server UUID); or
	 * not to be told (`unknown`: a server without a readable UUID cannot be told apart from the
	 * original one, and a binding whose saved identity is missing or malformed names no server
	 * to tell this one apart from). Nothing is asked of the database: one identity serves every
	 * binding.
	 *
	 * @param Facts $facts Identity of the connected server (SwapCatalog::facts()).
	 * @param Job   $job Owning apply.
	 * @return 'here'|'foreign'|'unknown' Place.
	 * @throws FormatException If the filesystem document is corrupted.
	 */
	public static function place( array $facts, Job $job ): string {
		$saved = self::identity( self::binding( $job ) );
		if ( null === $saved ) {
			return 'unknown';
		}
		if ( ! $facts['mariadb'] && $facts['uuid'] === $saved['uuid'] && $facts['database'] === $saved['database'] ) {
			return 'here';
		}
		// Not here: in the same database of a MySQL server, only another valid server UUID is a fact.
		return $facts['mariadb'] || $facts['database'] !== $saved['database'] || 1 === preg_match( self::UUID, $facts['uuid'] ) ? 'foreign' : 'unknown';
	}

	/**
	 * Whether the record of a binding can be read as the plugin saves it: its fields, the
	 * identity of the server and the database that held its private tables when it was made, a
	 * server UUID and a database name of the form that the exchange takes (NAME), the token and
	 * fingerprint that name those tables, and a saved exchange plan, if there is one, that the
	 * plugin saves for them: one of their prefix, server and database, with as many tables
	 * (planned()). Where it cannot, it was changed outside the plugin, and where its tables are
	 * cannot be told: load() refuses it with database_binding_unreadable, and place() calls one
	 * without its identity unknown.
	 *
	 * @param Job $job Owning apply.
	 * @return bool Whether the record can be read.
	 */
	public static function readable( Job $job ): bool {
		try {
			$data = self::binding( $job );
		} catch ( FormatException ) {
			return false;
		}
		$saved = self::identity( $data );
		return null !== $saved && OwnedTables::valid( $data['fingerprint'], $data['token'] ) && self::planned( $job, $saved, $data['prefix'], $data['count'] );
	}

	/**
	 * Whether the saved exchange plan of a binding, if there is one, is one that the plugin saves
	 * for it: a document that ExchangePlan::load() takes for the binding's prefix, checked
	 * without a server (ExchangePlan::checked()), which names the binding's database and server
	 * and as many tables. The plugin saves a plan only for a binding that load() accepted, with
	 * the identity of the server that it asked then and the binding's prefix, which the source of
	 * the apply must have (DatabaseChanges::source()), and its tables are those of that prefix,
	 * the WordPress state tables among them. A plan of another kind was changed outside the
	 * plugin, and so was a binding beside it: neither says where the private tables are. The
	 * prefix decides by its first character whether their names begin with `_bfr_r_` or
	 * `bfr_r_` (OwnedTables), so a plan of another prefix was made for tables of other names than
	 * those that the binding gives. Until 2026-11-28 the prefix was not compared, and until the
	 * review of that change the plan's tables were not checked here but only by load() on the
	 * binding's own server: on another server, the review of a discard listed the names of the
	 * binding's prefix while the plan, or its tables, were those of another, and the discard
	 * forgot both; on its own server such a record was refused by the plan's own check, which
	 * ended every backup of all tables, and a new database apply did not wait for it.
	 *
	 * @param Job                                $job Owning apply.
	 * @param array{database:string,uuid:string} $saved Saved identity of the binding (identity()).
	 * @param string                             $prefix Saved table prefix of the binding.
	 * @param int                                $count Saved number of tables of the binding.
	 * @return bool Whether there is no plan, or one that agrees with the binding.
	 */
	private static function planned( Job $job, array $saved, string $prefix, int $count ): bool {
		if ( ! isset( $job->data['exchange_plan'] ) ) {
			return true;
		}
		try {
			$plan = ExchangePlan::checked( $job->data['exchange_plan'], $prefix );
		} catch ( FormatException ) {
			return false;
		}
		return $saved['database'] === $plan['database'] && $saved['uuid'] === $plan['uuid'] && count( $plan['pairs'] ) === $count;
	}

	/**
	 * The saved identity of a binding, or null where it is missing or malformed: a server UUID,
	 * and a database name of the form that the exchange takes (NAME). The apply saves the name of
	 * the database that its review found, and that review refuses a database of another name, so
	 * a name such as `site/` beside `site` was changed outside the plugin. Until 2026-11-28 any
	 * name that was not empty was taken, and such a name made place() call a binding of the
	 * connected database another database's: its discard was offered for the tables here.
	 *
	 * @param array<string,mixed> $data Saved binding (binding()).
	 * @return array{database:string,uuid:string}|null Database name and server UUID.
	 */
	private static function identity( array $data ): ?array {
		$database = $data['database'] ?? null;
		$uuid     = $data['uuid'] ?? null;
		if ( ! is_string( $database ) || 1 !== preg_match( self::NAME, $database ) || ! is_string( $uuid ) || 1 !== preg_match( self::UUID, $uuid ) ) {
			return null;
		}
		return [
			'database' => $database,
			'uuid'     => $uuid,
		];
	}

	/**
	 * Validates the saved ownership fields without asking the database.
	 *
	 * @param Job $job Owning apply.
	 * @return array{version:1,prefix:string,fingerprint:string,token:string,count:int,database?:mixed,uuid?:mixed} Saved binding.
	 * @throws FormatException If the filesystem document is corrupted.
	 */
	private static function binding( Job $job ): array {
		$data = $job->data['database_owner'] ?? null;
		if ( JobType::DatabaseApply !== $job->type || ! is_array( $data ) || 1 !== ( $data['version'] ?? null ) || ! is_string( $data['prefix'] ?? null ) || 1 !== preg_match( self::NAME, $data['prefix'] ) || ! is_string( $data['fingerprint'] ?? null ) || ! is_string( $data['token'] ?? null ) || ! is_int( $data['count'] ?? null ) || $data['count'] < 1 || $data['count'] > SwapCatalog::MAX_TABLES ) {
			throw new FormatException( 'The database restore lost its saved table ownership.' );
		}
		return $data;
	}

	/**
	 * Names every private table the binding can own, for a database administrator who has
	 * to remove them by hand on the server that holds them. Nothing is asked of the
	 * connected database; none of these names starts with the site's table prefix. The saved
	 * table prefix and fingerprint come with them: the names show of the prefix only whether it
	 * begins with an underscore, and nothing of the fingerprint, which is in the comment that
	 * proves a table to be the restore's copy (OwnedTables), so that a review can cover both.
	 *
	 * @param Connection $connection Any SQL session; only the names are derived.
	 * @param Job        $job Owning apply.
	 * @return array{database:string,server:string,tables:list<string>,prefix:string,fingerprint:string} Where the tables are, their names, and the binding's saved prefix and fingerprint.
	 * @throws FormatException If the filesystem document is corrupted.
	 */
	public static function names( Connection $connection, Job $job ): array {
		$data   = self::binding( $job );
		$owned  = new OwnedTables( $connection, $data['prefix'], $data['fingerprint'], $data['token'] );
		$tables = [ $owned->marker( 'prepared' ), $owned->marker( 'applied' ), $owned->marker( 'undone' ) ];
		for ( $number = 0; $number < $data['count']; ++$number ) {
			$tables[] = $owned->shadow( $number );
			$tables[] = $owned->retained( $number );
		}
		return [
			'database'    => is_string( $data['database'] ?? null ) ? $data['database'] : '',
			'server'      => is_string( $data['uuid'] ?? null ) ? $data['uuid'] : '',
			'tables'      => $tables,
			'prefix'      => $data['prefix'],
			'fingerprint' => $data['fingerprint'],
		];
	}

	/**
	 * Removes the binding and everything derived from it from the job document.
	 *
	 * @param Job $job Owning apply.
	 */
	public static function forget( Job $job ): void {
		unset( $job->data['database_owner'], $job->data['database_cleanup'], $job->data['database_cleanup_generation'], $job->data['exchange_plan'], $job->data['database_generation'], $job->data['retained_until'], $job->data['database_foreign'], $job->data['database_unreadable'], $job->data['database_undo_attempt'] );
	}

	/**
	 * Obtains a verified swap plan for operations after shadow import.
	 *
	 * @return ExchangePlan Persisted physical identities.
	 * @throws FormatException If the apply did not finish preparing its tables.
	 */
	public function exchange(): ExchangePlan {
		return $this->plan ?? throw new FormatException( 'The database restore has no durable exchange plan.' );
	}

	/**
	 * Records the actual outcome, recovered from the physical witness. On undo the entire
	 * replaced live generation is retained, including intervening posts, users and options.
	 *
	 * @param Job    $owner Original apply, possibly the current worker.
	 * @param Job    $worker Apply or undo worker.
	 * @param string $state Applied or undone.
	 * @throws FormatException If the durable pre-exchange timestamp was lost.
	 */
	public static function record( Job $owner, Job $worker, string $state ): void {
		$at = $worker->data['database_swapping_at'] ?? null;
		if ( ! in_array( $state, [ 'applied', 'undone' ], true ) || ! is_int( $at ) || $at < 1 ) {
			throw new FormatException( 'The database restore lost its recovery timestamp.' );
		}
		if ( 'undone' === $state ) {
			unset( $owner->data['database_undo_attempt'] );
		}
		// No end where the window does not fit into an integer after a time that only a change of
		// the job document leaves: until 2026-11-28 it was a float that no later reading took.
		$until                                 = JobStore::later( $at, self::WINDOW );
		$owner->data['database_generation']    = $state;
		$owner->data['retained_until']         = $until;
		$worker->result['database_generation'] = $state;
		$worker->result['retained_until']      = $until;
		$worker->result['database_tables']     = is_array( $owner->data['database_owner'] ?? null ) && is_int( $owner->data['database_owner']['count'] ?? null ) ? $owner->data['database_owner']['count'] : 0;
		$worker->result['restore']             = is_string( $owner->data['restore'] ?? null ) ? $owner->data['restore'] : '';
	}

	/**
	 * Uses a rebuilt witness under its new identity, recognised by its ownership comment.
	 * Without this, every status read and the final DROP would refuse or miss it for ever.
	 *
	 * @param JobStore      $jobs Directory-local store.
	 * @param Job           $job Owning apply.
	 * @param TableExchange $exchange Exchange on the verified server.
	 * @param ExchangePlan  $plan Saved plan.
	 * @return ExchangePlan The plan to clean up with.
	 */
	private static function witness( JobStore $jobs, Job $job, TableExchange $exchange, ExchangePlan $plan ): ExchangePlan {
		$rebound = $exchange->rebound_witness( $plan );
		if ( null === $rebound ) {
			return $plan;
		}
		$job->data['exchange_plan'] = $rebound->document;
		$job->warn( 'The witness table of this database restore was rebuilt, for example by OPTIMIZE TABLE, and has a new physical identity. It was recognised by its ownership comment and is used under the new identity.' );
		$jobs->save( $job );
		$jobs->log( $job )->write( 'warning', 'The database exchange witness was rebuilt.', [ 'code' => 'database_exchange_rebuilt' ] );
		return $rebound;
	}

	/**
	 * Records an undo that committed although its request lost the reply, from the attempt
	 * that the undo saved on the owner before its RENAME. The undo job, if it still exists,
	 * shows the recovered outcome as well. Without that attempt nothing is recorded. The
	 * owner gives up the attempt only after the worker was saved, and a worker that already
	 * shows the outcome is left as it is, so a failed save repeats the whole recovery once.
	 *
	 * @param JobStore $jobs Directory-local store.
	 * @param Job      $owner Original apply.
	 */
	private static function undone( JobStore $jobs, Job $owner ): void {
		$attempt = $owner->data['database_undo_attempt'] ?? null;
		$at      = is_array( $attempt ) ? ( $attempt['at'] ?? null ) : null;
		if ( ! is_int( $at ) || $at < 1 ) {
			return;
		}
		$until  = JobStore::later( $at, self::WINDOW );
		$worker = is_string( $attempt['job'] ?? null ) ? $jobs->get( $attempt['job'] ) : null;
		if ( null !== $worker && JobType::DatabaseUndo === $worker->type && $worker->state->is_terminal() && ( 'undone' !== ( $worker->result['database_generation'] ?? null ) || $until !== ( $worker->result['retained_until'] ?? null ) ) ) {
			$worker->result['database_generation'] = 'undone';
			$worker->result['retained_until']      = $until;
			$worker->warn( 'The database undo had committed although its request lost the reply; the heartbeat recorded it.' );
			$jobs->save( $worker );
		}
		$owner->data['database_generation'] = 'undone';
		$owner->data['retained_until']      = $until;
		unset( $owner->data['database_undo_attempt'] );
		$jobs->save( $owner );
	}

	/**
	 * Whether the record of how far the cleanup of a readable binding got is one that the plugin
	 * saves: no cursor, or one from the first table to the witness, which comes after the
	 * binding's tables (its count), and no generation of the cleanup, or one of the three that an
	 * exchange has. The call of clean() that passes the witness forgets the binding in the same
	 * save, so no cursor beyond it is ever saved. A record of another value was changed outside
	 * the plugin: clean() refuses it with database_cleanup_unreadable, and a new database apply
	 * waits with that code (DatabaseChanges::blockers()).
	 *
	 * @param Job $job Owning apply, whose binding readable() accepts.
	 * @return bool Whether its cleanup can go on from its record.
	 */
	public static function cleanable( Job $job ): bool {
		$count  = is_array( $job->data['database_owner'] ?? null ) ? ( $job->data['database_owner']['count'] ?? null ) : null;
		$cursor = $job->data['database_cleanup'] ?? 0;
		$phase  = $job->data['database_cleanup_generation'] ?? null;
		return is_int( $count ) && is_int( $cursor ) && $cursor >= 0 && $cursor <= $count && ( null === $phase || in_array( $phase, [ 'prepared', 'applied', 'undone' ], true ) );
	}

	/**
	 * Discards a failed import or expires a completed recovery window. Save the observed
	 * generation before any DROP. A missing final witness can then indicate a lost reply.
	 * Caller holds the runner lock and excludes a racing undo start through Staging::guard.
	 * The saved cursor names the next table to drop, at most the binding's count, which is the
	 * witness: the call that passes it forgets the binding in the same save. A cursor beyond it,
	 * or a generation of the cleanup that an exchange does not have, was changed outside the
	 * plugin and is refused with database_cleanup_unreadable (cleanable()), as is a generation
	 * or a recovery window that the record cannot give where the witness says that the exchange
	 * was made or undone; the expiry then records that on the job, and the job no longer holds
	 * every other one (DatabaseChanges::expire()). Until 2026-11-28 a cursor beyond the count
	 * made the cleanup begin there, drop nothing and forget the binding, whose tables stayed on
	 * the server named nowhere, and the other refusals had no code: they held every new job
	 * where the record was an interrupted import, and pointed at the database connection.
	 *
	 * @param Connection $connection Current, verified server.
	 * @param JobStore   $jobs Directory-local store.
	 * @param Job        $job Owning apply.
	 * @param float      $deadline End of tick.
	 * @param int        $now Current time.
	 * @param bool       $uninstall Also discard a still-valid retention window.
	 * @return bool Whether this request has finished all cleanup that is currently due.
	 * @throws FormatException With the code database_cleanup_unreadable if the record of the cleanup cannot be read.
	 */
	public static function clean( Connection $connection, JobStore $jobs, Job $job, float $deadline, int $now, bool $uninstall ): bool {
		$binding = self::load( $connection, $job );
		$cursor  = $job->data['database_cleanup'] ?? 0;
		if ( ! is_int( $cursor ) || ! self::cleanable( $job ) ) {
			FormatException::raise( 'The record of how far the cleanup of the private tables of this database restore got cannot be read.', [ 'code' => 'database_cleanup_unreadable' ] );
		}
		if ( null === $binding->plan ) {
			$next = $binding->owned->clean( $binding->count, $cursor, $deadline );
		} else {
			$exchange = new TableExchange( $connection );
			$plan     = self::witness( $jobs, $job, $exchange, $binding->plan );
			$phase    = $job->data['database_cleanup_generation'] ?? null;
			if ( null === $phase ) {
				$phase = $exchange->status( $plan );
				if ( 'prepared' !== $phase ) {
					if ( 'applied' === $phase && ! isset( $job->data['database_generation'] ) ) {
						self::record( $job, $job, $phase );
						$jobs->save( $job );
					}
					if ( 'undone' === $phase && 'applied' === ( $job->data['database_generation'] ?? null ) ) {
						self::undone( $jobs, $job );
					}
					if ( ! $uninstall && ( $job->data['database_generation'] ?? null ) !== $phase ) {
						FormatException::raise( 'The database undo result must be reconciled before its retention window can expire.', [ 'code' => 'database_cleanup_unreadable' ] );
					}
					if ( ! $uninstall && ! is_int( $job->data['retained_until'] ?? null ) ) {
						FormatException::raise( 'The database undo deadline must be recovered before its tables can expire.', [ 'code' => 'database_cleanup_unreadable' ] );
					}
					if ( ! $uninstall && $job->data['retained_until'] > $now ) {
						return true;
					}
				}
				$job->data['database_cleanup_generation'] = $phase;
				self::kept( $jobs, $job, $exchange->rebuilt( $plan, $phase ) );
				$jobs->save( $job );
			}
			if ( ! is_string( $phase ) ) {
				FormatException::raise( 'The database cleanup generation is unreadable.', [ 'code' => 'database_cleanup_unreadable' ] );
			}
			$next = $exchange->clean( $plan, $phase, $cursor, $deadline );
			if ( $next > $binding->count ) {
				// A table rebuilt while the cleanup ran over several ticks is named before the
				// binding that leads to it is forgotten.
				self::kept( $jobs, $job, $exchange->rebuilt( $plan, $phase ) );
			}
		}
		if ( $next <= $binding->count ) {
			$job->data['database_cleanup'] = $next;
			return false;
		}
		if ( microtime( true ) >= $deadline ) {
			// The search for what is left does not begin past the tick's end: the next tick repeats
			// the last ordinal, which finds its table gone, and then searches.
			$job->data['database_cleanup'] = $binding->count;
			return false;
		}
		// The names outlive the binding: the job is kept, and uninstall refuses, while they are
		// there (JobStore::left_tables(), DatabaseChanges::expire()).
		self::named( $jobs, $job, self::left( $connection, $jobs, $job, $binding ) );
		self::forget( $job );
		return true;
	}

	/**
	 * Whether the cleanup of a binding failed because it is an exchange whose witness names another
	 * owner: a table under one of the binding's three witness names whose ownership comment, type
	 * or engine is not the binding's (TableExchange::disowned()), as after its recorded fingerprint
	 * was changed outside the plugin or the witness was converted to another engine. The exchange
	 * refuses every status read of such a witness ("occupied by a table that this import does not
	 * own", or "lost its versioned physical state witness" for a witness of another engine, which
	 * the InnoDB dictionary does not list), so no expiry gets further: the cleanup cannot go on
	 * from its record, which the expiry then records once on the job as one whose cleanup record
	 * cannot be read (database_cleanup_unreadable, DatabaseChanges::expire()), and the binding is
	 * kept with every name that it can own. It is not skipped as the cleanup of an import skips a
	 * table of another owner (OwnedTables::clean()): the witness says which generation is live and
	 * which one is retained, and without it nothing can be dropped or told apart. Asked after a
	 * database failure of the cleanup, whatever it said, apart from the refusal of a binding of
	 * another server, which load() refuses here too: a witness of another owner keeps every
	 * later cleanup from going on. A binding without a plan, and one whose witness cannot be asked
	 * about, answer no, and the failure stays what it was: also where the connection cannot be
	 * opened again, which is the state in which a cleanup fails, so the session is opened here,
	 * under the same guard. Until 2026-11-30 the caller opened it, and a connection that could not
	 * be opened ended the expiry's run: the job was not deferred, the run's first failure was
	 * lost, and the older bindings waited for the next heartbeat. Until 2026-11-29 such a binding
	 * was deferred on every expiry as a database failure, with texts that sent the administrator
	 * to the database connection, and uninstall refused with the text of a cleanup that could not
	 * finish.
	 *
	 * @param \Closure():Connection $connection Opens the current SQL session.
	 * @param Job                   $job Owning apply, whose cleanup failed.
	 * @return bool Whether the witness names another owner.
	 */
	public static function disowned( \Closure $connection, Job $job ): bool {
		try {
			$session = $connection();
			return ( new TableExchange( $session ) )->disowned( self::load( $session, $job )->exchange() );
		} catch ( PluginException ) {
			return false;
		}
	}

	/**
	 * The private tables that are still in the connected database when the cleanup of a binding
	 * has reached its end: every table of the plugin's names whose name carries the binding's
	 * token, or whose ownership comment (`backups-for-restic-restore/1:<token>:<fingerprint>`)
	 * names that token, and, for a binding with a saved exchange plan, every table of the
	 * plugin's names that is one of the physical tables that the plan names, as its token may
	 * have changed since; the tokens of the other records that hold private tables are left out,
	 * since their own cleanups remove those. The cleanup drops only what it can prove to be the
	 * binding's: the tables of a binding whose fingerprint was changed, those that a cursor
	 * beyond them skipped, and those of a plan whose token was changed after its cleanup began
	 * are left, and until 2026-11-28 the binding was then forgotten with nothing that named them.
	 * A table found here is only named, never dropped: it carries the plugin's name and the
	 * binding's token or physical table, but not the proof that the cleanup requires. The
	 * fingerprint alone does not count: a rehearsal of the same backup, or a second apply of it,
	 * carries it too. The tables of the other records' tokens are left out as they are listed,
	 * before their identities would be looked up: many private tables are those of a rehearsal or
	 * of another apply, whose identities cost the lookup most. The search has no pages and keeps no
	 * position: measured on MySQL 8.4 it takes 3 to 20 ms, and up to 1.6 s only beside thousands of
	 * private tables of no stored record; it runs once, at the end of the cleanup, and never
	 * begins past the end of a tick (clean()).
	 *
	 * @param Connection $connection Current, verified server.
	 * @param JobStore   $jobs Directory-local store.
	 * @param Job        $job Owning apply, whose binding readable() accepts.
	 * @param self       $binding Its binding, with its plan where it has one.
	 * @return list<string> Names of the tables left, sorted.
	 * @throws DatabaseFailed If the server cannot list its tables or their identities.
	 * @throws FormatException If an identity lookup exceeds its limits.
	 */
	private static function left( Connection $connection, JobStore $jobs, Job $job, self $binding ): array {
		$data   = self::binding( $job );
		$others = $jobs->private_table_tokens();
		unset( $others[ $data['token'] ] );
		$private = [];
		$left    = [];
		// A limit of its own: one that the session inherited would leave tables out (present()).
		$rows = $connection->rows( "SELECT TABLE_NAME, TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ( LEFT( TABLE_NAME, 7 ) = '_bfr_r_' OR LEFT( TABLE_NAME, 6 ) = 'bfr_r_' ) LIMIT 18446744073709551615" );
		foreach ( $rows as $row ) {
			$name = $row['TABLE_NAME'] ?? null;
			if ( ! is_string( $name ) || 1 !== preg_match( JobStore::PRIVATE_TABLE, $name, $named ) || isset( $others[ $named[1] ] ) ) {
				continue;
			}
			$private[ $name ] = true;
			$comment          = $row['TABLE_COMMENT'] ?? null;
			if ( $named[1] === $data['token'] || ( is_string( $comment ) && str_starts_with( $comment, 'backups-for-restic-restore/1:' . $data['token'] . ':' ) ) ) {
				$left[ $name ] = true;
			}
		}
		if ( null !== $binding->plan && [] !== $private ) {
			$plan    = $binding->plan->document;
			$known   = array_fill_keys( array_filter( [ $plan['witness'], ...array_column( $plan['pairs'], 'before' ), ...array_column( $plan['pairs'], 'after' ) ], 'is_string' ), true );
			$catalog = new SwapCatalog( $connection );
			$facts   = $catalog->facts();
			foreach ( array_chunk( array_keys( $private ), 3 * SwapCatalog::MAX_TABLES + 3 ) as $names ) {
				foreach ( $catalog->identities( $facts, $names ) as $name => $id ) {
					if ( isset( $known[ $id ] ) ) {
						$left[ $name ] = true;
					}
				}
			}
		}
		$names = array_keys( $left );
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * Names the tables that left() found on the job, each name once, as kept() does for rebuilt
	 * tables: in its record (`database_left`) and in a warning that the limit of a job's
	 * warnings keeps. A rebuilt table that kept() named already is not named again.
	 *
	 * @param JobStore     $jobs Directory-local store.
	 * @param Job          $job Owning apply; the caller saves it.
	 * @param list<string> $left Tables left.
	 */
	private static function named( JobStore $jobs, Job $job, array $left ): void {
		$known = is_array( $job->data['database_left'] ?? null ) ? array_values( array_filter( $job->data['database_left'], 'is_string' ) ) : [];
		$built = is_array( $job->data['database_rebuilt'] ?? null ) ? array_values( array_filter( $job->data['database_rebuilt'], 'is_string' ) ) : [];
		$new   = array_values( array_diff( $left, $known, $built ) );
		if ( [] === $new ) {
			return;
		}
		$job->data['database_left'] = [ ...$known, ...$new ];
		self::left_on( $job );
		$job->warn_kept( sprintf( '%1$d private tables of this database restore are still in the database after its cleanup. Each carries the token of its private tables in its name or ownership comment, or is one of the tables that its saved exchange plan names, but not the proof that the cleanup requires, for example because the job document or the table\'s comment was changed outside the plugin. They are kept, and this job names them until the heartbeat sees them gone or they are marked as taken care of. If the job document was changed and you have an unchanged copy of it, putting it back lets the heartbeat remove what it can prove. Otherwise drop by hand only those that you have verified to be this restore\'s copies: %2$s', count( $new ), implode( ', ', $new ) ) );
		$jobs->log( $job )->write( 'warning', 'Private tables that the cleanup could not prove to be the restore\'s were kept.', [ 'code' => 'database_tables_left' ] );
	}

	/**
	 * Records with the names of the tables that a cleanup left where they are: the database and
	 * the server UUID of the binding, which forget() removes, so that the plugin lets the names
	 * go only once it has seen the tables gone from that database on that server
	 * (DatabaseChanges::expire()); absence from another server, after a migration, proves
	 * nothing. Names added after the earlier ones were marked as taken care of are listed again.
	 *
	 * @param Job $job Owning apply, whose binding load() accepted; the caller saves it.
	 */
	private static function left_on( Job $job ): void {
		$saved = self::identity( self::binding( $job ) );
		if ( null !== $saved ) {
			$job->data['database_left_on'] = [
				'database' => $saved['database'],
				'server'   => $saved['uuid'],
			];
		}
		unset( $job->data['database_left_done'] );
	}

	/**
	 * Where the tables are that the cleanup of a binding left (left_on()): the database and the
	 * server UUID recorded with their names, or, for names that an earlier version recorded
	 * without them, those of the binding while it is there. Null where neither can be read:
	 * then only an administrator's mark lets the names go.
	 *
	 * @param Job $job Database apply.
	 * @return array{database:string,server:string}|null Database name and server UUID.
	 */
	public static function left_place( Job $job ): ?array {
		$on = $job->data['database_left_on'] ?? null;
		if ( is_array( $on ) && is_string( $on['database'] ?? null ) && 1 === preg_match( self::NAME, $on['database'] ) && is_string( $on['server'] ?? null ) && 1 === preg_match( self::UUID, $on['server'] ) ) {
			return [
				'database' => $on['database'],
				'server'   => $on['server'],
			];
		}
		try {
			$saved = self::identity( self::binding( $job ) );
		} catch ( FormatException ) {
			return null;
		}
		return null === $saved ? null : [
			'database' => $saved['database'],
			'server'   => $saved['uuid'],
		];
	}

	/**
	 * Whether the tables that the cleanup of a binding left are positively in another place than
	 * the connected one, as place() tells it of a binding: the connected server is a MariaDB
	 * server, or its database has another name than the recorded one, or its server UUID is a
	 * valid one and another than the recorded one (left_place()). A server without a readable
	 * UUID cannot be told apart from the recorded one, and a job that records no place names
	 * none to tell this one apart from: neither is elsewhere, and the tables may be here.
	 *
	 * @param Facts $facts Identity of the connected server (SwapCatalog::facts()).
	 * @param Job   $job Database apply.
	 * @return bool Whether they are elsewhere for certain.
	 */
	public static function left_elsewhere( array $facts, Job $job ): bool {
		$recorded = self::left_place( $job );
		if ( null === $recorded ) {
			return false;
		}
		return $facts['mariadb'] || $facts['database'] !== $recorded['database'] || ( $facts['uuid'] !== $recorded['server'] && 1 === preg_match( self::UUID, $facts['uuid'] ) );
	}

	/**
	 * Reports the rebuilt private tables that cleanup keeps, each name once.
	 *
	 * @param JobStore     $jobs Directory-local store.
	 * @param Job          $job Owning apply; the caller saves it.
	 * @param list<string> $rebuilt Rebuilt private tables found now.
	 */
	private static function kept( JobStore $jobs, Job $job, array $rebuilt ): void {
		$known = is_array( $job->data['database_rebuilt'] ?? null ) ? array_values( array_filter( $job->data['database_rebuilt'], 'is_string' ) ) : [];
		$new   = array_values( array_diff( $rebuilt, $known ) );
		if ( [] === $new ) {
			return;
		}
		$job->data['database_rebuilt'] = [ ...$known, ...$new ];
		self::left_on( $job );
		// What is left to do by hand: the limit of a job's warnings must not drop it.
		$job->warn_kept( sprintf( '%1$d private tables of this database restore were rebuilt after the exchange, for example by OPTIMIZE TABLE, and have new physical identities. They cannot be proven to be its copies and are kept, and this job names them until the heartbeat sees them gone or they are marked as taken care of. Drop by hand only those that you have verified to be this restore\'s copies: %2$s', count( $new ), implode( ', ', $new ) ) );
		$jobs->log( $job )->write( 'warning', 'Rebuilt private tables were kept.', [ 'code' => 'database_exchange_rebuilt' ] );
	}

	/**
	 * Excludes verified private generations from all-tables SQL dumps. If a DBA has
	 * replaced a generated name with their own table, that replacement stays in the backup.
	 * A binding of another server or database proves nothing about the tables here, even
	 * if a migration copied tables with these names, and neither does one whose saved identity
	 * is missing or malformed: they all stay in the backup.
	 *
	 * @param Connection $connection Current SQL session.
	 * @param Job        $job Owning job.
	 * @return list<string> Verified private names.
	 * @throws DatabaseFailed If a remaining generation cannot safely be distinguished.
	 */
	public static function exclusions( Connection $connection, Job $job ): array {
		try {
			$binding = self::load( $connection, $job );
		} catch ( DatabaseFailed $error ) {
			// Neither a binding of another server or database nor one whose saved identity is gone.
			if ( ! in_array( $error->context()['code'] ?? null, [ 'database_exchange_foreign', 'database_binding_unreadable' ], true ) ) {
				throw $error;
			}
			return [];
		}
		if ( null === $binding->plan ) {
			// An unfinished import: shadows and its ledger still carry the ownership comment.
			$private = [];
			foreach ( [ $binding->owned->progress(), ...array_map( $binding->owned->shadow( ... ), range( 0, $binding->count - 1 ) ) ] as $name ) {
				if ( $binding->owned->exists( $name, true ) ) {
					$private[] = $name;
				}
			}
			return $private;
		}
		$plan    = $binding->plan;
		$catalog = new SwapCatalog( $connection );
		$facts   = $catalog->facts();
		$ids     = $catalog->identities( $facts, $plan->all_names() );
		$private = [];
		foreach ( [ 'prepared', 'applied', 'undone' ] as $phase ) {
			$name = $binding->owned->marker( $phase );
			if ( ( $ids[ $name ] ?? null ) === $plan->document['witness'] ) {
				$private[] = $name;
			}
		}
		foreach ( $plan->document['pairs'] as $number => $pair ) {
			$shadow = $binding->owned->shadow( $number );
			$old    = $binding->owned->retained( $number );
			if ( ( $ids[ $shadow ] ?? null ) === $pair['after'] ) {
				$private[] = $shadow;
			}
			if ( null !== $pair['before'] && ( $ids[ $old ] ?? null ) === $pair['before'] ) {
				$private[] = $old;
			}
		}
		return $private;
	}
}
