<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\CreateStatement;
use BackupsForRestic\Database\Restore\SwapCatalog;
use PHPUnit\Framework\TestCase;

/**
 * The review, the exchange and the expiry read a live table's definition from SHOW CREATE
 * TABLE, which writes it over several lines and a name with a line break as it is. Each line
 * break counts as a space there, also inside a name, as it did before the dump kept such a
 * line break (issue #88): such a table is still read, and its fingerprint is the one it had.
 */
final class SwapCatalogDefinitionTest extends TestCase {

	/** A table as SHOW CREATE TABLE writes it, with a column name that holds a line break. */
	private const string CREATE = "CREATE TABLE `wp_posts` (\n  `ID` bigint unsigned NOT NULL AUTO_INCREMENT,\n  `a\r\n\tb` int DEFAULT NULL,\n  `c \r d` int DEFAULT NULL,\n  `e\n\nf` int DEFAULT NULL,\n  PRIMARY KEY (`ID`)\n) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

	private static function definition( string $create ): CreateStatement {
		$server = new class( $create ) implements Connection {
			public function __construct( private string $create ) {
			}

			public function rows( string $sql ): array {
				TestCase::assertSame( 'SHOW CREATE TABLE `wp_posts`', $sql );
				return [
					[
						'Table'        => 'wp_posts',
						'Create Table' => $this->create,
					],
				];
			}

			public function execute( string $sql ): int {
				TestCase::fail( 'Reading a definition writes nothing: ' . $sql );
			}
		};
		return ( new SwapCatalog( $server ) )->definition( 'wp_posts' );
	}

	public function test_a_line_break_in_a_live_tables_name_counts_as_one_space_with_the_blanks_around_it(): void {
		$definition = self::definition( self::CREATE );

		self::assertSame( 'CREATE TABLE `bfr_schema` (`ID` bigint unsigned NOT NULL AUTO_INCREMENT, `a b` int DEFAULT NULL, `c d` int DEFAULT NULL, `e f` int DEFAULT NULL, PRIMARY KEY( `ID` )) ENGINE=InnoDB AUTO_INCREMENT=7 CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT=\'\';', $definition->sql );
		self::assertSame( self::definition( str_replace( [ "a\r\n\tb", "c \r d", "e\n\nf" ], [ 'a b', 'c d', 'e f' ], self::CREATE ) )->structure, $definition->structure );
	}
}
