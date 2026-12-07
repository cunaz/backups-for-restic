<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use BackupsForRestic\Database\Dump\Catalog;
use BackupsForRestic\Database\Dump\Connection;
use BackupsForRestic\Database\Dump\KeyColumn;
use BackupsForRestic\Database\Dump\SqlFormatter;
use BackupsForRestic\Database\Dump\SqlScanner;
use BackupsForRestic\Database\Dump\Table;
use BackupsForRestic\Database\Dump\TableSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What MySQL 8.0 and 8.4 and MariaDB 10.6, 10.11 and 11.4 write in SHOW CREATE for line breaks in
 * strings, names and comments (issue #88), as tests/Fixtures/Database/show-create keeps it byte
 * for byte, read by the dump: SqlScanner, SqlFormatter::one_line(), the catalog's engine and
 * definer, and the heading and warnings of a table's file.
 */
final class DumpStatementLinesTest extends TestCase {

	private const string FIXTURES = __DIR__ . '/../../Fixtures/Database/show-create';

	/** The recorded tables of another engine than InnoDB, by case (record.php). */
	private const array ENGINES = [
		'options-myisam'   => 'MyISAM',
		'options-memory'   => 'MEMORY',
		'options-aria'     => 'Aria',
		'options-aria-all' => 'Aria',
	];

	/** @return iterable<string, array{string}> Every answer of the servers, by server and case. */
	public static function answers(): iterable {
		foreach ( (array) glob( self::FIXTURES . '/*/*.sql' ) as $file ) {
			yield basename( dirname( (string) $file ) ) . '/' . basename( (string) $file, '.sql' ) => [ (string) $file ];
		}
	}

	/** @return iterable<string, array{string}> The answers of SHOW CREATE TABLE. */
	public static function tables(): iterable {
		foreach ( self::answers() as $name => [ $file ] ) {
			if ( str_starts_with( (string) file_get_contents( $file ), 'CREATE TABLE ' ) ) {
				yield $name => [ $file ];
			}
		}
	}

	/** @return iterable<string, array{string}> The answers of SHOW CREATE VIEW. */
	public static function views(): iterable {
		foreach ( self::answers() as $name => [ $file ] ) {
			if ( ! str_starts_with( (string) file_get_contents( $file ), 'CREATE TABLE ' ) ) {
				yield $name => [ $file ];
			}
		}
	}

	#[DataProvider( 'answers' )]
	public function test_the_pieces_of_an_answer_give_it_back_byte_for_byte( string $file ): void {
		$answer = (string) file_get_contents( $file );
		$pieces = self::pieces( $answer );
		self::assertSame( $answer, implode( '', array_column( $pieces, 1 ) ) );
		foreach ( $pieces as $at => [ $kind, $text ] ) {
			self::assertNotSame( '', $text );
			self::assertFalse( SqlScanner::CODE === $kind && SqlScanner::CODE === ( $pieces[ $at - 1 ][0] ?? null ), 'Code is one piece as far as it goes.' );
		}
	}

	/**
	 * Every string keeps its value: the servers escape a line break in a string, except MySQL in
	 * the comment of a partition, where one_line() turned it into a space before
	 * (partition-comment of mysql-8.0.46 and mysql-8.4.11). Outside names, the line has no CR or LF.
	 */
	#[DataProvider( 'answers' )]
	public function test_one_line_keeps_the_value_of_every_string_and_escapes_its_line_breaks( string $file ): void {
		$answer = (string) file_get_contents( $file );
		$line   = SqlFormatter::one_line( $answer );
		self::assertSame( self::values( $answer ), self::values( $line ) );
		foreach ( self::pieces( $line ) as [ $kind, $text ] ) {
			if ( SqlScanner::NAME !== $kind ) {
				self::assertFalse( strpbrk( $text, "\r\n" ), $kind . ': ' . $text );
			}
		}
	}

	/**
	 * A name has no escape, so one that holds a line break keeps it, and its statement spans lines;
	 * before, one_line() turned it into a space, so that the CREATE named another column, key,
	 * constraint or table than the INSERTs, and a view another alias
	 * (names-with-breaks, table-name-break and view-alias-break of every server).
	 */
	#[DataProvider( 'answers' )]
	public function test_one_line_keeps_every_name_as_it_is( string $file ): void {
		$answer = (string) file_get_contents( $file );
		$line   = SqlFormatter::one_line( $answer );
		self::assertSame( self::names( $answer ), self::names( $line ) );
		$broken = str_contains( $file, 'break' );
		self::assertSame( $broken, false !== strpbrk( $line, "\r\n" ), 'Only a name with a line break makes the statement span lines.' );
	}

	public function test_the_names_with_line_breaks_are_the_ones_the_table_was_made_with(): void {
		foreach ( (array) glob( self::FIXTURES . '/*/names-with-breaks.sql' ) as $file ) {
			self::assertSame(
				[ '`t_names`', '`id`', "`a\n) ENGINE=MyISAM`", "`b\r\nc`", "`d\re`", "`t\tab`", '`id`', "`k\nx`", "`b\r\nc`", "`c\ny`", "`d\re`" ],
				self::names( SqlFormatter::one_line( (string) file_get_contents( (string) $file ) ) ),
				(string) $file
			);
		}
	}

	/**
	 * The engine is the option after the parenthesis that closes the definitions. Before, a column
	 * named "a", LF, ") ENGINE=MyISAM" made an InnoDB table MyISAM, and MySQL's executable comment
	 * of AUTOEXTEND_SIZE before ENGINE= left the engine empty: either way the table was read
	 * without the consistent snapshot of InnoDB (Table::versioned()).
	 */
	#[DataProvider( 'tables' )]
	public function test_the_engine_is_the_option_after_the_definitions( string $file ): void {
		$table  = ( new Catalog( self::connection( (string) file_get_contents( $file ) ) ) )->table( 'x' );
		$engine = self::ENGINES[ basename( $file, '.sql' ) ] ?? 'InnoDB';
		self::assertSame( $engine, $table->engine );
		self::assertSame( 'InnoDB' === $engine, $table->versioned() );
	}

	public function test_the_engine_comes_from_the_options_and_never_from_a_string_name_or_partition(): void {
		self::assertSame( 'Aria', SqlScanner::engine( "CREATE TABLE `t` (\n  `x` int COMMENT 'a\\n) ENGINE=MyISAM'\n) ENGINE=Aria PAGE_CHECKSUM=1" ) );
		self::assertSame( 'MyISAM', SqlScanner::engine( "CREATE TABLE `t` (\n  `a` int\n) /*!80023 AUTOEXTEND_SIZE=4194304 */ ENGINE=MyISAM DEFAULT CHARSET=latin1" ) );
		self::assertSame( 'InnoDB', SqlScanner::engine( "CREATE TABLE `t` (\n  `id` int NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4\n PARTITION BY RANGE (`id`)\n(PARTITION `p0` VALUES LESS THAN (10) ENGINE = MyISAM)" ) );
		self::assertSame( '', SqlScanner::engine( "CREATE TABLE `t` (\n  `ENGINE=MyISAM` int\n)" ), 'Without the option, no engine.' );
		self::assertSame( '', SqlScanner::engine( 'CREATE TABLE `t` (`a` int) /*!50100 ENGINE=MyISAM */' ), 'Not from an executable comment.' );
	}

	/**
	 * The counter of AUTO_INCREMENT changes with every insert; a string that holds the same text
	 * stays in the definition whose digest says whether the table changed.
	 */
	public function test_only_the_counter_option_is_left_out_of_the_definition(): void {
		foreach ( (array) glob( self::FIXTURES . '/*/engine-in-comment.sql' ) as $file ) {
			$answer = (string) file_get_contents( (string) $file );
			self::assertSame( str_replace( ' ENGINE=InnoDB AUTO_INCREMENT=6 ', ' ENGINE=InnoDB ', $answer ), SqlScanner::without_counter( $answer ), (string) $file );
			self::assertStringContainsString( 'AUTO_INCREMENT=7', SqlScanner::without_counter( $answer ) );
		}
		$create = "CREATE TABLE `t` (\n  `id` int NOT NULL AUTO_INCREMENT,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB AUTO_INCREMENT=%d DEFAULT CHARSET=utf8mb4";
		$first  = ( new Catalog( self::connection( sprintf( $create, 5 ) ) ) )->table( 'x' );
		self::assertSame( $first->digest, ( new Catalog( self::connection( sprintf( $create, 900 ) ) ) )->table( 'x' )->digest );
		self::assertNotSame( $first->digest, ( new Catalog( self::connection( str_replace( 'utf8mb4', 'latin1', sprintf( $create, 5 ) ) ) ) )->table( 'x' )->digest );
	}

	/**
	 * The definer goes, whatever its names hold. Before, "DEFINER=\S+" stopped at the space in
	 * `app user`@`local host` and left the rest in the statement, which no server reads.
	 */
	#[DataProvider( 'views' )]
	public function test_the_definer_is_left_out_of_every_view( string $file ): void {
		$answer = (string) file_get_contents( $file );
		$view   = ( new Catalog( self::connection( $answer, true ) ) )->view( 'x' );
		self::assertStringNotContainsString( 'DEFINER=', $view );
		$line = SqlFormatter::one_line( $answer );
		self::assertSame( 1, preg_match( '/\ACREATE (ALGORITHM=[A-Z]+) /', $line, $algorithm ) );
		self::assertSame( 'CREATE OR REPLACE ' . $algorithm[1] . ' ' . substr( $line, (int) strpos( $line, 'SQL SECURITY ' ) ), $view );
	}

	public function test_a_definer_with_a_space_a_backtick_or_without_a_host_is_left_out(): void {
		$read = static fn ( string $create ): string => ( new Catalog( self::connection( $create, true ) ) )->view( 'x' );
		self::assertSame( 'CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `v_definer` AS select 1 AS `one`', $read( (string) file_get_contents( self::FIXTURES . '/mysql-8.4.11/view-definer.sql' ) ) );
		self::assertSame( 'CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY INVOKER VIEW `v_tick` AS select 1 AS `one`', $read( (string) file_get_contents( self::FIXTURES . '/mariadb-11.4.13/view-definer-tick.sql' ) ) );
		self::assertSame( 'CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `v_role` AS select 1 AS `one`', $read( (string) file_get_contents( self::FIXTURES . '/mariadb-11.4.13/view-definer-role.sql' ) ) );
		self::assertSame( 'CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW `v` AS select 1 AS `one`', $read( "CREATE ALGORITHM=MERGE DEFINER=`a\nb`@`h``` SQL SECURITY DEFINER VIEW `v` AS select 1 AS `one`" ) );
	}

	/**
	 * A comment to the end of a line keeps the line break after it. The servers print a view from
	 * its parsed query, without its comments, but before, one_line() would have let such a comment
	 * take in the rest of the statement, and the semicolon after it.
	 */
	public function test_a_comment_to_the_end_of_a_line_keeps_its_line_break(): void {
		// The CR before an LF belongs to the comment, as the server reads it.
		self::assertSame( "CREATE VIEW `v` AS select 1 -- one\nAS `a`, 2 # two\r\nAS `b` from `t` -- end\n", SqlFormatter::one_line( "CREATE VIEW `v` AS select 1 -- one\n  AS `a`, 2 # two\r\n\tAS `b`\nfrom `t` -- end\n\n" ) );
		self::assertSame( 'select 1--2, 3 -1 /* a', SqlFormatter::one_line( "select 1--2,\n3 -1 /* a" ), 'Two dashes before code are an operator, and a comment can stay open.' );
		self::assertSame( "select 1 /* a\nb */ + 2", SqlFormatter::one_line( "select 1 /* a\nb */\n+ 2" ), 'A comment keeps what is in it.' );
		self::assertSame( "select 1 --\n", SqlFormatter::one_line( "select 1 --\n" ) );
		self::assertSame( "select 1 --\x7f\n, 2", SqlFormatter::one_line( "select 1 --\x7f\n, 2" ), 'DEL is a control character.' );
	}

	public function test_a_line_break_in_a_string_becomes_its_escape_and_an_escaped_one_stays_one(): void {
		self::assertSame( "select 'a\\nb\\r\\nc\\rd', \"e\\nf\"", SqlFormatter::one_line( "select 'a\nb\r\nc\rd',\n\"e\nf\"" ) );
		self::assertSame( "select 'a\\nb', 'c\\rd', 'e\\\\', 'f''\\n'", SqlFormatter::one_line( "select 'a\\\nb', 'c\\\rd', 'e\\\\',\n'f''\n'" ), 'A backslash and the line break after it are one escape.' );
		self::assertSame( "x /*!50100 COMMENT = 'a\\n*/b' */ y", SqlFormatter::one_line( "x /*!50100 COMMENT = 'a\n*/b' */\ny" ), 'A string in an executable comment ends where its quote does.' );
		self::assertSame( "x /*M!100301 `a\nb`*/ y", SqlFormatter::one_line( "x\n/*M!100301 `a\nb`*/ y" ) );
	}

	public function test_a_string_or_a_name_that_stays_open_runs_to_the_end(): void {
		self::assertSame( [ [ SqlScanner::CODE, 'x' ], [ SqlScanner::BLANK, ' ' ], [ SqlScanner::STRING, "'a\\'" ] ], self::pieces( "x 'a\\'" ) );
		self::assertSame( [ [ SqlScanner::NAME, '`a``b' ] ], self::pieces( '`a``b' ) );
		self::assertSame( [ [ SqlScanner::STRING, "'a\\" ] ], self::pieces( "'a\\" ) );
		self::assertSame( [ [ SqlScanner::NAME, '`a\\`' ], [ SqlScanner::CODE, 'b' ] ], self::pieces( '`a\\`b' ), 'A backslash is part of a name.' );
	}

	/**
	 * What the restore reads as a statement that a name's line break cut (TableFile): a line that
	 * ends inside a name, or has a CR in one; never a quote or a CR in a string.
	 */
	public function test_a_line_is_broken_by_a_name_that_holds_a_line_break_or_goes_on_past_it(): void {
		self::assertTrue( SqlScanner::broken_name( 'CREATE TABLE `t` (`a' ) );
		self::assertTrue( SqlScanner::broken_name( "INSERT INTO `t` (`a\r" ) );
		self::assertTrue( SqlScanner::broken_name( "CREATE TABLE `t` (`d\re` int);" ) );
		self::assertTrue( SqlScanner::broken_name( 'CREATE TABLE `t` (`a``' ) );
		self::assertFalse( SqlScanner::broken_name( 'CREATE TABLE `t` (`a``b` int, `c` text);' ) );
		self::assertFalse( SqlScanner::broken_name( "INSERT INTO `t` (`a`) VALUES ('`', 'x\ry');" ) );
		self::assertFalse( SqlScanner::broken_name( "INSERT INTO `t` (`a`) VALUES ('a" ) );
	}

	/**
	 * The first line of a table's file is a comment that ends where its line does. Before, a line
	 * break in a table's name ended it early, and a client that imported the dump ran the rest of
	 * the name as a statement.
	 */
	public function test_the_heading_of_a_table_whose_name_holds_a_line_break_stays_one_comment(): void {
		self::assertSame( '-- backups-for-restic-dump/1 table `wp_posts`', TableSource::heading( 'wp_posts' ) );
		self::assertSame( '-- backups-for-restic-dump/1 table `t\n-- x`', TableSource::heading( "t\n-- x" ) );
		self::assertSame( '-- backups-for-restic-dump/1 table `a\r\nDROP TABLE ``b``;\r`', TableSource::heading( "a\r\nDROP TABLE `b`;\r" ) );
	}

	/**
	 * A table whose statements span lines is written as it is, and the backup says that the
	 * plugin's restore stops at it; a table without such a name gets no such warning.
	 */
	public function test_a_table_with_a_line_break_in_a_name_is_written_as_it_is_with_a_warning(): void {
		$name   = "t\n-- x";
		$create = SqlFormatter::one_line( (string) file_get_contents( self::FIXTURES . '/mysql-8.4.11/names-with-breaks.sql' ) );
		$source = self::source( new Table( $name, $create, [ 'id' => SqlFormatter::NUMERIC ], 'PRIMARY', [ new KeyColumn( 'id', KeyColumn::INTEGER ) ] ) );
		$file   = '';
		for ( $block = $source->read( 65536 ); '' !== $block; $block = $source->read( 65536 ) ) {
			$file .= $block;
		}
		self::assertStringStartsWith( "-- backups-for-restic-dump/1 table `t\\n-- x`\nSET NAMES utf8mb4;\n", $file );
		self::assertStringContainsString( "\nDROP TABLE IF EXISTS `t\n-- x`;\n" . $create . ";\nINSERT INTO `t\n-- x` (`id`) VALUES (7);\n", $file );
		self::assertSame( [ 'Database table "t\n-- x" has a line break in a name of its definition: its own name, or that of a column, a key or a constraint. The backup holds the table exactly, in statements over several lines that a database client imports, but the plugin\'s restore cannot read them and stops at this table. Rename it on the site so that later backups restore through the plugin, or restore this backup with a database client as the recovery guide describes.' ], $source->warnings() );
		$plain = self::source( new Table( 'wp_rows', 'CREATE TABLE `wp_rows` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB', [ 'id' => SqlFormatter::NUMERIC ], 'PRIMARY', [ new KeyColumn( 'id', KeyColumn::INTEGER ) ] ) );
		while ( '' !== $plain->read( 65536 ) ) {
			continue;
		}
		self::assertSame( [], $plain->warnings() );
	}

	/**
	 * The values of the strings of a statement, as the server reads them with backslash escapes.
	 *
	 * @return list<string> Values.
	 */
	private static function values( string $sql ): array {
		$values = [];
		foreach ( self::pieces( $sql ) as [ $kind, $text ] ) {
			if ( SqlScanner::STRING === $kind ) {
				$quote    = $text[0];
				$values[] = (string) preg_replace_callback(
					'/\\\\(.)|' . $quote . $quote . '/s',
					static fn ( array $found ): string => isset( $found[1] ) ? ( [
						'0' => "\0",
						'b' => "\x08",
						'n' => "\n",
						'r' => "\r",
						't' => "\t",
						'Z' => "\x1a",
						'%' => '\\%',
						'_' => '\\_',
					][ $found[1] ] ?? $found[1] ) : $quote,
					substr( $text, 1, -1 )
				);
			}
		}
		return $values;
	}

	/**
	 * A statement's pieces with their bytes, as SqlScanner::spans() splits it.
	 *
	 * @return list<array{0: string, 1: string}> Kind and bytes of each piece, in order.
	 */
	private static function pieces( string $sql ): array {
		$pieces = [];
		foreach ( SqlScanner::spans( $sql ) as [ $kind, $offset, $end ] ) {
			$pieces[] = [ $kind, substr( $sql, $offset, $end - $offset ) ];
		}
		return $pieces;
	}

	/** @return list<string> The names of a statement, with their backticks. */
	private static function names( string $sql ): array {
		return array_values( array_column( array_filter( self::pieces( $sql ), static fn ( array $piece ): bool => SqlScanner::NAME === $piece[0] ), 1 ) );
	}

	/** A session in which SHOW CREATE gives an answer of a server, and a table has no columns or keys to list. */
	private static function connection( string $create, bool $view = false ): Connection {
		return new class( $create, $view ) implements Connection {
			public function __construct( private readonly string $create, private readonly bool $view ) {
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
				if ( str_starts_with( $sql, 'SHOW CREATE ' ) ) {
					return [ [ ( $this->view ? 'Create View' : 'Create Table' ) => $this->create ] ];
				}
				return [];
			}
		};
	}

	/** A source of the table that reads one row with id 7. */
	private static function source( Table $table ): TableSource {
		$db = new class() implements Connection {
			public int $pages = 0;
			public function rows( string $sql ): array {
				return 1 === ++$this->pages ? [ [ 'id' => '7' ] ] : [];
			}
		};
		return new TableSource( $db, $table, "SET NAMES utf8mb4;\n", null, static function (): void {} );
	}
}
