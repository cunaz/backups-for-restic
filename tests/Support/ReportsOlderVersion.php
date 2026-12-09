<?php
/**
 * A site's connection on a database server older than the oldest releases that a database
 * rehearsal and a table exchange run on.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\ServerFloor;

/**
 * Answers the question of the version (ServerFloor::read()) with that of MySQL 5.7.44, the last
 * release of 5.7, on a server at or above the floor, as every server of CI's database jobs is;
 * on a server below it, such as a local MySQL 5.7.37, with the server's own answer. Every other
 * statement goes to the site's connection. It records what it was asked and what it carried out.
 */
final class ReportsOlderVersion implements Connection {

	/** The version in place of a supported one. */
	public const string OLDER = '5.7.44-log';

	/**
	 * Queries, in order.
	 *
	 * @var list<string>
	 */
	public array $asked = [];

	/**
	 * Statements carried out, in order.
	 *
	 * @var list<string>
	 */
	public array $executed = [];

	/**
	 * Wraps the site's connection.
	 *
	 * @param Connection $site The connection that answers everything else.
	 */
	public function __construct( private readonly Connection $site ) {
	}

	/**
	 * The version that the question of the version gets: the server's own below the floor.
	 *
	 * @return string Version.
	 */
	public function reported(): string {
		$own = (string) ( $this->site->rows( 'SELECT VERSION() AS version' )[0]['version'] ?? '' );
		return ServerFloor::of( $own )->below() ? $own : self::OLDER;
	}

	/**
	 * Reads rows through the site's connection, with the older version for the question of the version.
	 *
	 * @param string $sql Statement.
	 * @return list<array<string, string|null>> Rows.
	 */
	public function rows( string $sql ): array {
		$this->asked[] = $sql;
		$rows          = $this->site->rows( $sql );
		if ( 'SELECT VERSION() AS version LIMIT 1' !== $sql || ServerFloor::of( (string) ( $rows[0]['version'] ?? '' ) )->below() ) {
			return $rows;
		}
		return [ [ 'version' => self::OLDER ] ];
	}

	/**
	 * Carries out a statement through the site's connection.
	 *
	 * @param string $sql Statement.
	 * @return int Affected rows.
	 */
	public function execute( string $sql ): int {
		$this->executed[] = $sql;
		return $this->site->execute( $sql );
	}
}
