<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\Manifest;
use BackupsForRestic\Database\Restore\Session;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Tests\Support\StagedDump;
use BackupsForRestic\Tests\Support\TempDir;

final class SessionTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'import-session' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	public function test_a_refused_transaction_guard_does_not_commit_or_rollback_foreign_work(): void {
		$db         = $this->connection();
		$db->refuse = 'SET TRANSACTION READ WRITE';
		try {
			new Session( $db, StagedDump::write( $this->directory ) );
			self::fail( 'The guard must refuse a foreign transaction.' );
		} catch ( DatabaseFailed $expected ) {
			self::assertSame( [ 'SET TRANSACTION READ WRITE' ], $db->writes );
		}
	}

	public function test_autocommit_off_refuses_before_any_statement_can_change_a_transaction(): void {
		$db             = $this->connection();
		$db->autocommit = '0';
		try {
			new Session( $db, StagedDump::write( $this->directory ) );
			self::fail( 'Autocommit off must be refused.' );
		} catch ( DatabaseFailed $expected ) {
			self::assertSame( [], $db->writes );
		}
	}

	/** An explicit LIMIT beats the session's row limit on MySQL and MariaDB. */
	public function test_the_settings_are_read_with_a_limit_of_their_own(): void {
		$db = $this->connection();
		new Session( $db, StagedDump::write( $this->directory ) );
		self::assertStringStartsWith( 'SELECT @@SESSION.autocommit AS autocommit, ', $db->reads[0] );
		self::assertStringEndsWith( ' LIMIT 1', $db->reads[0] );
	}

	/** Before, a row limit of 0 met the text about autocommit, which was on. */
	public function test_a_read_of_the_settings_that_returns_no_row_refuses_without_naming_autocommit(): void {
		$db        = $this->connection();
		$db->empty = true;
		try {
			new Session( $db, StagedDump::write( $this->directory ) );
			self::fail( 'A session whose settings could not be read was used.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'A database session setting could not be read before restore.', $refused->getMessage() );
			self::assertSame( [], $db->writes );
		}
	}

	public function test_cleanup_attempts_rollback_and_every_setting_even_if_one_fails(): void {
		$db         = $this->connection();
		$session    = new Session( $db, StagedDump::write( $this->directory ) );
		$db->writes = [];
		$db->refuse = 'ROLLBACK AND NO CHAIN NO RELEASE';
		try {
			$session->close();
			self::fail( 'A failed rollback must be reported.' );
		} catch ( DatabaseFailed $expected ) {
			self::assertCount( 14, $db->writes );
			self::assertSame( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->writes[0] );
			self::assertContains( 'SET SESSION character_set_results = NULL', $db->writes );
			self::assertSame( 'SET SESSION sql_mode = ' . Session::literal( 'NO_BACKSLASH_ESCAPES' ), $db->writes[13] );
		}
	}

	public function test_the_settings_that_change_a_result_without_an_error_are_set_and_restored(): void {
		$db      = $this->connection();
		$session = new Session( $db, StagedDump::write( $this->directory ) );
		self::assertSame( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->writes[2], 'The guard ends its transaction whatever completion_type says.' );
		$set = implode( "\n", $db->writes );
		foreach ( [ 'sql_select_limit = 18446744073709551615', 'sql_notes = 1', 'sql_safe_updates = 0', 'completion_type = 0' ] as $setting ) {
			self::assertStringContainsString( $setting, $set );
		}
		$db->writes = [];
		$session->close();
		self::assertSame( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->writes[0] );
		// A number as a number: in a numeric setting a hex literal is the number of its bytes.
		self::assertContains( 'SET SESSION sql_select_limit = 1', $db->writes );
		self::assertContains( 'SET SESSION sql_notes = 0', $db->writes );
		self::assertContains( 'SET SESSION sql_safe_updates = 1', $db->writes );
		self::assertContains( 'SET SESSION completion_type = ' . Session::literal( 'CHAIN' ), $db->writes );
	}

	public function test_the_notes_are_asked_for_once_the_row_limit_is_lifted_which_cuts_show_as_well(): void {
		$db = $this->connection();
		new Session( $db, StagedDump::write( $this->directory ) );
		self::assertSame( [ 5 ], $db->shown );
		self::assertStringContainsString( 'sql_select_limit = 18446744073709551615', $db->writes[4] );
		self::assertSame( 'SET SESSION sql_notes = 1', $db->writes[5] );
		self::assertCount( 6, $db->writes );
	}

	/** @return iterable<string, array{list<array<string, string>>}> */
	public static function verbosities(): iterable {
		$verbosity = [
			'Variable_name' => 'note_verbosity',
			'Value'         => 'basic,unusable_keys',
		];
		yield 'MariaDB, with sql_notes on' => [
			[
				$verbosity,
				[
					'Variable_name' => 'sql_notes',
					'Value'         => 'ON',
				],
			],
		];
		yield 'a MariaDB without sql_notes' => [ [ $verbosity ] ];
	}

	/**
	 * MariaDB records a note only when sql_notes and note_verbosity both let it, and warns that
	 * sql_notes is deprecated whenever it is set (11.4.13): its own variable is set instead.
	 *
	 * @param list<array<string, string>> $notes What the server reports.
	 */
	#[DataProvider( 'verbosities' )]
	public function test_a_server_with_note_verbosity_has_it_set_and_given_back_and_sql_notes_left_alone( array $notes ): void {
		$db        = $this->connection();
		$db->notes = $notes;
		$session   = new Session( $db, StagedDump::write( $this->directory ) );
		self::assertSame( "SET SESSION note_verbosity = 'basic'", $db->writes[5] );
		self::assertCount( 6, $db->writes );
		$db->writes = [];
		$session->close();
		self::assertSame( 'SET SESSION note_verbosity = ' . Session::literal( 'basic,unusable_keys' ), $db->writes[1] );
		self::assertCount( 14, $db->writes );
		self::assertStringNotContainsString( 'sql_notes', implode( "\n", $db->writes ) );
	}

	public function test_a_note_verbosity_without_notes_is_given_back_as_an_empty_string(): void {
		$db         = $this->connection();
		$db->notes  = [
			[
				'Variable_name' => 'note_verbosity',
				'Value'         => '',
			],
		];
		$session    = new Session( $db, StagedDump::write( $this->directory ) );
		$db->writes = [];
		$session->close();
		self::assertSame( "SET SESSION note_verbosity = ''", $db->writes[1] );
	}

	/** As MariaDB has it: note_verbosity next to sql_notes, which is off. */
	private function mariadb_notes_off(): object {
		$db        = $this->connection();
		$db->notes = [
			[
				'Variable_name' => 'note_verbosity',
				'Value'         => 'basic,explain',
			],
			[
				'Variable_name' => 'sql_notes',
				'Value'         => 'OFF',
			],
		];
		// MariaDB 11.4 and 11.8 warn that sql_notes is deprecated, both ways (1287).
		$db->warn = [ 'SET SESSION sql_notes = 1', 'SET SESSION sql_notes = 0' ];
		return $db;
	}

	/**
	 * The one warning of the statement that sets sql_notes is accepted once sql_notes reads back
	 * as on, and again when close() gives it back: no refusal, which kept a rehearsal's binding
	 * where the cleanup's Session refused as well.
	 */
	public function test_sql_notes_off_is_switched_on_and_given_back_also_where_the_server_warns_about_it(): void {
		$db      = $this->mariadb_notes_off();
		$session = new Session( $db, StagedDump::write( $this->directory ) );
		self::assertSame( [ "SET SESSION note_verbosity = 'basic'", 'SET SESSION sql_notes = 1' ], array_slice( $db->writes, 5 ) );
		self::assertSame( '1', $db->values['sql_notes'] );
		$db->writes = [];
		$session->close();
		self::assertSame( 'SET SESSION note_verbosity = ' . Session::literal( 'basic,explain' ), $db->writes[1] );
		self::assertSame( 'SET SESSION sql_notes = 0', $db->writes[2] );
		self::assertSame( '0', $db->values['sql_notes'] );
		self::assertCount( 15, $db->writes );
	}

	/**
	 * Where sql_notes does not read back as on, an import refuses with a code of its own; a
	 * Session that imports nothing, for cleanup, the review or expiry, goes on, since no note can
	 * change what it does.
	 */
	public function test_sql_notes_that_stays_off_refuses_an_import_and_no_session_that_imports_nothing(): void {
		$db                      = $this->mariadb_notes_off();
		$db->stuck               = [ 'sql_notes' ];
		$db->values['sql_notes'] = '0';
		try {
			new Session( $db, StagedDump::write( $this->directory ) );
			self::fail( 'An import ran on a session that records no notes.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_restore_notes', $refused->context()['code'] ?? null );
			self::assertStringNotContainsString( 'whenever', $refused->getMessage() );
		}
		self::assertContains( 'SET SESSION sql_select_limit = 1', $db->writes, 'The session got its settings back.' );
		$cleanup                      = $this->mariadb_notes_off();
		$cleanup->stuck               = [ 'sql_notes' ];
		$cleanup->values['sql_notes'] = '0';
		$session                      = new Session( $cleanup, null );
		$session->close();
		self::assertContains( 'SET SESSION sql_notes = 0', $cleanup->writes );
	}

	/**
	 * Off, a CREATE gives the first TIMESTAMP NOT NULL column without a default implicit defaults
	 * that the dump's definition has not: an import switches it on, and close() gives it back with
	 * the warning that setting it off gives on MySQL 8.4 and MariaDB 11.4 (1287).
	 */
	public function test_an_import_switches_implicit_timestamp_defaults_off_and_gives_the_setting_back(): void {
		$db          = $this->connection();
		$db->notes[] = [
			'Variable_name' => 'explicit_defaults_for_timestamp',
			'Value'         => 'OFF',
		];
		$db->warn    = [ 'SET SESSION explicit_defaults_for_timestamp = 0' ];
		$session     = new Session( $db, StagedDump::write( $this->directory ) );
		self::assertSame( 'SET SESSION explicit_defaults_for_timestamp = 1', $db->writes[6] );
		$db->writes = [];
		$session->close();
		self::assertContains( 'SET SESSION explicit_defaults_for_timestamp = 0', $db->writes );
		self::assertSame( '0', $db->values['explicit_defaults_for_timestamp'] );
		$cleanup        = $this->connection();
		$cleanup->notes = $db->notes;
		( new Session( $cleanup, null ) )->close();
		self::assertDoesNotMatchRegularExpression( '/explicit_defaults_for_timestamp/', implode( "\n", $cleanup->writes ), 'A Session that imports nothing creates no table.' );
	}

	/** @return iterable<string, array{int}> */
	public static function switch_refusals(): iterable {
		yield 'read only (1238), as MariaDB 10.6.8 answers' => [ 1238 ];
		yield 'a privilege that the account lacks (1227), as MySQL 5.7.37 answers' => [ 1227 ];
	}

	/**
	 * A server that does not let a session switch explicit_defaults_for_timestamp on keeps its
	 * implicit TIMESTAMP defaults for the import, as without the switch and as an import by hand
	 * on it would: the import goes on, the Session says so, and close() sends no statement for the
	 * variable, which the server would refuse again. Before, the import was refused.
	 *
	 * @param int $code The server's error.
	 */
	#[DataProvider( 'switch_refusals' )]
	public function test_an_import_goes_on_with_the_implicit_timestamp_defaults_of_a_server_that_refuses_the_switch( int $code ): void {
		$db          = $this->connection();
		$db->notes[] = [
			'Variable_name' => 'explicit_defaults_for_timestamp',
			'Value'         => 'OFF',
		];
		$db->errors  = [ 'SET SESSION explicit_defaults_for_timestamp = 1' => $code ];
		$session     = new Session( $db, StagedDump::write( $this->directory ) );
		self::assertSame( 'SET SESSION explicit_defaults_for_timestamp = 1', $db->writes[6] );
		self::assertTrue( $session->implicit_timestamps() );
		$db->writes = [];
		$session->close();
		self::assertDoesNotMatchRegularExpression( '/explicit_defaults_for_timestamp/', implode( "\n", $db->writes ) );
		self::assertCount( 14, $db->writes, 'The ROLLBACK, sql_notes and the twelve settings.' );
	}

	/** @return iterable<string, array{int}> */
	public static function other_switch_failures(): iterable {
		yield 'a value that the server does not take (1231)' => [ 1231 ];
		yield 'a lost connection (2006)' => [ 2006 ];
	}

	/**
	 * A failure of the switch other than the server's refusal to let a session make it still
	 * refuses the import, with its own code, and close() gives nothing back for the variable.
	 *
	 * @param int $code The error.
	 */
	#[DataProvider( 'other_switch_failures' )]
	public function test_another_failure_of_the_switch_still_refuses_the_import( int $code ): void {
		$db          = $this->connection();
		$db->notes[] = [
			'Variable_name' => 'explicit_defaults_for_timestamp',
			'Value'         => 'OFF',
		];
		$db->errors  = [ 'SET SESSION explicit_defaults_for_timestamp = 1' => $code ];
		try {
			new Session( $db, StagedDump::write( $this->directory ) );
			self::fail( 'An import went on after the switch failed.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( $code, $refused->context()['code'] ?? null );
		}
		self::assertContains( 'SET SESSION sql_select_limit = 1', $db->writes, 'The session got its settings back.' );
		self::assertSame( [ 'SET SESSION explicit_defaults_for_timestamp = 1' ], array_values( preg_grep( '/explicit_defaults_for_timestamp/', $db->writes ) ) );
	}

	/**
	 * A Session that imports nothing leaves the variable alone until it is asked, as the review of
	 * an apply asks about the import that the apply runs later: it then tries the switch once, as
	 * an import would, and gives the value back in close(), or keeps the server's where the server
	 * refuses it.
	 */
	public function test_a_session_that_imports_nothing_tries_the_switch_once_when_asked_and_gives_it_back(): void {
		foreach ( [ 0, 1238 ] as $code ) {
			$db          = $this->connection();
			$db->notes[] = [
				'Variable_name' => 'explicit_defaults_for_timestamp',
				'Value'         => 'OFF',
			];
			$db->warn    = [ 'SET SESSION explicit_defaults_for_timestamp = 0' ];
			$db->errors  = 0 === $code ? [] : [ 'SET SESSION explicit_defaults_for_timestamp = 1' => $code ];
			$session     = new Session( $db, null );
			self::assertDoesNotMatchRegularExpression( '/explicit_defaults_for_timestamp/', implode( "\n", $db->writes ) );
			self::assertSame( 0 !== $code, $session->implicit_timestamps() );
			self::assertSame( 0 !== $code, $session->implicit_timestamps() );
			self::assertCount( 1, preg_grep( '/explicit_defaults_for_timestamp/', $db->writes ), 'Asked again, it does not try again.' );
			$db->writes = [];
			$session->close();
			self::assertSame( 0 === $code ? [ 'SET SESSION explicit_defaults_for_timestamp = 0' ] : [], array_values( preg_grep( '/explicit_defaults_for_timestamp/', $db->writes ) ) );
		}
	}

	/**
	 * Where the variable is on, as MySQL 8.4 and MariaDB 11.4 have it, or the server has none,
	 * no Session switches it or keeps anything of it, and none says that an import keeps
	 * implicit TIMESTAMP defaults.
	 */
	public function test_a_session_with_the_variable_on_or_without_it_switches_nothing(): void {
		foreach ( [ 'ON', null ] as $value ) {
			foreach ( [ true, false ] as $import ) {
				$db = $this->connection();
				if ( null !== $value ) {
					$db->notes[] = [
						'Variable_name' => 'explicit_defaults_for_timestamp',
						'Value'         => $value,
					];
				}
				$session = new Session( $db, $import ? StagedDump::write( $this->directory ) : null );
				self::assertFalse( $session->implicit_timestamps() );
				$session->close();
				self::assertDoesNotMatchRegularExpression( '/explicit_defaults_for_timestamp/', implode( "\n", $db->writes ) );
			}
		}
	}

	/** @return iterable<string, array{string, int}> */
	public static function failures_while_the_notes_are_set(): iterable {
		yield 'the connection lost at the statement that sets note_verbosity' => [ 'verbosity', 2006 ];
		yield 'the connection lost at the read-back of sql_notes' => [ 'read-back', 2013 ];
		yield 'the server refusing the statement that sets sql_notes' => [ 'statement', 1227 ];
	}

	/**
	 * Only what the Session decides about the notes has the code database_restore_notes: a failure
	 * of the server or of the connection while it sets them keeps its own, in every Session, so
	 * that a lost connection reads as one (database_restore_busy). Before, an import gave it the
	 * notes code, and a Session that imports nothing went on.
	 *
	 * @param string $where Which statement fails.
	 * @param int    $code  Its error.
	 */
	#[DataProvider( 'failures_while_the_notes_are_set' )]
	public function test_a_failure_of_the_server_or_the_connection_while_the_notes_are_set_keeps_its_code( string $where, int $code ): void {
		foreach ( [ true, false ] as $import ) {
			$db = $this->mariadb_notes_off();
			if ( 'verbosity' === $where ) {
				$db->errors = [ "SET SESSION note_verbosity = 'basic'" => $code ];
			} elseif ( 'read-back' === $where ) {
				$db->lost = [ 'sql_notes' ];
			} else {
				$db->errors = [ 'SET SESSION sql_notes = 1' => $code ];
			}
			try {
				new Session( $db, $import ? StagedDump::write( $this->directory ) : null );
				self::fail( 'A failure while the notes were set was taken for a refusal for notes, or passed over.' );
			} catch ( DatabaseFailed $failure ) {
				self::assertSame( $code, $failure->context()['code'] ?? null, $import ? 'An import.' : 'A Session that imports nothing.' );
			}
		}
	}

	/** A warning for a variable that is not ACCEPTED refuses, also when close() gives it back. */
	public function test_a_warning_of_another_setting_refuses_its_statement(): void {
		$db       = $this->connection();
		$session  = new Session( $db, StagedDump::write( $this->directory ) );
		$db->warn = [ 'SET SESSION completion_type = ' . Session::literal( 'CHAIN' ) ];
		try {
			$session->close();
			self::fail( 'A warning was accepted for a variable that the server does not deprecate.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 1, $refused->context()['warnings'] ?? null );
		}
	}

	/** @return iterable<string, array{list<array<string, string>>}> */
	public static function unreadable_notes(): iterable {
		yield 'neither variable' => [ [] ];
		yield 'a value that is not a switch' => [
			[
				[
					'Variable_name' => 'sql_notes',
					'Value'         => '1; DROP TABLE wp_users',
				],
			],
		];
		yield 'a value that is not a switch, next to note_verbosity' => [
			[
				[
					'Variable_name' => 'note_verbosity',
					'Value'         => 'basic',
				],
				[
					'Variable_name' => 'sql_notes',
					'Value'         => '',
				],
			],
		];
	}

	/** @param list<array<string, string>> $notes What the server reports. */
	#[DataProvider( 'unreadable_notes' )]
	public function test_notes_that_the_server_does_not_report_as_a_switch_refuse_an_import_only( array $notes ): void {
		$db        = $this->connection();
		$db->notes = $notes;
		try {
			new Session( $db, StagedDump::write( $this->directory ) );
			self::fail( 'An import ran on a session whose notes are unknown.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_restore_notes', $refused->context()['code'] ?? null );
		}
		self::assertCount( 18, $db->writes );
		self::assertDoesNotMatchRegularExpression( '/sql_notes|note_verbosity/', implode( "\n", $db->writes ) );
		$cleanup        = $this->connection();
		$cleanup->notes = $notes;
		( new Session( $cleanup, null ) )->close();
		self::assertDoesNotMatchRegularExpression( '/sql_notes/', implode( "\n", $cleanup->writes ), 'Nothing of an unknown switch is set or given back.' );
	}

	public function test_an_import_reads_in_the_time_zone_that_the_dump_recorded_and_everything_else_in_utc(): void {
		StagedDump::write( $this->directory );
		$json = str_replace( '"time_zone":"+00:00"', '"time_zone":"+05:30"', (string) file_get_contents( $this->directory . '/manifest.json' ) );
		$db   = $this->connection();
		new Session( $db, Manifest::parse( $json, 'wp_' ) );
		self::assertStringContainsString( ', time_zone = ' . Session::literal( '+05:30' ) . ',', implode( "\n", $db->writes ) );
		$other = $this->connection();
		new Session( $other, null );
		self::assertStringContainsString( ', time_zone = ' . Session::literal( '+00:00' ) . ',', implode( "\n", $other->writes ) );
	}

	public function test_an_unexpected_row_limit_refuses_before_changing_the_session(): void {
		$db        = $this->connection();
		$db->limit = '1; DROP TABLE wp_users';
		try {
			new Session( $db, StagedDump::write( $this->directory ) );
			self::fail( 'Invalid numeric metadata must not become SQL syntax.' );
		} catch ( DatabaseFailed $expected ) {
			self::assertSame( [], $db->writes );
		}
	}

	public function test_schema_inspection_enables_quoted_identifiers_for_the_import_session(): void {
		$db      = $this->connection();
		$session = new Session( $db, StagedDump::write( $this->directory ) );
		self::assertStringContainsString( 'sql_quote_show_create = 1', implode( "\n", $db->writes ) );
		$session->close();
		self::assertContains( 'SET SESSION sql_quote_show_create = 0', $db->writes );
	}

	/** @return iterable<string, array{string}> */
	public static function booleans(): iterable {
		yield 'disabled' => [ '0' ];
		yield 'enabled' => [ '1' ];
	}

	#[DataProvider( 'booleans' )]
	public function test_boolean_settings_are_restored_as_numbers_not_binary_strings( string $value ): void {
		$db         = $this->connection();
		$db->checks = $value;
		$session    = new Session( $db, StagedDump::write( $this->directory ) );
		$db->writes = [];
		$session->close();
		self::assertContains( 'SET SESSION foreign_key_checks = ' . $value, $db->writes );
		self::assertContains( 'SET SESSION unique_checks = ' . $value, $db->writes );
		self::assertContains( 'SET SESSION sql_quote_show_create = ' . $value, $db->writes );
	}

	public function test_unexpected_boolean_metadata_refuses_before_changing_the_session(): void {
		$db         = $this->connection();
		$db->checks = '2';
		try {
			new Session( $db, StagedDump::write( $this->directory ) );
			self::fail( 'Invalid boolean metadata must not become SQL syntax.' );
		} catch ( DatabaseFailed $expected ) {
			self::assertSame( [], $db->writes );
		}
	}

	private function connection(): object {
		return new class() implements Connection {
			public array $writes      = [];
			public string $refuse     = '';
			public string $autocommit = '1';
			public string $checks     = '0';
			public string $limit      = '1';
			/** @var list<array<string, string>> What SHOW SESSION VARIABLES reports about notes: MySQL's. */
			public array $notes = [
				[
					'Variable_name' => 'sql_notes',
					'Value'         => 'OFF',
				],
			];
			/** @var list<int> How many statements had been sent when the notes were read. */
			public array $shown = [];
			/** @var list<string> Statements that the server carries out and answers with a warning. */
			public array $warn = [];
			/** @var array<string, string> Variables as they read back: what was set, unless a test holds one. */
			public array $values = [];
			/** @var list<string> Variables that a SET does not change. */
			public array $stuck = [];
			/** @var list<string> Every read, in order. */
			public array $reads = [];
			/** Whether the read of the settings returns no row, as a row limit of 0 makes it. */
			public bool $empty = false;
			/** @var array<string, int> Statements that the server refuses, with its error number. */
			public array $errors = [];
			/** @var list<string> Variables whose read-back fails as on a lost connection (2013). */
			public array $lost = [];
			public function rows( string $sql ): array {
				$this->reads[] = $sql;
				if ( str_starts_with( $sql, 'SHOW ' ) ) {
					Assert::assertSame( "SHOW SESSION VARIABLES WHERE Variable_name IN ('explicit_defaults_for_timestamp', 'note_verbosity', 'sql_notes')", $sql );
					$this->shown[] = count( $this->writes );
					return $this->notes;
				}
				if ( 1 === preg_match( '/\ASELECT @@SESSION\.([a-z_]+) AS value LIMIT 1\z/', $sql, $read ) ) {
					if ( in_array( $read[1], $this->lost, true ) ) {
						throw new DatabaseFailed( 'Simulated lost connection.', [ 'code' => 2013 ] );
					}
					return [ [ 'value' => $this->values[ $read[1] ] ?? null ] ];
				}
				if ( $this->empty ) {
					return [];
				}
				return [
					[
						'autocommit'               => $this->autocommit,
						'character_set_client'     => 'latin1',
						'character_set_connection' => 'latin1',
						'character_set_results'    => null,
						'collation_connection'     => 'latin1_swedish_ci',
						'time_zone'                => '+04:00',
						'foreign_key_checks'       => $this->checks,
						'unique_checks'            => $this->checks,
						'sql_quote_show_create'    => $this->checks,
						'sql_select_limit'         => $this->limit,
						'sql_safe_updates'         => '1',
						'completion_type'          => 'CHAIN',
						'sql_mode'                 => 'NO_BACKSLASH_ESCAPES',
					],
				];
			}
			public function execute( string $sql ): int {
				$this->writes[] = $sql;
				if ( $this->refuse === $sql ) {
					throw new DatabaseFailed( 'Simulated database refusal.' );
				}
				if ( isset( $this->errors[ $sql ] ) ) {
					throw new DatabaseFailed( 'Simulated refusal of the server.', [ 'code' => $this->errors[ $sql ] ] );
				}
				if ( 1 === preg_match( '/\ASET SESSION ([a-z_]+) = ([01])\z/', $sql, $set ) && ! in_array( $set[1], $this->stuck, true ) ) {
					$this->values[ $set[1] ] = $set[2];
				}
				if ( in_array( $sql, $this->warn, true ) ) {
					throw new DatabaseFailed( 'Simulated warning.', [ 'warnings' => 1 ] );
				}
				return 0;
			}
		};
	}
}
