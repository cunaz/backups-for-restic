<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Storage\PrivateDirectory;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\RestServer;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\TestSite;
use BackupsForRestic\Tests\Support\WordPressBackupFixture;

/**
 * Milestone 1 acceptance against a real WordPress (docs/05-roadmap.md), as a black box over
 * HTTP: the setup wizard through the REST API, a backup driven only by requests to
 * wp-cron.php on a server with max_execution_time = 30 and memory_limit = 128M, a tick
 * killed in the middle, and checks with the restic CLI and a database import.
 *
 * Needs bin/test-site.sh install and start, restic and rest-server, and the site's MySQL or
 * MariaDB. Sizes: BFR_SITE_FIXTURE_MB (files, default 64) and BFR_DB_FIXTURE_MB (database,
 * default 32); the acceptance run in CI uses 2048 and 300.
 */
final class WordPressSiteTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'Run bin/install-test-tools.sh, bin/test-site.sh install and bin/test-site.sh start first.' );
		}
	}

	private static function site_database(): MysqliConnection {
		$connection = MysqliConnection::connect( MysqliConnection::environment( 'BFR_DB_NAME', 'bfr_site' ) );
		self::assertNotNull( $connection );
		return $connection;
	}

	public function test_setup_and_backup_through_wp_cron_restore_with_restic(): void {
		$server = TestSite::server();

		[ $status ] = TestSite::api( 'POST', '/repository/ca-certificate', [ 'pem' => (string) file_get_contents( $server->certificate ) ] );
		self::assertSame( 200, $status );
		$connection        = TestSite::connection();
		[ $status, $test ] = TestSite::api( 'POST', '/repository/test', $connection );
		self::assertSame( 200, $status, (string) json_encode( $test ) );
		self::assertFalse( $test['report']['exists'] );
		[ $status ] = TestSite::api( 'POST', '/repository/save', $connection );
		self::assertSame( 200, $status );
		// The WordPress password only matters when this runs again on a site that is set up already.
		[ $status, $created, $raw ] = TestSite::api( 'POST', '/repository/create', [ 'user_password' => TestSite::ADMIN_PASSWORD ] );
		self::assertSame( 201, $status, $raw );
		self::assertMatchesRegularExpression( "/RESTIC_PASSWORD='([A-Za-z0-9_-]{32})'/", $created['recovery_kit'] );
		self::assertStringContainsString( '--cacert ca.pem', $created['recovery_kit'], 'restic needs the self-signed CA too.' );
		self::assertStringContainsString( '-----BEGIN CERTIFICATE-----', $created['recovery_kit'] );
		preg_match( "/RESTIC_PASSWORD='([A-Za-z0-9_-]{32})'/", $created['recovery_kit'], $match );
		TestSite::$repository_password = $match[1];
		[ , $dashboard ]               = TestSite::api( 'GET', '/status' );
		if ( false === ( $dashboard['setup_completed'] ?? null ) ) {
			// No backup before the recovery kit is acknowledged. A site this ran on before is set up already.
			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/jobs' );
			self::assertSame( 409, $status, $raw );
			self::assertSame( 'backups_for_restic_setup_incomplete', $refused['code'] ?? null, $raw );
		}
		[ $status ] = TestSite::api( 'POST', '/setup/complete', [ 'recovery_kit_acknowledged' => true ] );
		self::assertSame( 200, $status );
		// The wizard showed the recovery kit once; from now on it needs the WordPress password.
		foreach ( [ '/repository/create', '/repository/connect' ] as $route ) {
			[ $status, $refused, $raw ] = TestSite::api( 'POST', $route, [ 'password' => TestSite::$repository_password ] );
			self::assertSame( 403, $status, $raw );
			self::assertSame( 'backups_for_restic_wrong_user_password', $refused['code'] ?? null, $raw );
		}

		$uploads = TestSite::root() . '/wp-content/uploads/fixture';
		WordPressBackupFixture::write_uploads( $uploads, (int) MysqliConnection::environment( 'BFR_SITE_FIXTURE_MB', '64' ) );
		$db = self::site_database();
		WordPressBackupFixture::write_database( $db, (int) MysqliConnection::environment( 'BFR_DB_FIXTURE_MB', '32' ) );

		TestSite::idle( 600 );
		[ $status, $started, $raw ] = TestSite::api( 'POST', '/jobs' );
		self::assertSame( 201, $status, $raw );
		$job = TestSite::wait_for( $started['job']['id'], 3600 );
		self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ) );
		TestSite::idle( 600 );

		$cli = TestSite::restic();
		self::assertStringContainsString( 'no errors were found', $cli->must( [ 'check', '--read-data' ] ) );
		$private = TestSite::root() . '/wp-content/backups-for-restic';
		$target  = TempDir::create( 'site-restore' );
		try {
			$cli->must( [ 'restore', 'latest', '--target', $target ] );
			self::assertSame( TempDir::describe( $uploads ), TempDir::describe( $target . $uploads ) );
			// The upload comparison is complete. Free the restored media before importing the database.
			TempDir::remove( $target . $uploads );
			WordPressBackupFixture::assert_restored_database( $db, $target . $private . '/spool/database' );
		} finally {
			TempDir::remove( $target );
		}

		// No secret in job files or REST responses.
		$responses = '';
		foreach ( [ '/status', '/settings', '/jobs', '/jobs/' . $job['id'] . '/log' ] as $route ) {
			$responses .= TestSite::api( 'GET', $route )[2];
		}
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $private . '/jobs', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$responses .= file_get_contents( (string) $file );
		}
		foreach ( [ TestSite::$repository_password, RestServer::PASSWORD ] as $secret ) {
			self::assertStringNotContainsString( $secret, $responses );
		}
	}

	/**
	 * The entry with a name in a directory of a snapshot, read page by page.
	 *
	 * @param string $path Path or token of the directory.
	 * @return array<string, mixed>
	 */
	private static function snapshot_entry( string $snapshot, string $path, string $name ): array {
		$offset = 0;
		do {
			[ $status, $page, $raw ] = TestSite::api( 'GET', '/snapshots/' . $snapshot . '/tree&path=' . rawurlencode( $path ) . '&limit=50&offset=' . $offset );
			self::assertSame( 200, $status, $raw );
			self::assertLessThanOrEqual( 50, count( $page['entries'] ?? [] ), $raw );
			foreach ( $page['entries'] ?? [] as $entry ) {
				if ( $name === ( $entry['name'] ?? null ) ) {
					return $entry;
				}
			}
			$offset = $page['next'] ?? null;
		} while ( is_int( $offset ) );
		self::fail( 'The directory ' . $path . ' of the snapshot has no entry ' . $name . '.' );
	}

	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_snapshots_are_listed_read_and_browsed_down_to_an_uploaded_file(): void {
		TestSite::idle( 600 );
		$in_repository = json_decode( TestSite::restic()->must( [ 'snapshots', '--json', '--no-lock' ] ), true );
		self::assertIsArray( $in_repository );
		$expected = array_map( 'strval', array_column( $in_repository, 'id' ) );
		sort( $expected, SORT_STRING );

		[ $status, $all, $raw ] = TestSite::api( 'GET', '/snapshots&scope=repository&fresh=1' );
		self::assertSame( 200, $status, $raw );
		self::assertSame( 'repository', $all['scope'] ?? null, $raw );
		$listed = array_column( $all['snapshots'] ?? [], 'id' );
		sort( $listed, SORT_STRING );
		self::assertSame( $expected, $listed, $raw );

		[ $status, $site, $raw ] = TestSite::api( 'GET', '/snapshots&fresh=1' );
		self::assertSame( 200, $status, $raw );
		self::assertSame( 'site', $site['scope'] ?? null, $raw );
		self::assertNotSame( [], $site['snapshots'] ?? [], $raw );
		$host = (string) parse_url( TestSite::url(), PHP_URL_HOST );
		foreach ( $site['snapshots'] as $snapshot ) {
			self::assertContains( $snapshot['id'] ?? null, $expected, $raw );
			self::assertSame( $host, $snapshot['hostname'] ?? null, $raw );
			self::assertContains( 'backups-for-restic', $snapshot['tags'] ?? [], $raw );
		}
		// The cached list of one scope is not the answer for the other.
		[ , $cached ] = TestSite::api( 'GET', '/snapshots&scope=repository' );
		self::assertSame( $all['snapshots'], $cached['snapshots'] ?? null );
		[ , $cached ] = TestSite::api( 'GET', '/snapshots' );
		self::assertSame( $site['snapshots'], $cached['snapshots'] ?? null );

		// The newest snapshot of the site, with the manifest of the backup that wrote it.
		$id                      = (string) $site['snapshots'][0]['id'];
		[ $status, $read, $raw ] = TestSite::api( 'GET', '/snapshots/' . $id );
		self::assertSame( 200, $status, $raw );
		$uploads = TestSite::root() . '/wp-content/uploads';
		self::assertSame( [ $id, $site['snapshots'][0]['time'], $host ], [ $read['snapshot']['id'] ?? null, $read['snapshot']['time'] ?? null, $read['snapshot']['hostname'] ?? null ], $raw );
		self::assertSame( 64, strlen( (string) ( $read['snapshot']['tree'] ?? '' ) ), $raw );
		self::assertNotSame( [], $read['snapshot']['paths'] ?? [], $raw );
		self::assertSame( 'found', $read['snapshot']['manifest_state'] ?? null, $raw );
		self::assertStringEndsWith( '/spool/manifest.json', (string) ( $read['snapshot']['manifest']['path'] ?? '' ), $raw );
		self::assertSame( 'backups-for-restic-site/1', $read['snapshot']['manifest']['data']['format'] ?? null, $raw );
		self::assertSame( $uploads, $read['snapshot']['manifest']['data']['uploads'] ?? null, $raw );
		self::assertTrue( $read['snapshot']['manifest']['data']['database'] ?? null, $raw );

		// From the root down to a file of the fixture, one directory per request, by the tokens of the entries.
		$token = '/';
		$entry = [];
		foreach ( explode( '/', ltrim( $uploads . '/fixture/file-0.bin', '/' ) ) as $name ) {
			$entry = self::snapshot_entry( $id, $token, $name );
			$token = (string) ( $entry['token'] ?? '' );
		}
		self::assertSame( [ 'file-0.bin', true, 'file', 8 * 1048576, null, false ], [ $entry['name'] ?? null, $entry['exact'] ?? null, $entry['type'] ?? null, $entry['size'] ?? null, $entry['target'] ?? null, $entry['incomplete'] ?? null ], (string) json_encode( $entry ) );
		self::assertMatchesRegularExpression( '/^[0-7]{4}$/', (string) ( $entry['mode'] ?? '' ) );
		self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT/', (string) ( $entry['mtime'] ?? '' ) );
		// The path and its token name the same directory.
		[ $status, $by_path, $raw ] = TestSite::api( 'GET', '/snapshots/' . $id . '/tree&path=' . rawurlencode( $uploads . '/fixture' ) );
		self::assertSame( 200, $status, $raw );
		self::assertContains( 'file-0.bin', array_column( $by_path['entries'] ?? [], 'name' ), $raw );
		self::assertSame( $uploads . '/fixture', $by_path['path'] ?? null, $raw );
		self::assertSame( count( $by_path['entries'] ?? [] ), min( 200, (int) ( $by_path['total'] ?? -1 ) ), $raw );

		$refusals = [
			'/snapshots&scope=everything'                 => [ 400, 'invalid_snapshot_query' ],
			'/snapshots/latest'                           => [ 400, 'invalid_snapshot_id' ],
			'/snapshots/' . str_repeat( 'ab', 32 )        => [ 404, 'snapshot_not_found' ],
			'/snapshots/' . str_repeat( 'ab', 32 ) . '/tree' => [ 404, 'snapshot_not_found' ],
			'/snapshots/' . $id . '/tree&path=wp-content' => [ 400, 'invalid_snapshot_path' ],
			'/snapshots/' . $id . '/tree&path=' . rawurlencode( '/a/../b' ) => [ 400, 'invalid_snapshot_path' ],
			'/snapshots/' . $id . '/tree&path=b64:!'      => [ 400, 'invalid_snapshot_path' ],
			'/snapshots/' . $id . '/tree&limit=0'         => [ 400, 'invalid_snapshot_query' ],
			'/snapshots/' . $id . '/tree&offset=-1'       => [ 400, 'invalid_snapshot_query' ],
			'/snapshots/' . $id . '/tree&path=' . rawurlencode( '/no/such/dir' ) => [ 404, 'snapshot_path_not_found' ],
			'/snapshots/' . $id . '/tree&path=' . rawurlencode( $uploads . '/fixture/file-0.bin' ) => [ 404, 'snapshot_path_not_found' ],
		];
		foreach ( $refusals as $route => [ $expected_status, $code ] ) {
			[ $status, $error, $raw ] = TestSite::api( 'GET', $route );
			self::assertSame( [ $expected_status, 'backups_for_restic_' . $code ], [ $status, $error['code'] ?? null ], $route . ': ' . $raw );
			self::assertNotSame( '', $error['message'] ?? '', $raw );
		}
		self::assertSame( '', trim( TestSite::restic()->must( [ 'list', 'locks', '--no-lock' ] ) ), 'Reading leaves no lock in the repository.' );
	}

	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_the_list_of_this_sites_snapshots_previews_the_next_forget_and_follows_the_settings(): void {
		TestSite::idle( 600 );
		[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'retention.mode' => 'plugin' ] ] );
		self::assertSame( 200, $status, $raw );
		try {
			[ $status, $site, $raw ] = TestSite::api( 'GET', '/snapshots&fresh=1' );
			self::assertSame( 200, $status, $raw );
			self::assertNotSame( [], $site['snapshots'] ?? [], $raw );
			foreach ( $site['snapshots'] as $snapshot ) {
				self::assertContains( $snapshot['retention'] ?? null, [ 'keep', 'remove' ], $raw );
			}
			self::assertSame( 'keep', $site['snapshots'][0]['retention'] ?? null, 'The newest snapshot is among those that are always kept.' );

			// No forget of this site decides about the list of the whole repository, and the
			// preview removed nothing: every snapshot it marked is still there.
			[ $status, $all, $raw ] = TestSite::api( 'GET', '/snapshots&scope=repository&fresh=1' );
			self::assertSame( 200, $status, $raw );
			foreach ( $all['snapshots'] ?? [] as $snapshot ) {
				self::assertArrayHasKey( 'retention', $snapshot, $raw );
				self::assertNull( $snapshot['retention'], $raw );
			}
			self::assertSame( [], array_diff( array_column( $site['snapshots'], 'id' ), array_column( $all['snapshots'] ?? [], 'id' ) ), $raw );

			// While another computer removes old snapshots there is nothing to preview. Saving
			// the setting drops the cached list, so the answer needs no fresh=1.
			[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'retention.mode' => 'external' ] ] );
			self::assertSame( 200, $status, $raw );
			[ $status, $external, $raw ] = TestSite::api( 'GET', '/snapshots' );
			self::assertSame( 200, $status, $raw );
			self::assertSame( array_column( $site['snapshots'], 'id' ), array_column( $external['snapshots'] ?? [], 'id' ), $raw );
			foreach ( $external['snapshots'] ?? [] as $snapshot ) {
				self::assertArrayHasKey( 'retention', $snapshot, $raw );
				self::assertNull( $snapshot['retention'], $raw );
			}
		} finally {
			// Whatever the assertions say, the later tests expect this site to remove old snapshots.
			TestSite::api( 'PUT', '/settings', [ 'values' => [ 'retention.mode' => 'plugin' ] ] );
		}
		[ $status, $again, $raw ] = TestSite::api( 'GET', '/snapshots' );
		self::assertSame( 200, $status, $raw );
		self::assertSame( 'keep', $again['snapshots'][0]['retention'] ?? null, 'The cached list went with the saved setting: ' . $raw );
	}

	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_a_tick_killed_in_the_middle_of_a_backup_leaves_a_resumable_job(): void {
		// Enough new data that the backup step is still at work when the server is stopped.
		TestSite::add_upload( 'changed.bin', 256 );
		try {
			TestSite::idle( 600 );
			$id = TestSite::start();
			// Creating the job chained a tick; this request starts one where loopback requests fail.
			TestSite::cron( 3 );
			$caught = TestSite::wait_for_backup_tick( $id, 120 );

			try {
				TestSite::kill_server();

				$left = TestSite::job_document( $id );
				self::assertSame( 'running', $left['state'] ?? null );
				self::assertSame( $caught['lease_owner'], $left['lease_owner'] ?? null, 'The tick died holding its lease: it never came to save the job again.' );
				self::assertSame( $caught['ticks'], $left['ticks'] ?? null );
				$log = TestSite::job_log( $id );
				self::assertSame( 1, substr_count( $log, 'Backup started.' ), $log );
				self::assertStringNotContainsString( 'Snapshot saved.', $log, 'It was killed in the backup step.' );
			} finally {
				// Whatever the assertions say, the later tests need the site.
				TestSite::start_server();
			}
			$job = TestSite::wait_for( $id, 1800 );
			self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ) );
			self::assertSame( 1, substr_count( TestSite::job_log( $id ), 'Backup started.' ), 'The backup went on from its checkpoint; it did not start over.' );
			TestSite::idle( 600 );
			$cli = TestSite::restic();
			self::assertStringContainsString( 'no errors were found', $cli->must( [ 'check' ] ) );
			self::assertSame( '', trim( $cli->must( [ 'list', 'locks', '--no-lock' ] ) ), 'No lock remains.' );
		} finally {
			// Left behind, the file would be part of every later test's backup.
			TestSite::remove_upload( 'changed.bin' );
		}
	}

	public function test_invalid_settings_are_refused_with_an_error_for_each_field(): void {
		[ $status, $error, $raw ] = TestSite::api(
			'PUT',
			'/settings',
			[
				'values' => [
					'retention.keep.within'          => '0d',
					'notifications.email.recipients' => 'nobody',
				],
			]
		);
		self::assertSame( 400, $status, $raw );
		self::assertArrayHasKey( 'retention.keep.within', $error['data']['fields'] ?? [], $raw );
		self::assertArrayHasKey( 'notifications.email.recipients', $error['data']['fields'] ?? [], $raw );
	}

	public function test_an_exclude_pattern_that_would_leave_out_the_site_is_refused_with_the_folder(): void {
		[ , $before, $raw ] = TestSite::api( 'GET', '/settings' );
		self::assertIsArray( $before['values']['backup.excludes'] ?? null, $raw );

		[ $status, $error, $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'backup.excludes' => [ 'cache', '/*' ] ] ] );

		self::assertSame( 400, $status, $raw );
		self::assertSame(
			'The pattern "/*" would leave out ' . realpath( TestSite::root() ) . ', or everything in it. A pattern may leave out files and folders inside the WordPress, content and uploads folders and the additional directories, but not one of these folders, nor everything in one. Remove the pattern or make it narrower.',
			$error['data']['fields']['backup.excludes'] ?? null,
			$raw
		);
		[ , $after, $raw ] = TestSite::api( 'GET', '/settings' );
		self::assertSame( $before['values']['backup.excludes'], $after['values']['backup.excludes'] ?? null, $raw );
	}

	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_maintenance_jobs_and_the_dashboard(): void {
		TestSite::idle( 600 );
		$ids = [];
		foreach ( [ 'prune', 'check' ] as $type ) {
			[ $status, $started, $raw ] = TestSite::api( 'POST', '/jobs', [ 'type' => $type ] );
			self::assertSame( 201, $status, $raw );
			$ids[ $type ] = $started['job']['id'];
			$job          = TestSite::wait_for( $ids[ $type ], 1800 );
			self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job['error'] ) );
			TestSite::idle( 600 );
		}

		[ $status, $dashboard, $raw ] = TestSite::api( 'GET', '/status' );
		self::assertSame( 200, $status, $raw );
		self::assertSame( 'plugin', $dashboard['retention']['mode'] ?? null, $raw );
		// Measured after the backups and again after the prune: what restic finds in the repository's data directory.
		$packs = array_filter( explode( "\n", TestSite::restic()->must( [ 'list', 'packs', '--no-lock' ] ) ) );
		self::assertSame( count( $packs ), $dashboard['repository']['usage']['packs'] ?? null, $raw );
		self::assertGreaterThan( 1048576, $dashboard['repository']['usage']['bytes'] ?? 0, $raw );
		self::assertGreaterThan( 0, $dashboard['maintenance']['prune']['finished'] ?? 0, $raw );
		self::assertIsInt( $dashboard['maintenance']['prune']['reclaimable_bytes'] ?? null, $raw );
		self::assertSame( 0, $dashboard['maintenance']['check']['errors'] ?? null, $raw );
		self::assertSame( [ 0, 0 ], [ $dashboard['maintenance']['check']['packs_unverified_memory'] ?? null, $dashboard['maintenance']['check']['blobs_unverified_memory'] ?? null ], 'The check verified all it sampled. ' . $raw );
		self::assertSame( [ 'good', 'The backup repository passed its last check' ], array_slice( self::check_health(), 0, 2 ) );
		self::assertNull( $dashboard['check_alert'] ?? null, $raw );
		// By its ID, not by its place: IDs begin with the second of creation, and two jobs of the
		// same second sort by their random ends.
		$recent = array_column( $dashboard['recent_jobs'] ?? [], 'type_label', 'id' );
		self::assertSame( 'Check', $recent[ $ids['check'] ] ?? null, $raw );
		$cli = TestSite::restic();
		self::assertStringContainsString( 'no errors were found', $cli->must( [ 'check' ] ) );

		// While a tick holds the runner lock, the cache is not deleted under it.
		$lock = fopen( TestSite::root() . '/wp-content/' . PrivateDirectory::NAME . '/runner.lock', 'c' );
		self::assertNotFalse( $lock );
		try {
			self::assertTrue( flock( $lock, LOCK_EX | LOCK_NB ) );
			[ $status, , $raw ] = TestSite::api( 'DELETE', '/cache' );
		} finally {
			// Whatever happens above, no job of a later test may find the runner lock taken.
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
		self::assertSame( 409, $status, $raw );
		// An active job answers 409 as well: wait for it here, so that the loop below only
		// waits for a heartbeat that holds the lock for a moment.
		TestSite::idle( 600 );
		for ( $attempt = 0; $attempt < 10; $attempt++ ) {
			[ $status, $cleared, $raw ] = TestSite::api( 'DELETE', '/cache' );
			if ( 409 !== $status ) {
				break;
			}
			sleep( 1 ); // A heartbeat may hold the lock for a moment.
		}
		self::assertSame( 200, $status, $raw );
		self::assertSame( 0, $cleared['cache_bytes'] ?? null, $raw );
	}

	/**
	 * The Site Health test of the last check, as Tools > Site Health runs it.
	 *
	 * @return array{string, string, string} Status, label, and the description as text.
	 */
	private static function check_health(): array {
		$output = TestSite::php(
			'
			$tests  = apply_filters( "site_status_tests", [ "direct" => [], "async" => [] ] );
			$result = call_user_func( $tests["direct"]["backups_for_restic_check"]["test"] );
			echo "\n", wp_json_encode( [ $result["status"], $result["label"], html_entity_decode( wp_strip_all_tags( $result["description"] ), ENT_QUOTES ) ] );
			'
		);
		$result = json_decode( TestSite::last_line( $output ), true );
		self::assertIsArray( $result, $output );
		return [ (string) $result[0], (string) $result[1], (string) $result[2] ];
	}

	/**
	 * Records a last check as the recording step of a check job does.
	 *
	 * @param array<string, mixed>|null $last The record; null removes it.
	 */
	private static function record_check( ?array $last ): void {
		TestSite::php(
			'
			$state = get_option( "backups_for_restic_state" );
			$last  = json_decode( $arguments[0], true );
			if ( null === $last ) {
				unset( $state["last_check"] );
			} else {
				$state["last_check"] = $last;
			}
			update_option( "backups_for_restic_state", $state, false );
			',
			[ (string) json_encode( $last ) ]
		);
	}

	/**
	 * A check that memory kept from verifying packs it sampled is not called verified or passed
	 * anywhere (ADR 0022): the status says how many packs and blobs, Site Health recommends the two
	 * ways out, the command line ends with a warning and not with success, and the e-mail says it
	 * once. A check recorded before the counts is read from its findings. A check that verified
	 * all it sampled reads as before (test_maintenance_jobs_and_the_dashboard).
	 */
	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_a_check_that_memory_kept_from_verifying_is_told_everywhere_with_the_ways_out(): void {
		TestSite::idle( 600 );
		$kept = TestSite::php( 'echo "\n", wp_json_encode( get_option( "backups_for_restic_state" )["last_check"] ?? null );' );
		$kept = json_decode( TestSite::last_line( $kept ), true );
		$ways = 'Raise PHP\'s memory limit and check again, or verify the repository with "restic check --read-data" on another computer.';
		try {
			self::record_check(
				[
					'job'      => '20270115T030000Z-0c0e01',
					'finished' => time() - 7200,
					'result'   => [
						'errors'                  => 0,
						'warnings'                => 2,
						'packs_read'              => 10,
						'bytes_read'              => 20971520,
						'packs_unverified_memory' => 2,
						'blobs_unverified_memory' => 3002,
					],
					'counts'   => [
						'warning:pack_memory'        => 1,
						'warning:pack_header_memory' => 1,
					],
					'findings' => [],
				]
			);
			[ $status, $dashboard, $raw ] = TestSite::api( 'GET', '/status' );
			self::assertSame( 200, $status, $raw );
			self::assertSame( [ 2, 3002 ], [ $dashboard['maintenance']['check']['packs_unverified_memory'] ?? null, $dashboard['maintenance']['check']['blobs_unverified_memory'] ?? null ], $raw );
			self::assertSame(
				[
					'recommended',
					'The last backup check could not verify all the data it sampled',
					'The last check finished 2 hours ago and found no errors in the data it could verify. 2 of the packs that the check downloaded could not be verified in the memory that PHP had left. 3002 blobs were not opened and may still be damaged. ' . $ways,
				],
				self::check_health()
			);

			// Recorded before the counts: the packs are read from the findings, the blobs are not known.
			self::record_check(
				[
					'job'      => '20270115T030000Z-0c0e02',
					'finished' => time() - 7200,
					'result'   => [
						'errors'     => 0,
						'warnings'   => 3,
						'packs_read' => 10,
						'bytes_read' => 20971520,
					],
					'counts'   => [
						'warning:pack_memory'    => 1,
						'warning:pack_unindexed' => 2,
					],
					'findings' => [],
				]
			);
			[ $status, $dashboard, $raw ] = TestSite::api( 'GET', '/status' );
			self::assertSame( 200, $status, $raw );
			self::assertSame( 1, $dashboard['maintenance']['check']['packs_unverified_memory'] ?? null, $raw );
			self::assertArrayHasKey( 'blobs_unverified_memory', $dashboard['maintenance']['check'] ?? [], $raw );
			self::assertNull( $dashboard['maintenance']['check']['blobs_unverified_memory'], $raw );
			self::assertStringEndsWith( '1 of the packs that the check downloaded could not be verified in the memory that PHP had left. Its blobs were not opened and may still be damaged. ' . $ways, self::check_health()[2] );
		} finally {
			self::record_check( is_array( $kept ) ? $kept : null );
		}
		self::assertSame( 'good', self::check_health()[0], 'The check that ran before is back.' );

		// The command line: a check that found no errors ends with the warning, one with damage
		// warns before its error. The lines are the command's own: on PHP 8.5 and later, WP-CLI's
		// code prints deprecations around them (TestSite::answer_lines()).
		$report              = static fn ( array $result ): array => TestSite::wp(
			[
				'eval',
				'$command = ( new ReflectionClass( BackupsForRestic\WordPress\CliCommand::class ) )->newInstanceWithoutConstructor();
				( new ReflectionMethod( $command, "report_check" ) )->invoke( $command, json_decode( ' . var_export( (string) json_encode( $result ), true ) . ', true ) );',
			]
		);
		$read                = [
			'warnings'                => 2,
			'packs_read'              => 10,
			'blobs_verified'          => 500,
			'packs_unverified_memory' => 2,
			'blobs_unverified_memory' => 3002,
		];
		[ $status, $output ] = $report( [ 'errors' => 0 ] + $read );
		self::assertSame( 0, $status, $output );
		self::assertSame( [ 'Warning: The check found no errors in the data it could verify. 2 of the packs that the check downloaded could not be verified in the memory that PHP had left. 3002 blobs were not opened and may still be damaged. ' . $ways . ' 10 packs read, 500 blobs verified, 2 warnings.' ], TestSite::answer_lines( $output ) );
		[ $status, $output ] = $report( [ 'errors' => 1 ] + $read );
		self::assertSame( 1, $status, $output );
		self::assertSame( [ 'Warning: 2 of the packs that the check downloaded could not be verified in the memory that PHP had left. 3002 blobs were not opened and may still be damaged. ' . $ways, 'Error: The check found 1 errors. 10 packs read, 500 blobs verified, 2 warnings.' ], TestSite::answer_lines( $output ) );
		[ $status, $output ] = $report(
			[
				'errors'                  => 0,
				'packs_unverified_memory' => 0,
			] + $read
		);
		self::assertSame( [ 0, [ 'Success: The check found no errors. 10 packs read, 500 blobs verified, 2 warnings.' ] ], [ $status, TestSite::answer_lines( $output ) ] );

		$mail = TestSite::php(
			'
			[ $subject, $body ] = BackupsForRestic\WordPress\WpMailer::compose( new BackupsForRestic\Notifications\Notice( BackupsForRestic\Notifications\NoticeKind::CheckUnverified, time(), "check", $arguments[0], "", 0, 2 ) );
			echo $subject, "\n", $body;
			',
			[ '20270115T030000Z-0c0e01' ]
		);
		self::assertStringContainsString( '] The backup check could not verify all the data it sampled', $mail );
		self::assertStringContainsString( '2 of the packs that the check downloaded could not be verified in the memory that PHP had left. Their blobs were not opened and may still be damaged. ' . $ways, $mail );
		self::assertStringContainsString( 'You will not get another e-mail about this until a check has verified all the data it sampled.', $mail );
	}

	/**
	 * Values of the layout marker as get_option() returns them. Null stands for a row that
	 * holds a serialized null (N;), which WordPress decodes to what it answers for a missing
	 * option; such a row exists and is therefore malformed, not the layout before numbers.
	 *
	 * @return iterable<string, array{string|list<int>|null}>
	 */
	public static function unsupported_layouts(): iterable {
		yield 'newer' => [ '2' ];
		yield 'damaged numeral' => [ '2x' ];
		yield 'empty' => [ '' ];
		yield 'zero' => [ '0' ];
		yield 'array' => [ [ 2 ] ];
		yield 'serialized null' => [ null ];
	}

	/** @param string|list<int>|null $value Unsupported option value. */
	#[DataProvider( 'unsupported_layouts' )]
	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_an_unsupported_options_layout_keeps_the_plugin_inert( string|array|null $value ): void {
		TestSite::idle( 600 );
		$db        = self::site_database();
		$select    = "SELECT option_value FROM wp_options WHERE option_name = 'backups_for_restic_schema_version'";
		$stored    = $db->rows( $select )[0]['option_value'] ?? null;
		$raw_value = is_string( $value ) ? $value : serialize( $value );
		self::assertSame( '1', $stored, 'The plugin recorded the layout of its options on its first request.' );

		try {
			$db->execute( "UPDATE wp_options SET option_value = '" . $db->mysqli->real_escape_string( $raw_value ) . "' WHERE option_name = 'backups_for_restic_schema_version'" );
			[ $status, $answer, $raw ] = TestSite::api( 'GET', '/status' );
			self::assertSame( 404, $status, $raw );
			self::assertSame( 'rest_no_route', $answer['code'] ?? null, 'No route of the plugin is registered: ' . $raw );
			TestSite::cron();
			self::assertSame( $raw_value, $db->rows( $select )[0]['option_value'] ?? null, 'An unsupported marker is never overwritten.' );
		} finally {
			$db->execute( "UPDATE wp_options SET option_value = '1' WHERE option_name = 'backups_for_restic_schema_version'" );
		}

		[ $status, , $raw ] = TestSite::api( 'GET', '/status' );
		self::assertSame( 200, $status, 'With its own layout number the plugin works again: ' . $raw );
	}

	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_a_refused_schema_write_keeps_the_plugin_inert_until_it_can_be_recorded(): void {
		TestSite::idle( 600 );
		$db     = self::site_database();
		$filter = TestSite::root() . '/wp-content/mu-plugins/bfr-refuse-schema.php';
		self::assertFileDoesNotExist( $filter );
		try {
			file_put_contents(
				$filter,
				'<?php add_filter( "query", static fn ( $sql ) => str_starts_with( $sql, "INSERT " ) && str_contains( $sql, "backups_for_restic_schema_version" ) ? "" : $sql );'
			);
			$db->execute( "DELETE FROM wp_options WHERE option_name = 'backups_for_restic_schema_version'" );

			[ $status, $answer, $raw ] = TestSite::api( 'GET', '/status' );
			self::assertSame( 404, $status, $raw );
			self::assertSame( 'rest_no_route', $answer['code'] ?? null, $raw );
			self::assertSame( [], $db->rows( "SELECT option_value FROM wp_options WHERE option_name = 'backups_for_restic_schema_version'" ), 'The refused write did not record the layout.' );
		} finally {
			unlink( $filter );
			TestSite::php( 'update_option( "backups_for_restic_schema_version", 1, true );' );
		}

		[ $status, , $raw ] = TestSite::api( 'GET', '/status' );
		self::assertSame( 200, $status, $raw );
	}

	/** @return iterable<string, array{string, bool, bool}> */
	public static function racing_layouts(): iterable {
		yield 'newer, autoloaded' => [ '2', true, false ];
		yield 'newer, not autoloaded' => [ '2', false, false ];
		yield 'same, not autoloaded' => [ '1', false, true ];
		yield 'malformed' => [ '2x', true, false ];
	}

	#[DataProvider( 'racing_layouts' )]
	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_a_layout_written_between_the_read_and_insert_is_preserved( string $value, bool $autoload, bool $supported ): void {
		TestSite::idle( 600 );
		$output = TestSite::php(
			'
			global $wpdb;
			$name = "backups_for_restic_schema_version";
			$version = new BackupsForRestic\Storage\SchemaVersion( new BackupsForRestic\WordPress\WpOptions() );
			$filter = static function ( $sql ) use ( &$filter, $wpdb, $name, $arguments ) {
				if ( str_starts_with( $sql, "INSERT " ) && str_contains( $sql, $name ) ) {
					remove_filter( "query", $filter );
					// Another request wins after the cached missing read, immediately before INSERT.
					$wpdb->query( $wpdb->prepare(
						"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)",
						$wpdb->options, $name, $arguments[0], $arguments[1]
					) );
				}
				return $sql;
			};
			try {
				delete_option( $name );
				$before = $version->stored();
				add_filter( "query", $filter );
				$upgraded = $version->upgrade();
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM %i WHERE option_name = %s", $wpdb->options, $name ), ARRAY_A );
				echo "\n", json_encode( [ $before, $upgraded, $version->is_supported(), $row ] );
			} finally {
				remove_filter( "query", $filter );
				update_option( $name, 1, true );
			}
			',
			[ $value, $autoload ? 'on' : 'off' ]
		);
		self::assertSame(
			[
				0,
				$supported,
				$supported,
				[
					'option_value' => $value,
					'autoload'     => $autoload ? 'on' : 'off',
				],
			],
			json_decode( TestSite::last_line( $output ), true ),
			$output
		);
	}

	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_an_unreadable_job_blocks_new_jobs_and_repository_changes_with_an_explanation(): void {
		TestSite::idle( 600 );
		$id = '20990101T000000Z-abcdef';
		try {
			TestSite::php(
				'
				$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] );
				$store = $container->jobs();
				$job = new BackupsForRestic\Jobs\Job( $arguments[1], BackupsForRestic\Jobs\JobType::Backup, "manual", time() );
				$document = $job->to_array();
				$document["schema"] = BackupsForRestic\Jobs\Job::SCHEMA + 1;
				$document["state"] = "succeeded";
				BackupsForRestic\Storage\Files::write_atomic( $store->directory( $job ) . "/job.json", json_encode( $document ) );
				',
				[ TestSite::PLUGIN, $id ]
			);
			$requests = [
				'/jobs'            => [],
				'/repository/save' => TestSite::connection(),
			];
			foreach ( $requests as $route => $body ) {
				[ $status, $answer, $raw ] = TestSite::api( 'POST', $route, $body );
				self::assertSame( 409, $status, $raw );
				self::assertSame( 'backups_for_restic_job_unreadable', $answer['code'] ?? null, $raw );
				self::assertStringContainsString( 'A newer version of the plugin may have written it: install that version.', $answer['data']['hint'] ?? '', $raw );
			}
		} finally {
			TestSite::php(
				'$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] ); BackupsForRestic\Storage\Files::remove_tree( $container->private_dir()->path . "/jobs/" . $arguments[1] );',
				[ TestSite::PLUGIN, $id ]
			);
		}
	}

	/** @param string|list<int>|null $value Unsupported option value. */
	#[DataProvider( 'unsupported_layouts' )]
	#[Depends( 'test_setup_and_backup_through_wp_cron_restore_with_restic' )]
	public function test_deactivation_leaves_jobs_alone_when_the_options_layout_is_unsupported( string|array|null $value ): void {
		TestSite::idle( 600 );
		$output = TestSite::php(
			'
			require_once ABSPATH . "wp-admin/includes/plugin.php";
			$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/" . $arguments[0] );
			$store = $container->jobs();
			$job = $store->create( BackupsForRestic\Jobs\JobType::Backup, "manual", time() );
			$directory = $store->directory( $job );
			$before = file_get_contents( $directory . "/job.json" );
			try {
				$value = json_decode( $arguments[1], true, 512, JSON_THROW_ON_ERROR );
				if ( null === $value ) {
					// update_option() cannot store a null. The row is written as a tool or a
					// hand writes it, and the caches of this request forget the old value.
					global $wpdb;
					$wpdb->update( $wpdb->options, [ "option_value" => "N;" ], [ "option_name" => "backups_for_restic_schema_version" ] );
					wp_cache_delete( "backups_for_restic_schema_version", "options" );
					wp_cache_delete( "alloptions", "options" );
					wp_cache_delete( "notoptions", "options" );
				} else {
					update_option( "backups_for_restic_schema_version", $value, true );
				}
				deactivate_plugins( $arguments[0] );
				echo "\n", json_encode( [
					$before === file_get_contents( $directory . "/job.json" ),
					is_file( $directory . "/cancel-requested" ),
					get_option( "backups_for_restic_schema_version" ),
					wp_next_scheduled( "backups_for_restic_heartbeat" ),
				] );
			} finally {
				BackupsForRestic\Storage\Files::remove_tree( $directory );
				update_option( "backups_for_restic_schema_version", 1, true );
				activate_plugin( $arguments[0] );
			}
			',
			[ TestSite::PLUGIN, json_encode( $value, JSON_THROW_ON_ERROR ) ]
		);
		self::assertSame( [ true, false, $value, false ], json_decode( TestSite::last_line( $output ), true ), 'Deactivation unschedules events without reading or changing the job: ' . $output );
	}
}
