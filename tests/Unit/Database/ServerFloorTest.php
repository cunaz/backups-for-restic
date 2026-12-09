<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use BackupsForRestic\Database\Dump\Connection;
use BackupsForRestic\Database\Restore\ServerFloor;
use BackupsForRestic\Exception\DatabaseFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The oldest servers that a database rehearsal and a table exchange run on, read as servers report their version. */
final class ServerFloorTest extends TestCase {

	/** @return iterable<string, array{string, string, string, string}> Version, family, release and standing. */
	public static function versions(): iterable {
		yield 'MySQL 8.0' => [ '8.0.46', 'mysql', '8.0.46', ServerFloor::SUPPORTED ];
		yield 'MySQL 8.4' => [ '8.4.13', 'mysql', '8.4.13', ServerFloor::SUPPORTED ];
		yield 'the first release of MySQL 8.0' => [ '8.0.0-dmr-log', 'mysql', '8.0.0', ServerFloor::SUPPORTED ];
		yield 'a fork of MySQL 8.0 that reports itself as one' => [ '8.0.11-TiDB-v7.5.0', 'mysql', '8.0.11', ServerFloor::SUPPORTED ];
		yield 'MySQL 5.7 with the binary log' => [ '5.7.37-log', 'mysql', '5.7.37', ServerFloor::DUMP_ONLY ];
		yield 'the first release of MySQL 5.7' => [ '5.7.0', 'mysql', '5.7.0', ServerFloor::DUMP_ONLY ];
		yield 'the last release of MySQL 5.6' => [ '5.6.51', 'mysql', '5.6.51', ServerFloor::UNTESTED ];
		yield 'MySQL 5.5.5 with the binary log' => [ '5.5.5-log', 'mysql', '5.5.5', ServerFloor::UNTESTED ];
		yield 'MariaDB 10.6.8' => [ '10.6.8-MariaDB', 'mariadb', '10.6.8', ServerFloor::SUPPORTED ];
		yield 'the first release of MariaDB 10.6' => [ '10.6.0-MariaDB', 'mariadb', '10.6.0', ServerFloor::SUPPORTED ];
		yield 'MariaDB 11.4 of a distribution' => [ '11.4.13-MariaDB-ubu2404', 'mariadb', '11.4.13', ServerFloor::SUPPORTED ];
		yield 'MariaDB 10.11 as older connectors prefix it' => [ '5.5.5-10.11.6-MariaDB-1:10.11.6+maria~ubu2204', 'mariadb', '10.11.6', ServerFloor::SUPPORTED ];
		yield 'MariaDB in lower case' => [ '10.6.8-mariadb', 'mariadb', '10.6.8', ServerFloor::SUPPORTED ];
		yield 'MariaDB 10.5' => [ '10.5.29-MariaDB-ubu2004', 'mariadb', '10.5.29', ServerFloor::UNTESTED ];
		yield 'MariaDB 10.5 as older connectors prefix it' => [ '5.5.5-10.5.29-MariaDB', 'mariadb', '10.5.29', ServerFloor::UNTESTED ];
		yield 'MariaDB 5.5 without the prefix' => [ '5.5.68-MariaDB', 'mariadb', '5.5.68', ServerFloor::UNTESTED ];
		yield 'an empty version' => [ '', '', '', ServerFloor::UNKNOWN ];
		yield 'a version without three numbers' => [ '8.0', '', '', ServerFloor::UNKNOWN ];
		yield 'a version that does not start with its numbers' => [ 'MySQL 5.7.37', '', '', ServerFloor::UNKNOWN ];
	}

	#[DataProvider( 'versions' )]
	public function test_a_version_is_judged_by_what_the_server_reports( string $version, string $family, string $release, string $standing ): void {
		$server = ServerFloor::of( $version );

		self::assertSame( [ $version, $family, $release, $standing ], [ $server->server, $server->family, $server->release, $server->standing ] );
		self::assertSame( in_array( $standing, [ ServerFloor::DUMP_ONLY, ServerFloor::UNTESTED ], true ), $server->below() );
	}

