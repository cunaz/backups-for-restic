<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use PHPUnit\Framework\Attributes\DependsExternal;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Tests\Support\BrowserSession;
use BackupsForRestic\Tests\Support\TestSite;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * The browser that confirms a live file change holds the control of its job before the answer
 * to the confirmation arrives (GitHub issue #93). Where a proxy loses that answer while the job
 * keeps the site in maintenance, the browser finds the job, follows it and cancels it with what it
 * held before it sent the confirmation. Only the requests of a test tick a job here: no loopback
 * request, no WP-Cron that WordPress spawns, and no heartbeat that is due, as on a host where
 * neither drives the job.
 */
final class ControlBeforeTheAnswerTest extends TestCase {

	private const string SETUP = 'test_setup_and_backup_through_wp_cron_restore_with_restic';

	/** Loopback chaining as the site had it before a test switched it off. */
	private static ?string $chaining = null;

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'Run bin/install-test-tools.sh, bin/test-site.sh install and bin/test-site.sh start first.' );
		}
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_the_browser_that_confirmed_an_apply_whose_answer_was_lost_follows_and_cancels_it_in_maintenance(): void {
		$restore = '20261207T230000Z-0a9300';
		$live    = TestSite::root() . '/bfr-control-before-the-answer.txt';
		TestSite::staged_file( $restore, $live, "Staged for an apply whose answer is lost.\n" );
		$job = null;
		self::quiet();
		try {
			$browser                 = BrowserSession::login();
			[ $status, $plan, $raw ] = $browser->api(
				'POST',
				'/restores/' . $restore . '/apply-plan',
				[
					'plan_job' => null,
					'offset'   => 0,
				]
			);
			self::assertSame( 200, $status, $raw );
			self::assertTrue( $plan['applicable'] ?? null, $raw );
			$browser->api_losing_the_answer( 'POST', '/restores/' . $restore . '/apply', self::confirmation( $plan ) );
			self::in_maintenance( $job );
			self::follow_and_cancel( $browser, (string) $job, 'apply', (string) $plan['digest'] );
			self::assertFileDoesNotExist( $live, 'The apply was cancelled before it created the file.' );
		} finally {
			self::end( $job );
			self::loud();
			@unlink( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where the test passed.
			foreach ( array_filter( [ $restore, $job ] ) as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
			TempDir::remove( TestSite::private_dir() . '/restores/' . $restore );
		}
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_the_browser_that_confirmed_an_undo_whose_answer_was_lost_follows_and_cancels_it_in_maintenance(): void {
		$restore = '20261207T230100Z-0a9301';
		$live    = TestSite::root() . '/bfr-control-before-the-undo.txt';
		$apply   = TestSite::applied_file( $restore, $live, "Applied for an undo whose answer is lost.\n" );
		$undo    = null;
		self::quiet();
		try {
			$browser                 = BrowserSession::login();
			[ $status, $plan, $raw ] = $browser->api(
				'POST',
				'/undo/' . $apply . '/plan',
				[
					'plan_job' => null,
					'offset'   => 0,
				]
			);
			self::assertSame( 200, $status, $raw );
			self::assertTrue( $plan['applicable'] ?? null, $raw );
			$browser->api_losing_the_answer( 'POST', '/undo/' . $apply, self::confirmation( $plan ) );
			self::in_maintenance( $undo );
			self::follow_and_cancel( $browser, (string) $undo, 'undo', (string) $plan['digest'] );
			self::assertFileExists( $live, 'The undo was cancelled before it removed the file.' );
		} finally {
			self::end( $undo );
			self::loud();
			@unlink( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where the test failed early.
			foreach ( array_filter( [ $restore, $apply, $undo ] ) as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
			TempDir::remove( TestSite::private_dir() . '/restores/' . $restore );
		}
	}

	/**
	 * A credential admits only the job that its own review's confirmation starts, from the browser
	 * and login session that the review gave it to. The browser presents, with the confirmation of
	 * its review, the credential of a review of another restore, of a review in another login
	 * session of the same user, and of a review by another administrator: each time the job gets a
	 * token of its own, which only the lost answer carried, and the presented credential lets
	 * nothing through its maintenance.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_credential_of_another_review_another_session_or_another_user_admits_nothing(): void {
		$restore   = '20261207T230200Z-0a9302';
		$other     = '20261207T230300Z-0a9303';
		$live      = TestSite::root() . '/bfr-control-of-another.txt';
		$elsewhere = TestSite::root() . '/bfr-control-of-another-restore.txt';
		$password  = 'second-admin-password-test-only';
		TestSite::staged_file( $restore, $live, "Staged for confirmations with a credential of another.\n" );
		TestSite::staged_file( $other, $elsewhere, "Staged for a review of another restore.\n" );
		TestSite::php( 'require_once ABSPATH . "wp-admin/includes/user.php"; $user = get_user_by( "login", "bfr-second-admin" ); if ( $user ) { wp_delete_user( $user->ID ); } wp_insert_user( [ "user_login" => "bfr-second-admin", "user_pass" => $arguments[0], "user_email" => "bfr-second-admin@example.com", "role" => "administrator" ] );', [ $password ] );
		$jobs = [];
		self::quiet();
		try {
			$browser     = BrowserSession::login();
			$review      = static fn ( BrowserSession $from, string $id ): array => $from->api(
				'POST',
				'/restores/' . $id . '/apply-plan',
				[
					'plan_job' => null,
					'offset'   => 0,
				]
			);
			$credentials = [
				'a review of another restore'       => static function () use ( $browser, $review, $other ): ?string {
					$review( $browser, $other );
					return $browser->cookie( 'bfr_file_control' );
				},
				'a review in another login session of the user' => static function () use ( $review, $restore ): ?string {
					$second = BrowserSession::login();
					$review( $second, $restore );
					return $second->cookie( 'bfr_file_control' );
				},
				'a review by another administrator' => static function () use ( $review, $restore, $password ): ?string {
					$another = BrowserSession::login( 'bfr-second-admin', $password );
					$review( $another, $restore );
					return $another->cookie( 'bfr_file_control' );
				},
			];
			foreach ( $credentials as $case => $credential_of ) {
				[ $status, $plan, $raw ] = $review( $browser, $restore );
				self::assertSame( 200, $status, $case . ': ' . $raw );
				$foreign = $credential_of();
				self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', (string) $foreign, $case . ': the review gave a credential.' );
				$browser->set_cookie( 'bfr_file_control', $foreign );
				$browser->api_losing_the_answer( 'POST', '/restores/' . $restore . '/apply', self::confirmation( $plan ) );
				$job = null;
				self::in_maintenance( $job );
				$jobs[] = $job;
				self::assertNotSame( hash( 'sha256', (string) $foreign ), TestSite::job_document( (string) $job )['data']['maintenance_grant'] ?? null, $case );
				[ $status, , $raw ] = $browser->api( 'GET', '/status' );
				self::assertSame( 503, $status, $case . ': its credential admits nothing: ' . substr( $raw, 0, 200 ) );
				self::end( $job );
				self::assertFileDoesNotExist( TestSite::root() . '/.maintenance', $case );
			}
		} finally {
			foreach ( $jobs as $job ) {
				self::end( $job );
			}
			self::loud();
			TestSite::php( 'require_once ABSPATH . "wp-admin/includes/user.php"; $user = get_user_by( "login", "bfr-second-admin" ); if ( $user ) { wp_delete_user( $user->ID ); }' );
			foreach ( [ $live, $elsewhere ] as $file ) {
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where no apply created it.
			}
			foreach ( [ $restore, $other, ...$jobs ] as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
			foreach ( [ $restore, $other ] as $id ) {
				TempDir::remove( TestSite::private_dir() . '/restores/' . $id );
			}
		}
	}

	/**
	 * The confirmation of a review as the page sends it.
	 *
	 * @param array<mixed> $plan The review's answer.
	 * @return array<string, mixed> JSON body.
	 */
	private static function confirmation( array $plan ): array {
		return [
			'reviewed'       => true,
			'site_url'       => $plan['site_url'] ?? null,
			'digest'         => $plan['digest'] ?? null,
			'review_token'   => $plan['review_token'] ?? null,
			'plan_job'       => $plan['plan_job'] ?? null,
			'include_config' => false,
			'user_password'  => TestSite::ADMIN_PASSWORD,
		];
	}

	/**
	 * Ticks the confirmed job through WP-CLI until it holds the site in maintenance, as a cron
	 * service would once and no more.
	 *
	 * @param string|null $job Set to the job's ID as soon as a tick named it, for the cleanup.
	 */
	private static function in_maintenance( ?string &$job ): void {
		$marker = TestSite::root() . '/.maintenance';
		$ticks  = 0;
		while ( $ticks < 5 && ! is_file( $marker ) ) {
			[ $exit, $printed ] = TestSite::wp( [ 'backups-for-restic', 'tick' ] );
			self::assertSame( 0, $exit, $printed );
			if ( 1 === preg_match( '/\d{8}T\d{6}Z-[0-9a-f]{6}/', $printed, $match ) ) {
				$job = $match[0];
			}
			++$ticks;
		}
		self::assertIsString( $job, 'A tick ran the confirmed job.' );
		self::assertFileExists( $marker, 'The job holds the site in maintenance.' );
	}

	/**
	 * Looks for the job as the admin page does after a lost answer, then asks for its
	 * cancellation and follows it to its end, each with the browser's own requests.
	 */
	private static function follow_and_cancel( BrowserSession $browser, string $id, string $type, string $digest ): void {
		[ $status, $dashboard, $raw ] = $browser->api( 'GET', '/status' );
		self::assertSame( 200, $status, 'The browser that confirmed the job gets through its maintenance: ' . substr( $raw, 0, 300 ) );
		$active = is_array( $dashboard['active_job'] ?? null ) ? $dashboard['active_job'] : [];
		self::assertSame( [ $id, $type, $digest ], [ $active['id'] ?? null, $active['type'] ?? null, $active['digest'] ?? null ], $raw );
		self::assertFileExists( TestSite::root() . '/.maintenance' );
		[ $status, $cancelled, $raw ] = $browser->api( 'POST', '/jobs/' . $id . '/cancel' );
		self::assertSame( 200, $status, 'The browser cancels the job in its maintenance: ' . substr( $raw, 0, 300 ) );
		self::assertTrue( $cancelled['job']['cancel_requested'] ?? null, $raw );
		// Each of its requests for the job ticks it, as the page's do.
		$deadline = time() + 120;
		do {
			[ $status, $answer, $raw ] = $browser->api( 'GET', '/jobs/' . $id );
			self::assertSame( 200, $status, 'The browser follows the job: ' . substr( $raw, 0, 300 ) );
			$state = $answer['job']['state'] ?? null;
		} while ( ! in_array( $state, [ 'succeeded', 'failed', 'cancelled' ], true ) && time() < $deadline );
		self::assertSame( 'cancelled', $state, $raw );
		self::assertFileDoesNotExist( TestSite::root() . '/.maintenance', 'The cancelled job left maintenance.' );
	}

	/** Only the test ticks jobs from now on. */
	private static function quiet(): void {
		[ $status, $settings, $raw ] = TestSite::api( 'GET', '/settings' );
		self::assertSame( 200, $status, $raw );
		$chaining = $settings['values']['advanced.loopback_chaining'] ?? null;
		self::assertIsString( $chaining, $raw );
		self::$chaining     = $chaining;
		[ $status, , $raw ] = TestSite::api( 'PUT', '/settings', [ 'values' => [ 'advanced.loopback_chaining' => 'off' ] ] );
		self::assertSame( 200, $status, $raw );
		TestSite::disable_wp_cron( true );
		TestSite::php( 'wp_clear_scheduled_hook( "backups_for_restic_heartbeat" ); wp_clear_scheduled_hook( "backups_for_restic_tick" ); wp_schedule_event( time() + 3600, "backups_for_restic_five_minutes", "backups_for_restic_heartbeat" );' );
	}

	/** Puts back what quiet() changed, through WP-CLI, which maintenance admits. */
	private static function loud(): void {
		TestSite::disable_wp_cron( false );
		if ( null !== self::$chaining ) {
			TestSite::wp( [ 'backups-for-restic', 'settings', 'set', 'advanced.loopback_chaining', self::$chaining ] );
			self::$chaining = null;
		}
		TestSite::php( 'wp_clear_scheduled_hook( "backups_for_restic_heartbeat" ); wp_schedule_event( time() + 300, "backups_for_restic_five_minutes", "backups_for_restic_heartbeat" );' );
	}

	/** Ends a job that a failed test left at work, so that the site leaves maintenance. */
	private static function end( ?string $job ): void {
		if ( null === $job ) {
			return;
		}
		$document = TestSite::job_document( $job );
		if ( ! in_array( $document['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true ) ) {
			TestSite::wp( [ 'backups-for-restic', 'cancel', $job ] );
			TestSite::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
		}
	}
}
