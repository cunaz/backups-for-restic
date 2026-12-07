<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\DependsExternal;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Jobs\Apply\DatabaseChanges;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\SelfRequests;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\TestSite;

/**
 * The requests that run a live database exchange on a real WordPress (ADR 0043). A plugin of
 * the generation that is live writes an option and schedules an event of its own after every
 * tick of this plugin and writes an option at the end of every request: whatever of it reaches
 * the generation that an exchange brings live came from a request that held the other
 * generation's plugins after the exchange. Each request that the plugin brings to run the
 * exchange is shown: the WP-Cron request that a tick chains where the site requests itself, the
 * next tick of the admin page with the job's control token, and the plugin's WP-CLI command run
 * again after one at a terminal; that a cron service alone, on a site that does not request
 * itself, never takes the site into maintenance for it; and that another copy of this plugin
 * which a list names stays inactive.
 */
final class DatabaseExchangeRequestTest extends TestCase {

	private const string SETUP = 'test_setup_and_backup_through_wp_cron_restore_with_restic';

	/** A plugin that the site activates after the backup, which the apply stops. */
	private const string EARLIER = 'bfr-earlier-site';

	/** A plugin that the site activates after the apply, which the undo stops. */
	private const string RESTORED = 'bfr-restored-site';

	/** A copy of this plugin in another folder, and one with a renamed main file. */
	private const string COPY = 'bfr-plugin-copy/backups-for-restic.php';

	private const string RENAMED = 'bfr-plugin-renamed/main.php';

	/** A copy of this plugin whose folder the site does not have. */
	private const string GONE = 'bfr-plugin-gone/backups-for-restic.php';

	/** The account of the site's database, as bin/test-site.sh creates it. */
	private const array ACCOUNT = [ "'bfr_site'@'localhost'", "'bfr_site'@'%'" ];

	/**
	 * The accounts of the site's database to which this class gave PROCESS, which the exchange
	 * needs: only those are taken back.
	 *
	 * @var list<string>
	 */
	private static array $granted = [];

	/**
	 * Loopback chaining as the site had it before the class, or null where it was not read. Read
	 * in setUpBeforeClass(), so that the class's cleanup puts back only what it read. Before, it
	 * had a default and was read in the fixture's test, and a test that failed before that reading
	 * left the cleanup to write the default to a site that may have had another value.
	 */
	private static ?string $chaining = null;

	/**
	 * The database applies and undos that this class confirmed, oldest first: the cleanup ends one
	 * that still holds the site in maintenance before it asks the site again.
	 *
	 * @var list<string>
	 */
	private static array $confirmed = [];

	/**
	 * The restore jobs that this class started, whose stagings its cleanup removes: only those.
	 * Before, the cleanup removed every staging on the site, also one that the class never used.
	 *
	 * @var list<string>
	 */
	private static array $stagings = [];