	public function test_the_floor_is_mysql_8_0_and_mariadb_10_6_and_the_dump_is_tested_from_mysql_5_7_on(): void {
		self::assertSame( [ '8.0', '10.6', '5.7' ], [ ServerFloor::MYSQL, ServerFloor::MARIADB, ServerFloor::MYSQL_DUMP ] );
		self::assertSame( 'database_server_unsupported', ServerFloor::UNSUPPORTED );
	}

	public function test_a_server_below_the_floor_is_refused_with_its_own_code_and_its_version(): void {
		try {
			ServerFloor::of( '5.7.37-log' )->refuse( 'database rehearsal' );
			self::fail( 'MySQL 5.7 is below the floor.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'The database server is older than MySQL 8.0 and MariaDB 10.6, the oldest releases that a database rehearsal runs on.', $refused->getMessage() );
			self::assertSame(
				[
					'code'   => 'database_server_unsupported',
					'server' => '5.7.37-log',
				],
				$refused->context()
			);
		}
	}

	public function test_mariadb_below_the_floor_is_refused_too(): void {
		$this->expectException( DatabaseFailed::class );
		$this->expectExceptionMessage( 'the oldest releases that a table exchange runs on.' );

		ServerFloor::of( '5.5.5-10.5.29-MariaDB' )->refuse( 'table exchange' );
	}

	/** @return iterable<string, array{string}> Versions that refuse() lets through. */
	public static function admitted(): iterable {
		yield 'MySQL 8.0' => [ '8.0.46' ];
		yield 'MariaDB 10.6' => [ '10.6.8-MariaDB' ];
		yield 'an empty version' => [ '' ];
		yield 'an unreadable version' => [ 'unknown' ];
	}

	#[DataProvider( 'admitted' )]
	public function test_a_supported_or_unknown_server_is_not_refused( string $version ): void {
		ServerFloor::of( $version )->refuse( 'table exchange' );

		$this->addToAssertionCount( 1 );
	}

	public function test_what_the_texts_show_of_a_version_is_printable_and_short(): void {
		$server = ServerFloor::of( "5.7.37-\x00\xC3\xA9\x7F" . str_repeat( 'x', 100 ) );

		self::assertSame( '5.7.37-????' . str_repeat( 'x', 53 ), $server->server );
		self::assertSame( ServerFloor::DUMP_ONLY, $server->standing );
	}

	public function test_the_version_is_read_from_the_server_also_under_a_row_limit(): void {
		self::assertSame( ServerFloor::DUMP_ONLY, ServerFloor::read( self::reporting( [ [ 'version' => '5.7.37-log' ] ] ) )->standing );
		self::assertSame( '10.6.8-MariaDB', ServerFloor::read( self::reporting( [ [ 'version' => '10.6.8-MariaDB' ] ] ) )->server );
	}

	public function test_a_server_that_reports_no_version_is_unknown(): void {
		self::assertSame( ServerFloor::UNKNOWN, ServerFloor::read( self::reporting( [] ) )->standing );
		self::assertSame( ServerFloor::UNKNOWN, ServerFloor::read( self::reporting( [ [ 'version' => null ] ] ) )->standing );
	}

	public function test_a_server_that_does_not_answer_is_not_read_as_unknown(): void {
		$this->expectException( DatabaseFailed::class );
		$this->expectExceptionMessage( 'Lost connection.' );

		ServerFloor::read(
			new class() implements Connection {
				public function rows( string $sql ): array {
					DatabaseFailed::raise( 'Lost connection.', [ 'code' => 2013 ] );
				}
			}
		);
	}

	/**
	 * A connection that answers the query of the version, and nothing else.
	 *
	 * @param list<array<string, string|null>> $rows Its answer.
	 */
	private static function reporting( array $rows ): Connection {
		return new class( $rows ) implements Connection {
			/** @param list<array<string, string|null>> $rows */
			public function __construct( private array $rows ) {}

			public function rows( string $sql ): array {
				if ( 'SELECT VERSION() AS version LIMIT 1' !== $sql ) {
					throw new \LogicException( 'Unexpected query: ' . $sql );
				}
				return $this->rows;
			}
		};
	}
}
