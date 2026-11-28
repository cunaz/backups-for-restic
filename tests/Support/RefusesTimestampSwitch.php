<?php
/**
 * A site's connection on a server that does not let a session switch
 * explicit_defaults_for_timestamp on.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Exception\DatabaseFailed;

/**
 * Refuses the statement that switches explicit_defaults_for_timestamp on, as MariaDB 10.6.8 does
 * with its default settings (read only, 1238) and MySQL 5.7.37 for an account without SUPER (1227),
 * and passes every other statement to the site's connection. MySQL 8.4 and MariaDB 11.4, which CI
 * runs, let every account make the switch.
 */
final class RefusesTimestampSwitch implements Connection {

	public const string SWITCH = 'SET SESSION explicit_defaults_for_timestamp = 1';

	/**
	 * Wraps the site's connection.
	 *
	 * @param Connection $site The connection that carries out every other statement.
	 * @param int        $code The server's error for the switch.
	 */
	public function __construct( private readonly Connection $site, private readonly int $code = 1238 ) {
	}

	/**
	 * Reads rows through the site's connection.
	 *
	 * @param string $sql Statement.
	 * @return list<array<string, string|null>> Rows.
	 */
	public function rows( string $sql ): array {
		return $this->site->rows( $sql );
	}

	/**
	 * Carries out a statement through the site's connection, but the switch.
	 *
	 * @param string $sql Statement.
	 * @return int Affected rows.
	 * @throws DatabaseFailed With the server's error for the switch, as MysqliConnection reports one.
	 */
	public function execute( string $sql ): int {
		if ( self::SWITCH === $sql ) {
			DatabaseFailed::raise( 'The database refused a restore statement.', [ 'code' => $this->code ] );
		}
		return $this->site->execute( $sql );
	}
}
