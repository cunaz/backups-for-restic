<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Database\Dump\DatabaseDump;
use BackupsForRestic\Database\Dump\DedicatedConnection;
use BackupsForRestic\Database\Dump\SqlFormatter;
use BackupsForRestic\Database\Restore\Manifest;
use BackupsForRestic\Database\Restore\MysqliConnection as RestoreConnection;
use BackupsForRestic\Database\Restore\TableImporter;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * Line breaks in what SHOW CREATE writes, from the dump to a restore on a real server (issue
 * #88). Each case dumps tables and views of its own and imports them into a database of its own
 * with the command-line client, as the recovery guide describes, or through the plugin's
 * import into shadow tables, and compares what SHOW CREATE writes and the stored values. The
 * servers write a line break escaped in a string, except MySQL in the comment of a partition,
 * and as it is in a name, which has no escape.
 * Needs a server (root over the local socket, or BFR_TEST_MYSQL_HOST/USER/PASSWORD).
 */
final class DumpStatementLinesRoundTripTest extends TestCase {

	/** Every kind of line break and a tab, between text. */
	private const string TEXT = "lf\n|crlf\r\n|cr\r|tab\t|end";

	private const string PREFIX = 'lines_';

	private static ?MysqliConnection $admin = null;

	private MysqliConnection $source;

	private MysqliConnection $target;

	private string $source_name = '';

	private string $target_name = '';

	private string $directory = '';

	/** @var list<string> Warnings of the table sources of the last dump. */
	private array $warnings = [];

	/** @var list<string> Statements that drop the accounts and roles a test created. */
	private array $drops = [];

	public static function setUpBeforeClass(): void {
		self::$admin = MysqliConnection::connect();
		if ( null === self::$admin ) {
			self::markTestSkipped( 'No MySQL or MariaDB server is reachable.' );
		}
	}

	protected function setUp(): void {
		$suffix            = bin2hex( random_bytes( 4 ) );
		$this->source_name = 'bfr_lines_source_' . $suffix;
		$this->target_name = 'bfr_lines_target_' . $suffix;
		foreach ( [ $this->source_name, $this->target_name ] as $name ) {
			self::$admin?->execute( 'CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
		}
		$this->source    = self::database( $this->source_name );
		$this->target    = self::database( $this->target_name );
		$this->directory = TempDir::create( 'dump-lines' );
	}

	protected function tearDown(): void {
		foreach ( [ $this->source_name, $this->target_name ] as $name ) {
			self::$admin?->execute( 'DROP DATABASE IF EXISTS `' . $name . '`' );
		}
		foreach ( $this->drops as $drop ) {
			self::$admin?->execute( $drop );
		}
		TempDir::remove( $this->directory );
	}

	/**
	 * The servers escape a line break in every string that the plugin's restore reads: in a
	 * default, a member of an ENUM or a SET, the comment of a column, a key or the table, a CHECK,
	 * a generated column and a view. Each comes back byte for byte through a client and through
	 * the plugin's import, which keeps the table's comment for the exchange. This passed before
	 * the fix too, which joined lines only between tokens here; it holds the scanner to it.
	 */
	public function test_line_breaks_in_strings_come_back_unchanged_through_a_client_and_the_plugin(): void {
		$text = SqlFormatter::value( self::TEXT, SqlFormatter::TEXT );
		// The columns name their collation: MySQL 8 prints the character set of a column whose
		// collation was named, as the dump's CREATE TABLE names that of every text column.
		$collate = 'COLLATE utf8mb4_unicode_ci';
		$this->source->execute( "CREATE TABLE lines_strings (id INT NOT NULL PRIMARY KEY, a VARCHAR(64) $collate DEFAULT $text COMMENT $text, e ENUM($text, 'plain') $collate DEFAULT 'plain', s SET($text, 'x') $collate DEFAULT 'x', c VARCHAR(64) $collate, g VARCHAR(128) $collate AS (CONCAT(c, $text)) VIRTUAL, KEY k (c) COMMENT $text, CONSTRAINT lines_strings_check CHECK (c <> $text)) ENGINE=InnoDB COMMENT=$text" );
		$this->source->execute( "INSERT INTO lines_strings (id, c) VALUES (1, 'one')" );
		$this->source->execute( "INSERT INTO lines_strings (id, a, e, s, c) VALUES (2, 'a\\rb', $text, $text, 'two\\r\\n')" );
		$this->source->execute( "CREATE VIEW lines_view AS SELECT id, $text AS t, CONCAT(c, $text) AS u FROM lines_strings" );

		$this->dump();
		$this->import();

		self::assertSame( self::create( $this->source, 'TABLE', 'lines_strings' ), self::create( $this->target, 'TABLE', 'lines_strings' ) );
		self::assertSame( self::create( $this->source, 'VIEW', 'lines_view' ), self::create( $this->target, 'VIEW', 'lines_view' ) );
		foreach ( [ 'lines_strings', 'lines_view' ] as $name ) {
			self::assertSame( $this->source->rows( 'SELECT * FROM ' . $name . ' ORDER BY id' ), $this->target->rows( 'SELECT * FROM ' . $name . ' ORDER BY id' ), $name );
		}

		$importer = $this->restore();
		$shadow   = $importer->tables->shadow( 0 );
		self::assertSame( $this->source->rows( 'SHOW FULL COLUMNS FROM lines_strings' ), $this->source->rows( 'SHOW FULL COLUMNS FROM `' . $shadow . '`' ) );
		self::assertSame( self::expressions( $this->source, 'lines_strings' ), self::expressions( $this->source, $shadow ) );
		self::assertSame( $this->source->rows( 'SELECT * FROM lines_strings ORDER BY id' ), $this->source->rows( 'SELECT * FROM `' . $shadow . '` ORDER BY id' ) );
		// The shadow has a comment of its own; the ledger keeps the table's for the exchange.
		$kept = $this->source->rows( 'SELECT original_comment FROM `' . $importer->tables->progress() . '` WHERE id > 0' );
		self::assertCount( 1, $kept );
		self::assertSame( [ [ 'comment' => self::TEXT ] ], $this->source->rows( 'SELECT ' . $kept[0]['original_comment'] . ' AS comment' ) );
	}

	/**
	 * A name keeps its line break, since SQL has no escape for one: the statement spans lines,
	 * and the client reads it up to the closing backtick. Before the fix the dump joined the lines
	 * of the CREATE TABLE with a space, but named the columns as they are in its INSERT
	 * statements, so that the client stopped at the first one with error 1054.
	 */
	public function test_names_with_line_breaks_come_back_exactly_through_a_client(): void {
		$this->names_table( true );

		$this->dump();
		$this->import();

		self::assertSame( self::create( $this->source, 'TABLE', 'lines_names' ), self::create( $this->target, 'TABLE', 'lines_names' ) );
		self::assertSame( $this->source->rows( 'SELECT * FROM lines_names' ), $this->target->rows( 'SELECT * FROM lines_names' ) );
		self::assertCount( 1, $this->warnings );
		self::assertStringStartsWith( 'Database table "lines_names" has a line break in a name of its definition', $this->warnings[0] );
	}

	/** @return iterable<string, array{bool}> */
	public static function with_and_without_rows(): iterable {
		yield 'with rows' => [ true ];
		yield 'without rows' => [ false ];
	}

	/**
	 * The plugin's import reads a statement per line, so it refuses such a table with a code of
	 * its own and the table's name. Before the fix it read the CREATE TABLE that the dump had
	 * joined: it restored a table without rows under other names, and stopped at the first
	 * INSERT of one with rows with the parser's refusal of a statement that is not one line.
	 */
	#[DataProvider( 'with_and_without_rows' )]
	public function test_the_plugins_import_refuses_a_line_break_in_a_name_with_a_code_of_its_own( bool $rows ): void {
		$this->names_table( $rows );
		$this->dump();

		try {
			$this->restore();
			self::fail( 'The import read a table whose statements span lines.' );
		} catch ( FormatException $refused ) {
			self::assertSame(
				[
					'code'  => 'database_restore_line_break',
					'table' => 'lines_names',
				],
				$refused->context()
			);
		}
	}

	/**
	 * The dump reads an InnoDB table inside the snapshot of its own connection, so it needs the
	 * engine: the option after the definitions, which a column's name can copy and before which
	 * MySQL writes AUTOEXTEND_SIZE in an executable comment. Before the fix the dump took the first
	 * line that started with ") ENGINE=", read the first table as MyISAM and found no engine for
	 * the second, and read both outside the snapshot: their 600 rows in two pages, at two moments.
	 */
	public function test_a_table_is_read_inside_the_snapshot_whatever_stands_before_its_engine(): void {
		$tables = [ 'lines_engine' ];
		$this->source->execute( "CREATE TABLE lines_engine (id INT NOT NULL PRIMARY KEY, `a\n) ENGINE=MyISAM` INT) ENGINE=InnoDB" );
		if ( ! $this->mariadb() ) {
			$this->source->execute( 'CREATE TABLE lines_extent (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB AUTOEXTEND_SIZE=4M' );
			$tables[] = 'lines_extent';
		}
		// More rows than the first page of a table holds, 500.
		$values = implode( ', ', array_map( static fn ( int $id ): string => '(' . $id . ')', range( 1, 600 ) ) );
		foreach ( $tables as $table ) {
			$this->source->execute( 'INSERT INTO ' . $table . ' (id) VALUES ' . $values );
		}
		$name = $this->source_name;

		$manifest = $this->dump( static fn ( ?string $time_zone ): DedicatedConnection => new DedicatedConnection( self::database( $name )->mysqli, $time_zone ) );

		$read = array_column( $manifest['tables'], 'snapshot', 'name' );
		ksort( $read, SORT_STRING );
		self::assertSame( array_fill_keys( $tables, true ), $read );
	}

	/**
	 * MySQL writes the partitions of a table in an executable comment, and the line breaks of a
	 * partition's comment there as they are: the one string of SHOW CREATE TABLE where it does.
	 * The dump escapes them. Before the fix it joined the lines, so that the comment came back
	 * with spaces on MySQL; MariaDB escapes them itself.
	 */
	public function test_a_partition_comment_with_line_breaks_comes_back_unchanged_through_a_client(): void {
		$text = SqlFormatter::value( self::TEXT, SqlFormatter::TEXT );
		$this->source->execute( "CREATE TABLE lines_parts (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB PARTITION BY RANGE (id) (PARTITION p0 VALUES LESS THAN (10) COMMENT $text, PARTITION p1 VALUES LESS THAN MAXVALUE)" );
		$this->source->execute( 'INSERT INTO lines_parts VALUES (1), (20)' );

		$this->dump();
		$this->import();

		self::assertSame( self::create( $this->source, 'TABLE', 'lines_parts' ), self::create( $this->target, 'TABLE', 'lines_parts' ) );
		$comments = "SELECT PARTITION_NAME, PARTITION_COMMENT FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lines_parts' ORDER BY PARTITION_NAME";
		self::assertSame( self::TEXT, $this->target->rows( $comments )[0]['PARTITION_COMMENT'] );
		self::assertSame( $this->source->rows( 'SELECT id FROM lines_parts ORDER BY id' ), $this->target->rows( 'SELECT id FROM lines_parts ORDER BY id' ) );
	}

	/**
	 * The dump leaves out a view's definer, which can hold a space in its user or host, and which
	 * MariaDB writes without a host for a role. Before the fix the dump left out the definer up
	 * to the first space, and the client stopped at the rest of it with error 1064.
	 */
	public function test_a_view_whose_definer_holds_a_space_comes_back_through_a_client(): void {
		$suffix = bin2hex( random_bytes( 3 ) );
		$user   = SqlFormatter::value( 'lines user ' . $suffix, SqlFormatter::TEXT ) . "@'local host'";
		self::$admin?->execute( 'CREATE USER ' . $user );
		$this->drops[] = 'DROP USER IF EXISTS ' . $user;
		$this->source->execute( 'CREATE DEFINER=' . $user . ' SQL SECURITY DEFINER VIEW lines_definer AS SELECT 1 AS one' );
		$views = [ 'lines_definer' => [ [ 'one' => '1' ] ] ];
		if ( $this->mariadb() ) {
			$role = SqlFormatter::value( 'lines role ' . $suffix, SqlFormatter::TEXT );
			self::$admin?->execute( 'CREATE ROLE ' . $role );
			$this->drops[] = 'DROP ROLE IF EXISTS ' . $role;
			$this->source->execute( 'CREATE DEFINER=' . $role . ' SQL SECURITY DEFINER VIEW lines_role AS SELECT 2 AS two' );
			$views['lines_role'] = [ [ 'two' => '2' ] ];
		}

		$this->dump();
		$this->import();

		foreach ( $views as $view => $rows ) {
			self::assertSame( self::create( $this->source, 'VIEW', $view ), self::create( $this->target, 'VIEW', $view ) );
			// The view runs with the definer of the import, the account that imported it.
			self::assertSame( $rows, $this->target->rows( 'SELECT * FROM ' . $view ) );
		}
	}

	/**
	 * A view's column can have a name with a line break, even one that reads like a comment or
	 * an engine option on the line after it. Before the fix the dump joined the lines, and the
	 * view came back with other column names.
	 */
	public function test_a_view_alias_with_a_line_break_comes_back_exactly_through_a_client(): void {
		$this->source->execute( "CREATE VIEW lines_alias AS SELECT 1 AS `a\n-- b`, 2 AS `c\r\nd`, 3 AS `e\rf`, 4 AS `g\n) ENGINE=MyISAM`" );

		$this->dump();
		$this->import();

		self::assertSame( self::create( $this->source, 'VIEW', 'lines_alias' ), self::create( $this->target, 'VIEW', 'lines_alias' ) );
		self::assertSame( $this->source->rows( 'SELECT * FROM lines_alias' ), $this->target->rows( 'SELECT * FROM lines_alias' ) );
	}

	/**
	 * Each table's file starts with a comment that names the table. A line break in the name
	 * ended the comment, and the client ran what followed in the name as SQL: here a statement
	 * that creates a table. The comment now writes the line break as \n. The plugin's restore
	 * refuses such a name (database_restore_name).
	 */
	public function test_a_table_name_with_a_line_break_runs_nothing_of_it_in_a_client_import(): void {
		$name = "lines_x\nCREATE TABLE lines_injected (id INT); -- x";
		$this->source->execute( 'CREATE TABLE ' . SqlFormatter::identifier( $name ) . ' (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB' );

		$this->dump();
		$this->import();

		self::assertSame( [ $name ], self::tables( $this->target ) );
		self::assertSame( self::create( $this->source, 'TABLE', $name ), self::create( $this->target, 'TABLE', $name ) );
	}

	/**
	 * A table whose column, key and constraint names hold line breaks of each kind, one of them
	 * written like the option after the definitions, and a tab.
	 */
	private function names_table( bool $rows ): void {
		$this->source->execute( "CREATE TABLE lines_names (`id` INT NOT NULL PRIMARY KEY, `a\n) ENGINE=MyISAM` INT, `b\r\nc` INT, `d\re` INT, `t\tab` INT, KEY `k\nx` (`b\r\nc`), CONSTRAINT `c\ny` CHECK (`d\re` > 0)) ENGINE=InnoDB" );
		if ( $rows ) {
			$this->source->execute( 'INSERT INTO lines_names VALUES (1, 2, 3, 4, 5), (2, NULL, NULL, 6, NULL)' );
		}
	}

	/**
	 * Dumps the tables and views of the source database whose names start with the prefix into
	 * the test's directory, each file read to its end at once.
	 *
	 * @param \Closure|null $dedicated Opens the dump's own connection, or null for the site connection only.
	 * @return array<string, mixed> The decoded manifest.
	 */
	private function dump( ?\Closure $dedicated = null ): array {
		$this->warnings = [];
		foreach ( ( new DatabaseDump( $this->source, $this->directory . '/state.json', self::PREFIX, [], 1767323100, $dedicated ) )->files() as $file ) {
			$source = ( $file->source )( null );
			$handle = fopen( $this->directory . '/' . $file->name, 'wb' );
			self::assertIsResource( $handle );
			for ( $bytes = $source->read( 65536 ); '' !== $bytes; $bytes = $source->read( 65536 ) ) {
				self::assertSame( strlen( $bytes ), fwrite( $handle, $bytes ) );
			}
			fclose( $handle );
			if ( method_exists( $source, 'warnings' ) ) {
				array_push( $this->warnings, ...$source->warnings() );
			}
		}
		$manifest = json_decode( (string) file_get_contents( $this->directory . '/manifest.json' ), true );
		self::assertIsArray( $manifest );
		return $manifest;
	}

	/** Imports the dump's SQL files into the target database with the command-line client. */
	private function import(): void {
		MysqliConnection::import( $this->target_name, array_map( 'strval', (array) glob( $this->directory . '/*.sql' ) ) );
	}

	/** Imports the dump's tables into shadow tables of the source database, as a restore does. */
	private function restore(): TableImporter {
		$manifest = Manifest::parse( (string) file_get_contents( $this->directory . '/manifest.json' ), self::PREFIX );
		$importer = new TableImporter( new RestoreConnection( $this->source->mysqli ), $manifest, $this->directory, bin2hex( random_bytes( 16 ) ) );
		for ( $tick = 0; $tick < 100; ++$tick ) {
			if ( $importer->tick( 1 )['done'] ) {
				return $importer;
			}
		}
		self::fail( 'The import did not complete in 100 units.' );
	}

	/**
	 * What SHOW CREATE writes for a table or a view; for a view without its definer, which an
	 * import sets to the account that imports it.
	 */
	private static function create( MysqliConnection $db, string $type, string $name ): string {
		$row    = $db->rows( 'SHOW CREATE ' . $type . ' ' . SqlFormatter::identifier( $name ) )[0];
		$create = (string) ( 'VIEW' === $type ? $row['Create View'] : $row['Create Table'] );
		return 'VIEW' === $type ? (string) preg_replace( '/ DEFINER=`(?:[^`]|``)*`(?:@`(?:[^`]|``)*`)? /', ' ', $create, 1 ) : $create;
	}

	/**
	 * What a table's definition holds besides its columns: the expressions of generated
	 * columns, the clauses of CHECK constraints, whose names a shadow table replaces, and the
	 * comments of keys.
	 *
	 * @return list<list<array<string, string|null>>> Rows of each.
	 */
	private static function expressions( MysqliConnection $db, string $table ): array {
		$name = SqlFormatter::value( $table, SqlFormatter::TEXT );
		return [
			$db->rows( 'SELECT COLUMN_NAME, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $name . ' ORDER BY ORDINAL_POSITION' ),
			$db->rows( 'SELECT c.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA = t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME = t.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ' . $name . " AND t.CONSTRAINT_TYPE = 'CHECK' ORDER BY c.CHECK_CLAUSE" ),
			$db->rows( 'SELECT INDEX_NAME, INDEX_COMMENT FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $name . ' ORDER BY INDEX_NAME, SEQ_IN_INDEX' ),
		];
	}

	/**
	 * The tables of a database.
	 *
	 * @return list<string> Names in order.
	 */
	private static function tables( MysqliConnection $db ): array {
		return array_map( static fn ( array $row ): string => (string) $row['name'], $db->rows( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME" ) );
	}

	private function mariadb(): bool {
		return str_contains( (string) $this->source->rows( 'SELECT VERSION() AS version' )[0]['version'], 'MariaDB' );
	}

	private static function database( string $name ): MysqliConnection {
		$connection = MysqliConnection::connect( $name );
		self::assertNotNull( $connection );
		return $connection;
	}
}
