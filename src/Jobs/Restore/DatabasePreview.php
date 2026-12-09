<?php
/**
 * A base-table restore rehearsal inside the active staging job.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Jobs\Restore;

use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\OwnedTables;
use BackupsForRestic\Database\Restore\RehearsalReport;
use BackupsForRestic\Database\Restore\ServerFloor;
use BackupsForRestic\Database\Restore\Session;
use BackupsForRestic\Database\Restore\TableImporter;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Storage\Files;
use BackupsForRestic\Support\Decoded;

defined( 'ABSPATH' ) || exit;

/**
 * The runner saves the token, prefix, table count and exact manifest binding in the job
 * before the first SQL mutation. Cleanup can use that binding even if staging is lost.
 */
final readonly class DatabasePreview {

	public const string REPORT = 'database-preview.json';

	/**
	 * Uses the site's connection for this request.
	 *
	 * @param Connection $connection Non-reconnecting SQL session.
	 * @param string     $prefix Current site prefix.
	 */
	public function __construct( private Connection $connection, private string $prefix ) {
	}

	/**
	 * Records the source, ownership and bounded cleanup range before any SQL work. A condition of
	 * the site's session that refuses an import (Session) ends the rehearsal here, before it
	 * records the binding that its cleanup would have to remove: a binding that stays holds every
	 * later job (database_exchange_cleanup), and a condition that lasts would keep it. A server
	 * that does not let the session switch its implicit TIMESTAMP defaults off refuses nothing:
	 * the job's log says so here, and the report at the end (RehearsalReport).
	 *
	 * @param RestoreServices $services Job paths and randomness.
	 * @param Job             $job Restore job.
	 * @param string          $path Absolute snapshot path of the site manifest.
	 * @param string          $site Original site address.
	 * @param mixed           $versions Original WordPress, plugin and PHP versions.
	 * @throws FormatException If the staged database or its manifest is refused.
	 * @throws DatabaseFailed If the server is older than the oldest releases that a rehearsal runs on (floor()), or if the session refuses an import, with the code of classified().
	 */
	public function bind( RestoreServices $services, Job $job, string $path, string $site, mixed $versions ): void {
		$subdir = rtrim( dirname( $path ), '/' ) . '/database';
		try {
			$manifest = $this->source( $services, $job, $subdir )->manifest;
		} catch ( FormatException $refused ) {
			self::refused( $job, $refused );
			throw $refused;
		}
		// Again where a resumed job never met the check before its first file (RestoreSteps::run()).
		$this->floor( $job );
		$source_versions = [];
		foreach ( [ 'wordpress', 'plugin', 'php' ] as $key ) {
			if ( is_array( $versions ) && is_string( $versions[ $key ] ?? null ) ) {
				$source_versions[ $key ] = substr( $versions[ $key ], 0, 128 );
			}
		}
		try {
			$probe    = new Session( $this->connection, $manifest );
			$implicit = $probe->implicit_timestamps();
			$probe->close();
		} catch ( DatabaseFailed $refused ) {
			$failure = self::classified( $refused );
			throw $failure;
		}
		$destination                    = $this->destination();
		$job->data['database_versions'] = $source_versions;
		$job->data['database_binding']  = [
			'destination' => $destination,
			'path'        => $subdir,
			'site'        => $site,
			'prefix'      => $this->prefix,
			'fingerprint' => $manifest->fingerprint,
			'count'       => count( $manifest->tables ),
			'token'       => bin2hex( $services->common->random->bytes( 16 ) ),
		];
		if ( $implicit ) {
			// The rehearsal goes on, as an import by hand on this server would; its report says so too.
			$services->common->jobs->log( $job )->write( 'warning', 'The database server creates TIMESTAMP columns with implicit defaults (explicit_defaults_for_timestamp is off) and did not let the plugin switch that off for its session: a TIMESTAMP column of the backup that is NOT NULL without a default gets DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, or a zero default, in the rehearsal\'s tables.', [ 'finding' => 'implicit_timestamp_defaults' ] );
		}
	}

	/**
	 * Refuses the rehearsal on a server older than the oldest releases that it runs on
	 * (ServerFloor), before anything is written: before the first file is staged, and in bind()
	 * before the first table. The job keeps the version that the server reports, which its texts
	 * name; the message of the refusal stays constant. A server that does not answer fails the
	 * job as one that refuses the import does (classified()).
	 *
	 * @param Job $job Restore job.
	 * @throws DatabaseFailed With the code ServerFloor::UNSUPPORTED below the floor, or with the code of classified() if the server does not answer.
	 */
	public function floor( Job $job ): void {
		try {
			$server = ServerFloor::read( $this->connection );
		} catch ( DatabaseFailed $error ) {
			$failure = self::classified( $error );
			throw $failure;
		}
		if ( $server->below() ) {
			$job->data['database_server'] = $server->server;
		}
		$server->refuse( 'database rehearsal' );
	}

	/**
	 * Verifies a bounded number of import units and produces the report after completion.
	 *
	 * @param RestoreServices $services Job paths.
	 * @param Job             $job Restore job.
	 * @param float           $deadline End of tick.
	 * @return bool Whether all base tables were verified.
	 * @throws FormatException If inventory changes or exceeds its bounds.
	 */
	public function advance( RestoreServices $services, Job $job, float $deadline ): bool {
		$binding  = $this->binding( $job );
		$source   = $this->source( $services, $job, $binding['path'] );
		$manifest = $source->manifest;
		if ( $binding['fingerprint'] !== $manifest->fingerprint || $binding['prefix'] !== $this->prefix ) {
			throw new FormatException( 'The staged database inventory or site prefix changed during the preview.' );
		}
		$importer = new TableImporter( $this->connection, $manifest, $source->directory, $binding['token'] );
		try {
			$progress = $importer->tick( 16, max( 0.001, min( 20.0, $deadline - microtime( true ) ) ) );
		} catch ( DatabaseFailed $error ) {
			$failure = self::classified( $error );
			throw $failure;
		} catch ( FormatException $error ) {
			$failure = self::unread( $error );
			throw $failure;
		}
		$job->progress['database_tables'] = $progress['tables'];
		$job->progress['database_total']  = $progress['total_tables'];
		if ( ! $progress['done'] ) {
			return false;
		}

		$report = [
			'snapshot'         => $job->data['snapshot'],
			'home_url'         => $binding['site'],
			'source_directory' => $binding['path'],
			'source_versions'  => $job->data['database_versions'] ?? [],
			'manifest_sha256'  => $manifest->fingerprint,
			'prefix'           => $this->prefix,
		] + ( new RehearsalReport( $this->connection ) )->read( $manifest, $importer->tables );
		$bytes  = json_encode( $report, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
		Files::write_atomic( $services->staging_dir( $job ) . '/' . self::REPORT, $bytes );
		$job->result['database_report_sha256'] = hash( 'sha256', $bytes );
		$job->result['database_tables']        = count( $manifest->tables );
		$job->result['database_rows']          = $report['rows'];
		$job->result['database_report']        = $services->staging_name( $job ) . '/' . self::REPORT;
		return true;
	}

	/**
	 * Gives a failed rehearsal statement the code the administrator can act on. A batch
	 * beyond the server's packet limit is refused before it is sent; a server that closes
	 * the session for one anyway reports 1153. The importer's own refusals keep their codes:
	 * a statement of the dump that the import cannot read or the server cannot take, found
	 * before the first one is sent, and a duplicate key.
	 *
	 * @param DatabaseFailed $error Failure of the import.
	 * @return DatabaseFailed Failure with a job error code.
	 */
	public static function classified( DatabaseFailed $error ): DatabaseFailed {
		$code = $error->context()['code'] ?? null;
		return match ( true ) {
			in_array( $code, [ 'database_restore_packet', 'database_restore_packet_limit', 'database_restore_too_large', 'database_restore_duplicate', 'database_restore_notes' ], true ) => $error,
			1153 === $code => new DatabaseFailed( 'A statement of the snapshot is larger than the database server\'s max_allowed_packet.', [ 'code' => 'database_restore_packet' ] ),
			in_array( $code, [ 1205, 1213, 2006, 2013, 2055 ], true ) => new DatabaseFailed( 'The database rehearsal is waiting for a lock or a fresh connection.', [ 'code' => 'database_restore_busy' ] ),
			in_array( $code, [ 1115, 1253, 1273 ], true ) => new DatabaseFailed( 'The destination database cannot use a character set or collation required by the snapshot.', [ 'code' => 'database_restore_collation' ] ),
			in_array( $code, [ 1044, 1142, 1143, 1227 ], true ) => new DatabaseFailed( 'The database account lacks a permission needed to rehearse the snapshot.', [ 'code' => 'database_restore_privilege' ] ),
			default => new DatabaseFailed( $error->getMessage(), [ 'code' => 'database_restore_failed' ] ),
		};
	}

	/**
	 * Gives a statement of the dump that the import does not read the code the administrator
	 * can act on. A name with a line break (TableFile) and a column's default that the import
	 * does not read (CreateStatement) keep their codes and the table they are in, which the
	 * job's log names; any other refusal of the reader is database_restore_format.
	 *
	 * @param FormatException $error Refusal of the import's reader.
	 * @return DatabaseFailed Failure with a job error code.
	 */
	public static function unread( FormatException $error ): DatabaseFailed {
		$context = $error->context();
		return new DatabaseFailed( $error->getMessage(), in_array( $context['code'] ?? null, [ 'database_restore_line_break', 'database_restore_default' ], true ) ? $context : [ 'code' => 'database_restore_format' ] );
	}

	/**
	 * Removes only tables with the original job's ownership, including after cancellation.
	 *
	 * @param Job   $job Restore job with persisted binding.
	 * @param float $deadline End of tick.
	 * @return bool Whether cleanup reached the progress table.
	 */
	public function clean( Job $job, float $deadline ): bool {
		$binding                       = $this->binding( $job );
		$owned                         = new OwnedTables( $this->connection, $binding['prefix'], $binding['fingerprint'], $binding['token'] );
		$next                          = $owned->clean( $binding['count'], Decoded::int( $job->data['database_cleanup'] ?? 0 ), $deadline );
		$job->data['database_cleanup'] = $next;
		if ( $next <= $binding['count'] ) {
			return false;
		}
		unset( $job->data['database_binding'], $job->data['database_cleanup'] );
		return true;
	}

	/**
	 * Keeps the name of a table that the manifest's check refused for the texts of the job,
	 * which name it (database_restore_name): escaped, as the check gives it.
	 *
	 * @param Job             $job Restore job.
	 * @param FormatException $refused Refusal of the manifest.
	 */
	private static function refused( Job $job, FormatException $refused ): void {
		$name = $refused->context()['table'] ?? null;
		if ( 'database_restore_name' === ( $refused->context()['code'] ?? null ) && is_string( $name ) ) {
			$job->data['database_refused_name'] = $name;
		}
	}

	/**
	 * Locates the staged database under this job's private files directory.
	 *
	 * @param RestoreServices $services Job paths.
	 * @param Job             $job Original restore.
	 * @param string          $path Absolute snapshot directory.
	 * @return StagedDatabase Validated source.
	 * @throws FormatException If the working directory is missing.
	 */
	private function source( RestoreServices $services, Job $job, string $path ): StagedDatabase {
		$private = realpath( $services->common->private_dir->path );
		if ( false === $private ) {
			throw new FormatException( 'The private staging directory is unavailable.' );
		}
		return StagedDatabase::open( $private . '/' . $services->staging_name( $job ) . '/files', $path, $this->prefix );
	}

	/**
	 * Validates the saved fields before constructing table names or opening files.
	 *
	 * @param Job $job Restore job.
	 * @return array{path: string, site: string, prefix: string, fingerprint: string, count: int, token: string} Original identity.
	 * @throws FormatException If the binding is missing or invalid.
	 */
	private function binding( Job $job ): array {
		$data = $job->data['database_binding'] ?? null;
		if ( ! is_array( $data ) || ! is_string( $data['path'] ?? null ) || ! is_string( $data['site'] ?? null ) || ! is_string( $data['prefix'] ?? null ) || ! is_string( $data['fingerprint'] ?? null ) || ! is_int( $data['count'] ?? null ) || ! is_string( $data['token'] ?? null ) ) {
			throw new FormatException( 'The database preview lost its persisted ownership information.' );
		}
		if ( array_key_exists( 'destination', $data ) && $this->destination() !== $data['destination'] ) {
			throw new DatabaseFailed( 'The database rehearsal belongs to another server or database. Reconnect the original database to clean its tables.' );
		}
		return [
			'path'        => $data['path'],
			'site'        => $data['site'],
			'prefix'      => $data['prefix'],
			'fingerprint' => $data['fingerprint'],
			'count'       => $data['count'],
			'token'       => $data['token'],
		];
	}
	/**
	 * Binds new rehearsal ownership to its current target, including the server UUID or
	 * MariaDB server UID when available. An empty destination cannot discard evidence
	 * belonging to a renamed database or a different server.
	 *
	 * In a Session of its own: a row limit left on the site's session cuts SHOW as well, and every
	 * tick and every cleanup reads this, the heartbeat's included.
	 *
	 * @return array{schema:string,server:string} Durable server and database identity.
	 * @throws DatabaseFailed If the current schema is unavailable.
	 */
	private function destination(): array {
		$session = new Session( $this->connection, null );
		try {
			$schema = $this->connection->rows( 'SELECT DATABASE() AS db' )[0]['db'] ?? '';
			$server = $this->connection->rows( "SHOW VARIABLES WHERE Variable_name IN ('server_uid','server_uuid')" )[0]['Value'] ?? '';
		} catch ( \Throwable $failure ) {
			try {
				$session->close();
			} catch ( \Throwable ) {
				// The read's own failure is the one to report.
				throw $failure;
			}
			throw $failure;
		}
		$session->close();
		if ( '' === $schema ) {
			throw new DatabaseFailed( 'The current database could not be identified for the restore rehearsal.' );
		}
		return [
			'schema' => $schema,
			'server' => $server,
		];
	}
}
