<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Database\Dump\DatabaseDump;
use BackupsForRestic\Database\Dump\SqlFormatter;
use BackupsForRestic\Database\Dump\TableSource;
use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\Manifest;
use BackupsForRestic\Database\Restore\MysqliConnection as RestoreConnection;
use BackupsForRestic\Database\Restore\TableImporter;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Jobs\Restore\DatabasePreview;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * The constructs of issue #89 from the dump through the plugin's import into a shadow table, on
 * a real server: what MySQL 8.0 and 8.4 and MariaDB 10.6 to 11.4 write in SHOW CREATE TABLE for
 * their types, executable comments, table options and defaults. Each that the restore reads
 * comes back in the shadow's definition and rows; each that it refuses on purpose is refused with
 * its code, and the backup names the table when it is taken. Each test takes the constructs that
 * the server has, as the database suite allows no skipped test on MySQL.
 * Needs a server (root over the local socket, or BFR_TEST_MYSQL_HOST/USER/PASSWORD).
 */
final class DumpConstructsRoundTripTest extends TestCase {

	private const string PREFIX = 'kinds_';

	private static ?MysqliConnection $admin = null;

	private MysqliConnection $source;

	private string $source_name = '';

	private string $directory = '';

	/** @var list<string> Warnings of the table sources of the last dump. */
	private array $warnings = [];

	/** The manifest of the last import. */
	private ?Manifest $manifest = null;

	public static function setUpBeforeClass(): void {
		self::$admin = MysqliConnection::connect();
		if ( null === self::$admin ) {
			self::markTestSkipped( 'No MySQL or MariaDB server is reachable.' );
		}
	}

