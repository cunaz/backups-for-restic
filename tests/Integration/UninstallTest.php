<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use PHPUnit\Framework\Attributes\DependsExternal;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Tests\Support\TestSite;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * Deleting the plugin from the Plugins screen: everything it stored on the site goes, and
 * the repository stays as it is (FR-15). Runs last, because nothing of the setup is left
 * afterwards.
 */
final class UninstallTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'Run bin/install-test-tools.sh, bin/test-site.sh install and bin/test-site.sh start first.' );
		}
	}

	/**
	 * What the site's database holds of the plugin: its options, its transients and its cron events.
	 *
	 * @return list<string> Names.
	 */
	private static function stored(): array {
		$printed = TestSite::php(
			'
			global $wpdb;
			$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE \x27%backups\\\\_for\\\\_restic%\x27 ORDER BY option_name" );
			foreach ( [ "backups_for_restic_heartbeat", "backups_for_restic_tick" ] as $hook ) {
				if ( false !== wp_next_scheduled( $hook ) ) {
					$names[] = "cron:" . $hook;
				}
			}
			echo "\n", json_encode( $names );
			'
		);
		$names   = json_decode( TestSite::last_line( $printed ), true );
		self::assertIsArray( $names, $printed );
		return array_values( array_map( 'strval', $names ) );
	}

	public function test_deleting_the_plugin_is_refused_with_the_name_of_a_stored_job_that_cannot_be_read(): void {
		// Newer than every other job of the site, so that the uninstall meets them first.
		$inaccessible = '20361126T150000Z-0c3001';
		$unreadable   = '20361126T150000Z-0c3002';
		TestSite::php(
			'
			$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" );
			$container->private_dir()->ensure();
			$backup              = new BackupsForRestic\Jobs\Job( $arguments[0], BackupsForRestic\Jobs\JobType::Backup, "cli", time() - 120 );
			$backup->state       = BackupsForRestic\Jobs\JobState::Succeeded;
			$backup->finished_at = time() - 60;
			$container->jobs()->save( $backup );
			',
			[ $inaccessible ]
		);
		$folder = TestSite::private_dir() . '/jobs/' . $inaccessible;
		chmod( $folder, 0600 );
		$stored = self::stored();
		$delete = static fn (): string => TestSite::last_line(
			TestSite::php(
				'
				require_once ABSPATH . "wp-admin/includes/plugin.php";
				add_filter( "wp_die_handler", static fn () => static function ( $message ) {
					throw new RuntimeException( "refused: " . ( is_string( $message ) ? $message : "" ) );
				} );
				try {
					uninstall_plugin( $arguments[0] );
					echo "\nreturned";
				} catch ( RuntimeException $e ) {
					echo "\n", $e->getMessage();
				}
				',
				[ TestSite::PLUGIN ]
			)
		);
		try {
			if ( is_executable( $folder ) ) {
				self::markTestSkipped( 'This user bypasses directory permissions.' );
			}
			// Before: "Restore cleanup could not finish. Check the job history, database connection
			// and DROP permission.", which names neither the job nor what keeps it from being read.
			$refusal = $delete();
			self::assertStringStartsWith( 'refused: Backups for restic cannot be deleted yet: the PHP user cannot open the stored job ' . $inaccessible . '.', $refusal );
			self::assertStringContainsString( 'Give the PHP user back ownership of that folder', $refusal );
			self::assertStringContainsString( 'Where they cannot be put back, move what is in their place out of jobs/ once the job cannot be running any more, and keep that copy.', $refusal );
			self::assertStringEndsWith( 'Then retry deletion.', $refusal );
			chmod( $folder, 0700 );
			mkdir( TestSite::private_dir() . '/jobs/' . $unreadable, 0700 );
			file_put_contents( TestSite::private_dir() . '/jobs/' . $unreadable . '/job.json', '{' );
			self::assertSame( 'refused: Backups for restic cannot be deleted yet: this version cannot read the stored job ' . $unreadable . '. A newer version of the plugin may have written it: install that version, let it finish the job&#039;s cleanup, then retry deletion. If no version reads it, its document is damaged: once the job cannot be running any more, move its folder out of jobs/ in the private working directory, keep that copy, then retry deletion.', $delete() );
			// The Plugins page deletes by AJAX and shows the answer as text, which it escapes itself.
			// Before, the answer was escaped as well, and the page showed "the job&#039;s cleanup".
			$by_ajax = TestSite::last_line(
				TestSite::php(
					'
					require_once ABSPATH . "wp-admin/includes/plugin.php";
					add_filter( "wp_doing_ajax", "__return_true" );
					add_filter( "wp_die_ajax_handler", static fn () => static function ( $message ) {
						throw new RuntimeException( "refused: " . ( is_string( $message ) ? $message : "" ) );
					} );
					try {
						uninstall_plugin( $arguments[0] );
						echo "\nreturned";
					} catch ( RuntimeException $e ) {
						echo "\n", $e->getMessage();
					}
					',
					[ TestSite::PLUGIN ]
				)
			);
			self::assertSame( 'refused: Backups for restic cannot be deleted yet: this version cannot read the stored job ' . $unreadable . ". A newer version of the plugin may have written it: install that version, let it finish the job's cleanup, then retry deletion. If no version reads it, its document is damaged: once the job cannot be running any more, move its folder out of jobs/ in the private working directory, keep that copy, then retry deletion.", $by_ajax );
			self::assertSame( $stored, self::stored(), 'Options, transients and cron events stay.' );
			// WP-CLI prints the answer as text: its wp_die() handler strips tags and decodes double
			// quotes, not apostrophes. Before, `wp plugin uninstall` printed "the job&#039;s cleanup".
			// Without deleting the files, in case the uninstall went on.
			$deactivated          = true;
			[ $status, $printed ] = TestSite::wp( [ 'plugin', 'uninstall', 'backups-for-restic', '--deactivate', '--skip-delete' ] );
			self::assertSame( 1, $status, $printed );
			self::assertStringContainsString( 'Error: Backups for restic cannot be deleted yet: this version cannot read the stored job ' . $unreadable . ". A newer version of the plugin may have written it: install that version, let it finish the job's cleanup, then retry deletion.", $printed );
			self::assertStringNotContainsString( '&#039;', $printed );
		} finally {
			chmod( $folder, 0700 );
			foreach ( [ $inaccessible, $unreadable ] as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
			if ( $deactivated ?? false ) {
				[ $status, $printed ] = TestSite::wp( [ 'plugin', 'activate', 'backups-for-restic' ] );
				self::assertSame( 0, $status, $printed );
			}
		}
	}

	public function test_deleting_the_plugin_beside_a_cleanup_record_that_cannot_be_read_says_what_the_warning_says(): void {
		// Newer than every other job of the site, so that the uninstall meets it first: a binding
		// of the site's own server whose cursor is past its count, as after a change outside the
		// plugin, which the cleanup refuses as a record that cannot go on.
		$id = '20361126T150000Z-0c3003';
		TestSite::database_binding( $id, false, [ 'database_cleanup' => 3 ] );
		try {
			// By AJAX, as the Plugins page deletes, whose answer is the plain text.
			$refusal = TestSite::last_line(
				TestSite::php(
					'
					require_once ABSPATH . "wp-admin/includes/plugin.php";
					add_filter( "wp_doing_ajax", "__return_true" );
					add_filter( "wp_die_ajax_handler", static fn () => static function ( $message ) {
						throw new RuntimeException( "refused: " . ( is_string( $message ) ? $message : "" ) );
					} );
					try {
						uninstall_plugin( $arguments[0] );
						echo "\nreturned";
					} catch ( RuntimeException $e ) {
						echo "\n", $e->getMessage();
					}
					',
					[ TestSite::PLUGIN ]
				)
			);
			// Before: "the record of the private tables of the database restore … cannot be read",
			// the text of a binding that cannot be read, also for a record that can be read and no
			// longer matches its tables.
			self::assertSame( 'refused: Backups for restic cannot be deleted yet: the record of the cleanup of the private tables of the database restore ' . $id . " cannot be read or no longer matches those tables, so the plugin cannot go on removing them, and once it is deleted no record would name them. If you have an unchanged copy of that job's document, put it back, or if the witness of its exchange, the table whose name ends in _p, _a or _u, was converted to another engine, convert it back to InnoDB, and activate the plugin again: its heartbeat then removes the tables. Otherwise the warnings of that job name them: a database administrator drops by hand only those that exist and that they have verified to be this restore's. Then move the job's folder, which has its ID as its name, out of jobs/ in the private working directory, keep that copy, and retry deletion.", $refusal );
			$logged = TestSite::last_line(
				TestSite::php(
					'
					$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" );
					$job       = $container->jobs()->get( $arguments[0] );
					$entries   = null === $job ? [] : array_filter( $container->jobs()->log( $job )->read(), static fn ( array $entry ): bool => "database_cleanup_unreadable" === ( $entry["context"]["code"] ?? null ) );
					echo "\n", json_encode( array_values( array_column( $entries, "message" ) ) );
					',
					[ $id ]
				)
			);
			// Before: "its record cannot be read".
			self::assertSame( [ 'The cleanup of the database restore cannot go on: its record cannot be read or no longer matches its tables.' ], json_decode( $logged, true ) );
		} finally {
			TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
		}
	}

	public function test_deleting_the_plugin_beside_a_table_that_a_cleanup_left_says_that_the_mark_may_be_needed_after_a_drop(): void {
		// Newer than every other job of the site: a job whose cleanup left a table that is in the
		// site's database, with no binding any more.
		$id    = '20361126T150000Z-0c3004';
		$table = '_bfr_r_' . str_repeat( 'd', 32 ) . '_t0';
		TestSite::php( 'global $wpdb; $wpdb->query( "CREATE TABLE `" . $arguments[0] . "` (id INT PRIMARY KEY) ENGINE=InnoDB" );', [ $table ] );
		TestSite::database_binding(
			$id,
			false,
			[
				'database_owner' => null,
				'database_left'  => [ $table ],
			],
			'succeeded'
		);
		try {
			$refusal = TestSite::last_line(
				TestSite::php(
					'
					require_once ABSPATH . "wp-admin/includes/plugin.php";
					add_filter( "wp_doing_ajax", "__return_true" );
					add_filter( "wp_die_ajax_handler", static fn () => static function ( $message ) {
						throw new RuntimeException( "refused: " . ( is_string( $message ) ? $message : "" ) );
					} );
					try {
						uninstall_plugin( $arguments[0] );
						echo "\nreturned";
					} catch ( RuntimeException $e ) {
						echo "\n", $e->getMessage();
					}
					',
					[ TestSite::PLUGIN ]
				)
			);
			self::assertStringStartsWith( 'refused: Backups for restic cannot be deleted yet: private tables that the cleanup of the database restore ' . $id . " left are still in the database, or the site's database account may not see whether they are.", $refusal );
			// Before, it said to drop them or to mark those that are kept, and with grants on single
			// tables an administrator who dropped them met the same refusal again.
			self::assertStringEndsWith( "Drop by hand only those that you have verified to be this restore's copies, and mark the tables there as taken care of if you keep them; where the site's database account may not see them, the mark is needed also after you dropped them. Then retry deletion.", $refusal );
		} finally {
			TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			TestSite::php( 'global $wpdb; $wpdb->query( "DROP TABLE IF EXISTS `" . $arguments[0] . "`" );', [ $table ] );
		}
	}

	#[DependsExternal( WordPressSiteTest::class, 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_deleting_the_plugin_on_an_older_php_is_refused_and_removes_nothing(): void {
		$copy = TempDir::create( 'uninstall-older-php' );
		try {
			// The branch for a PHP before 8.3, as such a PHP runs it: the main file has kept the
			// plugin inert, and WordPress deletes the plugin once this file returns.
			$source = str_replace( 'PHP_VERSION', "'8.2.29'", (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' ) );
			file_put_contents( $copy . '/uninstall.php', $source );
			$stored = self::stored();
			$output = TestSite::php(
				'
				define( "WP_UNINSTALL_PLUGIN", "backups-for-restic/backups-for-restic.php" );
				add_filter( "wp_die_handler", static fn () => static function ( $message ) {
					throw new RuntimeException( "refused: " . ( is_string( $message ) ? $message : "" ) );
				} );
				try {
					include $arguments[0];
					echo "\nreturned";
				} catch ( RuntimeException $e ) {
					echo "\n", $e->getMessage();
				}
				',
				[ $copy . '/uninstall.php' ]
			);
			self::assertStringStartsWith( 'refused: Switch back to PHP 8.3 or later before deleting', TestSite::last_line( $output ), $output );
			self::assertSame( $stored, self::stored(), 'Options, transients and cron events stay.' );
			self::assertDirectoryExists( TestSite::private_dir() . '/jobs' );
		} finally {
			TempDir::remove( $copy );
		}
	}

	#[DependsExternal( WordPressSiteTest::class, 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_uninstalling_removes_what_the_plugin_stored_and_leaves_the_repository(): void {
		TestSite::idle( 600 );
		$snapshots = TestSite::restic()->must( [ 'snapshots', '--json', '--no-lock' ] );
		// The record of the site's requests to itself, every part of it, as a site may hold it.
		TestSite::php( 'foreach ( [ "backups_for_restic_chain", "backups_for_restic_chained", "backups_for_restic_unchained", "backups_for_restic_asked", "backups_for_restic_entry", "backups_for_restic_probe" ] as $name ) { set_transient( $name, "1795979648.000000", DAY_IN_SECONDS ); }' );
		$stored = self::stored();
		foreach ( [ 'backups_for_restic_settings', 'backups_for_restic_secrets', 'backups_for_restic_state', 'cron:backups_for_restic_heartbeat', '_transient_backups_for_restic_asked', '_transient_backups_for_restic_entry', '_transient_backups_for_restic_probe' ] as $name ) {
			self::assertContains( $name, $stored );
		}
		self::assertDirectoryExists( TestSite::private_dir() . '/jobs' );
		// A staged restore that nobody removed: uninstalling takes it along.
		$staged = TestSite::private_dir() . '/restores/20270115T030000Z-abcdef/files/var/www';
		self::assertTrue( is_dir( $staged ) || mkdir( $staged, 0700, true ) );
		file_put_contents( $staged . '/index.php', '<?php // A restored file.' );

		$foreign = TempDir::create( 'uninstall-foreign' );
		mkdir( $foreign . '/jobs' );
		file_put_contents( $foreign . '/jobs/owner.txt', 'another application' );
		$unknown = TestSite::private_dir() . '/jobs/20370115T030000Z-ffffff';
		mkdir( $unknown );
		file_put_contents( $unknown . '/job.json', '{"schema":9999}' );
		try {
			// The previous directory still holds job ownership, even after a filter moves new jobs.
			$blocked = TestSite::php(
				'
				require_once ABSPATH . "wp-admin/includes/plugin.php";
				add_filter( "backups_for_restic_private_dir", static fn () => $arguments[1], PHP_INT_MAX );
				add_filter( "wp_die_handler", static fn () => static function () { throw new RuntimeException( "cleanup-deferred" ); } );
				try { uninstall_plugin( $arguments[0] ); } catch ( RuntimeException $e ) { echo $e->getMessage(); }
				',
				[ TestSite::PLUGIN, $foreign ]
			);
			self::assertStringContainsString( 'cleanup-deferred', $blocked );
			self::assertFileExists( $unknown . '/job.json' );
			self::assertContains( 'backups_for_restic_secrets', self::stored() );
			unlink( $unknown . '/job.json' );
			rmdir( $unknown );

			// The previous directory owns a real private InnoDB table from an interrupted rehearsal.
			$ledger = TestSite::last_line(
				TestSite::php(
					'
					global $wpdb;
					$store = (new BackupsForRestic\WordPress\Container(WP_PLUGIN_DIR . "/" . $arguments[0]))->jobs();
					$sql = new BackupsForRestic\Database\Restore\MysqliConnection($wpdb->dbh);
					$token = bin2hex(random_bytes(16));
					$digest = hash("sha256", $token);
					$owned = new BackupsForRestic\Database\Restore\OwnedTables($sql, $wpdb->prefix, $digest, $token);
					$binding = ["site" => home_url(), "path" => "/database", "prefix" => $wpdb->prefix,
						"fingerprint" => $digest, "count" => 0, "token" => $token];
					$job = $store->create(BackupsForRestic\Jobs\JobType::Restore, "cli", time(), ["database_binding" => $binding]);
					$job->state = BackupsForRestic\Jobs\JobState::Failed;
					$store->save($job);
					$sql->execute("CREATE TABLE " . $owned->progress() . " (id INT) ENGINE=InnoDB COMMENT=" .
						BackupsForRestic\Database\Dump\SqlFormatter::value($owned->owner, BackupsForRestic\Database\Dump\SqlFormatter::TEXT));
					echo "\n", $owned->progress();
					',
					[ TestSite::PLUGIN ]
				)
			);
			self::assertMatchesRegularExpression( '/\A_bfr_r_[0-9a-f]{32}_p\z/', $ledger );

			// What the Plugins screen does on "Delete", without removing the plugin's own files.
			TestSite::php(
				'
				require_once ABSPATH . "wp-admin/includes/plugin.php";
				deactivate_plugins( $arguments[0] );
				add_filter( "backups_for_restic_private_dir", static fn () => $arguments[1], PHP_INT_MAX );
				uninstall_plugin( $arguments[0] );
				',
				[ TestSite::PLUGIN, $foreign ]
			);

			self::assertSame( [], self::stored(), 'No option, transient or cron event of the plugin is left.' );
			self::assertDirectoryDoesNotExist( TestSite::private_dir(), 'The private directory held nothing but the plugin\'s files.' );
			self::assertSame( [ '.', '..', 'jobs' ], scandir( $foreign ) );
			self::assertSame( 'another application', file_get_contents( $foreign . '/jobs/owner.txt' ) );
			self::assertSame(
				'0',
				TestSite::last_line( TestSite::php( 'global $wpdb; echo "\n", $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s", $arguments[0]));', [ $ledger ] ) )
			);
			self::assertSame( $snapshots, TestSite::restic()->must( [ 'snapshots', '--json', '--no-lock' ] ), 'The repository is not touched.' );
			self::assertStringContainsString( 'no errors were found', TestSite::restic()->must( [ 'check' ] ) );
		} finally {
			TempDir::remove( $foreign );
			TempDir::remove( $unknown );
			TestSite::plugin( true );
		}

		// Activated again, the plugin starts from nothing.
		[ $status, $dashboard, $raw ] = TestSite::api( 'GET', '/status' );
		self::assertSame( 200, $status, $raw );
		self::assertFalse( $dashboard['setup_completed'] ?? null, $raw );
		self::assertSame( '', $dashboard['repository']['host'] ?? null, $raw );
		$stored = self::stored();
		self::assertNotContains( 'backups_for_restic_secrets', $stored, 'No secret comes back by itself.' );
		self::assertNotContains( 'backups_for_restic_settings', $stored, 'Settings are stored when something is saved.' );
	}
}
