<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use BackupsForRestic\Database\Dump\Catalog;
use BackupsForRestic\Database\Dump\Connection;
use BackupsForRestic\Database\Dump\KeyColumn;
use BackupsForRestic\Database\Dump\SqlFormatter;
use BackupsForRestic\Database\Dump\Table;
use BackupsForRestic\Database\Dump\TableSource;
use BackupsForRestic\Database\Restore\CreateStatement;
use BackupsForRestic\Exception\FormatException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the dump writes, the restore reads, or the backup says when it is taken that the table
 * will not restore through the plugin (issue #89). The dump writes a table's definition as SHOW
 * CREATE TABLE gives it, on one line (Catalog), so its list of table options, executable comments
 * and functions is what MySQL 8.0 and 8.4 and MariaDB 10.6, 10.11 and 11.4 write; the cases of
 * tests/Fixtures/Database/show-create keep that for each construct they have. Its list of types is
 * SqlFormatter's, which decides how a value is written. The restore's lists are CreateStatement's
 * and SqlLexer's. A construct that a server writes, recorded without the restore, or a type that
 * the dump knows and the restore does not, fails here.
 */
final class DumpRestoreListsTest extends TestCase {

	private const string FIXTURES = __DIR__ . '/../../Fixtures/Database/show-create';

	/**
	 * The recorded tables that the restore refuses on purpose, by case, with the code that its
	 * refusal carries (null: the parser's text alone, database_restore_format at the rehearsal).
	 * Each is named by the backup when it is taken (TableSource::warnings()).
	 *
	 * - partition-comment: a partitioned table, which the restore has never read;
	 * - secondary-engine: MySQL's attributes of a secondary engine, which belong to the server that
	 *   has that engine;
	 * - page-compressed: MariaDB's attributes of an engine, written as quoted names, which name the
	 *   page format, the encryption or a key of the server's plugins: kept, they could fail or mean
	 *   something else on another server, and left out, the restored table would not be the one
	 *   taken;
	 * - system-versioning: MariaDB's history of a table, which the dump does not read; restored
	 *   without it, every row would start at the restore;
	 * - default-*: a default that reads the session that inserts a row, or takes a sequence's next
	 *   value (CreateStatement::DEFAULTS).
	 *
	 * @var array<string, string|null>
	 */
	private const array REFUSED = [
		'partition-comment' => null,
		'secondary-engine'  => null,
		'page-compressed'   => null,
		'system-versioning' => null,
		'default-session'   => 'database_restore_default',
		'default-variable'  => 'database_restore_default',
		'default-sequence'  => 'database_restore_default',
	];

	/** The recorded tables with a line break in a name, which the restore refuses with a code of its own (#88). */
	private const array LINE_BREAKS = [ 'names-with-breaks', 'table-name-break' ];

	/**
	 * How the dump writes a value of a column, by the family of its type; any other type is text.
	 *
	 * @var array<string, list<string>>
	 */
	private const array FAMILIES = [
		SqlFormatter::BINARY  => [ 'BINARY', 'VARBINARY', 'TINYBLOB', 'BLOB', 'MEDIUMBLOB', 'LONGBLOB', 'GEOMETRY', 'POINT', 'LINESTRING', 'POLYGON', 'MULTIPOINT', 'MULTILINESTRING', 'MULTIPOLYGON', 'GEOMETRYCOLLECTION', 'GEOMCOLLECTION' ],
		SqlFormatter::BIT     => [ 'BIT' ],
		SqlFormatter::FLOAT   => [ 'FLOAT' ],
		SqlFormatter::NUMERIC => [ 'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'BIGINT', 'DECIMAL', 'DOUBLE' ],
	];

	/** @return iterable<string, array{string}> The answers of SHOW CREATE TABLE, by server and case. */
	public static function tables(): iterable {
		foreach ( (array) glob( self::FIXTURES . '/*/*.sql' ) as $file ) {
			if ( str_starts_with( (string) file_get_contents( (string) $file ), 'CREATE TABLE ' ) ) {
				yield basename( dirname( (string) $file ) ) . '/' . basename( (string) $file, '.sql' ) => [ (string) $file ];
			}
		}
	}

	/**
	 * Each table that a server wrote restores through the plugin, and the backup says nothing of
	 * it; or the restore refuses it on purpose, and the backup names it with the parser's reason.
	 * Before, the restore refused a table of each type, option, executable comment and default of
	 * issue #89 that it now reads, and the backup said nothing of any table that it refused.
	 */
	#[DataProvider( 'tables' )]
	public function test_a_table_that_a_server_writes_restores_through_the_plugin_or_the_backup_says_why_not( string $file ): void {
		$case   = basename( $file, '.sql' );
		$answer = (string) file_get_contents( $file );
		self::assertSame( 1, preg_match( '/\ACREATE TABLE `((?:[^`]|``)+)`/', $answer, $match ) );
		$name     = str_replace( '``', '`', $match[1] );
		$create   = ( new Catalog( self::connection( $answer ) ) )->table( $name )->create;
		$warnings = self::warnings( $name, $create );
		if ( in_array( $case, self::LINE_BREAKS, true ) ) {
			self::assertCount( 1, $warnings );
			self::assertStringContainsString( ' has a line break in a name of its definition', $warnings[0] );
			return;
		}
		try {
			CreateStatement::parse( $create . ';', $name, 'bfr_check', 'owner' );
		} catch ( FormatException $refused ) {
			self::assertArrayHasKey( $case, self::REFUSED, 'Refused without a reason in REFUSED: ' . $refused->getMessage() );
			self::assertSame( self::REFUSED[ $case ], $refused->context()['code'] ?? null );
			self::assertCount( 1, $warnings );
			self::assertStringContainsString( ' has a definition that the plugin\'s restore does not read, so it stops at this table: ' . $refused->getMessage() . ' ', $warnings[0] );
			return;
		}
		self::assertArrayNotHasKey( $case, self::REFUSED, 'A table that the restore refuses on purpose was read.' );
		self::assertSame( [], $warnings );
	}

	/** REFUSED and LINE_BREAKS name only cases that a server wrote. */
	public function test_every_case_that_the_restore_refuses_on_purpose_is_recorded(): void {
		$recorded = array_unique( array_map( static fn ( string $name ): string => explode( '/', $name )[1], array_keys( iterator_to_array( self::tables() ) ) ) );
		foreach ( [ ...array_keys( self::REFUSED ), ...self::LINE_BREAKS ] as $case ) {
			self::assertContains( $case, $recorded );
		}
	}

	/**
	 * The backup names a table that the restore does not read with the parser's reason, once,
	 * and a table with a line break in a name only with that warning. Before, it said nothing of
	 * the first.
	 */
	public function test_the_backup_names_a_table_that_the_restore_does_not_read_with_the_parsers_reason(): void {
		self::assertSame(
			[ 'Database table "wp_rows" has a definition that the plugin\'s restore does not read, so it stops at this table: The default of column "u" of a table of the dump is an expression that the plugin\'s restore does not read. The backup holds the table as the database server wrote it, and a database client imports it. Change the table on the site so that later backups restore through the plugin, or restore this backup with a database client as the recovery guide describes.' ],
			self::warnings( 'wp_rows', 'CREATE TABLE `wp_rows` (`id` int NOT NULL, `u` varchar(300) DEFAULT (current_user()), PRIMARY KEY (`id`)) ENGINE=InnoDB' )
		);
		self::assertSame(
			[ 'Database table "wp_rows" has a definition that the plugin\'s restore does not read, so it stops at this table: The database table uses a repeated or unsupported table option. The backup holds the table as the database server wrote it, and a database client imports it. Change the table on the site so that later backups restore through the plugin, or restore this backup with a database client as the recovery guide describes.' ],
			self::warnings( 'wp_rows', 'CREATE TABLE `wp_rows` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB WITH SYSTEM VERSIONING' )
		);
		self::assertCount( 1, self::warnings( "wp\nrows", "CREATE TABLE `wp\nrows` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB WITH SYSTEM VERSIONING" ) );
		self::assertSame( [], self::warnings( 'wp_rows', 'CREATE TABLE `wp_rows` (`id` int NOT NULL, `u` varchar(36) DEFAULT (uuid()), PRIMARY KEY (`id`)) ENGINE=InnoDB' ) );
	}

	/** Each type that the dump writes as other than text is a type that the restore reads. */
	public function test_every_type_that_the_dump_knows_is_a_type_that_the_restore_reads(): void {
		$known = [ 'BIT', 'FLOAT' ];
		foreach ( [ 'BINARY_TYPES', 'NUMERIC_TYPES' ] as $list ) {
			$pattern = ( new \ReflectionClassConstant( SqlFormatter::class, $list ) )->getValue();
			self::assertIsString( $pattern );
			self::assertSame( 1, preg_match( '/\((.+)\)/', $pattern, $match ) );
			array_push( $known, ...array_map( strtoupper( ... ), explode( '|', $match[1] ) ) );
		}
		self::assertSame( [], array_values( array_diff( $known, self::restore_types() ) ) );
	}

	/**
	 * Each column type that a server writes is a type that the restore reads, and the dump writes
	 * its values as those of its family: the spatial types and the byte strings as binary, the
	 * integers and decimals as numbers. Before, MySQL 8's geomcollection was neither: the restore
	 * refused it, and the dump wrote its values as text.
	 *
	 * @return iterable<string, array{string}> The answers with every type of a server.
	 */
	public static function types(): iterable {
		foreach ( self::tables() as $name => [ $file ] ) {
			if ( 1 === preg_match( '/\/(types|type-[a-z0-9]+)$/', $name ) ) {
				yield $name => [ $file ];
			}
		}
	}

	#[DataProvider( 'types' )]
	public function test_every_type_that_a_server_writes_is_read_by_the_restore_and_written_as_its_family( string $file ): void {
		self::assertGreaterThan( 0, preg_match_all( '/^  `[^`]+` (([a-z0-9]+)[^ ,]*(?: unsigned)?)/m', (string) file_get_contents( $file ), $columns, PREG_SET_ORDER ) );
		foreach ( $columns as [ , $type, $word ] ) {
			self::assertContains( strtoupper( $word ), self::restore_types(), $type );
			$family = 'text';
			foreach ( self::FAMILIES as $kind => $words ) {
				if ( in_array( strtoupper( $word ), $words, true ) ) {
					$family = $kind;
				}
			}
			self::assertSame( $family, SqlFormatter::kind( $type ), $type );
		}
	}

	/** @return list<string> The column types of CreateStatement. */
	private static function restore_types(): array {
		$types = ( new \ReflectionClassConstant( CreateStatement::class, 'TYPES' ) )->getValue();
		self::assertIsArray( $types );
		return array_values( array_map( strval( ... ), $types ) );
	}

	/**
	 * What the backup says of the table when it has read its one row.
	 *
	 * @return list<string> Warnings.
	 */
	private static function warnings( string $name, string $create ): array {
		$db     = new class() implements Connection {
			public int $pages = 0;
			public function rows( string $sql ): array {
				return 1 === ++$this->pages ? [ [ 'id' => '7' ] ] : [];
			}
		};
		$source = new TableSource( $db, new Table( $name, $create, [ 'id' => SqlFormatter::NUMERIC ], 'PRIMARY', [ new KeyColumn( 'id', KeyColumn::INTEGER ) ] ), "SET NAMES utf8mb4;\n", null, static function (): void {} );
		while ( '' !== $source->read( 65536 ) ) {
			continue;
		}
		return $source->warnings();
	}

	/** A session in which SHOW CREATE TABLE gives an answer of a server, and the table has no columns or keys to list. */
	private static function connection( string $create ): Connection {
		return new class( $create ) implements Connection {
			public function __construct( private readonly string $create ) {
			}
			public function rows( string $sql ): array {
				if ( 'SELECT @@SESSION.sql_quote_show_create AS quote_names, @@SESSION.sql_mode AS mode' === $sql ) {
					return [
						[
							'quote_names' => '1',
							'mode'        => 'NO_AUTO_VALUE_ON_ZERO',
						],
					];
				}
				return str_starts_with( $sql, 'SHOW CREATE TABLE ' ) ? [ [ 'Create Table' => $this->create ] ] : [];
			}
		};
	}
}
