<?php
/**
 * Scoped database settings for a restore tick.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Database\Restore;

use BackupsForRestic\Exception\DatabaseFailed;

defined( 'ABSPATH' ) || exit;

/**
 * Refuses an active foreign transaction before any DDL could commit it. Settings come
 * from the server or the validated manifest, never from SQL commands in a dump file.
 *
 * The one place where the restore sets the session for its own statements (ADR 0043, "Session
 * settings"): the import, the rehearsal's report, the review's inspection, the exchange, its
 * undo and expiry all run in a Session. Besides the character set, SQL mode, time zone and
 * checks of the import, it lifts what the server's settings, its init_connect or code that ran
 * earlier in the request can leave on the site's session and what would change a result
 * without an error: a row limit, which cuts SELECT and SHOW short; notes that do not count as
 * warnings, which the port refuses; the safe-updates mode, under which a generated statement
 * is refused; a completion type under which COMMIT and ROLLBACK chain a new transaction or
 * close the connection; and for an import, TIMESTAMP columns with implicit defaults. Its own
 * ROLLBACK statements name the completion.
 *
 * Where the servers differ, the Session asks the server which variables it has (detect()) and
 * does not try one and ignore its error. A server may warn about the statement that sets a
 * variable it deprecates (ACCEPTED): that one warning is accepted once the variable reads back
 * as set, and every other warning still refuses. A Session that imports nothing, for cleanup,
 * the review or expiry, never refuses for what only an import needs, so that a condition of
 * the server that lasts cannot keep a rehearsal's tables, and with them the binding that holds
 * every later job.
 *
 * A server that does not let a session switch explicit_defaults_for_timestamp on (SWITCH_REFUSED)
 * leaves an import with the server's implicit TIMESTAMP defaults, as on a version before this
 * setting and as an import by hand on that server: the import goes on, and the Session says so
 * (implicit_timestamps()), for the rehearsal's report and the review of an apply to name.
 */
final class Session {

	private const array VARIABLES = [ 'character_set_client', 'character_set_connection', 'character_set_results', 'collation_connection', 'time_zone', 'foreign_key_checks', 'unique_checks', 'sql_quote_show_create', 'sql_select_limit', 'sql_safe_updates', 'completion_type', 'sql_mode' ];
	private const array BOOLEANS  = [ 'foreign_key_checks', 'unique_checks', 'sql_quote_show_create', 'sql_notes', 'sql_safe_updates', 'explicit_defaults_for_timestamp' ];

	/**
	 * The variables that one server has and another lacks or deprecates: MySQL has sql_notes;
	 * MariaDB has note_verbosity as well from 10.6.16 and records a note only when both let it;
	 * both deprecate explicit_defaults_for_timestamp.
	 */
	private const string DETECT = "SHOW SESSION VARIABLES WHERE Variable_name IN ('explicit_defaults_for_timestamp', 'note_verbosity', 'sql_notes')";

	/**
	 * The variables whose own warning, when the Session sets them, is accepted once they read
	 * back as set: MySQL warns when WordPress's legacy SQL modes are set again (1681), MySQL 8.4
	 * and MariaDB 11.4 that explicit_defaults_for_timestamp is deprecated when it is set off
	 * (1287), and MariaDB 11.4 and 11.8 that sql_notes is deprecated when it is set (1287);
	 * MariaDB 10.11 gives no warning for sql_notes.
	 */
	private const array ACCEPTED = [ 'sql_mode', 'sql_notes', 'explicit_defaults_for_timestamp' ];

	/**
	 * The errors with which a server refuses the statement that switches
	 * explicit_defaults_for_timestamp on for a session: read only (1238, MariaDB 10.6.8 with its
	 * default settings) and a privilege that the account lacks (1227, MySQL 5.7.37). Any other
	 * failure, of the server or of the connection, still refuses.
	 */
	private const array SWITCH_REFUSED = [ 1227, 1238 ];

	/** The notes that MariaDB gave before note_verbosity; the others are about unused keys. */
	private const string VERBOSITY = 'basic';

	/** Numeric settings, restored as decimal numbers: a hex literal there is a number of its own. */
	private const array NUMBERS = [ 'sql_select_limit' ];

