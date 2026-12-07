<?php
/**
 * The oldest database servers that the plugin restores a database to.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Database\Restore;

use BackupsForRestic\Database\Dump\Connection as Reader;
use BackupsForRestic\Exception\DatabaseFailed;

defined( 'ABSPATH' ) || exit;

/**
 * MySQL 8.0 and MariaDB 10.6 are the first releases with atomic, crash-safe DDL (ADR 0044): the
 * confirmed table exchange rests on it on MySQL, and on both it keeps the tables of a rehearsal
 * consistent after a crash of the server. Below them a database rehearsal and a table exchange
 * are refused before they write anything (refuse()). A backup's database dump goes on there, as
 * plain SQL for the manual import of the recovery guide; CI tests it from MySQL 5.7 on.
 *
 * The family and the release are read from VERSION() as the server reports it, as
 * SwapCatalog::facts() reads them: MariaDB where the text names it, MySQL otherwise, and the
 * release from its first three numbers, after the 5.5.5- that older connectors put before the
 * version of a MariaDB server. A fork that reports itself as one of the two is judged by what it
 * reports. A text without three such numbers is unknown, and nothing is refused for it. Within
 * the floor the exchange keeps thresholds of its own, which its review checks (SwapCatalog:
 * atomic DDL from MySQL 8.0.13, the list of sessions from MySQL 8.0.22).
 */
final readonly class ServerFloor {

	/** The oldest release of MySQL that a database rehearsal and a table exchange run on. */
	public const string MYSQL = '8.0';

	/** The oldest release of MariaDB that a database rehearsal runs on. */
	public const string MARIADB = '10.6';

	/** Below the floor, the oldest release of MySQL on which CI tests a backup's database dump. */
	public const string MYSQL_DUMP = '5.7';

	/** The code of a database rehearsal or a table exchange that the floor refuses. */
	public const string UNSUPPORTED = 'database_server_unsupported';

	/** At or above the floor. */
	public const string SUPPORTED = 'supported';

	/** Below the floor, on a release whose dump CI tests. */
	public const string DUMP_ONLY = 'dump_only';

	/** Below the floor, on a release whose dump no test covers. */
	public const string UNTESTED = 'untested';

	/** A version without a release that the plugin can read. */
	public const string UNKNOWN = 'unknown';

	/** The longest part of a reported version that the texts show. */
	private const int SHOWN = 64;

	/**
	 * Records what a server reported.
	 *
	 * @param string $server   The version as reported, its first SHOWN bytes, with every byte outside printable ASCII as a question mark, for the texts and the log.
	 * @param string $family   mysql or mariadb; empty where the version is unknown.
	 * @param string $release  Its first three numbers, such as 8.0.46; empty where the version is unknown.
	 * @param string $standing SUPPORTED, DUMP_ONLY, UNTESTED or UNKNOWN.
	 */
	private function __construct( public string $server, public string $family, public string $release, public string $standing ) {
	}

	/**
	 * Judges a version as a server reports it.
	 *
	 * @param string $version VERSION() of the server, such as 8.0.46, 5.7.37-log or 10.6.8-MariaDB.
	 * @return self What it is, and where it stands.
	 */
	public static function of( string $version ): self {
		$shown = preg_replace( '/[^\x20-\x7E]/', '?', substr( $version, 0, self::SHOWN ) ) ?? '';
		if ( 1 !== preg_match( '/\A(?:5\.5\.5-)?(\d+\.\d+\.\d+)/', $version, $match ) ) {
			return new self( $shown, '', '', self::UNKNOWN );
		}
		$release = $match[1];
		$maria   = str_contains( strtolower( $version ), 'mariadb' );
		// A release of three numbers is never below the two of its line: 8.0.0 is not below 8.0.
		if ( version_compare( $release, $maria ? self::MARIADB : self::MYSQL, '>=' ) ) {
			$standing = self::SUPPORTED;
		} else {
			$standing = ! $maria && version_compare( $release, self::MYSQL_DUMP, '>=' ) ? self::DUMP_ONLY : self::UNTESTED;
		}
		return new self( $shown, $maria ? 'mariadb' : 'mysql', $release, $standing );
	}

	/**
	 * Asks a server. LIMIT 1 holds against a row limit that a plugin left on the session
	 * (sql_select_limit), which would otherwise return no row and leave the version unknown.
	 *
	 * @param Reader $connection The site's session, or one of the dump's.
	 * @return self What the server reports.
	 * @throws DatabaseFailed If the server does not answer.
	 */
	public static function read( Reader $connection ): self {
		return self::of( $connection->rows( 'SELECT VERSION() AS version LIMIT 1' )[0]['version'] ?? '' );
	}

	/**
	 * Whether the server is below the floor. An unknown version is not.
	 *
	 * @return bool True for a rehearsal and an exchange that refuse() refuses.
	 */
	public function below(): bool {
		return self::DUMP_ONLY === $this->standing || self::UNTESTED === $this->standing;
	}

	/**
	 * Refuses a database rehearsal or a table exchange below the floor, before it writes
	 * anything. The message stays constant like every message of an exception; the version is
	 * in the context, for the answer of the review, and the rehearsal keeps it in its job.
	 *
	 * @param string $operation What is refused, for the log: database rehearsal or table exchange.
	 * @throws DatabaseFailed With the code UNSUPPORTED and the version as server, below the floor.
	 */
	public function refuse( string $operation ): void {
		if ( ! $this->below() ) {
			return;
		}
		DatabaseFailed::raise(
			sprintf( 'The database server is older than MySQL %s and MariaDB %s, the oldest releases that a %s runs on.', self::MYSQL, self::MARIADB, $operation ),
			[
				'code'   => self::UNSUPPORTED,
				'server' => $this->server,
			]
		);
	}
}