	protected function setUp(): void {
		$this->source_name = 'bfr_kinds_' . bin2hex( random_bytes( 4 ) );
		self::$admin?->execute( 'CREATE DATABASE `' . $this->source_name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
		$connection = MysqliConnection::connect( $this->source_name );
		self::assertNotNull( $connection );
		$this->source    = $connection;
		$this->directory = TempDir::create( 'dump-kinds' );
	}

	protected function tearDown(): void {
		self::$admin?->execute( 'DROP DATABASE IF EXISTS `' . $this->source_name . '`' );
		TempDir::remove( $this->directory );
	}

	/**
	 * MySQL 8 writes a BOOLEAN as tinyint(1) and keeps the display width of a ZEROFILL integer,
	 * and warns when a table is created with either, with utf8mb3, with a second index on the
	 * same columns or with a spatial index on a column without an SRID, which its optimizer does
	 * not use; MariaDB notes the second index. The table is created as written. Before, the
	 * import refused each such shadow for the warning, with database_restore_failed: on MySQL 8
	 * every table with a BOOLEAN column.
	 */
	public function test_a_table_that_the_server_creates_as_written_with_warnings_is_restored(): void {
		$this->source->execute( 'CREATE TABLE kinds_written (id INT NOT NULL PRIMARY KEY, flag BOOLEAN NOT NULL DEFAULT FALSE, z INT(5) UNSIGNED ZEROFILL, legacy VARCHAR(20) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci, place GEOMETRY NOT NULL, KEY by_flag (flag), KEY by_flag_again (flag), SPATIAL KEY by_place (place)) ENGINE=InnoDB' );
		$this->source->execute( "INSERT INTO kinds_written VALUES (1, TRUE, 42, 'äö', ST_GeomFromText('POINT(1 2)')), (2, FALSE, NULL, NULL, ST_GeomFromText('POINT(0 0)'))" );

		$this->dump();
		$shadow = $this->restore()->tables->shadow( 0 );

		self::assertSame( self::definition( $this->source, 'kinds_written' ), self::definition( $this->source, $shadow ) );
		self::assertSame( self::rows( $this->source, 'kinds_written' ), self::rows( $this->source, $shadow ) );
		self::assertSame( [], $this->warnings );
	}

	/**
	 * The warnings are accepted only as the session lists them: with none listed, as under
	 * max_error_count = 0, the shadow is refused, though the server only said that a second index
	 * on the same column is deprecated.
	 */
	public function test_warnings_that_the_session_does_not_list_refuse_the_table(): void {
		$this->source->execute( 'CREATE TABLE kinds_unlisted (id INT NOT NULL PRIMARY KEY, a INT, KEY by_a (a), KEY by_a_again (a)) ENGINE=InnoDB' );

		$this->dump();
		$this->source->execute( 'SET SESSION max_error_count = 0' );
		try {
			$this->restore();
			self::fail( 'A shadow whose warnings the session did not list was imported.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 1, $refused->context()['warnings'] ?? null, $refused->getMessage() );
			self::assertSame( 'database_restore_failed', DatabasePreview::classified( $refused )->context()['code'] ?? null );
		}
	}

	/**
	 * How the server's CREATE of a shadow fails, what the session then lists, and whether the
	 * import goes on: only if each warning is one of TableImporter::AS_WRITTEN and the session
	 * lists each. Null lists nothing: the server is gone after the failure.
	 *
	 * @return iterable<string, array{array<string, int>, list<int>|null, bool}> Context, listed numbers, accepted.
	 */
	public static function failures(): iterable {
		yield 'each warning of a table created as written' => [
			[
				'warnings' => 6,
				'warning'  => 1681,
			],
			[ 1681, 1287, 1831, 3674, 3719, 3778 ],
			true,
		];
		yield 'an option that the engine ignored' => [
			[
				'warnings' => 1,
				'warning'  => 1478,
			],
			[ 1478 ],
			false,
		];
		yield 'a deprecation and an option that the engine ignored' => [
			[
				'warnings' => 2,
				'warning'  => 1681,
			],
			[ 1681, 1478 ],
			false,
		];
		yield 'fewer listed than counted' => [
			[
				'warnings' => 2,
				'warning'  => 1681,
			],
			[ 1681 ],
			false,
		];
		yield 'an error, after which the server is gone' => [ [ 'code' => 1142 ], null, false ];
	}

	/**
	 * A server that says more than that it created the shadow as written, as InnoDB does when it
	 * ignores an option, refuses the shadow, as every warning refuses a statement of the import,
	 * with the failure as it came; so does an error, after which the import asks the server
	 * nothing. The shadow is created on the server; how its CREATE fails is the case's.
	 *
	 * @param array<string, int> $context  Context of the failure.
	 * @param list<int>|null     $listed   Numbers that the session lists, or null if it is gone.
	 * @param bool               $accepted Whether the import goes on.
	 */
	#[DataProvider( 'failures' )]
	public function test_a_shadow_is_refused_unless_each_warning_says_that_it_was_created_as_written( array $context, ?array $listed, bool $accepted ): void {
		$this->source->execute( 'CREATE TABLE kinds_warned (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB' );
		$this->source->execute( 'INSERT INTO kinds_warned VALUES (1)' );

		$this->dump();
		$connection = new class( new RestoreConnection( $this->source->mysqli ), $context, $listed ) implements Connection {
			public string $shadow = '';

			private bool $created = false;

			/**
			 * @param array<string, int> $context
			 * @param list<int>|null     $listed
			 */
			public function __construct( private readonly Connection $site, private readonly array $context, private readonly ?array $listed ) {
			}

			public function rows( string $sql ): array {
				if ( $this->created && 'SHOW WARNINGS' === $sql ) {
					if ( null === $this->listed ) {
						DatabaseFailed::raise( 'The database connection was lost.', [ 'code' => 2006 ] );
					}
					return array_map(
						static fn ( int $code ): array => [
							'Level'   => 'Warning',
							'Code'    => (string) $code,
							'Message' => 'A warning of the case.',
						],
						$this->listed
					);
				}
				return $this->site->rows( $sql );
			}

			public function execute( string $sql ): int {
				$affected = $this->site->execute( $sql );
				if ( ! $this->created && str_starts_with( $sql, 'CREATE TABLE `' . $this->shadow . '` ' ) ) {
					$this->created = true;
					DatabaseFailed::raise( isset( $this->context['warnings'] ) ? 'The database reported a warning while restoring; the batch was refused.' : 'The database refused a restore statement.', $this->context );
				}
				return $affected;
			}
		};

		$named = static function ( TableImporter $importer ) use ( $connection ): void {
			$connection->shadow = $importer->tables->shadow( 0 );
		};
		try {
			$shadow = $this->restore( $connection, $named )->tables->shadow( 0 );
			self::assertTrue( $accepted, 'The shadow was imported.' );
			self::assertSame( self::rows( $this->source, 'kinds_warned' ), self::rows( $this->source, $shadow ) );
		} catch ( DatabaseFailed $refused ) {
			self::assertFalse( $accepted, $refused->getMessage() );
			self::assertSame( $context, $refused->context() );
		}
	}

	/**
	 * The column types of each server come back with their values: MySQL 8's geomcollection and a
	 * point of a spatial reference system, MariaDB's UUID (from 10.7), INET4 (from 10.10) and
	 * INET6. A geometry collection that an earlier version of the plugin dumped as text gives the
	 * same bytes as the binary that the dump writes now.
	 */
	public function test_the_types_of_the_server_come_back_with_their_values(): void {
		if ( $this->mariadb() ) {
			$columns = [ 'b INET6', 'g GEOMETRYCOLLECTION' ];
			$values  = [ "'2001:db8::1'", "ST_GeomFromText('GEOMETRYCOLLECTION(POINT(1 2))')" ];
			if ( $this->at_least( '10.7' ) ) {
				array_push( $columns, 'u UUID' );
				array_push( $values, "'123e4567-e89b-12d3-a456-426614174000'" );
			}
			if ( $this->at_least( '10.10' ) ) {
				array_push( $columns, 'a INET4' );
				array_push( $values, "'192.0.2.1'" );
			}
		} else {
			$columns = [ 'g GEOMETRYCOLLECTION', 'p POINT NOT NULL SRID 4326', 'SPATIAL KEY by_place (p)' ];
			$values  = [ "ST_GeomFromText('GEOMETRYCOLLECTION(POINT(1 2))')", "ST_GeomFromText('POINT(48.2 16.4)', 4326)" ];
		}
		$names = array_values( array_filter( array_map( static fn ( string $column ): string => explode( ' ', $column )[0], $columns ), static fn ( string $name ): bool => 'SPATIAL' !== $name ) );
		$this->source->execute( 'CREATE TABLE kinds_types (id INT NOT NULL PRIMARY KEY, ' . implode( ', ', $columns ) . ') ENGINE=InnoDB' );
		$this->source->execute( 'INSERT INTO kinds_types (id, ' . implode( ', ', $names ) . ') VALUES (1, ' . implode( ', ', $values ) . ')' );
		$empty = $this->mariadb() ? [] : [ "ST_GeomFromText('GEOMETRYCOLLECTION EMPTY')", "ST_GeomFromText('POINT(0 0)', 4326)" ];
		if ( [] !== $empty ) {
			$this->source->execute( 'INSERT INTO kinds_types (id, g, p) VALUES (2, ' . implode( ', ', $empty ) . ')' );
		}

		$this->dump();
		$shadow = $this->restore()->tables->shadow( 0 );

		self::assertSame( self::definition( $this->source, 'kinds_types' ), self::definition( $this->source, $shadow ) );
		self::assertSame( self::rows( $this->source, 'kinds_types' ), self::rows( $this->source, $shadow ) );
		if ( ! $this->mariadb() ) {
			// An empty collection's bytes are valid UTF-8, so that an earlier dump wrote them as a string.
			$bytes = (string) $this->source->rows( 'SELECT g FROM kinds_types WHERE id = 2' )[0]['g'];
			$this->source->execute( 'INSERT INTO `' . $shadow . '` (id, g, p) VALUES (3, ' . SqlFormatter::value( $bytes, SqlFormatter::TEXT ) . ", ST_GeomFromText('POINT(0 0)', 4326))" );
			self::assertSame( $bytes, $this->source->rows( 'SELECT g FROM `' . $shadow . '` WHERE id = 3' )[0]['g'] );
		}
	}

	/**
	 * The clauses that each server writes in an executable comment, or as MariaDB's own words,
	 * come back: on MySQL an invisible column and key, a CHECK that is not enforced and the growth
	 * of the table's tablespace; on MariaDB an invisible column, an ignored key and compressed
	 * columns.
	 */
	public function test_the_clauses_of_the_executable_comments_and_words_of_the_server_come_back(): void {
		if ( $this->mariadb() ) {
			$this->source->execute( 'CREATE TABLE kinds_clauses (id INT NOT NULL PRIMARY KEY, a INT INVISIBLE, t TEXT COMPRESSED, v VARCHAR(100) COMPRESSED, KEY by_a (a) IGNORED) ENGINE=InnoDB' );
		} else {
			$this->source->execute( 'CREATE TABLE kinds_clauses (id INT NOT NULL PRIMARY KEY, a INT INVISIBLE, t TEXT COLLATE utf8mb4_unicode_ci, v VARCHAR(100) COLLATE utf8mb4_unicode_ci, KEY by_a (a) INVISIBLE, CONSTRAINT kinds_positive CHECK (a > 0) NOT ENFORCED) ENGINE=InnoDB AUTOEXTEND_SIZE=4M' );
		}
		$this->source->execute( "INSERT INTO kinds_clauses (id, a, t, v) VALUES (1, -5, REPEAT('text ', 40), 'short'), (2, NULL, NULL, NULL)" );

		$this->dump();
		$shadow = $this->restore()->tables->shadow( 0 );

		$definition = self::definition( $this->source, 'kinds_clauses' );
		self::assertStringContainsString( $this->mariadb() ? ' IGNORED' : '/*!80000 INVISIBLE */', $definition );
		self::assertSame( $definition, self::definition( $this->source, $shadow ) );
		self::assertSame( self::rows( $this->source, 'kinds_clauses', 'id, a, t, v' ), self::rows( $this->source, $shadow, 'id, a, t, v' ) );
	}

	/**
	 * The options that InnoDB stores come back with an InnoDB table: MyISAM's, which it keeps
	 * without using them, MySQL's COMPRESSION and MariaDB's PAGE_CHECKSUM and TRANSACTIONAL. A
	 * table of another engine is read into an InnoDB shadow with the same options, without a
	 * layout that InnoDB lacks; the exchange does not apply it (snapshot_engine).
	 */
	public function test_the_table_options_that_innodb_stores_come_back(): void {
		$options = 'MIN_ROWS=10 MAX_ROWS=1000 AVG_ROW_LENGTH=100 PACK_KEYS=1 CHECKSUM=1 DELAY_KEY_WRITE=1 STATS_PERSISTENT=0';
		$tables  = [
			'kinds_innodb' => 'ENGINE=InnoDB ' . $options . ( $this->mariadb() ? ' PAGE_CHECKSUM=1 TRANSACTIONAL=1' : " COMPRESSION='none'" ),
			'kinds_myisam' => 'ENGINE=MyISAM ROW_FORMAT=FIXED ' . $options,
			'kinds_memory' => 'ENGINE=MEMORY MAX_ROWS=500',
		];
		if ( $this->mariadb() ) {
			$tables['kinds_aria'] = 'ENGINE=Aria PAGE_CHECKSUM=1 TRANSACTIONAL=1';
		}
		foreach ( $tables as $table => $clause ) {
			$this->source->execute( 'CREATE TABLE ' . $table . ' (id INT NOT NULL PRIMARY KEY, n INT) ' . $clause );
			$this->source->execute( 'INSERT INTO ' . $table . ' VALUES (1, 10), (2, NULL)' );
		}

		$this->dump();
		$importer = $this->restore();

		foreach ( array_keys( $tables ) as $table ) {
			$shadow = $this->shadow( $importer, $table );
			$source = (string) preg_replace( '/ ENGINE=\w+/', ' ENGINE=InnoDB', (string) preg_replace( '/ ROW_FORMAT=(?:FIXED|PAGE)/', '', self::definition( $this->source, $table ) ) );
			self::assertSame( $source, self::definition( $this->source, $shadow ), $table );
			self::assertSame( self::rows( $this->source, $table ), self::rows( $this->source, $shadow ), $table );
		}
	}

	/**
	 * A default of the clock, of chance or of a function of its arguments comes back as the server
	 * wrote it, MySQL's in parentheses and MariaDB's as a bare call, and the rows keep the values
	 * that the defaults gave on the site: the import names every column, so that no default runs
	 * in the restore's session.
	 */
	public function test_the_defaults_of_the_clock_chance_and_their_arguments_come_back(): void {
		$collate = $this->mariadb() ? '' : ' COLLATE utf8mb4_unicode_ci';
		$columns = [
			"u CHAR(36)$collate DEFAULT (uuid())",
			's BIGINT UNSIGNED DEFAULT (uuid_short())',
			'r DOUBLE DEFAULT (rand())',
			'f BIGINT DEFAULT (floor(rand() * 1000))',
			'd DATE DEFAULT (curdate())',
			'n DATETIME(6) DEFAULT (now(6))',
			'later DATETIME DEFAULT (now() + INTERVAL 90 MINUTE)',
			'ja JSON DEFAULT (json_array())',
			"jk JSON DEFAULT (json_object('k', 1, 'a', json_array(1, 'x', NULL)))",
			"c VARCHAR(10)$collate DEFAULT (concat('a', 'b'))",
			'p INT DEFAULT (id + 1)',
			'm INT DEFAULT (-1)',
		];
		if ( ! $this->mariadb() ) {
			array_push( $columns, 'b BINARY(16) DEFAULT (uuid_to_bin(uuid()))', 'h DATETIME DEFAULT (date_add(now(), INTERVAL \'1:30\' HOUR_MINUTE))' );
		}
		$this->source->execute( 'CREATE TABLE kinds_defaults (id INT NOT NULL PRIMARY KEY, ' . implode( ', ', $columns ) . ') ENGINE=InnoDB' );
		$this->source->execute( 'INSERT INTO kinds_defaults (id) VALUES (1), (2)' );

		$this->dump();
		$shadow = $this->restore()->tables->shadow( 0 );

		$definition = self::definition( $this->source, 'kinds_defaults' );
		self::assertStringContainsString( $this->mariadb() ? 'DEFAULT uuid()' : 'DEFAULT (uuid())', $definition );
		self::assertSame( $definition, self::definition( $this->source, $shadow ) );
		self::assertSame( self::rows( $this->source, 'kinds_defaults' ), self::rows( $this->source, $shadow ) );
	}

	/**
	 * A default that reads the session that inserts a row, or takes a sequence's next value, is
	 * refused with database_restore_default and the table, whose text names the column, and the
	 * backup names the table when it is taken: the account on both, a variable and a sequence on
	 * MariaDB.
	 */
	public function test_a_default_that_reads_the_session_is_refused_with_its_column_and_named_by_the_backup(): void {
		$cases = [ 'kinds_account' => 'u VARCHAR(300) DEFAULT ' . ( $this->mariadb() ? 'current_user()' : '(current_user())' ) ];
		if ( $this->mariadb() ) {
			$this->source->execute( 'CREATE SEQUENCE kinds_next' );
			$cases['kinds_variable'] = 'u VARCHAR(300) DEFAULT @kinds_x';
			$cases['kinds_sequence'] = 'u BIGINT DEFAULT nextval(kinds_next)';
		}
		foreach ( $cases as $table => $column ) {
			$this->source->execute( 'CREATE TABLE ' . $table . ' (id INT NOT NULL PRIMARY KEY, ' . $column . ') ENGINE=InnoDB' );
			$this->source->execute( 'INSERT INTO ' . $table . ' (id, u) VALUES (1, NULL)' );

			$this->dump();
			self::assertCount( 1, $this->warnings, $table );
			self::assertStringStartsWith( 'Database table "' . $table . '" has a definition that the plugin\'s restore does not read, so it stops at this table: The default of column "u" ', $this->warnings[0] );
			try {
				$this->restore();
				self::fail( 'A default that reads the session was imported: ' . $table );
			} catch ( FormatException $refused ) {
				self::assertSame( 'The default of column "u" of a table of the dump is an expression that the plugin\'s restore does not read.', $refused->getMessage() );
				self::assertSame(
					[
						'code'  => 'database_restore_default',
						'table' => $table,
					],
					DatabasePreview::unread( $refused )->context()
				);
			}
			$this->source->execute( 'DROP TABLE ' . $table );
			$this->clean();
		}
	}

	/**
	 * A table that the restore refuses on purpose is refused with the parser's text, which the
	 * rehearsal reports as database_restore_format, and the backup names it when it is taken: a
	 * partitioned table on both, MySQL's attributes of a secondary engine, MariaDB's page
	 * compression and history of a table. Before, the backup said nothing of any of them.
	 */
	public function test_a_table_that_the_restore_refuses_on_purpose_is_named_by_the_backup(): void {
		$cases = [ 'kinds_partitions' => 'PARTITION BY RANGE (id) (PARTITION p0 VALUES LESS THAN (10), PARTITION p1 VALUES LESS THAN MAXVALUE)' ];
		if ( $this->mariadb() ) {
			$cases['kinds_compressed'] = 'PAGE_COMPRESSED=1';
			$cases['kinds_versioned']  = 'WITH SYSTEM VERSIONING';
		} else {
			$cases['kinds_secondary'] = "SECONDARY_ENGINE_ATTRIBUTE='{}'";
		}
		foreach ( $cases as $table => $clause ) {
			$this->source->execute( 'CREATE TABLE ' . $table . ' (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB ' . $clause );
			$this->source->execute( 'INSERT INTO ' . $table . ' VALUES (1)' );

			$this->dump();
			self::assertCount( 1, $this->warnings, $table );
			self::assertStringStartsWith( 'Database table "' . $table . '" has a definition that the plugin\'s restore does not read, so it stops at this table: ', $this->warnings[0] );
			try {
				$this->restore();
				self::fail( 'A table that the restore refuses on purpose was imported: ' . $table );
			} catch ( FormatException $refused ) {
				self::assertStringContainsString( ': ' . $refused->getMessage() . ' ', $this->warnings[0] );
				self::assertSame( [ 'code' => 'database_restore_format' ], DatabasePreview::unread( $refused )->context() );
			}
			$this->source->execute( 'DROP TABLE ' . $table );
			$this->clean();
		}
	}

	/**
	 * Dumps the tables of the source database whose names start with the prefix into the test's
	 * directory, each file read to its end at once, and keeps the warnings of their sources.
	 */
	private function dump(): void {
		$this->warnings = [];
		foreach ( ( new DatabaseDump( $this->source, $this->directory . '/state.json', self::PREFIX, [], 1767323100, null ) )->files() as $file ) {
			$source = ( $file->source )( null );
			$handle = fopen( $this->directory . '/' . $file->name, 'wb' );
			self::assertIsResource( $handle );
			for ( $bytes = $source->read( 65536 ); '' !== $bytes; $bytes = $source->read( 65536 ) ) {
				self::assertSame( strlen( $bytes ), fwrite( $handle, $bytes ) );
			}
			fclose( $handle );
			if ( $source instanceof TableSource ) {
				array_push( $this->warnings, ...$source->warnings() );
			}
		}
	}

	/**
	 * Imports the dump's tables into shadow tables of the source database, as a rehearsal does,
	 * through the restore's connection to the source database or another.
	 *
	 * @param Connection|null                $connection Connection of the import.
	 * @param \Closure(TableImporter):void|null $before     Called with the importer before its first tick.
	 */
	private function restore( ?Connection $connection = null, ?\Closure $before = null ): TableImporter {
		$this->manifest = Manifest::parse( (string) file_get_contents( $this->directory . '/manifest.json' ), self::PREFIX );
		$importer       = new TableImporter( $connection ?? new RestoreConnection( $this->source->mysqli ), $this->manifest, $this->directory, bin2hex( random_bytes( 16 ) ) );
		if ( null !== $before ) {
			$before( $importer );
		}
		for ( $tick = 0; $tick < 100; ++$tick ) {
			if ( $importer->tick( 1 )['done'] ) {
				return $importer;
			}
		}
		self::fail( 'The import did not complete in 100 units.' );
	}

	/** The shadow of a table of the last import. */
	private function shadow( TableImporter $importer, string $table ): string {
		$number = array_search( $table, array_column( $this->manifest->tables ?? [], 'name' ), true );
		self::assertIsInt( $number, $table );
		return $importer->tables->shadow( $number );
	}

	/** Removes the dump and the tables that an import left, for the next dump of the same test. */
	private function clean(): void {
		foreach ( $this->source->rows( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME NOT LIKE 'kinds\\_%'" ) as $row ) {
			$this->source->execute( 'DROP TABLE ' . SqlFormatter::identifier( (string) $row['name'] ) );
		}
		TempDir::remove( $this->directory );
		$this->directory = TempDir::create( 'dump-kinds' );
	}

	/**
	 * What SHOW CREATE TABLE writes for a table, under one name, without what a shadow has of its
	 * own: its comment, the names of its CHECK constraints and the counter of AUTO_INCREMENT.
	 */
	private static function definition( MysqliConnection $db, string $table ): string {
		$create = (string) $db->rows( 'SHOW CREATE TABLE ' . SqlFormatter::identifier( $table ) )[0]['Create Table'];
		$create = 'CREATE TABLE `T`' . substr( $create, strlen( 'CREATE TABLE ' . SqlFormatter::identifier( $table ) ) );
		$create = (string) preg_replace( "/ COMMENT='(?:[^'\\\\]|''|\\\\.)*'\\z/", '', $create );
		$create = (string) preg_replace( '/CONSTRAINT `(?:[^`]|``)*` CHECK/', 'CONSTRAINT CHECK', $create );
		return (string) preg_replace( '/ AUTO_INCREMENT=\d+/', '', $create );
	}

	/**
	 * The rows of a table in order.
	 *
	 * @return list<array<string, string|null>> Rows.
	 */
	private static function rows( MysqliConnection $db, string $table, string $columns = '*' ): array {
		return $db->rows( 'SELECT ' . $columns . ' FROM ' . SqlFormatter::identifier( $table ) . ' ORDER BY id' );
	}

	private function mariadb(): bool {
		return str_contains( $this->version(), 'MariaDB' );
	}

	/** Whether the server is MariaDB of at least this version. */
	private function at_least( string $version ): bool {
		return 1 === preg_match( '/\A\d+\.\d+\.\d+/', $this->version(), $match ) && version_compare( $match[0], $version, '>=' );
	}

	private function version(): string {
		return (string) $this->source->rows( 'SELECT VERSION() AS version' )[0]['version'];
	}
}