	/** How often the site backed up by its schedule before this class, or null where it was not read. */
	private static ?string $frequency = null;

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'Run bin/install-test-tools.sh, bin/test-site.sh install and bin/test-site.sh start first.' );
		}
		$root = self::root();
		if ( null === $root || str_contains( strtolower( $root->rows( 'SELECT VERSION() AS version' )[0]['version'] ?? '' ), 'mariadb' ) ) {
			self::markTestSkipped( 'The live exchange needs MySQL; MariaDB has the manual procedure.' );
		}
		// The test site keeps the default schedule, a daily backup at 03:17 UTC: a run of this class
		// that crossed that slot met the scheduled backup, whose job kept a test's confirmation out.
		// The class backs up by hand only, and puts the schedule back, as ScheduleTest does. It does
		// not run where it cannot read or change the schedule; before, it went on with the schedule
		// as it was, and a cleanup that could not put it back said nothing.
		[ $status, $settings, $raw ] = TestSite::api( 'GET', '/settings' );
		self::assertSame( 200, $status, 'The settings could not be read before the class: ' . $raw );
		$chaining = $settings['values']['advanced.loopback_chaining'] ?? null;
		self::assertIsString( $chaining, 'The settings name loopback chaining: ' . $raw );
		self::$chaining     = $chaining;
		$frequency          = (string) ( $settings['values']['schedule.backup.frequency'] ?? 'daily' );
		[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'schedule.backup.frequency' => 'manual' ] ] );
		self::assertSame( 200, $status, 'The schedule could not be switched to backups by hand before the class: ' . $raw );
		self::$frequency = $frequency;
		foreach ( self::ACCOUNT as $account ) {
			$grants = implode( "\n", array_map( static fn ( array $row ): string => (string) reset( $row ), $root->rows( 'SHOW GRANTS FOR ' . $account ) ) );
			if ( ! str_contains( $grants, 'PROCESS' ) ) {
				// The exchange lists the sessions of the account with the dictionary's help.
				$root->execute( 'GRANT PROCESS ON *.* TO ' . $account );
				self::$granted[] = $account;
			}
		}
	}

	public static function tearDownAfterClass(): void {
		// The grants that this class added go whatever the site's cleanup does, and only those.
		// Before, a cleanup that failed, or a site that no longer answered, left them.
		$failure = null;
		try {
			if ( ! TestSite::available() ) {
				// A job of this class that still holds the site in maintenance, by its marker, is ended
				// first, and the site asked again; where it still does not answer, the skipped cleanup
				// is reported. Before, the cleanup was skipped without a word.
				foreach ( array_reverse( self::$confirmed ) as $job ) {
					if ( self::marker_of( $job ) ) {
						self::recover( $job );
						break;
					}
				}
				if ( ! TestSite::available() ) {
					self::fail( 'The site did not answer after the class, so its cleanup was skipped: the plugins, the settings, the stagings and the private generations of the class stay on it.' );
				}
			}
			TestSite::php(
				'require_once ABSPATH . "wp-admin/includes/plugin.php"; deactivate_plugins( $arguments, true );',
				[ self::EARLIER . '/' . self::EARLIER . '.php', self::RESTORED . '/' . self::RESTORED . '.php' ]
			);
			self::forget_plugins();
			foreach ( [ self::EARLIER, self::RESTORED, dirname( self::COPY ), dirname( self::RENAMED ) ] as $folder ) {
				TempDir::remove( TestSite::root() . '/wp-content/plugins/' . $folder );
			}
			// Both settings are put back before their answers are looked at, and after the rest of
			// the cleanup, which a failure of either would leave undone; the grants go last. Before, a
			// chaining setting that could not be put back skipped the schedule, the stagings and the
			// private generations, whose removal needs the grants.
			$chaining = null === self::$chaining ? null : TestSite::api( 'PUT', '/settings', [ 'values' => [ 'advanced.loopback_chaining' => self::$chaining ] ] );
			$schedule = null === self::$frequency ? null : TestSite::api( 'PUT', '/settings', [ 'values' => [ 'schedule.backup.frequency' => self::$frequency ] ] );
			foreach ( self::$stagings as $staging ) {
				TempDir::remove( TestSite::private_dir() . '/restores/' . $staging );
			}
			self::remove_generations();
			if ( null !== $chaining ) {
				self::assertSame( 200, $chaining[0], 'Loopback chaining could not be put back to "' . self::$chaining . '" after the class: ' . $chaining[2] );
			}
			if ( null !== $schedule ) {
				self::assertSame( 200, $schedule[0], 'The schedule could not be put back to "' . self::$frequency . '" after the class: ' . $schedule[2] );
			}
		} catch ( \Throwable $caught ) {
			$failure = $caught;
			throw $caught;
		} finally {
			// Each grant is taken back by itself, and the accounts that kept theirs are reported after
			// the loop, with a failure of the cleanup before it, which the report would otherwise hide.
			// Before, the first refusal ended the loop and left the second account its grant, and no
			// connection as root took back nothing without a word.
			$kept = [];
			foreach ( self::$granted as $account ) {
				try {
					( self::root() ?? throw new \RuntimeException( 'No connection as root.' ) )->execute( 'REVOKE PROCESS ON *.* FROM ' . $account );
				} catch ( \Throwable $refused ) {
					$kept[] = $account . ': ' . $refused->getMessage();
				}
			}
			self::$granted = [];
			if ( [] !== $kept ) {
				$report = 'PROCESS could not be taken back from ' . implode( '; ', $kept );
				throw new \PHPUnit\Framework\AssertionFailedError( null === $failure ? $report : $report . '. Before it, the cleanup failed: ' . $failure->getMessage(), 0, $failure );
			}
		}
	}

	/**
	 * Removes the private tables that the exchanges of this class keep for their windows, as
	 * uninstall removes them, while the site's account can still read the dictionary that each
	 * DROP checks: without PROCESS, which the class takes back, uninstall could not, and the
	 * classes after this one would find a site with private generations that none of them made.
	 */
	private static function remove_generations(): void {
		TestSite::idle( 600 );
		for ( $attempt = 0; $attempt < 20; ++$attempt ) {
			$printed = TestSite::php( '$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] ); echo "\n", $container->clean_database_previews( true, microtime( true ) + 20 ) ? "removed" : "more";', [ TestSite::PLUGIN ] );
			if ( 'removed' === TestSite::last_line( $printed ) ) {
				break;
			}
			sleep( 1 );
		}
		$root = self::root();
		self::assertNotNull( $root );
		self::assertSame( [], $root->rows( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '\\_bfr\\_r\\_%'" ), 'No private table of an exchange is left.' );
	}

	/** Removes what the plugins of this test left in the live options: none of it may be in a backup. */
	private static function forget_plugins(): void {
		TestSite::php(
			'foreach ( $arguments as $plugin ) { foreach ( [ "_after_tick", "_shutdown" ] as $suffix ) { delete_option( $plugin . $suffix ); } wp_clear_scheduled_hook( $plugin . "_event" ); }',
			[ str_replace( '-', '_', self::EARLIER ), str_replace( '-', '_', self::RESTORED ) ]
		);
	}

	/** The database server as its administrator, for what only the tables show. */
	private static function root(): ?MysqliConnection {
		return MysqliConnection::connect( MysqliConnection::environment( 'BFR_DB_NAME', 'bfr_site' ) );
	}

	/**
	 * A plugin that behaves as plugins of the site do: after each tick of this plugin it writes an
	 * option and schedules an event of its own, and at the end of every request it writes one more.
	 */
	private static function write_plugin( string $slug ): void {
		$folder = TestSite::root() . '/wp-content/plugins/' . $slug;
		if ( ! is_dir( $folder ) ) {
			mkdir( $folder );
		}
		$option = str_replace( '-', '_', $slug );
		file_put_contents(
			$folder . '/' . $slug . '.php',
			"<?php\n/**\n * Plugin Name: " . $slug . "\n */\n"
			. 'add_action( "backups_for_restic_tick", static function (): void { update_option( "' . $option . '_after_tick", (string) getmypid(), false ); if ( false === wp_next_scheduled( "' . $option . '_event" ) ) { wp_schedule_single_event( time() + 3600, "' . $option . '_event" ); } }, 20 );' . "\n"
			. 'add_action( "shutdown", static function (): void { update_option( "' . $option . '_shutdown", (string) getmypid(), false ); } );' . "\n"
		);
	}

	private static function activate( string $slug ): void {
		TestSite::php(
			'require_once ABSPATH . "wp-admin/includes/plugin.php"; $result = activate_plugin( $arguments[0] ); if ( is_wp_error( $result ) ) { fwrite( STDERR, $result->get_error_message() ); exit( 1 ); }',
			[ $slug . '/' . $slug . '.php' ]
		);
	}

	/** Sets loopback chaining, auto or off. */
	private static function settings( string $chaining ): void {
		[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'advanced.loopback_chaining' => $chaining ] ] );
		self::assertSame( 200, $status, $raw );
	}

	/**
	 * What a plugin of a generation left in an options table: its options and whether its event
	 * is in the cron array there.
	 *
	 * @return array{options:list<string>,event:bool}
	 */
	private static function traces( string $table, string $slug ): array {
		$root   = self::root();
		$option = str_replace( '-', '_', $slug );
		self::assertNotNull( $root );
		$names = array_column( $root->rows( 'SELECT option_name FROM `' . $table . "` WHERE option_name LIKE '" . $option . "\\_%' ORDER BY option_name" ), 'option_name' );
		$cron  = unserialize( (string) ( $root->rows( 'SELECT option_value FROM `' . $table . "` WHERE option_name='cron'" )[0]['option_value'] ?? '' ) );
		$event = false;
		foreach ( is_array( $cron ) ? $cron : [] as $hooks ) {
			$event = $event || ( is_array( $hooks ) && isset( $hooks[ $option . '_event' ] ) );
		}
		return [
			'options' => array_values( array_map( 'strval', $names ) ),
			'event'   => $event,
		];
	}

	/** The private table that holds the options table of the other generation after an exchange. */
	private static function other_options( string $apply ): string {
		$data  = TestSite::job_document( $apply )['data'] ?? [];
		$token = $data['database_owner']['token'] ?? null;
		$names = array_column( $data['exchange_plan']['pairs'] ?? [], 'name' );
		$index = array_search( 'wp_options', $names, true );
		self::assertIsString( $token );
		self::assertIsInt( $index );
		return '_bfr_r_' . $token . '_b' . $index;
	}

	/** Reviews a database apply or undo as the page does and confirms it, returning the job and its control token. */
	private static function confirm( string $route, string $review ): array {
		[ $status, $plan, $raw ] = TestSite::api( 'POST', $review );
		self::assertSame( 200, $status, $raw );
		self::assertTrue( $plan['applicable'] ?? false, $raw );
		[ $status, $started, $raw ] = TestSite::api(
			'POST',
			$route,
			[
				'reviewed'      => true,
				'site_url'      => TestSite::url(),
				'digest'        => $plan['digest'],
				'review_token'  => $plan['review_token'] ?? null,
				'user_password' => TestSite::ADMIN_PASSWORD,
			]
		);
		self::assertSame( 201, $status, $raw );
		self::$confirmed[] = (string) $started['job']['id'];
		return [ (string) $started['job']['id'], (string) ( $started['control_token'] ?? '' ), $plan ];
	}

	/**
	 * Asks for a job as the page does, which also gives it a tick: with the job's control token
	 * as the header that maintenance admits, or without it.
	 *
	 * @return int HTTP status.
	 */
	private static function poll( string $id, ?string $control ): int {
		$handle = curl_init( TestSite::url() . '/?rest_route=/backups-for-restic/v1/jobs/' . $id );
		curl_setopt_array(
			$handle,
			[
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 120,
				CURLOPT_USERPWD        => TestSite::administrator(),
				CURLOPT_HTTPHEADER     => null === $control ? [] : [ 'X-Backups-For-Restic-Control: ' . $control ],
			]
		);
		curl_exec( $handle );
		return (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
	}

	/**
	 * Drives a job with requests to wp-cron.php three seconds apart, as a cron service and the
	 * loopback chain do, leaving the quiet second that the exchange waits for between them.
	 *
	 * @return array<mixed> The job document once the job ended.
	 */
	private static function drive( string $id, int $timeout ): array {
		$deadline = time() + $timeout;
		do {
			TestSite::cron();
			$document = TestSite::job_document( $id );
			if ( in_array( $document['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true ) ) {
				return $document;
			}
			sleep( 3 );
		} while ( time() < $deadline );
		self::fail( 'The job did not end: ' . (string) json_encode( TestSite::job_document( $id ) ) );
	}

	/**
	 * The job as the page's poll gets it, with the job's control token as the cookie of the
	 * browser that confirmed it.
	 *
	 * @return array<mixed> The job's answer.
	 */
	private static function answer( string $id, string $control ): array {
		$handle = curl_init( TestSite::url() . '/?rest_route=/backups-for-restic/v1/jobs/' . $id );
		curl_setopt_array(
			$handle,
			[
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 120,
				CURLOPT_USERPWD        => TestSite::administrator(),
				CURLOPT_COOKIE         => 'bfr_file_control=' . $control,
			]
		);
		$decoded = json_decode( (string) curl_exec( $handle ), true );
		self::assertIsArray( $decoded );
		return is_array( $decoded['job'] ?? null ) ? $decoded['job'] : [];
	}

	/** Messages of a job's log. */
	private static function messages( string $id ): string {
		return TestSite::job_log( $id );
	}

	/** Moves the plugin's heartbeat an hour ahead: only the requests of a test tick the job. */
	private static function heartbeat_away(): void {
		TestSite::php( 'wp_clear_scheduled_hook( "backups_for_restic_heartbeat" ); wp_clear_scheduled_hook( "backups_for_restic_tick" ); wp_schedule_event( time() + 3600, "backups_for_restic_five_minutes", "backups_for_restic_heartbeat" );' );
	}

	/** A session of the site's own account in the site's database, as a request from before maintenance holds one. */
	private static function site_session(): \mysqli {
		[ $host, $port ] = array_pad( explode( ':', MysqliConnection::environment( 'BFR_DB_HOST', '127.0.0.1' ) ), 2, '3306' );
		$session         = new \mysqli( $host, MysqliConnection::environment( 'BFR_DB_USER', 'bfr_site' ), MysqliConnection::environment( 'BFR_DB_PASSWORD', 'bfr-site-test-only' ), MysqliConnection::environment( 'BFR_DB_NAME', 'bfr_site' ), (int) $port );
		self::assertSame( 0, $session->connect_errno );
		return $session;
	}

	/**
	 * Starts this plugin's WP-CLI command without a terminal and without waiting for it, as a
	 * second run of the operator's: WordPress boots it in the maintenance that holds the site.
	 * It finds WP-CLI as TestSite::wp() does; before, it looked only in the fixture's own tools,
	 * and failed to start where the fixture used the checkout's shared WP-CLI.
	 *
	 * @param list<string> $arguments Arguments after the command's name.
	 * @return array{0:resource,1:resource,2:int} Process, its output, its PID.
	 */
	private static function background( array $arguments ): array {
		$command = [ 'php', '-d', 'opcache.jit=disable', '-d', 'memory_limit=512M', TestSite::wp_cli(), '--no-color', '--path=' . TestSite::root(), 'backups-for-restic', ...$arguments ];
		$process = proc_open(
			$command,
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes
		);
		self::assertIsResource( $process );
		fclose( $pipes[0] );
		return [ $process, $pipes[1], (int) proc_get_status( $process )['pid'] ];
	}

	/**
	 * Waits for a process of background() to end.
	 *
	 * @param resource $process Process.
	 * @param resource $output Its output.
	 * @return array{0:int,1:string,2:float} Exit status, what it printed, seconds it ran from now.
	 */
	private static function finish( $process, $output, int $timeout = 120 ): array {
		$start    = microtime( true );
		$deadline = $start + $timeout;
		do {
			$status = proc_get_status( $process );
			if ( ! $status['running'] ) {
				break;
			}
			usleep( 100000 );
		} while ( microtime( true ) < $deadline );
		if ( $status['running'] ) {
			proc_terminate( $process, 9 );
		}
		$printed = (string) stream_get_contents( $output );
		fclose( $output );
		proc_close( $process );
		return [ $status['running'] ? -1 : (int) $status['exitcode'], $printed, microtime( true ) - $start ];
	}

	/**
	 * Brings a test's job and the maintenance for it to an end, as a test that ended early leaves
	 * them, before anything goes through REST, which the maintenance does not admit: the live
	 * marker goes as its expiry would take it, the job is cancelled, and ticks of WP-Cron run its
	 * cleanup, which removes its private marker. It returns only once the job has ended: the next
	 * test would find it active and could not confirm its own. Before, a cancellation that failed
	 * and a job still running at the deadline went unnoticed. Where the test created no job, the
	 * marker is another's and stays; for the test's job, it goes only where it is that job's
	 * (marker_of()). Before, the marker went whoever's it was, also where no job of the test existed.
	 */
	private static function recover( ?string $job ): void {
		if ( null === $job ) {
			return;
		}
		if ( self::marker_of( $job ) ) {
			unlink( TestSite::root() . '/.maintenance' );
		}
		$ended = static fn (): bool => in_array( TestSite::job_document( $job )['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true );
		if ( ! $ended() ) {
			[ $status, , $raw ] = TestSite::api( 'POST', '/jobs/' . $job . '/cancel' );
			// A job that ended in the meantime needs no cancellation.
			self::assertTrue( 200 === $status || $ended(), 'The job could not be cancelled: ' . $raw );
			$deadline = time() + 180;
			while ( ! $ended() && time() < $deadline ) {
				// The heartbeat ticks the active job; a lease that a stopped tick left runs out first.
				TestSite::heartbeat();
				sleep( 2 );
			}
		}
		self::assertTrue( $ended(), 'The job ended: ' . json_encode( TestSite::job_document( $job ) ) );
		self::marker_gone();
	}

	/**
	 * Whether the site's maintenance marker is the given job's: the same file as the job's private
	 * marker, which the live one links (FileMaintenance::enter()).
	 */
	private static function marker_of( string $job ): bool {
		clearstatcache( true );
		$live = @lstat( TestSite::root() . '/.maintenance' );
		$own  = @lstat( TestSite::private_dir() . '/jobs/' . $job . '/maintenance.php' );
		return false !== $live && false !== $own && $live['dev'] === $own['dev'] && $live['ino'] === $own['ino'];
	}

	/**
	 * A visitor's request spawns WP-Cron, as WordPress does on a page load where an event is due
	 * and its lock is free: through the cron_request filter, with a key of WordPress's.
	 */
	private static function spawn(): void {
		self::assertSame( 'true', TestSite::last_line( TestSite::php( 'delete_transient( "doing_cron" ); echo "\n", var_export( spawn_cron(), true );' ) ), 'WordPress spawned WP-Cron.' );
	}

	/**
	 * Waits until an admitted request began the attempt of the job's exchange: it saved the moment,
	 * as every version of the plugin does, while the site is in maintenance.
	 */
	private static function began( string $apply ): void {
		$deadline = microtime( true ) + 60;
		do {
			usleep( 200000 );
			$document = TestSite::job_document( $apply );
		} while ( ! isset( $document['data']['database_swapping_at'] ) && microtime( true ) < $deadline );
		self::assertArrayHasKey( 'database_swapping_at', $document['data'] ?? [], 'The admitted run began the attempt.' );
		self::assertFileExists( TestSite::root() . '/.maintenance' );
	}

	/**
	 * Reads what a process of background() printed until it printed the given text, it ended, or
	 * the time is up.
	 *
	 * @param resource $output Its output.
	 * @return string What it printed so far.
	 */
	private static function read_until( $output, string $text, int $timeout ): string {
		stream_set_blocking( $output, false );
		$read     = '';
		$deadline = microtime( true ) + $timeout;
		while ( ! str_contains( $read, $text ) && ! feof( $output ) && microtime( true ) < $deadline ) {
			$read .= (string) fread( $output, 8192 );
			usleep( 100000 );
		}
		stream_set_blocking( $output, true );
		return $read;
	}

	/**
	 * Ends a process of background() that a test that failed left running or stopped, and reaps it,
	 * so that it holds neither the runner lock nor a session of the site's database.
	 *
	 * @param resource|null $process Process, or null where none is left.
	 */
	private static function reap( $process ): void {
		if ( ! is_resource( $process ) ) {
			return;
		}
		if ( proc_get_status( $process )['running'] ) {
			proc_terminate( $process, 9 );
		}
		proc_close( $process );
	}

	/**
	 * The server's clock of statements now, in picoseconds since it started, as the Performance
	 * Schema counts the start of a statement.
	 */
	private static function timer( MysqliConnection $root ): int {
		return (int) ( $root->rows( 'SELECT TIMER_START AS t FROM performance_schema.events_statements_current WHERE THREAD_ID=PS_CURRENT_THREAD_ID()' )[0]['t'] ?? 0 );
	}

	/**
	 * How often the site's own account listed the sessions of the site's database, as the wait of
	 * an exchange for earlier requests does (SwapCatalog::sessions()), in statements that began
	 * after the given time of the server's clock of statements.
	 */
	private static function listings( MysqliConnection $root, int $after ): int {
		$account = MysqliConnection::environment( 'BFR_DB_USER', 'bfr_site' );
		return (int) ( $root->rows( "SELECT COUNT(*) AS n FROM performance_schema.events_statements_history h JOIN performance_schema.threads t ON t.THREAD_ID=h.THREAD_ID WHERE t.PROCESSLIST_USER='" . $root->mysqli->real_escape_string( $account ) . "' AND h.TIMER_START>" . $after . " AND h.SQL_TEXT LIKE 'SELECT ID FROM performance_schema.processlist WHERE USER=%'" )[0]['n'] ?? 0 );
	}

	/**
	 * Waits, for up to ten seconds, until the given condition holds, looking every ten
	 * milliseconds.
	 *
	 * @param \Closure():bool $condition Condition.
	 */
	private static function waited( \Closure $condition, string $message ): void {
		$deadline = microtime( true ) + 10;
		while ( ! $condition() && microtime( true ) < $deadline ) {
			usleep( 10000 );
		}
		self::assertTrue( $condition(), $message );
	}

	/** Waits until the marker of a test that ended early is gone, and the site answers visitors again. */
	private static function marker_gone(): void {
		$deadline = time() + 150;
		while ( is_file( TestSite::root() . '/.maintenance' ) && time() < $deadline ) {
			sleep( 2 );
		}
	}

	/**
	 * Confirms the apply of the rehearsal on a site whose requests to itself are switched off,
	 * and puts the site into maintenance for its exchange with the plugin's command at a terminal.
	 * The apply's ID reaches the caller as soon as the confirmation started it, so that the
	 * caller's cleanup ends the apply also where the entry fails; before, it came back only at the
	 * end, and a failed entry left the apply at work for the next test.
	 *
	 * @param string      $restore The rehearsal.
	 * @param string|null $apply   Set to the apply's ID once the confirmation started it.
	 * @param-out string  $apply
	 */
	private static function entered_by_terminal( string $restore, ?string &$apply ): void {
		self::settings( 'off' );
		self::heartbeat_away();
		[ $apply ]          = self::confirm( '/restores/' . $restore . '/database/apply', '/restores/' . $restore . '/database/plan' );
		[ $exit, $printed ] = TestSite::wp_terminal( [ 'backups-for-restic', 'tick', '--until-idle' ], '' );
		self::assertSame( 0, $exit, $printed );
		self::assertFileExists( TestSite::root() . '/.maintenance', $printed );
		self::assertSame( 'maintenance', DatabaseChanges::exchange( Job::from_array( TestSite::job_document( $apply ) ) ), $printed );
	}

	/**
	 * A backup made before the earlier site's plugin was activated, and its database rehearsal.
	 *
	 * @return array{snapshot:string,restore:string}
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site(): array {
		TestSite::idle( 600 );
		self::write_plugin( self::EARLIER );
		// A run before may have left them; the backup is of a site without them. An activation that
		// an interrupted run left goes first: the request that clears the traces would load the
		// plugin, which writes its trace again. Before, it stayed.
		TestSite::php( 'require_once ABSPATH . "wp-admin/includes/plugin.php"; deactivate_plugins( $arguments, true );', [ self::EARLIER . '/' . self::EARLIER . '.php' ] );
		self::forget_plugins();
		self::assertSame(
			[
				'options' => [],
				'event'   => false,
			],
			self::traces( 'wp_options', self::EARLIER )
		);
		$backup = TestSite::wait_for( TestSite::start(), 1800 );
		self::assertSame( 'succeeded', $backup['state'], (string) json_encode( $backup['error'] ) );
		TestSite::idle( 600 );
		self::activate( self::EARLIER );
		[ $status, $started, $raw ] = TestSite::api(
			'POST',
			'/jobs',
			[
				'type'             => 'restore',
				'snapshot'         => (string) $backup['result']['snapshot'],
				'paths'            => [ TestSite::private_dir() . '/spool/database' ],
				'database_preview' => true,
			]
		);
		self::assertSame( 201, $status, $raw );
		self::$stagings[] = (string) $started['job']['id'];
		$restore          = TestSite::wait_for( (string) $started['job']['id'], 1800 );
		self::assertSame( 'succeeded', $restore['state'], (string) json_encode( $restore['error'] ) );
		TestSite::idle( 600 );
		return [
			'snapshot' => (string) $backup['result']['snapshot'],
			'restore'  => (string) $restore['id'],
		];
	}

	/**
	 * WP-Cron. The request that puts the site into maintenance holds the earlier site's plugin
	 * and does not run the exchange: that plugin's tick hook and shutdown write into the earlier
	 * generation. A request that WordPress starts in maintenance runs it and loads only this
	 * plugin, so nothing of the earlier plugin reaches the restored generation. Before, the
	 * request that entered maintenance ran the exchange and went on with that plugin.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 * @return array{restore:string,apply:string}
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_an_apply_runs_its_exchange_only_in_a_wp_cron_request_that_loads_this_plugin_alone( array $setup ): array {
		$restore = $setup['restore'];
		$apply   = null;
		$job     = null;
		// The tick that enters maintenance chains the request that runs the exchange. Before, the
		// test took chaining as the site had it, and on a site with it off the apply ended unadmitted.
		self::settings( 'auto' );
		try {
			[ $apply ] = self::confirm( '/restores/' . $restore . '/database/apply', '/restores/' . $restore . '/database/plan' );
			$job       = self::drive( $apply, 1800 );
		} finally {
			// A job that drive() left at work is ended here, as the next test would find it active
			// and the site perhaps in maintenance. Before, it stayed.
			if ( null === $job ) {
				self::recover( $apply );
			}
			self::settings( self::$chaining );
		}
		self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ?? null ) );
		self::assertFileDoesNotExist( TestSite::root() . '/.maintenance' );
		self::assertSame(
			[
				'options' => [],
				'event'   => false,
			],
			self::traces( 'wp_options', self::EARLIER ),
			'Nothing of the earlier site\'s plugin reached the restored generation.'
		);
		$earlier = self::traces( self::other_options( $apply ), self::EARLIER );
		self::assertContains( 'bfr_earlier_site_after_tick', $earlier['options'], 'The plugin ran in the request that entered maintenance, before the exchange.' );
		self::assertTrue( $earlier['event'] );
		$log = self::messages( $apply );
		self::assertStringContainsString( 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.', $log );
		self::assertStringContainsString( '"driver":"loopback"', $log, 'The site requests itself, and the tick chained the request that ran the exchange.' );
		self::assertMatchesRegularExpression( '/The database exchange ran in a request that WordPress started in maintenance\.".*"seconds":[0-9.]+/', $log );
		return [
			'restore' => $restore,
			'apply'   => $apply,
		];
	}

	/**
	 * A tick of the admin page with the job's control token. During maintenance a request of the
	 * page without the token gets the maintenance page, and a WP-CLI command that loads the
	 * site's plugins and ticks does not run the exchange; the page's tick with the token does,
	 * and nothing of the restored site's plugin reaches the earlier generation that comes back.
	 *
	 * @param array{restore:string,apply:string} $applied The apply.
	 */
	#[Depends( 'test_an_apply_runs_its_exchange_only_in_a_wp_cron_request_that_loads_this_plugin_alone' )]
	public function test_an_undo_runs_its_exchange_in_a_tick_of_the_page_with_its_control_token( array $applied ): void {
		self::write_plugin( self::RESTORED );
		self::activate( self::RESTORED );
		// Only the requests of this test tick the undo: no loopback, and no heartbeat that is due.
		self::settings( 'off' );
		TestSite::php( 'wp_clear_scheduled_hook( "backups_for_restic_heartbeat" ); wp_schedule_event( time() + 3600, "backups_for_restic_five_minutes", "backups_for_restic_heartbeat" );' );
		$undo = null;
		try {
			[ $undo, $control, $plan ] = self::confirm( '/database-changes/' . $applied['apply'] . '/undo', '/database-changes/' . $applied['apply'] . '/undo-plan' );
			self::assertFalse( $plan['requests_itself'] ?? null, 'The review says that this site does not request itself.' );
			// The page gets the job's control token, as for a file change, which maintenance admits.
			self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $control );
			$deadline = time() + 300;
			while ( ! isset( TestSite::job_document( $undo )['data']['database_maintenance'] ) && time() < $deadline ) {
				self::assertSame( 200, self::poll( $undo, $control ) );
				sleep( 3 );
			}
			self::assertFileExists( TestSite::root() . '/.maintenance' );
			$waiting = TestSite::job_document( $undo );
			self::assertSame( 'swapping_database', $waiting['step'] );
			self::assertSame( 503, self::poll( $undo, null ), 'Without the token, the page gets the maintenance page.' );
			[ $exit, $printed ] = TestSite::wp( [ 'eval', 'do_action( "backups_for_restic_tick" ); echo isset( $GLOBALS["wp_filter"]["backups_for_restic_tick"]->callbacks[20] ) ? "loaded" : "not loaded";' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertStringEndsWith( 'loaded', $printed );
			self::assertStringNotContainsString( 'not loaded', $printed );
			self::assertSame( 'swapping_database', TestSite::job_document( $undo )['step'], 'A WP-CLI command that holds the site\'s plugins did not run the exchange.' );
			self::assertArrayNotHasKey( 'database_swapping_at', TestSite::job_document( $undo )['data'] );
			$deadline = time() + 300;
			do {
				self::assertContains( self::poll( $undo, $control ), [ 200, 503 ] );
				$document = TestSite::job_document( $undo );
				sleep( 3 );
			} while ( ! in_array( $document['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true ) && time() < $deadline );
			self::assertSame( 'succeeded', $document['state'], (string) json_encode( $document['error'] ?? null ) );
			self::assertFileDoesNotExist( TestSite::root() . '/.maintenance' );
			self::assertStringContainsString( '"driver":"page"', self::messages( $undo ), 'The tick of the page put the site into maintenance.' );
			self::assertSame(
				[
					'options' => [],
					'event'   => false,
				],
				self::traces( 'wp_options', self::RESTORED ),
				'Nothing of the restored site\'s plugin reached the earlier generation.'
			);
		} finally {
			self::recover( $undo );
			self::settings( self::$chaining );
		}
	}

	/**
	 * The plugin's WP-CLI command. A run without a terminal, as a cron job starts it, on a site
	 * that does not request itself leaves the site up: the job waits for the Restores tab or the
	 * command at a terminal. At a terminal the command puts the site into maintenance and says to
	 * run it again; the run that WordPress starts in maintenance runs the exchange. Before, the
	 * first run put the site into maintenance and waited for someone to run the command.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 * @return string The second apply.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_an_undo_runs_its_exchange_in_a_tick_of_the_page_with_its_control_token' )]
	public function test_a_wp_cli_run_at_a_terminal_puts_the_site_into_maintenance_and_the_run_that_follows_exchanges( array $setup ): string {
		self::settings( 'off' );
		$marker = TestSite::root() . '/.maintenance';
		$apply  = null;
		try {
			[ $apply ]          = self::confirm( '/restores/' . $setup['restore'] . '/database/apply', '/restores/' . $setup['restore'] . '/database/plan' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertStringContainsString( 'Waiting for the Restores tab', $printed );
			$waiting = TestSite::job_document( $apply );
			self::assertSame( 'running', $waiting['state'], $printed );
			self::assertSame( 'swapping_database', $waiting['step'] );
			self::assertArrayHasKey( 'database_waiting_since', $waiting['data'] );
			self::assertFileDoesNotExist( $marker, 'A run without a terminal did not take the site into maintenance.' );
			[ $exit, $printed ] = TestSite::wp_terminal( [ 'backups-for-restic', 'tick', '--until-idle' ], '' );
			self::assertSame( 0, $exit, $printed );
			self::assertStringContainsString( 'Run "wp backups-for-restic tick" now', $printed );
			self::assertFileExists( $marker );
			self::assertSame( 'swapping_database', TestSite::job_document( $apply )['step'] );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertStringNotContainsString( 'Run "wp backups-for-restic tick" now', $printed );
			$job = TestSite::job_document( $apply );
			self::assertSame( 'succeeded', $job['state'], $printed );
			self::assertFileDoesNotExist( $marker );
			self::assertStringContainsString( '"driver":"command"', self::messages( $apply ) );
		} finally {
			self::recover( $apply );
			self::settings( self::$chaining );
		}
		self::assertSame(
			[
				'options' => [],
				'event'   => false,
			],
			self::traces( 'wp_options', self::EARLIER )
		);
		return $apply;
	}

	/**
	 * Another copy of this plugin that the list of the generation coming back names stays
	 * inactive, and the review says so: one in another folder, one with a renamed main file, and
	 * one whose folder is not on the site. A plugin with another header stays active. Before,
	 * WordPress loaded both copies, the first in the list for every class.
	 *
	 * @param string $apply The second apply, whose undo brings the earlier list back.
	 */
	#[Depends( 'test_a_wp_cli_run_at_a_terminal_puts_the_site_into_maintenance_and_the_run_that_follows_exchanges' )]
	public function test_an_undo_leaves_other_copies_of_this_plugin_that_the_earlier_list_names_inactive( string $apply ): void {
		$plugins = TestSite::root() . '/wp-content/plugins';
		$copy    = TempDir::create( 'plugin-copy' );
		try {
			// Copies of the installation under test, with whatever its main file and its sources hold
			// now. Before, they came from the repository's last commit, which can differ from it.
			$installed = $plugins . '/' . dirname( TestSite::PLUGIN );
			exec( 'cp -RL ' . escapeshellarg( $installed . '/' . basename( TestSite::PLUGIN ) ) . ' ' . escapeshellarg( $installed . '/src' ) . ' ' . escapeshellarg( $copy ), $output, $status );
			self::assertSame( 0, $status, implode( "\n", $output ) );
			foreach ( [ dirname( self::COPY ), dirname( self::RENAMED ) ] as $folder ) {
				exec( 'cp -R ' . escapeshellarg( $copy ) . ' ' . escapeshellarg( $plugins . '/' . $folder ), $output, $status );
				self::assertSame( 0, $status );
			}
			rename( $plugins . '/' . dirname( self::RENAMED ) . '/backups-for-restic.php', $plugins . '/' . self::RENAMED );
		} finally {
			TempDir::remove( $copy );
		}
		// The earlier generation's list, as after a move of this plugin whose earlier folders stayed.
		$root    = self::root();
		$earlier = self::other_options( $apply );
		$own     = TestSite::PLUGIN;
		$hello   = 'hello.php';
		$listed  = [ self::COPY, self::RENAMED, self::GONE, $hello, $own, self::EARLIER . '/' . self::EARLIER . '.php' ];
		self::assertNotNull( $root );
		$root->execute( 'UPDATE `' . $earlier . '` SET option_value=0x' . bin2hex( serialize( $listed ) ) . " WHERE option_name='active_plugins'" );
		[ $status, $plan, $raw ] = TestSite::api( 'POST', '/database-changes/' . $apply . '/undo-plan' );
		self::assertSame( 200, $status, $raw );
		self::assertSame(
			[
				[
					'plugin' => self::COPY,
					'file'   => true,
				],
				[
					'plugin' => self::RENAMED,
					'file'   => true,
				],
				[
					'plugin' => self::GONE,
					'file'   => false,
				],
			],
			$plan['plugins']['copies']['entries'] ?? null,
			$raw
		);
		self::assertContains( $hello, array_column( $plan['plugins']['activated']['entries'], 'plugin' ) );
		$active_before = 'yes' === TestSite::last_line( TestSite::php( 'require_once ABSPATH . "wp-admin/includes/plugin.php"; echo "\n", is_plugin_active( "hello.php" ) ? "yes" : "no";' ) );
		$undo          = null;
		$job           = null;
		// As for the apply: the entry's chained request runs the exchange.
		self::settings( 'auto' );
		try {
			[ $undo ] = self::confirm( '/database-changes/' . $apply . '/undo', '/database-changes/' . $apply . '/undo-plan' );
			$job      = self::drive( $undo, 1800 );
			self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ?? null ) );
			$active = unserialize( (string) $root->rows( "SELECT option_value FROM wp_options WHERE option_name='active_plugins'" )[0]['option_value'] );
			self::assertSame( [ $hello, $own, self::EARLIER . '/' . self::EARLIER . '.php' ], $active );
			// The next request loads one copy: this one, with each of its hooks once.
			$printed          = TestSite::php( 'global $wp_filter; echo "\n", json_encode( [ ( new ReflectionClass( "BackupsForRestic\\\\Plugin" ) )->getFileName(), count( $wp_filter["backups_for_restic_tick"]->callbacks[10] ?? [] ) ] );' );
			[ $file, $ticks ] = json_decode( TestSite::last_line( $printed ), true, flags: JSON_THROW_ON_ERROR );
			self::assertSame( realpath( $plugins . '/backups-for-restic/src/Plugin.php' ), realpath( (string) $file ), 'The running copy gives the classes.' );
			self::assertSame( 1, $ticks );
		} finally {
			// A job that drive() left at work is ended first: the fixture below needs WordPress,
			// which its maintenance would answer with 503. Before, it stayed.
			if ( null === $job ) {
				self::recover( $undo );
			}
			// The undo brought back a list that names it; the classes after this one find it as it was.
			if ( ! $active_before ) {
				TestSite::php( 'require_once ABSPATH . "wp-admin/includes/plugin.php"; deactivate_plugins( "hello.php", true );' );
			}
			self::settings( self::$chaining );
		}
	}

	/**
	 * A cron service alone, on a site that does not request itself, with the page closed: no
	 * request that can run the exchange comes, so the site is never in maintenance for it. The job
	 * waits, says what for, and ends after its bound before it changed a table. Before, the cron
	 * service's request put the site into maintenance for two minutes, and the job failed.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_an_undo_leaves_other_copies_of_this_plugin_that_the_earlier_list_names_inactive' )]
	public function test_a_cron_service_alone_never_takes_the_site_into_maintenance_for_an_exchange( array $setup ): void {
		self::settings( 'off' );
		$marker = TestSite::root() . '/.maintenance';
		$apply  = null;
		try {
			[ $apply ] = self::confirm( '/restores/' . $setup['restore'] . '/database/apply', '/restores/' . $setup['restore'] . '/database/plan' );
			$deadline  = time() + 900;
			do {
				// The cron service's request, which runs the plugin's heartbeat.
				TestSite::heartbeat();
				self::assertFileDoesNotExist( $marker );
				$document = TestSite::job_document( $apply );
			} while ( ! isset( $document['data']['database_waiting_since'] ) && in_array( $document['state'] ?? 'queued', [ 'queued', 'running' ], true ) && time() < $deadline );
			self::assertSame( 'running', $document['state'], (string) json_encode( $document['error'] ?? null ) );
			self::assertSame( 'swapping_database', $document['step'] );
			self::assertStringContainsString( 'The database exchange waits for the Restores tab', self::messages( $apply ) );
			[ $status, $listed, $raw ] = TestSite::api( 'GET', '/jobs/' . $apply );
			self::assertSame( 200, $status, $raw );
			self::assertSame( 'waiting', $listed['job']['exchange'] ?? null, $raw );
			self::assertStringStartsWith( 'Waiting for the Restores tab', (string) ( $listed['job']['step_label'] ?? '' ) );
			self::assertFalse( $listed['job']['requests_itself'] ?? null );
			self::assertFileDoesNotExist( $marker );
			// The wait ends.
			TestSite::php( '$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] ); $jobs = $container->jobs(); $job = $jobs->get( $arguments[1] ); $job->data["database_waiting_since"] = time() - BackupsForRestic\Jobs\Apply\DatabaseChanges::WAIT; $jobs->save( $job );', [ TestSite::PLUGIN, $apply ] );
			do {
				TestSite::heartbeat();
				self::assertFileDoesNotExist( $marker );
				$document = TestSite::job_document( $apply );
			} while ( in_array( $document['state'] ?? 'queued', [ 'queued', 'running' ], true ) && time() < $deadline );
		} finally {
			self::recover( $apply );
			self::settings( self::$chaining );
		}
		self::assertSame( 'failed', $document['state'] );
		self::assertSame( 'database_exchange_unadmitted', $document['error']['code'] ?? null );
		self::assertStringNotContainsString( 'The site is in maintenance', self::messages( $apply ) );
	}

	/**
	 * A tab without the job's control token, on a site that requests itself: another browser's
	 * Restores tab, a second administrator, or an API client without the header. Its tick takes
	 * the site into maintenance for the exchange, and the entry sends the request that runs it:
	 * the one request that the site sent to itself while it was in maintenance. Before, the tick
	 * of the job's route sent none, and the site stayed in maintenance for a minute before the
	 * job ended.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_a_cron_service_alone_never_takes_the_site_into_maintenance_for_an_exchange' )]
	public function test_a_tab_without_the_jobs_token_on_a_site_that_requests_itself_gets_the_exchange_within_seconds( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		TestSite::record_background_loopback( true );
		$apply = null;
		try {
			// The request that the confirmation sends finds the runner busy, as where a tick of a
			// tab holds it in that moment, and ends: the tab's polls drive the job from then on.
			self::confirmed_with_the_runner_held( $setup['restore'], $apply );
			$deadline = time() + 600;
			do {
				// The page's poll; during maintenance it gets the maintenance page.
				$status = self::poll( $apply, null );
				self::assertContains( $status, [ 200, 503 ] );
				$document = TestSite::job_document( $apply );
				sleep( 2 );
			} while ( ! in_array( $document['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true ) && time() < $deadline );
			$sent = TestSite::background_loopback();
		} finally {
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
		self::assertSame( 'succeeded', $document['state'], (string) json_encode( $document['error'] ?? null ) );
		$log = self::messages( $apply );
		self::assertStringContainsString( '"driver":"loopback","chained":true', $log );
		self::assertSame( 1, preg_match( '/The database exchange ran in a request that WordPress started in maintenance\.".*"seconds":([0-9.]+)/', $log, $ran ), $log );
		self::assertLessThan( 10.0, (float) $ran[1], 'The site was in maintenance for seconds, not a minute.' );
		self::assertCount( 1, array_filter( $sent, static fn ( array $request ): bool => in_array( $request[1], [ 'sent', 'dropped' ], true ) && 'maintenance' === $request[2] ), 'One request to itself while the site was in maintenance: the one that the entry sent. ' . json_encode( $sent ) );
	}

	/**
	 * A request that the maintenance admitted, which finds another tick holding the runner for
	 * longer than five seconds, as the tick that entered maintenance does until it ends, or work
	 * after a tick under the runner lock, waits for it as long as the marker holds the site, and
	 * runs the exchange within seconds of its end. The test holds the lock until the run says that
	 * it waits, and six seconds longer. Before, the run asked for five seconds, ended with busy,
	 * and nothing else came.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_a_tab_without_the_jobs_token_on_a_site_that_requests_itself_gets_the_exchange_within_seconds' )]
	public function test_a_request_that_the_maintenance_admitted_waits_for_a_tick_that_holds_the_runner( array $setup ): void {
		$apply   = null;
		$process = null;
		try {
			self::entered_by_terminal( $setup['restore'], $apply );
			$lock = fopen( TestSite::private_dir() . '/runner.lock', 'c' );
			self::assertIsResource( $lock );
			self::assertTrue( flock( $lock, LOCK_EX ) );
			try {
				[ $process, $output ] = self::background( [ 'tick' ] );
				$said                 = self::read_until( $output, 'Another tick holds the runner.', 30 );
				sleep( 6 );
			} finally {
				flock( $lock, LOCK_UN );
				fclose( $lock );
			}
			[ $exit, $printed, $seconds ] = self::finish( $process, $output );
			$process                      = null;
			$printed                      = $said . $printed;
			self::assertSame( 0, $exit, $printed );
			self::assertStringNotContainsString( 'busy', $printed );
			self::assertStringContainsString( 'Another tick holds the runner.', $said, 'The run said that it waits before the lock was released.' );
			self::assertLessThan( 15.0, $seconds, 'The exchange ran within seconds of the release.' );
			$document = TestSite::job_document( $apply );
			self::assertStringContainsString( 'The database exchange ran in a request that WordPress started in maintenance.', self::messages( $apply ), $printed . json_encode( $document ) );
			if ( 'running' === $document['state'] ) {
				[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
				$document           = TestSite::job_document( $apply );
			}
			self::assertSame( 'succeeded', $document['state'], $printed );
		} finally {
			self::reap( $process );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
	}

	/**
	 * A request that the maintenance admitted, which waits for the runner, ends as soon as the
	 * marker is gone, as at the end of the window: no attempt could begin any more.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_a_request_that_the_maintenance_admitted_waits_for_a_tick_that_holds_the_runner' )]
	public function test_a_request_that_waits_for_the_runner_ends_once_the_maintenance_is_gone( array $setup ): void {
		$apply   = null;
		$process = null;
		try {
			self::entered_by_terminal( $setup['restore'], $apply );
			$lock = fopen( TestSite::private_dir() . '/runner.lock', 'c' );
			self::assertIsResource( $lock );
			self::assertTrue( flock( $lock, LOCK_EX ) );
			try {
				[ $process, $output ]         = self::background( [ 'tick' ] );
				$said                         = self::read_until( $output, 'Another tick holds the runner.', 30 );
				$gone                         = unlink( TestSite::root() . '/.maintenance' );
				[ $exit, $printed, $seconds ] = self::finish( $process, $output, 30 );
				$process                      = null;
			} finally {
				flock( $lock, LOCK_UN );
				fclose( $lock );
			}
			self::assertStringContainsString( 'Another tick holds the runner.', $said );
			self::assertTrue( $gone );
			self::assertSame( 0, $exit, $said . $printed );
			self::assertLessThan( 3.0, $seconds, 'The run ended once the marker was gone. ' . $said . $printed );
			self::assertStringContainsString( 'busy', $printed );
		} finally {
			self::reap( $process );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
	}

	/**
	 * Two runs of the command that WordPress started in the maintenance: the second finds the
	 * attempt of the first, which waits for a request from before maintenance, and ends at once,
	 * so that its connection does not keep that wait going. Before, it waited for the runner
	 * until the job ended, and the first gave up its attempt when its wait ended.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_a_request_that_waits_for_the_runner_ends_once_the_maintenance_is_gone' )]
	public function test_a_second_run_that_the_maintenance_admitted_ends_at_once_while_the_first_runs_the_attempt( array $setup ): void {
		$apply  = null;
		$first  = null;
		$second = null;
		try {
			self::entered_by_terminal( $setup['restore'], $apply );
			$session = self::site_session();
			try {
				[ $first, $first_output ] = self::background( [ 'tick', '--until-idle' ] );
				self::began( $apply );
				[ $second, $output ]          = self::background( [ 'tick', '--until-idle' ] );
				[ $exit, $printed, $seconds ] = self::finish( $second, $output, 30 );
				$second                       = null;
			} finally {
				$session->close();
			}
			self::assertSame( 0, $exit, $printed );
			self::assertLessThan( 5.0, $seconds, 'The second run ended at once. ' . $printed );
			self::assertStringContainsString( 'The database exchange runs in another request that WordPress started in maintenance.', $printed );
			[ $exit, $printed ] = self::finish( $first, $first_output );
			$first              = null;
			self::assertSame( 0, $exit, $printed );
			$document = TestSite::job_document( $apply );
			self::assertSame( 'succeeded', $document['state'], $printed );
			self::assertSame( 0, $document['consecutive_failures'] ?? null, 'The attempt did not fail.' );
		} finally {
			self::reap( $second );
			self::reap( $first );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
	}

	/**
	 * The command that WordPress started in the maintenance, held up (SIGSTOP) for 75 seconds
	 * within the quiet second of its wait, as a host that suspends a process would: the marker
	 * lapses meanwhile, and the site answers visitors with every plugin. When the process goes on,
	 * its attempt ends without a renewal and without the exchange, and the job tries again after
	 * its back-off. Before, the exchange ran as soon as the process went on. The test site holds the
	 * process right after the first listing of the sessions that finds none, until the test has
	 * stopped it (TestSite::hold_after_quiet_listing(), at most 120 seconds); before, the test
	 * stopped it once the statement history showed that listing, and a test process held up
	 * between that look and the stop let the process end its quiet second and exchange.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_a_second_run_that_the_maintenance_admitted_ends_at_once_while_the_first_runs_the_attempt' )]
	public function test_a_request_held_up_beyond_the_maintenance_does_not_exchange_and_the_job_tries_again( array $setup ): void {
		$apply   = null;
		$process = null;
		try {
			self::entered_by_terminal( $setup['restore'], $apply );
			$root    = self::root();
			$session = self::site_session();
			$id      = (int) $session->thread_id;
			TestSite::hold_after_quiet_listing( true );
			[ $process, $output, $pid ] = self::background( [ 'tick', '--until-idle' ] );
			self::began( $apply );
			self::assertNotNull( $root );
			// The process waits for the request from before maintenance that this session stands for:
			// it lists the sessions of the site's account every 200 milliseconds.
			$from = self::timer( $root );
			self::waited( static fn (): bool => self::listings( $root, $from ) > 0, 'The process listed the sessions while it waited.' );
			// The session ends. The first listing after the server let it go finds none, and the
			// quiet second begins there: the test site holds the process right after that listing,
			// and the test stops it while it is held. Before, the test stopped it 450 milliseconds
			// after the end of the session, whatever the process had done by then, and then once the
			// statement history showed that listing, with nothing holding the process in between.
			$session->close();
			self::waited( static fn (): bool => [] === $root->rows( 'SELECT THREAD_ID FROM performance_schema.threads WHERE PROCESSLIST_ID=' . $id ), 'The server let the session go.' );
			self::waited( static fn (): bool => [] !== TestSite::quiet_listing_holds(), 'The test site held the process after its first listing that found no other session.' );
			self::assertSame( [ 'held', $pid ], array_slice( TestSite::quiet_listing_holds()[0], 1 ), 'The process that the test site holds is the command.' );
			self::assertTrue( posix_kill( $pid, SIGSTOP ) );
			$stopped = microtime( true );
			// The process goes on from the hold as soon as it runs again.
			TestSite::hold_after_quiet_listing( false );
			$up = null;
			do {
				[ $status ] = TestSite::visit( TestSite::url() . '/' );
				if ( 200 === $status && null === $up ) {
					$up = microtime( true ) - $stopped;
				}
				sleep( 1 );
			} while ( microtime( true ) < $stopped + 75 );
			self::assertNotNull( $up, 'The marker lapsed while the process was held up, and visitors got the site.' );
			self::assertTrue( posix_kill( $pid, SIGCONT ) );
			[ $exit, $printed ] = self::finish( $process, $output, 180 );
			$process            = null;
			self::assertSame( 0, $exit, $printed );
			// It was held until it was stopped, and went on only after it ran again.
			$holds = TestSite::quiet_listing_holds();
			self::assertSame( [ 'held', 'released' ], array_column( $holds, 1 ), (string) json_encode( $holds ) );
			self::assertGreaterThan( $stopped + 75, $holds[1][0], 'The process went on from the hold only after the test let it run again.' );
			$document = TestSite::job_document( $apply );
			$log      = self::messages( $apply );
			self::assertStringNotContainsString( 'The database exchange ran in a request that WordPress started in maintenance.', $log, 'The exchange did not run after the lapse.' );
			self::assertStringContainsString( '"code":"database_exchange_lapsed"', $log );
			self::assertSame( 'running', $document['state'], $printed );
			self::assertSame( 'swapping_database', $document['step'] );
			self::assertSame( 1, $document['data']['database_exchange_failures'] ?? null );
			self::assertFileDoesNotExist( TestSite::root() . '/.maintenance' );
			// After its back-off the job enters maintenance again, and the exchange runs.
			$deadline = time() + 180;
			while ( (int) ( TestSite::job_document( $apply )['not_before'] ?? 0 ) > time() && time() < $deadline ) {
				sleep( 2 );
			}
			[ $exit, $printed ] = TestSite::wp_terminal( [ 'backups-for-restic', 'tick', '--until-idle' ], '' );
			self::assertSame( 0, $exit, $printed );
			self::assertFileExists( TestSite::root() . '/.maintenance', $printed );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertSame( 'succeeded', TestSite::job_document( $apply )['state'], $printed );
		} finally {
			TestSite::hold_after_quiet_listing( false );
			// A worker that an assertion left stopped holds the runner lock and a session of the site.
			self::reap( $process );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
	}

	/**
	 * A host that answers the site's request to itself that waits for the answer, the probe's, and
	 * drops one that does not, the chain's. No request that the site sent to itself arrives during
	 * the job, so no tick counts on one: the tick of a tab without the job's token that reaches the
	 * exchange leaves the site up, and the job waits for the tab that confirmed it or the command.
	 * Where it ends without either, that is remembered: the next review says that the site does not
	 * request itself, and the tab with the token runs the next attempt. Before, the probe's answer
	 * stood for a day, and each attempt of that day kept the site in maintenance for a minute for
	 * a request that never came.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_a_request_held_up_beyond_the_maintenance_does_not_exchange_and_the_job_tries_again' )]
	public function test_a_host_that_drops_the_sites_requests_to_itself_that_do_not_wait_never_takes_the_site_into_maintenance_for_them( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$marker = TestSite::root() . '/.maintenance';
		TestSite::record_background_loopback( true );
		TestSite::drop_background_loopback( true );
		$apply = null;
		$next  = null;
		try {
			self::assertSame( 'true', TestSite::last_line( TestSite::php( 'echo "\n", var_export( BackupsForRestic\WordPress\Cron::loopback_works( true ), true );' ) ), 'The probe finds that the site answers its own requests.' );
			// The last request that the site sent to itself for the job before, which arrived early in
			// the second in which this job is confirmed, says nothing of this one's. Before, the
			// decision compared it with the job's creation in whole seconds and counted it. The test
			// shows that only where the arrival and the confirmation fall into one second, the arrival
			// first: where the fixture's requests took it past the second, the job is cancelled and the
			// fixture made again, at most three times. Before, it asserted of whatever it got.
			for ( $made = 1; ; ++$made ) {
				time_sleep_until( floor( microtime( true ) ) + 1.02 );
				TestSite::php( '$key = sprintf( "%.22F", microtime( true ) - 5 ); set_transient( BackupsForRestic\\Jobs\\SelfRequests::SENT, $key, DAY_IN_SECONDS ); set_transient( BackupsForRestic\\Jobs\\SelfRequests::ARRIVED, sprintf( "%.6F", microtime( true ) ) . " " . $key, DAY_IN_SECONDS );' );
				[ $apply ] = self::confirm( '/restores/' . $setup['restore'] . '/database/apply', '/restores/' . $setup['restore'] . '/database/plan' );
				$arrived   = (float) explode( ' ', (string) self::record()['arrived'] )[0];
				$confirmed = (float) ( TestSite::job_document( $apply )['data']['database_since'] ?? 0 );
				if ( ( floor( $arrived ) === floor( $confirmed ) && $arrived < $confirmed ) || $made >= 3 ) {
					break;
				}
				self::recover( $apply );
			}
			self::assertSame( floor( $arrived ), floor( $confirmed ), 'The arrival and the confirmation fall into one second, in ' . $made . ' fixtures.' );
			self::assertLessThan( $confirmed, $arrived, 'The arrival came first.' );
			$deadline = time() + 600;
			do {
				// Another browser's tab, without the job's token.
				self::assertSame( 200, self::poll( $apply, null ) );
				self::assertFileDoesNotExist( $marker, 'The site was never in maintenance for a request that did not come.' );
				$document = TestSite::job_document( $apply );
				sleep( 2 );
			} while ( ! isset( $document['data']['database_waiting_since'] ) && in_array( $document['state'] ?? 'queued', [ 'queued', 'running' ], true ) && time() < $deadline );
			self::assertSame( 'swapping_database', $document['step'], (string) json_encode( $document['error'] ?? null ) );
			[ $status, $listed, $raw ] = TestSite::api( 'GET', '/jobs/' . $apply );
			self::assertSame( 200, $status, $raw );
			self::assertSame( 'waiting', $listed['job']['exchange'] ?? null, $raw );
			self::assertArrayHasKey( 'requests_itself', $listed['job'], $raw );
			self::assertNull( $listed['job']['requests_itself'], 'No request that the site sent to itself arrived during the job.' );
			self::assertFalse( $listed['job']['control'] ?? null, 'This request has no token of the job, and its tab says nothing of keeping it open.' );
			// Another job is refused with what is running and what it waits for, also in the command.
			[ $status, , $raw ] = TestSite::api( 'POST', '/jobs', [ 'type' => 'backup' ] );
			self::assertSame( 409, $status, $raw );
			self::assertStringContainsString( 'which waits for the request that runs its exchange of the live database tables', $raw );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'backup' ] );
			self::assertNotSame( 0, $exit, $printed );
			self::assertStringContainsString( 'which waits for the request that runs its exchange of the live database tables', $printed );
			// The wait ends without a request that could run the exchange.
			TestSite::php( '$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] ); $jobs = $container->jobs(); $job = $jobs->get( $arguments[1] ); $job->data["database_waiting_since"] = time() - BackupsForRestic\Jobs\Apply\DatabaseChanges::WAIT; $jobs->save( $job );', [ TestSite::PLUGIN, $apply ] );
			do {
				sleep( 2 );
				self::assertSame( 200, self::poll( $apply, null ) );
				$document = TestSite::job_document( $apply );
			} while ( in_array( $document['state'] ?? 'queued', [ 'queued', 'running' ], true ) && time() < $deadline );
			self::assertSame( 'database_exchange_unadmitted', $document['error']['code'] ?? null );
			self::assertStringNotContainsString( 'The site is in maintenance', self::messages( $apply ) );
			// A request of the plugin's that the host dropped, not just any line of the record: before,
			// one that only held sent requests passed as well.
			$requests = TestSite::background_loopback();
			self::assertNotSame( [], array_filter( $requests, static fn ( array $request ): bool => 'dropped' === $request[1] && 'plugin' === $request[3] ), 'The host dropped the requests that the site sent to itself. ' . json_encode( $requests ) );
			// The next review says so, and the tab that confirms the next attempt runs it.
			[ $next, $control, $plan ] = self::confirm( '/restores/' . $setup['restore'] . '/database/apply', '/restores/' . $setup['restore'] . '/database/plan' );
			self::assertFalse( $plan['requests_itself'] ?? null, 'The review says that the site does not request itself.' );
			$answer = self::answer( $next, $control );
			self::assertTrue( $answer['control'] ?? null, 'The tab that confirmed it carries the token, and says to keep it open.' );
			self::assertFalse( $answer['requests_itself'] ?? null );
			$deadline = time() + 600;
			do {
				self::assertContains( self::poll( $next, $control ), [ 200, 503 ] );
				$document = TestSite::job_document( $next );
				sleep( 1 );
			} while ( ! in_array( $document['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true ) && time() < $deadline );
			self::assertSame( 'succeeded', $document['state'], (string) json_encode( $document['error'] ?? null ) );
			self::assertStringContainsString( '"driver":"page","chained":false', self::messages( $next ) );
		} finally {
			TestSite::drop_background_loopback( false );
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::recover( $next );
			self::settings( self::$chaining );
			// The next request that the site sends to itself would show it again; the classes after
			// this one find the site as it was.
			TestSite::php( 'delete_transient( "backups_for_restic_unchained" );' );
		}
	}

	/**
	 * A site whose own requests reach wp-cron.php only by the route that a cron_request filter
	 * gives WordPress's spawn: the credentials of HTTP authentication that such a filter adds, an
	 * address of the server that the host lets the site reach, or a longer timeout. A filter of the
	 * test site marks that route, and the requests to wp-cron.php without the mark are dropped on
	 * their way. The plugin's requests take that route too: they arrive, a tab without the job's
	 * token takes the site into maintenance, the request that the entry sent runs the exchange, and
	 * visitors get the site again within seconds. Before, the plugin's requests did not go through
	 * the filter and never arrived, WordPress's spawn did and counted for them, and a tick entered
	 * maintenance for a request that never came: visitors got 503 for a minute, and the job failed.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_a_host_that_drops_the_sites_requests_to_itself_that_do_not_wait_never_takes_the_site_into_maintenance_for_them' )]
	public function test_a_site_whose_requests_to_itself_arrive_only_by_the_route_of_wordpress_spawn_gets_the_exchange_within_seconds( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		TestSite::record_background_loopback( true );
		TestSite::spawn_route_only( true );
		$apply = null;
		$down  = 0;
		try {
			[ $apply ] = self::confirm( '/restores/' . $setup['restore'] . '/database/apply', '/restores/' . $setup['restore'] . '/database/plan' );
			$deadline  = time() + 600;
			do {
				// Another browser's tab, without the job's token, and a visitor.
				self::assertContains( self::poll( $apply, null ), [ 200, 503 ] );
				[ $status ] = TestSite::visit( TestSite::url() . '/' );
				$down      += 503 === $status ? 1 : 0;
				$document   = TestSite::job_document( $apply );
				sleep( 1 );
			} while ( ! in_array( $document['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true ) && time() < $deadline );
			$requests = TestSite::background_loopback();
		} finally {
			TestSite::spawn_route_only( false );
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
		self::assertSame( 'succeeded', $document['state'], (string) json_encode( $document['error'] ?? null ) . json_encode( $requests ) );
		$log = self::messages( $apply );
		self::assertStringContainsString( '"driver":"loopback","chained":true', $log );
		self::assertSame( 1, preg_match( '/The database exchange ran in a request that WordPress started in maintenance\.".*"seconds":([0-9.]+)/', $log, $ran ), $log );
		self::assertLessThan( 10.0, (float) $ran[1], 'The site was in maintenance for seconds, not a minute.' );
		self::assertLessThan( 10, $down, 'Visitors got the maintenance page for seconds.' );
		self::assertSame( [], array_values( array_filter( $requests, static fn ( array $request ): bool => 'dropped' === $request[1] && 'plugin' === $request[3] ) ), 'The plugin\'s requests took the route of the spawn. ' . json_encode( $requests ) );
		self::assertNotSame( [], array_filter( $requests, static fn ( array $request ): bool => 'arrived' === $request[1] && 'maintenance' === $request[2] && 'plugin' === $request[3] ), 'The request that the entry sent arrived in the maintenance. ' . json_encode( $requests ) );
	}

	/**
	 * The same site, where the plugin's requests are dropped on their way all the same, as by a host
	 * that lets WordPress's spawn through and not them. The spawn arrives and runs the job's tick,
	 * but shows nothing of the plugin's requests: no tick counts on one, the site never enters
	 * maintenance for it, and the job waits for the tab that confirmed it or the command. Where the
	 * wait ends without either, the request that went missing is recorded although the spawn
	 * arrived, and the next review says that the site does not request itself. Before, the spawn
	 * counted for the plugin's requests: its tick entered maintenance for a request that never
	 * came, and nothing recorded that it did not.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_a_site_whose_requests_to_itself_arrive_only_by_the_route_of_wordpress_spawn_gets_the_exchange_within_seconds' )]
	public function test_wordpress_spawn_that_arrives_where_the_plugins_request_does_not_never_takes_the_site_into_maintenance( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$marker = TestSite::root() . '/.maintenance';
		TestSite::record_background_loopback( true );
		TestSite::spawn_route_only( true );
		TestSite::drop_plugin_loopback( true );
		$apply = null;
		try {
			[ $apply ] = self::confirm( '/restores/' . $setup['restore'] . '/database/apply', '/restores/' . $setup['restore'] . '/database/plan' );
			$deadline  = time() + 600;
			do {
				// Another browser's tab, without the job's token.
				self::assertSame( 200, self::poll( $apply, null ) );
				self::assertFileDoesNotExist( $marker, 'The site was never in maintenance for a request that did not come.' );
				$document = TestSite::job_document( $apply );
				sleep( 2 );
			} while ( ! isset( $document['data']['database_waiting_since'] ) && in_array( $document['state'] ?? 'queued', [ 'queued', 'running' ], true ) && time() < $deadline );
			self::assertSame( 'swapping_database', $document['step'], (string) json_encode( $document['error'] ?? null ) );
			// A visitor's request spawns WP-Cron; the spawn arrives and runs the job's tick.
			$ticks = (int) ( $document['ticks'] ?? 0 );
			self::spawn();
			$deadline = time() + 60;
			while ( (int) ( TestSite::job_document( $apply )['ticks'] ?? 0 ) <= $ticks && time() < $deadline ) {
				usleep( 200000 );
			}
			self::assertGreaterThan( $ticks, (int) ( TestSite::job_document( $apply )['ticks'] ?? 0 ), 'The spawned request ticked the job.' );
			self::assertFileDoesNotExist( $marker, 'The spawn did not take the site into maintenance.' );
			[ $status, $listed, $raw ] = TestSite::api( 'GET', '/jobs/' . $apply );
			self::assertSame( 200, $status, $raw );
			self::assertSame( 'waiting', $listed['job']['exchange'] ?? null, $raw );
			self::assertArrayHasKey( 'requests_itself', $listed['job'], $raw );
			self::assertNull( $listed['job']['requests_itself'], 'No request that the plugin sent arrived during the job.' );
			// The wait ends without a request that could run the exchange.
			TestSite::php( '$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] ); $jobs = $container->jobs(); $job = $jobs->get( $arguments[1] ); $job->data["database_waiting_since"] = time() - BackupsForRestic\Jobs\Apply\DatabaseChanges::WAIT; $jobs->save( $job );', [ TestSite::PLUGIN, $apply ] );
			do {
				sleep( 2 );
				self::assertSame( 200, self::poll( $apply, null ) );
				$document = TestSite::job_document( $apply );
			} while ( in_array( $document['state'] ?? 'queued', [ 'queued', 'running' ], true ) && time() < $deadline + 120 );
			self::assertSame( 'database_exchange_unadmitted', $document['error']['code'] ?? null );
			[ $status, $plan, $raw ] = TestSite::api( 'POST', '/restores/' . $setup['restore'] . '/database/plan' );
			self::assertSame( 200, $status, $raw );
			self::assertFalse( $plan['requests_itself'] ?? null, 'The next review says that the site does not request itself, although the spawn arrived.' );
			$requests = TestSite::background_loopback();
		} finally {
			TestSite::drop_plugin_loopback( false );
			TestSite::spawn_route_only( false );
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::settings( self::$chaining );
			// The next request that the site sends to itself would show it again; the classes after
			// this one find the site as it was.
			TestSite::php( 'delete_transient( "backups_for_restic_unchained" );' );
		}
		self::assertStringNotContainsString( 'The site is in maintenance', self::messages( $apply ) );
		self::assertNotSame( [], array_filter( $requests, static fn ( array $request ): bool => 'arrived' === $request[1] && 'other' === $request[3] ), 'WordPress\'s spawn arrived. ' . json_encode( $requests ) );
		self::assertSame( [], array_values( array_filter( $requests, static fn ( array $request ): bool => 'arrived' === $request[1] && 'plugin' === $request[3] ) ), 'None of the plugin\'s requests arrived. ' . json_encode( $requests ) );
	}

	/**
	 * Confirms the apply of the rehearsal while a tick holds the runner, as a tab's tick does in that
	 * moment: the request that the confirmation sends to the site itself arrives, which shows that
	 * the site requests itself, and ends; from then on the polls of a tab without the job's token
	 * drive the job, and no request that the plugin sends comes before the entry's. The runner stays
	 * held until that request has ended (ended_while_held()). Before, it was held for three seconds,
	 * whether the request had come by then or not. The apply's ID reaches the caller as soon as the
	 * confirmation started it, so that the caller's cleanup ends the apply also where the wait for
	 * that request fails; before, it came back only at the end, and such a failure left the apply
	 * at work for the next test.
	 *
	 * @param string      $restore The rehearsal.
	 * @param string|null $apply   Set to the apply's ID once the confirmation started it.
	 * @param-out string  $apply
	 */
	private static function confirmed_with_the_runner_held( string $restore, ?string &$apply ): void {
		$recording = is_file( TestSite::root() . '/wp-content/bfr-loopback-log' );
		if ( ! $recording ) {
			TestSite::record_background_loopback( true );
		}
		$lock = fopen( TestSite::private_dir() . '/runner.lock', 'c' );
		self::assertIsResource( $lock );
		self::assertTrue( flock( $lock, LOCK_EX ) );
		try {
			[ $apply ] = self::confirm( '/restores/' . $restore . '/database/apply', '/restores/' . $restore . '/database/plan' );
			self::ended_while_held( (string) self::record()['sent'] );
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
			if ( ! $recording ) {
				TestSite::record_background_loopback( false );
			}
		}
	}

	/**
	 * Waits, for up to the window of a maintenance and a margin, until the request to wp-cron.php
	 * with the given key, which the plugin sent to the site itself, has ended, while the test holds
	 * the runner: its arrival is noted when its tick begins, right before it asks for the runner,
	 * so the runner is released only once it found the runner busy and ended. The test site records
	 * the end (TestSite::background_loopback()); the record of the plugin's requests holds the
	 * arrival.
	 */
	private static function ended_while_held( string $key ): void {
		self::assertNotSame( '', $key, 'The plugin sent a request to the site itself.' );
		$ended    = static fn (): array => array_values( array_filter( TestSite::background_loopback(), static fn ( array $line ): bool => 'ended' === $line[1] && str_contains( $line[4], 'doing_wp_cron=' . $key ) ) );
		$deadline = microtime( true ) + DatabaseChanges::WINDOW + 30;
		while ( [] === $ended() && microtime( true ) < $deadline ) {
			usleep( 200000 );
		}
		self::assertNotSame( [], $ended(), 'The request with the key ' . $key . ' did not end while the runner was held: ' . json_encode( TestSite::background_loopback() ) );
		self::assertStringEndsWith( ' ' . $key, (string) self::record()['arrived'], 'Its arrival was recorded when its tick began.' );
	}

	/**
	 * The request that the entry into maintenance sends under loopback, which WordPress answers with
	 * an error, as for a request that a filter refused or a connection that failed at once: nothing
	 * is on its way, so the site leaves maintenance in the same tick and the job waits with the site
	 * up. WordPress's lock is not kept for it, and the request counts as one that did not come: the
	 * job's answer says that the site does not request itself. Before, the error was not looked at,
	 * and the site stayed in maintenance for a minute for a request that had not gone.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_wordpress_spawn_that_arrives_where_the_plugins_request_does_not_never_takes_the_site_into_maintenance' )]
	public function test_an_entry_whose_request_to_the_site_itself_wordpress_refuses_leaves_maintenance_at_once_and_waits( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$marker = TestSite::root() . '/.maintenance';
		$apply  = null;
		TestSite::record_background_loopback( true );
		try {
			self::confirmed_with_the_runner_held( $setup['restore'], $apply );
			TestSite::no_loopback( true );
			$deadline = time() + 600;
			do {
				// Another browser's tab, without the job's token.
				self::assertContains( self::poll( $apply, null ), [ 200, 503 ] );
				$document = TestSite::job_document( $apply );
				sleep( 1 );
			} while ( ! isset( $document['data']['database_waiting_since'] ) && in_array( $document['state'] ?? 'queued', [ 'queued', 'running' ], true ) && time() < $deadline );
			self::assertFileDoesNotExist( $marker, 'The site left maintenance in the tick that entered it.' );
			self::assertSame( 'running', $document['state'], (string) json_encode( $document['error'] ?? null ) );
			self::assertArrayNotHasKey( 'database_maintenance', $document['data'] );
			[ $status, $listed, $raw ] = TestSite::api( 'GET', '/jobs/' . $apply );
			self::assertSame( 200, $status, $raw );
			self::assertSame( 'waiting', $listed['job']['exchange'] ?? null, $raw );
			self::assertFalse( $listed['job']['requests_itself'] ?? null, 'The request that was not sent counts as one that did not come.' );
			$lock     = TestSite::last_line( TestSite::php( 'echo "\n", (string) get_transient( "doing_cron" );' ) );
			$requests = TestSite::background_loopback();
		} finally {
			TestSite::no_loopback( false );
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::settings( self::$chaining );
			TestSite::php( 'delete_transient( "backups_for_restic_unchained" );' );
		}
		$log = self::messages( $apply );
		self::assertStringContainsString( '"driver":"loopback"', $log, 'The entry counted on the request that the site sends to itself.' );
		self::assertStringContainsString( 'could not be sent, so the site left maintenance at once', $log );
		$keys = [];
		foreach ( $requests as $request ) {
			parse_str( (string) parse_url( $request[4], PHP_URL_QUERY ), $query );
			if ( 'plugin' === $request[3] && is_string( $query['doing_wp_cron'] ?? null ) ) {
				$keys[] = $query['doing_wp_cron'];
			}
		}
		self::assertNotSame( [], $keys, 'The plugin tried to send its request. ' . json_encode( $requests ) );
		self::assertNotContains( $lock, $keys, 'WordPress\'s lock was not kept for a request of the plugin that did not go.' );
	}

	/**
	 * The record of the request that the site sent to itself, read once by the entry: where it
	 * reads as gone a moment later in the same request, as a transient that an object cache evicted
	 * would, the driver and the request that the entry sends rest on the same answer, and the
	 * exchange runs within seconds. Before, the sending of the request asked again, found nothing,
	 * and the site stayed in maintenance under loopback for a minute without a request on its way.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_an_entry_whose_request_to_the_site_itself_wordpress_refuses_leaves_maintenance_at_once_and_waits' )]
	public function test_an_entry_reads_once_whether_the_site_requests_itself_and_sends_the_request_that_it_counts_on( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$apply = null;
		try {
			self::confirmed_with_the_runner_held( $setup['restore'], $apply );
			TestSite::arrival_read_once( true );
			$deadline = time() + 600;
			do {
				self::assertContains( self::poll( $apply, null ), [ 200, 503 ] );
				$document = TestSite::job_document( $apply );
				sleep( 1 );
			} while ( ! in_array( $document['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true ) && time() < $deadline );
		} finally {
			TestSite::arrival_read_once( false );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
		self::assertSame( 'succeeded', $document['state'], (string) json_encode( $document['error'] ?? null ) );
		$log = self::messages( $apply );
		self::assertStringContainsString( '"driver":"loopback","chained":true', $log );
		self::assertSame( 1, preg_match( '/The database exchange ran in a request that WordPress started in maintenance\.".*"seconds":([0-9.]+)/', $log, $ran ), $log );
		self::assertLessThan( 10.0, (float) $ran[1], 'The site was in maintenance for seconds, not a minute.' );
	}

	/**
	 * The heartbeat as the tick that enters maintenance, with a notifier that takes seven seconds,
	 * as one with slow mail does. Where its tick left the site in maintenance for an exchange, the
	 * heartbeat leaves the notifier, the expiry of staging and the cleanup of previews for the next
	 * one: the request that the entry sent gets the runner at once, and the exchange runs within
	 * seconds. Before, the notifier took the runner again after the tick, the request that the
	 * entry sent gave up after five seconds, and the site stayed in maintenance for a minute without
	 * an exchange.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_an_entry_reads_once_whether_the_site_requests_itself_and_sends_the_request_that_it_counts_on' )]
	public function test_a_heartbeat_whose_tick_entered_maintenance_leaves_the_runner_to_the_request_that_runs_the_exchange( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$apply = null;
		$slow  = [];
		try {
			// The request that the confirmation sends to the site itself arrives, which shows that the
			// site requests itself, finds the runner held and ticks nothing.
			self::confirmed_with_the_runner_held( $setup['restore'], $apply );
			// A cron service drives the import; with chaining off the job comes to wait at its exchange.
			self::settings( 'off' );
			$deadline = time() + 900;
			do {
				TestSite::heartbeat();
				$document = TestSite::job_document( $apply );
			} while ( ! isset( $document['data']['database_waiting_since'] ) && in_array( $document['state'] ?? 'queued', [ 'queued', 'running' ], true ) && time() < $deadline );
			self::assertArrayHasKey( 'database_waiting_since', $document['data'], (string) json_encode( $document['error'] ?? null ) );
			self::settings( 'auto' );
			TestSite::slow_notifier( true );
			// The cron service's next request runs the heartbeat, whose tick enters maintenance.
			TestSite::heartbeat();
			$deadline = time() + 120;
			do {
				sleep( 1 );
				$document = TestSite::job_document( $apply );
			} while ( in_array( $document['state'] ?? 'queued', [ 'queued', 'running' ], true ) && time() < $deadline );
		} finally {
			$slow = TestSite::slow_notifier( false );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
		self::assertSame( 'succeeded', $document['state'], (string) json_encode( $document['error'] ?? null ) );
		$log = self::messages( $apply );
		self::assertStringContainsString( '"driver":"loopback","chained":true', $log );
		self::assertSame( 1, preg_match( '/The database exchange ran in a request that WordPress started in maintenance\.".*"seconds":([0-9.]+)/', $log, $ran ), $log );
		self::assertLessThan( 10.0, (float) $ran[1], 'The site was in maintenance for seconds, not a minute.' );
		self::assertSame( [], $slow, 'The heartbeat whose tick entered maintenance left its notifier for the next heartbeat.' );
	}

	/**
	 * The tick that enters maintenance under loopback dies right after it sent its request to the
	 * site itself, as where a host's watchdog or a recycled worker ends it while the transport still
	 * holds it there. The key of that request is in the job, saved with the entry before the request
	 * went, and the entry's line is in the log: the request arrives, waits while the marker holds and
	 * ends, the dead tick's lease runs out, and the next tick finds that the request came, counts the
	 * attempt and tries again, and the exchange runs. Before, the key reached the job only when the
	 * tick ended, which that tick never reached, and the job ended as if no request had come.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_an_entering_tick_that_dies_after_it_sent_its_request_is_counted_and_the_job_tries_again( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$marker = TestSite::root() . '/.maintenance';
		$apply  = null;
		TestSite::record_background_loopback( true );
		try {
			self::confirmed_with_the_runner_held( $setup['restore'], $apply );
			// The import in ticks of the command, without a chain, up to the exchange, where it waits.
			self::settings( 'off' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertArrayHasKey( 'database_waiting_since', TestSite::job_document( $apply )['data'] ?? [], $printed );
			// The command without a terminal enters under loopback, sends the request and is killed.
			self::settings( 'auto' );
			TestSite::die_after_sending( true );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertNotSame( 0, $exit, 'The command was killed after the sending: ' . $printed );
			$document = TestSite::job_document( $apply );
			$key      = $document['data']['database_chain'] ?? null;
			self::assertIsString( $key, 'The key of the request reached the job before the request went: ' . json_encode( $document['data'] ?? null ) );
			self::assertStringContainsString( '"driver":"loopback","chained":true', self::messages( $apply ), 'The entry\'s line stands in the log before the sending.' );
			self::assertGreaterThan( time(), (int) ( $document['lease_expires_at'] ?? 0 ), 'The dead tick holds the runner for its lease.' );
			self::assertFileExists( $marker );
			$sent = array_values( array_filter( TestSite::background_loopback(), static fn ( array $line ): bool => 'sent' === $line[1] && 'plugin' === $line[3] && str_contains( $line[4], (string) $key ) ) );
			self::assertCount( 1, $sent, 'The request with that key was sent.' );
			// The request arrives, waits while the marker holds and ends; then the lease runs out.
			$deadline = time() + 200;
			while ( (int) ( TestSite::job_document( $apply )['lease_expires_at'] ?? 0 ) >= time() && time() < $deadline ) {
				sleep( 2 );
			}
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
			self::assertSame( 0, $exit, $printed );
			$document = TestSite::job_document( $apply );
			$log      = self::messages( $apply );
			self::assertSame( 'running', $document['state'] ?? null, $log );
			self::assertSame( 1, $document['data']['database_exchange_failures'] ?? null, $log );
			self::assertStringContainsString( 'The request that the site sent to itself for the database exchange came, but did not begin the exchange before the maintenance for it ended.', $log );
			self::assertFileDoesNotExist( $marker );
			// After its back-off the job enters maintenance again, and the request that the entry sends
			// runs the exchange.
			while ( (int) ( TestSite::job_document( $apply )['not_before'] ?? 0 ) > time() && time() < $deadline ) {
				sleep( 2 );
			}
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
			self::assertSame( 0, $exit, $printed );
			$deadline = time() + 90;
			while ( in_array( TestSite::job_document( $apply )['state'] ?? 'running', [ 'queued', 'running' ], true ) && time() < $deadline ) {
				sleep( 1 );
			}
			self::assertSame( 'succeeded', TestSite::job_document( $apply )['state'] ?? null, self::messages( $apply ) );
		} finally {
			TestSite::die_after_sending( false );
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
	}

	/**
	 * The moments of the entry for
	 * test_the_entrys_request_runs_the_exchange_where_a_request_of_the_chain_ends_in_the_moment_of_the_entry():
	 * whether the entering tick loaded the tick event as it booted, and whether WordPress's lock is
	 * taken again after the request of the chain deleted it, before the entry.
	 *
	 * @return array<string, array{0:bool,1:bool}>
	 */
	public static function moments_of_the_entry(): array {
		return [
			'event and lock gone'          => [ true, false ],
			'event gone, lock taken again' => [ true, true ],
			'lock gone'                    => [ false, false ],
		];
	}

	/**
	 * A tick enters maintenance in the moment in which a request of the chain from before ends, as
	 * on CI on 2026-12-07, where the last request of the chain ended 29 milliseconds before the
	 * entry's request was sent: that request arrives with the site up, runs the tick event that it
	 * finds due, whose tick finds the runner busy, here held by the entering tick, and as it ends
	 * it deletes WordPress's lock, which holds its key. The entering tick had loaded that lock with
	 * WordPress's options as it booted, and in two of the data sets the event too. Its entry
	 * schedules no event where its copy of the queue holds one, so the event is gone; and it writes
	 * its key into the lock through that copy, which updates a row that is gone, so nothing is
	 * written, unless the lock was taken again in between, as by WordPress's spawn. The request
	 * that the entry sent arrives in the maintenance all the same and runs the exchange within
	 * seconds: it carries the key that the job holds, and its tick depends neither on WordPress's
	 * queue nor on its lock (Cron::entry_request()). Before, wp-cron.php found no event of the
	 * plugin's due, or a lock without its key, the request ran nothing, no other request came in
	 * the maintenance, and the job ended as unadmitted after the window. The test site holds the
	 * entering tick after it loaded the options and took the runner, right before its read of
	 * whether the exchange ran (TestSite::hold_before_witness_read()); the request of the chain
	 * runs and ends while it is held. WordPress does not spawn meanwhile
	 * (TestSite::disable_wp_cron()): a spawn of a command of the test that ends would take the lock
	 * or run the event in its place, and could run the exchange.
	 *
	 * @param bool                                  $loaded   Whether the entering tick loaded the tick event as it booted.
	 * @param bool                                  $relocked Whether WordPress's lock is taken again before the entry.
	 * @param array{snapshot:string,restore:string} $setup    Backup and rehearsal.
	 */
	#[DataProvider( 'moments_of_the_entry' )]
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_the_entrys_request_runs_the_exchange_where_a_request_of_the_chain_ends_in_the_moment_of_the_entry( bool $loaded, bool $relocked, array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$apply   = null;
		$process = null;
		TestSite::record_background_loopback( true );
		TestSite::disable_wp_cron( true );
		try {
			self::confirmed_with_the_runner_held( $setup['restore'], $apply );
			// The import in ticks of the command, without a chain, up to the exchange, where it waits.
			self::settings( 'off' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertArrayHasKey( 'database_waiting_since', TestSite::job_document( $apply )['data'] ?? [], $printed );
			self::settings( 'auto' );
			// A request of the chain is on its way: WordPress's lock holds its key, and the tick event is
			// due already where the entering tick loads it as it boots.
			$key = sprintf( '%.22F', microtime( true ) );
			TestSite::php( ( $loaded ? 'wp_schedule_single_event( time(), "backups_for_restic_tick" ); ' : '' ) . 'set_transient( "doing_cron", $arguments[0] );', [ $key ] );
			$record = self::record();
			self::assertSame( [ $loaded, $key ], [ is_int( $record['tick'] ), $record['lock'] ], (string) json_encode( $record ) );
			// The command without a terminal enters under loopback. The test site holds it after it loaded
			// the options and took the runner, right before the read that comes before its entry.
			TestSite::hold_before_witness_read( true );
			[ $process, $output, $pid ] = self::background( [ 'tick' ] );
			$deadline                   = microtime( true ) + 90;
			while ( [] === TestSite::witness_read_holds() && microtime( true ) < $deadline ) {
				usleep( 50000 );
			}
			self::assertSame( [ 'held', $pid ], array_slice( TestSite::witness_read_holds()[0] ?? [], 1 ), 'The test site held the command right before its read of whether the exchange ran.' );
			self::assertFileDoesNotExist( TestSite::root() . '/.maintenance', 'The command was held before its entry.' );
			if ( ! $loaded ) {
				TestSite::php( 'wp_schedule_single_event( time(), "backups_for_restic_tick" );' );
			}
			// The request of the chain arrives with the site up and runs the tick event, whose tick finds
			// the runner busy; as it ends, WordPress's lock still holds its key, and it deletes the lock.
			$cron = curl_init( TestSite::url() . '/wp-cron.php?doing_wp_cron=' . rawurlencode( $key ) );
			curl_setopt_array(
				$cron,
				[
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => 60,
				]
			);
			curl_exec( $cron );
			self::assertSame( 200, curl_getinfo( $cron, CURLINFO_RESPONSE_CODE ), 'The request of the chain ran.' );
			if ( $relocked ) {
				TestSite::php( 'set_transient( "doing_cron", $arguments[0] );', [ sprintf( '%.22F', microtime( true ) ) ] );
			}
			$record = self::record();
			self::assertFalse( $record['tick'], 'The request of the chain ran the tick event: ' . json_encode( $record ) );
			self::assertSame( $relocked, is_string( $record['lock'] ), 'The request of the chain deleted its lock as it ended: ' . json_encode( $record ) );
			// The command goes on, enters maintenance and sends the entry's request.
			TestSite::hold_before_witness_read( false );
			[ $exit, $printed ] = self::finish( $process, $output, 180 );
			$process            = null;
			self::assertSame( 0, $exit, $printed );
			$chain = TestSite::job_document( $apply )['data']['database_chain'] ?? null;
			self::assertIsString( $chain, $printed );
			self::assertStringContainsString( '"driver":"loopback","chained":true', self::messages( $apply ) );
			// The entry's request arrives in the maintenance, and its tick begins.
			$deadline = time() + 30;
			$record   = self::record();
			while ( ! str_ends_with( (string) $record['entry'], ' ' . $chain ) && time() < $deadline ) {
				usleep( 500000 );
				$record = self::record();
			}
			self::assertStringEndsWith( ' ' . $chain, (string) $record['entry'], 'The tick of the request that the entry sent began in the maintenance: ' . json_encode( $record ) . json_encode( TestSite::background_loopback() ) );
			$deadline = time() + 90;
			while ( in_array( TestSite::job_document( $apply )['state'] ?? 'running', [ 'queued', 'running' ], true ) && time() < $deadline ) {
				sleep( 1 );
			}
			$document = TestSite::job_document( $apply );
		} finally {
			TestSite::hold_before_witness_read( false );
			// A command that an assertion left held holds the runner lock and a session of the site.
			self::reap( $process );
			TestSite::disable_wp_cron( false );
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
		self::assertSame( 'succeeded', $document['state'] ?? null, (string) json_encode( $document['error'] ?? null ) );
		$log = self::messages( $apply );
		self::assertSame( 1, preg_match( '/The database exchange ran in a request that WordPress started in maintenance\.".*"seconds":([0-9.]+)/', $log, $ran ), $log );
		self::assertLessThan( 10.0, (float) $ran[1], 'The site was in maintenance for seconds, not a minute.' );
	}

	/**
	 * Waits until the request that the maintenance admitted lost its session at the read of whether
	 * the exchange ran, and its tick ended: the given failure of the job's exchange is counted.
	 *
	 * @return array<mixed> The job document then.
	 */
	private static function failed_before_attempt( string $apply, int $failures ): array {
		$deadline = time() + 60;
		do {
			$document = TestSite::job_document( $apply );
			if ( ( $document['data']['database_exchange_failures'] ?? null ) === $failures && '' === ( $document['lease_owner'] ?? '' ) ) {
				break;
			}
			usleep( 200000 );
		} while ( time() < $deadline );
		self::assertSame( 1, TestSite::witness_drops(), 'The request that the maintenance admitted lost its session at the witness read.' );
		self::assertSame( $failures, $document['data']['database_exchange_failures'] ?? null, self::messages( $apply ) );
		return $document;
	}

	/**
	 * What a failure of the request that the maintenance admitted, before its attempt began, leaves:
	 * the site out of maintenance at once, the attempt counted, and the runner's back-off.
	 *
	 * @param array<mixed> $document The job document after the failure.
	 */
	private static function left_at_failure( string $apply, array $document, int $failures ): void {
		self::assertFileDoesNotExist( TestSite::root() . '/.maintenance', 'The site left maintenance at the failure.' );
		self::assertSame( 'running', $document['state'] ?? null );
		self::assertSame( 'swapping_database', $document['step'] ?? null );
		self::assertArrayNotHasKey( 'database_maintenance', $document['data'] ?? [] );
		self::assertArrayNotHasKey( 'database_swapping_at', $document['data'] ?? [] );
		self::assertSame( $failures, $document['consecutive_failures'] ?? null );
		$wait = (int) ( $document['not_before'] ?? 0 ) - time();
		self::assertGreaterThan( 0, $wait );
		self::assertLessThanOrEqual( 30 * 2 ** ( $failures - 1 ), $wait );
		self::assertSame( $failures, substr_count( self::messages( $apply ), '"code":"database_restore_busy"' ) );
		self::assertStringNotContainsString( 'database_exchange_unadmitted', self::messages( $apply ) );
	}

	/** Waits until the job's back-off is over. */
	private static function backed_off( string $apply ): void {
		$deadline = time() + 120;
		while ( (int) ( TestSite::job_document( $apply )['not_before'] ?? 0 ) >= time() && time() < $deadline ) {
			sleep( 1 );
		}
	}

	/**
	 * With chaining off, at a terminal: the run that WordPress started in the maintenance loses its
	 * session at the read of whether the exchange ran, before its attempt began, twice in a row. Each
	 * time the site leaves maintenance at once, the attempt is counted, and the run that follows the
	 * back-off enters again; the back-off of the second failure, a minute, outlasts the window, and
	 * the job still exchanges. A run during the back-off finds the site up, and the runner tells it
	 * to wait. Before, the entry stood through the back-off, and the run after the second ended the
	 * job as if no request had come (database_exchange_unadmitted).
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_a_run_in_the_maintenance_that_loses_its_session_before_its_attempt_ends_the_maintenance_and_the_job_tries_again( array $setup ): void {
		$apply  = null;
		$marker = TestSite::root() . '/.maintenance';
		try {
			self::entered_by_terminal( $setup['restore'], $apply );
			for ( $failure = 1; $failure <= 2; ++$failure ) {
				TestSite::drop_witness_session( true );
				[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
				self::assertSame( 0, $exit, $printed );
				self::left_at_failure( $apply, self::failed_before_attempt( $apply, $failure ), $failure );
				// A run in the back-off: the site is up, nothing admits the run, and the runner says wait.
				[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
				self::assertSame( 0, $exit, $printed );
				self::assertStringStartsWith( 'waiting ' . $apply, trim( $printed ) );
				self::assertFileDoesNotExist( $marker );
				// The command at a terminal waits out the back-off and enters again.
				[ $exit, $printed ] = TestSite::wp_terminal( [ 'backups-for-restic', 'tick', '--until-idle' ], '' );
				self::assertSame( 0, $exit, $printed );
				self::assertStringContainsString( 'Run "wp backups-for-restic tick" now', $printed );
				self::assertFileExists( $marker );
			}
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertSame( 'succeeded', TestSite::job_document( $apply )['state'] ?? null, $printed . self::messages( $apply ) );
			self::assertFileDoesNotExist( $marker );
			self::assertSame( 3, substr_count( self::messages( $apply ), 'The site is in maintenance; the database exchange waits for a request that WordPress starts in it, which loads only this plugin.' ) );
		} finally {
			TestSite::drop_witness_session( false );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
	}

	/**
	 * With chaining on: the request that the entry sends to the site itself, which the maintenance
	 * admits, loses its session at the read of whether the exchange ran, twice in a row. Each time
	 * the site leaves maintenance at once and the attempt is counted; the run after the back-off
	 * enters again under loopback, and the request that it sends exchanges. Before, the entry stood
	 * through the back-off, with the site in maintenance for a minute for a request that had come.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_the_sites_request_in_the_maintenance_that_loses_its_session_before_its_attempt_ends_the_maintenance_and_the_job_tries_again( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$apply  = null;
		$marker = TestSite::root() . '/.maintenance';
		try {
			self::confirmed_with_the_runner_held( $setup['restore'], $apply );
			// The import in ticks of the command, without a chain, up to the exchange, where it waits.
			self::settings( 'off' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertArrayHasKey( 'database_waiting_since', TestSite::job_document( $apply )['data'] ?? [], $printed );
			self::settings( 'auto' );
			for ( $failure = 1; $failure <= 2; ++$failure ) {
				TestSite::drop_witness_session( true );
				// The command without a terminal enters under loopback and sends the request.
				[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
				self::assertSame( 0, $exit, $printed );
				self::left_at_failure( $apply, self::failed_before_attempt( $apply, $failure ), $failure );
				self::assertFalse( TestSite::witness_session_awaited() );
				self::backed_off( $apply );
			}
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
			self::assertSame( 0, $exit, $printed );
			$deadline = time() + 90;
			while ( in_array( TestSite::job_document( $apply )['state'] ?? 'running', [ 'queued', 'running' ], true ) && time() < $deadline ) {
				sleep( 1 );
			}
			$log = self::messages( $apply );
			self::assertSame( 'succeeded', TestSite::job_document( $apply )['state'] ?? null, $log );
			self::assertFileDoesNotExist( $marker );
			self::assertSame( 3, substr_count( $log, '"driver":"loopback","chained":true' ), $log );
		} finally {
			TestSite::drop_witness_session( false );
			self::recover( $apply );
			self::settings( self::$chaining );
		}
	}

	/** WordPress's lock as WordPress's spawn takes it once the lock is older than a minute and an event is due. */
	private static function lock_moved_on(): void {
		TestSite::php( 'set_transient( "doing_cron", sprintf( "%.22F", microtime( true ) ) );' );
	}

	/**
	 * Requests from outside that carry the key of a request that the plugin sent to the site
	 * itself, on a host that drops those requests, after WordPress's lock moved on from that key,
	 * as WordPress's spawn moves it after a minute: such a request runs no event in wp-cron.php,
	 * and counts for nothing. The confirmation's key gives the job no request that it could count
	 * on, so its tick enters nothing; the entry's own key, after its maintenance lapsed, does not
	 * turn the lapse into one whose request came, and the job ends as unadmitted, as without it.
	 * Before, every request was noted as it booted: the first made the tick take the site into
	 * maintenance for a minute for a request that did not come, the second counted the attempt and
	 * let the job try again, for one more minute of maintenance.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_a_request_from_outside_with_the_key_of_a_request_of_the_plugin_counts_for_nothing_once_wordpress_lock_moved_on( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$marker = TestSite::root() . '/.maintenance';
		$apply  = null;
		TestSite::record_background_loopback( true );
		TestSite::drop_background_loopback( true );
		try {
			self::forget_requests();
			[ $apply ]    = self::confirm( '/restores/' . $setup['restore'] . '/database/apply', '/restores/' . $setup['restore'] . '/database/plan' );
			$confirmation = (string) self::record()['sent'];
			self::assertNotSame( '', $confirmation, 'The confirmation sent a request to the site itself, which was dropped.' );
			// The import in ticks of the command, without a chain, up to the exchange, where it waits.
			self::settings( 'off' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertSame( 'waiting', DatabaseChanges::exchange( Job::from_array( TestSite::job_document( $apply ) ) ), $printed );
			self::settings( 'auto' );
			// The confirmation's key.
			self::lock_moved_on();
			[ $status ] = TestSite::visit( TestSite::url() . '/wp-cron.php?doing_wp_cron=' . rawurlencode( $confirmation ) );
			self::assertSame( 200, $status );
			$record = self::record();
			self::assertFalse( $record['arrived'], 'The confirmation\'s key from outside counted for nothing.' );
			self::assertNull( $record['requests_itself'] );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertFileDoesNotExist( $marker, 'The tick entered nothing: ' . $printed );
			self::assertSame( 'waiting', DatabaseChanges::exchange( Job::from_array( TestSite::job_document( $apply ) ) ) );
			// A request of the plugin's arrives, as on a site that requests itself, and the next tick
			// enters under loopback; the request that the entry sends is dropped.
			$arrived            = TestSite::last_line( TestSite::php( '$key = sprintf( "%.22F", microtime( true ) ); set_transient( "backups_for_restic_chain", $key, DAY_IN_SECONDS ); set_transient( "backups_for_restic_chained", sprintf( "%.6F", microtime( true ) ) . " " . $key, DAY_IN_SECONDS ); echo "\n", $key;' ) );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertFileExists( $marker, $printed );
			$entry = TestSite::job_document( $apply )['data']['database_chain'] ?? null;
			self::assertIsString( $entry );
			// Its maintenance lapses; then WordPress's lock moves on, and the entry's key comes from outside.
			$deadline = time() + DatabaseChanges::WINDOW + 30;
			do {
				sleep( 2 );
				[ $status ] = TestSite::visit( TestSite::url() . '/' );
			} while ( 503 === $status && time() < $deadline );
			self::assertSame( 200, $status, 'The maintenance lapsed.' );
			self::lock_moved_on();
			[ $status ] = TestSite::visit( TestSite::url() . '/wp-cron.php?doing_wp_cron=' . rawurlencode( $entry ) );
			self::assertSame( 200, $status );
			$record = self::record();
			self::assertStringEndsWith( ' ' . $arrived, (string) $record['arrived'], 'The entry\'s key from outside counted for nothing.' );
			self::assertSame( $entry, $record['entry'], 'Nor in the entry\'s own record.' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			$document           = TestSite::job_document( $apply );
			self::assertSame( 'failed', $document['state'] ?? null, $printed . self::messages( $apply ) );
			self::assertSame( 'database_exchange_unadmitted', $document['error']['code'] ?? null );
			self::assertArrayNotHasKey( 'database_exchange_failures', $document['data'] ?? [], 'No attempt was counted.' );
		} finally {
			TestSite::drop_background_loopback( false );
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::forget_requests();
			self::settings( self::$chaining );
		}
	}

	/**
	 * While the request that the entry into maintenance sent is on its way, no other request of the
	 * plugin's goes: not a tick's chain, nor a review's probe, which would take WordPress's lock or
	 * replace the key that an arrival is compared with. That request comes late, as one that a host
	 * held up, while a tick holds the runner, so it begins nothing; a request of another key
	 * arrives after it, as one of a sender that was past its look at the job when the entry saved
	 * it would. The entry's own record shows that its request came: the next tick counts the
	 * attempt, the job tries again, and the retry exchanges. Before, Cron::chain() sent whatever its
	 * caller asked, and a later arrival of another key made the entry's request count as missing,
	 * which ended the job as one that no request had come for.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_nothing_else_is_sent_while_the_entrys_request_is_on_its_way_and_one_that_came_and_began_nothing_is_counted( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$marker = TestSite::root() . '/.maintenance';
		$apply  = null;
		$multi  = curl_multi_init();
		$late   = null;
		$lock   = null;
		TestSite::record_background_loopback( true );
		try {
			self::forget_requests();
			self::confirmed_with_the_runner_held( $setup['restore'], $apply );
			self::settings( 'off' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertSame( 'waiting', DatabaseChanges::exchange( Job::from_array( TestSite::job_document( $apply ) ) ), $printed );
			self::settings( 'auto' );
			// The command without a terminal enters under loopback; its request is held up on its way.
			TestSite::drop_background_loopback( true );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertFileExists( $marker, $printed );
			$entry = TestSite::job_document( $apply )['data']['database_chain'] ?? null;
			self::assertIsString( $entry );
			$sent = count( self::sent_by_plugin() );
			// A review's probe is asked for where nothing is known of the site's requests to itself.
			$printed = self::in_site( '$known = get_transient( "backups_for_restic_chained" ); $chained = BackupsForRestic\WordPress\Cron::chain( $container ); delete_transient( "backups_for_restic_chained" ); $probe = BackupsForRestic\WordPress\Cron::ask( $container ); set_transient( "backups_for_restic_chained", $known, DAY_IN_SECONDS ); echo json_encode( [ $chained, $probe ] );' );
			self::assertSame( [ null, null ], json_decode( $printed, true ), 'Neither a tick\'s chain nor a review\'s probe was sent: ' . $printed );
			$record = self::record();
			self::assertSame( $entry, $record['sent'], 'The key of the plugin\'s last request is the entry\'s.' );
			self::assertSame( $entry, $record['lock'], 'WordPress\'s lock holds the entry\'s key.' );
			self::assertFalse( $record['missed'], 'Nothing was recorded for the requests that were not sent.' );
			self::assertFalse( $record['asked'] );
			self::assertFalse( $record['probe'] );
			self::assertCount( $sent, self::sent_by_plugin() );
			// The entry's request comes late, while a tick holds the runner.
			TestSite::drop_background_loopback( false );
			$lock = fopen( TestSite::private_dir() . '/runner.lock', 'c' );
			self::assertIsResource( $lock );
			self::assertTrue( flock( $lock, LOCK_EX ) );
			$late = curl_init( TestSite::url() . '/wp-cron.php?doing_wp_cron=' . rawurlencode( $entry ) );
			curl_setopt_array(
				$late,
				[
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => DatabaseChanges::WINDOW + 60,
				]
			);
			curl_multi_add_handle( $multi, $late );
			$deadline = microtime( true ) + 30;
			do {
				curl_multi_exec( $multi, $running );
				curl_multi_select( $multi, 0.2 );
				$arrived = self::in_site( 'echo (string) get_transient( "backups_for_restic_entry" );' );
			} while ( ! str_ends_with( $arrived, ' ' . $entry ) && microtime( true ) < $deadline );
			self::assertStringEndsWith( ' ' . $entry, $arrived, 'The entry\'s request came, and its own record says so.' );
			// A request of another key arrives after it.
			self::in_site( '$key = sprintf( "%.22F", microtime( true ) ); set_transient( "backups_for_restic_chain", $key, DAY_IN_SECONDS ); set_transient( "backups_for_restic_chained", sprintf( "%.6F", microtime( true ) ) . " " . $key, DAY_IN_SECONDS );' );
			// The marker lapses, and the request that waited for the runner ends.
			$deadline = microtime( true ) + DatabaseChanges::WINDOW + 60;
			do {
				curl_multi_exec( $multi, $running );
				curl_multi_select( $multi, 0.5 );
			} while ( $running > 0 && microtime( true ) < $deadline );
			self::assertSame( 0, $running, 'The entry\'s request ended once the maintenance was over.' );
			flock( $lock, LOCK_UN );
			fclose( $lock );
			$lock               = null;
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
			self::assertSame( 0, $exit, $printed );
			$document = TestSite::job_document( $apply );
			$log      = self::messages( $apply );
			self::assertSame( 'running', $document['state'] ?? null, $log );
			self::assertSame( 1, $document['data']['database_exchange_failures'] ?? null, $log );
			self::assertStringContainsString( 'The request that the site sent to itself for the database exchange came, but did not begin the exchange before the maintenance for it ended.', $log );
			self::assertFileDoesNotExist( $marker );
			// After its back-off the job enters maintenance again, and the request that the entry sends
			// runs the exchange.
			$deadline = time() + 120;
			while ( (int) ( TestSite::job_document( $apply )['not_before'] ?? 0 ) > time() && time() < $deadline ) {
				sleep( 2 );
			}
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
			self::assertSame( 0, $exit, $printed );
			$deadline = time() + 90;
			while ( in_array( TestSite::job_document( $apply )['state'] ?? 'running', [ 'queued', 'running' ], true ) && time() < $deadline ) {
				sleep( 1 );
			}
			self::assertSame( 'succeeded', TestSite::job_document( $apply )['state'] ?? null, self::messages( $apply ) );
		} finally {
			if ( is_resource( $lock ) ) {
				flock( $lock, LOCK_UN );
				fclose( $lock );
			}
			if ( null !== $late ) {
				curl_multi_remove_handle( $multi, $late );
			}
			curl_multi_close( $multi );
			TestSite::drop_background_loopback( false );
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::forget_requests();
			self::settings( self::$chaining );
		}
	}

	/**
	 * A job that waits at its exchange with the site up, where no request of the site to itself has
	 * arrived since its confirmation: the one that the confirmation sent was lost on its way. A tick
	 * of WP-Cron's tick event, here in a cron service's request, finds the job waiting and chains
	 * the next request, as at any other step; that request arrives, its tick takes the site into
	 * maintenance under loopback, and the request that the entry sends runs the exchange, without
	 * the tab and without a heartbeat. Before, no request of the plugin's went while a job waited at
	 * its exchange, and the job waited for a heartbeat, or until its wait ended.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_a_tick_of_a_job_that_waits_at_its_exchange_with_the_site_up_chains_the_request_that_takes_it_into_maintenance( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		$apply = null;
		TestSite::record_background_loopback( true );
		TestSite::drop_background_loopback( true );
		try {
			self::forget_requests();
			[ $apply ] = self::confirm( '/restores/' . $setup['restore'] . '/database/apply', '/restores/' . $setup['restore'] . '/database/plan' );
			// The import in ticks of the command, without a chain, up to the exchange, where it waits.
			self::settings( 'off' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertSame( 'waiting', DatabaseChanges::exchange( Job::from_array( TestSite::job_document( $apply ) ) ), $printed );
			self::settings( 'auto' );
			TestSite::drop_background_loopback( false );
			self::assertNull( self::record()['requests_itself'], 'No request of the site to itself has arrived since the confirmation.' );
			$sent  = count( self::sent_by_plugin() );
			$ticks = (int) ( TestSite::job_document( $apply )['ticks'] ?? 0 );
			// WP-Cron's tick event is due; a cron service's request runs it. The confirmation's request,
			// lost on its way, left WordPress's lock at its key, which keeps a cron service's request
			// from running anything for a minute (WP_CRON_LOCK_TIMEOUT): the lock is freed here, as
			// that minute frees it. The event is scheduled by a process that does not spawn WP-Cron at
			// its end, so that only that request ticks the job.
			TestSite::php( 'delete_transient( "doing_cron" ); wp_schedule_single_event( time() - 1, "backups_for_restic_tick" ); remove_action( "shutdown", "_wp_cron" );' );
			TestSite::cron();
			$deadline = time() + 90;
			while ( in_array( TestSite::job_document( $apply )['state'] ?? 'running', [ 'queued', 'running' ], true ) && time() < $deadline ) {
				sleep( 1 );
			}
			$document = TestSite::job_document( $apply );
			$log      = self::messages( $apply );
			self::assertGreaterThan( $ticks, (int) ( $document['ticks'] ?? 0 ), 'The cron service\'s request ticked the waiting job.' );
			$chained = array_values( array_filter( array_slice( self::sent_by_plugin(), $sent ), static fn ( array $line ): bool => 'up' === $line[2] ) );
			self::assertNotSame( [], $chained, 'A request went while the site was up and the job waited: the waiting tick chained it. ' . json_encode( self::sent_by_plugin() ) );
			self::assertSame( 'succeeded', $document['state'] ?? null, 'The waiting tick\'s chain brought the request whose tick entered maintenance: ' . $log );
			self::assertStringContainsString( '"driver":"loopback","chained":true', $log );
		} finally {
			TestSite::drop_background_loopback( false );
			TestSite::record_background_loopback( false );
			self::recover( $apply );
			self::forget_requests();
			self::settings( self::$chaining );
		}
	}

	/**
	 * A review on a site where nothing is known of its requests to itself, as between jobs on one
	 * that runs WP-Cron from a cron service (DISABLE_WP_CRON), where WordPress never spawns. The
	 * review sends one, and where it arrives while the review is made or shortly after, the review
	 * says that the site requests itself, without the warning to keep the tab open. Where it does
	 * not arrive, the review says that nothing is known, as before. Before, the review sent none
	 * and warned on every such site.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_a_heartbeat_whose_tick_entered_maintenance_leaves_the_runner_to_the_request_that_runs_the_exchange' )]
	public function test_a_review_where_nothing_is_known_of_the_sites_requests_to_itself_sends_one_and_says_what_came_of_it( array $setup ): void {
		self::settings( 'auto' );
		try {
			self::forget_requests();
			[ $status, $plan, $raw ] = TestSite::api( 'POST', '/restores/' . $setup['restore'] . '/database/plan' );
			self::assertSame( 200, $status, $raw );
			self::assertTrue( $plan['requests_itself'] ?? null, 'The review sent a request to the site itself, and it arrived.' );
			self::forget_requests();
			TestSite::drop_background_loopback( true );
			[ $status, $plan, $raw ] = TestSite::api( 'POST', '/restores/' . $setup['restore'] . '/database/plan' );
			self::assertSame( 200, $status, $raw );
			self::assertArrayHasKey( 'requests_itself', $plan, $raw );
			self::assertNull( $plan['requests_itself'], 'Where it does not arrive, nothing is known.' );
		} finally {
			TestSite::drop_background_loopback( false );
			self::forget_requests();
			self::settings( self::$chaining );
		}
	}

	/**
	 * Runs PHP code in the site, also while it is in maintenance, where TestSite::php() gets the
	 * maintenance page: as WP-CLI runs it, which boots with the site's plugins. $container is the
	 * plugin's.
	 *
	 * @return string The last line that the code printed.
	 */
	private static function in_site( string $code ): string {
		[ $exit, $printed ] = TestSite::wp( [ 'eval', '$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/' . TestSite::PLUGIN . '" ); echo "\n"; ' . $code ] );
		self::assertSame( 0, $exit, $printed );
		return TestSite::last_line( $printed );
	}

	/**
	 * What is known of the plugin's requests to the site itself, and WordPress's lock, as stored now.
	 *
	 * @return array{sent:mixed,arrived:mixed,missed:mixed,asked:mixed,probe:mixed,entry:mixed,lock:mixed,tick:mixed,requests_itself:mixed}
	 */
	private static function record(): array {
		$printed = self::in_site( 'echo json_encode( [ "sent" => get_transient( "backups_for_restic_chain" ), "arrived" => get_transient( "backups_for_restic_chained" ), "missed" => get_transient( "backups_for_restic_unchained" ), "asked" => get_transient( "backups_for_restic_asked" ), "probe" => get_transient( "backups_for_restic_probe" ), "entry" => get_transient( "backups_for_restic_entry" ), "lock" => get_transient( "doing_cron" ), "tick" => wp_next_scheduled( "backups_for_restic_tick" ), "requests_itself" => BackupsForRestic\WordPress\Cron::requests_itself( $container ) ] );' );
		$record  = json_decode( $printed, true );
		self::assertIsArray( $record, $printed );
		return $record;
	}

	/** Forgets what is known of the plugin's requests to the site itself, and frees WordPress's lock. */
	private static function forget_requests(): void {
		TestSite::php( 'foreach ( [ "backups_for_restic_chain", "backups_for_restic_chained", "backups_for_restic_unchained", "backups_for_restic_asked", "backups_for_restic_entry", "backups_for_restic_probe", "doing_cron" ] as $name ) { delete_transient( $name ); }' );
	}

	/**
	 * A review of the rehearsal's apply, as the Restores tab asks for it.
	 *
	 * @return array{0:float,1:bool|null} Seconds it took, and whether it says that the site requests itself.
	 */
	private static function review( string $restore ): array {
		$from                    = microtime( true );
		[ $status, $plan, $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan' );
		self::assertSame( 200, $status, $raw );
		self::assertTrue( $plan['applicable'] ?? null, $raw );
		self::assertArrayHasKey( 'requests_itself', $plan, $raw );
		return [ microtime( true ) - $from, $plan['requests_itself'] ];
	}

	/**
	 * The requests that the plugin sent to its own wp-cron.php, as the test site recorded them.
	 *
	 * @return list<array{0:float,1:string,2:string,3:string,4:string}>
	 */
	private static function sent_by_plugin(): array {
		return array_values( array_filter( TestSite::background_loopback(), static fn ( array $line ): bool => in_array( $line[1], [ 'sent', 'dropped' ], true ) && 'plugin' === $line[3] ) );
	}

	/** The key that a request of the test site's record carries. */
	private static function key_of( string $address ): string {
		self::assertSame( 1, preg_match( '/[?&]doing_wp_cron=([^&]+)/', $address, $found ), $address );
		return rawurldecode( $found[1] );
	}

	/**
	 * Reviews on a host that drops the site's requests to itself that do not wait, where nothing
	 * is known of them, on WordPress as installed and with DISABLE_WP_CRON. The first review sends
	 * a probe and looks for it for two seconds; the probe schedules no event and leaves WordPress's
	 * lock alone, so that a cron service's request right after the review runs the events that are
	 * due; the reviews of the next hour send none and wait for none. Before, the review sent the
	 * request of a tick: it scheduled the plugin's tick event and took WordPress's lock, and on
	 * WordPress 6.9 and later WordPress spawned again for that event at the end of the review's own
	 * request, so that the lock was held for a minute in which a cron service's request ran nothing.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_reviews_on_a_host_that_drops_their_probe_ask_once_an_hour_and_leave_wp_cron_to_wordpress( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		TestSite::record_background_loopback( true );
		TestSite::drop_background_loopback( true );
		try {
			foreach ( [
				'as installed'         => false,
				'with DISABLE_WP_CRON' => true,
			] as $site => $disabled ) {
				TestSite::disable_wp_cron( $disabled );
				// Nothing is due, and nothing is known.
				TestSite::cron();
				self::forget_requests();
				$before            = count( self::sent_by_plugin() );
				[ $took, $answer ] = self::review( $setup['restore'] );
				self::assertNull( $answer, $site . ': where the probe does not arrive, nothing is known.' );
				self::assertGreaterThanOrEqual( 2.0, $took, $site . ': the first review looked for its probe.' );
				$sent = array_slice( self::sent_by_plugin(), $before );
				self::assertCount( 1, $sent, $site . ': the first review sent one probe. ' . json_encode( $sent ) );
				$key    = self::key_of( $sent[0][4] );
				$record = self::record();
				self::assertNotSame( $key, $record['lock'], $site . ': WordPress\'s lock never held the probe\'s key.' );
				self::assertFalse( $record['tick'], $site . ': the review scheduled no event of the plugin\'s.' );
				self::assertNotSame( $key, $record['sent'], $site . ': the probe is not the plugin\'s last request.' );
				self::assertStringEndsWith( ' ' . $key, (string) $record['probe'], $site );
				// A cron service's request right after the review runs what is due. The event is
				// scheduled by a process that does not spawn WP-Cron at its end, as a page load
				// would where an event is due: only the review's request is to be seen here.
				TestSite::php( 'wp_schedule_single_event( time() - 1, "bfr_due_after_review" ); remove_action( "shutdown", "_wp_cron" );' );
				TestSite::cron();
				self::assertSame( 'false', TestSite::last_line( TestSite::php( 'echo "\n", var_export( wp_next_scheduled( "bfr_due_after_review" ), true );' ) ), $site . ': the cron service\'s request ran the event that was due.' );
				foreach ( [ 'second', 'third' ] as $which ) {
					[ $took, $answer ] = self::review( $setup['restore'] );
					self::assertNull( $answer, $site . ', ' . $which );
					self::assertLessThan( 2.0, $took, $site . ': the ' . $which . ' review waited for nothing.' );
				}
				self::assertCount( $before + 1, self::sent_by_plugin(), $site . ': the later reviews sent nothing.' );
			}
		} finally {
			TestSite::php( 'wp_clear_scheduled_hook( "bfr_due_after_review" );' );
			TestSite::disable_wp_cron( false );
			TestSite::drop_background_loopback( false );
			TestSite::record_background_loopback( false );
			self::forget_requests();
			self::settings( self::$chaining );
		}
	}

	/**
	 * Requests from outside that carry the key of a review's probe, which a review on a host that
	 * drops the site's requests to itself sent and did not see come. Only a request to wp-cron.php
	 * whose key is exactly the probe's counts, as the probe would: once, and only within a minute
	 * of the probe's sending; the next review then says that the site requests itself, at once and
	 * without a probe. A request to another file, one with the key padded with spaces, an older key
	 * or a key changed in its last digit counts for nothing, and a probe that comes a minute late
	 * counts for nothing either. Before, every request to wp-cron.php that carried the key of the
	 * plugin's last request counted as it booted, for as long as that key was the last one sent,
	 * whatever WordPress's lock held, with the key trimmed.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_a_probe_counts_once_where_its_key_comes_to_wp_cron_within_a_minute_and_nothing_else_counts( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		TestSite::record_background_loopback( true );
		TestSite::drop_background_loopback( true );
		try {
			self::forget_requests();
			[ , $answer ] = self::review( $setup['restore'] );
			self::assertNull( $answer );
			$sent = self::sent_by_plugin();
			self::assertCount( 1, $sent, (string) json_encode( $sent ) );
			$key = self::key_of( $sent[0][4] );
			TestSite::drop_background_loopback( false );
			$older = SelfRequests::probe_key( (float) $key - 60 );
			foreach ( [
				'/?doing_wp_cron=' . rawurlencode( $key ),
				'/wp-login.php?doing_wp_cron=' . rawurlencode( $key ),
				'/?rest_route=/&doing_wp_cron=' . rawurlencode( $key ),
				'/wp-cron.php?doing_wp_cron=' . rawurlencode( ' ' . $key . ' ' ),
				'/wp-cron.php?doing_wp_cron=' . rawurlencode( $older ),
				'/wp-cron.php?doing_wp_cron=' . rawurlencode( substr( $key, 0, -1 ) . ( '0' === substr( $key, -1 ) ? '1' : '0' ) ),
			] as $path ) {
				TestSite::visit( TestSite::url() . $path );
				$record = self::record();
				self::assertFalse( $record['arrived'], $path . ' counted for nothing.' );
				self::assertStringEndsWith( ' ' . $key, (string) $record['probe'], $path );
				self::assertNull( $record['requests_itself'], $path );
			}
			// The probe itself, six seconds after it was sent.
			$left = (float) $key + 6.0 - microtime( true );
			if ( $left > 0.0 ) {
				usleep( (int) ceil( $left * 1e6 ) );
			}
			[ $status ] = TestSite::visit( TestSite::url() . '/wp-cron.php?doing_wp_cron=' . rawurlencode( $key ) );
			self::assertSame( 200, $status );
			$record = self::record();
			self::assertTrue( $record['requests_itself'], 'The probe that came six seconds late counts.' );
			self::assertGreaterThanOrEqual( (float) $key + 6.0, (float) $record['arrived'], 'At the moment its request began.' );
			self::assertStringEndsWith( ' ' . $key, (string) $record['arrived'] );
			self::assertFalse( $record['probe'], 'It counts once.' );
			self::assertFalse( $record['asked'], 'A review may ask again: something arrived.' );
			[ $took, $answer ] = self::review( $setup['restore'] );
			self::assertTrue( $answer, 'The next review says that the site requests itself.' );
			self::assertLessThan( 2.0, $took );
			self::assertCount( 1, self::sent_by_plugin(), 'Without a probe.' );
			// Once: after a miss, the same key again does not count.
			TestSite::php( 'set_transient( "backups_for_restic_unchained", sprintf( "%.6F", microtime( true ) ), DAY_IN_SECONDS );' );
			TestSite::visit( TestSite::url() . '/wp-cron.php?doing_wp_cron=' . rawurlencode( $key ) );
			self::assertFalse( self::record()['requests_itself'], 'The probe\'s key counted once.' );
			// A probe that comes a minute after its sending counts for nothing.
			$late = SelfRequests::probe_key( microtime( true ) - 61 );
			TestSite::php( 'set_transient( "backups_for_restic_probe", sprintf( "%.6F", (float) $arguments[0] ) . " " . $arguments[0], DAY_IN_SECONDS );', [ $late ] );
			TestSite::visit( TestSite::url() . '/wp-cron.php?doing_wp_cron=' . rawurlencode( $late ) );
			$record = self::record();
			self::assertFalse( $record['requests_itself'], 'A probe that came a minute late counted for nothing.' );
			self::assertStringEndsWith( ' ' . $key, (string) $record['arrived'] );
			self::assertFalse( $record['probe'] );
		} finally {
			TestSite::drop_background_loopback( false );
			TestSite::record_background_loopback( false );
			self::forget_requests();
			self::settings( self::$chaining );
		}
	}

	/**
	 * Two reviews in the same moment on a host that drops the site's requests to itself: the first
	 * notes that it asked before its probe goes, so the second, made while the first looks for its
	 * probe, finds the note, sends none and waits for none. Before, the note was written after the
	 * first review's look, and the second sent a probe of its own and waited its two seconds too.
	 * What the test asserts, it asserts of a pair whose second review ended before the first could
	 * have ended (two_reviews()); where the test was held up so long that the second came later,
	 * it makes the pair again, up to five times. Before, it asserted of whatever pair it got, and
	 * one whose second review came after the first had ended passed also where the first wrote its
	 * note only at its end.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	public function test_a_review_made_while_another_looks_for_its_probe_sends_none( array $setup ): void {
		self::settings( 'auto' );
		self::heartbeat_away();
		TestSite::drop_background_loopback( true );
		try {
			$pairs = [];
			do {
				$pair    = self::two_reviews( $setup['restore'] );
				$pairs[] = $pair;
				$made    = count( $pairs );
			} while ( ! $pair['overlapped'] && $made < 5 );
			self::assertTrue( $pair['overlapped'], 'In none of ' . $made . ' pairs did the second review end before the first could have ended: ' . json_encode( $pairs ) );
			self::assertNull( $pair['second'] );
			self::assertLessThan( 2.0, $pair['took'], 'The second review waited for nothing.' );
			self::assertNull( $pair['first'] );
			self::assertCount( 1, $pair['sent'], 'The second review sent no probe. ' . json_encode( $pair['sent'] ) );
		} finally {
			TestSite::drop_background_loopback( false );
			TestSite::record_background_loopback( false );
			self::forget_requests();
			self::settings( self::$chaining );
		}
	}

	/**
	 * A pair of reviews for the test of two in the same moment, from an empty record and with
	 * nothing known of the site's requests to itself: the first runs until its probe goes, the
	 * second is made while it looks for that probe, and the first is awaited. The pair overlapped
	 * where the second review's answer came before two seconds had passed since the probe went:
	 * the first review sends its probe before it begins its look of two seconds (Cron::asked()),
	 * so it ended later, and the second began before its answer came.
	 *
	 * @return array{overlapped:bool,probe:float,answered:float,took:float,first:mixed,second:bool|null,sent:list<array{0:float,1:string,2:string,3:string,4:string}>} Whether they overlapped; when the probe went and the second's answer came; the seconds that the second took; what each said of the site's requests to itself; what the plugin sent.
	 */
	private static function two_reviews( string $restore ): array {
		self::forget_requests();
		TestSite::record_background_loopback( true );
		$multi = curl_multi_init();
		$first = curl_init( TestSite::url() . '/?rest_route=/backups-for-restic/v1/restores/' . $restore . '/database/plan' );
		try {
			curl_setopt_array(
				$first,
				[
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_CUSTOMREQUEST  => 'POST',
					CURLOPT_TIMEOUT        => 120,
					CURLOPT_HTTPHEADER     => [ 'Content-Type: application/json' ],
					CURLOPT_USERPWD        => TestSite::administrator(),
				]
			);
			curl_multi_add_handle( $multi, $first );
			// The first review runs until its probe goes; the second is made while it looks.
			$deadline = microtime( true ) + 60;
			do {
				curl_multi_exec( $multi, $running );
				curl_multi_select( $multi, 0.05 );
			} while ( [] === self::sent_by_plugin() && $running > 0 && microtime( true ) < $deadline );
			self::assertCount( 1, self::sent_by_plugin(), 'The first review sent its probe.' );
			$probe             = self::sent_by_plugin()[0][0];
			[ $took, $second ] = self::review( $restore );
			$answered          = microtime( true );
			do {
				curl_multi_exec( $multi, $running );
				curl_multi_select( $multi, 0.1 );
			} while ( $running > 0 && microtime( true ) < $deadline );
			$plan = json_decode( (string) curl_multi_getcontent( $first ), true );
			self::assertIsArray( $plan );
			self::assertArrayHasKey( 'requests_itself', $plan );
			return [
				'overlapped' => $answered < $probe + 2.0,
				'probe'      => $probe,
				'answered'   => $answered,
				'took'       => $took,
				'first'      => $plan['requests_itself'],
				'second'     => $second,
				'sent'       => self::sent_by_plugin(),
			];
		} finally {
			curl_multi_remove_handle( $multi, $first );
			curl_multi_close( $multi );
		}
	}

	/**
	 * A request to wp-cron.php that carries the key of the plugin's last request to the site itself
	 * shows that the site requests itself, for a job, only where it arrived after the job was
	 * confirmed, as every other arrival: one that arrived before and ticks a job confirmed since
	 * says nothing of that job, which then waits one tick for the next. Before, such a request
	 * counted for whatever job it ticked.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_request_of_the_site_to_itself_counts_for_a_job_only_where_it_arrived_after_the_jobs_confirmation(): void {
		$printed = TestSite::php(
			'$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] );
			$names   = [ "doing_cron", "backups_for_restic_chain", "backups_for_restic_chained", "backups_for_restic_unchained" ];
			$kept    = array_map( "get_transient", $names );
			$expires = array_map( static fn ( $name ) => (int) get_option( "_transient_timeout_" . $name ), $names );
			try {
				$arrived = microtime( true ) - 2;
				$key     = sprintf( "%.22F", $arrived );
				set_transient( "doing_cron", $key );
				set_transient( "backups_for_restic_chain", $key, DAY_IN_SECONDS );
				set_transient( "backups_for_restic_chained", sprintf( "%.6F", $arrived ) . " " . $key, DAY_IN_SECONDS );
				delete_transient( "backups_for_restic_unchained" );
				// This request is that one, and it ticks a job confirmed after it arrived, or one confirmed before.
				$_GET["doing_wp_cron"] = $key;
				add_filter( "wp_doing_cron", "__return_true" );
				echo "\n", json_encode( [ BackupsForRestic\WordPress\Cron::requests_itself( $container, $arrived + 1 ), BackupsForRestic\WordPress\Cron::requests_itself( $container, $arrived - 1 ) ] );
			} finally {
				// The records go back as the test found them, before its assertions look at what it saw,
				// each with what is left of the time that it had: a fresh day would let a later review
				// read a record that had expired. Before, the test left them for the next to read as
				// requests that arrived.
				foreach ( $names as $index => $name ) {
					$left = $expires[ $index ] - time();
					// Deleted first: set_transient() without an expiry keeps a timeout that the test gave.
					delete_transient( $name );
					if ( false !== $kept[ $index ] && ( 0 === $expires[ $index ] || $left >= 1 ) ) {
						set_transient( $name, $kept[ $index ], 0 === $expires[ $index ] ? 0 : $left );
					}
				}
			}',
			[ TestSite::PLUGIN ]
		);
		self::assertSame( [ null, true ], json_decode( TestSite::last_line( $printed ), true ), $printed );
	}

	/**
	 * Whether the request that the entry sent came is answered from the entry's own record also
	 * where chaining was switched off after it arrived: such a request came, and the job counts the
	 * lapse and tries again. Without a key, a lookup while chaining is off still answers that none
	 * came, since none was sent. The test puts the records and the setting back as it found them.
	 * Before, every lookup while chaining was off answered that none came, and a request that came
	 * and began no attempt ended the job as unadmitted.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_the_entrys_request_is_looked_up_in_its_record_also_while_chaining_is_off(): void {
		// The setting is changed only where its value was read, so that the test puts back what the
		// site had; before, a reading that failed made it put back the default.
		[ $status, $settings, $raw ] = TestSite::api( 'GET', '/settings' );
		self::assertSame( 200, $status, 'The settings could not be read before the test: ' . $raw );
		$chaining = $settings['values']['advanced.loopback_chaining'] ?? null;
		self::assertIsString( $chaining, 'The settings name loopback chaining: ' . $raw );
		self::settings( 'off' );
		try {
			$printed = TestSite::php(
				'$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] );
				$names     = [ BackupsForRestic\Jobs\SelfRequests::ENTRY, BackupsForRestic\Jobs\SelfRequests::MISSED ];
				$kept      = array_map( "get_transient", $names );
				$expires   = array_map( static fn ( $name ) => (int) get_option( "_transient_timeout_" . $name ), $names );
				try {
					$now = microtime( true );
					$key = sprintf( "%.22F", $now - 5 );
					delete_transient( BackupsForRestic\Jobs\SelfRequests::MISSED );
					// The entry\'s request arrived: its record holds its arrival with its key.
					set_transient( BackupsForRestic\Jobs\SelfRequests::ENTRY, sprintf( "%.6F", $now - 4 ) . " " . $key, DAY_IN_SECONDS );
					$came = BackupsForRestic\WordPress\Cron::missed( $container, $key, $now - 10 );
					// It did not: the record holds its key alone.
					set_transient( BackupsForRestic\Jobs\SelfRequests::ENTRY, $key, DAY_IN_SECONDS );
					$lost = BackupsForRestic\WordPress\Cron::missed( $container, $key, $now - 10 );
					$none = BackupsForRestic\WordPress\Cron::missed( $container, null, $now - 10 );
					echo "\n", json_encode( [ $came, $lost, $none ] );
				} finally {
					// Each record goes back with what is left of the time that it had.
					foreach ( $names as $index => $name ) {
						$left = $expires[ $index ] - time();
						// Deleted first: set_transient() without an expiry keeps a timeout that the test gave.
						delete_transient( $name );
						if ( false !== $kept[ $index ] && ( 0 === $expires[ $index ] || $left >= 1 ) ) {
							set_transient( $name, $kept[ $index ], 0 === $expires[ $index ] ? 0 : $left );
						}
					}
				}',
				[ TestSite::PLUGIN ]
			);
			self::assertSame( [ false, true, true ], json_decode( TestSite::last_line( $printed ), true ), 'With the entry\'s key the record answers; without one, none came while chaining is off. ' . $printed );
		} finally {
			self::settings( $chaining );
		}
	}

	/**
	 * The arrival of a request that carries the key of the plugin's last request is the moment at
	 * which the request began, wherever in it the plugin notes it: a request that began before a
	 * job's confirmation and that the plugin notes again after it, at its tick, says nothing of
	 * that job, which then waits one tick with the site up
	 * (DatabaseExchangeTest::test_a_job_whose_tick_finds_no_request_of_the_site_to_itself_since_its_confirmation_waits_one_tick_and_says_so).
	 * Before, each note took the moment at which it ran, and the second one counted the request as
	 * one that arrived after the confirmation.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_request_counts_from_the_moment_it_began_however_late_the_plugin_notes_it(): void {
		$printed = TestSite::php(
			'$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] );
			$names   = [ "doing_cron", "backups_for_restic_chain", "backups_for_restic_chained", "backups_for_restic_unchained" ];
			$kept    = array_map( "get_transient", $names );
			$expires = array_map( static fn ( $name ) => (int) get_option( "_transient_timeout_" . $name ), $names );
			try {
				$began   = (float) $_SERVER["REQUEST_TIME_FLOAT"];
				$key     = sprintf( "%.22F", $began - 1 );
				set_transient( "doing_cron", $key );
				set_transient( "backups_for_restic_chain", $key, DAY_IN_SECONDS );
				delete_transient( "backups_for_restic_chained" );
				delete_transient( "backups_for_restic_unchained" );
				$_GET["doing_wp_cron"] = $key;
				add_filter( "wp_doing_cron", "__return_true" );
				// The plugin notes this request as its first tick begins; then a job is confirmed, and
				// the plugin notes the request again as its next tick begins.
				BackupsForRestic\WordPress\Cron::tick( $container, 1.0, false );
				usleep( 200000 );
				$confirmed = microtime( true );
				usleep( 200000 );
				BackupsForRestic\WordPress\Cron::tick( $container, 1.0, false );
				echo "\n", json_encode( [ BackupsForRestic\WordPress\Cron::requests_itself( $container, $confirmed ), BackupsForRestic\WordPress\Cron::requests_itself( $container, $began ), sprintf( "%.6F", $began ) . " " . $key, get_transient( "backups_for_restic_chained" ) ] );
			} finally {
				// The records go back as the test found them, before its assertions look at what it saw,
				// each with what is left of the time that it had: a fresh day would let a later review
				// read a record that had expired. Before, the test left them for the next to read as
				// requests that arrived.
				foreach ( $names as $index => $name ) {
					$left = $expires[ $index ] - time();
					// Deleted first: set_transient() without an expiry keeps a timeout that the test gave.
					delete_transient( $name );
					if ( false !== $kept[ $index ] && ( 0 === $expires[ $index ] || $left >= 1 ) ) {
						set_transient( $name, $kept[ $index ], 0 === $expires[ $index ] ? 0 : $left );
					}
				}
			}',
			[ TestSite::PLUGIN ]
		);
		$answer  = json_decode( TestSite::last_line( $printed ), true );
		self::assertIsArray( $answer, $printed );
		self::assertSame( $answer[2], $answer[3], 'The arrival is the moment at which the request began.' );
		self::assertSame( [ null, true ], [ $answer[0], $answer[1] ], 'It says nothing of a job confirmed after it began: ' . $printed );
	}
}