	/**
	 * Ends the guard's transaction and an unfinished batch without chaining a new one or closing
	 * the connection, whatever completion_type the session has.
	 */
	private const string ROLLBACK = 'ROLLBACK AND NO CHAIN NO RELEASE';

	/**
	 * Exact previous session values; SQL mode is restored last.
	 *
	 * @var array<string, string|null>
	 */
	private readonly array $previous;

	/**
	 * The previous values of the variables that detect() set, restored before the others.
	 *
	 * @var array<string, string>
	 */
	private array $detected = [];

	/**
	 * The session's explicit_defaults_for_timestamp as detect() found it: ON, OFF, or null on a
	 * server without the variable.
	 *
	 * @var string|null
	 */
	private ?string $timestamps = null;

	/**
	 * Whether an import in this session creates TIMESTAMP columns with the server's implicit
	 * defaults (implicit_timestamps()), or null while that is not known.
	 *
	 * @var bool|null
	 */
	private ?bool $implicit = null;

	/**
	 * Whether close already restored the session.
	 *
	 * @var bool
	 */
	private bool $closed = false;

	/**
	 * Takes exclusive use of the caller's connection until close, without a global change.
	 *
	 * @param Connection    $connection Non-reconnecting database session.
	 * @param Manifest|null $manifest Validated dump of an import, or null for a Session that imports nothing.
	 * @throws DatabaseFailed If settings cannot be read, a foreign transaction is active, an import
	 *                        cannot make notes count as warnings (code database_restore_notes), or
	 *                        setup fails, with the code of the server or of the connection.
	 */
	public function __construct( private readonly Connection $connection, ?Manifest $manifest ) {
		$fields = array_map( static fn ( string $name ): string => '@@SESSION.' . $name . ' AS ' . $name, self::VARIABLES );
		// A LIMIT of its own: a row limit of 0 left on the session returns no row otherwise.
		$rows = $connection->rows( 'SELECT @@SESSION.autocommit AS autocommit, ' . implode( ', ', $fields ) . ' LIMIT 1' );
		if ( 1 !== count( $rows ) ) {
			throw new DatabaseFailed( 'A database session setting could not be read before restore.' );
		}
		if ( ( $rows[0]['autocommit'] ?? null ) !== '1' ) {
			throw new DatabaseFailed( 'Database restore requires an idle connection with autocommit enabled.' );
		}
		$previous = [];
		foreach ( self::VARIABLES as $name ) {
			if ( ! array_key_exists( $name, $rows[0] ) || ( null === $rows[0][ $name ] && 'character_set_results' !== $name ) ) {
				throw new DatabaseFailed( 'A database session setting could not be read before restore.' );
			}
			$previous[ $name ] = $rows[0][ $name ];
			if ( in_array( $name, self::BOOLEANS, true ) && ! in_array( $previous[ $name ], [ '0', '1' ], true ) ) {
				throw new DatabaseFailed( 'A database boolean setting has an unexpected value.' );
			}
			if ( in_array( $name, self::NUMBERS, true ) && 1 !== preg_match( '/\A[0-9]{1,20}\z/', (string) $previous[ $name ] ) ) {
				throw new DatabaseFailed( 'A database numeric setting has an unexpected value.' );
			}
		}
		$this->previous = $previous;
		// Without SESSION, this fails inside an active transaction (MySQL and MariaDB).
		// Consume its one-transaction characteristic immediately, before any restore DDL.
		$connection->execute( 'SET TRANSACTION READ WRITE' );
		$connection->execute( 'START TRANSACTION' );
		$connection->execute( self::ROLLBACK );
		try {
			$connection->execute( 'SET NAMES utf8mb4' );
			// A session can inherit a row limit from the server or have one left by code that ran
			// before (MySQL 8 and MariaDB apply it to SHOW as well), the safe-updates mode and a
			// completion type that chains or releases. The largest limit is the server's default;
			// DEFAULT would be the server's setting again.
			$connection->execute( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', time_zone = " . self::literal( $manifest->time_zone ?? '+00:00' ) . ', foreign_key_checks = 1, unique_checks = 1, sql_quote_show_create = 1, sql_select_limit = 18446744073709551615, sql_safe_updates = 0, completion_type = 0' );
			$this->detect( null !== $manifest );
		} catch ( \Throwable $error ) {
			$this->close();
			throw $error;
		}
	}

	/**
	 * Rolls back an unfinished owned batch and restores each setting, attempting all of them.
	 *
	 * @throws DatabaseFailed If the server rejected or did not restore a session setting.
	 * @throws \Throwable If rollback or restoration fails; all settings are still attempted.
	 */
	public function close(): void {
		if ( $this->closed ) {
			return;
		}
		$first = null;
		try {
			$this->connection->execute( self::ROLLBACK );
		} catch ( \Throwable $error ) {
			$first = $error;
		}
		foreach ( $this->detected + $this->previous as $name => $value ) {
			try {
				// Boolean variables accept numeric 0/1 or the names OFF/ON, numeric ones the
				// number. Hex string literals containing the characters "0"/"1" are not those
				// numbers, and in a numeric setting a hex literal is the number of its bytes.
				$literal = in_array( $name, self::BOOLEANS, true ) || in_array( $name, self::NUMBERS, true ) ? $value : ( null === $value ? 'NULL' : self::literal( $value ) );
				if ( in_array( $name, self::ACCEPTED, true ) ) {
					$this->set( $name, (string) $literal, (string) $value );
				} else {
					$this->connection->execute( 'SET SESSION ' . $name . ' = ' . $literal );
				}
			} catch ( \Throwable $error ) {
				$first ??= $error;
			}
		}
		if ( null !== $first ) {
			throw $first;
		}
		$this->closed = true;
	}

	/**
	 * Asks the server for the variables that the servers do not share (DETECT), after the row
	 * limit is lifted, since it cuts SHOW as well, and sets what the Session needs of them.
	 *
	 * @param bool $import Whether the Session imports rows: only then does a note change what it
	 *                     does, and only then does it create tables.
	 * @throws DatabaseFailed If an import cannot make notes count as warnings (code
	 *                        database_restore_notes), or if a statement fails otherwise than
	 *                        SWITCH_REFUSED, with the code of the server or of the connection.
	 */
	private function detect( bool $import ): void {
		$found = [];
		foreach ( $this->connection->rows( self::DETECT ) as $row ) {
			$found[ $row['Variable_name'] ?? '' ] = $row['Value'] ?? null;
		}
		try {
			$this->notes( $found );
		} catch ( DatabaseFailed $refused ) {
			// No note can change what a Session does that imports nothing: cleanup only drops the
			// tables that its binding names. What notes() did not decide itself, a failure of the
			// server or of the connection, refuses every Session with its own code.
			if ( $import || 'database_restore_notes' !== ( $refused->context()['code'] ?? null ) ) {
				throw $refused;
			}
		}
		$this->timestamps = $found['explicit_defaults_for_timestamp'] ?? null;
		if ( $import ) {
			$this->implicit = $this->switch_timestamps();
		}
	}

	/**
	 * Makes a note count as a warning, which the port refuses: otherwise a value that the server
	 * changed with a note, as a time that a DATE column drops, was imported. MariaDB records a
	 * note only when note_verbosity has basic notes and sql_notes is on; MySQL has sql_notes only.
	 * Only what this decides has the code database_restore_notes: a statement that the server or
	 * the connection fails keeps its own, so that a lost connection reads as one.
	 *
	 * @param array<string, string|null> $found What the server reports of DETECT.
	 * @throws DatabaseFailed With the code database_restore_notes if the server reports neither
	 *                        variable or an unexpected value, or if sql_notes does not read back
	 *                        as on once set; with the server's or the connection's code if a
	 *                        statement fails.
	 */
	private function notes( array $found ): void {
		$notes = $found['sql_notes'] ?? null;
		if ( ! in_array( $notes, [ null, 'ON', 'OFF' ], true ) ) {
			DatabaseFailed::raise( 'The database server reports sql_notes with an unexpected value, so the restore could not tell whether a note counts as a warning.', [ 'code' => 'database_restore_notes' ] );
		}
		if ( null === $notes && ! isset( $found['note_verbosity'] ) ) {
			DatabaseFailed::raise( 'The database server reports no setting that makes a note count as a warning.', [ 'code' => 'database_restore_notes' ] );
		}
		if ( isset( $found['note_verbosity'] ) ) {
			$this->connection->execute( "SET SESSION note_verbosity = '" . self::VERBOSITY . "'" );
			$this->detected['note_verbosity'] = $found['note_verbosity'];
		}
		if ( 'OFF' === $notes ) {
			$this->detected['sql_notes'] = '0';
			try {
				$this->set( 'sql_notes', '1', '1' );
			} catch ( DatabaseFailed $refused ) {
				// A warning that set() did not accept: sql_notes did not read back as on.
				if ( ! isset( $refused->context()['warnings'] ) ) {
					throw $refused;
				}
				DatabaseFailed::raise( 'The database session does not record notes (sql_notes is off), and the server did not let the restore switch them on, so it could not see a value that the server changes with a note.', [ 'code' => 'database_restore_notes' ], $refused );
			}
		}
	}

	/**
	 * Whether an import in this session creates TIMESTAMP columns with the server's implicit
	 * defaults: explicit_defaults_for_timestamp is off, and the server refused the statement
	 * that switches it on (SWITCH_REFUSED). Off, the first TIMESTAMP column of a CREATE that is
	 * not declared NULL and has no DEFAULT gets DEFAULT CURRENT_TIMESTAMP ON UPDATE
	 * CURRENT_TIMESTAMP, and later ones a zero default, which the dump's definition has not.
	 *
	 * An import's Session knows it from its own switch (detect()). Any other tries the switch
	 * the first time it is asked, as an import would, and gives the value back in close(): the
	 * review of an apply asks it about the import that the apply runs later.
	 *
	 * @return bool Whether the session keeps the server's implicit defaults.
	 * @throws DatabaseFailed If the switch fails otherwise than SWITCH_REFUSED.
	 */
	public function implicit_timestamps(): bool {
		$this->implicit ??= $this->switch_timestamps();
		return $this->implicit;
	}

	/**
	 * Switches explicit_defaults_for_timestamp on where it is off and records its value for
	 * close(). A server that refuses the statement (SWITCH_REFUSED) keeps its own setting, and
	 * nothing is recorded, so that close() does not send the statement that it refused.
	 *
	 * @return bool Whether the session keeps the server's implicit defaults.
	 * @throws DatabaseFailed If the switch fails otherwise than SWITCH_REFUSED.
	 */
	private function switch_timestamps(): bool {
		if ( 'OFF' !== $this->timestamps ) {
			return false;
		}
		try {
			$this->set( 'explicit_defaults_for_timestamp', '1', '1' );
		} catch ( DatabaseFailed $refused ) {
			if ( ! in_array( $refused->context()['code'] ?? null, self::SWITCH_REFUSED, true ) ) {
				throw $refused;
			}
			return true;
		}
		$this->detected['explicit_defaults_for_timestamp'] = '0';
		return false;
	}

	/**
	 * Sets a variable of ACCEPTED, and accepts the warning that the server gives for that
	 * statement once the variable reads back as the value: the warning is about the variable,
	 * not about a value of the dump.
	 *
	 * @param string $name     Variable of ACCEPTED.
	 * @param string $literal  SQL literal of the value.
	 * @param string $expected The value as the server reads it back.
	 * @throws DatabaseFailed If the server refuses the statement, or warns and does not read back the value.
	 */
	private function set( string $name, string $literal, string $expected ): void {
		try {
			$this->connection->execute( 'SET SESSION ' . $name . ' = ' . $literal );
		} catch ( DatabaseFailed $failure ) {
			// A LIMIT of its own: close() can have given the session its row limit back already.
			if ( ! isset( $failure->context()['warnings'] ) || $expected !== ( $this->connection->rows( 'SELECT @@SESSION.' . $name . ' AS value LIMIT 1' )[0]['value'] ?? null ) ) {
				throw $failure;
			}
		}
	}

	/**
	 * Quotes trusted metadata independently of the session's current escaping mode.
	 *
	 * @param string $value String metadata, not SQL syntax.
	 * @return string Binary literal, valid also under NO_BACKSLASH_ESCAPES.
	 */
	public static function literal( string $value ): string {
		return '' === $value ? "''" : '0x' . bin2hex( $value );
	}
}
