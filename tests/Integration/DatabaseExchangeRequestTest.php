<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\DependsExternal;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\TestSite;

/**
 * The requests that run a live database exchange on a real WordPress (ADR 0043). A plugin of
 * the generation that is live writes an option and schedules an event of its own after every
 * tick of this plugin and writes an option at the end of every request: whatever of it reaches
 * the generation that an exchange brings live came from a request that held the other
 * generation's plugins after the exchange. Each kind of request that may run the exchange is
 * shown: WP-Cron, a tick of the admin page with the job's control token, and the plugin's
 * WP-CLI command; and that another copy of this plugin which a list names stays inactive.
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

	/** Whether this class gave the site's account PROCESS, which the exchange needs. */
	private static bool $granted = false;

	/** Loopback chaining as the site had it. */
	private static string $chaining = 'auto';

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'Run bin/install-test-tools.sh, bin/test-site.sh install and bin/test-site.sh start first.' );
		}
		$root = self::root();
		if ( null === $root || str_contains( strtolower( $root->rows( 'SELECT VERSION() AS version' )[0]['version'] ?? '' ), 'mariadb' ) ) {
			self::markTestSkipped( 'The live exchange needs MySQL; MariaDB has the manual procedure.' );
		}
		$grants = implode( "\n", array_column( $root->rows( 'SHOW GRANTS FOR ' . self::ACCOUNT[1] ), 'Grants for bfr_site@%' ) );
		if ( ! str_contains( $grants, 'PROCESS' ) ) {
			// The exchange lists the sessions of the account with the dictionary's help.
			$root->execute( 'GRANT PROCESS ON *.* TO ' . implode( ', ', self::ACCOUNT ) );
			self::$granted = true;
		}
	}

	public static function tearDownAfterClass(): void {
		if ( ! TestSite::available() ) {
			return;
		}
		TestSite::php(
			'require_once ABSPATH . "wp-admin/includes/plugin.php"; deactivate_plugins( $arguments, true );',
			[ self::EARLIER . '/' . self::EARLIER . '.php', self::RESTORED . '/' . self::RESTORED . '.php' ]
		);
		self::forget_plugins();
		foreach ( [ self::EARLIER, self::RESTORED, dirname( self::COPY ), dirname( self::RENAMED ) ] as $folder ) {
			TempDir::remove( TestSite::root() . '/wp-content/plugins/' . $folder );
		}
		self::settings( self::$chaining );
		foreach ( (array) glob( TestSite::private_dir() . '/restores/*', GLOB_ONLYDIR ) as $staging ) {
			TempDir::remove( (string) $staging );
		}
		self::remove_generations();
		if ( self::$granted ) {
			self::root()?->execute( 'REVOKE PROCESS ON *.* FROM ' . implode( ', ', self::ACCOUNT ) );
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

	/** Messages of a job's log. */
	private static function messages( string $id ): string {
		return TestSite::job_log( $id );
	}

	/**
	 * A backup made before the earlier site's plugin was activated, and its database rehearsal.
	 *
	 * @return array{snapshot:string,restore:string}
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site(): array {
		TestSite::idle( 600 );
		[ , $settings ] = TestSite::api( 'GET', '/settings' );
		self::$chaining = (string) ( $settings['values']['advanced.loopback_chaining'] ?? 'auto' );
		self::write_plugin( self::EARLIER );
		// A run before may have left them; the backup is of a site without them.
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
		$restore = TestSite::wait_for( (string) $started['job']['id'], 1800 );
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
		$restore   = $setup['restore'];
		[ $apply ] = self::confirm( '/restores/' . $restore . '/database/apply', '/restores/' . $restore . '/database/plan' );
		$job       = self::drive( $apply, 1800 );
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
		[ $undo, $control ] = self::confirm( '/database-changes/' . $applied['apply'] . '/undo', '/database-changes/' . $applied['apply'] . '/undo-plan' );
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
		self::assertSame(
			[
				'options' => [],
				'event'   => false,
			],
			self::traces( 'wp_options', self::RESTORED ),
			'Nothing of the restored site\'s plugin reached the earlier generation.'
		);
		self::settings( self::$chaining );
	}

	/**
	 * The plugin's WP-CLI command. A run that started before maintenance puts the site into it,
	 * says why it cannot go on and ends; a run that starts in maintenance runs the exchange.
	 *
	 * @param array{snapshot:string,restore:string} $setup Backup and rehearsal.
	 * @return string The second apply.
	 */
	#[Depends( 'test_a_backup_and_its_rehearsal_without_the_plugin_of_the_earlier_site' )]
	#[Depends( 'test_an_undo_runs_its_exchange_in_a_tick_of_the_page_with_its_control_token' )]
	public function test_a_wp_cli_run_that_started_before_maintenance_leaves_the_exchange_to_one_that_starts_in_it( array $setup ): string {
		self::settings( 'off' );
		try {
			[ $apply ]          = self::confirm( '/restores/' . $setup['restore'] . '/database/apply', '/restores/' . $setup['restore'] . '/database/plan' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertStringContainsString( 'This process started before maintenance and loaded the other plugins, so it does not run the exchange.', $printed );
			$waiting = TestSite::job_document( $apply );
			self::assertSame( 'running', $waiting['state'], $printed );
			self::assertSame( 'swapping_database', $waiting['step'] );
			self::assertFileExists( TestSite::root() . '/.maintenance' );
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertStringNotContainsString( 'does not run the exchange', $printed );
			$job = TestSite::job_document( $apply );
			self::assertSame( 'succeeded', $job['state'], $printed );
		} finally {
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
	#[Depends( 'test_a_wp_cli_run_that_started_before_maintenance_leaves_the_exchange_to_one_that_starts_in_it' )]
	public function test_an_undo_leaves_other_copies_of_this_plugin_that_the_earlier_list_names_inactive( string $apply ): void {
		$plugins = TestSite::root() . '/wp-content/plugins';
		$copy    = TempDir::create( 'plugin-copy' );
		try {
			exec( 'git -C ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' archive HEAD backups-for-restic.php src | tar -x -C ' . escapeshellarg( $copy ), $output, $status );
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
		TestSite::php( 'require_once ABSPATH . "wp-admin/includes/plugin.php"; deactivate_plugins( "hello.php", true );' );
	}
}
