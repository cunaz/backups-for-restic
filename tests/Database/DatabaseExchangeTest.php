<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Database;

use BackupsForRestic\Database\Dump\DatabaseDump;
use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\Continuity;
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
use BackupsForRestic\Database\Restore\MysqliConnection as Direct;
use BackupsForRestic\Database\Restore\SessionDrain;
use BackupsForRestic\Database\Restore\SwapCatalog;
use BackupsForRestic\Database\Restore\TableExchange;
use BackupsForRestic\Database\Restore\TableImporter;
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
		$this->admin    = $admin;
		$this->database = 'bfr_exchange_' . bin2hex( random_bytes( 6 ) );
		$admin->execute( 'CREATE DATABASE `' . $this->database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
		$db = MysqliConnection::connect( $this->database );
		self::assertNotNull( $db );
		$this->db        = $db;
		$this->direct    = new Direct( $db->mysqli );
		$this->directory = TempDir::create( 'database-exchange' );
		$db->execute( 'CREATE TABLE wp_options (option_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,option_name VARCHAR(191) NOT NULL UNIQUE,option_value LONGTEXT NOT NULL,autoload VARCHAR(20) NOT NULL DEFAULT \'yes\') ENGINE=InnoDB' );
		$db->execute( 'CREATE TABLE wp_users (ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_login VARCHAR(60),user_pass VARCHAR(255),user_nicename VARCHAR(50),user_email VARCHAR(100),user_url VARCHAR(100),user_registered DATETIME,user_activation_key VARCHAR(255),user_status INT,display_name VARCHAR(250)) ENGINE=InnoDB' );
		$db->execute( 'CREATE TABLE wp_usermeta (umeta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,meta_key VARCHAR(255),meta_value LONGTEXT,KEY user_id (user_id)) ENGINE=InnoDB' );
		$db->execute( 'CREATE TABLE wp_posts (id INT PRIMARY KEY,title TEXT) ENGINE=InnoDB COMMENT=\'posts comment\'' );
		$db->execute( 'CREATE TABLE wp_snapshot_only (id INT PRIMARY KEY) ENGINE=InnoDB' );
		$options = [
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
		if ( '' !== $this->database ) {
			$this->admin->execute( 'DROP DATABASE IF EXISTS `' . $this->database . '`' );
		}
		if ( '' !== $this->directory ) {
			TempDir::remove( $this->directory );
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
		$worker->run( $plan, 1, false, self::continuity() );
		$worker->run( $plan, 1, false, self::continuity() );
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
		$worker->run( $plan, 1, true, self::continuity() );
		$worker->run( $plan, 1, true, self::continuity() );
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
			( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity() );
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
			if ( 1 === preg_match( '/\Areached (before|after)\n\z/', $line, $reached ) ) {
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
			$worker->run( $plan, 1, $undo, self::continuity() );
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
		( new TableExchange( $probe ) )->run( $plan, 1, false, self::continuity() );
		self::assertTrue( $queued );
		self::assertTrue( $writer->mysqli->reap_async_query() );
		self::assertSame( 'arrived-during-exchange', $this->db->rows( 'SELECT title FROM wp_posts WHERE id=123' )[0]['title'] );
	}

	public function test_bounded_cleanup_replays_without_dropping_a_live_or_replaced_table(): void {
		$this->mysql_only();
		$plan   = $this->prepared();
		$worker = new TableExchange( $this->direct );
		$worker->run( $plan, 1, false, self::continuity() );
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
			( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity(), $auth );
			self::fail( 'The exchange accepted revoked authority.' );
		} catch ( DatabaseFailed $failure ) {
			self::assertSame( 'database_exchange_changed', $failure->context()['code'] ?? null );
			self::assertSame( 'prepared', ( new TableExchange( $this->direct ) )->status( $plan ) );
		}
	}

	/**
	 * Stages this suite's dump as a successful rehearsal and builds the database job services
	 * of one site around it. The default drain keeps its grace period and its quiet interval
	 * short for the tests.
	 *
	 * @return array{changes:DatabaseChanges,runner:Runner,jobs:JobStore,staging:Staging,clock:FrozenClock,source:Job,files:string,site:string}
	 */
	private function services( ?SessionDrain $drain = null, ?\Closure $refresh = null, ?\Closure $connection = null, ?\Closure $capabilities = null ): array {
		$clock   = new FrozenClock();
		$random  = new SystemRandom();
		$jobs    = new JobStore( $this->directory . '/jobs', new Redactor(), $random );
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
		$changes = new DatabaseChanges(
			$jobs,
			$staging,
			$clock,
			$random,
			1,
			'wp_',
			$connection ?? fn (): Direct => $this->direct,
			static fn ( int $id ): array => 1 === $id ? [] : [ 'database_account' ],
			new FileMaintenance( $site ),
			$refresh ?? static function (): void {},
			new ExchangeSite( self::OWN, $capabilities ?? static fn (): array => [ 'manage_options', ...WordPressRoles::DATABASE ], static fn ( string $plugin ): bool => self::LATER_PLUGIN === $plugin ),
			$drain ?? new SessionDrain( 0.05, 10.0, 5.0, 0.02, 0.1 )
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
		];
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
	 */
	private static function before_swap( array $services ): Job {
		$preview = $services['changes']->preview( $services['source']->id, 1 );
		self::assertTrue( $preview['applicable'], implode( ',', $preview['blockers'] ) );
		$queued = $services['changes']->start_apply( $services['source']->id, 1, $preview['digest'] );
		return self::advance( $services['runner'], $queued, static fn ( Job $job ): bool => 'swapping_database' === $job->step );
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
		$services = $this->services( new SessionDrain( 0.05, 0.3, 0.3, 0.02, 0.1 ) );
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
	 * new session. While the server is down, no request gets one.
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
			( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity() );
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
		$exchange->run( $plan, 1, false, self::continuity() );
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
				$worker->run( $plan, 1, false, self::continuity() );
				self::fail( 'The apply accepted a grant revoked after confirmation.' );
			} catch ( DatabaseFailed ) {
				self::assertSame( 'prepared', $worker->status( $plan ) );
				self::assertSame( 'live-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
			}
			$this->admin->execute( 'GRANT TRIGGER ON `' . $scope . '`.* TO ' . $account );
			$worker = new TableExchange( $connect() );
			$worker->run( $plan, 1, false, self::continuity() );
			self::assertSame( 'snapshot-post', $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'] );
			$worker->review_undo( $plan, 1 );
			$worker->run( $plan, 1, true, self::continuity() );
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
			( new TableExchange( $this->direct ) )->run( $plan, 1, false, self::continuity() );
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
			$worker->run( $plan, 1, false, self::continuity( self::OWN ) );
			self::fail( 'The exchange brought live a list of active plugins without this plugin.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_plugins_invalid', $refused->context()['code'] ?? null );
			self::assertSame( 'prepared', $worker->status( $plan ) );
		}
		self::assertTrue( $worker->activate( $plan, false, self::OWN ) );
		self::assertFalse( $worker->activate( $plan, false, self::OWN ) );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN, self::OWN ] ), $this->options( $shadow )['active_plugins'] );
		// A list that has this plugin already stays as the backup stored it.
		$listed = serialize(
			[
				2 => self::OWN,
				5 => self::SNAPSHOT_PLUGIN,
			]
		);
		$this->private_option( $shadow, 'active_plugins', $listed );
		self::assertFalse( $worker->activate( $plan, false, self::OWN ) );
		self::assertSame( $listed, $this->options( $shadow )['active_plugins'] );
		self::assertSame( serialize( [ self::OWN, self::LATER_PLUGIN ] ), $this->options()['active_plugins'], 'The live list is not touched before the exchange.' );
		$worker->run( $plan, 1, false, self::continuity( self::OWN ) );
		self::assertSame( $listed, $this->options()['active_plugins'] );
		// Once the generation is live, nothing is written to it from here.
		$this->option( 'active_plugins', serialize( [ self::SNAPSHOT_PLUGIN ] ) );
		self::assertFalse( $worker->activate( $plan, false, self::OWN ) );
		self::assertSame( serialize( [ self::SNAPSHOT_PLUGIN ] ), $this->options()['active_plugins'] );
		// The undo adds it to the earlier generation, which has it already.
		self::assertFalse( $worker->activate( $plan, true, self::OWN ) );
		$retained = self::private_options( $plan, 'retained' );
		$this->private_option( $retained, 'active_plugins', serialize( [ self::LATER_PLUGIN ] ) );
		self::assertTrue( $worker->activate( $plan, true, self::OWN ) );
		self::assertSame( serialize( [ self::LATER_PLUGIN, self::OWN ] ), $this->options( $retained )['active_plugins'] );
		$worker->run( $plan, 1, true, self::continuity( self::OWN ) );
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
			( new TableExchange( $this->direct ) )->activate( $plan, false, self::OWN );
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
			$worker->run( $plan, 1, false, self::continuity() );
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
			( new TableExchange( $this->direct ) )->activate( $plan, false, self::OWN );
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
			( new TableExchange( $this->direct ) )->activate( $plan, false, self::OWN );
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
			$worker->run( $plan, 1, false, self::continuity() );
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
		$worker->run( $plan, 1, false, self::continuity() );
		$applied = $this->db->rows( 'SELECT title FROM wp_posts' )[0]['title'];
		$worker->run( $plan, 1, true, self::continuity() );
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
}
