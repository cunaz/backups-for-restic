<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\DependsExternal;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Storage\PrivateDirectory;
use BackupsForRestic\Tests\Support\StagedTree;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\TestSite;

/**
 * The restore job on a real site (ADR 0037): started through the REST API, driven by cron,
 * it puts a directory of a snapshot into its staging directory. Runs on the site and
 * repository that WordPressSiteTest set up.
 */
final class RestoreJobTest extends TestCase {

	private const string SETUP = 'test_setup_and_backup_through_wp_cron_restore_with_restic';

	private const string FILE = 'restore-job.bin';

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'Run bin/install-test-tools.sh, bin/test-site.sh install and bin/test-site.sh start first.' );
		}
	}

	public static function tearDownAfterClass(): void {
		if ( TestSite::available() ) {
			TestSite::remove_upload( self::FILE );
			// Staging expires after a day; the tests remove at once what they staged.
			foreach ( (array) glob( TestSite::private_dir() . '/restores/*', GLOB_ONLYDIR ) as $staging ) {
				TempDir::remove( (string) $staging );
			}
		}
	}

	/**
	 * The directory of the uploads fixture, as snapshots name it.
	 */
	private static function fixture(): string {
		return TestSite::root() . '/wp-content/uploads/fixture';
	}

	/**
	 * IDs of the jobs that the list shows.
	 *
	 * @return list<string>
	 */
	private static function known(): array {
		[ $status, $list, $raw ] = TestSite::api( 'GET', '/jobs' );
		self::assertSame( 200, $status, $raw );
		return array_values( array_map( 'strval', array_column( $list['jobs'] ?? [], 'id' ) ) );
	}

	/**
	 * Backs up the site with one more file in the uploads fixture.
	 *
	 * @return string ID of the snapshot.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_backup_for_the_restore(): string {
		TestSite::idle( 600 );
		TestSite::add_upload( self::FILE, 8 );
		$job = TestSite::wait_for( TestSite::start(), 1800 );
		self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ) );
		TestSite::idle( 600 );
		$snapshot = (string) ( $job['result']['snapshot'] ?? '' );
		self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $snapshot );
		return $snapshot;
	}

	#[Depends( 'test_a_backup_for_the_restore' )]
	public function test_invalid_restore_requests_are_refused_with_a_code( string $snapshot ): void {
		$requests = [
			'backups_for_restic_invalid_snapshot'      => [
				[ 'type' => 'restore' ],
				[
					'type'     => 'restore',
					'snapshot' => substr( $snapshot, 0, 8 ),
				],
				[
					'type'     => 'restore',
					'snapshot' => '../' . substr( $snapshot, 3 ),
				],
			],
			'backups_for_restic_invalid_fresh_install' => [
				[
					'type'          => 'restore',
					'snapshot'      => $snapshot,
					'fresh_install' => true,
				],
				[
					'type'             => 'restore',
					'snapshot'         => $snapshot,
					'fresh_install'    => true,
					'database_preview' => true,
					'paths'            => [ '/' ],
				],
			],
			'backups_for_restic_invalid_paths'         => [
				[
					'type'     => 'restore',
					'snapshot' => $snapshot,
					'paths'    => 'wp-content',
				],
				[
					'type'     => 'restore',
					'snapshot' => $snapshot,
					'paths'    => [],
				],
				[
					'type'     => 'restore',
					'snapshot' => $snapshot,
					'paths'    => [ self::fixture() . '/../../../wp-config.php' ],
				],
			],
		];
		$known    = self::known();
		foreach ( $requests as $code => $bodies ) {
			foreach ( $bodies as $body ) {
				[ $status, $error, $raw ] = TestSite::api( 'POST', '/jobs', $body );
				self::assertSame( 400, $status, $raw );
				self::assertSame( $code, $error['code'] ?? null, $raw );
			}
		}
		self::assertSame( $known, self::known(), 'A refused request creates no job.' );
	}

	#[Depends( 'test_a_backup_for_the_restore' )]
	public function test_a_restore_job_stages_one_directory_with_identical_bytes( string $snapshot ): void {
		TestSite::idle( 600 );
		[ $status, $started, $raw ] = TestSite::api(
			'POST',
			'/jobs',
			[
				'type'     => 'restore',
				'snapshot' => $snapshot,
				'paths'    => [ self::fixture() ],
			]
		);
		self::assertSame( 201, $status, $raw );
		self::assertSame( 'restore', $started['job']['type'] ?? null, $raw );
		$job = TestSite::wait_for( (string) $started['job']['id'], 1800 );

		self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ) );
		self::assertSame( 'restores/' . $job['id'], $job['result']['staging'] ?? null );
		self::assertSame( 100, $job['progress']['percent'] ?? null );
		$staging = TestSite::private_dir() . '/restores/' . $job['id'];
		// Staging is owner-only; StagedTree takes the modes from the report and checks that.
		self::assertSame( TempDir::describe( self::fixture() ), StagedTree::describe( $staging . '/files', self::fixture(), $staging ) );
		self::assertFileEquals( self::fixture() . '/' . self::FILE, $staging . '/files' . self::fixture() . '/' . self::FILE );
		self::assertGreaterThan( 0, $job['result']['files'] ?? 0 );
		self::assertFileExists( $staging . '/entries.jsonl' );
		self::assertFileDoesNotExist( $staging . '/files' . TestSite::root() . '/wp-config.php', 'Only the selected directory is staged.' );
		self::assertDirectoryDoesNotExist( TestSite::private_dir() . '/jobs/' . $job['id'] . '/restore' );
		// A heartbeat may have started the forget that follows a backup; it holds a lock of its own.
		TestSite::idle( 600 );
		self::assertSame( '', trim( TestSite::restic()->must( [ 'list', 'locks', '--no-lock' ] ) ), 'The restore released its lock.' );

		// What is staged is as private as the rest of the directory.
		$handle = curl_init( TestSite::url() . '/wp-content/' . PrivateDirectory::NAME . '/restores/' . $job['id'] . '/entries.jsonl' );
		curl_setopt_array(
			$handle,
			[
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 10,
			]
		);
		curl_exec( $handle );
		self::assertSame( 403, curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ) );
	}

	/**
	 * Rehearses the database of the backup.
	 *
	 * @return string ID of the restore job, whose staging the review reads.
	 */
	#[Depends( 'test_a_backup_for_the_restore' )]
	public function test_a_database_preview_verifies_the_dump_and_removes_its_private_tables( string $snapshot ): string {
		TestSite::idle( 600 );
		$db = MysqliConnection::connect( MysqliConnection::environment( 'BFR_DB_NAME', 'bfr_site' ) );
		self::assertNotNull( $db );
		$before                     = $db->rows( 'SELECT ID, post_title FROM wp_posts ORDER BY ID' );
		[ $status, $started, $raw ] = TestSite::api(
			'POST',
			'/jobs',
			[
				'type'             => 'restore',
				'snapshot'         => $snapshot,
				'paths'            => [ TestSite::private_dir() . '/spool/database' ],
				'database_preview' => true,
			]
		);
		self::assertSame( 201, $status, $raw );
		$job = TestSite::wait_for( (string) $started['job']['id'], 1800 );
		self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ) );
		self::assertGreaterThan( 0, $job['result']['database_tables'] );
		self::assertGreaterThan( 0, $job['result']['database_rows'] );
		$report = json_decode( (string) file_get_contents( TestSite::private_dir() . '/' . $job['result']['database_report'] ), true, flags: JSON_THROW_ON_ERROR );
		self::assertSame( $snapshot, $report['snapshot'] );
		self::assertContains( 'wp_options', array_column( $report['tables'], 'name' ) );
		self::assertSame( [], $db->rows( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_COMMENT LIKE 'backups-for-restic-restore/1:%'" ) );
		self::assertSame( $before, $db->rows( 'SELECT ID, post_title FROM wp_posts ORDER BY ID' ) );
		// The report holds the backup's role map and active plugins for the review, as stored.
		$roles = TestSite::php( 'echo serialize( get_option( "wp_user_roles" ) );' );
		self::assertSame( TestSite::last_line( $roles ), base64_decode( (string) $report['wordpress_state']['user_roles'], true ) );
		self::assertContains( 'backups-for-restic/backups-for-restic.php', unserialize( (string) base64_decode( (string) $report['wordpress_state']['active_plugins'], true ) ) );
		return (string) $started['job']['id'];
	}

	/**
	 * The review of the rehearsed database says what the exchange keeps from the site and how
	 * the backup differs from it, here as in the finding: a capability added to the subscriber
	 * role and a plugin activated after the backup. Nothing is applied.
	 *
	 * @param string $restore Restore job with the rehearsal.
	 */
	#[Depends( 'test_a_database_preview_verifies_the_dump_and_removes_its_private_tables' )]
	public function test_the_database_review_shows_the_roles_and_plugins_that_the_backup_brings_back( string $restore ): void {
		$directory = TestSite::root() . '/wp-content/plugins/bfr-activated-later';
		$later     = 'bfr-activated-later/bfr-activated-later.php';
		mkdir( $directory );
		file_put_contents( $directory . '/bfr-activated-later.php', "<?php\n/**\n * Plugin Name: Activated after the backup\n */\n" );
		$change = '
			require_once ABSPATH . "wp-admin/includes/plugin.php";
			if ( "1" === $arguments[1] ) {
				$activated = activate_plugin( $arguments[0] );
				if ( is_wp_error( $activated ) ) {
					fwrite( STDERR, $activated->get_error_message() );
					exit( 1 );
				}
				get_role( "subscriber" )->add_cap( "manage_options" );
				get_role( "subscriber" )->add_cap( "edit_users" );
			} else {
				deactivate_plugins( $arguments[0], true );
				get_role( "subscriber" )->remove_cap( "manage_options" );
				get_role( "subscriber" )->remove_cap( "edit_users" );
			}
		';
		try {
			TestSite::php( $change, [ $later, '1' ] );
			[ $status, $review, $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan' );
			self::assertSame( 200, $status, $raw );
			self::assertArrayNotHasKey( 'preserve_admin', $review );
			self::assertSame( [ 'site_address', 'database_version', 'cron_lock', 'plugin_data', 'administrator' ], $review['kept'] );
			self::assertSame( [ 'roles', 'active_plugins', 'scheduled_events' ], $review['restored'] );
			self::assertSame(
				[
					'entry' => 'backups-for-restic/backups-for-restic.php',
					'added' => false,
				],
				$review['plugin']
			);
			self::assertContains(
				[
					'plugin' => $later,
					'file'   => true,
				],
				$review['plugins']['deactivated']['entries']
			);
			$subscriber = array_values( array_filter( $review['roles']['entries'], static fn ( array $role ): bool => 'subscriber' === $role['role'] ) );
			self::assertCount( 1, $subscriber, $raw );
			self::assertSame( 'changed', $subscriber[0]['change'] );
			self::assertSame( [ 'edit_users', 'manage_options' ], $subscriber[0]['removed']['entries'] );
			self::assertSame( [], $subscriber[0]['denials_added']['entries'] );
			self::assertTrue( $review['roles']['readable'] );
			self::assertTrue( $review['plugins']['readable'] );
			self::assertSame( [], $review['missing_capabilities'] );
			self::assertNotContains( 'database_admin_capabilities', $review['blockers'] );
			self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $review['digest'] );
			// A role map that WordPress reads, with a field that it never writes: the review does
			// not compare it, lists every role of the backup, and does not refuse for it.
			$saved = TestSite::last_line( TestSite::php( 'echo base64_encode( serialize( get_option( "wp_user_roles" ) ) );' ) );
			try {
				TestSite::php( '$roles = get_option( "wp_user_roles" ); $roles["subscriber"]["note"] = "x"; update_option( "wp_user_roles", $roles );' );
				self::assertSame( 'yes', TestSite::last_line( TestSite::php( 'echo get_role( "subscriber" )->has_cap( "manage_options" ) ? "yes" : "no";' ) ), 'WordPress reads the role map.' );
				[ $status, $unread, $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan' );
				self::assertSame( 200, $status, $raw );
				self::assertFalse( $unread['roles']['readable'] );
				self::assertNotContains( 'database_roles_invalid', $unread['blockers'] );
				self::assertContains( 'subscriber', array_column( $unread['roles']['entries'], 'role' ) );
				self::assertSame( [ 'added' ], array_values( array_unique( array_column( $unread['roles']['entries'], 'change' ) ) ) );
				self::assertNotSame( $review['digest'], $unread['digest'] );
			} finally {
				TestSite::php( 'update_option( "wp_user_roles", unserialize( base64_decode( $arguments[0] ) ) );', [ $saved ] );
			}
		} finally {
			TestSite::php( $change, [ $later, '0' ] );
			unlink( $directory . '/bfr-activated-later.php' );
			rmdir( $directory );
		}
	}

	/**
	 * The check of the confirming account fails closed in both directions. A capability that only
	 * a filter grants, here one of a must-use plugin, lets WordPress admit the account, but under
	 * the backup's roles as stored it counts as missing; a plugin that the backup starts is not
	 * loaded at the review at all, so its filters cannot count either. A capability that a filter
	 * of the running site takes away makes WordPress's own answer refuse the account, although the
	 * roles as stored still give it.
	 *
	 * @param string $restore Restore job with the rehearsal.
	 */
	#[Depends( 'test_a_database_preview_verifies_the_dump_and_removes_its_private_tables' )]
	public function test_the_review_counts_no_capability_that_only_a_filter_grants_and_refuses_one_that_a_filter_takes_away( string $restore ): void {
		$plugins = TestSite::root() . '/wp-content/mu-plugins';
		$filter  = $plugins . '/bfr-capability-filter.php';
		$away    = $plugins . '/bfr-capability-taken-away';
		$editor  = TestSite::user( 'bfr-filtered-editor', 'editor' );
		file_put_contents(
			$filter,
			'<?php
			add_filter(
				"user_has_cap",
				static function ( array $allcaps, array $caps, array $args, WP_User $user ): array {
					if ( "bfr-filtered-editor" === $user->user_login ) {
						foreach ( [ "manage_options", "edit_users", "promote_users", "update_core" ] as $capability ) {
							$allcaps[ $capability ] = true;
						}
					}
					if ( "admin" === $user->user_login && is_file( ' . var_export( $away, true ) . ' ) ) {
						$allcaps["promote_users"] = false;
					}
					return $allcaps;
				},
				10,
				4
			);'
		);
		try {
			[ $status, $granted, $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan', null, $editor );
			self::assertSame( 200, $status, $raw );
			self::assertNotContains( 'database_account', $granted['blockers'], 'WordPress gives the editor every capability through the filter.' );
			self::assertContains( 'database_admin_capabilities', $granted['blockers'], $raw );
			self::assertSame( [ 'manage_options', 'edit_users', 'promote_users', 'update_core' ], $granted['missing_capabilities'] );
			self::assertFalse( $granted['applicable'] );
			touch( $away );
			[ $status, $taken, $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan' );
			self::assertSame( 200, $status, $raw );
			self::assertContains( 'database_account', $taken['blockers'], $raw );
			self::assertSame( [], $taken['missing_capabilities'], 'Under the roles as stored, the administrator keeps every capability.' );
			self::assertFalse( $taken['applicable'] );
		} finally {
			unlink( $filter );
			if ( is_file( $away ) ) {
				unlink( $away );
			}
			TestSite::php( 'require_once ABSPATH . "wp-admin/includes/user.php"; wp_delete_user( get_user_by( "login", "bfr-filtered-editor" )->ID );' );
		}
	}

	/**
	 * The confirmation of a live database apply for the rehearsal of a snapshot that holds no
	 * database dump, which no review could give a token: the route answers what the review route
	 * answers for that restore. Before, it refused the missing token first, with
	 * database_exchange_changed, as if a review had changed.
	 *
	 * @param string $snapshot A snapshot with the database; the test makes one without.
	 */
	#[Depends( 'test_a_backup_for_the_restore' )]
	public function test_the_apply_route_answers_what_the_review_answers_for_a_snapshot_without_a_database( string $snapshot ): void {
		TestSite::idle( 600 );
		[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'backup.database.enabled' => false ] ] );
		self::assertSame( 200, $status, $raw );
		try {
			$backup = TestSite::wait_for( TestSite::start(), 1800 );
		} finally {
			[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'backup.database.enabled' => true ] ] );
			self::assertSame( 200, $status, $raw );
		}
		self::assertSame( 'succeeded', $backup['state'], (string) json_encode( $backup['error'] ) );
		self::assertNotSame( $snapshot, $backup['result']['snapshot'] );
		TestSite::idle( 600 );
		[ $status, $started, $raw ] = TestSite::api(
			'POST',
			'/jobs',
			[
				'type'             => 'restore',
				'snapshot'         => (string) $backup['result']['snapshot'],
				'paths'            => [ self::fixture() . '/' . self::FILE ],
				'database_preview' => true,
			]
		);
		self::assertSame( 201, $status, $raw );
		$restore = (string) $started['job']['id'];
		self::assertSame( 'failed', TestSite::wait_for( $restore, 1800 )['state'] );
		[ $reviewed, $review, $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan' );
		self::assertSame( 409, $reviewed, $raw );
		self::assertNotSame( 'backups_for_restic_database_exchange_changed', $review['code'] ?? null, $raw );
		foreach ( [
			[],
			[ 'digest' => str_repeat( 'a', 64 ) ],
			[
				'digest'       => str_repeat( 'a', 64 ),
				'review_token' => 'not-a-token',
			],
		] as $partial ) {
			[ $status, $refused, $raw ] = TestSite::api(
				'POST',
				'/restores/' . $restore . '/database/apply',
				[
					'reviewed'      => true,
					'site_url'      => TestSite::url(),
					'user_password' => TestSite::ADMIN_PASSWORD,
				] + $partial
			);
			self::assertSame( $reviewed, $status, $raw );
			self::assertSame( $review['code'] ?? null, $refused['code'] ?? null, $raw );
			self::assertSame( $review['message'] ?? null, $refused['message'] ?? null, $raw );
		}
		// The shape of the confirmation is still checked first.
		[ $status, $refused, $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/apply', [ 'reviewed' => true ] );
		self::assertSame( 400, $status, $raw );
		self::assertSame( 'backups_for_restic_live_confirmation', $refused['code'] ?? null, $raw );
	}

	/**
	 * After an exchange the generation that is live keeps its own scheduled events. WordPress
	 * reads them from the database again, and the heartbeat is scheduled if they lack it, as the
	 * events of a backup made before this plugin was installed do. The same holds for roles.
	 */
	public function test_after_an_exchange_wordpress_reads_the_live_events_and_roles_and_schedules_the_heartbeat(): void {
		$printed = TestSite::php(
			'
			global $wpdb;
			$read   = static fn ( string $name ) => $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name ) );
			$write  = static fn ( string $name, string $value ) => $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s", $value, $name ) );
			$hook   = \BackupsForRestic\WordPress\Cron::HEARTBEAT;
			$events = (string) $read( "cron" );
			$roles  = (string) $read( $wpdb->prefix . "user_roles" );
			$before = false !== wp_next_scheduled( $hook ) && wp_roles()->is_role( "administrator" );
			// RENAME TABLE replaces the tables under WordPress, whose cache keeps the old values:
			// the events of a backup without this plugin, and roles with one more role.
			$write( "cron", serialize( [ time() + 3600 => [ "bfr_backup_event" => [ md5( serialize( [] ) ) => [ "schedule" => false, "args" => [] ] ] ], "version" => 2 ] ) );
			$write( $wpdb->prefix . "user_roles", serialize( get_option( $wpdb->prefix . "user_roles" ) + [ "bfr_restored" => [ "name" => "Restored", "capabilities" => [ "read" => true ] ] ] ) );
			$cached = false !== wp_next_scheduled( $hook ) && ! wp_roles()->is_role( "bfr_restored" );
			\BackupsForRestic\WordPress\Container::after_exchange();
			$hooks = [];
			foreach ( (array) maybe_unserialize( (string) $read( "cron" ) ) as $at ) {
				$hooks = array_merge( $hooks, is_array( $at ) ? array_keys( $at ) : [] );
			}
			$after = [ wp_roles()->is_role( "bfr_restored" ), false !== wp_next_scheduled( $hook ) ];
			$write( "cron", $events );
			$write( $wpdb->prefix . "user_roles", $roles );
			wp_cache_flush();
			echo json_encode( [ "before" => $before, "cached" => $cached, "after" => $after, "stored" => $hooks ] );
			'
		);
		$result  = json_decode( TestSite::last_line( $printed ), true, flags: JSON_THROW_ON_ERROR );
		self::assertTrue( $result['before'], $printed );
		self::assertTrue( $result['cached'], 'Until the refresh, the request still has the replaced values.' );
		self::assertSame( [ true, true ], $result['after'] );
		$stored = $result['stored'];
		self::assertIsArray( $stored, $printed );
		sort( $stored, SORT_STRING );
		self::assertSame( [ 'backups_for_restic_heartbeat', 'bfr_backup_event' ], $stored );
	}

	/**
	 * A review or a confirmation of a database restore that fails without a refusal of its own
	 * says so, with texts that point to no log: a review has no job. One whose failure has a code
	 * of its own keeps it.
	 *
	 * @param string $restore Restore job with the rehearsal.
	 */
	#[Depends( 'test_a_database_preview_verifies_the_dump_and_removes_its_private_tables' )]
	public function test_a_database_review_or_confirmation_that_fails_says_so_and_points_to_no_log( string $restore ): void {
		$binding = '20261128T120000Z-0d2801';
		$report  = json_decode( (string) file_get_contents( TestSite::private_dir() . '/restores/' . $restore . '/database-preview.json' ), true, flags: JSON_THROW_ON_ERROR );
		$staged  = TestSite::private_dir() . '/restores/' . $restore . '/files' . $report['source_directory'] . '/manifest.json';
		$saved   = (string) file_get_contents( $staged );
		$answers = static function ( string $output ): array {
			$answers = json_decode( TestSite::last_line( $output ), true, flags: JSON_THROW_ON_ERROR );
			self::assertIsArray( $answers, $output );
			return $answers;
		};
		// What the review and the confirmation answer in one request: the first review while the
		// database connection works, so that WordPress and the plugin have read their options;
		// then, while the plugin's own connection is broken or the staged manifest damaged, the
		// review again, and the confirmation of the first review where it is asked for.
		$script = '
			wp_set_current_user( 1 );
			$route  = "/backups-for-restic/v1/restores/" . $arguments[0] . "/database";
			$answer = static function ( WP_REST_Response $response ): array {
				$data = $response->get_data();
				return [ $response->get_status(), $data["code"] ?? null, ( $data["message"] ?? "" ) . " " . ( $data["data"]["hint"] ?? "" ) ];
			};
			$review = static fn (): WP_REST_Response => rest_do_request( new WP_REST_Request( "POST", $route . "/plan" ) );
			$first  = $review();
			$plan   = $first->get_data();
			$broken = [ [ ...$answer( $first ), true === ( $plan["applicable"] ?? null ) && is_string( $plan["review_token"] ?? null ), wp_json_encode( [ "blockers" => $plan["blockers"] ?? null, "missing_privileges" => $plan["missing_privileges"] ?? null ] ) ] ];
			if ( "connection" === $arguments[1] ) {
				global $wpdb;
				$host         = $wpdb->dbhost;
				$handle       = $wpdb->dbh;
				$wpdb->dbhost = "127.0.0.1:1";
				$wpdb->dbh    = mysqli_init();
				// The review takes this broken handle as its connection before it checks the
				// confirming account. The check reads the account and the role map from the database
				// again through $wpdb (user_still_can(), GitHub issue #94), so the handle of $wpdb
				// must be whole for it: an unconnected handle throws in the escaping of WordPress,
				// where a lost connection would make wpdb connect again. WordPress gets the working
				// handle back where the check begins, and only the statements of the plugin after
				// the check meet the broken one.
				$working = static function () use ( $wpdb, $host, $handle ): void {
					$wpdb->dbhost = $host;
					$wpdb->dbh    = $handle;
				};
				add_action( "clean_user_cache", $working );
				$broken[] = $answer( $review() );
				remove_action( "clean_user_cache", $working );
				$wpdb->dbhost = $host;
				$wpdb->dbh    = $handle;
				$wpdb->ready  = true;
			} else {
				file_put_contents( $arguments[2], $arguments[4] ?? "{" );
				$broken[] = $answer( $review() );
				$confirm  = new WP_REST_Request( "POST", $route . "/apply" );
				$confirm->set_header( "content-type", "application/json" );
				$confirm->set_body( wp_json_encode( [ "reviewed" => true, "site_url" => home_url(), "digest" => $plan["digest"] ?? "", "review_token" => $plan["review_token"] ?? "", "user_password" => $arguments[3] ] ) );
				$broken[] = $answer( rest_do_request( $confirm ) );
			}
			echo "\n", wp_json_encode( $broken );
		';
		$jobs   = array_column( TestSite::api( 'GET', '/jobs' )[1]['jobs'] ?? [], 'id' );
		try {
			// The site's database connection fails while the review asks the server: without a
			// finished binding in the review's own reading, with one where it asks about that binding.
			[ $first, $failed ] = $answers( TestSite::php( $script, [ $restore, 'connection' ] ) );
			self::assertSame( 200, $first[0], $first[2] );
			// Before: 500 database_dump_failed, "The log of the job contains the database error."
			self::assertSame( [ 500, 'backups_for_restic_database_review_failed' ], [ $failed[0], $failed[1] ], $failed[2] );
			self::assertStringContainsString( 'Nothing recorded what failed: a review has no job and no log.', $failed[2] );
			self::assertStringNotContainsString( 'The log of the job', $failed[2] );
			TestSite::database_binding( $binding, true );
			[ $first, $unasked ] = $answers( TestSite::php( $script, [ $restore, 'connection' ] ) );
			self::assertSame( 200, $first[0], $first[2] );
			self::assertSame( [ 500, 'backups_for_restic_database_binding_unasked' ], [ $unasked[0], $unasked[1] ], $unasked[2] );
			TempDir::remove( TestSite::private_dir() . '/jobs/' . $binding );
			// The staged manifest cannot be read: the review, and the confirmation of the review made
			// before, which reviews again. Before, both answered repository_damaged, with the advice
			// to check the repository, which holds no staged file. The confirmation reviews again
			// only after an applicable review with a token: without one it is refused before, as
			// database_exchange_changed. That review needs PROCESS, which the site's account of CI's
			// integration jobs does not hold.
			[ $first, $review, $confirmed ] = TestSite::with_process_privilege(
				static fn (): array => $answers( TestSite::php( $script, [ $restore, 'manifest', $staged, TestSite::ADMIN_PASSWORD ] ) )
			);
			self::assertSame( 200, $first[0], $first[2] );
			self::assertTrue( $first[3], 'The first review is applicable and has a review token: ' . $first[4] );
			foreach ( [
				'review'       => $review,
				'confirmation' => $confirmed,
			] as $case => $answer ) {
				self::assertSame( [ 500, 'backups_for_restic_database_review_failed' ], [ $answer[0], $answer[1] ], $case . ': ' . $answer[2] );
				self::assertStringNotContainsString( 'repository check', $answer[2], $case );
			}
			// The staged manifest names a view that the plugin does not restore, a name with a dot,
			// as only a change after the rehearsal or a rehearsal of an earlier version leaves. The
			// answer names it and says that nothing recorded it. Before, its texts were those of
			// the rehearsal's job: "The job log names the table, escaped".
			file_put_contents( $staged, $saved );
			$manifest                       = json_decode( $saved, true, flags: JSON_THROW_ON_ERROR );
			$manifest['views'][]            = $manifest['prefix'] . 'odd.view';
			[ $first, $review, $confirmed ] = TestSite::with_process_privilege(
				static fn (): array => $answers( TestSite::php( $script, [ $restore, 'manifest', $staged, TestSite::ADMIN_PASSWORD, (string) json_encode( $manifest ) ] ) )
			);
			self::assertTrue( $first[3], 'The first review is applicable and has a review token: ' . $first[4] );
			foreach ( [
				'review'       => $review,
				'confirmation' => $confirmed,
			] as $case => $answer ) {
				self::assertSame( [ 500, 'backups_for_restic_database_restore_name' ], [ $answer[0], $answer[1] ], $case . ': ' . $answer[2] );
				self::assertStringContainsString( 'has a table or view named "' . $manifest['prefix'] . 'odd.view", with a character', $answer[2], $case );
				self::assertStringContainsString( 'a review has no job and no log', $answer[2], $case );
				self::assertStringNotContainsString( 'job log', $answer[2], $case );
			}
			self::assertSame( $jobs, array_column( TestSite::api( 'GET', '/jobs' )[1]['jobs'] ?? [], 'id' ), 'No database restore was queued.' );
		} finally {
			file_put_contents( $staged, $saved );
			TempDir::remove( TestSite::private_dir() . '/jobs/' . $binding );
		}
		[ $status, , $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan' );
		self::assertSame( 200, $status, $raw );
	}

	/**
	 * A confirmation without the digest and token of a review is answered with what the review
	 * says of its restore (RestRoutes::unreviewable()); where that review fails, as for a staged
	 * manifest that cannot be read, with the answer of a failed review. Before, only a refusal was
	 * answered there, and that failure got the code of its class, `repository_damaged`, whose texts
	 * advise a check of the repository, as the review route did before main's discard follow-up.
	 *
	 * @param string $restore Restore job ID.
	 */
	#[Depends( 'test_a_database_preview_verifies_the_dump_and_removes_its_private_tables' )]
	public function test_a_confirmation_without_a_review_whose_review_fails_answers_as_the_failed_review( string $restore ): void {
		$report = json_decode( (string) file_get_contents( TestSite::private_dir() . '/restores/' . $restore . '/database-preview.json' ), true, flags: JSON_THROW_ON_ERROR );
		$staged = TestSite::private_dir() . '/restores/' . $restore . '/files' . $report['source_directory'] . '/manifest.json';
		$saved  = (string) file_get_contents( $staged );
		try {
			self::assertNotFalse( file_put_contents( $staged, '{' ) );
			$answer = self::uncaught_or_answered(
				'$confirm = new WP_REST_Request( "POST", "/backups-for-restic/v1/restores/" . $arguments[0] . "/database/apply" );
				$confirm->set_header( "content-type", "application/json" );
				$confirm->set_body( wp_json_encode( [ "reviewed" => true, "site_url" => home_url() ] ) );',
				'$confirm',
				[ $restore ]
			);
			self::assertSame( [ 500, 'backups_for_restic_database_review_failed' ], [ $answer[0], $answer[1] ], $answer[2] );
			self::assertStringContainsString( 'Nothing recorded what failed: a review has no job and no log.', $answer[2] );
		} finally {
			file_put_contents( $staged, $saved );
		}
		[ $status, , $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan' );
		self::assertSame( 200, $status, $raw );
	}

	/**
	 * A review whose jobs cannot be listed, here for a jobs directory that is a link, which the
	 * store refuses to list, where nothing is known of the site's requests to itself: the review's
	 * own preview lists the jobs that may hold the database first and fails there, and the review
	 * answers as a failed review. The probe that such a review sends comes after the preview, and
	 * sends nothing where the jobs cannot be read (Cron::ask()). Before, the review asked the site
	 * first, outside its own handling of failures, and the failure got the code of its class,
	 * `environment`.
	 *
	 * @param string $restore Restore job ID.
	 */
	#[Depends( 'test_a_database_preview_verifies_the_dump_and_removes_its_private_tables' )]
	public function test_a_review_whose_jobs_cannot_be_listed_answers_as_a_failed_review( string $restore ): void {
		// The setting is read before the test changes it, or the test does not run. Before, a
		// reading that failed gave "auto", which the cleanup wrote to a site that may have had "off".
		[ $status, $settings, $raw ] = TestSite::api( 'GET', '/settings' );
		self::assertSame( 200, $status, 'The settings could not be read before the test: ' . $raw );
		$chaining = $settings['values']['advanced.loopback_chaining'] ?? null;
		self::assertIsString( $chaining, 'The settings name loopback chaining: ' . $raw );
		$jobs  = TestSite::private_dir() . '/jobs';
		$moved = $jobs . '.moved';
		// The review asks only where chaining is on and nothing is known.
		[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'advanced.loopback_chaining' => 'auto' ] ] );
		self::assertSame( 200, $status, $raw );
		try {
			$answer = self::uncaught_or_answered(
				'delete_transient( "backups_for_restic_chained" );
				delete_transient( "backups_for_restic_unchained" );
				$review = new WP_REST_Request( "POST", "/backups-for-restic/v1/restores/" . $arguments[0] . "/database/plan" );
				$jobs   = $arguments[1];
				$moved  = $arguments[2];
				$put_back = static function () use ( $jobs, $moved ): void {
					if ( is_link( $jobs ) ) {
						unlink( $jobs );
					}
					if ( ! file_exists( $jobs ) && ! is_link( $jobs ) && is_dir( $moved ) ) {
						rename( $moved, $jobs );
					}
				};
				rename( $jobs, $moved );
				symlink( $moved, $jobs );',
				'$review',
				[ $restore, $jobs, $moved ],
				'$put_back();'
			);
		} finally {
			// Should the request have died before it put the directory back: also where it died
			// between the move and the link, or the link failed, so that no link stands. A directory
			// that took the place of the jobs is left alone. Before, the directory came back only
			// from behind a link, and the job records stayed in jobs.moved for the tests after this.
			if ( is_link( $jobs ) ) {
				unlink( $jobs );
			}
			if ( ! file_exists( $jobs ) && ! is_link( $jobs ) && is_dir( $moved ) ) {
				rename( $moved, $jobs );
			}
			TestSite::api( 'PUT', '/settings', [ 'values' => [ 'advanced.loopback_chaining' => $chaining ] ] );
		}
		self::assertFalse( is_link( $jobs ) );
		self::assertDirectoryExists( $jobs );
		self::assertFileDoesNotExist( $moved, 'The job records are back in their directory.' );
		self::assertSame( [ 500, 'backups_for_restic_database_review_failed' ], [ $answer[0], $answer[1] ], $answer[2] );
		[ $status, , $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan' );
		self::assertSame( 200, $status, $raw );
	}

	/**
	 * Runs one REST request in a request of the test site, after the given set-up, and answers
	 * its status, code and texts, or what escaped the route uncaught.
	 *
	 * @param string       $setup PHP that defines the request in the variable named next.
	 * @param string       $variable That variable, with its dollar sign.
	 * @param list<string> $arguments Arguments of the script.
	 * @param string       $after PHP that runs after the request, whatever its outcome.
	 * @return array{0:int,1:string|null,2:string} Status (0 for an uncaught failure), code and texts.
	 */
	private static function uncaught_or_answered( string $setup, string $variable, array $arguments, string $after = '' ): array {
		$output = TestSite::php(
			'wp_set_current_user( 1 );
			' . $setup . '
			try {
				$response = rest_do_request( ' . $variable . ' );
				$data     = $response->get_data();
				$answer   = [ $response->get_status(), $data["code"] ?? null, ( $data["message"] ?? "" ) . " " . ( $data["data"]["hint"] ?? "" ) ];
			} catch ( Throwable $uncaught ) {
				$answer = [ 0, null, "uncaught " . get_class( $uncaught ) . ": " . $uncaught->getMessage() ];
			} finally {
				' . $after . '
			}
			echo "\n", wp_json_encode( $answer );',
			$arguments
		);
		$answer = json_decode( TestSite::last_line( $output ), true, flags: JSON_THROW_ON_ERROR );
		self::assertIsArray( $answer, $output );
		return [ (int) $answer[0], is_string( $answer[1] ) ? $answer[1] : null, (string) $answer[2] ];
	}

	#[Depends( 'test_a_backup_for_the_restore' )]
	public function test_a_schedule_slot_waits_while_a_restore_is_active( string $snapshot ): void {
		TestSite::idle( 600 );
		// Both settings are read before the test changes them, or the test does not run. Before, a
		// reading that failed gave defaults, which the cleanup wrote to a site that had others.
		[ $status, $settings, $raw ] = TestSite::api( 'GET', '/settings' );
		self::assertSame( 200, $status, 'The settings could not be read before the test: ' . $raw );
		$before = [
			'schedule.backup.frequency'  => $settings['values']['schedule.backup.frequency'] ?? null,
			'advanced.loopback_chaining' => $settings['values']['advanced.loopback_chaining'] ?? null,
		];
		self::assertContainsOnlyString( $before, 'The settings name the schedule and loopback chaining: ' . $raw );
		// Without chaining a new job schedules no tick event and takes no cron lock: nothing but
		// a heartbeat advances it, and a heartbeat looks at the schedule before it does.
		[ $status, , $raw ] = TestSite::api(
			'PUT',
			'/settings',
			[
				'values' => [
					'schedule.backup.frequency'  => 'daily',
					'advanced.loopback_chaining' => 'off',
				],
			]
		);
		self::assertSame( 200, $status, $raw );
		try {
			[ $status, $started, $raw ] = TestSite::api(
				'POST',
				'/jobs',
				[
					'type'     => 'restore',
					'snapshot' => $snapshot,
					'paths'    => [ self::fixture() ],
				]
			);
			self::assertSame( 201, $status, $raw );
			$restore = (string) $started['job']['id'];
			$known   = self::known();
			// As if the last backup that the schedule started was long ago.
			TestSite::schedule_state( [ 'backup_slot' => 1 ] );

			// One heartbeat, made due once: the event is not due again for five minutes after
			// it ran, so what follows describes exactly this heartbeat.
			TestSite::php( 'wp_clear_scheduled_hook( "backups_for_restic_heartbeat" ); wp_schedule_event( time() - 1, "backups_for_restic_five_minutes", "backups_for_restic_heartbeat" );' );
			$deadline = time() + 180;
			do {
				TestSite::cron();
				$job = TestSite::job( $restore );
				sleep( 1 );
			} while ( 'queued' === ( $job['state'] ?? '' ) && time() < $deadline );
			self::assertNotSame( 'queued', $job['state'] ?? '', 'The heartbeat found the restore and advanced it.' );

			// It met the restore as an active job when it looked at the schedule, and started nothing.
			self::assertSame( 1, TestSite::schedule_state()['backup_slot'] ?? null, 'The slot stays unhandled while the restore is active.' );
			self::assertSame( [], array_values( array_diff( self::known(), $known ) ), 'No job started beside the restore.' );

			// Later heartbeats end the restore; the first one that finds no active job starts the
			// backup of the slot that is still due, and the ones after it advance that backup.
			$backup   = null;
			$deadline = time() + 1800;
			do {
				TestSite::heartbeat();
				[ , $list ] = TestSite::api( 'GET', '/jobs' );
				foreach ( $list['jobs'] ?? [] as $candidate ) {
					if ( is_array( $candidate ) && 'backup' === ( $candidate['type'] ?? '' ) && ! in_array( $candidate['id'] ?? '', $known, true ) && ! in_array( $candidate['state'] ?? '', [ 'queued', 'running' ], true ) ) {
						$backup = $candidate;
					}
				}
				sleep( 1 );
			} while ( null === $backup && time() < $deadline );
			self::assertNotNull( $backup, 'The heartbeats started no backup that ended; handled slots: ' . (string) json_encode( TestSite::schedule_state() ) );
			$job = TestSite::job( $restore );
			self::assertSame( 'succeeded', $job['state'] ?? null, (string) json_encode( $job['error'] ?? null ) );
			self::assertSame( [ 'backup', 'schedule', 'succeeded' ], [ $backup['type'], $backup['trigger'], $backup['state'] ], (string) json_encode( $backup ) );
			self::assertGreaterThan( 1, TestSite::schedule_state()['backup_slot'] ?? 0 );
		} finally {
			// Handled before the next test: no later heartbeat starts this slot again.
			TestSite::schedule_state( [ 'backup_slot' => time() ] );
			TestSite::api( 'PUT', '/settings', [ 'values' => $before ] );
			// A job that a heartbeat started without chaining, such as the forget after the
			// backup, has no tick event: one more heartbeat advances it, and it chains again.
			TestSite::heartbeat();
			TestSite::idle( 600 );
		}
	}

	/**
	 * Backs up the site with the database switched off.
	 *
	 * @return string ID of the snapshot, which holds no database dump.
	 */
	private static function backup_without_the_database(): string {
		TestSite::idle( 600 );
		[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'backup.database.enabled' => false ] ] );
		self::assertSame( 200, $status, $raw );
		try {
			$job = TestSite::wait_for( TestSite::start(), 1800 );
		} finally {
			[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'backup.database.enabled' => true ] ] );
			self::assertSame( 200, $status, $raw );
		}
		self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ) );
		TestSite::idle( 600 );
		return (string) $job['result']['snapshot'];
	}

	/**
	 * A rehearsal of a snapshot that holds no database dump says so before it stages a file,
	 * in REST and in WP-CLI, and the review of that restore gives the same answer instead of
	 * asking for a new rehearsal. Before, the job said that its log held a database error.
	 *
	 * @param string $snapshot A snapshot with the database, whose rehearsal works.
	 */
	#[Depends( 'test_a_backup_for_the_restore' )]
	public function test_a_rehearsal_of_a_snapshot_without_a_database_says_so_and_so_does_its_review( string $snapshot ): void {
		$without = self::backup_without_the_database();
		self::assertNotSame( $snapshot, $without );
		[ $status, $started, $raw ] = TestSite::api(
			'POST',
			'/jobs',
			[
				'type'             => 'restore',
				'snapshot'         => $without,
				'database_preview' => true,
			]
		);
		self::assertSame( 201, $status, $raw );
		$id  = (string) $started['job']['id'];
		$job = TestSite::wait_for( $id, 1800 );
		self::assertSame( 'failed', $job['state'] );
		self::assertSame( 'database_not_in_snapshot', $job['error']['code'] ?? null, (string) json_encode( $job['error'] ) );
		self::assertSame( 'This snapshot holds no database dump, so there is no database to rehearse or restore.', $job['error']['message'] );
		self::assertStringContainsString( 'Restore its files without the database rehearsal, or choose a snapshot that includes the database.', $job['error']['hint'] );
		self::assertStringNotContainsString( 'database error', $job['error']['hint'] );
		self::assertStringNotContainsString( 'Restore started.', TestSite::job_log( $id ), 'Nothing was staged for the rehearsal.' );
		self::assertDirectoryDoesNotExist( TestSite::private_dir() . '/restores/' . $id );
		[ $status, $review, $raw ] = TestSite::api( 'POST', '/restores/' . $id . '/database/plan' );
		self::assertSame( 409, $status, $raw );
		self::assertSame( 'backups_for_restic_database_not_in_snapshot', $review['code'] ?? null, $raw );
		self::assertSame( $job['error']['message'], $review['message'] ?? null );
		if ( TestSite::has_wp_cli() ) {
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'restore', $without, '--database-preview', '--wait' ] );
			self::assertNotSame( 0, $exit, $printed );
			self::assertStringContainsString( 'Error: This snapshot holds no database dump, so there is no database to rehearse or restore.', $printed );
			TestSite::idle( 600 );
		}
	}

	/**
	 * A database server older than the oldest releases that a database rehearsal and a table
	 * exchange run on (ServerFloor, ADR 0044): the Environment tab and `wp backups-for-restic
	 * status` say so before a restore is asked for, a rehearsal is refused before it stages a
	 * file, and so is the review of a database rehearsed before, each with the version that the
	 * server reports. A plugin of the site makes the server answer the plugin's question of the
	 * version with MySQL 5.7.44, on the site's connection ($wpdb) as on the restore's (its mysqli
	 * handle). Without it, the Environment tab names the server's own version and finds nothing.
	 *
	 * @param string $snapshot A snapshot with the database, whose rehearsal works.
	 * @param string $restore  Restore job with the rehearsal.
	 */
	#[Depends( 'test_a_backup_for_the_restore' )]
	#[Depends( 'test_a_database_preview_verifies_the_dump_and_removes_its_private_tables' )]
	public function test_a_server_below_the_floor_is_named_before_a_restore_and_refuses_the_rehearsal_and_the_review( string $snapshot, string $restore ): void {
		TestSite::idle( 600 );
		$finding = static function (): array {
			[ $status, $environment, $raw ] = TestSite::api( 'GET', '/environment' );
			self::assertSame( 200, $status, $raw );
			$found = array_values( array_filter( (array) ( $environment['checks'] ?? [] ), static fn ( mixed $check ): bool => is_array( $check ) && 'database_server' === ( $check['id'] ?? null ) ) );
			self::assertCount( 1, $found, $raw );
			return $found[0];
		};
		$own     = TestSite::last_line( TestSite::php( 'echo "\n", $GLOBALS["wpdb"]->get_var( "SELECT VERSION()" );' ) );
		$check   = $finding();
		self::assertSame( [ 'good', 'supported', [ 'server' => $own ] ], [ $check['status'] ?? null, $check['code'] ?? null, $check['values'] ?? null ] );
		self::assertSame( 'It reports version ' . $own . '.', $check['description'] ?? null );
		if ( TestSite::has_wp_cli() ) {
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'status' ] );
			self::assertSame( 0, $exit, $printed );
			self::assertStringContainsString( 'Database server: ' . $own, $printed );
			self::assertStringNotContainsString( 'older than MySQL 8.0', $printed );
		}

		$plugin = TestSite::root() . '/wp-content/mu-plugins/bfr-older-server.php';
		self::assertFileDoesNotExist( $plugin );
		try {
			file_put_contents(
				$plugin,
				'<?php
				// The plugin\'s question of the version gets MySQL 5.7.44: through $wpdb and on the handle that the restore uses.
				// WP-CLI loads WordPress in a method, where $wpdb is a global only where it is named.
				global $wpdb;
				add_filter( "query", static fn ( $sql ) => "SELECT VERSION() AS version LIMIT 1" === $sql ? "SELECT \'5.7.44-log\' AS version LIMIT 1" : $sql );
				final class BFR_Older_Server extends mysqli {
					public function query( string $query, int $result_mode = MYSQLI_STORE_RESULT ): mysqli_result|bool {
						return parent::query( "SELECT VERSION() AS version LIMIT 1" === $query ? "SELECT \'5.7.44-log\' AS version LIMIT 1" : $query, $result_mode );
					}
				}
				$bfr_host   = $wpdb->parse_db_host( DB_HOST );
				$bfr_older  = new BFR_Older_Server();
				$bfr_before = $wpdb->dbh;
				if ( is_array( $bfr_host ) && $bfr_older->real_connect( $bfr_host[0], DB_USER, DB_PASSWORD, null, $bfr_host[1], $bfr_host[2] ) ) {
					$wpdb->set_charset( $bfr_older );
					$wpdb->dbh = $bfr_older;
					$wpdb->set_sql_mode();
					$wpdb->select( DB_NAME, $bfr_older );
					mysqli_close( $bfr_before );
				}
				'
			);
			$check = $finding();
			self::assertSame( [ 'recommended', 'dump_only', [ 'server' => '5.7.44-log' ] ], [ $check['status'] ?? null, $check['code'] ?? null, $check['values'] ?? null ] );
			self::assertSame( 'The database server is older than MySQL 8.0 and MariaDB 10.6', $check['label'] ?? null );
			self::assertStringStartsWith( 'It reports version 5.7.44-log. Backups go on and keep the database as plain SQL files', (string) ( $check['description'] ?? '' ) );
			if ( TestSite::has_wp_cli() ) {
				[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'status' ] );
				self::assertSame( 0, $exit, $printed );
				self::assertStringContainsString( 'Database server: 5.7.44-log', $printed );
				self::assertStringContainsString( 'Warning: The database server is older than MySQL 8.0 and MariaDB 10.6. It reports version 5.7.44-log. Backups go on', $printed );
			}

			[ $status, $started, $raw ] = TestSite::api(
				'POST',
				'/jobs',
				[
					'type'             => 'restore',
					'snapshot'         => $snapshot,
					'paths'            => [ TestSite::private_dir() . '/spool/database' ],
					'database_preview' => true,
				]
			);
			self::assertSame( 201, $status, $raw );
			$id  = (string) $started['job']['id'];
			$job = TestSite::wait_for( $id, 1800 );
			self::assertSame( 'failed', $job['state'] );
			self::assertSame( 'database_server_unsupported', $job['error']['code'] ?? null, (string) json_encode( $job['error'] ) );
			self::assertSame( 'The database server of this site reports version 5.7.44-log, which is older than MySQL 8.0 and MariaDB 10.6, the oldest releases on which the plugin rehearses and exchanges a database.', $job['error']['message'] ?? null );
			self::assertStringStartsWith( 'Nothing was written to the database.', (string) ( $job['error']['hint'] ?? '' ) );
			self::assertStringNotContainsString( 'Restore started.', TestSite::job_log( $id ), 'Nothing was staged for the rehearsal.' );
			self::assertDirectoryDoesNotExist( TestSite::private_dir() . '/restores/' . $id );

			// The review of the database that was rehearsed on the server before.
			[ $status, $review, $raw ] = TestSite::api( 'POST', '/restores/' . $restore . '/database/plan' );
			self::assertSame( 409, $status, $raw );
			self::assertSame( 'backups_for_restic_database_server_unsupported', $review['code'] ?? null, $raw );
			self::assertSame( $job['error']['message'], $review['message'] ?? null, $raw );
			self::assertSame( $job['error']['hint'], $review['data']['hint'] ?? null, $raw );
			if ( TestSite::has_wp_cli() ) {
				[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'restore', $snapshot, '--database-preview', '--wait' ] );
				self::assertNotSame( 0, $exit, $printed );
				self::assertStringContainsString( 'Error: ' . $job['error']['message'], $printed );
				TestSite::idle( 600 );
			}
		} finally {
			if ( is_file( $plugin ) ) {
				unlink( $plugin );
			}
		}
		self::assertSame( 'supported', $finding()['code'] ?? null );
	}

	/**
	 * A table whose name has a right-to-left override: the rehearsal refuses the dump before it
	 * imports a row and names the table escaped, in REST and in WP-CLI.
	 *
	 * @param string $snapshot A snapshot before the table existed.
	 */
	#[Depends( 'test_a_backup_for_the_restore' )]
	public function test_a_rehearsal_of_a_table_whose_name_does_not_print_as_itself_names_it_escaped( string $snapshot ): void {
		TestSite::idle( 600 );
		$db = MysqliConnection::connect( MysqliConnection::environment( 'BFR_DB_NAME', 'bfr_site' ) );
		self::assertNotNull( $db );
		$name = "wp_bfr_po\u{202E}sts";
		$db->execute( 'CREATE TABLE `' . $name . '` (id INT PRIMARY KEY) ENGINE=InnoDB' );
		try {
			$backup = TestSite::wait_for( TestSite::start(), 1800 );
		} finally {
			$db->execute( 'DROP TABLE `' . $name . '`' );
		}
		self::assertSame( 'succeeded', $backup['state'], (string) json_encode( $backup['error'] ) );
		self::assertNotSame( $snapshot, $backup['result']['snapshot'] );
		TestSite::idle( 600 );
		$database                   = TestSite::private_dir() . '/spool/database';
		$expected                   = 'The database dump of this backup has a table or view named "wp_bfr_po\u202ests", with a character that does not print as itself or with a dot, a slash or a backslash, so the database rehearsal did not import it.';
		[ $status, $started, $raw ] = TestSite::api(
			'POST',
			'/jobs',
			[
				'type'             => 'restore',
				'snapshot'         => (string) $backup['result']['snapshot'],
				'paths'            => [ $database ],
				'database_preview' => true,
			]
		);
		self::assertSame( 201, $status, $raw );
		$job = TestSite::wait_for( (string) $started['job']['id'], 1800 );
		self::assertSame( 'failed', $job['state'] );
		self::assertSame( 'database_restore_name', $job['error']['code'] ?? null, (string) json_encode( $job['error'] ) );
		self::assertSame( $expected, $job['error']['message'] );
		self::assertStringContainsString( 'restore the database by hand with the command-line client', $job['error']['hint'] );
		self::assertSame( [], $db->rows( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_COMMENT LIKE 'backups-for-restic-restore/1:%'" ), 'No private table was created.' );
		if ( TestSite::has_wp_cli() ) {
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'restore', (string) $backup['result']['snapshot'], $database, '--database-preview', '--wait' ] );
			self::assertNotSame( 0, $exit, $printed );
			self::assertStringContainsString( 'Error: ' . $expected, $printed );
			self::assertStringNotContainsString( "\u{202E}", $printed, 'The terminal gets the name escaped.' );
			TestSite::idle( 600 );
		}
	}

	/**
	 * A table of 61 Cyrillic letters after the prefix, which MySQL takes: its dump file gets a name
	 * of at most 255 bytes, so that a restore of the whole snapshot stages the database directory,
	 * and the rehearsal imports the table. Before, the backup succeeded, and every restore of the
	 * whole snapshot failed at staging with repository_damaged.
	 *
	 * @param string $snapshot A snapshot before the table existed.
	 */
	#[Depends( 'test_a_backup_for_the_restore' )]
	public function test_a_table_with_a_long_name_in_another_script_is_backed_up_restored_whole_and_rehearsed( string $snapshot ): void {
		TestSite::idle( 600 );
		$db = MysqliConnection::connect( MysqliConnection::environment( 'BFR_DB_NAME', 'bfr_site' ) );
		self::assertNotNull( $db );
		$name = 'wp_' . str_repeat( 'ж', 61 );
		$db->execute( 'CREATE TABLE `' . $name . '` (id INT PRIMARY KEY) ENGINE=InnoDB' );
		$db->execute( 'INSERT INTO `' . $name . '` VALUES (1),(2),(3)' );
		try {
			$backup = TestSite::wait_for( TestSite::start(), 1800 );
		} finally {
			$db->execute( 'DROP TABLE `' . $name . '`' );
		}
		self::assertSame( 'succeeded', $backup['state'], (string) json_encode( $backup['error'] ) );
		self::assertNotSame( $snapshot, $backup['result']['snapshot'] );
		TestSite::idle( 600 );
		[ $status, $started, $raw ] = TestSite::api(
			'POST',
			'/jobs',
			[
				'type'             => 'restore',
				'snapshot'         => (string) $backup['result']['snapshot'],
				'database_preview' => true,
			]
		);
		self::assertSame( 201, $status, $raw );
		$job = TestSite::wait_for( (string) $started['job']['id'], 3600 );
		self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ) );
		$report = json_decode( (string) file_get_contents( TestSite::private_dir() . '/' . $job['result']['database_report'] ), true, flags: JSON_THROW_ON_ERROR );
		$tables = array_column( $report['tables'], null, 'name' );
		self::assertArrayHasKey( $name, $tables );
		self::assertSame( 3, $tables[ $name ]['snapshot_rows'] );
		self::assertSame( [], $db->rows( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_COMMENT LIKE 'backups-for-restic-restore/1:%'" ) );
		TestSite::idle( 600 );
	}
}
