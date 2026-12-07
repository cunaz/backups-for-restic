<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use PHPUnit\Framework\Attributes\DependsExternal;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Tests\Support\TestSite;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * What an administrator does to a site that is set up, around running jobs: asking for the
 * recovery kit, changing the repository, cancelling, deactivating the plugin, entering the
 * repository password again, finding the job of a confirmation whose answer was lost. Runs on
 * the site and repository that WordPressSiteTest set up.
 */
final class JobControlTest extends TestCase {

	private const string SETUP = 'test_setup_and_backup_through_wp_cron_restore_with_restic';

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'Run bin/install-test-tools.sh, bin/test-site.sh install and bin/test-site.sh start first.' );
		}
	}

	/**
	 * Starts a backup with enough new data to be caught in the middle, and waits until a tick
	 * is in it.
	 *
	 * @return string Job ID.
	 */
	private static function backup_in_progress( string $file ): string {
		TestSite::add_upload( $file, 512 );
		try {
			TestSite::idle( 600 );
			$id = TestSite::start();
			// Creating the job chained a tick; this request starts one where loopback requests fail.
			TestSite::cron( 3 );
			TestSite::wait_for_backup_tick( $id, 120 );
			return $id;
		} catch ( \Throwable $failure ) {
			// The caller's cleanup is not reached; left behind, the file would be in every later backup.
			TestSite::remove_upload( $file );
			throw $failure;
		}
	}

	/**
	 * Enters the repository password again, as the Settings tab does, and waits for the unlock.
	 *
	 * @return array<mixed> The unlock job, or an empty array if none was created.
	 */
	private static function unlock_again(): array {
		[ $status, $answer ] = TestSite::api(
			'POST',
			'/repository/connect',
			[
				'user_password' => TestSite::ADMIN_PASSWORD,
				'password'      => TestSite::$repository_password,
			]
		);
		return 201 === $status ? TestSite::wait_for( (string) ( $answer['job']['id'] ?? '' ), 600 ) : [];
	}

	private static function locks(): string {
		return trim( TestSite::restic()->must( [ 'list', 'locks', '--no-lock' ] ) );
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_the_recovery_kit_needs_the_wordpress_password_of_the_administrator(): void {
		[ , $settings ] = TestSite::api( 'GET', '/settings' );
		$before         = (array) ( $settings['kit_views'] ?? [] );
		foreach ( [ [], [ 'user_password' => 'not the password' ], [ 'user_password' => TestSite::$repository_password ] ] as $proof ) {
			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/recovery-kit', $proof );
			self::assertSame( 403, $status, $raw );
			self::assertSame( 'backups_for_restic_wrong_user_password', $refused['code'] ?? null, $raw );
			self::assertStringNotContainsString( TestSite::$repository_password, $raw );
		}

		// A refused request showed nothing, so nothing is recorded for it.
		[ , $settings ] = TestSite::api( 'GET', '/settings' );
		self::assertSame( $before, (array) ( $settings['kit_views'] ?? [] ) );
		$recorded = count( $before );
		$asked    = time();

		[ $status, $answer, $raw ] = TestSite::api( 'POST', '/recovery-kit', [ 'user_password' => TestSite::ADMIN_PASSWORD ] );
		self::assertSame( 200, $status, $raw );
		self::assertStringContainsString( "RESTIC_PASSWORD='" . TestSite::$repository_password . "'", (string) ( $answer['recovery_kit'] ?? '' ) );
		self::assertStringContainsString( TestSite::server()->url( 'site' ), (string) $answer['recovery_kit'] );

		// Who saw it, when and on which way.
		[ , $settings, $raw ] = TestSite::api( 'GET', '/settings' );
		$views                = (array) ( $settings['kit_views'] ?? [] );
		self::assertCount( min( 5, $recorded + 1 ), $views, $raw );
		self::assertSame( [ 'admin', 'settings' ], [ $views[0]['login'] ?? null, $views[0]['via'] ?? null ], $raw );
		self::assertGreaterThanOrEqual( $asked, $views[0]['at'] ?? 0, $raw );
		if ( $recorded < 5 ) {
			// Only the latest five are listed; as long as all are, the first is the wizard's.
			self::assertSame( 'create', $views[ count( $views ) - 1 ]['via'] ?? null, 'The wizard showed it first: ' . $raw );
		}
		self::assertStringNotContainsString( TestSite::$repository_password, $raw );
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_running_job_keeps_its_repository_and_can_be_cancelled(): void {
		$id = self::backup_in_progress( 'cancelled.bin' );
		try {
			$this->refuse_changes_and_cancel( $id );
		} finally {
			TestSite::remove_upload( 'cancelled.bin' );
		}
	}

	private function refuse_changes_and_cancel( string $id ): void {
		self::assertNotSame( '', self::locks(), 'The backup holds its lock.' );

		// Nothing that the job works with changes under it.
		$requests = [
			[ 'POST', '/repository/save', TestSite::connection() ],
			[ 'POST', '/repository/create', [ 'user_password' => TestSite::ADMIN_PASSWORD ] ],
			[
				'POST',
				'/repository/connect',
				[
					'user_password' => TestSite::ADMIN_PASSWORD,
					'password'      => 'another password',
				],
			],
			[ 'DELETE', '/cache', null ],
			[ 'DELETE', '/repository/ca-certificate', null ],
			[ 'POST', '/repository/ca-certificate', [ 'pem' => (string) file_get_contents( TestSite::server()->certificate ) ] ],
			[ 'POST', '/jobs', [ 'type' => 'check' ] ],
		];
		foreach ( $requests as [ $method, $route, $data ] ) {
			[ $status, $refused, $raw ] = TestSite::api( $method, $route, $data );
			self::assertSame( 409, $status, $method . ' ' . $route . ': ' . $raw );
			self::assertSame( 'backups_for_restic_job_conflict', $refused['code'] ?? null, $method . ' ' . $route . ': ' . $raw );
		}

		[ $status, $answer, $raw ] = TestSite::api( 'POST', '/jobs/' . $id . '/cancel' );
		self::assertSame( 200, $status, $raw );
		self::assertTrue( $answer['job']['cancel_requested'] ?? null, $raw );

		$job = TestSite::wait_for( $id, 300 );
		self::assertSame( 'cancelled', $job['state'], (string) json_encode( $job ) );
		self::assertNull( $job['error'] ?? null );
		self::assertStringNotContainsString( 'Snapshot saved.', TestSite::job_log( $id ) );
		self::assertSame( '', self::locks(), 'The cleanup released the lock.' );
		self::assertDirectoryDoesNotExist( TestSite::private_dir() . '/jobs/' . $id . '/backup', 'The checkpoint of a cancelled backup is of no use.' );
		self::assertStringContainsString( 'no errors were found', TestSite::restic()->must( [ 'check' ] ) );
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_deactivating_the_plugin_ends_the_running_job_and_releases_its_lock(): void {
		$id = self::backup_in_progress( 'deactivated.bin' );
		self::assertNotSame( '', self::locks(), 'The backup holds its lock.' );

		try {
			TestSite::plugin( false );

			// Nothing drives the job from here on: no tick comes after the deactivation.
			$left = TestSite::wait_for_end( $id, 120 );
			self::assertSame( 'cancelled', $left['state'], (string) json_encode( $left ) );
			self::assertStringContainsString( '"reason":"deactivation"', TestSite::job_log( $id ) );
			self::assertSame( '', self::locks(), 'No lock stays in the repository for half an hour.' );
			self::assertStringEndsWith( 'heartbeat=false', TestSite::php( 'echo "\nheartbeat=", var_export( wp_next_scheduled( "backups_for_restic_heartbeat" ), true );' ), 'The heartbeat is unscheduled.' );
			[ $status ] = TestSite::api( 'GET', '/status' );
			self::assertSame( 404, $status, 'The plugin is off.' );
		} finally {
			TestSite::plugin( true );
			TestSite::remove_upload( 'deactivated.bin' );
		}

		[ $status, $dashboard, $raw ] = TestSite::api( 'GET', '/status' );
		self::assertSame( 200, $status, $raw );
		self::assertTrue( $dashboard['setup_completed'] ?? null, 'Deactivation keeps all data.' );
		self::assertNull( $dashboard['active_job'] ?? null, $raw );
		self::assertStringContainsString( 'no errors were found', TestSite::restic()->must( [ 'check' ] ) );
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_wrong_repository_password_fails_the_unlock_and_leaves_the_working_one_in_place(): void {
		TestSite::idle( 600 );
		[ , $before ] = TestSite::api( 'GET', '/status' );
		self::assertNotSame( '', (string) ( $before['last_backup']['snapshot'] ?? '' ), 'The site has a backup in this repository.' );

		[ $status, $answer, $raw ] = TestSite::api(
			'POST',
			'/repository/connect',
			[
				'user_password' => TestSite::ADMIN_PASSWORD,
				'password'      => 'not the password of this repository',
			]
		);
		try {
			self::assertSame( 201, $status, $raw );
			self::assertSame( 'unlock', $answer['job']['type'] ?? null, $raw );
			$job = TestSite::wait_for( (string) $answer['job']['id'], 600 );
			self::assertSame( 'failed', $job['state'], (string) json_encode( $job ) );
			self::assertSame( 'wrong_password', $job['error']['code'] ?? null, (string) json_encode( $job ) );
			self::assertStringNotContainsString( 'not the password of this repository', (string) json_encode( $job ), 'What was entered is a secret like the stored one.' );
			// The password that works and the key stay: the site's backups do not depend on what
			// somebody typed into the form.
			[ $status, $listed, $raw ] = TestSite::api( 'GET', '/snapshots&fresh=1' );
			self::assertSame( 200, $status, $raw );
			self::assertNotSame( [], $listed['snapshots'] ?? [], $raw );
			[ $status, $kit, $raw ] = TestSite::api( 'POST', '/recovery-kit', [ 'user_password' => TestSite::ADMIN_PASSWORD ] );
			self::assertSame( 200, $status, $raw );
			self::assertStringContainsString( "RESTIC_PASSWORD='" . TestSite::$repository_password . "'", (string) ( $kit['recovery_kit'] ?? '' ), 'The kit names the password that opens the repository.' );
		} catch ( \Throwable $failure ) {
			// The later tests need the repository: the right password back, whatever went wrong here.
			TestSite::idle( 600 );
			self::unlock_again();
			throw $failure;
		}

		[ $status, $answer, $raw ] = TestSite::api(
			'POST',
			'/repository/connect',
			[
				'user_password' => TestSite::ADMIN_PASSWORD,
				'password'      => TestSite::$repository_password,
			]
		);
		self::assertSame( 201, $status, $raw );
		self::assertStringContainsString( "RESTIC_PASSWORD='" . TestSite::$repository_password . "'", (string) ( $answer['recovery_kit'] ?? '' ) );
		$job = TestSite::wait_for( (string) $answer['job']['id'], 600 );
		self::assertSame( 'succeeded', $job['state'], (string) json_encode( $job ) );

		[ $status, $listed, $raw ] = TestSite::api( 'GET', '/snapshots&fresh=1' );
		self::assertSame( 200, $status, $raw );
		self::assertNotSame( [], $listed['snapshots'] ?? [], $raw );
		[ , $after ] = TestSite::api( 'GET', '/status' );
		self::assertSame( $before['last_backup']['snapshot'], $after['last_backup']['snapshot'] ?? null, 'It is the same repository: what the plugin remembers about it stays.' );
		[ , $settings ] = TestSite::api( 'GET', '/settings' );
		self::assertSame( 64, strlen( (string) ( $settings['values']['repository.id'] ?? '' ) ), 'The unlock recorded which repository it opened.' );
	}

	/**
	 * While a wp-config.php constant of the connection fails the checks of its setting, entering
	 * the repository password is refused before anything is stored: no unlock job, which would
	 * stop at the repository's access, and no entered password kept beside the stored one.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_connect_is_refused_before_it_stores_anything_while_a_constant_fails_its_checks(): void {
		TestSite::idle( 600 );
		$constant = TestSite::root() . '/wp-content/mu-plugins/bfr-invalid-constant.php';
		self::assertFileDoesNotExist( $constant );
		$jobs      = glob( TestSite::private_dir() . '/jobs/*', GLOB_ONLYDIR );
		$candidate = 'echo "\n", null === ( new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ) )->secrets()->get( BackupsForRestic\Secrets\SecretName::RepositoryPasswordCandidate ) ? "none" : "kept";';
		self::assertSame( 'none', TestSite::last_line( TestSite::php( $candidate ) ), 'No entered password waits for an unlock.' );
		try {
			// A value that is no text: the setting of the user stays empty (CliTest).
			file_put_contents( $constant, '<?php define( "BACKUPS_FOR_RESTIC_REST_USERNAME", [ "backup" ] );' );
			[ $status, $refused, $raw ] = TestSite::api(
				'POST',
				'/repository/connect',
				[
					'user_password' => TestSite::ADMIN_PASSWORD,
					'password'      => 'entered while a constant is not valid',
				]
			);
			self::assertSame( 409, $status, $raw );
			self::assertSame( 'backups_for_restic_constant_invalid', $refused['code'] ?? null, $raw );
			self::assertArrayNotHasKey( 'job', $refused, $raw );
			self::assertSame( $jobs, glob( TestSite::private_dir() . '/jobs/*', GLOB_ONLYDIR ), 'No unlock job was created.' );
			self::assertSame( 'none', TestSite::last_line( TestSite::php( $candidate ) ), 'The entered password was not stored.' );
		} finally {
			unlink( $constant );
			// A job that a failing run created ends before the next test.
			TestSite::idle( 600 );
		}

		[ $status, , $raw ] = TestSite::api( 'GET', '/status' );
		self::assertSame( 200, $status, 'Without the constant the site is as it was: ' . $raw );
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_refused_certificate_setting_restores_the_original_file(): void {
		TestSite::idle( 600 );
		$file = TestSite::private_dir() . '/ca.pem';
		$hash = hash_file( 'sha256', $file );

		$status = TestSite::php(
			'
			wp_set_current_user( 1 );
			add_filter( "pre_update_option_backups_for_restic_settings", static fn ( $new, $old ) => $old, 10, 2 );
			$request = new WP_REST_Request( "DELETE", "/backups-for-restic/v1/repository/ca-certificate" );
			echo rest_do_request( $request )->get_status();
			'
		);

		self::assertSame( '500', trim( $status ) );
		self::assertSame( $hash, hash_file( 'sha256', $file ) );
		[ , $settings ] = TestSite::api( 'GET', '/settings' );
		self::assertSame( 'uploaded', $settings['values']['repository.ca_certificate'] ?? null );
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_certificate_with_its_private_key_is_refused_and_a_stored_one_is_not_printed(): void {
		TestSite::idle( 600 );
		$file        = TestSite::private_dir() . '/ca.pem';
		$stored      = (string) file_get_contents( $file );
		$certificate = (string) file_get_contents( TestSite::server()->certificate );
		// The server's own key, which openssl wrote next to its self-signed certificate.
		$key  = (string) file_get_contents( dirname( TestSite::server()->certificate ) . '/key.pem' );
		$line = explode( "\n", trim( $key ) )[1];
		try {
			// Before, both took the text, as OpenSSL read its first certificate and skipped the rest.
			$requests = [
				[ '/repository/ca-certificate', [ 'pem' => $certificate . $key ] ],
				[ '/repository/test', [ 'ca_certificate' => $certificate . $key ] + TestSite::connection() ],
			];
			foreach ( $requests as [ $route, $data ] ) {
				[ $status, $refused, $raw ] = TestSite::api( 'POST', $route, $data );
				self::assertSame( 400, $status, $route . ': ' . $raw );
				self::assertSame( 'backups_for_restic_certificate_private_key', $refused['code'] ?? null, $raw );
				self::assertStringNotContainsString( $line, $raw );
			}
			self::assertSame( $stored, file_get_contents( $file ), 'Nothing was stored.' );
			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/repository/ca-certificate', [ 'pem' => "Bag Attributes\n    friendlyName: Backup CA\n" . $certificate ] );
			self::assertSame( 400, $status, $raw );
			self::assertSame( 'backups_for_restic_certificate_not_only', $refused['code'] ?? null, $raw );

			// A file stored before, when the upload took the key with the certificate: the kit
			// printed both.
			file_put_contents( $file, $certificate . $key );
			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/recovery-kit', [ 'user_password' => TestSite::ADMIN_PASSWORD ] );
			self::assertSame( 409, $status, $raw );
			self::assertSame( 'backups_for_restic_ca_certificate_not_only', $refused['code'] ?? null, $raw );
			self::assertStringNotContainsString( $line, $raw );
			self::assertStringNotContainsString( TestSite::$repository_password, $raw );
			[ $status, $output ] = TestSite::wp( [ 'backups-for-restic', 'recovery-kit', '--force' ] );
			self::assertSame( 1, $status, $output );
			self::assertSame( 'Error: The stored CA certificate of the repository server holds more than certificates, so the recovery kit is not shown.', TestSite::last_line( $output ) );
			self::assertStringNotContainsString( $line, $output );
		} finally {
			file_put_contents( $file, $stored );
		}

		// The certificate alone is taken and printed, as before.
		[ $status, , $raw ] = TestSite::api( 'POST', '/repository/ca-certificate', [ 'pem' => "\n" . $certificate . "\n\n" ] );
		self::assertSame( 200, $status, $raw );
		self::assertSame( trim( $certificate ) . "\n", file_get_contents( $file ), 'The blocks alone are stored.' );
		[ $status, $answer, $raw ] = TestSite::api( 'POST', '/recovery-kit', [ 'user_password' => TestSite::ADMIN_PASSWORD ] );
		self::assertSame( 200, $status, $raw );
		self::assertStringContainsString( trim( $certificate ), (string) ( $answer['recovery_kit'] ?? '' ) );
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_repository_requests_verify_certificates_whatever_the_sites_filters_say(): void {
		TestSite::idle( 600 );
		$certificate = (string) file_get_contents( TestSite::server()->certificate );
		try {
			// The server's certificate is from its own authority. Without it uploaded, nothing may be sent there.
			[ $status, , $raw ] = TestSite::api( 'DELETE', '/repository/ca-certificate' );
			self::assertSame( 200, $status, $raw );
			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/repository/test', TestSite::connection() );
			self::assertSame( 502, $status, $raw );
			self::assertSame( 'backups_for_restic_repository_unreachable', $refused['code'] ?? null, $raw );

			// The Doctor says so as well, as a hint: a server may be down for a moment.
			self::assertSame( [ 'recommended', 'unreachable' ], self::finding( 'repository_server', true ) );

			// A certificate that comes with the test is used for that test, and for nothing after it.
			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/repository/test', [ 'ca_certificate' => 'not a certificate' ] + TestSite::connection() );
			self::assertSame( 400, $status, $raw );
			self::assertSame( 'backups_for_restic_invalid_certificate', $refused['code'] ?? null, $raw );
			[ $status, $tested, $raw ] = TestSite::api( 'POST', '/repository/test', [ 'ca_certificate' => $certificate ] + TestSite::connection() );
			self::assertSame( 200, $status, $raw );
			self::assertTrue( $tested['report']['exists'] ?? null, $raw );
			[ , $settings ] = TestSite::api( 'GET', '/settings' );
			self::assertSame( 'none', $settings['values']['repository.ca_certificate'] ?? null, 'A test stores nothing.' );
			[ $status, , $raw ] = TestSite::api( 'POST', '/repository/test', TestSite::connection() );
			self::assertSame( 502, $status, 'The certificate of the last test is gone: ' . $raw );

			// A snippet that switches verification off for the whole site does not reach these requests.
			TestSite::hostile_filters( true );
			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/repository/test', TestSite::connection() );
			self::assertSame( 502, $status, 'The certificate was accepted without being verified: ' . $raw );
			self::assertSame( 'backups_for_restic_repository_unreachable', $refused['code'] ?? null, $raw );

			// And the uploaded certificate still counts while the snippet is active.
			[ $status, , $raw ] = TestSite::api( 'POST', '/repository/ca-certificate', [ 'pem' => $certificate ] );
			self::assertSame( 200, $status, $raw );
			[ $status, $tested, $raw ] = TestSite::api( 'POST', '/repository/test', TestSite::connection() );
			self::assertSame( 200, $status, $raw );
			self::assertTrue( $tested['report']['exists'] ?? null, $raw );
		} finally {
			TestSite::hostile_filters( false );
			TestSite::api( 'POST', '/repository/ca-certificate', [ 'pem' => $certificate ] );
		}
		self::assertSame( [ 'good', 'reached' ], self::finding( 'repository_server', true ) );
		self::assertSame( [ 'good', 'off' ], self::finding( 'jit', false ), 'The test site runs without the JIT compiler.' );
	}

	/**
	 * One finding of the Doctor.
	 *
	 * @return array{string, string} Status and code.
	 */
	private static function finding( string $id, bool $fresh ): array {
		[ $status, $environment, $raw ] = TestSite::api( 'GET', '/environment' . ( $fresh ? '&fresh=1' : '' ) );
		self::assertSame( 200, $status, $raw );
		$found = array_values( array_filter( $environment['checks'] ?? [], static fn ( mixed $check ): bool => is_array( $check ) && $id === ( $check['id'] ?? null ) ) );
		return [ (string) ( $found[0]['status'] ?? '' ), (string) ( $found[0]['code'] ?? '' ) ];
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_changed_salts_are_repaired_by_entering_the_two_passwords_again(): void {
		TestSite::idle( 600 );
		$before = TestSite::restic()->must( [ 'snapshots', '--json', '--no-lock' ] );

		// Somebody replaces a security key in wp-config.php: nothing that is stored decrypts any more.
		$config   = TestSite::root() . '/wp-config.php';
		$original = (string) file_get_contents( $config );
		$changed  = preg_replace( "/(define\\(\\s*'NONCE_SALT',\\s*')[^']*('\\s*\\);)/", '${1}' . bin2hex( random_bytes( 32 ) ) . '${2}', $original, 1, $count );
		self::assertSame( 1, $count );
		file_put_contents( $config, (string) $changed );
		try {
			// The web server's opcode cache looks at the file again after two seconds.
			sleep( 3 );

			[ , $environment, $raw ] = TestSite::api( 'GET', '/environment' );
			$secrets                 = array_values( array_filter( $environment['checks'] ?? [], static fn ( mixed $check ): bool => is_array( $check ) && 'secrets' === ( $check['id'] ?? null ) ) );
			self::assertSame( [ 'critical', 'undecryptable' ], [ $secrets[0]['status'] ?? null, $secrets[0]['code'] ?? null ], $raw );
			$job = TestSite::wait_for( TestSite::start(), 300 );
			self::assertSame( [ 'failed', 'secrets_undecryptable' ], [ $job['state'], $job['error']['code'] ?? null ], (string) json_encode( $job ) );

			// What the forms of the Settings tab send: the REST password first, then the repository password.
			[ $status, , $raw ] = TestSite::api( 'POST', '/repository/save', TestSite::connection() );
			self::assertSame( 200, $status, $raw );
			$unlock = self::unlock_again();
			self::assertSame( 'succeeded', $unlock['state'] ?? null, (string) json_encode( $unlock ) );

			[ , $environment, $raw ] = TestSite::api( 'GET', '/environment' );
			$secrets                 = array_values( array_filter( $environment['checks'] ?? [], static fn ( mixed $check ): bool => is_array( $check ) && 'secrets' === ( $check['id'] ?? null ) ) );
			self::assertSame( 'good', $secrets[0]['status'] ?? null, $raw );
			$backup = TestSite::wait_for( TestSite::start(), 1800 );
			self::assertSame( 'succeeded', $backup['state'], (string) json_encode( $backup ) );
			TestSite::idle( 600 );
			self::assertCount( count( (array) json_decode( $before, true ) ) + 1, (array) json_decode( TestSite::restic()->must( [ 'snapshots', '--json', '--no-lock' ] ), true ), 'The repository is the same, with one snapshot more.' );
		} catch ( \Throwable $failure ) {
			// The later tests need a site whose passwords can be read: the old key back, and
			// both passwords stored once more under it, whatever this test got done.
			file_put_contents( $config, $original );
			sleep( 3 );
			try {
				TestSite::idle( 600 );
				TestSite::api( 'POST', '/repository/save', TestSite::connection() );
				self::unlock_again();
			} catch ( \Throwable $second ) {
				// The failure that counts is the first one; it is thrown below.
				fwrite( STDERR, 'The test site could not be repaired: ' . $second->getMessage() . "\n" );
			}
			throw $failure;
		}
	}

	/**
	 * The Doctor's finding about the private directory, and whether the admin page is asked to
	 * let the browser look.
	 *
	 * @return array{string, string, bool} Status, code and the request for a browser probe.
	 */
	private static function private_directory( bool $fresh ): array {
		[ $status, $environment, $raw ] = TestSite::api( 'GET', '/environment' . ( $fresh ? '&fresh=1' : '' ) );
		self::assertSame( 200, $status, $raw );
		$found = array_values( array_filter( $environment['checks'] ?? [], static fn ( mixed $check ): bool => is_array( $check ) && 'private_directory' === ( $check['id'] ?? null ) ) );
		return [ (string) ( $found[0]['status'] ?? '' ), (string) ( $found[0]['code'] ?? '' ), true === ( $environment['browser_probe'] ?? null ) ];
	}

	/**
	 * What the admin page's script does when it is asked for a browser probe: asks for a
	 * probe file, requests it and the known file of the plugin beside it without
	 * credentials, and reports what came back.
	 *
	 * @param bool $control Whether the known file is requested; a browser behind a challenge
	 *                      or a firewall does not get it.
	 * @return array{int, bool|null} The status the visit got, and what the report made of it.
	 */
	private static function probe_as_a_browser( bool $control = true ): array {
		[ $status, $probe, $raw ] = TestSite::api( 'POST', '/environment/probe' );
		self::assertSame( 200, $status, $raw );
		self::assertStringStartsWith( TestSite::url() . '/wp-content/backups-for-restic/probe/', (string) ( $probe['url'] ?? '' ), $raw );
		self::assertStringStartsWith( TestSite::url() . '/wp-content/plugins/backups-for-restic/assets/css/admin.css?bfr-control=', (string) ( $probe['control'] ?? '' ), $raw );
		[ $seen, $body ]           = TestSite::visit( (string) $probe['url'] );
		[ $known, $bytes ]         = $control ? TestSite::visit( (string) $probe['control'] ) : [ 403, 'Forbidden' ];
		[ $status, $report, $raw ] = TestSite::api(
			'POST',
			'/environment/probe/report',
			[
				'probe'          => $probe['probe'] ?? '',
				'status'         => $seen,
				'body'           => substr( $body, 0, 1024 ),
				'control_status' => $known,
				'control_body'   => $bytes,
			]
		);
		self::assertSame( 200, $status, $raw );
		self::assertArrayHasKey( 'exposed', $report, $raw );
		return [ $seen, $report['exposed'] ];
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_browser_checks_the_private_directory_where_the_site_cannot_request_itself(): void {
		TestSite::idle( 600 );
		$deny  = TestSite::private_dir() . '/.htaccess';
		$rules = (string) file_get_contents( $deny );
		try {
			TestSite::no_loopback( true );
			// What a browser reported in an earlier run of this test does not count here.
			// A probe that such a run left pending keeps its entry: the next one deletes its file.
			TestSite::state( 'exposure_browser', [ 'result' => null ] );
			self::assertSame( [ 'recommended', 'unverified', true ], self::private_directory( true ), 'The site\'s own probe gets no answer.' );

			// A refusal without the plugin's own file beside it may come from a challenge or a firewall.
			self::assertSame( [ 403, null ], self::probe_as_a_browser( false ) );
			self::assertSame( [ 'recommended', 'unverified', true ], self::private_directory( false ) );

			self::assertSame( [ 403, false ], self::probe_as_a_browser() );
			self::assertSame( [ 'recommended', 'protected_inside_web_root', true ], self::private_directory( false ), 'The browser saw the directory refused.' );
			self::assertSame( [], (array) glob( TestSite::private_dir() . '/probe/*' ), 'No probe file is left.' );

			// A server that ignores the deny file: the browser gets the probe file, and that is proof.
			file_put_contents( $deny, "# Emptied by a test.\n" );
			self::assertSame( [ 200, true ], self::probe_as_a_browser() );
			self::assertSame( [ 'critical', 'exposed', true ], self::private_directory( false ) );
			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/setup/complete', [ 'recovery_kit_acknowledged' => true ] );
			self::assertSame( 409, $status, $raw );
			self::assertSame( 'backups_for_restic_environment_blocked', $refused['code'] ?? null, $raw );

			// A report that no probe file stands behind says nothing.
			[ $status, $report, $raw ] = TestSite::api(
				'POST',
				'/environment/probe/report',
				[
					'status' => 403,
					'body'   => 'Forbidden',
				]
			);
			self::assertSame( 200, $status, $raw );
			self::assertArrayHasKey( 'exposed', $report, $raw );
			self::assertNull( $report['exposed'], $raw );
			self::assertSame( [ 'critical', 'exposed', true ], self::private_directory( false ), 'It cannot talk the finding away either.' );

			file_put_contents( $deny, $rules );
			self::assertSame( [ 403, false ], self::probe_as_a_browser() );
			self::assertSame( [ 'recommended', 'protected_inside_web_root', true ], self::private_directory( false ) );
		} finally {
			file_put_contents( $deny, $rules );
			TestSite::no_loopback( false );
			TestSite::api( 'GET', '/environment&fresh=1' );
		}
		self::assertSame( [ 'recommended', 'protected_inside_web_root', false ], self::private_directory( false ), 'With requests to itself the site needs no browser.' );
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_repository_requests_verify_the_host_name_whatever_the_sites_filters_say(): void {
		TestSite::idle( 600 );
		// The server's certificate names 127.0.0.1 only. Under the name localhost the same
		// server answers, with a certificate that is trusted but is not for that name.
		$connection = TestSite::connection();
		$other      = str_replace( '//127.0.0.1:', '//localhost:', $connection['url'] );
		self::assertNotSame( $connection['url'], $other );
		$handle = curl_init( $other );
		self::assertNotFalse( $handle );
		// The name check is off for this one request of the test itself: it shows that the
		// server is reached under this name and that only the name stands in the way.
		curl_setopt_array(
			$handle,
			[
				CURLOPT_CAINFO         => TestSite::server()->certificate,
				CURLOPT_SSL_VERIFYHOST => 0,
				CURLOPT_NOBODY         => true,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 10,
			]
		);
		curl_exec( $handle );
		self::assertSame( 0, curl_errno( $handle ), 'The server is not reached as localhost: ' . curl_error( $handle ) );

		try {
			TestSite::hostile_filters( true );
			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/repository/test', [ 'url' => $other ] + $connection );
			self::assertSame( 502, $status, 'A certificate for another name was accepted: ' . $raw );
			self::assertSame( 'backups_for_restic_repository_unreachable', $refused['code'] ?? null, $raw );
		} finally {
			TestSite::hostile_filters( false );
		}
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_the_setup_is_not_completed_while_the_private_directory_is_served(): void {
		TestSite::idle( 600 );
		$deny  = TestSite::private_dir() . '/.htaccess';
		$rules = (string) file_get_contents( $deny );
		try {
			// A server that ignores the deny file: the test site's router honours what the file says.
			file_put_contents( $deny, "# Emptied by a test.\n" );
			[ $status, $environment, $raw ] = TestSite::api( 'GET', '/environment&fresh=1' );
			self::assertSame( 200, $status, $raw );
			$private = array_values( array_filter( $environment['checks'] ?? [], static fn ( mixed $check ): bool => is_array( $check ) && 'private_directory' === ( $check['id'] ?? null ) ) );
			self::assertSame( [ 'critical', 'exposed' ], [ $private[0]['status'] ?? null, $private[0]['code'] ?? null ], $raw );

			[ $status, $refused, $raw ] = TestSite::api( 'POST', '/setup/complete', [ 'recovery_kit_acknowledged' => true ] );
			self::assertSame( 409, $status, $raw );
			self::assertSame( 'backups_for_restic_environment_blocked', $refused['code'] ?? null, $raw );

			$job = TestSite::wait_for( TestSite::start(), 300 );
			self::assertSame( 'failed', $job['state'], 'No backup writes working files into a directory that the web can read.' );
			self::assertSame( 'environment', $job['error']['code'] ?? null, (string) json_encode( $job ) );
		} finally {
			file_put_contents( $deny, $rules );
			TestSite::api( 'GET', '/environment&fresh=1' );
		}

		[ $status, , $raw ] = TestSite::api( 'POST', '/setup/complete', [ 'recovery_kit_acknowledged' => true ] );
		self::assertSame( 200, $status, $raw );
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_the_summary_of_a_live_change_gives_the_digest_that_its_confirmation_carried(): void {
		// A page whose answer to a confirmation was lost tells the job of that confirmation by the
		// digest that it confirmed: the summary gives that digest, and nothing else of the job's
		// data. A job that records none, as the restore that the apply came from, gives null.
		// IDs of now: the list gives the latest thirty jobs by ID.
		$apply   = gmdate( 'Ymd\THis\Z' ) . '-0e1f20';
		$restore = substr( $apply, 0, -1 ) . '1';
		TestSite::undoable_apply( $apply, [ [ TestSite::root() . '/bfr-digest.txt', TestSite::root() . '/bfr-digest.txt', 'create' ] ] );
		try {
			[ $status, $answer, $raw ] = TestSite::api( 'GET', '/jobs/' . $apply );
			self::assertSame( 200, $status, $raw );
			self::assertSame( str_repeat( '0', 64 ), $answer['job']['digest'] ?? null, $raw );
			self::assertArrayNotHasKey( 'data', $answer['job'], $raw );
			[ $status, $listed, $raw ] = TestSite::api( 'GET', '/jobs' );
			self::assertSame( 200, $status, $raw );
			$jobs = array_column( $listed['jobs'] ?? [], null, 'id' );
			self::assertSame( str_repeat( '0', 64 ), $jobs[ $apply ]['digest'] ?? null, $raw );
			self::assertArrayHasKey( 'digest', $jobs[ $restore ] ?? [], $raw );
			self::assertNull( $jobs[ $restore ]['digest'], $raw );
		} finally {
			foreach ( [ $apply, $restore ] as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
			TempDir::remove( TestSite::private_dir() . '/restores/' . $restore );
		}
	}
}
