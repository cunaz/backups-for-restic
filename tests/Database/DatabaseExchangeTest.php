<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Database;

use BackupsForRestic\Database\Dump\DatabaseDump;
use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\Continuity;
use BackupsForRestic\Database\Restore\CreateStatement;
use BackupsForRestic\Database\Restore\ExchangePlan;
use BackupsForRestic\Database\Restore\PluginList;
use BackupsForRestic\Database\Restore\Ledger;
use BackupsForRestic\Database\Restore\Manifest;
use BackupsForRestic\Database\Restore\RehearsalReport;
use BackupsForRestic\Database\Restore\RoleMap;
use BackupsForRestic\Database\Restore\WordPressState;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Jobs\Apply\DatabaseChanges;
use BackupsForRestic\Jobs\Apply\DatabaseReview;
use BackupsForRestic\Jobs\Apply\DatabaseGeneration;
use BackupsForRestic\Jobs\Apply\ExchangeSite;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Jobs\Runner;
use BackupsForRestic\Jobs\RunnerLock;
use BackupsForRestic\Restore\FileMaintenance;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\ActivePlugins;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\JumpingClock;
use BackupsForRestic\Database\Restore\MysqliConnection as Direct;
use BackupsForRestic\Database\Restore\SessionDrain;
use BackupsForRestic\Database\Restore\SwapCatalog;
use BackupsForRestic\Database\Restore\TableExchange;
use BackupsForRestic\Database\Restore\TableImporter;
use BackupsForRestic\Database\Restore\WriteBarrier;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\WordPressRoles;
use BackupsForRestic\Tests\Support\RefusesTimestampSwitch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every live table in this suite belongs to one randomly named disposable database. */
final class DatabaseExchangeTest extends TestCase {

	/** This plugin's path in the list of active plugins. */
	private const string OWN = 'backups-for-restic/backups-for-restic.php';

	/** The only plugin that the backup's list holds: the backup lacks this plugin. */
	private const string SNAPSHOT_PLUGIN = 'snapshot-plugin/snapshot-plugin.php';

	/** A plugin activated on the site after the backup. */
	private const string LATER_PLUGIN = 'activated-later/activated-later.php';

	private MysqliConnection $admin;
	private MysqliConnection $db;
	private string $database  = '';
	private string $directory = '';
	private Direct $direct;
	private Manifest $manifest;
	private TableImporter $importer;

	protected function setUp(): void {
		$admin = MysqliConnection::connect();
		if ( null === $admin ) {
			self::markTestSkipped( 'No local MySQL or MariaDB server.' );
		}
		$this->admin = $admin;
		$this->build( 'utf8mb4' );
	}

	/**
	 * Builds the suite's site: its database and the site's connection in one character set, as
	 * WordPress's DB_CHARSET sets the connection, the backup of the site's first state, the site
	 * as it is since the backup, and the verified import of the backup. A site that the test
	 * built before is removed first.
	 *
	 * @param string               $charset  utf8mb4, or latin1 for a site whose tables and connection use it.
	 * @param array<string,string> $snapshot Options of the backup that differ from this suite's.
	 */
	private function build( string $charset, array $snapshot = [] ): void {
		$this->remove();
		$this->database = 'bfr_exchange_' . bin2hex( random_bytes( 6 ) );
		$this->admin->execute( 'CREATE DATABASE `' . $this->database . '` CHARACTER SET ' . ( 'utf8mb4' === $charset ? 'utf8mb4 COLLATE utf8mb4_unicode_ci' : $charset ) );
		$db = MysqliConnection::connect( $this->database );
		self::assertNotNull( $db );
		self::assertTrue( $db->mysqli->set_charset( $charset ) );
		$this->db        = $db;
		$this->direct    = new Direct( $db->mysqli );
		$this->directory = TempDir::create( 'database-exchange' );
		$db->execute( 'CREATE TABLE wp_options (option_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,option_name VARCHAR(191) NOT NULL UNIQUE,option_value LONGTEXT NOT NULL,autoload VARCHAR(20) NOT NULL DEFAULT \'yes\') ENGINE=InnoDB' );
		$db->execute( 'CREATE TABLE wp_users (ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_login VARCHAR(60),user_pass VARCHAR(255),user_nicename VARCHAR(50),user_email VARCHAR(100),user_url VARCHAR(100),user_registered DATETIME,user_activation_key VARCHAR(255),user_status INT,display_name VARCHAR(250)) ENGINE=InnoDB' );
		$db->execute( 'CREATE TABLE wp_usermeta (umeta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,meta_key VARCHAR(255),meta_value LONGTEXT,KEY user_id (user_id)) ENGINE=InnoDB' );
		$db->execute( 'CREATE TABLE wp_posts (id INT PRIMARY KEY,title TEXT) ENGINE=InnoDB COMMENT=\'posts comment\'' );
		$db->execute( 'CREATE TABLE wp_snapshot_only (id INT PRIMARY KEY) ENGINE=InnoDB' );
		$options = $snapshot + [
			'home'                                => 'snapshot-home',
			'siteurl'                             => 'snapshot-url',
			'cron'                                => self::events( 'snapshot_event' ),
			'active_plugins'                      => serialize( [ self::SNAPSHOT_PLUGIN ] ),
			'db_version'                          => '12345',
			'wp_user_roles'                       => serialize( WordPressRoles::defaults() ),
			'_transient_doing_cron'               => 'snapshot-lock',
			'backups_for_restic_settings'         => 'snapshot-settings',
			'_transient_backups_for_restic_probe' => 'snapshot-probe',
			'front_page'                          => 'snapshot-page',
		];
		foreach ( $options as $name => $value ) {
			$db->execute( 'INSERT INTO wp_options (option_name,option_value) VALUES (' . self::text( $name ) . ',' . self::text( $value ) . ')' );
		}
		$db->execute( "INSERT INTO wp_users (ID,user_login,user_pass,user_email) VALUES (1,'admin','snapshot-pass','admin@example.com'),(2,'editor','editor-pass','editor@example.com')" );
		$db->execute( 'INSERT INTO wp_usermeta (user_id,meta_key,meta_value) VALUES (1,' . self::text( 'wp_capabilities' ) . ',' . self::text( serialize( [ 'administrator' => true ] ) ) . "),(1,'session_tokens','snapshot-sessions'),(2," . self::text( 'wp_capabilities' ) . ',' . self::text( serialize( [ 'subscriber' => true ] ) ) . ')' );
		$db->execute( "INSERT INTO wp_posts VALUES (1,'snapshot-post')" );
		$dump = new DatabaseDump( $db, $this->directory . '/state', 'wp_', [], 1767225600 );
		foreach ( $dump->files() as $file ) {
			$source = ( $file->source )( null );
			$fp     = fopen( $this->directory . '/' . $file->name, 'wb' );
			$bytes  = $source->read( 65536 );
			while ( '' !== $bytes ) {
				fwrite( $fp, $bytes );
				$bytes = $source->read( 65536 );
			}
			fclose( $fp );
		}
		$this->manifest = Manifest::parse( (string) file_get_contents( $this->directory . '/manifest.json' ), 'wp_' );
		$db->execute( 'DROP TABLE wp_snapshot_only' );
		$db->execute( 'CREATE TABLE wp_live_only (id INT) ENGINE=InnoDB' );
		// The site since the backup, as in the finding: the subscriber role gained two
		// capabilities, a plugin was activated, and the events and addresses moved on.
		$this->option( 'home', 'live-home' );
		$this->option( 'siteurl', 'live-url' );
		$this->option( 'cron', self::events( 'live_event', 'backups_for_restic_heartbeat' ) );
		$this->option( 'active_plugins', serialize( [ self::OWN, self::LATER_PLUGIN ] ) );
		$this->option( 'wp_user_roles', serialize( WordPressRoles::with( 'subscriber', [ 'manage_options', 'edit_users' ] ) ) );
		$this->option( '_transient_doing_cron', 'live-lock' );
		$this->option( 'backups_for_restic_settings', 'live-settings' );
		$this->option( '_transient_backups_for_restic_probe', 'live-probe' );
		$this->option( 'front_page', 'live-page' );
		$db->execute( "UPDATE wp_users SET user_pass='live-pass' WHERE ID=1" );
		$db->execute( "UPDATE wp_usermeta SET meta_value='live-sessions' WHERE user_id=1 AND meta_key='session_tokens'" );
		$db->execute( "UPDATE wp_posts SET title='live-post'" );
		$this->importer = new TableImporter( $this->direct, $this->manifest, $this->directory, bin2hex( random_bytes( 16 ) ) );
		for ( $i = 0; $i < 100; ++$i ) {
			if ( $this->importer->tick( 16 )['done'] ) {
				return;
			}
		}
		self::fail( 'The verified import did not finish.' );
	}

	protected function tearDown(): void {
		$this->remove();
	}

	/** Removes the site that the test built, its database and its files. */
	private function remove(): void {
		if ( '' !== $this->database ) {
			$this->admin->execute( 'DROP DATABASE IF EXISTS `' . $this->database . '`' );
			$this->database = '';
		}
		if ( '' !== $this->directory ) {
			TempDir::remove( $this->directory );
			$this->directory = '';
		}
	}

	/** A string as an SQL literal, independent of the session's escaping mode. */
	private static function text( string $value ): string {
		return '' === $value ? "''" : '0x' . bin2hex( $value );
	}

	/** Sets one option of the live site. */
	private function option( string $name, string $value ): void {
		$this->db->execute( 'UPDATE wp_options SET option_value=' . self::text( $value ) . ' WHERE option_name=' . self::text( $name ) );
		self::assertSame( 1, $this->db->mysqli->affected_rows, $name );
	}

	/**
	 * Options of a table, by name.
	 *
	 * @return array<string,string>
	 */
	private function options( string $table = 'wp_options' ): array {
		return array_column( $this->db->rows( 'SELECT option_name,option_value FROM `' . $table . '`' ), 'option_value', 'option_name' );
	}

	/**
	 * WP-Cron's event list with one recurring event per hook, as _set_cron_array() stores it.
	 *
	 * @param string ...$hooks Hook names.
	 */
	private static function events( string ...$hooks ): string {
		$events = [];
		foreach ( $hooks as $number => $hook ) {
			$events[ 1767225600 + $number ] = [
				$hook => [
					md5( serialize( [] ) ) => [
						'schedule' => 'hourly',
						'args'     => [],
						'interval' => 3600,
					],
				],
			];
		}
		return serialize( $events + [ 'version' => 2 ] );
	}

	/** The capabilities that a database restore needs, and this plugin's path when it matters. */
	private static function continuity( ?string $plugin = null ): Continuity {
		return Continuity::of( [ 'manage_options', ...WordPressRoles::DATABASE ], $plugin );
	}

	/**
	 * The copies of this plugin that a site without any finds in a list of active plugins.
	 *
	 * @param list<string> $entries Paths.
	 * @return list<string> None.
	 */
	private static function no_copies( array $entries ): array {
		return [];
	}

	private function plan(): ExchangePlan {
		$owned  = $this->importer->tables;
		$digest = $owned->locked( $this->manifest, fn () => Ledger::content_digest( $this->direct, $owned, $this->manifest ) );
		self::assertIsString( $digest );
		$live = ( new SwapCatalog( $this->direct ) )->review( array_column( $this->manifest->tables, 'name' ) );
		return ExchangePlan::prepare( $this->direct, $this->manifest, $owned, $digest, $live['inspection']['ids'], $live['schemas'], 1 );
	}

	private function mysql_only(): void {
		if ( ( new SwapCatalog( $this->direct ) )->facts()['mariadb'] ) {
			self::markTestSkipped( 'MariaDB refuses the atomic exchange under WRITE locks, covered by the refusal test.' );
		}
	}

	private function prepared(): ExchangePlan {
		$plan   = $this->plan();
		$worker = new TableExchange( $this->direct );
		foreach ( array_keys( $plan->document['pairs'] ) as $number ) {
			$worker->finalize( $plan, $number );
		}
		return $plan;
	}

	public function test_rename_and_undo_keep_both_content_generations_and_refresh_the_current_admin(): void {
		$catalog = new SwapCatalog( $this->direct );
		if ( $catalog->facts()['mariadb'] ) {
			self::assertContains( 'write_locked_rename', $catalog->inspect( [ 'wp_users' ] )['blockers'] );
			$this->expectException( DatabaseFailed::class );
			$this->plan();
			return;
		}
		$live   = $this->options();
		$plan   = $this->prepared();
		$worker = new TableExchange( $this->direct );
		self::assertSame( 'prepared', $worker->status( $plan ) );
		$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
		$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
		self::assertSame( 'applied', $worker->status( $plan ) );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( 'live-pass', $this->db->rows( 'SELECT user_pass FROM wp_users WHERE ID=1' )[0]['user_pass'] );
		self::assertSame( 'live-sessions', $this->db->rows( "SELECT meta_value FROM wp_usermeta WHERE user_id=1 AND meta_key='session_tokens'" )[0]['meta_value'] );
		$opts = $this->options();
		// Kept from the running site: addresses, database version, WP-Cron's lock, this plugin's options and transients.
		foreach ( [ 'home', 'siteurl', 'db_version', '_transient_doing_cron', 'backups_for_restic_settings', '_transient_backups_for_restic_probe' ] as $kept ) {
			self::assertSame( $live[ $kept ], $opts[ $kept ], $kept );
		}
		// From the backup: roles, active plugins, scheduled events and everything else.
		self::assertSame( serialize( WordPressRoles::defaults() ), $opts['wp_user_roles'] );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN ] ), $opts['active_plugins'] );
		self::assertSame( self::events( 'snapshot_event' ), $opts['cron'] );
		self::assertSame( 'snapshot-page', $opts['front_page'] );
		$this->db->execute( "INSERT INTO wp_posts VALUES (2,'after-apply')" );
		$this->db->execute( "UPDATE wp_users SET user_pass='after-pass' WHERE ID=1" );
		$this->db->execute( "INSERT INTO wp_users (ID,user_login) VALUES (3,'after-user')" );
		$this->db->execute( "UPDATE wp_usermeta SET meta_value='after-sessions' WHERE user_id=1 AND meta_key='session_tokens'" );
		$this->db->execute( "UPDATE wp_options SET option_value='after-settings' WHERE option_name='backups_for_restic_settings'" );
		// Changed in the restored generation while it was live: none of it comes back with the undo.
		$this->option( 'wp_user_roles', serialize( WordPressRoles::with( 'author', [ 'promote_users' ] ) ) );
		$this->option( 'active_plugins', serialize( [ self::SNAPSHOT_PLUGIN, 'after-apply/after-apply.php' ] ) );
		$this->option( 'cron', self::events( 'after_apply_event' ) );
		$this->db->execute( 'INSERT INTO wp_snapshot_only VALUES (123)' );
		$worker->run( $plan, 1, true, self::continuity(), self::no_copies( ... ) );
		$worker->run( $plan, 1, true, self::continuity(), self::no_copies( ... ) );
		self::assertSame( 'undone', $worker->status( $plan ) );
		self::assertSame( [ [ 'title' => 'live-post' ] ], $this->db->rows( 'SELECT title FROM wp_posts' ) );
		self::assertSame( 'after-pass', $this->db->rows( 'SELECT user_pass FROM wp_users WHERE ID=1' )[0]['user_pass'] );
		self::assertSame( 'after-sessions', $this->db->rows( "SELECT meta_value FROM wp_usermeta WHERE user_id=1 AND meta_key='session_tokens'" )[0]['meta_value'] );
		$undone = $this->options();
		self::assertSame( 'after-settings', $undone['backups_for_restic_settings'] );
		// The generation that comes back has its own roles, active plugins and scheduled events.
		foreach ( [ 'wp_user_roles', 'active_plugins', 'cron', 'front_page' ] as $own ) {
			self::assertSame( $live[ $own ], $undone[ $own ], $own );
		}
		foreach ( $plan->document['pairs'] as $number => $pair ) {
			$retained = '`' . $plan->owned->shadow( $number ) . '`';
			if ( 'wp_posts' === $pair['name'] ) {
				self::assertSame( 'after-apply', $this->db->rows( 'SELECT title FROM ' . $retained . ' WHERE id=2' )[0]['title'] );
			} elseif ( 'wp_users' === $pair['name'] ) {
				self::assertSame( 'after-user', $this->db->rows( 'SELECT user_login FROM ' . $retained . ' WHERE ID=3' )[0]['user_login'] );
			} elseif ( 'wp_snapshot_only' === $pair['name'] ) {
				self::assertSame( '123', $this->db->rows( 'SELECT id FROM ' . $retained )[0]['id'] );
			} elseif ( 'wp_options' === $pair['name'] ) {
				self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, 'after-apply/after-apply.php' ] ), $this->options( trim( $retained, '`' ) )['active_plugins'] );
			}
		}
	}

	public function test_ambiguous_admin_id_and_unchanged_name_with_a_different_physical_table_refuse(): void {
		$this->mysql_only();
		$this->db->execute( "UPDATE wp_users SET user_login='different-admin' WHERE ID=1" );
		try {
			$this->plan();
			self::fail( 'A conflicting snapshot identity was accepted.' );
		} catch ( DatabaseFailed $error ) {
			self::assertSame( 'database_admin_collision', $error->context()['code'] ?? null );
		}
		$this->db->execute( "UPDATE wp_users SET user_login='admin' WHERE ID=1" );
		$plan = $this->prepared();
		$this->db->execute( 'RENAME TABLE wp_posts TO outside_original' );
		$this->db->execute( 'CREATE TABLE wp_posts LIKE outside_original' );
		$this->db->execute( "INSERT INTO wp_posts VALUES (1,'replacement-table')" );
		try {
			( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
			self::fail( 'A same-named replacement was exchanged.' );
		} catch ( DatabaseFailed ) {
			self::assertSame( 'replacement-table', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
			self::assertSame( 'prepared', ( new TableExchange( $this->direct ) )->status( $plan ) );
		}
	}
	private function observing( \Closure $callback ): Connection {
		return new class( $this->direct, $callback ) implements Connection {
			public function __construct( private Direct $direct, private \Closure $callback ) {}

			public function rows( string $sql ): array {
				return $this->direct->rows( $sql );
			}

			public function execute( string $sql ): int {
				( $this->callback )( $sql, false );
				$result = $this->direct->execute( $sql );
				( $this->callback )( $sql, true );
				return $result;
			}
		};
	}

	/**
	 * Follows what the worker of the kill test says, a line at a time, until it says that it
	 * reached its boundary, or ends. The wait follows the worker: it has no deadline of a fixed
	 * length for the worker's whole run, but gives up when the worker says nothing for a minute
	 * while it runs, or after four minutes in all; on a quiet machine the worker reaches its
	 * boundary in a fraction of a second. Before, the test gave the worker 30 seconds in all,
	 * which one process of a database gate on a loaded machine did not get through.
	 *
	 * @param resource $output The worker's output, its errors included.
	 * @return array{0: string, 1: string} What the worker said, and the boundary that it reached or ''.
	 */
	private static function follow( $output, float $quiet = 60.0, float $bound = 240.0 ): array {
		$said  = '';
		$until = microtime( true ) + $bound;
		while ( true ) {
			$left = min( $quiet, $until - microtime( true ) );
			if ( $left <= 0 ) {
				return [ $said . 'The worker did not reach its boundary within ' . $bound . " seconds.\n", '' ];
			}
			$read   = [ $output ];
			$write  = null;
			$except = null;
			if ( 1 !== stream_select( $read, $write, $except, (int) $left, (int) ( fmod( $left, 1.0 ) * 1000000 ) ) ) {
				return [ $said . 'The worker said nothing for ' . round( $left, 1 ) . " seconds.\n", '' ];
			}
			$line = fgets( $output );
			if ( false === $line ) {
				return [ $said, '' ];
			}
			$said .= $line;
			if ( 1 === preg_match( '/\Areached (before|after|waiting|look|touched)\n\z/', $line, $reached ) ) {
				return [ $said, $reached[1] ];
			}
		}
	}

	public function test_killing_the_worker_on_either_side_of_rename_resumes_from_the_physical_witness(): void {
		$this->mysql_only();
		$plan                      = $this->prepared();
		$worker                    = new TableExchange( $this->direct );
		[ , $token, $fingerprint ] = explode( ':', $plan->owned->owner );
		file_put_contents(
			$this->directory . '/exchange-plan.json',
			json_encode(
				[
					'plan'        => $plan->document,
					'token'       => $token,
					'fingerprint' => $fingerprint,
				],
				JSON_THROW_ON_ERROR
			)
		);
		$marker = $this->directory . '/exchange-kill';
		foreach ( [ 'apply', 'undo' ] as $phase ) {
			$undo = 'undo' === $phase;
			foreach ( [ 'before', 'after' ] as $point ) {
				$process = proc_open(
					[ PHP_BINARY, dirname( __DIR__ ) . '/Fixtures/Database/exchange-kill.php', $this->database, $this->directory, $phase, $point ],
					[
						0 => [ 'pipe', 'r' ],
						1 => [ 'pipe', 'w' ],
						2 => [ 'redirect', 1 ],
					],
					$pipes
				);
				self::assertIsResource( $process );
				// The worker waits at the boundary until it is killed, while its input stays open.
				[ $said, $reached ] = self::follow( $pipes[1] );
				proc_terminate( $process, 9 );
				$said .= stream_get_contents( $pipes[1] );
				fclose( $pipes[0] );
				fclose( $pipes[1] );
				proc_close( $process );
				self::assertSame( $point, $reached, $said );
				self::assertSame( $point, is_file( $marker ) ? file_get_contents( $marker ) : '', $said );
				unlink( $marker );
				self::assertSame( 'after' === $point ? ( $undo ? 'undone' : 'applied' ) : ( $undo ? 'applied' : 'prepared' ), $worker->status( $plan ) );
			}
			$worker->run( $plan, 1, $undo, self::continuity(), self::no_copies( ... ) );
		}
	}

	public function test_a_waiting_writer_lands_on_the_live_name_after_the_exchange(): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$writer = MysqliConnection::connect( $this->database );
		self::assertNotNull( $writer );
		$queued = false;
		$probe  = $this->observing(
			static function ( string $sql, bool $after ) use ( $writer, &$queued ): void {
				if ( ! $queued && $after && str_starts_with( $sql, 'LOCK TABLES ' ) ) {
					self::assertTrue( $writer->mysqli->query( "INSERT INTO wp_posts VALUES (123,'arrived-during-exchange')", MYSQLI_ASYNC ) );
					$queued = true;
				}
			}
		);
		( new TableExchange( $probe ) )->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
		self::assertTrue( $queued );
		self::assertTrue( $writer->mysqli->reap_async_query() );
		self::assertSame( 'arrived-during-exchange', $this->db->rows( 'SELECT title FROM wp_posts WHERE id=123' )[0]['title'] );
	}

	public function test_bounded_cleanup_replays_without_dropping_a_live_or_replaced_table(): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$worker = new TableExchange( $this->direct );
		$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
		$number = array_search( 'wp_posts', array_column( $plan->document['pairs'], 'name' ), true );
		self::assertIsInt( $number );
		$foreign = $plan->owned->retained( $number );
		$this->db->execute( 'RENAME TABLE `' . $foreign . '` TO manually_retained' );
		$this->db->execute( 'CREATE TABLE `' . $foreign . '` (id INT) ENGINE=InnoDB' );
		$this->db->execute( 'INSERT INTO `' . $foreign . '` VALUES (42)' );
		self::assertSame( 1, $worker->clean( $plan, 'applied', 0, 0 ) );
		self::assertSame( 1, $worker->clean( $plan, 'applied', 0, 0 ) );
		$done = count( $plan->document['pairs'] ) + 1;
		self::assertSame( $done, $worker->clean( $plan, 'applied', 1, microtime( true ) + 10 ) );
		self::assertSame( $done, $worker->clean( $plan, 'applied', 0, microtime( true ) + 10 ) );
		self::assertSame( '42', $this->db->rows( 'SELECT id FROM `' . $foreign . '`' )[0]['id'] );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM manually_retained' )[0]['title'] );
	}
	public function test_the_approving_credential_and_capabilities_are_checked_under_the_write_lock(): void {
		$this->mysql_only();
		$plan = $this->prepared();
		$auth = ( new WordPressState( $this->direct ) )->authority( 'wp_', 1 );
		$this->db->execute( "UPDATE wp_usermeta SET meta_value='revoked' WHERE user_id=1 AND meta_key='wp_capabilities'" );
		try {
			( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity(), self::no_copies( ... ), $auth );
			self::fail( 'The exchange accepted revoked authority.' );
		} catch ( DatabaseFailed $failure ) {
			self::assertSame( 'database_exchange_changed', $failure->context()['code'] ?? null );
			self::assertSame( 'prepared', ( new TableExchange( $this->direct ) )->status( $plan ) );
		}
	}

	/**
	 * Stages this suite's dump as a successful rehearsal and builds the database job services
	 * of one site around it. The default drain keeps its grace period and its quiet interval
	 * short for the tests, and its pauses take no time (jumping()).
	 *
	 * @return array{changes:DatabaseChanges,runner:Runner,jobs:JobStore,staging:Staging,clock:FrozenClock,source:Job,files:string,site:string}
	 */
	private function services( ?SessionDrain $drain = null, ?\Closure $refresh = null, ?\Closure $connection = null, ?\Closure $capabilities = null, ?\Closure $admitted = null, ?\Closure $copy = null, ?\Closure $installed = null, ?\Closure $policy = null, ?\Closure $driver = null, ?\Closure $chain = null, ?\Closure $missed = null, ?\Closure $requests = null, ?\Closure $maintenance_clock = null, ?\Closure $observer = null ): array {
		$clock   = new FrozenClock();
		$random  = new SystemRandom();
		$jobs    = new JobStore( $this->directory . '/jobs', new Redactor(), $random, $observer );
		$staging = new Staging( $this->directory . '/restores', $jobs, $clock );
		$source  = $jobs->create( JobType::Restore, 'manual', $clock->seconds - 1, [ 'snapshot' => str_repeat( 'a', 64 ) ] );
		$root    = $this->directory . '/restores/' . $source->id;
		$files   = $root . '/files/source/database';
		mkdir( $files, 0700, true );
		copy( $this->directory . '/manifest.json', $files . '/manifest.json' );
		foreach ( $this->manifest->tables as $table ) {
			copy( $this->directory . '/' . $table['file'], $files . '/' . $table['file'] );
		}
		$report = [
			'snapshot'         => $source->data['snapshot'],
			'prefix'           => 'wp_',
			'source_directory' => '/source/database',
			'manifest_sha256'  => $this->manifest->fingerprint,
		] + ( new RehearsalReport( $this->direct ) )->read( $this->manifest, $this->importer->tables );
		$bytes  = json_encode( $report, JSON_THROW_ON_ERROR );
		file_put_contents( $root . '/database-preview.json', $bytes );
		$source->result      = [
			'database_report_sha256' => hash( 'sha256', $bytes ),
			'snapshot'               => $source->data['snapshot'],
		];
		$source->state       = JobState::Succeeded;
		$source->finished_at = $clock->seconds;
		$jobs->save( $source );
		$site = $this->directory . '/site';
		mkdir( $site );
		$keys    = new \ArrayObject();
		$changes = new DatabaseChanges(
			$jobs,
			$staging,
			$clock,
			$random,
			1,
			'wp_',
			$connection ?? fn (): Direct => $this->direct,
			$policy ?? static fn ( int $id ): array => 1 === $id ? [] : [ 'database_account' ],
			new FileMaintenance( $site, clock: $maintenance_clock ),
			$refresh ?? static function (): void {},
			// Every tick after the one that entered maintenance stands for a request that
			// WordPress booted in it and that the maintenance gate admitted, and every tick that
			// may enter it for one whose driver the plugin starts at once, on a site that requests
			// itself, unless a test says.
			new ExchangeSite(
				self::OWN,
				$capabilities ?? static fn (): array => [ 'manage_options', ...WordPressRoles::DATABASE ],
				$installed ?? static fn ( string $plugin ): bool => self::LATER_PLUGIN === $plugin,
				$copy ?? static fn ( string $path ): bool => false,
				$admitted ?? static fn ( string $job ): bool => true,
				$requests ?? static fn ( Job $job ): ?bool => true,
				$driver ?? static fn ( Job $job, bool $requests ): ?string => 'loopback',
				$chain ?? static function ( Job $job, string $key ) use ( $keys ): bool {
					$keys[] = $key;
					return true;
				},
				$missed ?? static fn ( ?string $key, float $since ): bool => true
			),
			$drain ?? self::jumping( 0.05, 10.0, 5.0, 0.02, 0.1 )
		);
		return [
			'changes' => $changes,
			'runner'  => new Runner( $jobs, new RunnerLock( $this->directory . '/runner.lock' ), $changes, $clock, $random ),
			'jobs'    => $jobs,
			'staging' => $staging,
			'clock'   => $clock,
			'source'  => $source,
			'files'   => $files,
			'site'    => $site,
			'keys'    => $keys,
		];
	}

	/**
	 * A drain with these bounds on a JumpingClock: it looks at the sessions as often and in the
	 * same order as a drain that sleeps, but its pauses take no time. Until 2026-12-07 the drains
	 * of these tests slept, about 35 seconds of every run of this class, which the database
	 * mutation gate paid again for each mutant whose covering tests ran it (docs/04 §5.6).
	 */
	private static function jumping( float $grace, float $bound, float $minimum, float $poll, float $quiet ): SessionDrain {
		$clock = new JumpingClock();
		return new SessionDrain( $grace, $bound, $minimum, $poll, $quiet, $clock->now( ... ), $clock->pause( ... ) );
	}

	/**
	 * Ticks a database job until it ends or, with a step, until that step is next.
	 *
	 * @param \Closure(Job):bool|null $until Stop condition before the end.
	 */
	private static function advance( Runner $runner, Job $queued, ?\Closure $until = null ): Job {
		for ( $i = 0; $i < 400; ++$i ) {
			$job = $runner->tick( 0.08 )->job;
			self::assertNotNull( $job );
			self::assertSame( $queued->id, $job->id );
			if ( $job->state->is_terminal() || ( null !== $until && $until( $job ) ) ) {
				return $job;
			}
		}
		self::fail( 'The database job did not reach the expected state.' );
	}

	/**
	 * Queues the reviewed apply of this suite's rehearsal and runs it up to the exchange.
	 *
	 * @param array{changes:DatabaseChanges,runner:Runner,source:Job} $services Job services.
	 * @param string                                                  $grant SHA-256 of the control token that its maintenance admits.
	 */
	private static function before_swap( array $services, string $grant = '' ): Job {
		$preview = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $preview['applicable'], implode( ',', $preview['blockers'] ) );
		$queued = $services['changes']->start_apply( $services['source']->id, 1, $preview['digest'], $grant );
		return self::advance( $services['runner'], $queued, static fn ( Job $job ): bool => 'swapping_database' === $job->step );
	}

	/**
	 * Queues the reviewed apply of this suite's rehearsal and runs it until its tick has put the
	 * site into maintenance for the exchange, which that tick leaves to the next.
	 *
	 * @param array{changes:DatabaseChanges,runner:Runner,source:Job,site:string} $services Job services.
	 */
	private static function in_maintenance( array $services ): Job {
		$preview = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $preview['applicable'], implode( ',', $preview['blockers'] ) );
		$queued = $services['changes']->start_apply( $services['source']->id, 1, $preview['digest'] );
		$job    = self::advance( $services['runner'], $queued, static fn ( Job $job ): bool => isset( $job->data['database_maintenance'] ) );
		self::assertSame( JobState::Running, $job->state );
		self::assertFileExists( $services['site'] . '/.maintenance' );
		return $job;
	}

	/**
	 * Reads the physical table that holds a logical table in the given generation.
	 *
	 * @param 'live'|'retained' $where Live site name or private retained name.
	 */
	private function holder( Job $owner, string $table, string $where ): string {
		$plan   = DatabaseGeneration::load( $this->direct, $owner )->exchange();
		$number = array_search( $table, array_column( $plan->document['pairs'], 'name' ), true );
		self::assertIsInt( $number );
		return '`' . ( 'live' === $where ? $table : $plan->owned->retained( $number ) ) . '`';
	}

	/**
	 * Runs the apply while a request from before maintenance writes a post and then its
	 * metadata, and checks that both stay in the generation that was live when it began.
	 *
	 * @param SessionDrain $drain Wait for that request.
	 * @param string|null  $reconnect Seconds the request spends without a session, or null to keep it.
	 */
	private function in_flight( SessionDrain $drain, ?string $reconnect ): void {
		$services = $this->services( $drain );
		$job      = self::before_swap( $services );
		$started  = $this->directory . '/writer-started';
		$command  = [ PHP_BINARY, dirname( __DIR__ ) . '/Fixtures/Database/exchange-writer.php', $this->database, $services['site'] . '/.maintenance', $started, '1.0' ];
		$process  = proc_open( null === $reconnect ? $command : [ ...$command, $reconnect ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes );
		self::assertIsResource( $process );
		try {
			fclose( $pipes[0] );
			$deadline = microtime( true ) + 30;
			while ( ! is_file( $started ) && proc_get_status( $process )['running'] && microtime( true ) < $deadline ) {
				usleep( 10000 );
			}
			self::assertFileExists( $started );
			$applied = self::advance( $services['runner'], $job );
			$output  = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			$status  = proc_close( $process );
			$process = null;
		} finally {
			self::reap( $process, $pipes );
		}
		self::assertSame( 0, $status, $output );
		self::assertSame( 'written', $output );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		// The post and its metadata stay together in the generation that was live when they began.
		self::assertSame( [], $this->db->rows( 'SELECT id FROM wp_posts WHERE id=9001' ) );
		self::assertSame( [], $this->db->rows( "SELECT umeta_id FROM wp_usermeta WHERE meta_key='in_flight_post'" ) );
		self::assertSame( 'in-flight-post', $this->db->rows( 'SELECT title FROM ' . $this->holder( $applied, 'wp_posts', 'retained' ) . ' WHERE id=9001' )[0]['title'] );
		self::assertSame( '9001', $this->db->rows( 'SELECT meta_value FROM ' . $this->holder( $applied, 'wp_usermeta', 'retained' ) . " WHERE meta_key='in_flight_post'" )[0]['meta_value'] );
	}

	/**
	 * Ends a child process that a failed step left behind: it is killed while it still runs,
	 * its pipes are closed and it is reaped, so a failing test blocks neither on it nor on
	 * the database session it holds.
	 *
	 * @param resource|null       $process Child process, or null once it has been closed.
	 * @param array<int,resource> $pipes Its pipes.
	 */
	private static function reap( mixed $process, array $pipes ): void {
		if ( is_resource( $process ) && proc_get_status( $process )['running'] ) {
			proc_terminate( $process, 9 );
		}
		foreach ( $pipes as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe );
			}
		}
		if ( is_resource( $process ) ) {
			proc_close( $process );
		}
	}

	public function test_the_exchange_waits_for_a_request_that_started_before_maintenance(): void {
		$this->mysql_only();
		$this->in_flight( new SessionDrain( 0.05, 10.0, 5.0, 0.02, 0.1 ), null );
	}

	public function test_the_exchange_waits_for_a_request_that_reconnects_during_maintenance(): void {
		$this->mysql_only();
		// The request is without a session for 0.1 s, well inside the quiet interval.
		$this->in_flight( new SessionDrain( 0.05, 10.0, 5.0, 0.02, 0.5 ), '0.1' );
	}

	public function test_a_session_that_outlasts_the_wait_stops_the_exchange_with_its_own_code(): void {
		$this->mysql_only();
		$services = $this->services( self::jumping( 0.05, 0.3, 0.3, 0.02, 0.1 ) );
		$job      = self::before_swap( $services );
		$open     = MysqliConnection::connect( $this->database ); // For example a long WP-CLI process.
		self::assertNotNull( $open );
		$job = self::advance( $services['runner'], $job, static fn ( Job $job ): bool => $job->consecutive_failures > 0 );
		self::assertSame( JobState::Running, $job->state );
		self::assertSame( 'swapping_database', $job->step );
		self::assertGreaterThan( $services['clock']->seconds, $job->not_before );
		$codes = array_column( array_column( $services['jobs']->log( $job )->read( 20 ), 'context' ), 'code' );
		self::assertContains( 'database_exchange_sessions', $codes );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( 'prepared', ( new TableExchange( $this->direct ) )->status( DatabaseGeneration::load( $this->direct, $job )->exchange() ) );
		// The retry after the back-off succeeds once the session has ended.
		$open->mysqli->close();
		$services['clock']->seconds = $job->not_before + 1;
		$applied                    = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_the_session_list_names_other_sessions_of_the_account_in_the_site_database(): void {
		$this->mysql_only();
		$catalog  = new SwapCatalog( $this->direct );
		$database = $catalog->facts()['database'];
		self::assertSame( [], $catalog->sessions( $database ) );
		$peer      = MysqliConnection::connect( $this->database );
		$elsewhere = MysqliConnection::connect();
		self::assertNotNull( $peer );
		self::assertNotNull( $elsewhere );
		$id = $peer->rows( 'SELECT CONNECTION_ID() AS id' )[0]['id'];
		self::assertSame( [ $id ], $catalog->sessions( $database ), 'Only a session in the site database of the same account is listed.' );
		self::assertNotContains( 'performance_schema', $catalog->inspect( [ 'wp_posts' ] )['blockers'] );
		$peer->mysqli->close();
		$deadline = microtime( true ) + 1;
		while ( [] !== $catalog->sessions( $database ) && microtime( true ) < $deadline ) {
			usleep( 10000 );
		}
		self::assertSame( [], $catalog->sessions( $database ) );
	}

	/** Whether a table of this name exists in the test database. */
	private function present( string $table ): bool {
		return [] !== $this->db->rows( 'SELECT 1 AS present FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'' . trim( $table, '`' ) . '\'' );
	}

	public function test_a_stuck_newer_generation_does_not_keep_an_older_one_from_expiring(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::advance( $services['runner'], self::before_swap( $services ) );
		self::assertSame( 'applied', $applied->result['database_generation'] );
		$retained = $this->holder( $applied, 'wp_posts', 'retained' );
		self::assertTrue( $this->present( $retained ) );
		$facts                       = ( new SwapCatalog( $this->direct ) )->facts();
		$services['clock']->seconds += DatabaseGeneration::WINDOW + 1;
		$stuck                       = new Job( gmdate( 'Ymd\THis\Z', $services['clock']->seconds ) . '-abcdef', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
		$stuck->state                = JobState::Failed;
		$stuck->data                 = [
			'database_owner'   => [
				'version'     => 1,
				'prefix'      => 'wp_',
				'fingerprint' => $this->manifest->fingerprint,
				'count'       => 1,
				'token'       => bin2hex( random_bytes( 16 ) ),
				'database'    => $facts['database'],
				'uuid'        => $facts['uuid'],
			],
			'database_cleanup' => 'unreadable',
		];
		$services['jobs']->save( $stuck );
		// The stuck generation cannot go on from its record: the expiry records that on its job.
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 10 ) );
		self::assertIsInt( $services['jobs']->get( $stuck->id )?->data['database_unreadable'] ?? null );
		self::assertArrayHasKey( 'database_owner', $services['jobs']->get( $stuck->id )?->data ?? [] );
		self::assertArrayNotHasKey( 'database_owner', $services['jobs']->get( $applied->id )?->data ?? [ 'database_owner' => true ] );
		self::assertFalse( $this->present( $retained ), 'The older, expired generation was dropped.' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	/** The binding of a job as a failover to another server leaves it: a new server UUID. */
	private static function failover( JobStore $jobs, Job $owner ): Job {
		$moved = $jobs->get( $owner->id );
		self::assertNotNull( $moved );
		$moved->data['database_owner']['uuid'] = '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002';
		if ( isset( $moved->data['exchange_plan'] ) ) {
			$moved->data['exchange_plan']['uuid'] = '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002';
		}
		$jobs->save( $moved );
		return $moved;
	}

	/**
	 * Names of the private tables in the test database.
	 *
	 * @return list<string>
	 */
	private function private_tables(): array {
		return array_column( $this->db->rows( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '\\_bfr\\_r\\_%' ORDER BY TABLE_NAME" ), 'TABLE_NAME' );
	}

	public function test_a_binding_of_another_server_lets_backups_start_and_is_discarded_without_dropping_anything(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = self::failover( $services['jobs'], self::before_swap( $services ) );
		$private  = $this->private_tables();
		self::assertNotSame( [], $private );
		$failed = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $failed->state );
		self::assertSame( 'database_exchange_foreign', $failed->error?->code );
		self::assertIsInt( $failed->data['database_foreign'] ?? null );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		// Backups and other jobs go on; a new database apply waits for the decision.
		$backup        = $services['jobs']->create( JobType::Backup, 'schedule', $services['clock']->seconds );
		$backup->state = JobState::Succeeded;
		$services['jobs']->save( $backup );
		self::assertSame( [], DatabaseGeneration::exclusions( $this->direct, $failed ) );
		$preview = $services['changes']->preview( $services['source']->id, 1 );
		self::assertFalse( $preview['applicable'] );
		self::assertContains( 'database_exchange_foreign', $preview['blockers'] );
		// The review of the new apply asks the server right before the apply is created.
		try {
			$services['changes']->start_apply( $services['source']->id, 1, $preview['digest'] );
			self::fail( 'A new database apply started before the old binding was settled.' );
		} catch ( JobConflict $refused ) {
			self::assertSame( 'database_exchange_changed', $refused->context()['code'] ?? null );
		}
		self::assertNull( $services['jobs']->active() );
		$discarded = $services['changes']->discard( $failed->id, 1, 'wp-cli', $services['changes']->discard_review( $failed->id, 1 )['digest'] );
		$own       = array_values( array_filter( $private, static fn ( string $name ): bool => str_starts_with( $name, '_bfr_r_' . $failed->data['database_owner']['token'] . '_' ) ) );
		self::assertNotSame( [], $own );
		self::assertSame( [], array_diff( $own, $discarded['tables'] ), 'Every private table of the binding is named for the administrator.' );
		self::assertSame( $private, $this->private_tables(), 'Nothing is dropped on a server that cannot be verified.' );
		self::assertArrayNotHasKey( 'database_owner', $services['jobs']->get( $failed->id )?->data ?? [ 'database_owner' => true ] );
		self::assertTrue( $services['changes']->preview( $services['source']->id, 1 )['applicable'] );
	}

	public function test_uninstall_forgets_a_generation_of_another_server_and_drops_nothing(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::advance( $services['runner'], self::before_swap( $services ) );
		self::assertSame( 'applied', $applied->result['database_generation'] );
		$moved   = self::failover( $services['jobs'], $applied );
		$private = $this->private_tables();
		self::assertSame( [], DatabaseGeneration::exclusions( $this->direct, $moved ), 'An all-tables backup keeps every table it cannot verify.' );
		self::assertTrue( $services['changes']->expire( true, microtime( true ) + 10 ) );
		self::assertArrayNotHasKey( 'database_owner', $services['jobs']->get( $moved->id )?->data ?? [ 'database_owner' => true ] );
		self::assertSame( $private, $this->private_tables() );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	/**
	 * The site's connection as WordPress requests see it. A lost reply closes the session,
	 * the rest of that request reaches only the closed handle, and the next request opens a
	 * new session. While the server is down, no request gets one. While `locks` holds entries,
	 * each statement that takes the restore's named lock, the first of the read that tells
	 * whether the exchange ran (TableExchange::status()) and of the exchange, takes the next of
	 * them: true lets it run, false has the server drop the session right before it.
	 *
	 * @return array{0:\Closure():Connection,1:\ArrayObject<string,mixed>} Provider and its switches.
	 */
	private function requests(): array {
		$wire     = new \ArrayObject(
			[
				'request' => 0,
				'opened'  => 0,
				'down'    => false,
				'lose'    => null,
				'locks'   => [],
			]
		);
		$provider = function () use ( $wire ): Connection {
			if ( true === $wire['down'] ) {
				throw new DatabaseFailed( 'The database server is unreachable.', [ 'code' => 2006 ] );
			}
			if ( $wire['opened'] !== $wire['request'] && self::gone( $this->db->mysqli ) ) {
				$fresh = MysqliConnection::connect( $this->database );
				self::assertNotNull( $fresh );
				$this->db     = $fresh;
				$this->direct = new Direct( $fresh->mysqli );
			}
			$wire['opened'] = $wire['request'];
			return new class( $this->direct, $this->db->mysqli, $wire ) implements Connection {
				/** @param \ArrayObject<string,mixed> $wire */
				public function __construct( private Direct $direct, private \mysqli $mysqli, private \ArrayObject $wire ) {}

				public function rows( string $sql ): array {
					$locks = $this->wire['locks'];
					if ( is_array( $locks ) && [] !== $locks && str_starts_with( $sql, 'SELECT GET_LOCK(' ) ) {
						$this->wire['locks'] = array_slice( $locks, 1 );
						if ( false === $locks[0] ) {
							$this->mysqli->close();
							throw new DatabaseFailed( 'The connection was lost before the statement.', [ 'code' => 2013 ] );
						}
					}
					return $this->direct->rows( $sql );
				}

				public function execute( string $sql ): int {
					$rows = $this->direct->execute( $sql );
					$lose = $this->wire['lose'];
					if ( $lose instanceof \Closure && str_starts_with( $sql, 'RENAME TABLE ' ) ) {
						// The server committed; the reply never arrives and the session is gone.
						$this->wire['lose'] = null;
						$this->mysqli->close();
						$lose();
						throw new DatabaseFailed( 'The reply to a committed statement was lost.', [ 'code' => 2013 ] );
					}
					return $rows;
				}
			};
		};
		return [ $provider, $wire ];
	}

	/** Whether a test connection was closed. */
	private static function gone( \mysqli $mysqli ): bool {
		try {
			return ! is_int( $mysqli->thread_id );
		} catch ( \Error ) {
			return true;
		}
	}

	/**
	 * Applies the rehearsal, then loses the reply to the undo's committed RENAME while a
	 * cancellation arrives, so that the runner moves on to cleanup in the same request.
	 *
	 * @return array{services:array{changes:DatabaseChanges,runner:Runner,jobs:JobStore,staging:Staging,clock:FrozenClock,source:Job,files:string,site:string},wire:\ArrayObject<string,mixed>,apply:Job,undo:Job}
	 */
	private function lost_undo_reply(): array {
		[ $provider, $wire ] = $this->requests();
		$services            = $this->services( connection: $provider );
		$apply               = self::advance( $services['runner'], self::before_swap( $services ) );
		self::assertSame( 'applied', $apply->result['database_generation'] );
		$services['clock']->seconds += 10;
		$review                      = $services['changes']->preview_undo( $apply->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		$undo         = self::advance( $services['runner'], $services['changes']->start_undo( $apply->id, 1, $review['digest'] ), static fn ( Job $job ): bool => 'swapping_database' === $job->step );
		$jobs         = $services['jobs'];
		$wire['lose'] = static function () use ( $jobs, $undo ): void {
			$jobs->request_cancel( $undo );
		};
		$undo         = self::advance( $services['runner'], $undo, static fn ( Job $job ): bool => null === $wire['lose'] );
		// The cleanup did not touch the closed session and waits for a later request.
		self::assertSame( JobState::Running, $undo->state );
		self::assertSame( 'cleaning_up', $undo->step );
		self::assertSame( JobState::Cancelled, $undo->outcome );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		$owner = $jobs->get( $apply->id );
		self::assertNotNull( $owner );
		self::assertSame( 'applied', $owner->data['database_generation'] );
		self::assertSame(
			[
				'job' => $undo->id,
				'at'  => $undo->data['database_swapping_at'],
			],
			$owner->data['database_undo_attempt'] ?? null
		);
		$check = MysqliConnection::connect( $this->database );
		self::assertNotNull( $check );
		self::assertSame( 'undone', ( new TableExchange( new Direct( $check->mysqli ) ) )->status( DatabaseGeneration::load( new Direct( $check->mysqli ), $owner )->exchange() ) );
		$check->mysqli->close();
		return [
			'services' => $services,
			'wire'     => $wire,
			'apply'    => $apply,
			'undo'     => $undo,
		];
	}

	public function test_a_lost_reply_to_the_undo_is_reconciled_by_its_cleanup_on_a_new_session(): void {
		$this->mysql_only();
		[ 'services' => $services, 'wire' => $wire, 'apply' => $apply, 'undo' => $undo ] = $this->lost_undo_reply();
		++$wire['request'];
		$undone = self::advance( $services['runner'], $undo );
		self::assertSame( JobState::Succeeded, $undone->state, $undone->error?->message ?? '' );
		self::assertSame( 'undone', $undone->result['database_generation'] );
		$owner = $services['jobs']->get( $apply->id );
		self::assertNotNull( $owner );
		self::assertSame( 'undone', $owner->data['database_generation'] );
		self::assertSame( $undone->data['database_swapping_at'] + DatabaseGeneration::WINDOW, $owner->data['retained_until'] );
		self::assertArrayNotHasKey( 'database_undo_attempt', $owner->data );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_the_heartbeat_reconciles_an_undo_whose_worker_gave_up_after_a_lost_reply(): void {
		$this->mysql_only();
		[ 'services' => $services, 'wire' => $wire, 'apply' => $apply, 'undo' => $undo ] = $this->lost_undo_reply();
		$wire['down'] = true;
		++$wire['request'];
		$waiting = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $waiting );
		self::assertFalse( $waiting->state->is_terminal(), 'An unreachable server keeps the cleanup waiting.' );
		$services['clock']->seconds += 601;
		$ended                       = self::advance( $services['runner'], $undo );
		self::assertSame( JobState::Cancelled, $ended->state );
		self::assertSame( 'applied', $services['jobs']->get( $apply->id )?->data['database_generation'] );
		// The server returns after the original window: the heartbeat records the committed undo.
		$wire['down'] = false;
		++$wire['request'];
		$services['clock']->seconds = $apply->result['retained_until'] + 1;
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 10 ) );
		$owner = $services['jobs']->get( $apply->id );
		self::assertNotNull( $owner );
		self::assertSame( 'undone', $owner->data['database_generation'] );
		self::assertSame( $ended->data['database_swapping_at'] + DatabaseGeneration::WINDOW, $owner->data['retained_until'] );
		$worker = $services['jobs']->get( $undo->id );
		self::assertNotNull( $worker );
		self::assertSame( 'undone', $worker->result['database_generation'] ?? null );
		self::assertStringContainsString( 'the heartbeat recorded it', implode( ' ', $worker->warnings ) );
		// The replaced generation expires after its own window.
		$services['clock']->seconds = $owner->data['retained_until'] + 1;
		for ( $i = 0; $i < 16; ++$i ) {
			if ( ! isset( $services['jobs']->get( $apply->id )?->data['database_owner'] ) ) {
				break;
			}
			$services['changes']->expire( false, microtime( true ) + 1 );
		}
		self::assertArrayNotHasKey( 'database_owner', $services['jobs']->get( $apply->id )?->data ?? [ 'database_owner' => true ] );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	/** @return iterable<string, array{string}> */
	public static function unwritable(): iterable {
		yield 'the undo job' => [ 'undo' ];
		yield 'the apply job' => [ 'apply' ];
	}

	/**
	 * The heartbeat records a lost undo on both jobs even when it cannot write one of them
	 * the first time; the next heartbeat repeats the recovery and warns once.
	 *
	 * @param 'undo'|'apply' $locked Job whose directory is read-only during the first heartbeat.
	 */
	#[DataProvider( 'unwritable' )]
	public function test_the_recovery_of_a_lost_undo_survives_a_failed_save( string $locked ): void {
		$this->mysql_only();
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Directory permissions do not bind root.' );
		}
		[ 'services' => $services, 'wire' => $wire, 'apply' => $apply, 'undo' => $undo ] = $this->lost_undo_reply();
		$wire['down'] = true;
		++$wire['request'];
		$services['runner']->tick( 0.08 );
		$services['clock']->seconds += 601;
		$ended                       = self::advance( $services['runner'], $undo );
		self::assertSame( JobState::Cancelled, $ended->state );
		$wire['down'] = false;
		++$wire['request'];
		$services['clock']->seconds = $apply->result['retained_until'] + 1;
		$directory                  = $services['jobs']->directory( 'undo' === $locked ? $ended : $apply );
		chmod( $directory, 0500 );
		try {
			$services['changes']->expire( false, microtime( true ) + 10 );
			self::fail( 'The heartbeat saved a job into a read-only directory.' );
		} catch ( StorageFailed ) {
			$owner = $services['jobs']->get( $apply->id );
			self::assertNotNull( $owner );
			self::assertSame( 'applied', $owner->data['database_generation'], 'The owner keeps the attempt until it is recorded.' );
			self::assertArrayHasKey( 'database_undo_attempt', $owner->data );
		} finally {
			chmod( $directory, 0700 );
		}
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 10 ) );
		$owner  = $services['jobs']->get( $apply->id );
		$worker = $services['jobs']->get( $undo->id );
		self::assertNotNull( $owner );
		self::assertNotNull( $worker );
		self::assertSame( 'undone', $owner->data['database_generation'] );
		self::assertArrayNotHasKey( 'database_undo_attempt', $owner->data );
		self::assertSame( $ended->data['database_swapping_at'] + DatabaseGeneration::WINDOW, $owner->data['retained_until'] );
		self::assertSame( 'undone', $worker->result['database_generation'] ?? null );
		self::assertSame( $owner->data['retained_until'], $worker->result['retained_until'] ?? null );
		self::assertCount( 1, array_filter( $worker->warnings, static fn ( string $warning ): bool => str_contains( $warning, 'the heartbeat recorded it' ) ) );
	}

	/** Rebuilds a table as OPTIMIZE TABLE does for InnoDB, which assigns it a new TABLE_ID. */
	private function optimize( string $table ): string {
		$name   = trim( $table, '`' );
		$before = ( new SwapCatalog( $this->direct ) )->identities( ( new SwapCatalog( $this->direct ) )->facts(), [ $name ] )[ $name ] ?? null;
		$this->db->rows( 'OPTIMIZE TABLE `' . $name . '`' );
		$after = ( new SwapCatalog( $this->direct ) )->identities( ( new SwapCatalog( $this->direct ) )->facts(), [ $name ] )[ $name ] ?? null;
		self::assertNotNull( $after );
		self::assertNotSame( $before, $after, 'OPTIMIZE TABLE is expected to renumber an InnoDB table.' );
		return $after;
	}

	/**
	 * Runs a reviewed undo of the given apply to its end.
	 *
	 * @param array{changes:DatabaseChanges,runner:Runner} $services Job services.
	 */
	private static function undo( array $services, Job $apply ): Job {
		$review = $services['changes']->preview_undo( $apply->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		return self::advance( $services['runner'], $services['changes']->start_undo( $apply->id, 1, $review['digest'] ) );
	}

	/** Expires the generations of one owner as the heartbeat would, after its window. */
	private static function expire_all( array $services, Job $owner ): Job {
		for ( $i = 0; $i < 16; ++$i ) {
			$job = $services['jobs']->get( $owner->id );
			self::assertNotNull( $job );
			if ( ! isset( $job->data['database_owner'] ) ) {
				return $job;
			}
			$services['changes']->expire( false, microtime( true ) + 2 );
		}
		self::fail( 'The generation did not expire.' );
	}

	public function test_an_undo_binds_to_a_live_table_that_was_optimized_after_the_apply(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::advance( $services['runner'], self::before_swap( $services ) );
		$this->db->execute( "INSERT INTO wp_posts VALUES (77,'after-apply')" );
		$rebuilt = $this->optimize( 'wp_posts' );
		$undone  = self::undo( $services, $applied );
		self::assertSame( JobState::Succeeded, $undone->state, $undone->error?->message ?? '' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		// The optimized table is retained under its new identity and expires after the window.
		$owner    = $services['jobs']->get( $applied->id );
		$plan     = DatabaseGeneration::load( $this->direct, $owner )->exchange();
		$number   = array_search( 'wp_posts', array_column( $plan->document['pairs'], 'name' ), true );
		$retained = $plan->owned->shadow( $number );
		self::assertSame( $rebuilt, $plan->document['pairs'][ $number ]['after'] );
		self::assertSame( 'after-apply', $this->db->rows( 'SELECT title FROM `' . $retained . '` WHERE id=77' )[0]['title'] );
		$services['clock']->seconds = $owner->data['retained_until'] + 1;
		self::assertArrayNotHasKey( 'database_rebuilt', self::expire_all( $services, $applied )->data );
		self::assertFalse( $this->present( $retained ) );
	}

	public function test_a_rebuilt_witness_is_recognised_for_undo_and_expiry(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::advance( $services['runner'], self::before_swap( $services ) );
		$plan     = DatabaseGeneration::load( $this->direct, $applied )->exchange();
		$witness  = $plan->owned->marker( 'applied' );
		$this->optimize( $witness );
		self::assertTrue( $services['changes']->preview_undo( $applied->id, 1 )['applicable'], 'A rebuilt witness does not cost the undo.' );
		// Without an undo the heartbeat recognises the witness and expires the generation.
		$services['clock']->seconds = $applied->data['retained_until'] + 1;
		$expired                    = self::expire_all( $services, $applied );
		self::assertContains( 'database_exchange_rebuilt', array_column( array_column( $services['jobs']->log( $expired )->read( 20 ), 'context' ), 'code' ) );
		self::assertFalse( $this->present( $witness ), 'The witness is dropped last under its new identity.' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_rebuilt_retained_table_refuses_the_undo_and_is_kept_and_reported_at_expiry(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::advance( $services['runner'], self::before_swap( $services ) );
		$retained = trim( $this->holder( $applied, 'wp_posts', 'retained' ), '`' );
		$this->optimize( $retained );
		$review = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertFalse( $review['applicable'] );
		self::assertContains( 'database_exchange_rebuilt', $review['blockers'] );
		$services['clock']->seconds = $applied->data['retained_until'] + 1;
		$expired                    = self::expire_all( $services, $applied );
		self::assertSame( [ $retained ], $expired->data['database_rebuilt'] ?? null );
		self::assertStringContainsString( $retained, implode( ' ', $expired->warnings ) );
		self::assertTrue( $this->present( $retained ), 'An object whose identity is not proven is never dropped.' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM `' . $retained . '`' )[0]['title'] );
		self::assertSame( [ $retained ], array_values( array_filter( $this->private_tables(), static fn ( string $name ): bool => str_starts_with( $name, '_bfr_r_' . $applied->data['database_owner']['token'] ) ) ) );
	}

	public function test_a_retained_table_rebuilt_while_expiry_runs_over_several_ticks_is_reported(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::advance( $services['runner'], self::before_swap( $services ) );
		$plan     = DatabaseGeneration::load( $this->direct, $applied )->exchange();
		$replaced = array_keys( array_filter( $plan->document['pairs'], static fn ( array $pair ): bool => null !== $pair['before'] ) );
		self::assertGreaterThan( 1, count( $replaced ) );
		$last                       = $plan->owned->retained( max( $replaced ) );
		$services['clock']->seconds = $applied->data['retained_until'] + 1;
		// A spent tick drops one table and stops.
		self::assertFalse( $services['changes']->expire( false, microtime( true ) - 1 ) );
		$started = $services['jobs']->get( $applied->id );
		self::assertNotNull( $started );
		self::assertSame( 'applied', $started->data['database_cleanup_generation'] ?? null );
		self::assertArrayNotHasKey( 'database_rebuilt', $started->data );
		self::assertTrue( $this->present( $last ) );
		$this->optimize( $last );
		$expired = self::expire_all( $services, $applied );
		self::assertSame( [ $last ], $expired->data['database_rebuilt'] ?? null );
		self::assertStringContainsString( $last, implode( ' ', $expired->warnings ) );
		self::assertTrue( $this->present( $last ), 'An object whose identity is not proven is never dropped.' );
		self::assertSame( [ $last ], array_values( array_filter( $this->private_tables(), static fn ( string $name ): bool => str_starts_with( $name, '_bfr_r_' . $applied->data['database_owner']['token'] ) ) ) );
	}

	public function test_a_batch_beyond_max_allowed_packet_is_refused_before_it_is_sent(): void {
		$this->db->execute( 'CREATE TABLE wp_big (id INT PRIMARY KEY, v LONGTEXT) ENGINE=InnoDB' );
		$this->db->execute( "INSERT INTO wp_big VALUES (1, REPEAT('x', 1100000))" );
		$directory = $this->directory . '/big';
		mkdir( $directory );
		foreach ( ( new DatabaseDump( $this->db, $directory . '/state', 'wp_', [], 1767225600 ) )->files() as $file ) {
			$source = ( $file->source )( null );
			$fp     = fopen( $directory . '/' . $file->name, 'wb' );
			for ( $bytes = $source->read( 65536 ); '' !== $bytes; $bytes = $source->read( 65536 ) ) {
				fwrite( $fp, $bytes );
			}
			fclose( $fp );
		}
		$recorded = (string) file_get_contents( $directory . '/manifest.json' );
		$manifest = Manifest::parse( $recorded, 'wp_' );
		// A manifest of an earlier version, or one that left out how the tables were read to
		// stay within 2 MiB, records no largest statement.
		$data = json_decode( $recorded, true, flags: JSON_THROW_ON_ERROR );
		foreach ( $data['tables'] as &$table ) {
			unset( $table['key'], $table['snapshot'], $table['restarts'], $table['largest_statement'] );
		}
		unset( $table );
		$earlier  = Manifest::parse( json_encode( $data, JSON_THROW_ON_ERROR ), 'wp_' );
		$big      = array_search( 'wp_big', array_column( $manifest->tables, 'name' ), true );
		$original = $this->admin->rows( 'SELECT @@GLOBAL.max_allowed_packet AS packet' )[0]['packet'];
		self::assertIsInt( $big );
		self::assertGreaterThan( 1100000, $manifest->reads[ $big ]['largest_statement'] ?? 0 );
		self::assertMatchesRegularExpression( '/\A[0-9]+\z/', (string) $original );
		$this->admin->execute( 'SET GLOBAL max_allowed_packet=1048576' );
		try {
			$small = MysqliConnection::connect( $this->database ); // The limit applies to sessions opened after the change.
			self::assertNotNull( $small );
			$session = new Direct( $small->mysqli );
			// The dump recorded its largest statement: the import stops before its first one.
			$importer = new TableImporter( $session, $manifest, $directory, bin2hex( random_bytes( 16 ) ) );
			try {
				$importer->tick( 16 );
				self::fail( 'The import of a dump with a statement beyond the packet limit began.' );
			} catch ( DatabaseFailed $refused ) {
				self::assertSame( 'database_restore_packet_limit', $refused->context()['code'] ?? null, $refused->getMessage() );
				self::assertSame( 'wp_big', $refused->context()['table'] ?? null );
			}
			self::assertSame( [], $session->rows( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=' . self::text( $importer->tables->progress() ) ), 'Not even the progress table was created.' );
			$importer = new TableImporter( $session, $earlier, $directory, bin2hex( random_bytes( 16 ) ) );
			try {
				for ( $i = 0; $i < 100; ++$i ) {
					$importer->tick( 16 );
				}
				self::fail( 'The oversized batch was sent.' );
			} catch ( DatabaseFailed $refused ) {
				self::assertSame( 'database_restore_packet', $refused->context()['code'] ?? null, $refused->getMessage() );
			}
			self::assertSame( [ [ 'ok' => '1' ] ], $session->rows( 'SELECT 1 AS ok' ), 'The session is intact: the batch was never sent.' );
		} finally {
			$this->admin->execute( 'SET GLOBAL max_allowed_packet=' . $original );
		}
	}

	public function test_settings_that_break_the_exchange_are_preflight_blockers_named_after_them(): void {
		$this->mysql_only();
		$catalog  = new SwapCatalog( $this->direct );
		$settings = [ 'innodb_table_locks', 'binlog_format', 'wsrep_on' ];
		self::assertSame( [], array_values( array_intersect( $catalog->inspect( [ 'wp_posts' ] )['blockers'], $settings ) ) );
		$this->db->execute( 'SET SESSION innodb_table_locks=0' );
		self::assertContains( 'innodb_table_locks', $catalog->inspect( [ 'wp_posts' ] )['blockers'] );
		$this->db->execute( 'SET SESSION innodb_table_locks=1' );
		$plan   = $this->prepared();
		$binary = 'ON' === ( $this->db->rows( "SHOW VARIABLES LIKE 'log_bin'" )[0]['Value'] ?? 'OFF' );
		// A privileged session may choose statement-based logging, as the account of this suite can.
		$this->db->execute( "SET SESSION binlog_format='STATEMENT'" );
		$blockers = $catalog->inspect( [ 'wp_posts' ] )['blockers'];
		if ( ! $binary ) {
			self::assertNotContains( 'binlog_format', $blockers );
			return;
		}
		self::assertContains( 'binlog_format', $blockers );
		try {
			( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
			self::fail( 'The exchange ran under statement-based logging.' );
		} catch ( DatabaseFailed ) {
			self::assertSame( 'prepared', ( new TableExchange( $this->direct ) )->status( $plan ) );
			self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		}
		$this->db->execute( "SET SESSION binlog_format='ROW'" );
	}

	public function test_expiry_needs_innodb_table_locks_but_not_the_settings_that_only_the_exchange_needs(): void {
		$this->mysql_only();
		$plan     = $this->prepared();
		$exchange = new TableExchange( $this->direct );
		$exchange->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
		$private = $this->private_tables();
		self::assertNotSame( [], $private );
		// Every DROP of a private table runs under the write barrier of the exchange.
		$this->db->execute( 'SET SESSION innodb_table_locks=0' );
		try {
			$exchange->clean( $plan, 'applied', 0, microtime( true ) + 15 );
			self::fail( 'Expiry dropped private tables without InnoDB table locks.' );
		} catch ( DatabaseFailed ) {
			self::assertSame( $private, $this->private_tables() );
		} finally {
			$this->db->execute( 'SET SESSION innodb_table_locks=1' );
		}
		// Statement-based logging only breaks the exchange's copy into AUTO_INCREMENT tables.
		$binary = 'ON' === ( $this->db->rows( "SHOW VARIABLES LIKE 'log_bin'" )[0]['Value'] ?? 'OFF' );
		if ( $binary ) {
			$this->db->execute( "SET SESSION binlog_format='STATEMENT'" );
			self::assertContains( 'binlog_format', ( new SwapCatalog( $this->direct ) )->settings() );
		}
		try {
			self::assertSame( count( $plan->document['pairs'] ) + 1, $exchange->clean( $plan, 'applied', 0, microtime( true ) + 15 ) );
		} finally {
			if ( $binary ) {
				$this->db->execute( "SET SESSION binlog_format='ROW'" );
			}
		}
		self::assertSame( [], $this->private_tables() );
	}

	public function test_durable_jobs_keep_the_recovery_window_through_pruning_and_expire_only_private_generations(): void {
		$this->mysql_only();
		$site     = $this->directory . '/site';
		$flushes  = 0;
		$services = $this->services(
			refresh: static function () use ( &$flushes, $site ): void {
				self::assertFileExists( $site . '/.maintenance' );
				++$flushes;
			}
		);
		[ 'changes' => $changes, 'runner' => $runner, 'jobs' => $jobs, 'staging' => $staging, 'clock' => $clock, 'source' => $source, 'files' => $files ] = $services;
		$finish  = static function ( Job $queued ) use ( $runner, $site ): Job {
			for ( $i = 0; $i < 100; ++$i ) {
				$job = $runner->tick( 0.08 )->job;
				self::assertNotNull( $job );
				self::assertSame( $queued->id, $job->id );
				if ( $job->state->is_terminal() ) {
					self::assertSame( JobState::Succeeded, $job->state, $job->error?->message ?? '' );
					self::assertFileDoesNotExist( $site . '/.maintenance' );
					return $job;
				}
			}
			self::fail( 'Database job failed to finish.' );
		};
		$preview = $changes->preview( $source->id, 1 );
		self::assertTrue( $preview['applicable'], implode( ',', $preview['blockers'] ) );
		self::assertFalse( $changes->preview( $source->id, 2 )['applicable'] );
		$queued          = $changes->start_apply( $source->id, 1, $preview['digest'] );
		$clock->seconds += 3601;
		try {
			$staging->remove( $source->id, microtime( true ) + 1 );
			self::fail( 'The active database apply lost its staging pin.' );
		} catch ( JobConflict ) {
			self::assertDirectoryExists( $files );
		}
		$apply = $finish( $queued );
		self::assertSame( 'applied', $apply->result['database_generation'] );
		self::assertSame( 1, $flushes );
		self::assertCount( 1, $changes->undoable() );
		self::assertCount( 5, DatabaseGeneration::exclusions( $this->direct, $apply ) );
		self::assertTrue( $staging->remove( $source->id, microtime( true ) + 2 ) );
		$clock->seconds += 1;
		$backup          = $jobs->create( JobType::Backup, 'schedule', $clock->seconds );
		$backup->state   = JobState::Succeeded;
		$jobs->save( $backup );
		$jobs->prune( 1, $clock->seconds );
		self::assertNotNull( $jobs->get( $apply->id ) );
		$undo = $changes->preview_undo( $apply->id, 1 );
		self::assertTrue( $undo['applicable'], implode( ',', $undo['blockers'] ) );
		$queued          = $changes->start_undo( $apply->id, 1, $undo['digest'] );
		$clock->seconds += 86401;
		self::assertTrue( $changes->expire( false, microtime( true ) + 2 ) );
		$undone = $finish( $queued );
		self::assertSame( 'undone', $undone->result['database_generation'] );
		self::assertSame( 2, $flushes );
		self::assertSame( [], $changes->undoable() );
		self::assertTrue( $changes->expire( false, microtime( true ) + 2 ) );
		self::assertCount( 6, DatabaseGeneration::exclusions( $this->direct, $jobs->get( $apply->id ) ) );
		$clock->seconds += 86401;
		// Short ticks, each of which drops a few tables; the search for what is left, which comes
		// last, begins only in a tick with time left (DatabaseGeneration::clean()).
		for ( $i = 0; $i < 16; ++$i ) {
			if ( ! isset( $jobs->get( $apply->id )->data['database_owner'] ) ) {
				break;
			}
			$changes->expire( false, microtime( true ) + ( $i < 4 ? 0.01 : 0.5 ) );
		}
		self::assertArrayNotHasKey( 'database_owner', $jobs->get( $apply->id )->data );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_site_account_with_only_the_documented_grants_can_apply_undo_and_expire(): void {
		$this->mysql_only();
		$user = 'bfr_grants_' . bin2hex( random_bytes( 5 ) );
		$host = $this->admin->rows( "SELECT SUBSTRING_INDEX(USER(), '@', -1) AS host" )[0]['host'];
		self::assertMatchesRegularExpression( '/\A[A-Za-z0-9.:-]+\z/', $host );
		$account   = "'" . $user . "'@'" . $host . "'";
		$password  = bin2hex( random_bytes( 24 ) );
		$endpoint  = getenv( 'BFR_TEST_MYSQL_HOST' );
		$endpoint  = is_string( $endpoint ) && '' !== $endpoint ? $endpoint : 'localhost';
		$connect   = fn (): Direct => new Direct( new \mysqli( $endpoint, $user, $password, $this->database ) );
		$wildcards = '0' === $this->admin->rows( 'SELECT @@GLOBAL.partial_revokes AS enabled' )[0]['enabled'];
		$scope     = $wildcards ? str_replace( '_', '\\_', $this->database ) : $this->database;
		$this->admin->execute( 'CREATE USER ' . $account . " IDENTIFIED BY '" . $password . "'" );
		try {
			$this->admin->execute( 'GRANT ' . implode( ', ', SwapCatalog::PRIVILEGES ) . ' ON `' . $scope . '`.* TO ' . $account );
			$names        = array_column( $this->manifest->tables, 'name' );
			$this->direct = $connect();
			$missing      = ( new SwapCatalog( $this->direct ) )->inspect( $names );
			self::assertSame( [ 'PROCESS' ], $missing['missing_privileges'] );
			self::assertSame( [ 'dictionary_privilege' ], $missing['blockers'] );
			// Without PROCESS the Performance Schema lists only this account's sessions, so the
			// list cannot be shown to hold every connection while another account is connected.
			$peer    = $connect();
			$catalog = new SwapCatalog( $this->direct );
			self::assertNull( $catalog->sessions( $this->database ) );
			unset( $peer );

			// Rehearsal completes even without access to the native InnoDB dictionary.
			$this->importer = new TableImporter( $this->direct, $this->manifest, $this->directory, bin2hex( random_bytes( 16 ) ) );
			for ( $i = 0; $i < 100; ++$i ) {
				$progress = $this->importer->tick( 16 );
				if ( $progress['done'] ) {
					break;
				}
			}
			self::assertTrue( $progress['done'] );
			$this->admin->execute( 'GRANT PROCESS ON *.* TO ' . $account );
			$this->direct = $connect(); // Global privileges take effect on a new connection.
			$catalog      = new SwapCatalog( $this->direct );
			self::assertSame( [], $catalog->inspect( $names )['blockers'] );
			$peer     = $connect();
			$sessions = $catalog->sessions( $this->database );
			self::assertNotNull( $sessions, 'With PROCESS the list is shown to hold every connection.' );
			self::assertContains( $peer->rows( 'SELECT CONNECTION_ID() AS id' )[0]['id'], $sessions );
			unset( $peer );
			$this->db->execute( 'CREATE VIEW reporting_posts AS SELECT title FROM wp_posts' );
			self::assertContains( 'SHOW VIEW', $catalog->inspect( $names )['missing_privileges'] );
			$this->admin->execute( 'GRANT SHOW VIEW ON `' . $scope . '`.* TO ' . $account );
			$this->direct = $connect();
			self::assertContains( 'live_views', ( new SwapCatalog( $this->direct ) )->inspect( $names )['blockers'] );
			$this->db->execute( 'DROP VIEW reporting_posts' );
			$this->admin->execute( 'REVOKE SHOW VIEW ON `' . $scope . '`.* FROM ' . $account );
			$this->direct = $connect();
			$plan         = $this->prepared();
			$this->admin->execute( 'REVOKE TRIGGER ON `' . $scope . '`.* FROM ' . $account );
			$worker = new TableExchange( $connect() );
			try {
				$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
				self::fail( 'The apply accepted a grant revoked after confirmation.' );
			} catch ( DatabaseFailed ) {
				self::assertSame( 'prepared', $worker->status( $plan ) );
				self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
			}
			$this->admin->execute( 'GRANT TRIGGER ON `' . $scope . '`.* TO ' . $account );
			$worker = new TableExchange( $connect() );
			$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
			self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
			$worker->review_undo( $plan, 1 );
			$worker->run( $plan, 1, true, self::continuity(), self::no_copies( ... ) );
			self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
			$end = count( $plan->document['pairs'] ) + 1;
			self::assertSame( $end, $worker->clean( $plan, 'undone', 0, microtime( true ) + 15 ) );

			if ( $wildcards ) {
				// Multiple overlapping wildcard GRANTs do not add up to a broader grant.
				$overlap = substr( $scope, 0, -1 ) . '%';
				$this->admin->execute( 'GRANT SELECT ON `' . $overlap . '`.* TO ' . $account );
				self::assertContains( 'TRIGGER', ( new SwapCatalog( $connect() ) )->inspect( $names )['missing_privileges'] );
			}
		} finally {
			$this->admin->execute( 'DROP USER ' . $account );
		}
	}

	public function test_a_target_view_created_after_approval_blocks_the_exchange(): void {
		$this->mysql_only();
		$plan = $this->prepared();
		$this->db->execute( 'CREATE VIEW reporting_posts AS SELECT title FROM wp_posts' );
		self::assertContains( 'live_views', ( new SwapCatalog( $this->direct ) )->inspect( [ 'wp_posts' ] )['blockers'] );
		try {
			( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
			self::fail( 'The exchange ignored a dependent destination view.' );
		} catch ( DatabaseFailed ) {
			self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM reporting_posts' )[0]['title'] );
			self::assertSame( 'prepared', ( new TableExchange( $this->direct ) )->status( $plan ) );
		}
	}

	/**
	 * The private options table of a generation: the import that an apply brings live, or for
	 * 'retained' the earlier generation that an undo brings back.
	 *
	 * @param 'shadow'|'retained' $which Generation.
	 */
	private static function private_options( ExchangePlan $plan, string $which = 'shadow' ): string {
		$number = array_search( 'wp_options', array_column( $plan->document['pairs'], 'name' ), true );
		self::assertIsInt( $number );
		return 'shadow' === $which ? $plan->owned->shadow( $number ) : $plan->owned->retained( $number );
	}

	/** Sets one option in a private table of the exchange. */
	private function private_option( string $table, string $name, string $value ): void {
		$this->db->execute( 'UPDATE `' . $table . '` SET option_value=' . self::text( $value ) . ' WHERE option_name=' . self::text( $name ) );
		self::assertSame( 1, $this->db->mysqli->affected_rows, $name );
	}

	/**
	 * What an account may do under the live roles, as WordPress computes it from the stored values.
	 *
	 * @param list<string> $capabilities Capabilities to check.
	 * @return list<string> Those it lacks.
	 */
	private function lacks( int $user, array $capabilities ): array {
		$own = $this->db->rows( "SELECT meta_value FROM wp_usermeta WHERE user_id=$user AND meta_key='wp_capabilities'" )[0]['meta_value'] ?? null;
		return RoleMap::parse( $this->options()['wp_user_roles'] )->missing( RoleMap::own( $own ), $capabilities );
	}

	public function test_the_finding_a_restore_brings_back_the_backups_roles_plugins_and_events_and_its_undo_the_sites(): void {
		$this->mysql_only();
		$live     = $this->options();
		$events   = [];
		$services = $this->services(
			refresh: function () use ( &$events ): void {
				// Called after the exchange, in maintenance: WordPress reads the event list that is now live.
				$events[] = $this->options()['cron'];
			}
		);
		// After the backup, the subscriber role gained manage_options and edit_users and a plugin was activated.
		self::assertSame( [], $this->lacks( 2, [ 'manage_options', 'edit_users' ] ) );
		$review = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		self::assertSame( [ 'site_address', 'database_version', 'cron_lock', 'plugin_data', 'administrator' ], $review['kept'] );
		self::assertSame( [ 'roles', 'active_plugins', 'scheduled_events' ], $review['restored'] );
		self::assertSame(
			[
				'entry' => self::OWN,
				'added' => true,
			],
			$review['plugin']
		);
		self::assertSame(
			[
				[
					'plugin' => self::LATER_PLUGIN,
					'file'   => true,
				],
			],
			$review['plugins']['deactivated']['entries']
		);
		self::assertSame(
			[
				[
					'plugin' => self::SNAPSHOT_PLUGIN,
					'file'   => false,
				],
			],
			$review['plugins']['activated']['entries']
		);
		self::assertSame( [ 'subscriber' ], array_column( $review['roles']['entries'], 'role' ) );
		self::assertSame( [ 'edit_users', 'manage_options' ], $review['roles']['entries'][0]['removed']['entries'] );
		self::assertSame( [], $review['missing_capabilities'] );
		$applied = self::advance( $services['runner'], $services['changes']->start_apply( $services['source']->id, 1, $review['digest'] ) );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		$restored = $this->options();
		// Every restored account has the backup's roles: the subscriber's injected capabilities are gone.
		self::assertSame( serialize( WordPressRoles::defaults() ), $restored['wp_user_roles'] );
		self::assertSame( [ 'manage_options', 'edit_users' ], $this->lacks( 2, [ 'manage_options', 'edit_users' ] ) );
		self::assertSame( [], $this->lacks( 1, [ 'manage_options', ...WordPressRoles::DATABASE ] ) );
		// The plugin activated after the backup is inactive; this plugin was added to the backup's list.
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $restored['active_plugins'] );
		// The backup's events are live, without the heartbeat, when WordPress refreshes after the exchange.
		self::assertSame( self::events( 'snapshot_event' ), $restored['cron'] );
		self::assertSame( [ self::events( 'snapshot_event' ) ], $events );
		foreach ( [ 'home', 'siteurl', 'db_version', '_transient_doing_cron', 'backups_for_restic_settings', '_transient_backups_for_restic_probe' ] as $kept ) {
			self::assertSame( $live[ $kept ], $restored[ $kept ], $kept );
		}
		self::assertSame( 'snapshot-page', $restored['front_page'] );
		self::assertSame( 'live-sessions', $this->db->rows( "SELECT meta_value FROM wp_usermeta WHERE user_id=1 AND meta_key='session_tokens'" )[0]['meta_value'] );

		// The undo shows and brings back the earlier generation's own roles, plugins and events.
		$services['clock']->seconds += 10;
		$undo                        = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertTrue( $undo['applicable'], implode( ',', $undo['blockers'] ) );
		self::assertSame( $review['kept'], $undo['kept'] );
		self::assertFalse( $undo['plugin']['added'] );
		self::assertSame( [ self::SNAPSHOT_PLUGIN ], array_column( $undo['plugins']['deactivated']['entries'], 'plugin' ) );
		self::assertSame( [ self::LATER_PLUGIN ], array_column( $undo['plugins']['activated']['entries'], 'plugin' ) );
		self::assertSame( [ 'edit_users', 'manage_options' ], $undo['roles']['entries'][0]['added']['entries'] );
		$undone = self::advance( $services['runner'], $services['changes']->start_undo( $applied->id, 1, $undo['digest'] ) );
		self::assertSame( JobState::Succeeded, $undone->state, $undone->error?->message ?? '' );
		$back = $this->options();
		foreach ( [ 'wp_user_roles', 'active_plugins', 'cron', 'front_page', 'home', 'backups_for_restic_settings' ] as $name ) {
			self::assertSame( $live[ $name ], $back[ $name ], $name );
		}
		self::assertSame( [ self::events( 'snapshot_event' ), self::events( 'live_event', 'backups_for_restic_heartbeat' ) ], $events );
	}

	public function test_this_plugin_is_added_once_on_the_private_target_and_never_after_the_exchange(): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$worker = new TableExchange( $this->direct );
		$shadow = self::private_options( $plan );
		// The exchange refuses a generation that would leave this plugin inactive.
		try {
			$worker->run( $plan, 1, false, self::continuity( self::OWN ), self::no_copies( ... ) );
			self::fail( 'The exchange brought live a list of active plugins without this plugin.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_plugins_invalid', $refused->context()['code'] ?? null );
			self::assertSame( 'prepared', $worker->status( $plan ) );
		}
		self::assertTrue( $worker->activate( $plan, false, self::continuity( self::OWN ), self::no_copies( ... ) ) );
		self::assertFalse( $worker->activate( $plan, false, self::continuity( self::OWN ), self::no_copies( ... ) ) );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $this->options( $shadow )['active_plugins'] );
		// A list that has this plugin already stays as the backup stored it.
		$listed = serialize(
			[
				2 => self::OWN,
				5 => self::SNAPSHOT_PLUGIN,
			]
		);
		$this->private_option( $shadow, 'active_plugins', $listed );
		self::assertFalse( $worker->activate( $plan, false, self::continuity( self::OWN ), self::no_copies( ... ) ) );
		self::assertSame( $listed, $this->options( $shadow )['active_plugins'] );
		self::assertSame( serialize( [ self::OWN, self::LATER_PLUGIN ] ), $this->options()['active_plugins'], 'The live list is not touched before the exchange.' );
		$worker->run( $plan, 1, false, self::continuity( self::OWN ), self::no_copies( ... ) );
		self::assertSame( $listed, $this->options()['active_plugins'] );
		// Once the generation is live, nothing is written to it from here.
		$this->option( 'active_plugins', serialize( [ self::SNAPSHOT_PLUGIN ] ) );
		self::assertFalse( $worker->activate( $plan, false, self::continuity( self::OWN ), self::no_copies( ... ) ) );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN ] ), $this->options()['active_plugins'] );
		// The undo adds it to the earlier generation, which has it already.
		self::assertFalse( $worker->activate( $plan, true, self::continuity( self::OWN ), self::no_copies( ... ) ) );
		$retained = self::private_options( $plan, 'retained' );
		$this->private_option( $retained, 'active_plugins', serialize( [ self::LATER_PLUGIN ] ) );
		self::assertTrue( $worker->activate( $plan, true, self::continuity( self::OWN ), self::no_copies( ... ) ) );
		self::assertSame( serialize( [ self::LATER_PLUGIN, self::OWN ] ), $this->options( $retained )['active_plugins'] );
		$worker->run( $plan, 1, true, self::continuity( self::OWN ), self::no_copies( ... ) );
		self::assertSame( serialize( [ self::LATER_PLUGIN, self::OWN ] ), $this->options()['active_plugins'] );
	}

	public function test_this_plugin_is_never_written_into_a_replaced_private_table(): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$shadow = self::private_options( $plan );
		$this->db->execute( 'RENAME TABLE `' . $shadow . '` TO moved_shadow' );
		$this->db->execute( 'CREATE TABLE `' . $shadow . '` LIKE moved_shadow' );
		$this->db->execute( 'INSERT INTO `' . $shadow . '` SELECT * FROM moved_shadow' );
		try {
			( new TableExchange( $this->direct ) )->activate( $plan, false, self::continuity( self::OWN ), self::no_copies( ... ) );
			self::fail( 'This plugin was written into a table that replaced the private one.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertStringContainsString( 'replaced', $refused->getMessage() );
		}
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN ] ), $this->options( $shadow )['active_plugins'] );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN ] ), $this->options( 'moved_shadow' )['active_plugins'] );
	}

	public function test_an_administrator_whom_the_other_roles_leave_without_a_capability_is_refused_at_review_and_exchange(): void {
		$this->mysql_only();
		// The approving account has a role that only the running site defines.
		$this->option(
			'wp_user_roles',
			serialize(
				WordPressRoles::with( 'subscriber', [ 'manage_options', 'edit_users' ] ) + [
					'site_owner' => [
						'name'         => 'Site owner',
						'capabilities' => array_fill_keys( [ 'read', 'manage_options', ...WordPressRoles::DATABASE ], true ),
					],
				]
			)
		);
		$this->db->execute( 'UPDATE wp_usermeta SET meta_value=' . self::text( serialize( [ 'site_owner' => true ] ) ) . " WHERE user_id=1 AND meta_key='wp_capabilities'" );
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertFalse( $review['applicable'] );
		self::assertContains( 'database_admin_capabilities', $review['blockers'] );
		self::assertSame( [ 'manage_options', 'edit_users', 'promote_users', 'update_core' ], $review['missing_capabilities'] );
		self::assertSame( [ 'site_owner', 'subscriber' ], array_column( $review['roles']['entries'], 'role' ) );
		self::assertSame( 'removed', $review['roles']['entries'][0]['change'] );
		try {
			$services['changes']->start_apply( $services['source']->id, 1, $review['digest'] );
			self::fail( 'A review with a capability blocker was confirmed.' );
		} catch ( JobConflict $refused ) {
			self::assertSame( 'database_exchange_changed', $refused->context()['code'] ?? null );
		}
	}

	public function test_a_generation_that_would_leave_the_administrator_without_a_capability_is_refused_before_the_exchange(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = self::before_swap( $services );
		// The import that would become live: its administrator role lost two capabilities.
		$plan  = DatabaseGeneration::load( $this->direct, $job )->exchange();
		$roles = WordPressRoles::defaults();
		unset( $roles['administrator']['capabilities']['update_core'], $roles['administrator']['capabilities']['promote_users'] );
		$this->private_option( self::private_options( $plan ), 'wp_user_roles', serialize( $roles ) );
		$failed = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $failed->state );
		self::assertSame( 'database_admin_capabilities', $failed->error?->code );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( serialize( WordPressRoles::with( 'subscriber', [ 'manage_options', 'edit_users' ] ) ), $this->options()['wp_user_roles'] );
	}

	public function test_an_undo_that_would_leave_the_administrator_without_a_capability_is_refused(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::advance( $services['runner'], self::before_swap( $services ) );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		// While the restored generation is live, the administrator moves to a role that only it defines.
		$this->option(
			'wp_user_roles',
			serialize(
				WordPressRoles::defaults() + [
					'restorer' => [
						'name'         => 'Restorer',
						'capabilities' => array_fill_keys( [ 'read', 'manage_options', ...WordPressRoles::DATABASE ], true ),
					],
				]
			)
		);
		$this->db->execute( 'UPDATE wp_usermeta SET meta_value=' . self::text( serialize( [ 'restorer' => true ] ) ) . " WHERE user_id=1 AND meta_key='wp_capabilities'" );
		$services['clock']->seconds += 10;
		$undo                        = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertFalse( $undo['applicable'] );
		self::assertSame( [ 'database_admin_capabilities' ], $undo['blockers'] );
		self::assertSame( [ 'manage_options', 'edit_users', 'promote_users', 'update_core' ], $undo['missing_capabilities'] );
		// Under the earlier generation's roles the same account as administrator may undo.
		$this->db->execute( 'UPDATE wp_usermeta SET meta_value=' . self::text( serialize( [ 'administrator' => true ] ) ) . " WHERE user_id=1 AND meta_key='wp_capabilities'" );
		self::assertTrue( $services['changes']->preview_undo( $applied->id, 1 )['applicable'] );
	}

	/**
	 * The review's case: someone with an option-write primitive gave the subscriber role two
	 * capabilities in a form that WordPress reads and honours but that the strict reader refuses,
	 * and activated a plugin through a named entry of the list.
	 */
	private function tamper_with_the_running_site(): void {
		$tampered                       = WordPressRoles::with( 'subscriber', [ 'manage_options', 'promote_users' ] );
		$tampered['subscriber']['note'] = 'x';
		$this->option( 'wp_user_roles', serialize( $tampered ) );
		$this->option(
			'active_plugins',
			serialize(
				[
					self::OWN,
					'k' => self::LATER_PLUGIN,
				]
			)
		);
	}

	/**
	 * Runs a reviewed apply of this suite's rehearsal to its end, then lets time pass, so that a
	 * review of its undo is a later one.
	 *
	 * @param array{changes:DatabaseChanges,runner:Runner,source:Job,clock:FrozenClock} $services Job services.
	 */
	private static function applied( array $services ): Job {
		$applied = self::advance( $services['runner'], self::before_swap( $services ) );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		$services['clock']->seconds += 10;
		return $applied;
	}

	public function test_the_running_sites_roles_and_plugins_that_cannot_be_read_are_listed_without_a_comparison(): void {
		$this->mysql_only();
		$this->tamper_with_the_running_site();
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		self::assertFalse( $review['roles']['readable'] );
		self::assertFalse( $review['plugins']['readable'] );
		self::assertSame( [ 'administrator', 'author', 'contributor', 'editor', 'subscriber' ], array_column( $review['roles']['entries'], 'role' ) );
		self::assertSame( [ 'added' ], array_values( array_unique( array_column( $review['roles']['entries'], 'change' ) ) ) );
		self::assertSame( [ self::SNAPSHOT_PLUGIN ], array_column( $review['plugins']['activated']['entries'], 'plugin' ) );
		self::assertSame( [], $review['plugins']['deactivated']['entries'] );
	}

	public function test_the_running_sites_roles_and_plugins_that_cannot_be_read_do_not_block_the_restore(): void {
		$this->mysql_only();
		$this->tamper_with_the_running_site();
		self::applied( $this->services() );
		self::assertSame( serialize( WordPressRoles::defaults() ), $this->options()['wp_user_roles'] );
		self::assertSame( [ 'manage_options', 'promote_users' ], $this->lacks( 2, [ 'manage_options', 'promote_users' ] ) );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $this->options()['active_plugins'] );
	}

	public function test_the_undo_of_a_restore_whose_running_site_could_not_be_read_is_refused(): void {
		$this->mysql_only();
		$this->tamper_with_the_running_site();
		$services = $this->services();
		$applied  = self::applied( $services );
		// The undo would bring the tampered values back and cannot check the administrator under
		// them: it is refused, as the review of the restore said.
		$undo = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertFalse( $undo['applicable'] );
		self::assertSame( [ 'database_plugins_invalid', 'database_roles_invalid' ], $undo['blockers'] );
	}

	public function test_a_running_site_without_a_role_map_restores_the_backups_roles(): void {
		$this->mysql_only();
		$this->db->execute( "DELETE FROM wp_options WHERE option_name='wp_user_roles'" );
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		self::assertFalse( $review['roles']['readable'] );
		$applied = self::advance( $services['runner'], $services['changes']->start_apply( $services['source']->id, 1, $review['digest'] ) );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( serialize( WordPressRoles::defaults() ), $this->options()['wp_user_roles'] );
	}

	public function test_an_undo_only_compares_the_roles_and_plugins_of_the_restored_generation(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		// The restored generation, which the undo takes out of service: its values are only compared.
		$restored                       = WordPressRoles::defaults();
		$restored['subscriber']['note'] = 'x';
		$this->option( 'wp_user_roles', serialize( $restored ) );
		$this->option(
			'active_plugins',
			serialize(
				[
					7 => self::OWN,
					9 => self::SNAPSHOT_PLUGIN,
				]
			)
		);
		$undo = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertTrue( $undo['applicable'], implode( ',', $undo['blockers'] ) );
		self::assertFalse( $undo['roles']['readable'] );
		self::assertTrue( $undo['plugins']['readable'] );
		self::assertSame( [ self::LATER_PLUGIN ], array_column( $undo['plugins']['activated']['entries'], 'plugin' ) );
		$undone = self::advance( $services['runner'], $services['changes']->start_undo( $applied->id, 1, $undo['digest'] ) );
		self::assertSame( JobState::Succeeded, $undone->state, $undone->error?->message ?? '' );
		self::assertSame( serialize( WordPressRoles::with( 'subscriber', [ 'manage_options', 'edit_users' ] ) ), $this->options()['wp_user_roles'] );
	}

	public function test_an_undo_refuses_an_earlier_list_of_active_plugins_beyond_the_bound(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		// The earlier generation, which the undo brings back: its values have to be readable.
		$plan = DatabaseGeneration::load( $this->direct, $services['jobs']->get( $applied->id ) )->exchange();
		$this->private_option( self::private_options( $plan, 'retained' ), 'active_plugins', str_repeat( 'x', PluginList::MAX_BYTES + 1 ) );
		self::assertSame( [ 'database_plugins_too_large' ], $services['changes']->preview_undo( $applied->id, 1 )['blockers'] );
	}

	/** Stores the approving administrator's record of roles and capabilities a second time. */
	private function duplicate_the_administrators_record(): void {
		$this->db->execute( 'INSERT INTO wp_usermeta (user_id,meta_key,meta_value) SELECT user_id,meta_key,meta_value FROM wp_usermeta WHERE user_id=1 AND meta_key=' . self::text( 'wp_capabilities' ) );
	}

	public function test_a_record_of_the_administrators_capabilities_stored_twice_is_named_in_the_review(): void {
		$this->mysql_only();
		$services = $this->services();
		$this->duplicate_the_administrators_record();
		$review = $services['changes']->preview( $services['source']->id, 1 );
		self::assertSame( [ 'database_admin_capabilities_unreadable' ], $review['blockers'] );
		self::assertSame( [], $review['missing_capabilities'] );
	}

	public function test_a_record_of_the_administrators_capabilities_stored_twice_is_named_in_the_undo_review(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$this->duplicate_the_administrators_record();
		$undo = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertSame( [ 'database_admin_capabilities_unreadable' ], $undo['blockers'] );
		self::assertSame( [], $undo['missing_capabilities'] );
	}

	public function test_a_missing_record_of_the_administrators_capabilities_is_named_in_the_undo_review(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$this->db->execute( "DELETE FROM wp_usermeta WHERE user_id=1 AND meta_key='wp_capabilities'" );
		$undo = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertSame( [ 'database_admin_capabilities_unreadable' ], $undo['blockers'] );
		self::assertSame( [], $undo['missing_capabilities'] );
	}

	/** The private options table of the rehearsal, whose values the report of services() holds as the backup's. */
	private function rehearsed_options(): string {
		$number = array_search( 'wp_options', array_column( $this->manifest->tables, 'name' ), true );
		self::assertIsInt( $number );
		return $this->importer->tables->shadow( $number );
	}

	/**
	 * The rehearsal report of services(), decoded.
	 *
	 * @param array{files:string} $services Job services.
	 * @return array<string,mixed>
	 */
	private static function report( array $services ): array {
		return json_decode( (string) file_get_contents( $services['files'] . '/../../../database-preview.json' ), true, flags: JSON_THROW_ON_ERROR );
	}

	/**
	 * Rewrites the rehearsal report of services() and binds its restore to the new content.
	 *
	 * @param array{jobs:JobStore,source:Job,files:string}        $services Job services.
	 * @param \Closure(array<string,mixed>):array<string,mixed> $change What to change in the decoded report.
	 */
	private static function rewrite_report( array $services, \Closure $change ): void {
		$bytes = json_encode( $change( self::report( $services ) ), JSON_THROW_ON_ERROR );
		file_put_contents( $services['files'] . '/../../../database-preview.json', $bytes );
		$source = $services['jobs']->get( $services['source']->id );
		self::assertNotNull( $source );
		$source->result['database_report_sha256'] = hash( 'sha256', $bytes );
		$services['jobs']->save( $source );
	}

	/** Gives the backup a role map longer than the review reads; returns the stored value. */
	private function rehearse_a_role_map_beyond_the_bound(): string {
		$large = serialize(
			WordPressRoles::defaults() + [
				'bulk' => [
					'name'         => 'Bulk',
					'capabilities' => [ str_repeat( 'c', RoleMap::MAX_NAME ) => true ],
				],
			]
		);
		$large = substr( $large, 0, -1 ) . str_repeat( ' ', RoleMap::MAX_BYTES ) . '}';
		$this->private_option( $this->rehearsed_options(), 'wp_user_roles', $large );
		return $large;
	}

	public function test_a_backups_role_map_beyond_the_bound_is_refused_as_too_large_at_the_review(): void {
		$this->mysql_only();
		$large    = $this->rehearse_a_role_map_beyond_the_bound();
		$services = $this->services();
		self::assertSame( strlen( $large ), self::report( $services )['wordpress_state']['user_roles'], 'The report keeps the length of a value too long to read.' );
		self::assertSame( [ 'database_roles_too_large' ], $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
	}

	public function test_a_role_map_beyond_the_bound_is_not_brought_live(): void {
		$this->mysql_only();
		$large = $this->rehearse_a_role_map_beyond_the_bound();
		// The plan's import is the rehearsal's, which holds the large role map.
		$plan   = $this->prepared();
		$worker = new TableExchange( $this->direct );
		self::assertSame( $large, $this->options( self::private_options( $plan ) )['wp_user_roles'] );
		try {
			$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
			self::fail( 'A role map beyond the bound was brought live.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_roles_too_large', $refused->context()['code'] ?? null );
			self::assertSame( 'prepared', $worker->status( $plan ) );
		}
	}

	public function test_a_list_of_active_plugins_that_wordpress_does_not_write_is_not_extended(): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$shadow = self::private_options( $plan );
		$broken = 'a:1:{i:0;s:9:"hello.php";';
		$this->private_option( $shadow, 'active_plugins', $broken );
		try {
			( new TableExchange( $this->direct ) )->activate( $plan, false, self::continuity( self::OWN ), self::no_copies( ... ) );
			self::fail( 'A broken list of active plugins was extended.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_plugins_invalid', $refused->context()['code'] ?? null );
		}
		self::assertSame( $broken, $this->options( $shadow )['active_plugins'] );
	}

	public function test_this_plugin_is_not_added_to_a_list_of_active_plugins_that_it_would_take_beyond_the_bound(): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$shadow = self::private_options( $plan );
		// Just below the bound: with this plugin's entry the list would be too long to read back.
		$list = serialize( ActivePlugins::of_length( PluginList::MAX_BYTES - 8 ) );
		$this->private_option( $shadow, 'active_plugins', $list );
		try {
			( new TableExchange( $this->direct ) )->activate( $plan, false, self::continuity( self::OWN ), self::no_copies( ... ) );
			self::fail( 'This plugin was added to a list too long to read back.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_plugins_too_large', $refused->context()['code'] ?? null );
		}
		self::assertSame( $list, $this->options( $shadow )['active_plugins'] );
	}

	public function test_a_role_map_that_wordpress_does_not_write_is_not_brought_live(): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$worker = new TableExchange( $this->direct );
		$this->private_option( self::private_options( $plan ), 'wp_user_roles', serialize( [ 'administrator' => [ 'name' => 'Administrator' ] ] ) );
		try {
			$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
			self::fail( 'A role map that WordPress does not write was brought live.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_roles_invalid', $refused->context()['code'] ?? null );
			self::assertSame( 'prepared', $worker->status( $plan ) );
			self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		}
	}

	public function test_a_backups_role_map_that_wordpress_does_not_write_is_refused_at_the_review(): void {
		$this->mysql_only();
		$shadow = $this->rehearsed_options();
		$this->private_option(
			$shadow,
			'wp_user_roles',
			serialize(
				[
					'administrator' => [
						'name'         => 'Administrator',
						'capabilities' => [ 'manage_options' => new \stdClass() ],
					],
				]
			)
		);
		$this->private_option( $shadow, 'active_plugins', serialize( [ self::SNAPSHOT_PLUGIN, self::SNAPSHOT_PLUGIN ] ) );
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertFalse( $review['applicable'] );
		self::assertContains( 'database_roles_invalid', $review['blockers'] );
		self::assertContains( 'database_plugins_invalid', $review['blockers'] );
		self::assertSame( [], $review['roles']['entries'] );
		self::assertSame( [], $review['plugins']['activated']['entries'] );
	}

	public function test_a_backup_without_a_list_of_active_plugins_is_refused_with_the_code_that_names_it(): void {
		$this->mysql_only();
		$this->db->execute( 'DELETE FROM `' . $this->rehearsed_options() . "` WHERE option_name='active_plugins'" );
		$services = $this->services();
		// The rehearsal says that it found none, which is not a report from before the comparison.
		$state = self::report( $services )['wordpress_state'];
		self::assertIsArray( $state );
		self::assertArrayHasKey( 'active_plugins', $state );
		self::assertNull( $state['active_plugins'] );
		self::assertSame( [ 'database_plugins_invalid' ], $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
	}

	public function test_a_backup_without_a_role_map_is_refused_with_the_code_that_names_it(): void {
		$this->mysql_only();
		$this->db->execute( 'DELETE FROM `' . $this->rehearsed_options() . "` WHERE option_name='wp_user_roles'" );
		$services = $this->services();
		$state    = self::report( $services )['wordpress_state'];
		self::assertIsArray( $state );
		self::assertArrayHasKey( 'user_roles', $state );
		self::assertNull( $state['user_roles'] );
		self::assertSame( [ 'database_roles_invalid' ], $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
	}

	public function test_a_site_without_its_user_meta_table_is_reviewed_with_that_blocker_and_without_a_comparison(): void {
		$this->mysql_only();
		$services = $this->services();
		$this->db->execute( 'DROP TABLE wp_usermeta' );
		$review = $services['changes']->preview( $services['source']->id, 1 );
		self::assertSame( [ 'wordpress_tables' ], $review['blockers'] );
		self::assertFalse( $review['applicable'] );
		$blank = DatabaseReview::blank( self::OWN );
		self::assertSame( $blank, array_intersect_key( $review, $blank ) );
	}

	public function test_a_plugin_activated_after_the_review_refuses_its_confirmation(): void {
		$this->mysql_only();
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'] );
		$this->option( 'active_plugins', serialize( [ self::OWN, self::LATER_PLUGIN, 'another/another.php' ] ) );
		self::assertNotSame( $review['digest'], $services['changes']->preview( $services['source']->id, 1 )['digest'] );
		try {
			$services['changes']->start_apply( $services['source']->id, 1, $review['digest'] );
			self::fail( 'A review whose facts changed was confirmed.' );
		} catch ( JobConflict $refused ) {
			self::assertSame( 'database_exchange_changed', $refused->context()['code'] ?? null );
		}
	}

	public function test_a_plugin_activated_after_the_confirmation_stops_the_exchange(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = self::before_swap( $services );
		// The exchange binds the live list of active plugins that the review compared.
		$this->option( 'active_plugins', serialize( [ self::OWN, self::LATER_PLUGIN, 'another/another.php' ] ) );
		$failed = self::advance( $services['runner'], $job );
		self::assertSame( 'database_exchange_changed', $failed->error?->code );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_job_confirmed_before_the_review_compared_roles_and_plugins_is_not_exchanged(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = self::before_swap( $services );
		// Such a job holds no capabilities that its review checked.
		unset( $job->data['capabilities'] );
		$services['jobs']->save( $job );
		$failed = self::advance( $services['runner'], $job );
		self::assertSame( 'database_exchange_changed', $failed->error?->code );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_rehearsal_from_before_the_comparison_has_to_be_repeated(): void {
		$this->mysql_only();
		$services = $this->services();
		// Its report holds no roles and plugins of the backup.
		self::rewrite_report(
			$services,
			static function ( array $report ): array {
				unset( $report['wordpress_state'] );
				return $report;
			}
		);
		try {
			$services['changes']->preview( $services['source']->id, 1 );
			self::fail( 'A rehearsal without the stored roles and plugins was reviewed.' );
		} catch ( JobConflict $refused ) {
			self::assertSame( 'database_review_required', $refused->context()['code'] ?? null );
		}
	}

	public function test_a_report_whose_stored_value_is_none_that_a_read_gives_is_refused_as_one_from_before_the_comparison(): void {
		$this->mysql_only();
		$services = $this->services();
		// A read gives the value, the length of one beyond its bound, false for one that the site's
		// connection cannot carry, or null for none. A report with anything else in their place was
		// not written by a rehearsal that compared, and the rehearsal has to be repeated: no length
		// of a value beyond a bound is zero or less, and no value is a list.
		$original = self::report( $services );
		foreach ( [ 'user_roles', 'active_plugins' ] as $field ) {
			foreach ( [ 0, -1, [] ] as $value ) {
				self::rewrite_report(
					$services,
					static function () use ( $original, $field, $value ): array {
						$report                              = $original;
						$report['wordpress_state'][ $field ] = $value;
						return $report;
					}
				);
				try {
					$services['changes']->preview( $services['source']->id, 1 );
					self::fail( 'A report whose ' . $field . ' is ' . (string) json_encode( $value ) . ' was reviewed.' );
				} catch ( JobConflict $refused ) {
					self::assertSame( 'database_review_required', $refused->context()['code'] ?? null );
				}
			}
		}
		self::rewrite_report( $services, static fn (): array => $original );
		self::assertTrue( $services['changes']->preview( $services['source']->id, 1 )['applicable'], 'The report as the rehearsal wrote it is reviewed.' );
	}

	/**
	 * Services whose backup capability the test configures, as a filter of another plugin could.
	 *
	 * @param string $configured The backup capability, read again on every check.
	 * @return array{changes:DatabaseChanges,runner:Runner,jobs:JobStore,staging:Staging,clock:FrozenClock,source:Job,files:string,site:string}
	 */
	private function configured( string &$configured ): array {
		return $this->services(
			capabilities: static function () use ( &$configured ): array {
				return [ $configured, ...WordPressRoles::DATABASE ];
			}
		);
	}

	public function test_an_administrator_whom_the_site_turned_away_during_the_wait_for_earlier_requests_does_not_exchange(): void {
		$this->mysql_only();
		// The request that the maintenance admitted checks the confirming administrator after the
		// wait for the requests from before maintenance, right before the exchange's own check under
		// the table locks (GitHub issue #94): what the site's policy says once the wait is over,
		// here that the account may no longer, stops the exchange. Before, the check came before
		// the wait, up to a minute before the RENAME, and the exchange ran.
		$waited   = new \ArrayObject( [ 'over' => false ] );
		$drain    = new SessionDrain(
			0.05,
			10.0,
			5.0,
			0.02,
			0.1,
			sleep: static function ( float $seconds ) use ( $waited ): void {
				usleep( (int) ( $seconds * 1e6 ) );
				$waited['over'] = true;
			}
		);
		$services = $this->services( $drain, policy: static fn ( int $id ): array => 1 === $id && ! $waited['over'] ? [] : [ 'database_account' ] );
		$job      = self::before_swap( $services );
		$failed   = self::advance( $services['runner'], $job );
		self::assertTrue( $waited['over'], 'The exchange waited for earlier requests.' );
		self::assertSame( 'database_exchange_changed', $failed->error?->code );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_backup_capability_configured_after_the_review_stops_the_exchange(): void {
		$this->mysql_only();
		$capability = 'manage_options';
		$services   = $this->configured( $capability );
		$job        = self::before_swap( $services );
		// The backup's administrator role lacks it, and the exchange would check what was reviewed.
		$capability = 'manage_backups';
		$failed     = self::advance( $services['runner'], $job );
		self::assertSame( 'database_exchange_changed', $failed->error?->code );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_backup_capability_configured_after_the_undo_review_stops_the_undo(): void {
		$this->mysql_only();
		$capability = 'manage_options';
		$services   = $this->configured( $capability );
		$applied    = self::applied( $services );
		$review     = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		$undo       = self::advance( $services['runner'], $services['changes']->start_undo( $applied->id, 1, $review['digest'] ), static fn ( Job $job ): bool => 'swapping_database' === $job->step );
		$capability = 'manage_backups';
		$failed     = self::advance( $services['runner'], $undo );
		self::assertSame( 'database_exchange_changed', $failed->error?->code );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_row_limit_left_on_the_session_cuts_nothing_that_the_review_exchange_undo_and_expiry_read(): void {
		$this->mysql_only();
		$services = $this->services();
		$expected = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $expected['applicable'], implode( ',', $expected['blockers'] ) );
		// As the server's settings, its init_connect or code that ran earlier in the
		// request can leave it. On MySQL 8 it cuts SHOW as well as SELECT, without an error.
		$this->db->execute( 'SET SESSION sql_select_limit = 1' );
		$preview = $services['changes']->preview( $services['source']->id, 1 );
		$applied = self::applied( $services );
		// One row each: the limit does not cut these reads of the test.
		$created = $this->present( 'wp_snapshot_only' );
		$title   = $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'];
		$undone  = self::undo( $services, $applied );
		$owner   = $services['jobs']->get( $applied->id );
		self::assertNotNull( $owner );
		$services['clock']->seconds = $owner->data['retained_until'] + 1;
		$expired                    = self::expire_all( $services, $owner );
		$limit                      = $this->db->rows( 'SELECT @@SESSION.sql_select_limit AS rows_limit' )[0]['rows_limit'];
		$this->db->execute( 'SET SESSION sql_select_limit = DEFAULT' );
		self::assertSame( '1', $limit, 'Every part of the restore gives the session its own limit back.' );
		// The account's grants, the session's settings and the live tables were cut to one row:
		// the review named missing privileges and InnoDB table locks that are there.
		self::assertSame( $expected, $preview );
		self::assertSame( JobState::Succeeded, $undone->state, $undone->error?->message ?? '' );
		self::assertTrue( $created, 'The table that only the backup has was brought live with the others.' );
		self::assertSame( 'snapshot-post', $title );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertArrayNotHasKey( 'database_owner', $expired->data );
		$token = $applied->data['database_owner']['token'];
		self::assertSame( [], array_values( array_filter( $this->private_tables(), static fn ( string $name ): bool => str_contains( $name, $token ) ) ), 'Expiry dropped every table of the generation.' );
	}

	/** On both servers: MariaDB applies the limit to SHOW as well, and its review runs as MySQL's. */
	public function test_a_row_limit_left_on_the_session_does_not_hide_a_live_table_from_the_review(): void {
		// A live table under the name of a table of the backup that the InnoDB dictionary does
		// not hold: the exchange could not move it aside.
		$this->db->execute( 'CREATE TABLE wp_snapshot_only (id INT PRIMARY KEY) ENGINE=MyISAM' );
		$services = $this->services();
		$expected = $services['changes']->preview( $services['source']->id, 1 );
		$this->db->execute( 'SET SESSION sql_select_limit = 1' );
		$preview = $services['changes']->preview( $services['source']->id, 1 );
		$limit   = $this->db->rows( 'SELECT @@SESSION.sql_select_limit AS rows_limit' )[0]['rows_limit'];
		$this->db->execute( 'SET SESSION sql_select_limit = DEFAULT' );
		self::assertSame( '1', $limit, 'The review gives the session its own limit back.' );
		self::assertSame( $expected, $preview );
		// MariaDB refuses the exchange under WRITE locks as well (ADR 0043).
		$mariadb = ( new SwapCatalog( $this->direct ) )->facts()['mariadb'];
		self::assertSame( $mariadb ? [ 'live_object_identity', 'write_locked_rename' ] : [ 'live_object_identity' ], $preview['blockers'] );
		// The rehearsal's report, read without a limit, carries what its inspection found.
		self::assertContains( 'live_object_identity', self::report( $services )['swap_preflight']['blockers'] );
	}

	public function test_the_safe_updates_mode_of_the_session_does_not_refuse_the_exchange_or_its_undo(): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$worker = new TableExchange( $this->direct );
		// The copy of the protected options selects by a part of their names, which no key serves.
		$this->db->execute( 'SET SESSION sql_safe_updates = 1' );
		$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
		$applied = $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'];
		$worker->run( $plan, 1, true, self::continuity(), self::no_copies( ... ) );
		$safe = $this->db->rows( 'SELECT @@SESSION.sql_safe_updates AS safe' )[0]['safe'];
		$this->db->execute( 'SET SESSION sql_safe_updates = 0' );
		self::assertSame( 'snapshot-post', $applied );
		self::assertSame( 'undone', $worker->status( $plan ) );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( '1', $safe, 'The exchange gives the session its own mode back.' );
	}

	public function test_the_review_names_a_live_table_in_another_script_on_a_latin1_connection(): void {
		$this->db->execute( 'CREATE TABLE `wp_архив` (id INT PRIMARY KEY) ENGINE=InnoDB' );
		$services = $this->services();
		// A site whose DB_CHARSET is latin1: its connection returns results in latin1.
		$this->db->mysqli->set_charset( 'latin1' );
		$preview = $services['changes']->preview( $services['source']->id, 1 );
		$this->db->mysqli->set_charset( 'utf8mb4' );
		self::assertContains(
			[
				'table'  => 'wp_архив',
				'action' => 'keep',
			],
			$preview['entries']
		);
	}

	/**
	 * A server that gives a table created without a primary key an invisible one, my_row_id: the
	 * account of a site cannot switch that off (1227 on MySQL 8.4), so the review of an apply says
	 * it, blocks nothing for it, and binds it in its digest. MariaDB has no such variable.
	 */
	public function test_the_review_says_that_the_server_adds_an_invisible_primary_key(): void {
		$services = $this->services();
		$without  = $services['changes']->preview( $services['source']->id, 1 );
		self::assertFalse( $without['invisible_primary_key'] );
		if ( ( new SwapCatalog( $this->direct ) )->facts()['mariadb'] ) {
			return;
		}
		$this->db->execute( 'SET SESSION sql_generate_invisible_primary_key = ON' );
		try {
			$with = $services['changes']->preview( $services['source']->id, 1 );
		} finally {
			$this->db->execute( 'SET SESSION sql_generate_invisible_primary_key = OFF' );
		}
		self::assertTrue( $with['invisible_primary_key'] );
		self::assertSame( $without['blockers'], $with['blockers'] );
		self::assertNotSame( $without['digest'], $with['digest'] );
	}

	/**
	 * The review of an apply says whether the apply's import creates TIMESTAMP columns with the
	 * server's implicit defaults: on a server that does not let the session switch
	 * explicit_defaults_for_timestamp on, as MariaDB 10.6.8 (1238) and MySQL 5.7.37 (1227) answer,
	 * here a connection that refuses the switch as they do. By MySQL's manual, 8.0.18 and later
	 * let every account make the switch, and the exchange needs 8.0.22. It is shown and bound by
	 * the digest, and it blocks nothing.
	 */
	public function test_the_review_says_that_the_apply_creates_timestamp_columns_with_implicit_defaults(): void {
		$refusing = false;
		// By reference: the review asks for the connection each time, and the test switches it.
		$connection = function () use ( &$refusing ): Connection {
			return $refusing ? new RefusesTimestampSwitch( $this->direct ) : $this->direct;
		};
		$services   = $this->services( null, null, $connection );
		// A server that lets the account switch the variable answers false, with it on or off; one that
		// does not (MariaDB 10.6.8, read only) answers true already, which the rehearsal's test covers.
		$before = $this->db->rows( "SHOW SESSION VARIABLES LIKE 'explicit_defaults_for_timestamp'" )[0]['Value'] ?? null;
		if ( true !== $this->db->mysqli->query( 'SET SESSION explicit_defaults_for_timestamp = ' . ( 'OFF' === $before ? '0' : '1' ) ) ) {
			self::markTestSkipped( 'The server does not let this account switch explicit_defaults_for_timestamp for its session (' . $this->db->mysqli->errno . ').' );
		}
		$without = $services['changes']->preview( $services['source']->id, 1 );
		self::assertFalse( $without['implicit_timestamp_defaults'] );
		self::assertTrue( $this->db->mysqli->query( 'SET SESSION explicit_defaults_for_timestamp = 0' ) );
		try {
			$switched = $services['changes']->preview( $services['source']->id, 1 );
			$after    = $this->db->rows( "SHOW SESSION VARIABLES LIKE 'explicit_defaults_for_timestamp'" )[0]['Value'] ?? null;
			$refusing = true;
			$with     = $services['changes']->preview( $services['source']->id, 1 );
		} finally {
			$refusing = false;
			$this->db->execute( 'SET SESSION explicit_defaults_for_timestamp = ' . ( 'OFF' === $before ? '0' : '1' ) );
		}
		self::assertFalse( $switched['implicit_timestamp_defaults'], 'A server that lets the session switch it.' );
		self::assertSame( 'OFF', $after, 'The review gave the session its setting back.' );
		self::assertTrue( $with['implicit_timestamp_defaults'] );
		self::assertSame( $without['blockers'], $with['blockers'] );
		self::assertNotSame( $without['digest'], $with['digest'] );
	}

	public function test_the_session_list_finds_an_account_named_in_another_script_on_a_latin1_connection(): void {
		$this->mysql_only();
		$user = 'bfr_тест_' . bin2hex( random_bytes( 4 ) );
		$host = $this->admin->rows( "SELECT SUBSTRING_INDEX(USER(), '@', -1) AS host" )[0]['host'];
		self::assertMatchesRegularExpression( '/\A[A-Za-z0-9.:-]+\z/', $host );
		$account  = "'" . $user . "'@'" . $host . "'";
		$password = bin2hex( random_bytes( 24 ) );
		$endpoint = getenv( 'BFR_TEST_MYSQL_HOST' );
		$endpoint = is_string( $endpoint ) && '' !== $endpoint ? $endpoint : 'localhost';
		$this->admin->execute( 'CREATE USER ' . $account . " IDENTIFIED BY '" . $password . "'" );
		try {
			// With partial_revokes on, a database grant matches its name literally.
			$wildcards = '0' === $this->admin->rows( 'SELECT @@GLOBAL.partial_revokes AS enabled' )[0]['enabled'];
			$this->admin->execute( 'GRANT SELECT ON `' . ( $wildcards ? str_replace( '_', '\\_', $this->database ) : $this->database ) . '`.* TO ' . $account );
			// PROCESS shows the sessions of every account, so that the list can be shown complete.
			$this->admin->execute( 'GRANT PROCESS ON *.* TO ' . $account );
			$own = new \mysqli( $endpoint, $user, $password, $this->database );
			$own->set_charset( 'latin1' );
			$peer = new \mysqli( $endpoint, $user, $password, $this->database );
			$id   = (string) $peer->query( 'SELECT CONNECTION_ID() AS id' )->fetch_assoc()['id'];
			self::assertSame( [ $id ], ( new SwapCatalog( new Direct( $own ) ) )->sessions( $this->database ), 'The drain would wait for no one.' );
			$peer->close();
			$own->close();
		} finally {
			$this->admin->execute( 'DROP USER ' . $account );
		}
	}

	/**
	 * Expects a review or discard of a binding to be refused with a code.
	 *
	 * @param \Closure():mixed $work Review or discard.
	 */
	private static function not_discarded( string $code, \Closure $work ): void {
		try {
			$work();
			self::fail( 'Expected the refusal ' . $code );
		} catch ( JobConflict | DatabaseFailed $refused ) {
			self::assertSame( $code, $refused->context()['code'] ?? null, $refused->getMessage() );
		}
	}

	public function test_the_review_of_a_discard_names_the_private_tables_that_another_server_holds_and_the_discard_drops_none(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$moved    = self::failover( $services['jobs'], $applied );
		$private  = $this->private_tables();
		$facts    = ( new SwapCatalog( $this->direct ) )->facts();
		$review   = $services['changes']->discard_review( $moved->id, 1 );
		$own      = array_values( array_filter( $private, static fn ( string $name ): bool => str_starts_with( $name, '_bfr_r_' . $moved->data['database_owner']['token'] . '_' ) ) );
		self::assertNotSame( [], $own );
		self::assertSame( [], array_diff( $own, $review['tables'] ), 'Every private table of the binding on the server is named.' );
		self::assertSame( [ $this->database, '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002' ], [ $review['database'], $review['server'] ] );
		self::assertSame(
			[
				'database' => $facts['database'],
				'server'   => $facts['uuid'],
			],
			$review['connected']
		);
		self::assertSame( [ 'applied', $applied->result['retained_until'], $applied->result['retained_until'] ], [ $review['generation'], $review['retained_until'], $review['undo_until'] ] );
		self::assertSame( $private, $this->private_tables(), 'The review drops nothing.' );
		// The undo of that exchange is offered until the discard, and no longer afterwards.
		self::assertSame( [ $moved->id ], array_column( $services['changes']->undoable(), 'job' ) );
		self::assertSame( [ $moved->id ], array_column( $services['changes']->foreign_bindings()['jobs'], 'job' ) );
		$discarded = $services['changes']->discard( $moved->id, 1, 'rest', $review['digest'] );
		self::assertSame( $review['tables'], $discarded['tables'] );
		self::assertSame( $private, $this->private_tables(), 'Nothing is dropped on a server that cannot be verified.' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'], 'The live database stays as the exchange left it.' );
		self::assertSame( [], $services['changes']->undoable() );
		self::assertSame( [], $services['changes']->foreign_bindings()['jobs'] );
		self::not_discarded( 'database_binding_discarded', fn () => $services['changes']->discard_review( $moved->id, 1 ) );
	}

	public function test_a_binding_of_the_connected_database_or_none_is_not_discarded(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$private  = $this->private_tables();
		self::not_discarded( 'database_binding_verified', fn () => $services['changes']->discard_review( $applied->id, 1 ) );
		self::not_discarded( 'database_binding_verified', fn () => $services['changes']->discard( $applied->id, 1, 'rest', str_repeat( 'd', 64 ) ) );
		self::assertSame(
			[
				'jobs'      => [],
				'complete'  => true,
				'discarded' => [],
				'left'      => [],
			],
			$services['changes']->foreign_bindings()
		);
		self::assertSame( $private, $this->private_tables() );
		self::assertArrayHasKey( 'database_owner', $services['jobs']->get( $applied->id )?->data ?? [] );
		self::assertTrue( $services['changes']->preview_undo( $applied->id, 1 )['applicable'], 'The undo stays as it was.' );
		// No such job, and a job that is no database apply.
		self::not_discarded( 'database_binding_missing', fn () => $services['changes']->discard_review( '20991231T235959Z-ffffff', 1 ) );
		self::not_discarded( 'database_binding_missing', fn () => $services['changes']->discard_review( $services['source']->id, 1 ) );
	}

	public function test_a_binding_that_changed_after_the_review_of_its_discard_is_not_discarded(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$moved    = self::failover( $services['jobs'], $applied );
		$private  = $this->private_tables();
		$review   = $services['changes']->discard_review( $moved->id, 1 );
		// The site's connection moved on to another database of the server.
		$other = $this->database . '_moved';
		$this->admin->execute( 'CREATE DATABASE `' . $other . '`' );
		try {
			$this->db->execute( 'USE `' . $other . '`' );
			self::not_discarded( 'database_discard_changed', fn () => $services['changes']->discard( $moved->id, 1, 'rest', $review['digest'] ) );
		} finally {
			$this->db->execute( 'USE `' . $this->database . '`' );
			$this->admin->execute( 'DROP DATABASE `' . $other . '`' );
		}
		// The undo window ended before the confirmation.
		$now                        = $services['clock']->seconds;
		$services['clock']->seconds = $applied->result['retained_until'];
		self::not_discarded( 'database_discard_changed', fn () => $services['changes']->discard( $moved->id, 1, 'rest', $review['digest'] ) );
		$services['clock']->seconds = $now;
		// The original server answers again: the binding is this database's.
		$services['jobs']->save( $applied );
		self::not_discarded( 'database_binding_verified', fn () => $services['changes']->discard( $moved->id, 1, 'rest', $review['digest'] ) );
		$services['jobs']->save( $moved );
		self::assertSame( $moved->data, $services['jobs']->get( $moved->id )?->data, 'Nothing was forgotten.' );
		self::assertSame( $private, $this->private_tables() );
		// The review of what the binding is now can be confirmed.
		$services['changes']->discard( $moved->id, 1, 'rest', $services['changes']->discard_review( $moved->id, 1 )['digest'] );
		self::assertSame( $private, $this->private_tables() );
	}

	public function test_an_unfinished_import_of_another_server_is_reviewed_and_discarded_without_dropping_its_tables(): void {
		$services     = $this->services();
		$token        = explode( ':', $this->importer->tables->owner )[1];
		$owner        = new Job( '20260101T000001Z-0a0b0c', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
		$owner->state = JobState::Failed;
		$owner->data  = [
			'restore'        => $services['source']->id,
			'user'           => 1,
			'digest'         => str_repeat( 'd', 64 ),
			'database_owner' => [
				'version'     => 1,
				'prefix'      => 'wp_',
				'fingerprint' => $this->manifest->fingerprint,
				'count'       => count( $this->manifest->tables ),
				'token'       => $token,
				'database'    => $this->database,
				'uuid'        => '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002',
			],
		];
		$services['jobs']->save( $owner );
		$private = $this->private_tables();
		// The shadow tables and the ledger of this suite's import, on MySQL and on MariaDB.
		$own = array_values( array_filter( $private, static fn ( string $name ): bool => str_starts_with( $name, '_bfr_r_' . $token . '_' ) ) );
		self::assertNotSame( [], $own );
		$review = $services['changes']->discard_review( $owner->id, 1 );
		self::assertSame( [], array_diff( $own, $review['tables'] ) );
		self::assertSame( [ null, null ], [ $review['generation'], $review['undo_until'] ] );
		self::assertSame( [ $owner->id ], array_column( $services['changes']->foreign_bindings()['jobs'], 'job' ) );
		$services['changes']->discard( $owner->id, 1, 'wp-cli', $review['digest'] );
		self::assertSame( $private, $this->private_tables(), 'The import is not dropped from a server that cannot be verified.' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertArrayNotHasKey( 'database_owner', $services['jobs']->get( $owner->id )?->data ?? [ 'database_owner' => true ] );
	}

	public function test_rebuilt_tables_are_named_also_in_an_apply_that_holds_as_many_warnings_as_it_keeps(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::advance( $services['runner'], self::before_swap( $services ) );
		$retained = trim( $this->holder( $applied, 'wp_posts', 'retained' ), '`' );
		$this->optimize( $retained );
		$full = $services['jobs']->get( $applied->id );
		self::assertNotNull( $full );
		for ( $number = count( $full->warnings ); $number < Job::MAX_WARNINGS; ++$number ) {
			$full->warn( 'An earlier warning ' . $number );
		}
		self::assertCount( Job::MAX_WARNINGS, $full->warnings );
		$services['jobs']->save( $full );
		$services['clock']->seconds = $applied->data['retained_until'] + 1;
		$expired                    = self::expire_all( $services, $applied );
		// Before, a job at its limit of warnings dropped the one that names the tables to drop by hand.
		self::assertCount( Job::MAX_WARNINGS + 1, $expired->warnings );
		self::assertStringContainsString( 'Drop by hand only those that you have verified to be this restore\'s copies: ' . $retained, $expired->warnings[ Job::MAX_WARNINGS ] );
	}

	/**
	 * Runs work while the suite's connection uses latin1 in a database whose name has a letter
	 * that is not ASCII: the server then reports the name as latin1 bytes, which are not UTF-8.
	 *
	 * @template T
	 * @param \Closure(string):T $work Gets the name as the connection reports it.
	 * @return T What the work returns.
	 */
	private function in_latin1_database( \Closure $work ): mixed {
		$name = $this->database . '_möbel';
		$this->admin->execute( 'CREATE DATABASE `' . $name . '`' );
		try {
			$this->db->mysqli->set_charset( 'latin1' );
			$bytes = (string) mb_convert_encoding( $name, 'ISO-8859-1', 'UTF-8' );
			self::assertTrue( $this->db->mysqli->select_db( $bytes ) );
			self::assertSame( [ [ 'name' => $bytes ] ], $this->db->rows( 'SELECT DATABASE() AS name' ) );
			self::assertFalse( mb_check_encoding( $bytes, 'UTF-8' ) );
			return $work( $bytes );
		} finally {
			$this->db->mysqli->set_charset( 'utf8mb4' );
			$this->db->mysqli->select_db( $this->database );
			$this->admin->execute( 'DROP DATABASE `' . $name . '`' );
		}
	}

	public function test_a_binding_is_reviewed_and_discarded_while_the_site_uses_a_database_whose_name_is_not_utf8(): void {
		$services     = $this->services();
		$owner        = new Job( '20260101T000001Z-0a0b0d', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
		$owner->state = JobState::Failed;
		$owner->data  = [
			'restore'        => $services['source']->id,
			'user'           => 1,
			'digest'         => str_repeat( 'd', 64 ),
			'database_owner' => [
				'version'     => 1,
				'prefix'      => 'wp_',
				'fingerprint' => $this->manifest->fingerprint,
				'count'       => count( $this->manifest->tables ),
				'token'       => explode( ':', $this->importer->tables->owner )[1],
				'database'    => $this->database,
				'uuid'        => '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002',
			],
		];
		$services['jobs']->save( $owner );
		$private = $this->private_tables();
		// Before, the digest of the review could not encode the name and ended in a JsonException.
		$this->in_latin1_database(
			static function ( string $bytes ) use ( $services, $owner ): void {
				$review = $services['changes']->discard_review( $owner->id, 1 );
				self::assertSame( $bytes, $review['connected']['database'] );
				$services['changes']->discard( $owner->id, 1, 'wp-cli', $review['digest'] );
			}
		);
		self::assertSame( $private, $this->private_tables(), 'Nothing was dropped.' );
		self::assertArrayNotHasKey( 'database_owner', $services['jobs']->get( $owner->id )?->data ?? [ 'database_owner' => true ] );
	}

	public function test_the_review_of_an_exchange_into_a_database_whose_name_is_not_utf8_names_its_blocker(): void {
		$services = $this->services();
		// Before, the digest of the review could not encode the name and ended in a JsonException.
		$review = $this->in_latin1_database( static fn (): array => $services['changes']->preview( $services['source']->id, 1 ) );
		self::assertFalse( $review['applicable'] );
		self::assertContains( 'dictionary_names', $review['blockers'] );
		self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $review['digest'] );
	}

	public function test_a_binding_whose_saved_server_uuid_is_missing_or_malformed_is_never_foreign_on_its_own_server(): void {
		$this->mysql_only();
		$services = $this->services();
		// An exchange whose retained tables are on this server, in this database, which is connected.
		$applied  = self::applied( $services );
		$private  = $this->private_tables();
		$document = $services['jobs']->get( $applied->id );
		self::assertNotNull( $document );
		self::assertNotSame( [], $private );
		foreach ( [
			'missing'      => null,
			'not a string' => 5,
			'not a UUID'   => 'not-a-uuid',
		] as $case => $uuid ) {
			$damaged = clone $document;
			if ( null === $uuid ) {
				unset( $damaged->data['database_owner']['uuid'] );
			} else {
				$damaged->data['database_owner']['uuid'] = $uuid;
			}
			$services['jobs']->save( $damaged );
			// Before, place() compared the connected UUID with that value, found them unequal and
			// called the binding foreign: its review was offered, and the discard forgot it.
			self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->discard_review( $applied->id, 1 ) );
			self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->discard( $applied->id, 1, 'rest', str_repeat( 'd', 64 ) ) );
			self::assertNotContains( $applied->id, array_column( $services['changes']->foreign_bindings()['jobs'], 'job' ), $case );
			// A new database apply waits, as it did, but not for a discard.
			$blockers = $services['changes']->preview( $services['source']->id, 1 )['blockers'];
			self::assertContains( 'database_binding_unreadable', $blockers, $case );
			self::assertNotContains( 'database_exchange_foreign', $blockers, $case );
			// The undo of the exchange is refused, as it was, but without the offer of a discard.
			self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->preview_undo( $applied->id, 1 ) );
			// A backup keeps every table, as it did for a binding of another server.
			self::assertSame( [], DatabaseGeneration::exclusions( $this->direct, $damaged ), $case );
			// Its expiry cannot clean it up: it records that once on the job, which then holds no
			// other job, and records no other server. Until 2026-11-28 the expiry was deferred and
			// refused again at every heartbeat.
			$expired                         = clone $damaged;
			$expired->data['retained_until'] = $services['clock']->seconds - 1;
			$services['jobs']->save( $expired );
			self::assertTrue( $services['changes']->expire( false, microtime( true ) + 5 ), $case );
			$saved = $services['jobs']->get( $applied->id );
			self::assertArrayNotHasKey( 'database_foreign', $saved?->data ?? [], $case );
			self::assertArrayHasKey( 'database_owner', $saved?->data ?? [], $case );
			self::assertIsInt( $saved?->data['database_unreadable'] ?? null, $case );
			self::assertArrayNotHasKey( 'database_cleanup_pending', $saved?->result ?? [], $case );
			self::assertSame( $private, $this->private_tables(), $case . ': nothing was dropped.' );
		}
		// A record that cannot be read at all blocks the same way, also one that an earlier
		// request marked as another server's, which blocked as foreign before.
		$broken                                    = clone $document;
		$broken->data['database_owner']['version'] = 2;
		$broken->data['database_foreign']          = $services['clock']->seconds;
		$services['jobs']->save( $broken );
		$blockers = $services['changes']->preview( $services['source']->id, 1 )['blockers'];
		self::assertContains( 'database_binding_unreadable', $blockers );
		self::assertNotContains( 'database_exchange_foreign', $blockers );
	}

	public function test_a_binding_whose_owner_names_another_place_than_its_saved_plan_is_never_foreign_on_its_own_server(): void {
		$this->mysql_only();
		$services = $this->services();
		// An exchange whose retained tables are on this server, in this database, which is
		// connected, with the plan that the plugin saved for it.
		$applied  = self::applied( $services );
		$private  = $this->private_tables();
		$document = $services['jobs']->get( $applied->id );
		self::assertNotNull( $document );
		self::assertNotSame( [], $private );
		self::assertSame( $this->database, $document->data['exchange_plan']['database'] ?? null );
		foreach ( [
			'another database'         => [ 'database' => 'elsewhere' ],
			'another server'           => [ 'uuid' => '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002' ],
			'another number of tables' => [ 'count' => $document->data['database_owner']['count'] + 1 ],
		] as $case => $owner ) {
			$damaged                         = clone $document;
			$damaged->data['database_owner'] = $owner + $damaged->data['database_owner'];
			$services['jobs']->save( $damaged );
			// Before, place() found the owner's database or server unlike the connected one and
			// called the binding foreign, and the plan that names this database was never compared
			// with it: the review was offered, and the discard forgot the retained tables here. A
			// count unlike the plan's was found only after the server had been asked, and without
			// the code of a record that cannot be read.
			self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->discard_review( $applied->id, 1 ) );
			self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->discard( $applied->id, 1, 'rest', str_repeat( 'd', 64 ) ) );
			self::assertNotContains( $applied->id, array_column( $services['changes']->foreign_bindings()['jobs'], 'job' ), $case );
			// A new database apply waits, but not for a discard.
			$blockers = $services['changes']->preview( $services['source']->id, 1 )['blockers'];
			self::assertContains( 'database_binding_unreadable', $blockers, $case );
			self::assertNotContains( 'database_exchange_foreign', $blockers, $case );
			self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->preview_undo( $applied->id, 1 ) );
			// A backup keeps every table, as for a binding whose saved identity is gone.
			self::assertSame( [], DatabaseGeneration::exclusions( $this->direct, $damaged ), $case );
			// Its expiry cannot clean it up: it records that once on the job, which then holds no
			// other job, and records no other server. Until 2026-11-28 the expiry was deferred and
			// refused again at every heartbeat.
			$expired                         = clone $damaged;
			$expired->data['retained_until'] = $services['clock']->seconds - 1;
			$services['jobs']->save( $expired );
			self::assertTrue( $services['changes']->expire( false, microtime( true ) + 5 ), $case );
			$saved = $services['jobs']->get( $applied->id );
			self::assertArrayNotHasKey( 'database_foreign', $saved?->data ?? [], $case );
			self::assertArrayHasKey( 'database_owner', $saved?->data ?? [], $case );
			self::assertArrayHasKey( 'exchange_plan', $saved?->data ?? [], $case );
			self::assertIsInt( $saved?->data['database_unreadable'] ?? null, $case );
			self::assertArrayNotHasKey( 'database_cleanup_pending', $saved?->result ?? [], $case );
			self::assertSame( $private, $this->private_tables(), $case . ': nothing was dropped.' );
		}
		// The record as the plugin saved it is the binding of this database, as before.
		$services['jobs']->save( $document );
		self::not_discarded( 'database_binding_verified', fn () => $services['changes']->discard_review( $applied->id, 1 ) );
		self::assertNotContains( 'database_binding_unreadable', $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
	}

	public function test_the_block_of_a_new_apply_the_list_and_the_review_follow_what_the_server_says_now(): void {
		$this->mysql_only();
		$server          = new \stdClass();
		$server->hidden  = false;
		$server->failing = false;
		$server->asked   = 0;
		$direct          = $this->direct;
		// The suite's server, which can hide its UUID or fail to say who it is, and counts how
		// often it is asked.
		$services = $this->services(
			connection: static fn (): Connection => new class( $direct, $server ) implements Connection {
				public function __construct( private Connection $direct, private \stdClass $server ) {}

				public function rows( string $sql ): array {
					if ( str_starts_with( $sql, 'SELECT DATABASE() AS db' ) ) {
						++$this->server->asked;
						if ( $this->server->failing ) {
							throw new DatabaseFailed( 'Lost connection to the server.', [ 'code' => 2013 ] );
						}
					}
					return $this->server->hidden && "SHOW VARIABLES LIKE 'server_uuid'" === $sql ? [ [ 'Value' => '' ] ] : $this->direct->rows( $sql );
				}

				public function execute( string $sql ): int {
					return $this->direct->execute( $sql );
				}
			}
		);
		// Without a binding, the review of a new apply asks the server who it is once, as it did.
		self::assertTrue( $services['changes']->preview( $services['source']->id, 1 )['applicable'] );
		self::assertSame( 1, $server->asked );
		$applied = self::applied( $services );
		$state   = static function () use ( $services, $applied ): array {
			try {
				$blockers = array_values( array_intersect( $services['changes']->preview( $services['source']->id, 1 )['blockers'], [ 'database_exchange_foreign', 'database_binding_unverified', 'database_binding_unreadable', 'database_exchange_cleanup' ] ) );
			} catch ( DatabaseFailed $refused ) {
				$blockers = $refused->context()['code'] ?? null;
			}
			$listed = $services['changes']->foreign_bindings();
			try {
				$services['changes']->discard_review( $applied->id, 1 );
				$review = 'reviewed';
			} catch ( JobConflict | DatabaseFailed $refused ) {
				$review = $refused->context()['code'] ?? null;
			}
			return [ $blockers, in_array( $applied->id, array_column( $listed['jobs'], 'job' ), true ), $listed['complete'], $review ];
		};
		// An earlier request found the tables on another server and marked the binding; the
		// original database is connected again. Before, the mark blocked a new apply with the
		// advice to discard, which the list did not offer and the review refused.
		$marked = $services['jobs']->get( $applied->id );
		self::assertNotNull( $marked );
		$marked->data['database_foreign'] = $services['clock']->seconds;
		$services['jobs']->save( $marked );
		self::assertSame( [ [], false, true, 'database_binding_verified' ], $state() );
		// The new apply is created: the store refuses it no longer for the mark alone.
		$queued = $services['changes']->start_apply( $services['source']->id, 1, $services['changes']->preview( $services['source']->id, 1 )['digest'] );
		self::assertSame( [ JobType::DatabaseApply, JobState::Queued ], [ $queued->type, $queued->state ] );
		TempDir::remove( $services['jobs']->directory( $queued ) );
		// A server that does not say which one it is.
		$server->hidden = true;
		self::assertSame( [ [ 'database_binding_unverified' ], true, false, 'database_binding_unverified' ], $state() );
		// A server that cannot be asked who it is: nothing starts, the list says that it may be
		// incomplete, and the review of the discard names the database failure.
		$server->hidden  = false;
		$server->failing = true;
		self::assertSame( [ 'database_binding_unasked', true, false, 'database_discard_failed' ], $state() );
		$server->failing = false;
		// Another server.
		$server->hidden = false;
		self::failover( $services['jobs'], $marked );
		self::assertSame( [ [ 'database_exchange_foreign' ], true, true, 'reviewed' ], $state() );
	}

	public function test_an_interrupted_import_back_on_its_server_holds_a_new_apply_until_it_is_removed(): void {
		$this->mysql_only();
		$services      = $this->services();
		$import        = new Job( '20260101T000001Z-0a0b0f', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
		$import->state = JobState::Failed;
		$import->data  = [
			'restore'          => $services['source']->id,
			'user'             => 1,
			'digest'           => str_repeat( 'd', 64 ),
			'database_owner'   => [
				'version'     => 1,
				'prefix'      => 'wp_',
				'fingerprint' => $this->manifest->fingerprint,
				'count'       => count( $this->manifest->tables ),
				'token'       => explode( ':', $this->importer->tables->owner )[1],
				'database'    => $this->database,
				'uuid'        => ( new SwapCatalog( $this->direct ) )->facts()['uuid'],
			],
			// Marked when its server could not be told apart from another one.
			'database_foreign' => $services['clock']->seconds,
		];
		$services['jobs']->save( $import );
		$blockers = $services['changes']->preview( $services['source']->id, 1 )['blockers'];
		// Before, it blocked as another server's, with the advice to discard.
		self::assertContains( 'database_exchange_cleanup', $blockers );
		self::assertNotContains( 'database_exchange_foreign', $blockers );
		self::assertSame( [], $services['changes']->foreign_bindings()['jobs'] );
		self::not_discarded( 'database_binding_verified', fn () => $services['changes']->discard_review( $import->id, 1 ) );
	}

	/**
	 * Holds the lock that every operation on an exchange's private tables takes, as a request
	 * that works on them does, and gives it back after the work.
	 *
	 * @template T
	 * @param \Closure():T $work What runs while another session holds the lock.
	 * @return T What the work returns.
	 */
	private function while_another_session_works_on( Job $owner, \Closure $work ): mixed {
		$owned = DatabaseGeneration::load( $this->direct, $owner )->exchange()->owned;
		$other = MysqliConnection::connect( $this->database );
		self::assertNotNull( $other );
		$lock = self::text( substr( 'bfr-restore-' . hash( 'sha256', $owned->progress() ), 0, 64 ) );
		self::assertSame( '1', $other->rows( 'SELECT GET_LOCK(' . $lock . ', 0) AS acquired' )[0]['acquired'] );
		try {
			return $work();
		} finally {
			$other->rows( 'SELECT RELEASE_LOCK(' . $lock . ') AS released' );
			$other->mysqli->close();
		}
	}

	public function test_an_undo_review_that_the_sites_policy_blocks_answers_with_its_blockers(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$this->while_another_session_works_on(
			$applied,
			static function () use ( $services, $applied ): void {
				// User 2 lacks what a database restore needs: the review says so, as the review of
				// the apply does. Before, it compared the generations first and ended in the
				// conflict of the busy tables, which hid the blocker.
				$blocked = $services['changes']->preview_undo( $applied->id, 2 );
				self::assertFalse( $blocked['applicable'] );
				self::assertSame( [ 'database_account' ], $blocked['blockers'] );
				self::assertSame( DatabaseReview::blank( self::OWN ), array_intersect_key( $blocked, DatabaseReview::blank( self::OWN ) ) );
				// Where nothing blocks, the comparison still comes first and meets the busy tables.
				try {
					$services['changes']->preview_undo( $applied->id, 1 );
					self::fail( 'The review of an undo whose tables are busy did not say so.' );
				} catch ( JobConflict $busy ) {
					self::assertSame( 'database_restore_busy', $busy->context()['code'] ?? null );
				}
			}
		);
		self::assertTrue( $services['changes']->preview_undo( $applied->id, 1 )['applicable'] );
		self::assertSame( [ 'database_account' ], $services['changes']->preview_undo( $applied->id, 2 )['blockers'] );
	}

	/**
	 * An option of the site as WordPress reads it over the site's connection, unserialized.
	 *
	 * @param string $table Options table.
	 * @param string $name  Option name.
	 */
	private function as_wordpress_reads( string $table, string $name ): mixed {
		return unserialize( (string) $this->db->rows( 'SELECT option_value FROM `' . $table . '` WHERE option_name=' . self::text( $name ) )[0]['option_value'] );
	}

	public function test_a_site_in_latin1_reads_the_roles_and_plugins_of_both_generations_as_wordpress_does(): void {
		$this->mysql_only();
		// WordPress stores the UTF-8 bytes of PHP's strings unchanged in latin1 columns when its
		// connection uses latin1 too, and reads them back unchanged: a role and a capability whose
		// names are not ASCII, and the path of a plugin whose directory is not.
		$editor  = [
			'redacteur' => [
				'name'         => 'Rédacteur',
				'capabilities' => [
					'read'                => true,
					'éditer_les_articles' => true,
				],
			],
		];
		$backup  = WordPressRoles::defaults() + $editor;
		$plugins = [ 'plügin/plügin.php' ];
		$this->build(
			'latin1',
			[
				'wp_user_roles'  => serialize( $backup ),
				'active_plugins' => serialize( $plugins ),
			]
		);
		// The site since the backup: the role lost its capability whose name is not ASCII.
		$earlier              = WordPressRoles::defaults();
		$earlier['redacteur'] = [
			'name'         => 'Rédacteur',
			'capabilities' => [ 'read' => true ],
		];
		$this->option( 'wp_user_roles', serialize( $earlier ) );
		$services = $this->services();
		// Before, the rehearsal, the undo's review and the exchange read these values in the
		// utf8mb4 of the restore's session: the server converted every byte above 0x7F into two,
		// the lengths that serialize() wrote no longer matched, and the values were refused as
		// ones that WordPress does not write.
		$review = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		$roles = array_column( $review['roles']['entries'], null, 'role' );
		self::assertSame( [ 'redacteur' ], array_keys( $roles ) );
		self::assertSame( [ 'éditer_les_articles' ], $roles['redacteur']['added']['entries'] );
		self::assertSame( [ 'plügin/plügin.php' ], array_column( $review['plugins']['activated']['entries'], 'plugin' ) );
		$applied = self::advance( $services['runner'], $services['changes']->start_apply( $services['source']->id, 1, $review['digest'] ) );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( $backup, $this->as_wordpress_reads( 'wp_options', 'wp_user_roles' ) );
		self::assertSame( [ ...$plugins, self::OWN ], $this->as_wordpress_reads( 'wp_options', 'active_plugins' ), 'This plugin was added to the backup\'s list in the bytes that WordPress reads.' );
		$services['clock']->seconds += 10;
		$undo                        = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertTrue( $undo['applicable'], implode( ',', $undo['blockers'] ) );
		$undone = self::advance( $services['runner'], $services['changes']->start_undo( $applied->id, 1, $undo['digest'] ) );
		self::assertSame( JobState::Succeeded, $undone->state, $undone->error?->message ?? '' );
		self::assertSame( $earlier, $this->as_wordpress_reads( 'wp_options', 'wp_user_roles' ) );
	}

	public function test_this_plugin_is_added_in_the_bytes_that_wordpress_writes_where_its_connection_converts(): void {
		$this->mysql_only();
		// Tables in latin1 and a connection in utf8mb4, as on a site whose DB_CHARSET is utf8 and
		// whose tables are older: the server converts what WordPress writes into latin1 and what
		// it reads back into UTF-8. The backup's list names a plugin whose path is not ASCII.
		$plugins = [ 'plügin/plügin.php' ];
		$this->build( 'latin1', [ 'active_plugins' => (string) mb_convert_encoding( serialize( $plugins ), 'Windows-1252', 'UTF-8' ) ] );
		self::assertTrue( $this->db->mysqli->set_charset( 'utf8mb4' ) );
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		self::assertTrue( $review['plugin']['added'] );
		$applied = self::advance( $services['runner'], $services['changes']->start_apply( $services['source']->id, 1, $review['digest'] ) );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		// Before, the list was written as the bytes that PHP holds, which the server stored
		// unconverted: WordPress then read every letter that is not ASCII as two, and its lengths
		// no longer matched.
		self::assertSame( [ ...$plugins, self::OWN ], $this->as_wordpress_reads( 'wp_options', 'active_plugins' ) );
	}

	public function test_the_exchange_runs_only_in_a_request_that_wordpress_booted_in_its_maintenance(): void {
		$this->mysql_only();
		$admitted = new \ArrayObject( [ 'job' => null ] );
		$services = $this->services( admitted: static fn ( string $job ): bool => $admitted['job'] === $job );
		$grant    = hash( 'sha256', 'control token' );
		$job      = self::before_swap( $services, $grant );
		$plan     = DatabaseGeneration::load( $this->direct, $job )->exchange();
		// The tick that enters maintenance ends there, and every tick of a request that holds the
		// plugins of the generation that is live goes no further: such a request would go on
		// with them after the exchange. Before, the first tick ran the exchange.
		for ( $tick = 0; $tick < 3; ++$tick ) {
			$job = $services['runner']->tick( 0.08 )->job;
			self::assertNotNull( $job );
			self::assertSame( JobState::Running, $job->state );
			self::assertSame( 'swapping_database', $job->step );
			self::assertTrue( $services['changes']->awaits_admission( $job ) );
			self::assertFileExists( $services['site'] . '/.maintenance' );
			// The page's polls with the job's control token are admitted.
			self::assertStringContainsString( "'" . $grant . "'", (string) file_get_contents( $services['site'] . '/.maintenance' ) );
			self::assertSame( 'prepared', ( new TableExchange( $this->direct ) )->status( $plan ) );
			self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		}
		self::assertArrayNotHasKey( 'database_swapping_at', $job->data );
		// A request that the maintenance of this job admitted runs it: it loads only this plugin.
		$admitted['job'] = $job->id;
		self::assertFalse( $services['changes']->awaits_admission( $job ) );
		$applied = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertArrayNotHasKey( 'database_maintenance', $applied->data );
		$log = $services['jobs']->log( $applied )->read( 50 );
		self::assertContains( 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.', array_column( $log, 'message' ) );
		$ran = array_values( array_filter( $log, static fn ( array $entry ): bool => 'The database exchange ran in a request that WordPress started in maintenance.' === $entry['message'] ) );
		self::assertCount( 1, $ran );
		$seconds = $ran[0]['context']['seconds'] ?? null;
		// A duration of whole seconds, to the millisecond, comes back from the log's JSON as an
		// integer; before, the test refused it.
		self::assertTrue( is_float( $seconds ) || is_int( $seconds ), 'The log says how long the site was in maintenance.' );
		self::assertGreaterThan( 0.0, (float) $seconds );
		self::assertLessThan( 60.0, (float) $seconds );
	}

	public function test_maintenance_that_no_admitted_request_reaches_ends_and_stops_the_job_before_a_change(): void {
		$this->mysql_only();
		$services = $this->services( admitted: static fn ( string $job ): bool => false );
		$private  = $this->private_tables();
		$job      = self::before_swap( $services );
		$job      = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		$marker = $services['site'] . '/.maintenance';
		self::assertFileExists( $marker );
		// The window passes. The marker no longer holds the site nor admits a request; core
		// gets a time ten minutes old.
		$entered = $job->data['database_maintenance'] ?? null;
		self::assertTrue( is_float( $entered ) || is_int( $entered ), 'The entry is a number; one made at an exact second comes back as an integer.' );
		$job->data['database_maintenance'] = (float) $entered - DatabaseChanges::WINDOW;
		$services['jobs']->save( $job );
		self::assertTrue( touch( $marker, time() - DatabaseChanges::WINDOW ) );
		clearstatcache( true );
		$upgrading = null;
		require $marker;
		self::assertIsFloat( $upgrading );
		self::assertLessThanOrEqual( time() - 600, $upgrading );
		// The next tick, of any request, leaves maintenance and ends the job with its own code.
		$stopped = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_exchange_unadmitted', $stopped->error?->code );
		self::assertFalse( $stopped->error->retryable );
		self::assertFileDoesNotExist( $marker );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( $private, $this->private_tables(), 'The cleanup removed the import, and the rehearsal\'s tables are this suite\'s.' );
	}

	public function test_a_request_whose_exchange_may_have_committed_drops_what_it_cached_before_it_goes_on(): void {
		$this->mysql_only();
		[ $provider, $wire ] = $this->requests();
		$refreshed           = new \ArrayObject( [ 'count' => 0 ] );
		$services            = $this->services(
			refresh: static function () use ( $refreshed ): void {
				++$refreshed['count'];
			},
			connection: $provider
		);
		$job                 = self::before_swap( $services );
		$wire['lose']        = static function (): void {};
		$job                 = self::advance( $services['runner'], $job, static fn ( Job $job ): bool => null === $wire['lose'] );
		// The RENAME committed and its reply was lost. Before the request goes on, for example
		// to schedule the next tick in the cron array, it drops what it cached of the options:
		// that cron array was the earlier generation's. Before, it went on with it.
		self::assertSame( 1, $refreshed['count'] );
		self::assertSame( 'swapping_database', $job->step );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		++$wire['request'];
		$services['clock']->seconds = $job->not_before + 1;
		$applied                    = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 2, $refreshed['count'] );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	/** A copy of this plugin in another folder, whose file is on the site. */
	private const string COPY = 'backups-for-restic-0.2/backups-for-restic.php';

	/** A copy of this plugin in a folder that the site does not have. */
	private const string GONE = 'bfr-old/backups-for-restic.php';

	public function test_another_copy_of_this_plugin_in_the_backups_list_is_named_by_the_review_and_stays_inactive(): void {
		$this->mysql_only();
		$this->build( 'utf8mb4', [ 'active_plugins' => serialize( [ self::COPY, self::SNAPSHOT_PLUGIN, self::GONE ] ) ] );
		$services = $this->services(
			copy: static fn ( string $path ): bool => in_array( $path, [ self::COPY, self::GONE ], true ),
			installed: static fn ( string $path ): bool => in_array( $path, [ self::COPY, self::LATER_PLUGIN ], true )
		);
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		// Before, both started next to this plugin, and the first in the list, the copy, gave every
		// class to both: the running plugin would have run the copy's code.
		self::assertSame(
			[
				'entries' => [
					[
						'plugin' => self::COPY,
						'file'   => true,
					],
					[
						'plugin' => self::GONE,
						'file'   => false,
					],
				],
				'more'    => 0,
			],
			$review['plugins']['copies']
		);
		self::assertSame( [ self::SNAPSHOT_PLUGIN ], array_column( $review['plugins']['activated']['entries'], 'plugin' ) );
		self::assertTrue( $review['plugin']['added'] );
		$applied = self::advance( $services['runner'], $services['changes']->start_apply( $services['source']->id, 1, $review['digest'] ) );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( [ self::COPY, self::GONE ], $applied->data['plugin_copies'] );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $this->options()['active_plugins'] );
	}

	public function test_another_copy_of_this_plugin_in_the_earlier_list_stays_inactive_after_the_undo(): void {
		$this->mysql_only();
		// The running site's list names a copy of this plugin besides this one, as after a move of
		// the plugin to another folder whose earlier folder was kept.
		$this->option( 'active_plugins', serialize( [ self::COPY, self::OWN, self::LATER_PLUGIN ] ) );
		$services = $this->services( copy: static fn ( string $path ): bool => self::COPY === $path );
		$applied  = self::applied( $services );
		$undo     = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertTrue( $undo['applicable'], implode( ',', $undo['blockers'] ) );
		self::assertSame( [ self::COPY ], array_column( $undo['plugins']['copies']['entries'], 'plugin' ) );
		self::assertSame( [ self::LATER_PLUGIN ], array_column( $undo['plugins']['activated']['entries'], 'plugin' ) );
		$undone = self::advance( $services['runner'], $services['changes']->start_undo( $applied->id, 1, $undo['digest'] ) );
		self::assertSame( JobState::Succeeded, $undone->state, $undone->error?->message ?? '' );
		self::assertSame( serialize( [ self::OWN, self::LATER_PLUGIN ] ), $this->options()['active_plugins'] );
	}

	public function test_a_copy_of_this_plugin_that_appears_after_the_review_stops_the_exchange_before_maintenance(): void {
		$this->mysql_only();
		$this->build( 'utf8mb4', [ 'active_plugins' => serialize( [ self::COPY, self::SNAPSHOT_PLUGIN ] ) ] );
		$appeared = new \ArrayObject( [ 'copy' => false ] );
		$services = $this->services( copy: static fn ( string $path ): bool => $appeared['copy'] && self::COPY === $path );
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		self::assertSame( [], $review['plugins']['copies']['entries'] );
		$queued = $services['changes']->start_apply( $services['source']->id, 1, $review['digest'] );
		$job    = self::advance( $services['runner'], $queued, static fn ( Job $job ): bool => 'preflight' !== $job->step );
		self::assertSame( [], $job->data['plugin_copies'] );
		self::assertArrayNotHasKey( 'database_maintenance', $job->data );
		// Its folder is put on the site, with this plugin's header, after the confirmation and its
		// preflight, while the import runs. The exchange finds it on the private target.
		$appeared['copy'] = true;
		$stopped          = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_exchange_changed', $stopped->error?->code );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		// A marker that the cleanup removed would leave no file either: the log says that the site
		// never went into maintenance for the exchange.
		self::assertNotContains( 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.', array_column( $services['jobs']->log( $stopped )->read( 50 ), 'message' ), 'The site never went into maintenance for it.' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_an_administrator_whom_the_site_no_longer_permits_stops_the_exchange_before_maintenance(): void {
		$this->mysql_only();
		$refused  = new \ArrayObject( [ 'now' => false ] );
		$services = $this->services( policy: static fn ( int $id ): array => $refused['now'] ? [ 'database_account' ] : [] );
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		$queued = $services['changes']->start_apply( $services['source']->id, 1, $review['digest'] );
		$job    = self::advance( $services['runner'], $queued, static fn ( Job $job ): bool => 'preflight' !== $job->step );
		self::assertArrayNotHasKey( 'database_maintenance', $job->data );
		// The account loses what the site's policy asks for while the import runs.
		$refused['now'] = true;
		$stopped        = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_exchange_changed', $stopped->error?->code );
		self::assertNotContains( 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.', array_column( $services['jobs']->log( $stopped )->read( 50 ), 'message' ), 'The site never went into maintenance for it.' );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_an_administrator_whom_the_site_no_longer_permits_when_the_admitted_request_comes_stops_the_exchange_before_a_change(): void {
		$this->mysql_only();
		$refused   = new \ArrayObject( [ 'now' => false ] );
		$refreshes = new \ArrayObject( [ 'count' => 0 ] );
		$services  = $this->services(
			refresh: static function () use ( $refreshes ): void {
				++$refreshes['count'];
			},
			policy: static fn ( int $id ): array => $refused['now'] ? [ 'database_account' ] : []
		);
		$private   = $this->private_tables();
		$job       = self::in_maintenance( $services );
		// The account loses what the site's policy asks for while the site waits in maintenance.
		$refused['now'] = true;
		$stopped        = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_exchange_changed', $stopped->error?->code );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( 0, $refreshes['count'], 'No exchange was attempted, so nothing that the request cached had to go.' );
		self::assertSame( $private, $this->private_tables() );
	}

	public function test_a_marker_that_took_the_place_of_the_jobs_own_stops_the_exchange_before_a_change(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = self::in_maintenance( $services );
		// Another updater puts its own marker in place after WordPress admitted the request.
		$marker = $services['site'] . '/.maintenance';
		$theirs = '<?php $upgrading = ' . time() . ';';
		self::assertTrue( unlink( $marker ) );
		self::assertNotFalse( file_put_contents( $marker, $theirs ) );
		$stopped = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'maintenance_failed', $stopped->error?->code );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( $theirs, file_get_contents( $marker ), 'The other updater\'s marker stays.' );
	}

	public function test_an_exchange_that_committed_in_a_request_that_ended_before_recording_it_ends_maintenance_in_the_next_tick(): void {
		$this->mysql_only();
		$refresh  = new \ArrayObject( [ 'busy' => true ] );
		$services = $this->services(
			refresh: static function () use ( $refresh ): void {
				if ( $refresh['busy'] ) {
					$refresh['busy'] = false;
					DatabaseFailed::raise( 'The object cache is busy.', [ 'code' => 'database_restore_busy' ] );
				}
			}
		);
		$job      = self::in_maintenance( $services );
		$marker   = $services['site'] . '/.maintenance';
		self::assertFileExists( $marker );
		// The request that WordPress started in maintenance saved when it began, ran the RENAME and
		// ended before it recorded it, as when PHP stops it at its time limit.
		$job->data['database_swapping_at'] = $services['clock']->now()[0];
		$services['jobs']->save( $job );
		$plan = DatabaseGeneration::load( $this->direct, $job )->exchange();
		( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity( self::OWN ), self::no_copies( ... ) );
		// The next tick finds the exchange committed and leaves maintenance, also where its
		// refresh fails and the job tries again later.
		$job = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		self::assertSame( 'swapping_database', $job->step );
		self::assertGreaterThan( 0, $job->not_before );
		self::assertFileDoesNotExist( $marker );
		self::assertArrayNotHasKey( 'database_maintenance', $job->data );
		$services['clock']->seconds = $job->not_before + 1;
		$applied                    = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_copy_of_this_plugin_written_back_into_the_private_list_stops_the_exchange_under_its_write_barrier(): void {
		$this->mysql_only();
		$this->build( 'utf8mb4', [ 'active_plugins' => serialize( [ self::COPY, self::SNAPSHOT_PLUGIN ] ) ] );
		$services = $this->services( copy: static fn ( string $path ): bool => self::COPY === $path );
		$job      = self::in_maintenance( $services );
		$shadow   = self::private_options( DatabaseGeneration::load( $this->direct, $job )->exchange() );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $this->options( $shadow )['active_plugins'] );
		// Something writes the copy back into the private target while the site waits in maintenance.
		$this->private_option( $shadow, 'active_plugins', serialize( [ self::COPY, self::SNAPSHOT_PLUGIN, self::OWN ] ) );
		$stopped = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_plugins_invalid', $stopped->error?->code );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_an_admitted_request_late_in_the_window_has_the_whole_wait_for_a_request_from_before_maintenance(): void {
		$this->mysql_only();
		// A request from before maintenance keeps its session for another eight seconds of the
		// drain's pauses; the production drain waits for it after the grace that the entry began.
		// Its pauses take no time: the wait is measured on its clock (JumpingClock).
		$earlier = MysqliConnection::connect( $this->database );
		self::assertNotNull( $earlier );
		$clock    = new JumpingClock();
		$slept    = new \ArrayObject( [ 'seconds' => 0.0 ] );
		$drain    = new SessionDrain(
			clock: $clock->now( ... ),
			sleep: static function ( float $seconds ) use ( $clock, $slept, $earlier ): void {
				$clock->pause( $seconds );
				$slept['seconds'] += $seconds;
				if ( $slept['seconds'] >= 8.0 && null === ( $slept['closed'] ?? null ) ) {
					$slept['closed'] = $earlier->mysqli->close();
				}
			}
		);
		$services = $this->services( $drain );
		$job      = self::in_maintenance( $services );
		// The admitted request comes 55 seconds after the entry, inside the window. Before, the
		// wait took its bound from the end of the grace and gave up at once.
		$job->data['database_maintenance'] = (float) $job->data['database_maintenance'] - 55.0;
		$services['jobs']->save( $job );
		self::assertTrue( touch( $services['site'] . '/.maintenance', time() - 55 ) );
		$started = $clock->now();
		$after   = $services['runner']->tick( 30.0 )->job;
		self::assertNotNull( $after );
		self::assertTrue( $slept['closed'] ?? false, 'The request from before maintenance ended during the wait.' );
		self::assertGreaterThanOrEqual( 8.0, $clock->now() - $started );
		self::assertSame( 0, $after->consecutive_failures, (string) json_encode( array_slice( $services['jobs']->log( $after )->read( 20 ), -3 ) ) );
		$applied = $after->state->is_terminal() ? $after : self::advance( $services['runner'], $after );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_session_that_stays_through_every_attempt_ends_the_job_after_five_retries(): void {
		$this->mysql_only();
		$services = $this->services( self::jumping( 0.05, 0.3, 0.3, 0.02, 0.1 ) );
		$job      = self::before_swap( $services );
		// Another session of the site's account stays in the site's database, as a persistent
		// connection, a long WP-CLI process or another application would.
		$stays = MysqliConnection::connect( $this->database );
		self::assertNotNull( $stays );
		$failures = [];
		try {
			for ( $tick = 0; $tick < 60; ++$tick ) {
				$job = $services['runner']->tick( 5.0 )->job ?? $job;
				if ( $job->state->is_terminal() ) {
					break;
				}
				if ( $job->not_before > $services['clock']->seconds ) {
					$failures[]                 = [ $job->consecutive_failures, $job->not_before - $services['clock']->seconds ];
					$services['clock']->seconds = $job->not_before + 1;
				}
			}
		} finally {
			$stays->mysqli->close();
		}
		// Each attempt entered maintenance in a tick of its own, which the runner counts as a
		// step that went well. Before, the count never passed one, the back-off stayed at 30
		// seconds and the job went round through maintenance without end.
		self::assertSame( JobState::Failed, $job->state );
		self::assertSame( 'database_exchange_sessions', $job->error?->code );
		self::assertSame( [ [ 1, 30 ], [ 2, 60 ], [ 3, 120 ], [ 4, 240 ], [ 5, 480 ] ], $failures );
		$entries = array_filter( array_column( $services['jobs']->log( $job )->read( 200 ), 'message' ), static fn ( string $message ): bool => str_starts_with( $message, 'The site is in maintenance' ) );
		self::assertCount( 6, $entries );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_an_admitted_request_that_comes_when_the_maintenance_ended_neither_renews_it_nor_exchanges_and_the_job_tries_again(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = self::in_maintenance( $services );
		// WordPress booted the request under the marker in the last moment of the window, and the
		// request reaches the exchange after the marker stopped holding the site: ordinary
		// requests may have booted with every plugin since. Its look and its renewal are one step,
		// which finds that, and it neither renews the marker nor exchanges. A request came, so the
		// attempt counts, and the job tries again. Before, the job ended as if none had come.
		$marker = $services['site'] . '/.maintenance';
		self::assertTrue( touch( $marker, time() - DatabaseChanges::WINDOW ) );
		$after = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 'swapping_database', $after->step );
		self::assertSame( 1, $after->data['database_exchange_failures'] ?? null );
		self::assertGreaterThan( $services['clock']->seconds, $after->not_before );
		self::assertFileDoesNotExist( $marker );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		$errors = array_values( array_filter( $services['jobs']->log( $after )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( 'database_exchange_lapsed', $errors[0]['context']['code'] ?? null, (string) json_encode( $errors ) );
		self::assertSame( 'The maintenance for the database exchange had ended when the request that WordPress started in it was to begin the exchange: it came, or was held up, too late.', $errors[0]['message'] ?? null );
		$services['clock']->seconds = $after->not_before + 1;
		$applied                    = self::advance( $services['runner'], $after );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
	}

	/**
	 * Whether the site requests itself for the entries into maintenance: off, where the tab with
	 * the job's token is the driver and no request goes to the site itself, or on, where the entry
	 * sends one that runs the attempt.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function chaining(): array {
		return [
			'chaining off' => [ false ],
			'chaining on'  => [ true ],
		];
	}

	#[DataProvider( 'chaining' )]
	public function test_an_admitted_request_that_loses_its_session_before_its_attempt_ends_the_maintenance_and_the_job_tries_again_from_a_new_entry( bool $chained ): void {
		$this->mysql_only();
		// The request that the maintenance admitted loses its session at the first statement of the
		// read that tells whether the exchange ran, before its attempt began: twice in a row, so that
		// the back-off of the second failure, a minute, outlasts the window. Each failure ends its
		// entry: the site leaves maintenance at once, the attempt is counted, and after the back-off
		// the job enters again. Before, the entry stood through the back-off, with the site in
		// maintenance for a request that the runner told to wait, and with chaining off the tick
		// after the second back-off ended the job as unadmitted, although a request had come.
		[ $provider, $wire ] = $this->requests();
		$services            = $this->services(
			connection: $provider,
			requests: static fn ( Job $job ): ?bool => $chained,
			driver: static fn ( Job $job, bool $requests ): ?string => $requests ? 'loopback' : 'page'
		);
		$job                 = self::in_maintenance( $services );
		$marker              = $services['site'] . '/.maintenance';
		for ( $failure = 1; $failure <= 2; ++$failure ) {
			self::assertSame( 'maintenance', DatabaseChanges::exchange( $job ) );
			self::assertSame( $chained, isset( $job->data['database_chain'] ) );
			++$wire['request'];
			$wire['locks'] = [ false ];
			$job           = $services['runner']->tick( 0.08 )->job;
			self::assertNotNull( $job );
			self::assertSame( [], $wire['locks'], 'The admitted request lost its session at the witness read.' );
			self::assertSame( JobState::Running, $job->state, $job->error?->message ?? '' );
			self::assertSame( 'swapping_database', $job->step );
			// The site left maintenance at the failure: no back-off stands inside one.
			self::assertFileDoesNotExist( $marker );
			self::assertNull( DatabaseChanges::exchange( $job ) );
			foreach ( [ 'database_maintenance', 'database_admitted', 'database_chain', 'database_swapping_at', 'database_waiting_since' ] as $key ) {
				self::assertArrayNotHasKey( $key, $job->data );
			}
			// Counted as any failed attempt, with the runner's back-off.
			self::assertSame( $failure, $job->data['database_exchange_failures'] ?? null );
			self::assertSame( $failure, $job->consecutive_failures );
			self::assertSame( $services['clock']->seconds + 30 * 2 ** ( $failure - 1 ), $job->not_before );
			$errors = array_values( array_filter( $services['jobs']->log( $job )->read( 100 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
			self::assertCount( $failure, $errors, (string) json_encode( $errors ) );
			self::assertSame( 'database_restore_busy', $errors[ $failure - 1 ]['context']['code'] ?? null );
			// A request in the back-off finds the site up, and the runner tells it to wait.
			++$wire['request'];
			self::assertSame( 'waiting', $services['runner']->tick( 0.08 )->status );
			self::assertFileDoesNotExist( $marker );
			// After the back-off, the next tick enters again.
			$services['clock']->seconds = $job->not_before;
			$job                        = $services['runner']->tick( 0.08 )->job;
			self::assertNotNull( $job );
			self::assertSame( JobState::Running, $job->state, $job->error?->message ?? '' );
			self::assertFileExists( $marker );
		}
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $job ) );
		++$wire['request'];
		$applied = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		$log = array_column( $services['jobs']->log( $applied )->read( 100 ), 'message' );
		self::assertCount( 3, array_keys( $log, 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.', true ) );
		self::assertCount( 1, array_keys( $log, 'The database exchange ran in a request that WordPress started in maintenance.', true ) );
	}

	/**
	 * A tick at the exchange that fails at the read of whether it ran, before an attempt of its
	 * own: whether the maintenance admitted its request, whether the marker still held the site
	 * then, whether the entry was made at an exact second (it comes back from the document as an
	 * integer), and whether the tick ends the entry.
	 *
	 * @return array<string, array{bool, bool, bool, bool}>
	 */
	public static function failed_ticks(): array {
		return [
			'admitted, after its marker lapsed'     => [ true, false, false, true ],
			'admitted, entered at an exact second'  => [ true, true, true, true ],
			'from before the maintenance, while its marker holds' => [ false, true, false, true ],
			'not admitted, after the marker lapsed' => [ false, false, false, false ],
		];
	}

	#[DataProvider( 'failed_ticks' )]
	public function test_a_tick_that_fails_before_an_attempt_ends_the_entry_where_it_runs_in_the_maintenance( bool $admitted, bool $holds, bool $exact, bool $ends ): void {
		$this->mysql_only();
		// With chaining off. A request that the maintenance admitted, which may have been held up
		// beyond the window before its read, or one from before the maintenance while the marker
		// holds the site: its failure ends the entry, and the job tries again. Before, the entry
		// stood through the back-off, and where the marker had lapsed, the next tick ended the job
		// as unadmitted although that request had come. A tick that the maintenance did not admit
		// after the marker lapsed runs outside any maintenance: its back-off leaves the entry to the
		// next tick, which ends it as it finds it, here without any request that came.
		[ $provider, $wire ] = $this->requests();
		$gate                = new \ArrayObject( [ 'admitted' => $admitted ] );
		$services            = $this->services(
			connection: $provider,
			admitted: static fn ( string $job ): bool => $gate['admitted'],
			requests: static fn ( Job $job ): ?bool => false,
			driver: static fn ( Job $job, bool $requests ): ?string => 'page'
		);
		$job                 = self::in_maintenance( $services );
		$marker              = $services['site'] . '/.maintenance';
		if ( $exact ) {
			$entered = $job->data['database_maintenance'] ?? null;
			self::assertTrue( is_float( $entered ) || is_int( $entered ) );
			$job->data['database_maintenance'] = (int) floor( (float) $entered );
			$services['jobs']->save( $job );
			self::assertIsInt( $services['jobs']->get( $job->id )?->data['database_maintenance'] ?? null );
		}
		if ( ! $holds ) {
			self::assertTrue( touch( $marker, time() - DatabaseChanges::WINDOW ) );
		}
		++$wire['request'];
		$wire['locks'] = [ false ];
		$after         = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $after );
		self::assertSame( [], $wire['locks'], 'The tick lost its session at the witness read.' );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 1, $after->consecutive_failures );
		self::assertGreaterThan( $services['clock']->seconds, $after->not_before );
		if ( $ends ) {
			self::assertFileDoesNotExist( $marker );
			self::assertNull( DatabaseChanges::exchange( $after ) );
			self::assertSame( 1, $after->data['database_exchange_failures'] ?? null );
			$services['clock']->seconds = $after->not_before;
			++$wire['request'];
			$entered = $services['runner']->tick( 0.08 )->job;
			self::assertNotNull( $entered );
			self::assertSame( 'maintenance', DatabaseChanges::exchange( $entered ), 'After the back-off the job entered again.' );
			$gate['admitted'] = true;
			$applied          = self::advance( $services['runner'], $entered );
			self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
			return;
		}
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $after ), 'The entry stands with its lapsed marker, which holds nothing.' );
		self::assertFalse( ( new FileMaintenance( $services['site'] ) )->holds( $after->id, $services['jobs']->directory( $after ), DatabaseChanges::WINDOW ) );
		self::assertArrayNotHasKey( 'database_exchange_failures', $after->data );
		$services['clock']->seconds = $after->not_before;
		++$wire['request'];
		$stopped = self::advance( $services['runner'], $after );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_exchange_unadmitted', $stopped->error?->code );
		self::assertFileDoesNotExist( $marker );
	}

	public function test_a_tick_that_fails_where_the_jobs_marker_stands_without_its_entry_counts_no_attempt(): void {
		$this->mysql_only();
		// The entry writes the marker before it saves the job with the entry: a process stopped
		// between the two leaves the job's marker without an entry. A request that this marker
		// admits and that fails before an attempt has no entry to end: no attempt of the exchange is
		// counted, the marker stops holding the site with its window, as before, and after the
		// back-off the job enters again over it.
		[ $provider, $wire ] = $this->requests();
		$services            = $this->services(
			connection: $provider,
			admitted: static fn ( string $job ): bool => true,
			requests: static fn ( Job $job ): ?bool => false,
			driver: static fn ( Job $job, bool $requests ): ?string => 'page'
		);
		$job                 = self::in_maintenance( $services );
		$marker              = $services['site'] . '/.maintenance';
		unset( $job->data['database_maintenance'] );
		$services['jobs']->save( $job );
		++$wire['request'];
		$wire['locks'] = [ false ];
		$after         = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $after );
		self::assertSame( [], $wire['locks'], 'The tick lost its session at the witness read.' );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 1, $after->consecutive_failures );
		self::assertArrayNotHasKey( 'database_exchange_failures', $after->data );
		self::assertFileExists( $marker );
		$services['clock']->seconds = $after->not_before;
		++$wire['request'];
		$entered = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $entered );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $entered ), 'After the back-off the job entered again.' );
		$applied = self::advance( $services['runner'], $entered );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertArrayNotHasKey( 'database_exchange_failures', $applied->data );
	}

	public function test_a_cleanup_that_completes_a_committed_exchange_counts_no_attempt_where_its_read_fails(): void {
		$this->mysql_only();
		// An admitted request ran the RENAME and was stopped before it recorded it, and the job is
		// cancelled. Its cleanup finds the exchange committed and completes it (reconcile(), then
		// swap()), whose read loses the session: the cleanup tries again in a later tick, and counts
		// no attempt, since it ran none.
		[ $provider, $wire ] = $this->requests();
		$services            = $this->services( connection: $provider );
		$job                 = self::in_maintenance( $services );
		$entered             = $job->data['database_maintenance'] ?? null;
		self::assertTrue( is_float( $entered ) || is_int( $entered ) );
		$job->data['database_swapping_at'] = $services['clock']->now()[0];
		$job->data['database_admitted']    = $entered;
		$services['jobs']->save( $job );
		$plan = DatabaseGeneration::load( $this->direct, $job )->exchange();
		( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity( self::OWN ), self::no_copies( ... ) );
		$services['jobs']->request_cancel( $job );
		++$wire['request'];
		$wire['locks'] = [ true, false ];
		$after         = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertSame( [], $wire['locks'], 'The cleanup found the exchange committed, and lost its session at the read of its completion.' );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 'cleaning_up', $after->step );
		self::assertArrayNotHasKey( 'database_exchange_failures', $after->data );
		++$wire['request'];
		$done = self::advance( $services['runner'], $after );
		self::assertSame( JobState::Succeeded, $done->state, $done->error?->message ?? '' );
		self::assertArrayNotHasKey( 'database_exchange_failures', $done->data );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_without_a_request_that_the_plugin_starts_the_exchange_waits_with_the_site_up_and_then_ends(): void {
		$this->mysql_only();
		// A cron service's requests to a site that does not request itself, with the page closed:
		// no tick has a request on its way that WordPress would start in maintenance. Before, the
		// first such tick put the site into maintenance for two minutes and the job failed.
		$services = $this->services( driver: static fn ( Job $job ): ?string => null );
		$private  = $this->private_tables();
		$job      = self::before_swap( $services );
		$marker   = $services['site'] . '/.maintenance';
		for ( $tick = 0; $tick < 3; ++$tick ) {
			$job = $services['runner']->tick( 0.08 )->job;
			self::assertNotNull( $job );
			self::assertSame( JobState::Running, $job->state );
			self::assertSame( 'swapping_database', $job->step );
			self::assertSame( 'waiting', DatabaseChanges::exchange( $job ) );
			self::assertFalse( $services['changes']->awaits_admission( $job ) );
			self::assertFileDoesNotExist( $marker );
			$services['clock']->seconds += 60;
		}
		$entries = $services['jobs']->log( $job )->read( 50 );
		$log     = array_column( $entries, 'message' );
		$waits   = array_values( array_filter( $entries, static fn ( array $entry ): bool => str_starts_with( $entry['message'], 'The database exchange waits for the Restores tab' ) ) );
		self::assertCount( 1, $waits, 'The job says once what it waits for.' );
		$since = $job->data['database_waiting_since'] ?? null;
		self::assertIsInt( $since );
		self::assertSame( [ 'until' => $since + DatabaseChanges::WAIT ], $waits[0]['context'] );
		self::assertNotContains( 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.', $log );
		// A second before the end of the wait it still waits; at its end the job ends.
		$services['clock']->seconds = $since + DatabaseChanges::WAIT - 1;
		$job                        = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		self::assertSame( JobState::Running, $job->state );
		$services['clock']->seconds = $since + DatabaseChanges::WAIT;
		$stopped                    = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_exchange_unadmitted', $stopped->error?->code );
		self::assertFalse( $stopped->error->retryable );
		self::assertFileDoesNotExist( $marker );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( $private, $this->private_tables(), 'The cleanup removed the import.' );
	}

	public function test_a_job_whose_tick_finds_no_request_of_the_site_to_itself_since_its_confirmation_waits_one_tick_and_says_so(): void {
		$this->mysql_only();
		// Its first tick ran in a request that arrived before the job was confirmed, which says
		// nothing of this job. The next request that the site sends to itself, which that tick
		// chains, arrives after the confirmation, and its tick takes the site into maintenance.
		// Before, the request counted for itself whenever it arrived, and the line of a job that
		// waited said that the site did not request itself.
		$asked    = new \ArrayObject();
		$services = $this->services(
			admitted: static fn ( string $job ): bool => false,
			requests: static function ( Job $job ) use ( $asked ): ?bool {
				$asked[] = $job->id;
				return 1 === count( $asked ) ? null : true;
			},
			driver: static fn ( Job $job, bool $requests ): ?string => $requests ? 'loopback' : null
		);
		$preview  = $services['changes']->preview( $services['source']->id, 1 );
		$queued   = $services['changes']->start_apply( $services['source']->id, 1, $preview['digest'] );
		$job      = self::advance( $services['runner'], $queued, static fn ( Job $job ): bool => isset( $job->data['database_waiting_since'] ) || isset( $job->data['database_maintenance'] ) );
		self::assertSame( 'waiting', DatabaseChanges::exchange( $job ) );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		$waits = array_values( array_filter( array_column( $services['jobs']->log( $job )->read( 50 ), 'message' ), static fn ( string $message ): bool => str_starts_with( $message, 'The database exchange waits for the Restores tab' ) ) );
		self::assertSame( [ 'The database exchange waits for the Restores tab, open in the browser that confirmed it, or for "wp backups-for-restic tick" at a terminal: no request that the site sent to itself has arrived during the job yet, and no other request starts the one that runs the exchange. The site stays up meanwhile.' ], $waits );
		$job = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $job ), 'The next tick, in a request that arrived after the confirmation, entered.' );
		self::assertArrayNotHasKey( 'database_waiting_since', $job->data );
		self::assertCount( 1, $services['keys'] );
		self::assertSame( $services['keys'][0], $job->data['database_chain'] ?? null );
	}

	public function test_a_job_on_a_site_that_does_not_request_itself_says_so_while_it_waits(): void {
		$this->mysql_only();
		$services = $this->services( requests: static fn ( Job $job ): ?bool => false, driver: static fn ( Job $job, bool $requests ): ?string => $requests ? 'loopback' : null );
		$job      = self::advance( $services['runner'], self::before_swap( $services ), static fn ( Job $job ): bool => isset( $job->data['database_waiting_since'] ) );
		$waits    = array_values( array_filter( array_column( $services['jobs']->log( $job )->read( 50 ), 'message' ), static fn ( string $message ): bool => str_starts_with( $message, 'The database exchange waits for the Restores tab' ) ) );
		self::assertSame( [ 'The database exchange waits for the Restores tab, open in the browser that confirmed it, or for "wp backups-for-restic tick" at a terminal: the site does not request itself, and no other request starts the one that runs the exchange. The site stays up meanwhile.' ], $waits );
	}

	public function test_a_request_that_the_plugin_starts_ends_the_wait_and_takes_the_site_into_maintenance(): void {
		$this->mysql_only();
		$driver   = new \ArrayObject( [ 'now' => null ] );
		$services = $this->services( driver: static fn ( Job $job ): ?string => $driver['now'] );
		$job      = self::before_swap( $services );
		$job      = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		self::assertSame( 'waiting', DatabaseChanges::exchange( $job ) );
		// The Restores tab, open in the browser that confirmed the restore, sends its tick.
		$driver['now'] = 'page';
		$job           = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $job ) );
		self::assertFileExists( $services['site'] . '/.maintenance' );
		self::assertArrayNotHasKey( 'database_waiting_since', $job->data );
		$entered = array_values( array_filter( $services['jobs']->log( $job )->read( 50 ), static fn ( array $entry ): bool => str_starts_with( $entry['message'], 'The site is in maintenance' ) ) );
		self::assertSame(
			[
				'driver'  => 'page',
				'chained' => true,
			],
			$entered[0]['context'] ?? null
		);
		$applied = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertNull( DatabaseChanges::exchange( $applied ) );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	/**
	 * How long after the beginning of its wait a tick with a driver comes, and whether it may still
	 * take the site into maintenance.
	 *
	 * @return array<string, array{int, bool}>
	 */
	public static function late_drivers(): array {
		return [
			'a second before the end of the wait' => [ DatabaseChanges::WAIT - 1, true ],
			'at the end of the wait'              => [ DatabaseChanges::WAIT, false ],
			'a second after it'                   => [ DatabaseChanges::WAIT + 1, false ],
		];
	}

	#[DataProvider( 'late_drivers' )]
	public function test_a_job_whose_wait_is_over_ends_whatever_driver_its_next_tick_has( int $after, bool $enters ): void {
		$this->mysql_only();
		// The tab that confirmed the restore is opened again, on a site where nothing else ticked
		// the job: the job was said to end after its wait, and it does, before the tick asks for a
		// driver. Before, only a tick without a driver looked at the wait, and the tab's tick took the
		// site into maintenance and exchanged.
		$driver   = new \ArrayObject( [ 'now' => null ] );
		$missed   = new \ArrayObject();
		$services = $this->services(
			driver: static fn ( Job $job ): ?string => $driver['now'],
			missed: static function ( ?string $key, float $since ) use ( $missed ): bool {
				$missed[] = [ $key, $since ];
				return true;
			}
		);
		$job      = self::before_swap( $services );
		$job      = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		self::assertSame( 'waiting', DatabaseChanges::exchange( $job ) );
		$since                      = $job->data['database_waiting_since'] ?? null;
		$driver['now']              = 'page';
		$services['clock']->seconds = (int) $since + $after;
		$job                        = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		$log = array_column( $services['jobs']->log( $job )->read( 50 ), 'message' );
		if ( $enters ) {
			self::assertSame( 'maintenance', DatabaseChanges::exchange( $job ) );
			self::assertFileExists( $services['site'] . '/.maintenance' );
			self::assertSame( [], $missed->getArrayCopy() );
			$job = self::advance( $services['runner'], $job );
			self::assertSame( JobState::Succeeded, $job->state, $job->error?->message ?? '' );
			return;
		}
		$stopped = $job->state->is_terminal() ? $job : self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_exchange_unadmitted', $stopped->error?->code );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertNotContains( 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.', $log, 'The site never went into maintenance for it.' );
		self::assertSame( [ [ null, DatabaseChanges::since( $stopped ) ] ], $missed->getArrayCopy(), 'The requests that went missing during the wait are recorded.' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_an_entry_whose_request_could_not_be_sent_keeps_the_time_since_which_the_job_waits(): void {
		$this->mysql_only();
		// The job waits with the site up. At second 899 of its wait a tick finds that the site
		// requests itself and enters maintenance under loopback, and the request that it counts on
		// cannot be sent: the site leaves maintenance in that tick, and the wait goes on from where it
		// was, so that the tick at second 900 ends the job. Before, that entry began the wait of 15
		// minutes again.
		$requests = new \ArrayObject( [ 'now' => null ] );
		$missed   = new \ArrayObject();
		$services = $this->services(
			admitted: static fn ( string $job ): bool => false,
			driver: static fn ( Job $job, bool $known ): ?string => $known ? 'loopback' : null,
			chain: static fn ( Job $job, string $key ): bool => false,
			missed: static function ( ?string $key, float $since ) use ( $missed ): bool {
				$missed[] = [ $key, $since ];
				return true;
			},
			requests: static fn ( Job $job ): ?bool => $requests['now']
		);
		$job      = self::before_swap( $services );
		$job      = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		self::assertSame( 'waiting', DatabaseChanges::exchange( $job ) );
		$since = $job->data['database_waiting_since'] ?? null;
		self::assertIsInt( $since );
		$requests['now']            = true;
		$services['clock']->seconds = $since + DatabaseChanges::WAIT - 1;
		$job                        = $services['runner']->tick( 0.08 )->job;
		self::assertNotNull( $job );
		$log = array_column( $services['jobs']->log( $job )->read( 50 ), 'message' );
		self::assertContains( 'The request that the site sends to itself for the database exchange could not be sent, so the site left maintenance at once.', $log );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'waiting', DatabaseChanges::exchange( $job ) );
		self::assertSame( $since, $job->data['database_waiting_since'] ?? null, 'The wait goes on from the time since which the job waited.' );
		$services['clock']->seconds = $since + DatabaseChanges::WAIT;
		$stopped                    = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_exchange_unadmitted', $stopped->error?->code );
		self::assertSame( [ [ null, DatabaseChanges::since( $stopped ) ] ], $missed->getArrayCopy() );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_the_admitted_request_keeps_the_site_in_maintenance_while_it_waits_for_earlier_requests(): void {
		$this->mysql_only();
		// A request from before maintenance keeps its session for three seconds of the wait. At
		// the wait's first pause the marker's last renewal is made three seconds short of the
		// window: without a renewal it no longer holds the site three seconds into the wait, and
		// each renewal finds it holding still. The pauses take no time, and the marker's age is
		// read on the drain's clock (JumpingClock), which is ahead of the real one by them.
		$earlier = MysqliConnection::connect( $this->database );
		self::assertNotNull( $earlier );
		$clock        = new JumpingClock();
		$seen         = new \ArrayObject( [ 'slept' => 0.0 ] );
		$site         = new \ArrayObject( [ 'root' => '' ] );
		$drain        = new SessionDrain(
			0.05,
			10.0,
			5.0,
			0.05,
			0.1,
			$clock->now( ... ),
			static function ( float $seconds ) use ( $clock, $seen, $site, $earlier ): void {
				$marker = $site['root'] . '/.maintenance';
				if ( 0.0 === $seen['slept'] ) {
					touch( $marker, (int) $clock->now() - DatabaseChanges::WINDOW + 3 );
				}
				$clock->pause( $seconds );
				$seen['slept'] += $seconds;
				if ( $seen['slept'] >= 3.0 && ! isset( $seen['held'] ) ) {
					clearstatcache( true );
					// The gate's own test of the marker: it holds for a request that boots now.
					$seen['held'] = (int) $clock->now() - (int) filemtime( $marker ) < DatabaseChanges::WINDOW;
					$earlier->mysqli->close();
				}
			}
		);
		$services     = $this->services( $drain );
		$site['root'] = $services['site'];
		$job          = self::in_maintenance( $services );
		$applied      = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		// Before, only the admitted request's start renewed the marker, and three seconds into
		// the wait it no longer held the site: ordinary requests booted with every plugin.
		self::assertTrue( $seen['held'] ?? false, 'The wait renewed the marker.' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_the_review_of_a_site_in_latin1_reads_the_backups_roles_and_plugins_as_wordpress_does_on_either_server(): void {
		// The rehearsal and the review, which MariaDB runs too, read the values in latin1, as the
		// site's connection receives them: a role and a capability whose names are not ASCII,
		// and a plugin path that is not either.
		$backup              = WordPressRoles::defaults();
		$backup['redacteur'] = [
			'name'         => 'Rédacteur',
			'capabilities' => [
				'read'                => true,
				'éditer_les_articles' => true,
			],
		];
		$this->build(
			'latin1',
			[
				'wp_user_roles'  => serialize( $backup ),
				'active_plugins' => serialize( [ 'plügin/plügin.php' ] ),
			]
		);
		$earlier                              = $backup;
		$earlier['redacteur']['capabilities'] = [ 'read' => true ];
		$this->option( 'wp_user_roles', serialize( $earlier ) );
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertSame( [], array_intersect( [ 'database_roles_invalid', 'database_plugins_invalid', 'database_admin_capabilities_unreadable' ], $review['blockers'] ), implode( ',', $review['blockers'] ) );
		$roles = array_column( $review['roles']['entries'], null, 'role' );
		self::assertSame( [ 'redacteur' ], array_keys( $roles ) );
		self::assertSame( [ 'éditer_les_articles' ], $roles['redacteur']['added']['entries'] );
		self::assertSame( [ 'plügin/plügin.php' ], array_column( $review['plugins']['activated']['entries'], 'plugin' ) );
	}

	public function test_a_role_that_the_sites_connection_cannot_receive_is_refused_as_one_that_it_cannot_carry_on_either_server(): void {
		// Tables in utf8mb4 and a connection in latin1, and a role whose name another client
		// wrote in letters that latin1 lacks: WordPress reads them as question marks, and the
		// lengths of the role map no longer match. MariaDB warns about the conversion, MySQL does
		// not. Before 2026-11-28 the warning ended MariaDB's rehearsal without a code; before
		// 2026-12-07 both refused the role map as one that WordPress does not write.
		$backup             = WordPressRoles::defaults();
		$backup['redaktor'] = [
			'name'         => 'Редактор',
			'capabilities' => [ 'read' => true ],
		];
		$this->build( 'utf8mb4', [ 'wp_user_roles' => serialize( $backup ) ] );
		self::assertTrue( $this->db->mysqli->set_charset( 'latin1' ) );
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertFalse( $review['applicable'] );
		self::assertContains( 'database_charset_lossy', $review['blockers'] );
		self::assertNotContains( 'database_roles_invalid', $review['blockers'] );
		self::assertFalse( self::report( $services )['wordpress_state']['user_roles'], 'The rehearsal recorded the role map as one that the connection cannot carry.' );
	}

	public function test_a_list_whose_letters_the_sites_connection_turns_into_as_many_question_marks_is_refused_on_either_server(): void {
		// Tables in latin1 that hold the UTF-8 bytes that WordPress wrote through a connection in
		// latin1, and a site whose connection uses cp1251 now (DB_CHARSET), which lacks the
		// letters that the two bytes of ü are in latin1: the server sends each of them as a
		// question mark, MySQL without a warning, and plügin/plügin.php keeps its length as
		// pl??gin/pl??gin.php. A role whose name has a question mark of its own is carried.
		$backup          = WordPressRoles::defaults();
		$backup['what?'] = [
			'name'         => 'What?',
			'capabilities' => [ 'read' => true ],
		];
		$this->build(
			'latin1',
			[
				'wp_user_roles'  => serialize( $backup ),
				'active_plugins' => serialize( [ 'plügin/plügin.php' ] ),
			]
		);
		self::assertTrue( $this->db->mysqli->set_charset( 'cp1251' ) );
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		// Before, MySQL's review accepted pl??gin/pl??gin.php, listed it among the plugins that
		// start and let the exchange write it into the list; MariaDB's refused the list as one that
		// WordPress does not write.
		self::assertFalse( $review['applicable'] );
		self::assertContains( 'database_charset_lossy', $review['blockers'] );
		self::assertSame( [], array_intersect( [ 'database_plugins_invalid', 'database_roles_invalid' ], $review['blockers'] ) );
		self::assertFalse( self::report( $services )['wordpress_state']['active_plugins'] );
		self::assertContains( 'what?', array_column( $review['roles']['entries'], 'role' ), 'The role map, which the connection carries, reads as before.' );
	}

	public function test_an_own_record_that_the_sites_connection_cannot_carry_is_refused_at_the_review_on_either_server(): void {
		// Tables in latin1 with the UTF-8 bytes that WordPress wrote through a connection in
		// latin1, and a site whose connection uses cp1251 now, as in the test of the list above.
		// The approving administrator's own record names a capability with an ü: the server sends
		// its two bytes as question marks, and the record keeps its lengths as pr??fen.
		$this->build( 'latin1' );
		$own = serialize(
			[
				'administrator' => true,
				'prüfen'        => true,
			]
		);
		$this->db->execute( 'UPDATE wp_usermeta SET meta_value=' . self::text( $own ) . " WHERE user_id=1 AND meta_key='wp_capabilities'" );
		self::assertSame( 1, $this->db->mysqli->affected_rows );
		self::assertTrue( $this->db->mysqli->set_charset( 'cp1251' ) );
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		// Before, the review read the record as the connection gave it, found the administrator's
		// role in it and was applicable; the exchange, which reads the record converted, stopped
		// at it in its maintenance, after the confirmation.
		self::assertFalse( $review['applicable'] );
		self::assertContains( 'database_charset_lossy', $review['blockers'] );
		self::assertSame( [], array_intersect( [ 'database_admin_capabilities', 'database_admin_capabilities_unreadable', 'database_roles_invalid', 'database_plugins_invalid' ], $review['blockers'] ), implode( ',', $review['blockers'] ) );
		// The same record through the connection that wrote it is carried.
		self::assertTrue( $this->db->mysqli->set_charset( 'latin1' ) );
		$carried = $services['changes']->preview( $services['source']->id, 1 );
		self::assertNotContains( 'database_charset_lossy', $carried['blockers'] );
	}

	public function test_a_list_of_the_running_site_that_its_connection_cannot_carry_is_not_compared_on_either_server(): void {
		// The running site's own list, which the exchange discards, with a path that the site's
		// connection in cp1251 gives as pl??gin/pl??gin.php: it is read for the comparison only.
		$this->build( 'latin1' );
		$this->option( 'active_plugins', serialize( [ self::OWN, 'plügin/plügin.php' ] ) );
		self::assertTrue( $this->db->mysqli->set_charset( 'cp1251' ) );
		$services = $this->services();
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		// Before, the review compared the path with its question marks and listed it as a plugin
		// that the restore deactivates.
		self::assertFalse( $review['plugins']['readable'] );
		self::assertSame( [], $review['plugins']['deactivated']['entries'] );
		self::assertTrue( $review['roles']['readable'], 'The role map, which the connection carries, is compared as before.' );
		self::assertNotContains( 'database_charset_lossy', $review['blockers'] );
	}

	public function test_an_exchange_whose_site_cannot_carry_the_list_any_more_stops_before_it_writes_it(): void {
		$this->mysql_only();
		// The review in latin1, then the site's connection in cp1251, which lacks the letters that
		// the two bytes of ü are in latin1, from the moment the tick that enters maintenance asks
		// for the driver, right before it adds this plugin to the backup's list.
		$this->build( 'latin1', [ 'active_plugins' => serialize( [ 'plügin/plügin.php' ] ) ] );
		$site     = $this->db->mysqli;
		$services = $this->services(
			driver: static function () use ( $site ): string {
				self::assertTrue( $site->set_charset( 'cp1251' ) );
				return 'loopback';
			}
		);
		$review   = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $review['applicable'], implode( ',', $review['blockers'] ) );
		try {
			$failed = self::advance( $services['runner'], $services['changes']->start_apply( $services['source']->id, 1, $review['digest'] ) );
		} finally {
			self::assertTrue( $this->db->mysqli->set_charset( 'latin1' ) );
		}
		// Before, MySQL read pl??gin/pl??gin.php, and the exchange wrote it with this plugin into the
		// list of the generation that it brought live: the letters were gone for good.
		self::assertSame( JobState::Failed, $failed->state );
		self::assertSame( 'database_charset_lossy', $failed->error?->code );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( serialize( [ self::OWN, self::LATER_PLUGIN ] ), $this->options()['active_plugins'] );
	}

	public function test_a_retry_activates_again_and_keeps_the_reviewed_copy_of_this_plugin_out(): void {
		$this->mysql_only();
		$this->build( 'utf8mb4', [ 'active_plugins' => serialize( [ self::COPY, self::SNAPSHOT_PLUGIN ] ) ] );
		$services = $this->services( self::jumping( 0.05, 0.3, 0.3, 0.02, 0.1 ), copy: static fn ( string $path ): bool => self::COPY === $path );
		$job      = self::in_maintenance( $services );
		self::assertSame( [ self::COPY ], $job->data['plugin_copies'] );
		// The first attempt waits in vain for a request from before maintenance and is tried again;
		// the first activation already left the reviewed copy out of the list.
		$earlier = MysqliConnection::connect( $this->database );
		self::assertNotNull( $earlier );
		$job = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $job );
		self::assertSame( 1, $job->consecutive_failures );
		$earlier->mysqli->close();
		$services['clock']->seconds = $job->not_before + 1;
		// Before, the retry's activation found no copy in the list and stopped the job as changed.
		$applied = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $this->options()['active_plugins'] );
	}

	public function test_a_second_activation_accepts_the_reviewed_copies_that_it_left_out_and_refuses_a_new_one(): void {
		$this->mysql_only();
		$this->build( 'utf8mb4', [ 'active_plugins' => serialize( [ self::COPY, self::SNAPSHOT_PLUGIN ] ) ] );
		$plan       = $this->prepared();
		$shadow     = self::private_options( $plan );
		$exchange   = new TableExchange( $this->direct );
		$continuity = Continuity::of( [ 'manage_options', ...WordPressRoles::DATABASE ], self::OWN, [ self::COPY ] );
		$reviewed   = static fn ( array $entries ): array => array_values( array_intersect( $entries, [ self::COPY ] ) );
		$exchange->activate( $plan, false, $continuity, $reviewed );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $this->options( $shadow )['active_plugins'] );
		$exchange->activate( $plan, false, $continuity, $reviewed );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $this->options( $shadow )['active_plugins'], 'The second activation changes nothing.' );
		try {
			// The snapshot plugin's folder now holds a copy of this plugin, which no review found.
			$exchange->activate( $plan, false, $continuity, static fn ( array $entries ): array => array_values( array_intersect( $entries, [ self::COPY, self::SNAPSHOT_PLUGIN ] ) ) );
			self::fail( 'A copy that the review did not find was accepted.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_exchange_changed', $refused->context()['code'] ?? null );
		}
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $this->options( $shadow )['active_plugins'] );
	}

	public function test_a_copy_of_this_plugin_that_appears_while_the_site_waits_in_maintenance_stops_the_exchange_under_its_write_barrier(): void {
		$this->mysql_only();
		$appeared = new \ArrayObject(
			[
				'armed' => false,
				'now'   => false,
			]
		);
		$services = $this->services(
			connection: fn (): Connection => $this->watched(
				static function ( string $sql ): void {},
				static function ( string $sql ) use ( $appeared ): void {
					if ( $appeared['armed'] && str_starts_with( $sql, 'LOCK TABLES ' ) && str_contains( $sql, 'wp_options' ) ) {
						$appeared['now'] = true;
					}
				}
			),
			copy: static fn ( string $path ): bool => $appeared['now'] && self::SNAPSHOT_PLUGIN === $path
		);
		$job      = self::in_maintenance( $services );
		self::assertSame( [], $job->data['plugin_copies'] );
		// The folder of an entry of the backup's list receives this plugin's header once the write
		// barrier holds the live tables, so that only the check under it can see the copy. Before,
		// the admitted request checked only the copies that the review had found, and both copies
		// started after the exchange; the test made the copy appear before the admitted request
		// began, which a check before the barrier alone saw as well.
		$appeared['armed'] = true;
		$stopped           = self::advance( $services['runner'], $job );
		self::assertTrue( $appeared['now'], 'The copy appeared after the live tables were locked.' );
		self::assertSame( JobState::Failed, $stopped->state );
		self::assertSame( 'database_plugins_invalid', $stopped->error?->code );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertSame( serialize( [ self::OWN, self::LATER_PLUGIN ] ), $this->options()['active_plugins'] );
	}

	/**
	 * A backup's list with more plugins that start and more copies of this plugin than the review
	 * shows, whose last two entries are a copy in one review and not in the other.
	 *
	 * @return array{list<string>,string,string} The list and the two entries.
	 */
	private static function crowded_list(): array {
		$plugins = array_map( static fn ( int $i ): string => sprintf( 'plugin-%03d/plugin.php', $i ), range( 1, 51 ) );
		$copies  = array_map( static fn ( int $i ): string => sprintf( 'copy-%03d/backups-for-restic.php', $i ), range( 1, 50 ) );
		return [ [ ...$plugins, ...$copies, 'copy-x/backups-for-restic.php', 'copy-y/backups-for-restic.php' ], 'copy-x/backups-for-restic.php', 'copy-y/backups-for-restic.php' ];
	}

	public function test_the_digest_of_an_apply_binds_every_copy_of_this_plugin_also_beyond_those_that_the_review_shows(): void {
		[ $list, $x, $y ] = self::crowded_list();
		$this->build( 'utf8mb4', [ 'active_plugins' => serialize( $list ) ] );
		$last     = new \ArrayObject( [ 'copy' => $x ] );
		$services = $this->services( copy: static fn ( string $path ): bool => str_starts_with( $path, 'copy-0' ) || $last['copy'] === $path );
		$first    = $services['changes']->preview( $services['source']->id, 1 );
		// Another file on the site makes the other of the two last entries a copy.
		$last['copy'] = $y;
		$second       = $services['changes']->preview( $services['source']->id, 1 );
		// Both reviews show the same: the first fifty copies and the first fifty plugins that start.
		self::assertSame( 1, $first['plugins']['copies']['more'] );
		self::assertSame( $first['plugins'], $second['plugins'] );
		// Before, the digest bound only what the review shows, and a confirmation of the first was
		// one of the second.
		self::assertNotSame( $first['digest'], $second['digest'] );
	}

	public function test_the_digest_of_an_undo_binds_every_copy_of_this_plugin_also_beyond_those_that_the_review_shows(): void {
		$this->mysql_only();
		[ $list, $x, $y ] = self::crowded_list();
		$last             = new \ArrayObject( [ 'copy' => $x ] );
		$services         = $this->services( copy: static fn ( string $path ): bool => str_starts_with( $path, 'copy-0' ) || $last['copy'] === $path );
		$applied          = self::applied( $services );
		$retained         = self::private_options( DatabaseGeneration::load( $this->direct, $applied )->exchange(), 'retained' );
		$this->private_option( $retained, 'active_plugins', serialize( $list ) );
		$first        = $services['changes']->preview_undo( $applied->id, 1 );
		$last['copy'] = $y;
		$second       = $services['changes']->preview_undo( $applied->id, 1 );
		self::assertSame( 1, $first['plugins']['copies']['more'] );
		self::assertSame( $first['plugins'], $second['plugins'] );
		self::assertNotSame( $first['digest'], $second['digest'] );
	}

	public function test_the_admitted_request_renews_the_maintenance_as_soon_as_it_begins(): void {
		$this->mysql_only();
		// The request comes half a window after the marker's last renewal, so that a pause of the
		// test's process before it leaves the marker holding; the wait begins with its grace of two
		// seconds, in which the drain neither looks nor renews. The drain's first pause comes before
		// its keeper can renew anything, so the marker's time must have changed from the one that
		// the test gave it by then: that change is the first renewal. Before, the test only looked
		// whether the marker still held, which it did without the first renewal too where a second
		// had passed between the entry and the backdating; and then it put the marker back by the
		// whole window less two seconds, so that a pause of two seconds before the request let the
		// first renewal find the marker lapsed, and the job never ended.
		$seen              = new \ArrayObject();
		$site              = new \ArrayObject(
			[
				'root'      => '',
				'backdated' => 0,
			]
		);
		// The grace takes no time, and the marker's age is read on the drain's clock, which is
		// ahead of the real one by the pauses (JumpingClock).
		$clock             = new JumpingClock();
		$drain             = new SessionDrain(
			2.0,
			10.0,
			5.0,
			0.05,
			0.1,
			$clock->now( ... ),
			static function ( float $seconds ) use ( $clock, $seen, $site ): void {
				$clock->pause( $seconds );
				if ( ! isset( $seen['held'] ) ) {
					clearstatcache( true );
					$renewed         = (int) filemtime( $site['root'] . '/.maintenance' );
					$seen['renewed'] = $renewed > $site['backdated'];
					$seen['held']    = (int) $clock->now() - $renewed < DatabaseChanges::WINDOW;
				}
			}
		);
		$services          = $this->services( $drain );
		$site['root']      = $services['site'];
		$job               = self::in_maintenance( $services );
		$site['backdated'] = time() - intdiv( DatabaseChanges::WINDOW, 2 );
		self::assertTrue( touch( $services['site'] . '/.maintenance', $site['backdated'] ) );
		$applied = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertTrue( $seen['renewed'] ?? false, 'The first renewal had renewed the marker by the drain\'s first pause.' );
		self::assertTrue( $seen['held'] ?? false, 'The marker still held the site after the grace.' );
	}

	public function test_a_statement_that_warns_is_refused_with_the_number_of_its_first_warning(): void {
		// The plugin's connection refuses every warning; a caller that answers one of them with a
		// code reads its number (WordPressState::received()).
		try {
			$this->direct->rows( "SELECT CAST('x' AS SIGNED) AS n" );
			self::fail( 'A statement that warns was not refused.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame(
				[
					'warnings' => 1,
					'warning'  => 1292,
				],
				$refused->context()
			);
		}
	}

	/** @return array<string, array{0:string}> The requests that the plugin starts at once in the maintenance of an exchange. */
	public static function drivers(): array {
		return [
			'the page with the token'    => [ 'page' ],
			'the command at a terminal'  => [ 'command' ],
			'the site requesting itself' => [ 'loopback' ],
		];
	}

	#[DataProvider( 'drivers' )]
	public function test_each_entry_into_maintenance_sends_one_request_that_the_site_sends_to_itself_whatever_its_driver( string $driver ): void {
		$this->mysql_only();
		// Where the site requests itself, the request that it sends to itself is on its way also
		// when the page is closed in that second or the command is not run again. Before, only a
		// tick whose caller chained sent it: none of the page's, none of the command's.
		$admitted      = new \ArrayObject( [ 'job' => null ] );
		$store         = new \ArrayObject();
		$sent          = new \ArrayObject();
		$services      = $this->services(
			admitted: static fn ( string $job ): bool => $admitted['job'] === $job,
			driver: static fn ( Job $job ): ?string => $driver,
			chain: static function ( Job $job, string $key ) use ( $store, $sent ): bool {
				// The request reads the job when it arrives: the entry is saved before it is sent, with
				// the key that the request carries and the entry's line in the log.
				$saved  = $store['jobs']->get( $job->id );
				$sent[] = [
					$saved?->data['database_maintenance'] ?? null,
					$saved?->data['database_chain'] ?? null,
					$key,
					null === $saved ? [] : array_column( $store['jobs']->log( $saved )->read( 50 ), 'message' ),
				];
				return true;
			}
		);
		$store['jobs'] = $services['jobs'];
		$job           = self::advance( $services['runner'], self::before_swap( $services ), static fn ( Job $job ): bool => isset( $job->data['database_maintenance'] ) );
		self::assertCount( 1, $sent );
		for ( $tick = 0; $tick < 2; ++$tick ) {
			// Ticks of requests that hold the plugins of the live generation send none.
			$job = $services['runner']->tick( 0.08 )->job;
			self::assertNotNull( $job );
			self::assertSame( 'maintenance', DatabaseChanges::exchange( $job ) );
		}
		self::assertCount( 1, $sent );
		[ $entered, $saved, $key, $lines ] = $sent[0];
		self::assertTrue( is_float( $entered ) || is_int( $entered ), 'The entry was saved when its request was sent.' );
		self::assertSame( $job->data['database_maintenance'] ?? null, $entered );
		self::assertSame( $key, $saved, 'The key of the request was saved with the entry before the request went.' );
		self::assertContains( 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.', $lines, 'The entry\'s line stands in the log before the request goes.' );
		self::assertSame( $key, $job->data['database_chain'] ?? null, 'The entry remembers the key of the request that it sent.' );
		$admitted['job'] = $job->id;
		$applied         = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertCount( 1, $sent, 'The admitted request sent none.' );
		self::assertArrayNotHasKey( 'database_chain', $applied->data );
		$entries = array_values( array_filter( $services['jobs']->log( $applied )->read( 50 ), static fn ( array $entry ): bool => str_starts_with( $entry['message'], 'The site is in maintenance' ) ) );
		self::assertSame(
			[
				[
					'driver'  => $driver,
					'chained' => true,
				],
			],
			array_column( $entries, 'context' )
		);
	}

	public function test_an_entry_of_the_page_whose_request_was_not_sent_stays_in_maintenance_for_the_page_and_says_so(): void {
		$this->mysql_only();
		// The page with the token entered on a site that requests itself, and the request that every
		// entry then sends could not be sent: the key that the entry saved with it counts for
		// nothing, the log says so after the entry's line, and the page's next tick runs the exchange.
		$services = $this->services(
			driver: static fn ( Job $job, bool $requests ): ?string => 'page',
			chain: static fn ( Job $job, string $key ): bool => false
		);
		$job      = self::in_maintenance( $services );
		self::assertArrayNotHasKey( 'database_chain', $job->data, 'The key of a request that did not go counts for nothing.' );
		$messages = array_column( $services['jobs']->log( $job )->read( 50 ), 'message' );
		$entered  = array_search( 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.', $messages, true );
		self::assertIsInt( $entered, (string) json_encode( $messages ) );
		self::assertSame( 'The request that the site sends to itself for the database exchange could not be sent.', $messages[ $entered + 1 ] ?? null );
		self::assertSame( [ 'driver' => 'page' ], $services['jobs']->log( $job )->read( 50 )[ $entered + 1 ]['context'] ?? null );
		$applied = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_an_entry_on_a_site_that_does_not_request_itself_says_that_it_sent_no_request(): void {
		$this->mysql_only();
		$services = $this->services( driver: static fn ( Job $job ): ?string => 'page', requests: static fn ( Job $job ): ?bool => false );
		$job      = self::in_maintenance( $services );
		self::assertArrayNotHasKey( 'database_chain', $job->data );
		$entries = array_values( array_filter( $services['jobs']->log( $job )->read( 50 ), static fn ( array $entry ): bool => str_starts_with( $entry['message'], 'The site is in maintenance' ) ) );
		self::assertSame(
			[
				'driver'  => 'page',
				'chained' => false,
			],
			$entries[0]['context'] ?? null
		);
	}

	public function test_an_entry_asks_once_whether_the_site_requests_itself_and_its_driver_and_request_rest_on_that_answer(): void {
		$this->mysql_only();
		// Before, the driver and the sending of the request each asked again: where the record of
		// an arrival changed between the two, the entry went into maintenance under loopback and
		// sent nothing.
		$asked    = new \ArrayObject();
		$given    = new \ArrayObject();
		$sent     = new \ArrayObject();
		$services = $this->services(
			admitted: static fn ( string $job ): bool => false,
			requests: static function ( Job $job ) use ( $asked ): ?bool {
				$asked[] = $job->id;
				// The record of an arrival is gone a moment after the first answer.
				return 1 === count( $asked );
			},
			driver: static function ( Job $job, bool $requests ) use ( $given ): ?string {
				$given[] = $requests;
				return $requests ? 'loopback' : null;
			},
			chain: static function ( Job $job, string $key ) use ( $sent ): bool {
				$sent[ $key ] = $job->id;
				return true;
			}
		);
		$job      = self::in_maintenance( $services );
		self::assertCount( 1, $asked, 'The entry asked once.' );
		self::assertSame( [ true ], $given->getArrayCopy() );
		self::assertSame( [ $job->id ], array_values( $sent->getArrayCopy() ), 'The request that the entry counted on was sent.' );
		self::assertSame( array_keys( $sent->getArrayCopy() )[0], $job->data['database_chain'] ?? null );
	}

	public function test_an_entry_under_loopback_whose_request_was_not_sent_leaves_maintenance_at_once_and_waits(): void {
		$this->mysql_only();
		// The filter pointed the request away, or WordPress answered with an error: nothing is on
		// its way. Before, the site stayed in maintenance for the window, and the job failed. As the
		// site's record does (SelfRequests::unsent()), the site then counts as one that does not
		// request itself, and no driver is left for a later tick (Container::exchange_driver()).
		$unsent   = new \ArrayObject( [ 'unsent' => false ] );
		$services = $this->services(
			admitted: static fn ( string $job ): bool => false,
			driver: static fn ( Job $job, bool $requests ): ?string => $requests ? 'loopback' : null,
			chain: static function ( Job $job, string $key ) use ( $unsent ): bool {
				$unsent['unsent'] = true;
				return false;
			},
			requests: static fn ( Job $job ): ?bool => true !== $unsent['unsent']
		);
		$job      = self::advance( $services['runner'], self::before_swap( $services ), static fn ( Job $job ): bool => isset( $job->data['database_waiting_since'] ) || isset( $job->data['database_maintenance'] ) );
		self::assertSame( JobState::Running, $job->state, $job->error?->message ?? '' );
		self::assertArrayNotHasKey( 'database_maintenance', $job->data );
		self::assertArrayNotHasKey( 'database_chain', $job->data );
		self::assertArrayHasKey( 'database_waiting_since', $job->data );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'waiting', DatabaseChanges::exchange( $job ) );
		$entries = $services['jobs']->log( $job )->read( 50 );
		$unsent  = array_values( array_filter( $entries, static fn ( array $entry ): bool => 'The request that the site sends to itself for the database exchange could not be sent, so the site left maintenance at once.' === $entry['message'] ) );
		self::assertCount( 1, $unsent, (string) json_encode( $entries ) );
		self::assertSame( [ 'driver' => 'loopback' ], $unsent[0]['context'] ?? null, 'The entry names the driver that it counted on.' );
		// Nothing was sent, so no request of the site's own is on its way to arrive: the wait does not
		// say that one may still come.
		$waits = array_values( array_filter( $entries, static fn ( array $entry ): bool => str_starts_with( $entry['message'], 'The database exchange waits for the Restores tab' ) ) );
		self::assertCount( 1, $waits, (string) json_encode( $entries ) );
		self::assertStringContainsString( ': the site does not request itself, and no other request starts the one that runs the exchange.', $waits[0]['message'] );
		// The entry's line stands before the sending, once, and the wait begins in the tick whose
		// sending failed.
		$messages = array_column( $entries, 'message' );
		$failed   = (int) array_search( $unsent[0]['message'], $messages, true );
		$entered  = 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.';
		self::assertSame( [ $entered, $unsent[0]['message'], $waits[0]['message'] ], array_slice( $messages, $failed - 1, 3 ), (string) json_encode( $messages ) );
		self::assertCount( 1, array_keys( $messages, $entered, true ) );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		// Its wait ends without a request. The site was in maintenance for a moment, so the error
		// says what holds on every path to it: no live table was changed, and the site is up.
		// Before, it said that the site had not been in maintenance for the exchange.
		$services['clock']->seconds = (int) $job->data['database_waiting_since'] + DatabaseChanges::WAIT;
		$stopped                    = self::advance( $services['runner'], $job );
		self::assertSame( 'database_exchange_unadmitted', $stopped->error?->code );
		self::assertSame( 'No request that could run the database exchange came in time; no live table was changed, and the site is up.', $stopped->error->message );
	}

	public function test_the_admitted_request_saves_that_it_began_the_attempt_before_it_waits(): void {
		$this->mysql_only();
		// Another request that the maintenance admits, and that finds the runner busy, asks again
		// while no attempt has begun and ends once one has (Cron::run()).
		$seen          = new \ArrayObject();
		$store         = new \ArrayObject();
		$clock         = new JumpingClock();
		$drain         = new SessionDrain(
			0.05,
			10.0,
			5.0,
			0.02,
			0.1,
			$clock->now( ... ),
			static function ( float $seconds ) use ( $clock, $seen, $store ): void {
				$clock->pause( $seconds );
				if ( ! isset( $seen['waiting'] ) ) {
					$stored          = $store['jobs']->get( $store['id'] );
					$seen['waiting'] = [ null === $stored ? null : DatabaseChanges::exchange( $stored ), DatabaseChanges::awaits_attempt( $stored ) ];
				}
			}
		);
		$admitted      = new \ArrayObject( [ 'job' => null ] );
		$services      = $this->services( $drain, admitted: static fn ( string $job ): bool => $admitted['job'] === $job );
		$store['jobs'] = $services['jobs'];
		$preview       = $services['changes']->preview( $services['source']->id, 1 );
		$job           = self::advance( $services['runner'], $services['changes']->start_apply( $services['source']->id, 1, $preview['digest'] ), static fn ( Job $job ): bool => 'swapping_database' === $job->step || isset( $job->data['database_maintenance'] ) );
		$store['id']   = $job->id;
		self::assertTrue( DatabaseChanges::awaits_attempt( $job ), 'At the exchange, also before the entry was saved, a request that is admitted waits for the runner.' );
		$job = self::advance( $services['runner'], $job, static fn ( Job $job ): bool => isset( $job->data['database_maintenance'] ) );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $job ) );
		self::assertTrue( DatabaseChanges::awaits_attempt( $job ) );
		$admitted['job'] = $job->id;
		$applied         = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( [ 'exchanging', false ], $seen['waiting'] ?? null, 'While the attempt waits, the stored job says that it began.' );
		self::assertFalse( DatabaseChanges::awaits_attempt( $applied ) );
		self::assertArrayNotHasKey( 'database_admitted', $applied->data );
	}

	/**
	 * The suite's connection, which tells a test when the exchange looks at the sessions of the
	 * account and when it has sent a statement.
	 *
	 * @param \Closure(string):void      $queried Called after each query.
	 * @param \Closure(string):void      $executed Called after each statement.
	 * @param (\Closure(string):void)|null $before Called before each statement.
	 */
	private function watched( \Closure $queried, \Closure $executed, ?\Closure $before = null ): Connection {
		return new class( $this->direct, $queried, $executed, $before ?? static function ( string $sql ): void {} ) implements Connection {
			public function __construct( private Direct $direct, private \Closure $queried, private \Closure $executed, private \Closure $before ) {}

			public function rows( string $sql ): array {
				$rows = $this->direct->rows( $sql );
				( $this->queried )( $sql );
				return $rows;
			}

			public function execute( string $sql ): int {
				( $this->before )( $sql );
				$result = $this->direct->execute( $sql );
				( $this->executed )( $sql );
				return $result;
			}
		};
	}

	/**
	 * The admitted request is held up, here for 70 seconds of its clock with the marker's last
	 * renewal set as far back, as the gate of a request that boots then finds it: lapsed, with
	 * every plugin. The attempt ends without a renewal and without the exchange, leaves
	 * maintenance and is counted; the job tries again after its back-off and exchanges then.
	 *
	 * @param array{changes:DatabaseChanges,runner:Runner,jobs:JobStore,clock:FrozenClock,site:string} $services Job services.
	 * @param \ArrayObject<string,mixed>                                                               $held What the hold-up did: lapsed, whether the marker held then.
	 * @param string                                                                                   $where What ended the attempt: the first renewal of the attempt, the look of the wait for earlier requests, or the one under the write barrier.
	 */
	private function lapsed_and_tried_again( array $services, Job $job, \ArrayObject $held, string $where ): void {
		$after = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertFalse( $held['held'] ?? null, 'The marker no longer held the site after the hold-up.' );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 'swapping_database', $after->step );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'], 'No table was exchanged after the lapse.' );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 1, $after->consecutive_failures );
		self::assertSame( 1, $after->data['database_exchange_failures'] ?? null );
		self::assertGreaterThan( $services['clock']->seconds, $after->not_before );
		self::assertArrayNotHasKey( 'database_maintenance', $after->data );
		$errors = array_values( array_filter( $services['jobs']->log( $after )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( 'database_exchange_lapsed', $errors[0]['context']['code'] ?? null, (string) json_encode( $errors ) );
		self::assertSame(
			[
				'first'   => 'The maintenance for the database exchange had ended when the request that WordPress started in it was to begin the exchange: it came, or was held up, too late.',
				'wait'    => 'The maintenance for the database exchange ended while this request waited for earlier requests: it was held up for longer than the maintenance lasts.',
				'barrier' => 'The maintenance for the database exchange ended before the exchange: this request was held up for longer than the maintenance lasts.',
			][ $where ],
			$errors[0]['message'] ?? null,
			'The first look after the hold-up ended the attempt, and no renewal hid the lapse from it.'
		);
		self::assertNotContains( 'The database exchange ran in a request that WordPress started in maintenance.', array_column( $services['jobs']->log( $after )->read( 50 ), 'message' ) );
		// After the back-off the job enters maintenance again, and the next admitted request runs it.
		$services['clock']->seconds = $after->not_before + 1;
		$applied                    = self::advance( $services['runner'], $after );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	/**
	 * A drain on the real clock plus an offset, for an admitted request that is held up at the
	 * moment a test chooses: the clock then jumps 70 seconds and the marker is set as far back.
	 * Its pauses take no time: each moves the offset on by its length (JumpingClock).
	 *
	 * @param \ArrayObject<string,mixed> $held Shared with the test: site, job, directory, and when to jump.
	 */
	private static function held_up_drain( float $grace, \ArrayObject $held ): SessionDrain {
		$held['offset'] = 0.0;
		return new SessionDrain(
			$grace,
			10.0,
			5.0,
			0.02,
			0.1,
			static fn (): float => microtime( true ) + (float) $held['offset'],
			static function ( float $seconds ) use ( $held ): void {
				$held['offset'] = (float) $held['offset'] + $seconds;
				if ( ! isset( $held['held'] ) && true === ( $held['now'] )() ) {
					$held['offset'] = (float) $held['offset'] + 70.0;
					touch( $held['site'] . '/.maintenance', time() - 70 );
					$held['held'] = ( new FileMaintenance( $held['site'] ) )->holds( $held['id'], $held['directory'], DatabaseChanges::WINDOW );
				}
			}
		);
	}

	/**
	 * Services whose admitted request is held up where $when says, with a drain of the given
	 * grace, and what is needed to say so.
	 *
	 * @param \Closure(\ArrayObject<string,mixed>):bool $when Whether a pause of the drain is the one to hold up in.
	 * @param \Closure(string):void|null                $executed Called after each statement.
	 * @return array{0:array{changes:DatabaseChanges,runner:Runner,jobs:JobStore,staging:Staging,clock:FrozenClock,source:Job,files:string,site:string},1:Job,2:\ArrayObject<string,mixed>}
	 */
	private function held_up( float $grace, \Closure $when, ?\Closure $executed = null ): array {
		$held              = new \ArrayObject( [ 'looks' => 0 ] );
		$held['now']       = static fn (): bool => $when( $held );
		$services          = $this->services(
			self::held_up_drain( $grace, $held ),
			connection: fn (): Connection => $this->watched(
				static function ( string $sql ) use ( $held ): void {
					if ( str_starts_with( $sql, 'SELECT ID FROM performance_schema.processlist WHERE ' ) ) {
						$held['looks'] = (int) $held['looks'] + 1;
					}
				},
				$executed ?? static function ( string $sql ): void {}
			)
		);
		$job               = self::in_maintenance( $services );
		$held['looks']     = 0;
		$held['armed']     = true;
		$held['site']      = $services['site'];
		$held['id']        = $job->id;
		$held['directory'] = $services['jobs']->directory( $job );
		return [ $services, $job, $held ];
	}

	public function test_a_hold_up_within_the_quiet_interval_ends_the_attempt_and_the_job_tries_again(): void {
		$this->mysql_only();
		// Path (a): the first look finds no other session, and the process is held up in the pause
		// after it, within the quiet interval. Before, the wait accepted the interval without a
		// look at the marker, and the exchange ran after the lapse.
		[ $services, $job, $held ] = $this->held_up( 0.05, static fn ( \ArrayObject $held ): bool => true === ( $held['armed'] ?? false ) && $held['looks'] > 0 );
		$this->lapsed_and_tried_again( $services, $job, $held, 'wait' );
	}

	public function test_a_hold_up_in_the_grace_before_the_first_look_ends_the_attempt_and_the_job_tries_again(): void {
		$this->mysql_only();
		// Path (b): the process is held up after it renewed the marker and before the wait's first
		// look, in the grace. Before, the keeper renewed the lapsed marker a second later.
		[ $services, $job, $held ] = $this->held_up( 1.0, static fn ( \ArrayObject $held ): bool => true === ( $held['armed'] ?? false ) && 0 === $held['looks'] );
		$this->lapsed_and_tried_again( $services, $job, $held, 'wait' );
	}

	public function test_a_hold_up_after_the_wait_and_before_the_rename_ends_the_attempt_and_the_job_tries_again(): void {
		$this->mysql_only();
		// Path (c): the wait is over, and the process is held up before the RENAME, here as soon
		// as its write barrier stands. Before, nothing looked at the marker after the wait.
		$barrier                   = new \ArrayObject();
		[ $services, $job, $held ] = $this->held_up(
			0.05,
			static fn ( \ArrayObject $held ): bool => false,
			static function ( string $sql ) use ( $barrier ): void {
				$held = $barrier['held'] ?? null;
				if ( $held instanceof \ArrayObject && true === ( $held['armed'] ?? false ) && ! isset( $held['held'] ) && str_starts_with( $sql, 'LOCK TABLES ' ) && $held['looks'] > 0 ) {
					touch( $held['site'] . '/.maintenance', time() - 70 );
					$held['held'] = ( new FileMaintenance( $held['site'] ) )->holds( $held['id'], $held['directory'], DatabaseChanges::WINDOW );
				}
			}
		);
		$barrier['held']           = $held;
		$this->lapsed_and_tried_again( $services, $job, $held, 'barrier' );
	}

	/**
	 * The clock of the maintenance marker of an admitted request that is held up once, for 70
	 * seconds, between the look at the marker and its renewal in the step that $hold names: the
	 * first renewal of the attempt, the keeper of its wait for earlier requests, or the look under
	 * the write barrier. The reading after the renewal comes that much later.
	 *
	 * @param \ArrayObject<string,mixed> $hold Shared with the test: where, and whether it happened.
	 * @return \Closure():int Clock.
	 */
	private static function held_up_in_the_step( \ArrayObject $hold ): \Closure {
		return static function () use ( $hold ): int {
			$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS );
			if ( isset( $hold['done'] ) || FileMaintenance::class !== ( $frames[1]['class'] ?? null ) || 'renews' !== ( $frames[1]['function'] ?? null ) ) {
				return time();
			}
			$classes = array_column( $frames, 'class' );
			$step    = in_array( WriteBarrier::class, $classes, true ) ? 'barrier' : ( in_array( SessionDrain::class, $classes, true ) ? 'wait' : 'first' );
			if ( $step !== $hold['where'] ) {
				return time();
			}
			$hold['readings'] = (int) ( $hold['readings'] ?? 0 ) + 1;
			if ( 2 > $hold['readings'] ) {
				return time();
			}
			$hold['done'] = true;
			return time() + 70;
		};
	}

	/** @return array<string, array{0:string}> The steps in which an attempt renews the marker. */
	public static function renewals(): array {
		return [
			'the first renewal of the attempt' => [ 'first' ],
			'the keeper of the wait'           => [ 'wait' ],
			'the look under the write barrier' => [ 'barrier' ],
		];
	}

	#[DataProvider( 'renewals' )]
	public function test_a_hold_up_between_the_look_at_the_marker_and_its_renewal_ends_the_attempt_and_the_job_tries_again( string $where ): void {
		$this->mysql_only();
		// The look and the renewal are one step, which answers that the marker held only where the
		// clock read after the renewal is still within the window of the renewal before. Before,
		// they were two: a hold-up between them renewed a marker that had lapsed meanwhile, every
		// later look found it holding, and the exchange ran.
		$hold     = new \ArrayObject( [ 'where' => $where ] );
		$services = $this->services( maintenance_clock: self::held_up_in_the_step( $hold ) );
		$job      = self::in_maintenance( $services );
		$this->lapsed_and_tried_again( $services, $job, new \ArrayObject( [ 'held' => false ] ), $where );
		self::assertTrue( $hold['done'] ?? false, 'The hold-up came in the step.' );
	}

	public function test_an_attempt_whose_maintenance_another_attempt_took_over_neither_renews_nor_releases_it(): void {
		$this->mysql_only();
		// On hosts where the runner lock does not hold, the process of an attempt held up beyond its
		// lease and the back-off finds the marker of the next attempt, which links the same private
		// file, holding the site. Before, it renewed that marker, could pass the look under the
		// write barrier with it, and released it at its end.
		$store         = new \ArrayObject();
		$clock         = new JumpingClock();
		$drain         = new SessionDrain(
			0.05,
			10.0,
			5.0,
			0.02,
			0.1,
			$clock->now( ... ),
			static function ( float $seconds ) use ( $clock, $store ): void {
				$clock->pause( $seconds );
				if ( isset( $store['id'] ) && ! isset( $store['next'] ) ) {
					// The next attempt entered meanwhile: the job's maintenance is another entry, and
					// its marker has a renewal of its own, which still holds the site.
					$job                               = $store['jobs']->get( $store['id'] );
					$job->data['database_maintenance'] = (float) $job->data['database_maintenance'] + 100.0;
					$store['jobs']->save( $job );
					$store['next']    = $job->data['database_maintenance'];
					$store['renewed'] = time() - 20;
					touch( $store['site'] . '/.maintenance', $store['renewed'] );
				}
			}
		);
		$services      = $this->services( $drain );
		$job           = self::in_maintenance( $services );
		$store['jobs'] = $services['jobs'];
		$store['site'] = $services['site'];
		$store['id']   = $job->id;
		$after         = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertArrayHasKey( 'next', $store->getArrayCopy() );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'], 'No exchange.' );
		self::assertFileExists( $services['site'] . '/.maintenance', 'The marker of the next attempt stays.' );
		clearstatcache( true );
		self::assertSame( $store['renewed'], filemtime( $services['site'] . '/.maintenance' ), 'The old attempt did not renew the next attempt\'s marker.' );
		$errors = array_values( array_filter( $services['jobs']->log( $after )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( 'Another attempt of the database exchange took the site into maintenance while this request was held up: it ends without the exchange.', $errors[0]['message'] ?? null );
		( new FileMaintenance( $services['site'] ) )->release( $job->id, $services['jobs']->directory( $job ) );
	}

	public function test_a_job_that_cannot_be_read_at_a_renewal_ends_the_attempt_and_the_site_leaves_maintenance_at_once(): void {
		$this->mysql_only();
		// The job's document cannot be read when the keeper of the wait is to renew the marker, as
		// after a write that the storage lost. Nothing says which entry holds the marker, and the
		// runner lock keeps every other attempt out: the marker goes. Before, the attempt said that
		// another attempt had taken over, and the site stayed in maintenance until the window ended.
		$store         = new \ArrayObject();
		$clock         = new JumpingClock();
		$drain         = new SessionDrain(
			0.05,
			10.0,
			5.0,
			0.02,
			0.1,
			$clock->now( ... ),
			static function ( float $seconds ) use ( $clock, $store ): void {
				if ( isset( $store['file'] ) && ! isset( $store['broken'] ) ) {
					$store['broken'] = file_put_contents( $store['file'], '{' );
				}
				$clock->pause( $seconds );
			}
		);
		$services      = $this->services( $drain );
		$job           = self::in_maintenance( $services );
		$store['file'] = $this->directory . '/jobs/' . $job->id . '/job.json';
		self::assertFileExists( $store['file'] );
		$after = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertSame( 1, $store['broken'] ?? null, 'The document was broken in the wait.' );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance', 'The site left maintenance at once.' );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 1, $after->data['database_exchange_failures'] ?? null );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		$errors = array_values( array_filter( $services['jobs']->log( $after )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( 'database_exchange_lapsed', $errors[0]['context']['code'] ?? null, (string) json_encode( $errors ) );
		self::assertSame( 'The job could not be read when this request was to renew the maintenance for the database exchange: it ends without the exchange, and the site leaves maintenance.', $errors[0]['message'] ?? null );
		// The runner saved the job again, and after its back-off the next attempt runs.
		$services['clock']->seconds = $after->not_before + 1;
		$applied                    = self::advance( $services['runner'], $after );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_a_job_that_cannot_be_read_at_the_first_renewal_ends_the_attempt_counted_and_the_site_leaves_maintenance_at_once(): void {
		$this->mysql_only();
		// The same at the attempt's first renewal, between the attempt's save that it began and the
		// renewal's own reading of the job: the attempt is counted and leaves its maintenance as at
		// any later renewal.
		$store         = new \ArrayObject();
		$services      = $this->services(
			observer: static function ( string $what, string $path ) use ( $store ): void {
				if ( 'rename' !== $what || ( $store['file'] ?? null ) !== $path || isset( $store['broken'] ) ) {
					return;
				}
				$saved = json_decode( (string) file_get_contents( $path ), true );
				if ( isset( $saved['data']['database_admitted'] ) ) {
					// The save that says that the attempt began is in place: the document breaks.
					$store['broken'] = file_put_contents( $path, '{' );
				}
			}
		);
		$job           = self::in_maintenance( $services );
		$store['file'] = $this->directory . '/jobs/' . $job->id . '/job.json';
		$after         = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertSame( 1, $store['broken'] ?? null, 'The document was broken before the first renewal.' );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance', 'The site left maintenance at once.' );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 1, $after->data['database_exchange_failures'] ?? null, 'The attempt was counted.' );
		self::assertArrayNotHasKey( 'database_maintenance', $after->data, 'The attempt left its maintenance.' );
		$errors = array_values( array_filter( $services['jobs']->log( $after )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( 'The job could not be read when this request was to renew the maintenance for the database exchange: it ends without the exchange, and the site leaves maintenance.', $errors[0]['message'] ?? null, (string) json_encode( $errors ) );
		$services['clock']->seconds = $after->not_before + 1;
		$applied                    = self::advance( $services['runner'], $after );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
	}

	public function test_a_request_that_boots_in_a_lapse_while_the_write_barrier_stands_reads_only_the_restored_generation(): void {
		$this->mysql_only();
		// The plugin takes no look at the marker after the RENAME. A request that boots after the
		// last one, with every plugin as in a lapse, reads the site's options first, as WordPress
		// does when it boots (wp_load_alloptions()), and so waits for the write barrier. Without a
		// persistent object cache, which the plugin's policy refuses for an exchange, it has nothing
		// of the earlier generation to read instead: it reads the generation that the RENAME brought
		// live, and loads only its plugins.
		$read         = new \ArrayObject();
		$services     = $this->services(
			connection: fn (): Connection => $this->watched(
				static function ( string $sql ): void {},
				static function ( string $sql ): void {},
				function ( string $sql ) use ( $read ): void {
					if ( isset( $read['reader'] ) || ! str_starts_with( $sql, 'RENAME TABLE ' ) ) {
						return;
					}
					// After the last look, under the barrier: the marker lapses, and a request boots.
					touch( $read['site'] . '/.maintenance', time() - 70 );
					$reader = MysqliConnection::connect( $this->database );
					self::assertNotNull( $reader );
					$read['reader'] = $reader;
					self::assertTrue( $reader->mysqli->query( "SELECT option_name, option_value FROM wp_options WHERE autoload IN ('yes','on','auto-on','auto')", MYSQLI_ASYNC ) );
					$deadline = microtime( true ) + 10;
					do {
						usleep( 20000 );
						$state = $this->admin->rows( 'SELECT STATE AS state FROM performance_schema.processlist WHERE ID=' . (int) $reader->mysqli->thread_id )[0]['state'] ?? '';
					} while ( 'Waiting for table metadata lock' !== $state && microtime( true ) < $deadline );
					$read['waited'] = $state;
				}
			)
		);
		$read['site'] = $services['site'];
		$job          = self::in_maintenance( $services );
		$applied      = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'Waiting for table metadata lock', $read['waited'] ?? null, 'The request waited for the write barrier.' );
		$reader = $read['reader'];
		self::assertInstanceOf( MysqliConnection::class, $reader );
		$result = $reader->mysqli->reap_async_query();
		self::assertInstanceOf( \mysqli_result::class, $result );
		$options = array_column( $result->fetch_all( MYSQLI_ASSOC ), 'option_value', 'option_name' );
		$plugins = unserialize( (string) ( $options['active_plugins'] ?? '' ) );
		self::assertIsArray( $plugins );
		self::assertContains( self::SNAPSHOT_PLUGIN, $plugins, 'It read the list of the generation that the RENAME brought live.' );
		self::assertNotContains( self::LATER_PLUGIN, $plugins, 'Nothing of the generation that was live before.' );
	}

	/**
	 * The next tick after the killed request: one that the maintenance admitted when it booted,
	 * or one that it did not admit, as every request that boots after the marker lapsed; or one
	 * that a marker admitted which the killed request renewed too late, as where its process was
	 * stopped between its touch() and its second reading of the clock and nothing recorded the
	 * lapse (FileMaintenance::renews()). An admitted request that finds the attempt begun ends the
	 * maintenance: an attempt is the only attempt of its maintenance.
	 *
	 * @return array<string, array{bool, bool, string}>
	 */
	public static function next_ticks(): array {
		$stopped = 'The request that began the database exchange stopped, or was held up, before it ran the exchange, and the maintenance for it ended.';
		$only    = 'An earlier request began the database exchange in this maintenance and stopped before it ran the exchange: the maintenance ends without the exchange, and the job tries again.';
		return [
			'a request that the maintenance admitted'    => [ true, false, $only ],
			'a tick that it did not admit'               => [ false, false, $stopped ],
			'a request that the renewed marker admitted' => [ true, true, $only ],
		];
	}

	#[DataProvider( 'next_ticks' )]
	public function test_an_admitted_request_killed_in_its_wait_is_a_failed_attempt_and_the_job_tries_again( bool $admitted, bool $renewed, string $message ): void {
		$this->mysql_only();
		// The request that the maintenance admitted dies while it waits for earlier requests: the
		// host's watchdog, a PHP worker that is recycled, an out-of-memory kill. Its lease keeps
		// every tick out for longer than the marker holds the site, so the next tick finds the
		// maintenance over, or renewed too late by that request. Before, the first ended the job as
		// if no request had come, and an admitted request that the late renewal let in began an
		// attempt of its own in that maintenance and exchanged.
		$next     = new \ArrayObject( [ 'admitted' => $admitted ] );
		$services = $this->services( admitted: static fn ( string $job ): bool => true === $next['admitted'] );
		$job      = self::in_maintenance( $services );
		$process  = proc_open(
			[ PHP_BINARY, dirname( __DIR__ ) . '/Fixtures/Database/admitted-kill.php', $this->database, $this->directory, (string) $services['clock']->seconds ],
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes
		);
		self::assertIsResource( $process );
		try {
			// This test's session in the site database keeps the worker's wait going.
			[ $said, $reached ] = self::follow( $pipes[1] );
			self::assertSame( 'waiting', $reached, $said );
			$waiting = $services['jobs']->get( $job->id );
			self::assertNotNull( $waiting );
			self::assertSame( 'exchanging', DatabaseChanges::exchange( $waiting ), 'The attempt saved that it began before its wait.' );
		} finally {
			self::reap( $process, $pipes );
		}
		// The lease of the killed tick ends, and the marker has stopped holding the site, or holds it
		// again after the killed request's late renewal.
		$services['clock']->seconds += 91;
		self::assertTrue( touch( $services['site'] . '/.maintenance', $renewed ? time() : time() - DatabaseChanges::WINDOW ) );
		$after = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 1, $after->consecutive_failures );
		self::assertSame( 1, $after->data['database_exchange_failures'] ?? null );
		self::assertGreaterThan( $services['clock']->seconds, $after->not_before );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		$errors = array_values( array_filter( $services['jobs']->log( $after )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( 'database_exchange_lapsed', $errors[0]['context']['code'] ?? null, (string) json_encode( $errors ) );
		self::assertSame( $message, $errors[0]['message'] ?? null );
		self::assertNotContains( 'The database exchange ran in a request that WordPress started in maintenance.', array_column( $services['jobs']->log( $after )->read( 50 ), 'message' ), 'Nothing was exchanged in that maintenance.' );
		// The next attempt's request is admitted by its own maintenance.
		$next['admitted']           = true;
		$services['clock']->seconds = $after->not_before + 1;
		$applied                    = self::advance( $services['runner'], $after );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_an_admitted_request_stopped_right_after_a_late_touch_in_its_first_renewal_is_a_failed_attempt_and_the_job_tries_again(): void {
		$this->mysql_only();
		// The request that the maintenance admitted looks at the marker in its first renewal, is
		// held up past the window, touches the marker late and is stopped before its second reading
		// of the clock: a host's watchdog, a PHP worker that is recycled. The marker holds the site
		// again, and nothing recorded the lapse in which requests may have booted with every plugin.
		// The attempt saved that it began before that renewal, so the next request that the renewed
		// marker admits ends the maintenance, counted, and the job tries again. Before, the attempt
		// saved that only after its first renewal, and that request began an attempt of its own in
		// the same maintenance and exchanged.
		$services = $this->services();
		$job      = self::in_maintenance( $services );
		$marker   = $services['site'] . '/.maintenance';
		$process  = proc_open(
			[ PHP_BINARY, dirname( __DIR__ ) . '/Fixtures/Database/admitted-kill.php', $this->database, $this->directory, (string) $services['clock']->seconds, 'renewal' ],
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes
		);
		self::assertIsResource( $process );
		try {
			[ $said, $reached ] = self::follow( $pipes[1] );
			self::assertSame( 'look', $reached, $said );
			// Held up past the window: the marker no longer holds the site.
			self::assertTrue( touch( $marker, time() - DatabaseChanges::WINDOW - 5 ) );
			fwrite( $pipes[0], "go\n" );
			fflush( $pipes[0] );
			[ $more, $reached ] = self::follow( $pipes[1] );
			self::assertSame( 'touched', $reached, $said . $more );
			clearstatcache( true, $marker );
			self::assertGreaterThan( time() - 5, (int) filemtime( $marker ), 'The late touch renewed the marker.' );
		} finally {
			self::reap( $process, $pipes );
		}
		// The lease of the stopped tick ends; the marker that its late renewal touched holds the site.
		$services['clock']->seconds += 91;
		self::assertFileExists( $marker );
		$after = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 1, $after->consecutive_failures );
		self::assertSame( 1, $after->data['database_exchange_failures'] ?? null );
		self::assertFileDoesNotExist( $marker );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'], 'Nothing was exchanged in that maintenance.' );
		$errors = array_values( array_filter( $services['jobs']->log( $after )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( 'An earlier request began the database exchange in this maintenance and stopped before it ran the exchange: the maintenance ends without the exchange, and the job tries again.', $errors[0]['message'] ?? null, (string) json_encode( $errors ) );
		$services['clock']->seconds = $after->not_before + 1;
		$applied                    = self::advance( $services['runner'], $after );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_an_attempt_whose_entry_was_made_at_an_exact_second_renews_its_own_maintenance_and_exchanges(): void {
		$this->mysql_only();
		// The job store writes a float without a fraction as a JSON integer: an entry made at an
		// exact second, one in a million, comes back as an integer, and is still the attempt's own.
		$services                          = $this->services();
		$job                               = self::in_maintenance( $services );
		$job->data['database_maintenance'] = (float) (int) ( $job->data['database_maintenance'] ?? 0 );
		$services['jobs']->save( $job );
		$stored = $services['jobs']->get( $job->id );
		self::assertNotNull( $stored );
		self::assertIsInt( $stored->data['database_maintenance'] ?? null, 'The document holds the entry as an integer.' );
		$applied = self::advance( $services['runner'], $stored );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}

	public function test_an_attempt_begun_at_an_exact_second_is_found_begun_by_the_next_admitted_request(): void {
		$this->mysql_only();
		// The entry and the beginning of its attempt, both at an exact second, come back from the
		// document as integers: the attempt has begun, and the next admitted request ends that
		// maintenance as the only attempt's, without an attempt of its own.
		$services                          = $this->services();
		$job                               = self::in_maintenance( $services );
		$second                            = (float) (int) ( $job->data['database_maintenance'] ?? 0 );
		$job->data['database_maintenance'] = $second;
		$job->data['database_swapping_at'] = $services['clock']->now()[0];
		$job->data['database_admitted']    = $second;
		$services['jobs']->save( $job );
		$stored = $services['jobs']->get( $job->id );
		self::assertNotNull( $stored );
		self::assertIsInt( $stored->data['database_admitted'] ?? null );
		self::assertSame( 'exchanging', DatabaseChanges::exchange( $stored ) );
		$services['clock']->seconds += 91;
		self::assertTrue( touch( $services['site'] . '/.maintenance', time() ) );
		$after = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 1, $after->data['database_exchange_failures'] ?? null );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		$errors = array_values( array_filter( $services['jobs']->log( $after )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( 'An earlier request began the database exchange in this maintenance and stopped before it ran the exchange: the maintenance ends without the exchange, and the job tries again.', $errors[0]['message'] ?? null, (string) json_encode( $errors ) );
		$services['clock']->seconds = $after->not_before + 1;
		$applied                    = self::advance( $services['runner'], $after );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
	}

	public function test_an_admitted_request_that_finds_the_rename_of_a_stopped_attempt_committed_completes_it_and_counts_nothing(): void {
		$this->mysql_only();
		// The attempt of an admitted request began, ran the RENAME and was stopped before it
		// recorded it, and its late renewal left the marker holding the site. The next admitted
		// request asks the tables first (status()): it records the exchange and leaves maintenance,
		// and the attempt is neither counted nor ended as one that stopped before the exchange.
		$services = $this->services();
		$job      = self::in_maintenance( $services );
		$entered  = $job->data['database_maintenance'] ?? null;
		self::assertTrue( is_float( $entered ) || is_int( $entered ) );
		$job->data['database_swapping_at'] = $services['clock']->now()[0];
		$job->data['database_admitted']    = $entered;
		$services['jobs']->save( $job );
		self::assertSame( 'exchanging', DatabaseChanges::exchange( $job ) );
		$plan = DatabaseGeneration::load( $this->direct, $job )->exchange();
		( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity( self::OWN ), self::no_copies( ... ) );
		$services['clock']->seconds += 91;
		self::assertTrue( touch( $services['site'] . '/.maintenance', time() ) );
		$applied = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		self::assertArrayNotHasKey( 'database_exchange_failures', $applied->data );
		$errors = array_values( array_filter( $services['jobs']->log( $applied )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( [], $errors, (string) json_encode( $errors ) );
	}

	public function test_an_entry_whose_request_to_the_site_did_not_come_is_remembered(): void {
		$this->mysql_only();
		// The host answers the site's request to itself that waits, the probe's, and drops the
		// one that does not, the chain's. Before, the probe's answer stood for a day, and every
		// attempt of that day kept the site in maintenance for a minute for nothing.
		$missed   = new \ArrayObject();
		$services = $this->services(
			admitted: static fn ( string $job ): bool => false,
			missed: static function ( ?string $key, float $since ) use ( $missed ): bool {
				$missed[] = [ $key, $since ];
				return true;
			}
		);
		$job      = self::in_maintenance( $services );
		$entered  = $job->data['database_maintenance'] ?? null;
		self::assertTrue( is_float( $entered ) || is_int( $entered ), 'The entry is a number; one made at an exact second comes back as an integer.' );
		self::assertTrue( touch( $services['site'] . '/.maintenance', time() - DatabaseChanges::WINDOW ) );
		$stopped = self::advance( $services['runner'], $job );
		self::assertSame( 'database_exchange_unadmitted', $stopped->error?->code );
		self::assertCount( 1, $services['keys'] );
		self::assertSame( [ [ $services['keys'][0], (float) $entered ] ], $missed->getArrayCopy(), 'The key of the request that the entry sent, which did not come.' );
	}

	public function test_an_entry_whose_request_came_but_began_no_attempt_is_a_failed_attempt_and_the_job_tries_again(): void {
		$this->mysql_only();
		// The request that the entry sent arrived and stopped before it began the attempt, or found
		// the runner held until the maintenance ended, as by a tick that died right after its entry
		// and whose lease outlasts the window. A request came, so the attempt counts. Before, the job
		// ended as if none had come, and was not tried again.
		$asked    = new \ArrayObject();
		$services = $this->services(
			admitted: static fn ( string $job ): bool => false,
			missed: static function ( ?string $key, float $since ) use ( $asked ): bool {
				$asked[] = $key;
				return false;
			}
		);
		$job      = self::in_maintenance( $services );
		self::assertTrue( touch( $services['site'] . '/.maintenance', time() - DatabaseChanges::WINDOW ) );
		$after = $services['runner']->tick( 5.0 )->job;
		self::assertNotNull( $after );
		self::assertSame( $services['keys']->getArrayCopy(), $asked->getArrayCopy() );
		self::assertCount( 1, $asked );
		self::assertSame( JobState::Running, $after->state, $after->error?->message ?? '' );
		self::assertSame( 1, $after->data['database_exchange_failures'] ?? null );
		self::assertGreaterThan( $services['clock']->seconds, $after->not_before );
		self::assertFileDoesNotExist( $services['site'] . '/.maintenance' );
		$errors = array_values( array_filter( $services['jobs']->log( $after )->read( 50 ), static fn ( array $entry ): bool => 'error' === $entry['level'] ) );
		self::assertSame( 'database_exchange_lapsed', $errors[0]['context']['code'] ?? null, (string) json_encode( $errors ) );
		self::assertSame( 'The request that the site sent to itself for the database exchange came, but did not begin the exchange before the maintenance for it ended.', $errors[0]['message'] ?? null );
		// After its back-off the job enters maintenance again, for a new attempt.
		$services['clock']->seconds = $after->not_before + 1;
		$again                      = self::advance( $services['runner'], $after, static fn ( Job $job ): bool => isset( $job->data['database_maintenance'] ) );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( $again ) );
		self::assertSame( 1, $again->data['database_exchange_failures'] ?? null );
	}

	public function test_an_entry_that_sent_no_request_to_the_site_records_none_that_went_missing(): void {
		$this->mysql_only();
		$missed   = new \ArrayObject();
		$services = $this->services(
			admitted: static fn ( string $job ): bool => false,
			driver: static fn ( Job $job ): ?string => 'page',
			chain: static fn ( Job $job, string $key ): bool => false,
			missed: static function ( ?string $key, float $since ) use ( $missed ): bool {
				$missed[] = [ $key, $since ];
				return true;
			}
		);
		$job      = self::in_maintenance( $services );
		self::assertTrue( touch( $services['site'] . '/.maintenance', time() - DatabaseChanges::WINDOW ) );
		$stopped = self::advance( $services['runner'], $job );
		self::assertSame( 'database_exchange_unadmitted', $stopped->error?->code );
		self::assertSame( [], $missed->getArrayCopy(), 'The page that was closed says nothing about the site\'s requests to itself.' );
	}

	public function test_a_wait_without_a_request_that_the_site_sent_to_itself_is_remembered_when_it_ends(): void {
		$this->mysql_only();
		// None of the requests that the site sent to itself during the job arrived, so no tick
		// counted on one, and the job waited with the site up: the next review says so.
		$missed    = new \ArrayObject();
		$services  = $this->services(
			driver: static fn ( Job $job ): ?string => null,
			missed: static function ( ?string $key, float $since ) use ( $missed ): bool {
				$missed[] = [ $key, $since ];
				return true;
			}
		);
		$job       = self::before_swap( $services );
		$confirmed = $job->data['database_since'] ?? null;
		// A moment on an exact second comes back from the job's document as an integer, as an entry
		// does (test_an_attempt_whose_entry_was_made_at_an_exact_second_renews_its_own_maintenance_and_exchanges).
		self::assertTrue( is_float( $confirmed ) || is_int( $confirmed ), 'The confirmation saved its moment.' );
		$confirmed = (float) $confirmed;
		$job       = $services['runner']->tick( 0.08 )->job;
		$since     = $job?->data['database_waiting_since'] ?? null;
		self::assertNotNull( $job );
		self::assertIsInt( $since );
		self::assertSame( [], $missed->getArrayCopy() );
		$services['clock']->seconds = $since + DatabaseChanges::WAIT;
		$stopped                    = self::advance( $services['runner'], $job );
		self::assertSame( 'database_exchange_unadmitted', $stopped->error?->code );
		// Since its confirmation, the moment that it saved: one that arrived before it, for another
		// job, says nothing.
		self::assertSame( [ [ null, $confirmed ] ], $missed->getArrayCopy() );
	}

	public function test_a_confirmed_apply_and_undo_record_the_moment_of_their_confirmation(): void {
		$this->mysql_only();
		// A request that the site sent to itself counts for a job only from its confirmation on,
		// to the microsecond: one that arrived earlier in the same second was another job's.
		// Before, the decision compared with the job's creation in whole seconds.
		$services = $this->services();
		$preview  = $services['changes']->preview( $services['source']->id, 1 );
		$before   = microtime( true );
		$apply    = $services['changes']->start_apply( $services['source']->id, 1, $preview['digest'] );
		$after    = microtime( true );
		$since    = $apply->data['database_since'] ?? null;
		self::assertIsFloat( $since );
		self::assertGreaterThanOrEqual( $before, $since );
		self::assertLessThanOrEqual( $after, $since );
		self::assertSame( $since, DatabaseChanges::since( $apply ) );
		$applied = self::advance( $services['runner'], $apply );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		$services['clock']->seconds += 10;
		$review                      = $services['changes']->preview_undo( $applied->id, 1 );
		$before                      = microtime( true );
		$undo                        = $services['changes']->start_undo( $applied->id, 1, $review['digest'] );
		$after                       = microtime( true );
		self::assertGreaterThanOrEqual( $before, DatabaseChanges::since( $undo ) );
		self::assertLessThanOrEqual( $after, DatabaseChanges::since( $undo ) );
	}

	public function test_a_binding_whose_plan_names_another_prefix_or_whose_database_name_the_plugin_cannot_save_is_never_discarded(): void {
		$this->mysql_only();
		$services = $this->services();
		// An exchange whose retained tables are on this server, in this database, which is
		// connected, with the plan that the plugin saved for it.
		$applied  = self::applied( $services );
		$private  = $this->private_tables();
		$document = $services['jobs']->get( $applied->id );
		self::assertNotNull( $document );
		self::assertSame( [ 'wp_', 'wp_' ], [ $document->data['database_owner']['prefix'] ?? null, $document->data['exchange_plan']['prefix'] ?? null ] );
		$moved = self::failover( $services['jobs'], $document );
		self::assertSame( [ $applied->id ], array_column( $services['changes']->foreign_bindings()['jobs'], 'job' ), 'As another server\'s, the record that the plugin saved is offered.' );
		$elsewhere = $services['changes']->discard_review( $applied->id, 1 );
		$own       = array_values( array_filter( $private, static fn ( string $table ): bool => str_starts_with( $table, '_bfr_r_' . $document->data['database_owner']['token'] . '_' ) ) );
		self::assertNotSame( [], $own );
		self::assertSame( [], array_diff( $own, $elsewhere['tables'] ), 'Its review names every private table of the binding here.' );
		$name = $this->database . '/';
		foreach ( [
			// As another server's: the private tables of the prefix _wp_ would begin with bfr_r_.
			'a plan of another prefix, elsewhere'     => [ $moved, [ 'exchange_plan' => [ 'prefix' => '_wp_' ] + $moved->data['exchange_plan'] ] ],
			'an owner of another prefix, elsewhere'   => [ $moved, [ 'database_owner' => [ 'prefix' => '_wp_' ] + $moved->data['database_owner'] ] ],
			// Here: a name of the database that the apply cannot have saved.
			'a database name with a slash, here'      => [
				$document,
				[
					'database_owner' => [ 'database' => $name ] + $document->data['database_owner'],
					'exchange_plan'  => [ 'database' => $name ] + $document->data['exchange_plan'],
				],
			],
			'a database name with a slash, no plan'   => [ $document, [ 'database_owner' => [ 'database' => $name ] + $document->data['database_owner'] ] ],
			'a plan of another prefix, on its server' => [ $document, [ 'exchange_plan' => [ 'prefix' => '_wp_' ] + $document->data['exchange_plan'] ] ],
		] as $case => [ $base, $change ] ) {
			$damaged       = clone $base;
			$damaged->data = $change + $base->data;
			if ( 'a database name with a slash, no plan' === $case ) {
				unset( $damaged->data['exchange_plan'] );
			}
			$services['jobs']->save( $damaged );
			// Before, the plan was not compared with the owner in its prefix, and a saved database
			// name was taken in any form: as another server's, the review listed the names of the
			// owner's prefix, bfr_r_ for _wp_, while the plan was made for wp_, whose tables here
			// begin with _bfr_r_; and place() called a binding of this database with a name of
			// another form another database's. The discard forgot the binding either way.
			self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->discard_review( $applied->id, 1 ) );
			self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->discard( $applied->id, 1, 'rest', $elsewhere['digest'] ) );
			self::assertNotContains( $applied->id, array_column( $services['changes']->foreign_bindings()['jobs'], 'job' ), $case );
			// A new database apply waits for that record, not for a discard. Before, a plan of
			// another prefix on its own server held nothing: the record counted as this server's.
			$blockers = $services['changes']->preview( $services['source']->id, 1 )['blockers'];
			self::assertContains( 'database_binding_unreadable', $blockers, $case );
			self::assertNotContains( 'database_exchange_foreign', $blockers, $case );
			self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->preview_undo( $applied->id, 1 ) );
			// A backup keeps every table, as for a binding whose saved identity is gone. Before,
			// the plan's own check refused a plan of another prefix here with a FormatException.
			self::assertSame( [], DatabaseGeneration::exclusions( $this->direct, $damaged ), $case );
			$saved = $services['jobs']->get( $applied->id );
			self::assertSame( $damaged->data, $saved?->data, $case . ': nothing was forgotten.' );
			self::assertSame( $private, $this->private_tables(), $case . ': nothing was dropped.' );
		}
		// The record as the plugin saved it is the binding of this database, as before.
		$services['jobs']->save( $document );
		self::not_discarded( 'database_binding_verified', fn () => $services['changes']->discard_review( $applied->id, 1 ) );
		self::assertNotContains( 'database_binding_unreadable', $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
	}

	public function test_a_cleanup_cursor_past_the_last_table_forgets_no_binding(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$private  = $this->private_tables();
		$document = $services['jobs']->get( $applied->id );
		self::assertNotNull( $document );
		$own = array_values( array_filter( $private, static fn ( string $table ): bool => str_starts_with( $table, '_bfr_r_' . $document->data['database_owner']['token'] . '_' ) ) );
		self::assertNotSame( [], $own );
		// The undo window has ended. A cleanup that reaches the end forgets the binding in the same
		// save that would hold its last cursor, so the plugin never saves a cursor past the last
		// table: only a change outside the plugin leaves one.
		$expired                           = clone $document;
		$expired->data['retained_until']   = $services['clock']->seconds - 1;
		$expired->data['database_cleanup'] = $document->data['database_owner']['count'] + 1;
		$services['jobs']->save( $expired );
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 5 ) );
		// Before, the cleanup began there, dropped nothing and forgot the binding: the earlier
		// tables and the witness stayed on the server, out of every exclusion and named nowhere.
		// Now the expiry records once that it cannot go on, with a code of its own and the names.
		$saved = $services['jobs']->get( $applied->id );
		self::assertArrayHasKey( 'database_owner', $saved?->data ?? [] );
		self::assertIsInt( $saved?->data['database_unreadable'] ?? null );
		self::assertSame( [ 'database_cleanup_unreadable' ], array_column( array_column( $services['jobs']->log( $saved )->read(), 'context' ), 'code' ) );
		self::assertSame( [], array_values( array_filter( $own, static fn ( string $table ): bool => ! str_contains( $saved->warnings[0] ?? '', $table ) ) ), 'The warning names every table of the binding.' );
		self::assertSame( $private, $this->private_tables(), 'Nothing was dropped.' );
		// The cursor as the plugin saves it: the expiry drops the binding's tables and forgets it.
		$expired->data['database_cleanup'] = 0;
		$services['jobs']->save( $expired );
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		self::assertArrayNotHasKey( 'database_owner', $services['jobs']->get( $applied->id )?->data ?? [ 'database_owner' => true ] );
		self::assertSame( [], array_intersect( $own, $this->private_tables() ) );
	}

	public function test_the_review_and_the_discard_of_a_binding_ask_the_server_who_it_is_once(): void {
		$this->mysql_only();
		$server        = new \stdClass();
		$server->armed = false;
		$server->asked = 0;
		$direct        = $this->direct;
		// The suite's server, which once armed answers the first question of who it is and then
		// loses the connection, as a server that goes away between two statements does.
		$services = $this->services(
			connection: static fn (): Connection => new class( $direct, $server ) implements Connection {
				public function __construct( private Connection $direct, private \stdClass $server ) {}

				public function rows( string $sql ): array {
					if ( $this->server->armed && str_starts_with( $sql, 'SELECT DATABASE() AS db' ) && ++$this->server->asked > 1 ) {
						throw new DatabaseFailed( 'Lost connection to the server.', [ 'code' => 2013 ] );
					}
					return $this->direct->rows( $sql );
				}

				public function execute( string $sql ): int {
					return $this->direct->execute( $sql );
				}
			}
		);
		$applied  = self::applied( $services );
		$moved    = self::failover( $services['jobs'], $applied );
		$private  = $this->private_tables();
		$expected = $services['changes']->discard_review( $moved->id, 1 );
		// Before, the review read the identity for its answer and the generation read it again:
		// the second reading lost the connection and the review ended with database_discard_failed.
		$server->armed = true;
		$review        = $services['changes']->discard_review( $moved->id, 1 );
		self::assertSame( $expected, $review );
		self::assertSame( 1, $server->asked );
		$server->asked = 0;
		$discarded     = $services['changes']->discard( $moved->id, 1, 'rest', $review['digest'] );
		self::assertSame( [ $review['tables'], 1 ], [ $discarded['tables'], $server->asked ] );
		self::assertArrayNotHasKey( 'database_owner', $services['jobs']->get( $moved->id )?->data ?? [ 'database_owner' => true ] );
		self::assertSame( $private, $this->private_tables(), 'Nothing is dropped.' );
	}

	/**
	 * Binds the suite's own import as an apply's preflight binds its own, on a failed apply: an
	 * interrupted import of this server, without a plan and without a window, which holds every
	 * new job until the heartbeat has removed its tables.
	 *
	 * @param array<string,mixed> $owner Fields of the binding that replace the saved ones.
	 * @param array<string,mixed> $data Job data beside the binding.
	 */
	private function import_binding( array $services, array $owner = [], array $data = [] ): Job {
		$facts = ( new SwapCatalog( $this->direct ) )->facts();
		self::assertSame( 1, preg_match( '/\A_bfr_r_([0-9a-f]{32})_p\z/', $this->importer->tables->progress(), $match ) );
		$job              = new Job( gmdate( 'Ymd\THis\Z', $services['clock']->seconds ) . '-a1b2c3', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
		$job->state       = JobState::Failed;
		$job->finished_at = $services['clock']->seconds;
		$job->data        = $data + [
			'restore'        => $services['source']->id,
			'user'           => 1,
			'database_owner' => $owner + [
				'version'     => 1,
				'prefix'      => 'wp_',
				'fingerprint' => $this->manifest->fingerprint,
				'count'       => count( $this->manifest->tables ),
				'token'       => $match[1],
				'database'    => $facts['database'],
				'uuid'        => $facts['uuid'],
			],
		];
		$services['jobs']->save( $job );
		return $job;
	}

	/**
	 * Interrupted imports whose record this plugin refuses since 2026-11-28 and that it can
	 * neither clean up nor discard: their tables stay, every other job starts again once the
	 * heartbeat has found them, a new database apply waits with the code that names them, and
	 * uninstall refuses with that code and the job. A backup of all tables goes on: it excludes
	 * the tables that still carry the proof of a binding that can be read, as those of any import,
	 * since they are private copies and no data of the site, and none of a binding that cannot be
	 * read, which proves nothing.
	 *
	 * @return iterable<string,array{string,\Closure(self,array<string,mixed>):Job,bool}>
	 */
	public static function refused_records(): iterable {
		yield 'a cleanup cursor past the count' => [
			'database_cleanup_unreadable',
			static fn ( self $test, array $services ): Job => $test->import_binding( $services, [], [ 'database_cleanup' => count( $test->manifest->tables ) + 1 ] ),
			true,
		];
		yield 'a saved database name of another form' => [
			'database_binding_unreadable',
			static fn ( self $test, array $services ): Job => $test->import_binding( $services, [ 'database' => $test->database . '/' ] ),
			false,
		];
		yield 'another server, with a plan of another prefix' => [
			'database_binding_unreadable',
			static function ( self $test, array $services ): Job {
				// An exchange that stopped before its swap, as after a failover: its binding and its
				// plan name another server, and the plan another prefix than the binding.
				$stopped              = self::before_swap( $services );
				$stopped->state       = JobState::Failed;
				$stopped->finished_at = $services['clock']->seconds;
				$services['jobs']->save( $stopped );
				$moved                                  = self::failover( $services['jobs'], $stopped );
				$moved->data['exchange_plan']['prefix'] = 'wp2_';
				$services['jobs']->save( $moved );
				return $moved;
			},
			false,
		];
	}

	/**
	 * @param \Closure(self,array<string,mixed>):Job $record The record.
	 */
	#[DataProvider( 'refused_records' )]
	public function test_an_interrupted_import_whose_record_the_plugin_refuses_holds_no_other_job_and_uninstall_says_why( string $code, \Closure $record, bool $excluded ): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = $record( $this, $services );
		self::assertArrayNotHasKey( 'retained_until', $job->data );
		$private = $this->private_tables();
		self::assertNotSame( [], $private );
		// A new database apply waits with the code of the record before the heartbeat has looked.
		self::assertContains( $code, $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
		// Three expiries of the heartbeat. Before, each of them was refused, so that the record
		// held every new job for good and the plugin could not be deleted, with texts that sent
		// the administrator to the database connection. Before this branch, the expiry forgot
		// the record of the cursor and called the record of the name another database's.
		for ( $expiry = 0; $expiry < 3; ++$expiry ) {
			self::assertTrue( $services['changes']->expire( false, microtime( true ) + 10 ), (string) $expiry );
		}
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		self::assertSame( $job->data['database_owner'], $saved->data['database_owner'] ?? null, 'Nothing is forgotten.' );
		self::assertSame( $private, $this->private_tables(), 'Nothing is dropped.' );
		self::assertIsInt( $saved->data['database_unreadable'] ?? null );
		self::assertCount( 1, $saved->warnings );
		self::assertStringContainsString( "move this job's folder", $saved->warnings[0] );
		// Every other job starts again; a new database apply waits with that code.
		$backup        = $services['jobs']->create( JobType::Backup, 'schedule', $services['clock']->seconds );
		$backup->state = JobState::Succeeded;
		$services['jobs']->save( $backup );
		self::assertContains( $code, $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
		// Exactly these, without subtracting the binding's tables first: a table excluded that is
		// not to be would no longer pass unseen.
		$exclusions = DatabaseGeneration::exclusions( $this->direct, $saved );
		$own        = $this->tables_of( $saved->data['database_owner']['token'] );
		sort( $exclusions, SORT_STRING );
		sort( $own, SORT_STRING );
		self::assertSame( $excluded ? $own : [], $exclusions, 'A backup of all tables goes on.' );
		self::not_discarded( $code, fn () => $services['changes']->discard_review( $job->id, 1 ) );
		// Uninstall refuses with the job and the code, which its text names.
		try {
			$services['changes']->expire( true, microtime( true ) + 10 );
			self::fail( 'Uninstall forgot a binding whose tables it cannot remove.' );
		} catch ( JobConflict $refused ) {
			self::assertSame(
				[
					'job'  => $job->id,
					'code' => $code,
				],
				$refused->context()
			);
		}
		self::assertArrayHasKey( 'database_owner', $services['jobs']->get( $job->id )?->data ?? [] );
		self::assertSame( $private, $this->private_tables() );
	}

	public function test_a_binding_and_plan_of_one_prefix_whose_tables_are_those_of_another_are_neither_listed_nor_discarded(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$private  = $this->private_tables();
		$document = $services['jobs']->get( $applied->id );
		self::assertNotNull( $document );
		// Binding and plan say _wp_, whose private tables begin with bfr_r_, while the plan's
		// tables are those of wp_, whose private tables begin with _bfr_r_.
		$prefixed                                   = clone $document;
		$prefixed->data['database_owner']['prefix'] = '_wp_';
		$prefixed->data['exchange_plan']['prefix']  = '_wp_';
		$services['jobs']->save( $prefixed );
		$elsewhere = self::failover( $services['jobs'], $prefixed );
		self::assertFalse( DatabaseGeneration::readable( $elsewhere ) );
		// Before, as another server's binding it was listed, its review named thirteen tables
		// beginning with bfr_r_, and its discard forgot the binding of the five _bfr_r_ tables here.
		self::assertNotContains( $applied->id, array_column( $services['changes']->foreign_bindings()['jobs'], 'job' ) );
		self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->discard_review( $applied->id, 1 ) );
		self::not_discarded( 'database_binding_unreadable', fn () => $services['changes']->discard( $applied->id, 1, 'rest', str_repeat( 'd', 64 ) ) );
		self::assertArrayHasKey( 'database_owner', $services['jobs']->get( $applied->id )?->data ?? [] );
		// On its own server a new database apply waits for it, and a backup of all tables goes
		// on. Before, no apply waited, and the backup failed at the plan's own check.
		$services['jobs']->save( $prefixed );
		self::assertContains( 'database_binding_unreadable', $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
		self::assertSame( [], DatabaseGeneration::exclusions( $this->direct, $prefixed ) );
		self::assertSame( $private, $this->private_tables() );
		$services['jobs']->save( $document );
		self::assertTrue( DatabaseGeneration::readable( $document ) );
	}

	/**
	 * The private tables of the test database whose names carry a token.
	 *
	 * @return list<string>
	 */
	private function tables_of( string $token ): array {
		return array_values( array_filter( $this->private_tables(), static fn ( string $table ): bool => str_starts_with( $table, '_bfr_r_' . $token . '_' ) ) );
	}

	/**
	 * Records whose cleanup reaches its end and drops nothing, or less than the binding's tables
	 * that are there: their tables carry the binding's token in their names, or are the
	 * physical tables of its plan, but not the proof that the cleanup requires. Each names the
	 * tables that must survive the expiry, apart from those that the cleanup may remove, such as
	 * the ledger at a cursor that points to it.
	 *
	 * @return iterable<string,array{\Closure(self,array<string,mixed>):array{Job,list<string>}}>
	 */
	public static function unproven_tables(): iterable {
		yield 'an import whose fingerprint was changed' => [
			static function ( self $test, array $services ): array {
				$job = $test->import_binding( $services, [ 'fingerprint' => str_repeat( 'c', 64 ) ] );
				return [ $job, $test->tables_of( $job->data['database_owner']['token'] ) ];
			},
		];
		yield 'an import whose cursor skipped its tables' => [
			static function ( self $test, array $services ): array {
				$job = $test->import_binding( $services, [], [ 'database_cleanup' => count( $test->manifest->tables ) ] );
				// The cursor points to the ledger, which the cleanup drops; the shadows it skipped stay.
				return [ $job, array_values( preg_grep( '/_t[0-9]+\z/', $test->tables_of( $job->data['database_owner']['token'] ) ) ) ];
			},
		];
		yield 'an exchange whose token was changed after its cleanup began' => [
			static function ( self $test, array $services ): array {
				$applied = self::applied( $services );
				$changed = $services['jobs']->get( $applied->id );
				self::assertNotNull( $changed );
				$token                                        = $changed->data['database_owner']['token'];
				$changed->data['retained_until']              = $services['clock']->seconds - 1;
				$changed->data['database_cleanup_generation'] = 'applied';
				$changed->data['database_cleanup']            = 1;
				$changed->data['database_owner']['token']     = str_repeat( 'f', 32 );
				$services['jobs']->save( $changed );
				// A table of the new token's names without an ownership comment: it carries the
				// binding's token in its name only, and its name sorts after those of the plan.
				$named = '_bfr_r_' . str_repeat( 'f', 32 ) . '_t0';
				$test->db->execute( 'CREATE TABLE `' . $named . '` (id INT PRIMARY KEY) ENGINE=InnoDB' );
				return [ $changed, [ ...$test->tables_of( $token ), $named ] ];
			},
		];
		yield 'an undone exchange whose token was changed after its cleanup began' => [
			static function ( self $test, array $services ): array {
				$applied = self::applied( $services );
				self::undo( $services, $applied );
				$changed = $services['jobs']->get( $applied->id );
				self::assertNotNull( $changed );
				self::assertSame( 'undone', $changed->data['database_generation'] ?? null );
				$token                                        = $changed->data['database_owner']['token'];
				$changed->data['retained_until']              = $services['clock']->seconds - 1;
				$changed->data['database_cleanup_generation'] = 'undone';
				$changed->data['database_cleanup']            = 1;
				$changed->data['database_owner']['token']     = str_repeat( 'e', 32 );
				$services['jobs']->save( $changed );
				// The restored generation and the witness: the tables of the plan after the exchange.
				return [ $changed, $test->tables_of( $token ) ];
			},
		];
	}

	/**
	 * @param \Closure(self,array<string,mixed>):array{Job,list<string>} $record The record and the tables of its binding that must survive.
	 */
	#[DataProvider( 'unproven_tables' )]
	public function test_an_expiry_names_the_tables_that_carry_its_binding_and_that_it_could_not_prove( \Closure $record ): void {
		$this->mysql_only();
		$services       = $this->services();
		[ $job, $left ] = $record( $this, $services );
		sort( $left, SORT_STRING );
		self::assertNotSame( [], $left );
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		// Checked against the database and against the record, apart from what the cleanup may
		// remove. Before, the test took the tables to name from those that survived, so that a
		// cleanup that dropped one of them passed as long as another stayed.
		self::assertSame( $left, array_values( array_intersect( $left, $this->private_tables() ) ), 'The cleanup cannot prove these tables to be the binding\'s and leaves them.' );
		// Before, the binding was forgotten and the tables stayed on the server named nowhere.
		self::assertArrayNotHasKey( 'database_owner', $saved->data );
		self::assertSame( $left, $saved->data['database_left'] ?? null );
		self::assertSame( 1, $saved->warnings_kept );
		self::assertStringContainsString( implode( ', ', $left ), $saved->warnings[ count( $saved->warnings ) - 1 ] );
		self::assertContains( 'database_tables_left', array_column( array_column( $services['jobs']->log( $saved )->read(), 'context' ), 'code' ) );
	}

	public function test_an_expiry_names_a_table_by_its_ownership_comment_each_name_once_and_leaves_out_those_of_another_record(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = $this->import_binding( $services, [ 'fingerprint' => str_repeat( 'c', 64 ) ] );
		$token    = $job->data['database_owner']['token'];
		$own      = $this->tables_of( $token );
		self::assertGreaterThan( 2, count( $own ) );
		// A table of other names whose ownership comment names this binding's token, and one with
		// the same comment whose names are those of another record's binding, whose own cleanup
		// removes its tables.
		$stranger = '_bfr_r_' . str_repeat( '0', 32 ) . '_t0';
		$another  = '_bfr_r_' . str_repeat( '9', 32 ) . '_t0';
		foreach ( [ $stranger, $another ] as $name ) {
			$this->db->execute( 'CREATE TABLE `' . $name . "` (id INT PRIMARY KEY) ENGINE=InnoDB COMMENT='backups-for-restic-restore/1:" . $token . ':' . str_repeat( 'c', 64 ) . "'" );
		}
		// A name that begins as the plugin's do but is not of their form, with that comment too,
		// before every other: it is not named, and the search goes on past it.
		$this->db->execute( "CREATE TABLE `_bfr_r_000` (id INT PRIMARY KEY) ENGINE=InnoDB COMMENT='backups-for-restic-restore/1:" . $token . ':' . str_repeat( 'c', 64 ) . "'" );
		// A comment that begins with the token and goes on with another character names another
		// token, which no record holds: it is not named either.
		$longer = '_bfr_r_' . str_repeat( '7', 32 ) . '_t0';
		$this->db->execute( 'CREATE TABLE `' . $longer . "` (id INT PRIMARY KEY) ENGINE=InnoDB COMMENT='backups-for-restic-restore/1:" . $token . '0:' . str_repeat( 'c', 64 ) . "'" );
		$other              = new Job( '20250101T000000Z-bbbbbb', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
		$other->state       = JobState::Succeeded;
		$other->finished_at = $services['clock']->seconds;
		$other->data        = [
			'restore'        => $services['source']->id,
			'user'           => 1,
			'database_owner' => [ 'token' => str_repeat( '9', 32 ) ] + $job->data['database_owner'],
			'retained_until' => $services['clock']->seconds + 3600,
		];
		$services['jobs']->save( $other );
		// The job named one of its tables before, and kept() a rebuilt one; the entries of
		// another form are left out, also one that is a list, and a list of another layout, as
		// an object in the document, gives a list.
		$named = $services['jobs']->get( $job->id );
		self::assertNotNull( $named );
		$named->data['database_left']    = [
			'first' => $own[0],
			'other' => 5,
		];
		$named->data['database_rebuilt'] = [ 7, $own[1], [ 'not', 'a', 'name' ] ];
		$services['jobs']->save( $named );
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		self::assertArrayNotHasKey( 'database_owner', $saved->data );
		$new = array_values( array_diff( [ ...$own, $stranger ], [ $own[0], $own[1] ] ) );
		sort( $new, SORT_STRING );
		self::assertSame( [ $own[0], ...$new ], $saved->data['database_left'] ?? null );
		$warning = $saved->warnings[ count( $saved->warnings ) - 1 ];
		self::assertStringStartsWith( count( $new ) . ' private tables of this database restore are still in the database after its cleanup.', $warning );
		self::assertStringEndsWith( ': ' . implode( ', ', $new ), $warning );
		self::assertStringNotContainsString( $another, $warning );
		self::assertStringNotContainsString( $longer, $warning );
		self::assertStringNotContainsString( '_bfr_r_000,', $warning . ',' );
		self::assertArrayHasKey( 'database_owner', $services['jobs']->get( $other->id )?->data ?? [] );
	}

	public function test_an_expiry_raises_its_first_failure_after_every_generation_had_its_turn_and_a_record_that_cannot_be_read_is_none(): void {
		$this->mysql_only();
		$services = $this->services();
		self::assertSame( 1, preg_match( '/\A(_bfr_r_([0-9a-f]{32}))_p\z/', $this->importer->tables->progress(), $import ) );
		$facts   = ( new SwapCatalog( $this->direct ) )->facts();
		$binding = fn ( string $token, array $change = [] ): array => $change + [
			'version'     => 1,
			'prefix'      => 'wp_',
			'fingerprint' => $this->manifest->fingerprint,
			'count'       => count( $this->manifest->tables ),
			'token'       => $token,
			'database'    => $facts['database'],
			'uuid'        => $facts['uuid'],
		];
		$held    = str_repeat( 'b', 32 );
		// Newest first, as the expiry visits them: the suite's own import, whose first shadow a
		// temporary table of the plugin's session hides, which fails as a database failure; a
		// binding of another layout; a cursor past the count; and an import whose tables another
		// session has locked, which fails as a refusal that is no database failure.
		$records = [
			'20260101T000004Z-aaaaaa' => [ 'database_owner' => $binding( $import[2] ) ],
			'20260101T000003Z-aaaaaa' => [ 'database_owner' => $binding( str_repeat( 'c', 32 ), [ 'version' => 2 ] ) ],
			'20260101T000002Z-aaaaaa' => [
				'database_owner'   => $binding( str_repeat( 'd', 32 ) ),
				'database_cleanup' => 99,
			],
			'20260101T000001Z-aaaaaa' => [ 'database_owner' => $binding( $held ) ],
		];
		foreach ( $records as $id => $data ) {
			$job              = new Job( $id, JobType::DatabaseApply, 'manual', $services['clock']->seconds );
			$job->state       = JobState::Failed;
			$job->finished_at = $services['clock']->seconds;
			$job->data        = [
				'restore' => $services['source']->id,
				'user'    => 1,
			] + $data;
			$services['jobs']->save( $job );
		}
		$this->db->execute( 'CREATE TEMPORARY TABLE `' . $import[1] . '_t0` (id INT)' );
		$other = MysqliConnection::connect( $this->database );
		self::assertNotNull( $other );
		$lock = substr( 'bfr-restore-' . hash( 'sha256', '_bfr_r_' . $held . '_p' ), 0, 64 );
		self::assertSame( '1', $other->rows( "SELECT GET_LOCK('" . $lock . "', 0) AS acquired" )[0]['acquired'] ?? null );
		try {
			$services['changes']->expire( false, microtime( true ) + 30 );
			self::fail( 'The failure of the first generation was not raised.' );
		} catch ( DatabaseFailed $first ) {
			self::assertSame( 'A database restore table is hidden by another session object.', $first->getMessage() );
		} finally {
			$other->rows( "SELECT RELEASE_LOCK('" . $lock . "') AS released" );
			$this->db->execute( 'DROP TEMPORARY TABLE `' . $import[1] . '_t0`' );
		}
		$seen = [];
		foreach ( array_keys( $records ) as $id ) {
			$job = $services['jobs']->get( $id );
			self::assertNotNull( $job );
			$seen[ $id ] = [ $job->result['database_cleanup_pending'] ?? false, isset( $job->data['database_unreadable'] ) ];
		}
		// Every generation had its turn: the two that failed wait for a later heartbeat, the two
		// that cannot be read are recorded as such, and neither of those clears the first failure.
		self::assertSame(
			[
				'20260101T000004Z-aaaaaa' => [ true, false ],
				'20260101T000003Z-aaaaaa' => [ false, true ],
				'20260101T000002Z-aaaaaa' => [ false, true ],
				'20260101T000001Z-aaaaaa' => [ true, false ],
			],
			$seen
		);
	}

	public function test_an_exchange_whose_record_disagrees_with_its_witness_or_lost_its_window_is_a_cleanup_that_cannot_go_on(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$private  = $this->private_tables();
		$document = $services['jobs']->get( $applied->id );
		self::assertNotNull( $document );
		// Its window is gone: an exchange on this server without one is an interrupted one.
		$lost = clone $document;
		unset( $lost->data['retained_until'] );
		$services['jobs']->save( $lost );
		self::not_discarded( 'database_exchange_cleanup', fn () => $services['jobs']->create( JobType::Backup, 'schedule', $services['clock']->seconds ) );
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		$saved = $services['jobs']->get( $applied->id );
		self::assertNotNull( $saved );
		self::assertIsInt( $saved->data['database_unreadable'] ?? null );
		self::assertArrayHasKey( 'database_owner', $saved->data );
		self::assertSame( [ 'database_cleanup_unreadable' ], array_column( array_column( $services['jobs']->log( $saved )->read(), 'context' ), 'code' ) );
		self::assertSame( $private, $this->private_tables(), 'Nothing was dropped.' );
		// Until 2026-11-28 it held every new job for good; now it holds none.
		$backup        = $services['jobs']->create( JobType::Backup, 'schedule', $services['clock']->seconds );
		$backup->state = JobState::Succeeded;
		$services['jobs']->save( $backup );
		// The witness says that the exchange was made, the record that it was undone, and no undo
		// left an attempt to recover it from.
		$undone                              = clone $document;
		$undone->data['database_generation'] = 'undone';
		$undone->data['retained_until']      = $services['clock']->seconds - 1;
		$services['jobs']->save( $undone );
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		$saved = $services['jobs']->get( $applied->id );
		self::assertNotNull( $saved );
		self::assertIsInt( $saved->data['database_unreadable'] ?? null );
		self::assertArrayNotHasKey( 'database_cleanup_generation', $saved->data );
		self::assertSame( [ 'database_cleanup_unreadable', 'database_cleanup_unreadable' ], array_column( array_column( $services['jobs']->log( $saved )->read(), 'context' ), 'code' ) );
		self::assertSame( $private, $this->private_tables(), 'Nothing was dropped.' );
	}

	public function test_uninstall_names_the_tables_that_its_cleanup_left_and_refuses_while_they_are_there_also_after_the_heartbeat(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = $this->import_binding( $services, [ 'fingerprint' => str_repeat( 'c', 64 ) ] );
		$private  = $this->private_tables();
		// A newer record that cannot be read refuses first, and its refusal is the one raised.
		$newer              = new Job( '20991231T000000Z-a1b2c3', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
		$newer->state       = JobState::Failed;
		$newer->finished_at = $services['clock']->seconds;
		$newer->data        = [ 'database_owner' => [ 'version' => 2 ] + $job->data['database_owner'] ];
		$services['jobs']->save( $newer );
		try {
			$services['changes']->expire( true, microtime( true ) + 30 );
			self::fail( 'Uninstall forgot a binding whose record cannot be read.' );
		} catch ( JobConflict $refused ) {
			self::assertSame(
				[
					'job'  => $newer->id,
					'code' => 'database_binding_unreadable',
				],
				$refused->context()
			);
		}
		TempDir::remove( $services['jobs']->directory( $newer ) );
		self::uninstall_refused( $services, $job->id );
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		self::assertSame( $private, $this->private_tables() );
		self::assertNotSame( [], $saved->data['database_left'] ?? [] );
		// The administrator reactivates the plugin to read the warnings, and the heartbeat's
		// expiry runs. Before, it forgot the binding in the save that named the tables, and the
		// next deletion of the plugin went on with the tables named nowhere.
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		self::uninstall_refused( $services, $job->id );
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		self::assertArrayNotHasKey( 'database_owner', $saved->data );
		self::assertArrayNotHasKey( 'database_left_done', $saved->data, 'The tables are there: the heartbeat keeps their names.' );
		self::assertSame( $saved->data['database_left'], JobStore::left_tables( $saved ) );
		// Once an administrator has dropped them, uninstall goes on.
		foreach ( $saved->data['database_left'] as $table ) {
			$this->db->execute( 'DROP TABLE `' . $table . '`' );
		}
		self::assertTrue( $services['changes']->expire( true, microtime( true ) + 30 ) );
	}

	/**
	 * Refuses uninstall with database_tables_left and the job that names the tables.
	 *
	 * @param array{changes:DatabaseChanges} $services Job services.
	 */
	private static function uninstall_refused( array $services, string $job ): void {
		try {
			$services['changes']->expire( true, microtime( true ) + 30 );
			self::fail( 'Uninstall went on while tables that a cleanup left are there.' );
		} catch ( JobConflict $refused ) {
			self::assertSame(
				[
					'job'  => $job,
					'code' => 'database_tables_left',
				],
				$refused->context()
			);
		}
	}

	/**
	 * Finished backups after everything so far, one second apart, which the job history counts.
	 *
	 * @param array{jobs:JobStore,clock:FrozenClock} $services Job services.
	 */
	private static function later_backups( array $services, int $count ): void {
		for ( $i = 0; $i < $count; ++$i ) {
			++$services['clock']->seconds;
			$backup              = $services['jobs']->create( JobType::Backup, 'schedule', $services['clock']->seconds );
			$backup->state       = JobState::Succeeded;
			$backup->finished_at = $services['clock']->seconds;
			$services['jobs']->save( $backup );
		}
	}

	/**
	 * Bindings whose cleanup ends with tables on the server that it keeps: one that it could not
	 * prove to be the binding's, and one rebuilt after the exchange.
	 *
	 * @return iterable<string,array{string,\Closure(self,array<string,mixed>):Job}>
	 */
	public static function kept_tables(): iterable {
		yield 'tables that the cleanup could not prove' => [
			'database_left',
			static fn ( self $test, array $services ): Job => $test->import_binding( $services, [ 'fingerprint' => str_repeat( 'c', 64 ) ] ),
		];
		yield 'a retained table rebuilt after the exchange' => [
			'database_rebuilt',
			static function ( self $test, array $services ): Job {
				$applied = self::applied( $services );
				$test->optimize( trim( $test->holder( $applied, 'wp_posts', 'retained' ), '`' ) );
				$services['clock']->seconds = $applied->data['retained_until'] + 1;
				return $applied;
			},
		];
	}

	/**
	 * @param \Closure(self,array<string,mixed>):Job $record The binding.
	 */
	#[DataProvider( 'kept_tables' )]
	public function test_the_job_that_names_tables_that_an_expiry_kept_outlives_the_job_history_and_holds_uninstall_until_they_are_gone( string $field, \Closure $record ): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = $record( $this, $services );
		// The heartbeat's expiry comes first: it names the tables and forgets the binding.
		$expired = self::expire_all( $services, $job );
		$kept    = $expired->data[ $field ] ?? [];
		self::assertNotSame( [], $kept );
		self::assertSame( $kept, array_values( array_intersect( $kept, $this->private_tables() ) ), 'The tables stay.' );
		// Then 35 later jobs, and the job history keeps 30. Before, it deleted this job with the
		// only record that names the tables, and uninstall then went on.
		self::later_backups( $services, 35 );
		self::assertGreaterThan( 0, $services['jobs']->prune( 30, $services['clock']->seconds ) );
		self::assertNotNull( $services['jobs']->get( $job->id ), 'The job is kept while it names the tables.' );
		self::uninstall_refused( $services, $job->id );
		self::assertSame( $kept, JobStore::left_tables( $services['jobs']->get( $job->id ) ) );
		$facts = ( new SwapCatalog( $this->direct ) )->facts();
		self::assertSame(
			[
				'database' => $facts['database'],
				'server'   => $facts['uuid'],
			],
			$expired->data['database_left_on'] ?? null
		);
		// Every heartbeat sees them there and keeps their names.
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		self::assertArrayNotHasKey( 'database_left_done', $services['jobs']->get( $job->id )?->data ?? [] );
		// An administrator drops them by hand: uninstall goes on, and the heartbeat, which sees
		// them gone from the database and the server that held them, lets the names go, so that
		// the job history prunes the job as any other.
		foreach ( $kept as $table ) {
			$this->db->execute( 'DROP TABLE `' . $table . '`' );
		}
		self::assertTrue( $services['changes']->expire( true, microtime( true ) + 30 ) );
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		$gone = $services['jobs']->get( $job->id );
		self::assertNotNull( $gone );
		self::assertSame( [ 'at', 'user', 'via' ], array_keys( $gone->data['database_left_done'] ?? [] ) );
		self::assertSame( [ $services['clock']->seconds, 0, 'heartbeat' ], array_values( $gone->data['database_left_done'] ) );
		self::assertSame( [], JobStore::left_tables( $gone ) );
		self::assertContains( 'The private tables that the cleanup left are no longer in the database: the job no longer names them.', array_column( $services['jobs']->log( $gone )->read( 50 ), 'message' ) );
		$services['jobs']->prune( 30, $services['clock']->seconds );
		self::assertNull( $services['jobs']->get( $job->id ) );
	}

	public function test_the_names_of_kept_tables_are_not_let_go_where_the_site_uses_another_database_server(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = $this->import_binding( $services, [ 'fingerprint' => str_repeat( 'c', 64 ) ] );
		$expired  = self::expire_all( $services, $job );
		$left     = $expired->data['database_left'] ?? [];
		self::assertNotSame( [], $left );
		// The site moves to another server, where none of the tables is: the names of the server
		// that held them stay, since absence from here proves nothing.
		$moved = $services['jobs']->get( $job->id );
		self::assertNotNull( $moved );
		$moved->data['database_left_on']['server'] = '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002';
		$services['jobs']->save( $moved );
		foreach ( $left as $table ) {
			$this->db->execute( 'DROP TABLE `' . $table . '`' );
		}
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		self::later_backups( $services, 3 );
		$services['jobs']->prune( 1, $services['clock']->seconds );
		$kept = $services['jobs']->get( $job->id );
		self::assertNotNull( $kept, 'The job with the names is kept.' );
		self::assertSame( $left, JobStore::left_tables( $kept ) );
		// Uninstall cannot see them there and goes on: their names go with the plugin's files.
		self::assertTrue( $services['changes']->expire( true, microtime( true ) + 30 ) );
	}

	/**
	 * What the log of a job says where its cleanup cannot go on from its record.
	 *
	 * @param array{jobs:JobStore} $services Job services.
	 * @return list<string> Messages of the entries with the code of such a record.
	 */
	private static function unreadable_entries( array $services, Job $job ): array {
		$entries = array_filter( $services['jobs']->log( $job )->read(), static fn ( array $entry ): bool => in_array( $entry['context']['code'] ?? null, [ 'database_binding_unreadable', 'database_cleanup_unreadable' ], true ) );
		return array_values( array_column( $entries, 'message' ) );
	}

	/**
	 * Records of an applied exchange that the plugin refuses after its window, and how its
	 * warning lets a database administrator find the tables: by the token that it names, or by
	 * the names that it lists.
	 *
	 * @return iterable<string,array{\Closure(Job):void,string}>
	 */
	public static function stuck_exchanges(): iterable {
		yield 'a binding that cannot be read' => [
			static function ( Job $job ): void {
				$job->data['database_owner']['version'] = 2;
			},
			'token',
		];
		yield 'a cleanup record that cannot be read' => [
			static function ( Job $job ): void {
				$job->data['database_cleanup'] = $job->data['database_owner']['count'] + 1;
			},
			'names',
		];
	}

	/**
	 * An applied exchange of this suite after its window, or one that stopped before its swap,
	 * with the change of a record that the plugin refuses, beside another database restore whose
	 * binding holds a table of its own.
	 *
	 * @param array<string,mixed>  $services Job services.
	 * @param \Closure(Job):void $change The change of the record.
	 * @param bool                $prepared Whether the exchange stopped before its swap.
	 * @return array{Job,Job,string,list<string>,list<string>} The job as changed, as saved before, its token, its tables and those of the others.
	 */
	private function stuck_exchange( array $services, \Closure $change, bool $prepared = false ): array {
		if ( $prepared ) {
			$stopped              = self::before_swap( $services );
			$stopped->state       = JobState::Failed;
			$stopped->finished_at = $services['clock']->seconds;
			$services['jobs']->save( $stopped );
		}
		$applied = $prepared ? $stopped : self::applied( $services );
		$saved   = $services['jobs']->get( $applied->id );
		self::assertNotNull( $saved );
		if ( ! $prepared ) {
			$saved->data['retained_until'] = $services['clock']->seconds - 1;
		}
		$services['jobs']->save( $saved );
		$token = $saved->data['database_owner']['token'];
		$own   = $this->tables_of( $token );
		self::assertContains( '_bfr_r_' . $token . ( $prepared ? '_p' : '_a' ), $own );
		self::assertSame( ! $prepared, [] !== preg_grep( '/_b[0-9]+\z/', $own ), 'An applied exchange kept the earlier tables.' );
		// Another database restore within its window, whose table carries the ownership comment.
		$other              = new Job( '20250101T000000Z-cccccc', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
		$other->state       = JobState::Succeeded;
		$other->finished_at = $services['clock']->seconds;
		$other->data        = [
			'restore'        => $services['source']->id,
			'user'           => 1,
			'database_owner' => [ 'token' => str_repeat( '9', 32 ) ] + $saved->data['database_owner'],
			'retained_until' => $services['clock']->seconds + 3600,
		];
		$services['jobs']->save( $other );
		$this->db->execute( 'CREATE TABLE `_bfr_r_' . str_repeat( '9', 32 ) . "_t0` (id INT PRIMARY KEY) ENGINE=InnoDB COMMENT='backups-for-restic-restore/1:" . str_repeat( '9', 32 ) . ':' . $this->manifest->fingerprint . "'" );
		$others  = array_values( array_diff( $this->private_tables(), $own ) );
		$changed = clone $saved;
		$change( $changed );
		$services['jobs']->save( $changed );
		return [ $changed, $saved, $token, $own, $others ];
	}

	/**
	 * @param \Closure(Job):void $change The change of the record.
	 */
	#[DataProvider( 'stuck_exchanges' )]
	public function test_the_way_out_that_the_warning_names_finds_every_table_of_an_applied_exchange_and_no_other( \Closure $change, string $finder ): void {
		$this->mysql_only();
		$services                         = $this->services();
		[ $job, , $token, $own, $others ] = $this->stuck_exchange( $services, $change );
		self::assertNotContains( '_bfr_r_' . $token . '_a', array_filter( $others ) );
		for ( $expiry = 0; $expiry < 3; ++$expiry ) {
			$services['changes']->expire( false, microtime( true ) + 30 );
		}
		$marked = $services['jobs']->get( $job->id );
		self::assertNotNull( $marked );
		self::assertIsInt( $marked->data['database_unreadable'] ?? null );
		$warning = $marked->warnings[ count( $marked->warnings ) - 1 ];
		self::assertStringContainsString( 'If you have an unchanged copy of this job\'s document', $warning );
		self::assertStringContainsString( 'only the tables that they have verified to be this restore\'s', $warning );
		// The log entry says what the warning says. Before, it said that the record of the cleanup
		// could not be read, also where it could be read and no longer matched its tables.
		self::assertSame( [ 'token' === $finder ? 'The cleanup of the database restore cannot go on: its record cannot be read.' : 'The cleanup of the database restore cannot go on: its record cannot be read or no longer matches its tables.' ], self::unreadable_entries( $services, $marked ) );
		if ( 'token' === $finder ) {
			// docs/06: the names with the token that the warning names. Before, it found the tables
			// by their comment, which the earlier tables that the exchange kept do not carry, and
			// which every other restore's tables carry too.
			self::assertStringContainsString( 'Their names begin with _bfr_r_' . $token . '_ or bfr_r_' . $token . '_.', $warning );
			$found = array_column( $this->db->rows( "SELECT TABLE_NAME, TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND (TABLE_NAME LIKE '\\_bfr\\_r\\_" . $token . "\\_%' OR TABLE_NAME LIKE 'bfr\\_r\\_" . $token . "\\_%')" ), 'TABLE_NAME' );
		} else {
			self::assertSame( 1, preg_match( '/ are those of these that exist: (.*)\z/', $warning, $listed ), $warning );
			$found = array_values( array_intersect( explode( ', ', $listed[1] ), $this->private_tables() ) );
		}
		sort( $found, SORT_STRING );
		self::assertSame( $own, $found, 'Every table of the restore, and no other.' );
		foreach ( $found as $table ) {
			$this->db->execute( 'DROP TABLE `' . $table . '`' );
		}
		// Then the job's folder is moved out of jobs/, and that copy is kept.
		self::assertTrue( rename( $services['jobs']->directory( $job ), $this->directory . '/kept-' . $job->id ) );
		self::assertSame( [], $this->tables_of( $token ), 'No table of the restore is left.' );
		self::assertSame( $others, array_values( array_diff( $this->private_tables(), $own ) ), 'Nothing of another record was touched.' );
		self::assertArrayHasKey( 'database_owner', $services['jobs']->get( '20250101T000000Z-cccccc' )?->data ?? [] );
		self::assertTrue( $services['changes']->expire( true, microtime( true ) + 30 ), 'Uninstall goes on.' );
	}

	public function test_an_unchanged_copy_of_the_job_document_put_back_lets_the_heartbeat_remove_the_tables_itself(): void {
		$this->mysql_only();
		$services                              = $this->services();
		[ $job, $copy, $token, $own, $others ] = $this->stuck_exchange(
			$services,
			static function ( Job $job ): void {
				$job->data['database_owner']['version'] = 2;
			}
		);
		self::assertNotSame( [], $own );
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		self::assertIsInt( $services['jobs']->get( $job->id )?->data['database_unreadable'] ?? null );
		self::assertSame( $own, $this->tables_of( $token ), 'Nothing is dropped while the record cannot be read.' );
		// The way that drops nothing by hand: the copy is put back, and the cleanup goes on.
		$services['jobs']->save( $copy );
		$cleaned = self::expire_all( $services, $job );
		self::assertSame( [], $this->tables_of( $token ), 'The heartbeat removed every table of the restore.' );
		self::assertArrayNotHasKey( 'database_left', $cleaned->data );
		self::assertSame( $others, array_values( array_diff( $this->private_tables(), $own ) ) );
	}

	/**
	 * When the cleanup of an applied exchange whose recorded fingerprint was changed finds its
	 * witness: before its cleanup began, or after it began.
	 *
	 * @return iterable<string,array{array<string,mixed>}>
	 */
	public static function fingerprints(): iterable {
		yield 'an exchange that stopped before its swap' => [ [ 'prepared' => true ] ];
		yield 'before its cleanup began' => [ [] ];
		yield 'after its cleanup began' => [
			[
				'database_cleanup_generation' => 'applied',
				'database_cleanup'            => 1,
			],
		];
	}

	/**
	 * @param array<string,mixed> $cleanup How far its cleanup got.
	 */
	#[DataProvider( 'fingerprints' )]
	public function test_an_exchange_whose_fingerprint_was_changed_is_a_cleanup_that_cannot_go_on_and_says_so( array $cleanup ): void {
		$this->mysql_only();
		$services = $this->services();
		$prepared = $cleanup['prepared'] ?? false;
		unset( $cleanup['prepared'] );
		[ $job, $copy, $token, $own ] = $this->stuck_exchange(
			$services,
			static function ( Job $job ) use ( $cleanup ): void {
				$job->data                                  = $cleanup + $job->data;
				$job->data['database_owner']['fingerprint'] = str_repeat( 'c', 64 );
			},
			$prepared
		);
		// The witness under the binding's name carries the comment of the original fingerprint.
		// Before, every expiry was refused as a database failure ("A database restore name is
		// occupied by a table that this import does not own"), deferred with a warning that sent
		// the administrator to the database connection, and uninstall refused with the text of a
		// cleanup that could not finish.
		for ( $expiry = 0; $expiry < 3; ++$expiry ) {
			self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ), (string) $expiry );
		}
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		self::assertArrayHasKey( 'database_owner', $saved->data, 'Nothing is forgotten.' );
		self::assertIsInt( $saved->data['database_unreadable'] ?? null );
		self::assertArrayNotHasKey( 'database_cleanup_pending', $saved->result );
		self::assertSame( $own, $this->tables_of( $token ), 'Nothing is dropped.' );
		self::assertSame( [ 'database_cleanup_unreadable' ], array_column( array_column( $services['jobs']->log( $saved )->read(), 'context' ), 'code' ) );
		$warning = $saved->warnings[ count( $saved->warnings ) - 1 ];
		self::assertStringStartsWith( 'The record of the cleanup of the private tables of this database restore cannot be read or no longer matches those tables', $warning );
		self::assertStringNotContainsString( 'database connection', $warning );
		foreach ( $own as $table ) {
			self::assertStringContainsString( $table, $warning );
		}
		// Every other job starts; a new database apply and the discard say what is the case.
		$backup        = $services['jobs']->create( JobType::Backup, 'schedule', $services['clock']->seconds );
		$backup->state = JobState::Succeeded;
		$services['jobs']->save( $backup );
		self::assertContains( 'database_cleanup_unreadable', $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
		self::not_discarded( 'database_cleanup_unreadable', fn () => $services['changes']->discard_review( $job->id, 1 ) );
		try {
			$services['changes']->expire( true, microtime( true ) + 30 );
			self::fail( 'Uninstall forgot a binding whose tables it cannot remove.' );
		} catch ( JobConflict $refused ) {
			self::assertSame(
				[
					'job'  => $job->id,
					'code' => 'database_cleanup_unreadable',
				],
				$refused->context()
			);
		}
		// The way that drops nothing by hand: the unchanged document, put back.
		$services['jobs']->save( $copy );
		self::expire_all( $services, $job );
		self::assertSame( [], $this->tables_of( $token ) );
	}

	public function test_the_search_for_tables_that_a_cleanup_left_does_not_begin_past_the_end_of_a_tick(): void {
		$this->mysql_only();
		$services = $this->services();
		// The cursor at the ledger, the last table of an import: one bounded step drops it, and the
		// shadows that the cursor skipped are left.
		$count       = count( $this->manifest->tables );
		$job         = $this->import_binding( $services, [], [ 'database_cleanup' => $count ] );
		$token       = $job->data['database_owner']['token'];
		$job->result = [ 'database_cleanup_pending' => true ];
		$services['jobs']->save( $job );
		$shadows = array_values( preg_grep( '/_t[0-9]+\z/', $this->tables_of( $token ) ) );
		self::assertNotSame( [], $shadows );
		// A spent tick drops the ledger, and the search waits for the next tick. Before, it began
		// past the end of the tick, and the binding was forgotten in the same call.
		self::assertFalse( $services['changes']->expire( false, microtime( true ) - 1 ) );
		$waiting = $services['jobs']->get( $job->id );
		self::assertNotNull( $waiting );
		self::assertArrayHasKey( 'database_owner', $waiting->data );
		self::assertArrayNotHasKey( 'database_left', $waiting->data );
		self::assertSame( $count, $waiting->data['database_cleanup'] ?? null );
		self::assertTrue( DatabaseGeneration::cleanable( $waiting ) );
		self::assertTrue( $waiting->result['database_cleanup_pending'] ?? false, 'An earlier heartbeat deferred it, and it has not ended.' );
		self::assertSame( $shadows, $this->tables_of( $token ), 'The ledger is gone.' );
		// The next tick repeats the last ordinal, finds its table gone, and searches.
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		$named = $services['jobs']->get( $job->id );
		self::assertNotNull( $named );
		self::assertArrayNotHasKey( 'database_owner', $named->data );
		self::assertSame( $shadows, $named->data['database_left'] ?? null );
		self::assertArrayNotHasKey( 'database_cleanup_pending', $named->result );
	}

	/**
	 * The connection of this suite, recording the SQL of every query that reads rows.
	 *
	 * @param \ArrayObject<int, string> $queries The queries, in order.
	 */
	private function recording( \ArrayObject $queries ): Connection {
		return new class( $this->direct, $queries ) implements Connection {
			/**
			 * @param \ArrayObject<int, string> $queries The queries.
			 */
			public function __construct( private Direct $direct, private \ArrayObject $queries ) {}

			public function rows( string $sql ): array {
				$this->queries[] = $sql;
				return $this->direct->rows( $sql );
			}

			public function execute( string $sql ): int {
				return $this->direct->execute( $sql );
			}
		};
	}

	/**
	 * The table names that the identity lookups among these queries asked about.
	 *
	 * @param list<string> $queries Queries.
	 * @return list<string>
	 */
	private function looked_up( array $queries ): array {
		$names = [];
		foreach ( $queries as $sql ) {
			if ( str_contains( $sql, 'information_schema.INNODB_TABLES WHERE NAME IN (' ) && 1 <= preg_match_all( '/0x([0-9a-f]+)/', $sql, $literals ) ) {
				foreach ( $literals[1] as $literal ) {
					$names[] = substr( (string) hex2bin( $literal ), strlen( $this->database ) + 1 );
				}
			}
		}
		return $names;
	}

	public function test_the_search_for_tables_that_a_cleanup_left_looks_up_no_identity_of_another_record(): void {
		$this->mysql_only();
		$queries  = new \ArrayObject();
		$services = $this->services( null, null, fn (): Connection => $this->recording( $queries ) );
		$applied  = self::applied( $services );
		$saved    = $services['jobs']->get( $applied->id );
		self::assertNotNull( $saved );
		$saved->data['retained_until'] = $services['clock']->seconds - 1;
		$services['jobs']->save( $saved );
		// Beside it a database restore within its window, with a table of its token, and a table of
		// a token that no stored record names.
		$other              = new Job( '20250101T000000Z-cccccc', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
		$other->state       = JobState::Succeeded;
		$other->finished_at = $services['clock']->seconds;
		$other->data        = [
			'restore'        => $services['source']->id,
			'user'           => 1,
			'database_owner' => [ 'token' => str_repeat( '9', 32 ) ] + $saved->data['database_owner'],
			'retained_until' => $services['clock']->seconds + 3600,
		];
		$services['jobs']->save( $other );
		$held   = '_bfr_r_' . str_repeat( '9', 32 ) . '_t0';
		$unheld = '_bfr_r_' . str_repeat( '8', 32 ) . '_t0';
		foreach ( [ $held, $unheld ] as $table ) {
			$this->db->execute( 'CREATE TABLE `' . $table . '` (id INT PRIMARY KEY) ENGINE=InnoDB' );
		}
		$queries->exchangeArray( [] );
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
		$looked = $this->looked_up( $queries->getArrayCopy() );
		// The search asked about the table of no record, and not about the other record's, whose
		// own cleanup removes it. Before, it looked up the identities of every private table and
		// left out the other records' names afterwards.
		self::assertContains( $unheld, $looked );
		self::assertNotContains( $held, $looked );
		$expired = $services['jobs']->get( $applied->id );
		self::assertNotNull( $expired );
		self::assertArrayNotHasKey( 'database_owner', $expired->data );
		self::assertArrayNotHasKey( 'database_left', $expired->data, 'Neither table is the binding\'s.' );
		self::assertSame( [ $unheld, $held ], array_values( array_intersect( [ $unheld, $held ], $this->private_tables() ) ) );
	}

	public function test_an_expiry_beside_more_private_tables_than_one_identity_lookup_takes_forgets_its_binding(): void {
		$this->mysql_only();
		$services = $this->services();
		$applied  = self::applied( $services );
		$saved    = $services['jobs']->get( $applied->id );
		self::assertNotNull( $saved );
		$saved->data['retained_until'] = $services['clock']->seconds - 1;
		$services['jobs']->save( $saved );
		// 400 private tables of a token that no stored record names, as a rehearsal whose job is
		// gone leaves them: more names than one lookup of identities takes
		// (SwapCatalog::identities()), so the search looks them up in chunks.
		$stray = str_repeat( '8', 32 );
		for ( $number = 0; $number < 400; ++$number ) {
			$this->db->execute( 'CREATE TABLE `_bfr_r_' . $stray . '_t' . $number . '` (id INT PRIMARY KEY) ENGINE=InnoDB' );
		}
		self::assertGreaterThan( 3 * SwapCatalog::MAX_TABLES + 3, count( $this->tables_of( $stray ) ) );
		// A chunk of more names than the lookup takes would refuse every expiry of this binding.
		self::assertTrue( $services['changes']->expire( false, microtime( true ) + 60 ) );
		$expired = $services['jobs']->get( $applied->id );
		self::assertNotNull( $expired );
		self::assertArrayNotHasKey( 'database_owner', $expired->data );
		self::assertArrayNotHasKey( 'database_left', $expired->data, 'None of them is the binding\'s.' );
		self::assertCount( 400, $this->tables_of( $stray ) );
	}

	public function test_a_failed_cleanup_of_an_exchange_whose_witness_is_not_under_its_names_stays_a_database_failure(): void {
		$this->mysql_only();
		$services                = $this->services();
		[ $job, , $token, $own ] = $this->stuck_exchange(
			$services,
			static function ( Job $job ): void {
				$job->data['database_owner']['token'] = str_repeat( 'e', 32 );
			}
		);
		// No table under the binding's witness names, so none that names another owner: the
		// failure stays what it was. Telling such a record apart would need a lookup of the plan's
		// witness among every private table, which nothing does.
		try {
			$services['changes']->expire( false, microtime( true ) + 30 );
			self::fail( 'The failure of the cleanup was not raised.' );
		} catch ( DatabaseFailed $failed ) {
			self::assertSame( 'The database exchange lost its versioned physical state witness.', $failed->getMessage() );
		}
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		self::assertArrayNotHasKey( 'database_unreadable', $saved->data );
		self::assertTrue( $saved->result['database_cleanup_pending'] ?? false );
		self::assertSame( $own, $this->tables_of( $token ) );
	}

	public function test_an_older_exchange_whose_witness_names_another_owner_keeps_the_first_failure_of_the_expiry(): void {
		$this->mysql_only();
		$services  = $this->services();
		[ $older ] = $this->stuck_exchange(
			$services,
			static function ( Job $job ): void {
				$job->data['database_owner']['fingerprint'] = str_repeat( 'c', 64 );
			}
		);
		// A newer import whose tables another session has locked: the expiry meets its failure
		// first, and then the exchange, which it records as a cleanup that cannot go on.
		$newer = $this->import_binding( $services );
		self::assertGreaterThan( 0, strcmp( $newer->id, $older->id ) );
		$other = MysqliConnection::connect( $this->database );
		self::assertNotNull( $other );
		$lock = substr( 'bfr-restore-' . hash( 'sha256', '_bfr_r_' . $newer->data['database_owner']['token'] . '_p' ), 0, 64 );
		self::assertSame( '1', $other->rows( "SELECT GET_LOCK('" . $lock . "', 0) AS acquired" )[0]['acquired'] ?? null );
		try {
			$services['changes']->expire( false, microtime( true ) + 30 );
			self::fail( 'The first failure of the expiry was not raised.' );
		} catch ( JobConflict $first ) {
			self::assertSame( 'database_restore_busy', $first->context()['code'] ?? null );
		} finally {
			$other->rows( "SELECT RELEASE_LOCK('" . $lock . "') AS released" );
		}
		self::assertTrue( $services['jobs']->get( $newer->id )?->result['database_cleanup_pending'] ?? false );
		self::assertIsInt( $services['jobs']->get( $older->id )?->data['database_unreadable'] ?? null );
	}

	/**
	 * Runs work while the session of the plugin's connection carries a row limit, as one that the
	 * server's settings give or that code which ran before left.
	 *
	 * @template T
	 * @param \Closure(): T $work Work.
	 * @return T What the work returns.
	 */
	private function under_row_limit( int $limit, \Closure $work ): mixed {
		$this->db->execute( 'SET SESSION sql_select_limit = ' . $limit );
		try {
			return $work();
		} finally {
			$this->db->execute( 'SET SESSION sql_select_limit = DEFAULT' );
		}
	}

	public function test_a_row_limit_of_the_session_lets_no_names_go_while_their_tables_are_there(): void {
		$services = $this->services();
		$facts    = ( new SwapCatalog( $this->direct ) )->facts();
		$ids      = [ '20260101T000000Z-aaaaaa', '20260102T000000Z-bbbbbb' ];
		foreach ( $ids as $number => $id ) {
			$table = '_bfr_r_' . str_repeat( (string) ( $number + 1 ), 32 ) . '_t0';
			$this->db->execute( 'CREATE TABLE `' . $table . '` (id INT PRIMARY KEY) ENGINE=InnoDB' );
			$job              = new Job( $id, JobType::DatabaseApply, 'manual', $services['clock']->seconds );
			$job->state       = JobState::Succeeded;
			$job->finished_at = $services['clock']->seconds;
			$job->data        = [
				'restore'          => $services['source']->id,
				'database_left'    => [ $table ],
				'database_left_on' => [
					'database' => $facts['database'],
					'server'   => $facts['uuid'],
				],
			];
			$services['jobs']->save( $job );
		}
		// Before, the one query found one of the two tables, and the heartbeat let the other
		// job's names go while its table was there.
		self::assertTrue( $this->under_row_limit( 1, fn (): bool => $services['changes']->expire( false, microtime( true ) + 30 ) ) );
		foreach ( $ids as $id ) {
			self::assertArrayNotHasKey( 'database_left_done', $services['jobs']->get( $id )?->data ?? [ 'database_left_done' => true ], $id );
		}
		try {
			$this->under_row_limit( 1, fn (): bool => $services['changes']->expire( true, microtime( true ) + 30 ) );
			self::fail( 'Uninstall went on while tables that a cleanup left are there.' );
		} catch ( JobConflict $refused ) {
			self::assertSame( 'database_tables_left', $refused->context()['code'] ?? null );
		}
	}

	public function test_a_row_limit_of_the_session_leaves_no_table_of_a_forgotten_binding_unnamed(): void {
		$this->mysql_only();
		$services = $this->services();
		$job      = $this->import_binding( $services, [ 'fingerprint' => str_repeat( 'c', 64 ) ] );
		$own      = $this->tables_of( $job->data['database_owner']['token'] );
		sort( $own, SORT_STRING );
		self::assertGreaterThan( 2, count( $own ) );
		// Before, the search listed two of the six tables, named them, and forgot the binding with
		// the other four named nowhere.
		self::assertTrue( $this->under_row_limit( 2, fn (): bool => $services['changes']->expire( false, microtime( true ) + 30 ) ) );
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		self::assertArrayNotHasKey( 'database_owner', $saved->data );
		self::assertSame( $own, $saved->data['database_left'] ?? null );
	}

	/**
	 * Exchanges whose witness was converted to another engine after the apply: one applied and
	 * after its window, and one that stopped before its swap, whose witness is the import's ledger.
	 *
	 * @return iterable<string,array{bool}>
	 */
	public static function witnesses_of_another_engine(): iterable {
		yield 'an applied exchange' => [ false ];
		yield 'an exchange that stopped before its swap' => [ true ];
	}

	#[DataProvider( 'witnesses_of_another_engine' )]
	public function test_a_witness_of_another_engine_is_a_cleanup_that_cannot_go_on_and_says_so( bool $prepared ): void {
		$this->mysql_only();
		$services                = $this->services();
		[ $job, , $token, $own ] = $this->stuck_exchange( $services, static function (): void {}, $prepared );
		$witness                 = '`_bfr_r_' . $token . ( $prepared ? '_p' : '_a' ) . '`';
		// The conversion keeps the table's ownership comment.
		$this->db->execute( 'ALTER TABLE ' . $witness . ' ENGINE=MyISAM' );
		// Before, the witness names were looked up in the InnoDB dictionary alone: every expiry was
		// deferred as a database failure ("lost its versioned physical state witness"), with the
		// texts of the database connection, and the exchange that stopped before its swap refused
		// every backup for good.
		for ( $expiry = 0; $expiry < 3; ++$expiry ) {
			self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ), (string) $expiry );
		}
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		self::assertArrayHasKey( 'database_owner', $saved->data, 'Nothing is forgotten.' );
		self::assertIsInt( $saved->data['database_unreadable'] ?? null );
		self::assertArrayNotHasKey( 'database_cleanup_pending', $saved->result );
		self::assertSame( $own, $this->tables_of( $token ), 'Nothing is dropped.' );
		self::assertSame( [ 'database_cleanup_unreadable' ], array_column( array_column( $services['jobs']->log( $saved )->read(), 'context' ), 'code' ) );
		self::assertSame( [ 'The cleanup of the database restore cannot go on: its record cannot be read or no longer matches its tables.' ], self::unreadable_entries( $services, $saved ) );
		$warning = $saved->warnings[ count( $saved->warnings ) - 1 ];
		self::assertStringStartsWith( 'The record of the cleanup of the private tables of this database restore cannot be read or no longer matches those tables', $warning );
		self::assertStringContainsString( 'converted to another engine', $warning );
		self::assertStringNotContainsString( 'database connection', $warning );
		foreach ( $own as $table ) {
			self::assertStringContainsString( $table, $warning );
		}
		$backup        = $services['jobs']->create( JobType::Backup, 'schedule', $services['clock']->seconds );
		$backup->state = JobState::Succeeded;
		$services['jobs']->save( $backup );
		self::assertContains( 'database_cleanup_unreadable', $services['changes']->preview( $services['source']->id, 1 )['blockers'] );
		self::not_discarded( 'database_cleanup_unreadable', fn () => $services['changes']->discard_review( $job->id, 1 ) );
		try {
			$services['changes']->expire( true, microtime( true ) + 30 );
			self::fail( 'Uninstall forgot a binding whose tables it cannot remove.' );
		} catch ( JobConflict $refused ) {
			self::assertSame(
				[
					'job'  => $job->id,
					'code' => 'database_cleanup_unreadable',
				],
				$refused->context()
			);
		}
		// The way back that the warning gives: the witness converted back to InnoDB, a rebuild that
		// keeps its comment, which the cleanup recognises.
		$this->db->execute( 'ALTER TABLE ' . $witness . ' ENGINE=InnoDB' );
		self::expire_all( $services, $job );
		self::assertSame( [], $this->tables_of( $token ) );
	}

	public function test_an_expiry_whose_connections_cannot_be_opened_defers_the_binding_keeps_the_first_failure_and_goes_on(): void {
		$this->mysql_only();
		$calls    = new \ArrayObject(
			[
				'opened' => 0,
				'armed'  => false,
			]
		);
		$direct   = $this->direct;
		$services = $this->services(
			null,
			null,
			static function () use ( $calls, $direct ): Direct {
				++$calls['opened'];
				// The first two openings while armed: the newer binding's cleanup, then the question
				// whether its witness names another owner. A lost handle that cannot be opened again
				// is the state in which a cleanup fails.
				if ( $calls['armed'] && $calls['opened'] <= 2 ) {
					DatabaseFailed::raise( 'Opening ' . $calls['opened'] . ' failed.', [ 'code' => 'database_restore_busy' ] );
				}
				return $direct;
			}
		);
		// An older interrupted import, due, whose cleanup drops its tables, and a newer binding.
		$seconds                    = $services['clock']->seconds;
		$services['clock']->seconds = $seconds - 1000;
		$older                      = $this->import_binding( $services );
		$services['clock']->seconds = $seconds;
		$newer                      = $this->import_binding( $services, [ 'token' => str_repeat( '8', 32 ) ] );
		$token                      = $older->data['database_owner']['token'];
		self::assertNotSame( [], $this->tables_of( $token ) );
		$calls['armed'] = true;
		try {
			$services['changes']->expire( false, microtime( true ) + 30 );
			self::fail( 'The expiry hid the failure of a cleanup.' );
		} catch ( DatabaseFailed $failed ) {
			// Before, the second opening's failure left the catch and ended the run.
			self::assertSame( 'Opening 1 failed.', $failed->getMessage() );
		}
		self::assertGreaterThan( 2, $calls['opened'] );
		$deferred = $services['jobs']->get( $newer->id );
		self::assertNotNull( $deferred );
		self::assertArrayHasKey( 'database_owner', $deferred->data );
		self::assertArrayNotHasKey( 'database_unreadable', $deferred->data );
		self::assertTrue( $deferred->result['database_cleanup_pending'] ?? false );
		self::assertSame( 'Database generation cleanup is overdue. Restore the original database connection and permissions so that the heartbeat can finish.', $deferred->warnings[ count( $deferred->warnings ) - 1 ] ?? null );
		// The loop went on to the older binding in the same run.
		$cleaned = $services['jobs']->get( $older->id );
		self::assertNotNull( $cleaned );
		self::assertArrayNotHasKey( 'database_owner', $cleaned->data );
		self::assertSame( [], $this->tables_of( $token ) );
	}

	public function test_the_expiry_asks_nothing_about_the_witness_of_a_binding_of_another_server(): void {
		$this->mysql_only();
		$opened   = new \ArrayObject( [ 'count' => 0 ] );
		$direct   = $this->direct;
		$services = $this->services(
			null,
			null,
			static function () use ( $opened, $direct ): Direct {
				++$opened['count'];
				return $direct;
			}
		);
		$job      = $this->import_binding( $services, [ 'uuid' => '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002' ] );
		for ( $expiry = 0; $expiry < 2; ++$expiry ) {
			$opened['count'] = 0;
			self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ), (string) $expiry );
			// One opening, for its cleanup, whose load() refuses a binding of another server. Before,
			// every heartbeat opened the connection again for each such binding to ask whether its
			// witness names another owner, which load() refused first.
			self::assertSame( 1, $opened['count'], (string) $expiry );
		}
		$saved = $services['jobs']->get( $job->id );
		self::assertNotNull( $saved );
		self::assertArrayHasKey( 'database_owner', $saved->data );
		self::assertIsInt( $saved->data['database_foreign'] ?? null );
		self::assertArrayNotHasKey( 'database_unreadable', $saved->data );
	}

	public function test_an_account_whose_grants_are_on_single_tables_lets_no_names_go_and_uninstall_refuses(): void {
		$this->mysql_only();
		$user     = 'bfr_narrow_' . bin2hex( random_bytes( 5 ) );
		$host     = $this->admin->rows( "SELECT SUBSTRING_INDEX(USER(), '@', -1) AS host" )[0]['host'];
		$account  = "'" . $user . "'@'" . $host . "'";
		$password = bin2hex( random_bytes( 24 ) );
		$endpoint = getenv( 'BFR_TEST_MYSQL_HOST' );
		$endpoint = is_string( $endpoint ) && '' !== $endpoint ? $endpoint : 'localhost';
		$table    = '_bfr_r_' . str_repeat( '4', 32 ) . '_t0';
		$this->db->execute( 'CREATE TABLE `' . $table . '` (id INT PRIMARY KEY) ENGINE=InnoDB' );
		$this->admin->execute( 'CREATE USER ' . $account . " IDENTIFIED BY '" . $password . "'" );
		try {
			// Grants on single tables of the site, none on the table that the cleanup left: the
			// listing of the tables shows only those, and a query of any other is refused.
			$this->admin->execute( 'GRANT SELECT, INSERT, UPDATE, DELETE ON `' . $this->database . '`.`wp_options` TO ' . $account );
			$narrow           = new Direct( new \mysqli( $endpoint, $user, $password, $this->database ) );
			$which            = new \ArrayObject( [ 'narrow' => true ] );
			$direct           = $this->direct;
			$services         = $this->services( null, null, static fn (): Direct => $which['narrow'] ? $narrow : $direct );
			$facts            = ( new SwapCatalog( $direct ) )->facts();
			$job              = new Job( '20260101T000000Z-aaaaaa', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
			$job->state       = JobState::Succeeded;
			$job->finished_at = $services['clock']->seconds;
			$job->data        = [
				'restore'          => $services['source']->id,
				'database_left'    => [ $table ],
				'database_left_on' => [
					'database' => $facts['database'],
					'server'   => $facts['uuid'],
				],
			];
			$services['jobs']->save( $job );
			$released = static fn (): bool => isset( $services['jobs']->get( $job->id )?->data['database_left_done'] );
			// Before, the listing that showed none of them let the names go, and uninstall went on.
			self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
			self::assertFalse( $released() );
			try {
				$services['changes']->expire( true, microtime( true ) + 30 );
				self::fail( 'Uninstall went on while a table that a cleanup left is there.' );
			} catch ( JobConflict $refused ) {
				self::assertSame(
					[
						'job'  => $job->id,
						'code' => 'database_tables_left',
					],
					$refused->context()
				);
			}
			// Once the table is gone, that account still cannot tell; one that sees the database lets the names go.
			$this->db->execute( 'DROP TABLE `' . $table . '`' );
			self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
			self::assertFalse( $released() );
			$which['narrow'] = false;
			self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ) );
			self::assertTrue( $released() );
			self::assertTrue( $services['changes']->expire( true, microtime( true ) + 30 ), 'Uninstall goes on.' );
		} finally {
			$this->admin->execute( 'DROP USER ' . $account );
		}
	}

	/**
	 * Where uninstall asks the server about the tables that the listing does not show: for a job
	 * whose recorded place is the connected database and server, or that records none, and not
	 * for one of another place, whatever the session's account may see.
	 */
	public function test_uninstall_asks_about_unlisted_tables_only_of_this_place_or_of_none(): void {
		$this->mysql_only();
		$user     = 'bfr_elsewhere_' . bin2hex( random_bytes( 5 ) );
		$host     = $this->admin->rows( "SELECT SUBSTRING_INDEX(USER(), '@', -1) AS host" )[0]['host'];
		$account  = "'" . $user . "'@'" . $host . "'";
		$password = bin2hex( random_bytes( 24 ) );
		$endpoint = getenv( 'BFR_TEST_MYSQL_HOST' );
		$endpoint = is_string( $endpoint ) && '' !== $endpoint ? $endpoint : 'localhost';
		$this->admin->execute( 'CREATE USER ' . $account . " IDENTIFIED BY '" . $password . "'" );
		try {
			// Grants on one table of the site: a query of any other table answers 1142, also of
			// one that is not there.
			$this->admin->execute( 'GRANT SELECT, INSERT, UPDATE, DELETE ON `' . $this->database . '`.`wp_options` TO ' . $account );
			$narrow   = new Direct( new \mysqli( $endpoint, $user, $password, $this->database ) );
			$which    = new \ArrayObject( [ 'narrow' => false ] );
			$direct   = $this->direct;
			$services = $this->services( null, null, static fn (): Direct => $which['narrow'] ? $narrow : $direct );
			// A table that a cleanup left on another server, after a migration: not here.
			$job              = new Job( '20260101T000000Z-cccccc', JobType::DatabaseApply, 'manual', $services['clock']->seconds );
			$job->state       = JobState::Succeeded;
			$job->finished_at = $services['clock']->seconds;
			$job->data        = [
				'restore'          => $services['source']->id,
				'database_left'    => [ '_bfr_r_' . str_repeat( '7', 32 ) . '_t0' ],
				'database_left_on' => [
					'database' => 'bfr_moved',
					'server'   => '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002',
				],
			];
			$services['jobs']->save( $job );
			$released = static fn (): bool => isset( $services['jobs']->get( $job->id )?->data['database_left_done'] );
			// Uninstall goes on for both accounts, and the heartbeat lets nothing go: absence from
			// here proves nothing. Before, the account with grants on single tables refused
			// uninstall with database_tables_left, as the server answered 1142 for the table that
			// the record puts on the other server.
			foreach ( [
				'the database'  => false,
				'single tables' => true,
			] as $grants => $narrowed ) {
				$which['narrow'] = $narrowed;
				self::assertTrue( $services['changes']->expire( false, microtime( true ) + 30 ), $grants );
				self::assertFalse( $released(), $grants );
				self::assertTrue( $services['changes']->expire( true, microtime( true ) + 30 ), $grants );
			}
			// Names that record no place: the account that cannot see the tables may well be in
			// their database, so uninstall refuses for it, and goes on for one that sees.
			unset( $job->data['database_left_on'] );
			$services['jobs']->save( $job );
			self::assertNull( DatabaseGeneration::left_place( $job ) );
			$which['narrow'] = true;
			try {
				$services['changes']->expire( true, microtime( true ) + 30 );
				self::fail( 'Uninstall went on while a table of a record without a place may be here.' );
			} catch ( JobConflict $refused ) {
				self::assertSame(
					[
						'job'  => $job->id,
						'code' => 'database_tables_left',
					],
					$refused->context()
				);
			}
			$which['narrow'] = false;
			self::assertTrue( $services['changes']->expire( true, microtime( true ) + 30 ) );
		} finally {
			$this->admin->execute( 'DROP USER ' . $account );
		}
	}

	/**
	 * The two table options that the parser kept from 2026-12-07 on, as SHOW CREATE TABLE writes
	 * each of them on an InnoDB table that has it, which keeps its TABLE_ID when it gains it.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function options_kept_since(): iterable {
		yield 'CHECKSUM' => [ 'CHECKSUM=1' ];
		yield 'DELAY_KEY_WRITE' => [ 'DELAY_KEY_WRITE=1' ];
	}

	/**
	 * A table's definition as the parser read it until 2026-12-07, which left CHECKSUM and
	 * DELAY_KEY_WRITE out of the digest: the definition without them reads to the digest that the
	 * parser of that time gave for it with them (CreateStatementTest pins that digest).
	 */
	private function read_before_the_options_were_kept( string $table ): CreateStatement {
		$sql     = (string) preg_replace( '/[ \t]*(?:(?:\r\n|\r|\n)[ \t]*)+/', ' ', $this->db->rows( 'SHOW CREATE TABLE `' . $table . '`' )[0]['Create Table'] );
		$without = (string) preg_replace( '/ (?:CHECKSUM|DELAY_KEY_WRITE)=1(?= |\z)/', '', $sql );
		return CreateStatement::parse( $without . ';', $table, 'bfr_schema', '' );
	}

	/**
	 * The document of an exchange plan as a build before 2026-12-07 saved it: version 1, with the
	 * digests of that time's reading, read from the tables that hold the plan's two generations
	 * now, before its exchange or after it.
	 *
	 * @return array<string,mixed>
	 */
	private function saved_before_the_options_were_kept( ExchangePlan $plan, bool $applied ): array {
		$document            = $plan->document;
		$document['version'] = 1;
		foreach ( $document['pairs'] as $number => $pair ) {
			$document['pairs'][ $number ]['after_schema'] = $this->read_before_the_options_were_kept( $applied ? $pair['name'] : $plan->owned->shadow( $number ) )->structure;
			if ( null !== $pair['before'] ) {
				$prior = $this->read_before_the_options_were_kept( $applied ? $plan->owned->retained( $number ) : $pair['name'] );
				$document['pairs'][ $number ]['before_schema'] = hash( 'sha256', $prior->structure . $prior->comment );
			}
		}
		$number = array_search( 'wp_posts', array_column( $plan->document['pairs'], 'name' ), true );
		self::assertIsInt( $number );
		self::assertNotSame( $plan->document['pairs'][ $number ]['before_schema'], $document['pairs'][ $number ]['before_schema'], 'The current reading of the prior table differs from that of version 1.' );
		return $document;
	}

	/**
	 * An exchange that a build before 2026-12-07 applied, with a prior table that has CHECKSUM or
	 * DELAY_KEY_WRITE, as a table converted from MyISAM keeps them. Its plan of version 1 holds the
	 * prior table's digest without the option, and the undo reads the retained table as that
	 * plan does: in the current reading, the table "changed its schema" for the 24 hours of the
	 * window, although nothing in the database had changed. The earlier build's exchange is the
	 * same RENAME as this build's, of the same tables: the backup's table has neither option, so
	 * that both builds create its shadow alike.
	 */
	#[DataProvider( 'options_kept_since' )]
	public function test_an_exchange_applied_under_a_plan_of_version_1_is_reviewed_for_its_undo_and_undone( string $option ): void {
		$this->mysql_only();
		$this->db->execute( 'ALTER TABLE wp_posts ' . $option );
		$services = $this->services();
		$applied  = self::advance( $services['runner'], self::before_swap( $services ) );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		$owner = $services['jobs']->get( $applied->id );
		self::assertNotNull( $owner );
		$plan                         = DatabaseGeneration::load( $this->direct, $owner )->exchange();
		$owner->data['exchange_plan'] = $this->saved_before_the_options_were_kept( $plan, true );
		$services['jobs']->save( $owner );
		// The comparison itself, whose refusal the review turns into a blocker.
		[ $reviewed ] = ( new TableExchange( $this->direct ) )->review_undo( ExchangePlan::load( $owner->data['exchange_plan'], $plan->owned, 'wp_' ), 1 );
		self::assertSame( 1, $reviewed->document['version'] );
		$undone = self::undo( $services, $owner );
		self::assertSame( JobState::Succeeded, $undone->state, $undone->error?->message ?? '' );
		self::assertSame( [ [ 'title' => 'live-post' ] ], $this->db->rows( 'SELECT title FROM wp_posts' ) );
		self::assertStringContainsString( ' ' . $option . ' ', $this->db->rows( 'SHOW CREATE TABLE wp_posts' )[0]['Create Table'] );
		self::assertSame( 1, $services['jobs']->get( $applied->id )?->data['exchange_plan']['version'] ?? null, 'The plan keeps its version through the undo.' );
	}

	/**
	 * An exchange that a build before 2026-12-07 began, whose plan of version 1 it saved before
	 * the update, goes on under this build: the exchange reads the prior table as the plan does.
	 */
	#[DataProvider( 'options_kept_since' )]
	public function test_an_exchange_begun_under_a_plan_of_version_1_goes_on( string $option ): void {
		$this->mysql_only();
		$this->db->execute( 'ALTER TABLE wp_posts ' . $option );
		$services                   = $this->services();
		$job                        = self::before_swap( $services );
		$plan                       = DatabaseGeneration::load( $this->direct, $job )->exchange();
		$job->data['exchange_plan'] = $this->saved_before_the_options_were_kept( $plan, false );
		$services['jobs']->save( $job );
		$applied = self::advance( $services['runner'], $job );
		self::assertSame( JobState::Succeeded, $applied->state, $applied->error?->message ?? '' );
		self::assertSame( [ [ 'title' => 'snapshot-post' ] ], $this->db->rows( 'SELECT title FROM wp_posts' ) );
		self::assertSame( 1, $applied->data['exchange_plan']['version'] ?? null );
		$retained = $plan->owned->retained( (int) array_search( 'wp_posts', array_column( $plan->document['pairs'], 'name' ), true ) );
		self::assertStringContainsString( ' ' . $option . ' ', $this->db->rows( 'SHOW CREATE TABLE `' . $retained . '`' )[0]['Create Table'] );
	}

	/**
	 * A prior table's CHECKSUM at the review, and after it.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function checksum_changes(): iterable {
		yield 'gained after the review' => [ 'CHECKSUM=0', 'CHECKSUM=1' ];
		yield 'lost after the review' => [ 'CHECKSUM=1', 'CHECKSUM=0' ];
	}

	/**
	 * A plan of version 2 holds the current reading, which keeps CHECKSUM: a prior table whose
	 * CHECKSUM changed after the review, in place and under its identity, stops the exchange, and
	 * the same plan applies once the table is as it was reviewed.
	 */
	#[DataProvider( 'checksum_changes' )]
	public function test_a_plan_of_version_2_refuses_a_prior_table_whose_checksum_changed_after_the_review( string $reviewed, string $changed ): void {
		$this->mysql_only();
		$this->db->execute( 'ALTER TABLE wp_posts ' . $reviewed );
		$plan = $this->prepared();
		self::assertSame( 2, $plan->document['version'] );
		$this->db->execute( 'ALTER TABLE wp_posts ' . $changed );
		$worker = new TableExchange( $this->direct );
		try {
			$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
			self::fail( 'A prior table whose CHECKSUM changed was exchanged.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'The prior database generation changed its schema.', $refused->getMessage() );
		}
		self::assertSame( 'prepared', $worker->status( $plan ) );
		$this->db->execute( 'ALTER TABLE wp_posts ' . $reviewed );
		$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
		self::assertSame( 'applied', $worker->status( $plan ) );
	}

	/**
	 * A change that the site makes to a restored table in place, under its identity, after the
	 * exchange, and the clause that takes it back: a definition that only the current reading
	 * sees, and a comment, which the plan's digest leaves out and the import's ledger holds.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function restored_changes(): iterable {
		yield 'its CHECKSUM' => [ 'CHECKSUM=1', 'CHECKSUM=0' ];
		yield 'its comment' => [ "COMMENT='changed on the site'", "COMMENT='posts comment'" ];
	}

	/**
	 * The review of an undo and the undo compare each restored table with the plan's digest of
	 * it, in the reading of the plan's version, and with the comment that the import's ledger
	 * holds: either change alone keeps the restored generation live, and the same plan undoes
	 * once the table is as the exchange left it.
	 */
	#[DataProvider( 'restored_changes' )]
	public function test_an_undo_refuses_a_restored_table_whose_definition_or_comment_changed_after_the_exchange( string $changed, string $back ): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$worker = new TableExchange( $this->direct );
		$worker->run( $plan, 1, false, self::continuity(), self::no_copies( ... ) );
		self::assertSame( 'applied', $worker->status( $plan ) );
		$restored = $this->db->rows( 'SHOW CREATE TABLE wp_posts' )[0]['Create Table'];
		$this->db->execute( 'ALTER TABLE wp_posts ' . $changed );
		foreach ( [
			'review' => static fn ( TableExchange $worker ) => $worker->review_undo( $plan, 1 ),
			'undo'   => static fn ( TableExchange $worker ) => $worker->run( $plan, 1, true, self::continuity(), self::no_copies( ... ) ),
		] as $step => $call ) {
			try {
				$call( $worker );
				self::fail( 'The ' . $step . ' took a restored table that changed after the exchange.' );
			} catch ( DatabaseFailed $refused ) {
				self::assertSame( 'The imported database generation changed its schema.', $refused->getMessage(), $step );
			}
		}
		self::assertSame( 'applied', $worker->status( $plan ) );
		self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
		$this->db->execute( 'ALTER TABLE wp_posts ' . $back );
		self::assertSame( $restored, $this->db->rows( 'SHOW CREATE TABLE wp_posts' )[0]['Create Table'] );
		$worker->review_undo( $plan, 1 );
		$worker->run( $plan, 1, true, self::continuity(), self::no_copies( ... ) );
		self::assertSame( 'undone', $worker->status( $plan ) );
		self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
	}
}
