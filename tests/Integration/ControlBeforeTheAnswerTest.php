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
	 * A credential admits only the jobs that the confirmations of the reviews bound to it start,
	 * from the browser and login session that it was given to. The browser presents, with the
	 * confirmation of its review, its own credential once a confirmation of that review took it
	 * already, the credential of a review in another login session of the same user, and that of a
	 * review by another administrator: each time the job gets a token of its own, which only the
	 * lost answer carried, and the presented credential lets nothing through its maintenance.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_credential_of_a_confirmed_review_another_session_or_another_user_admits_nothing(): void {
		$restore  = '20261207T230200Z-0a9302';
		$live     = TestSite::root() . '/bfr-control-of-another.txt';
		$password = 'second-admin-password-test-only';
		TestSite::staged_file( $restore, $live, "Staged for confirmations with a credential of another.\n" );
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
				'the credential once a confirmation of the review took it' => static function () use ( $browser, $review, $restore, &$jobs ): ?string {
					[ , $plan ]                 = $review( $browser, $restore );
					[ $status, $started, $raw ] = $browser->api( 'POST', '/restores/' . $restore . '/apply', self::confirmation( $plan ) );
					self::assertSame( 201, $status, $raw );
					$jobs[] = $started['job']['id'] ?? null;
					self::assertArrayNotHasKey( 'control_token', $started, 'The job took the credential as its grant: ' . $raw );
					self::end( $started['job']['id'] ?? null );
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
			@unlink( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where no apply created it.
			foreach ( array_filter( [ $restore, ...$jobs ] ) as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
			TempDir::remove( TestSite::private_dir() . '/restores/' . $restore );
		}
	}

	/**
	 * One credential serves every review of a browser (the review of #117): the browser previews the
	 * files of two restores, as the Restores tab shows them side by side, then confirms the first
	 * one, whose answer is lost, follows its job in maintenance and cancels it, and then the second
	 * one the same way, each with the cookie that the first review gave.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_the_browser_that_previewed_two_changes_follows_and_cancels_each_after_a_lost_answer(): void {
		$restores = [
			'20261207T230400Z-0a9304' => TestSite::root() . '/bfr-control-first-of-two.txt',
			'20261207T230500Z-0a9305' => TestSite::root() . '/bfr-control-second-of-two.txt',
		];
		foreach ( $restores as $restore => $live ) {
			TestSite::staged_file( $restore, $live, 'Staged for the review of ' . $restore . ".\n" );
		}
		$jobs = [];
		self::quiet();
		try {
			$browser = BrowserSession::login();
			$plans   = [];
			foreach ( array_keys( $restores ) as $restore ) {
				[ $status, $plan, $raw ] = self::review( $browser, $restore );
				self::assertSame( 200, $status, $raw );
				self::assertTrue( $plan['applicable'] ?? null, $raw );
				$plans[ $restore ] = $plan;
			}
			$credential = $browser->cookie( 'bfr_file_control' );
			foreach ( $restores as $restore => $live ) {
				$browser->api_losing_the_answer( 'POST', '/restores/' . $restore . '/apply', self::confirmation( $plans[ $restore ] ) );
				self::in_maintenance( $jobs[ $restore ] );
				self::follow_and_cancel( $browser, (string) $jobs[ $restore ], 'apply', (string) $plans[ $restore ]['digest'] );
				self::assertSame( hash( 'sha256', (string) $credential ), TestSite::job_document( (string) $jobs[ $restore ] )['data']['maintenance_grant'] ?? null, 'The grant of the job is the credential that the first review gave.' );
				self::assertFileDoesNotExist( $live, 'The apply was cancelled before it created the file.' );
			}
		} finally {
			foreach ( $jobs as $job ) {
				self::end( $job );
			}
			self::loud();
			foreach ( $restores as $restore => $live ) {
				@unlink( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where the test passed.
				TempDir::remove( TestSite::private_dir() . '/restores/' . $restore );
			}
			foreach ( array_filter( [ ...array_keys( $restores ), ...array_values( $jobs ) ] ) as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
		}
	}

	/**
	 * A review made while a job is at work gives its credential too, unless the cookie that the
	 * browser presents is the control of that job, which a new cookie would take from it. The
	 * browser confirms an apply as one of a review made before this version: its cookie is that
	 * job's own token, and a review while the job waits in its queue leaves the cookie as it is.
	 * Once that apply has ended, a review while a backup waits in its queue gives the browser its
	 * credential, with which it follows and cancels the apply of that review after a lost answer.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_review_while_a_job_is_at_work_gives_a_credential_unless_the_browser_holds_the_control_of_that_job(): void {
		$first  = '20261207T230600Z-0a9306';
		$second = '20261207T230700Z-0a9307';
		$lives  = [
			$first  => TestSite::root() . '/bfr-control-job-at-work.txt',
			$second => TestSite::root() . '/bfr-control-review-meanwhile.txt',
		];
		foreach ( $lives as $restore => $live ) {
			TestSite::staged_file( $restore, $live, 'Staged for the review of ' . $restore . ".\n" );
		}
		$jobs = [];
		self::quiet();
		try {
			$browser                 = BrowserSession::login();
			[ $status, $plan, $raw ] = self::review( $browser, $first );
			self::assertSame( 200, $status, $raw );
			$browser->set_cookie( 'bfr_file_control', null );
			[ $status, $started, $raw ] = $browser->api( 'POST', '/restores/' . $first . '/apply', self::confirmation( $plan ) );
			self::assertSame( 201, $status, $raw );
			$jobs['queued apply'] = $started['job']['id'] ?? null;
			$token                = $started['control_token'] ?? null;
			self::assertIsString( $token, 'A confirmation whose review gave no credential makes the token of its job: ' . $raw );
			self::assertSame( $token, $browser->cookie( 'bfr_file_control' ) );
			[ $status, , $raw ] = self::review( $browser, $second );
			self::assertSame( 200, $status, $raw );
			self::assertSame( $token, $browser->cookie( 'bfr_file_control' ), 'A review while the apply is queued leaves the browser the control of that job.' );
			self::end( $jobs['queued apply'] );

			[ $status, $backup, $raw ] = TestSite::api( 'POST', '/jobs', [ 'type' => 'backup' ] );
			self::assertSame( 201, $status, $raw );
			$jobs['backup']          = $backup['job']['id'] ?? null;
			[ $status, $plan, $raw ] = self::review( $browser, $second );
			self::assertSame( 200, $status, $raw );
			$credential = $browser->cookie( 'bfr_file_control' );
			self::assertNotSame( $token, $credential, 'A review while a backup is queued gives a credential: the token is the control of no job at work.' );
			self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', (string) $credential );
			self::end( $jobs['backup'] );

			$browser->api_losing_the_answer( 'POST', '/restores/' . $second . '/apply', self::confirmation( $plan ) );
			self::in_maintenance( $jobs['apply'] );
			self::follow_and_cancel( $browser, (string) $jobs['apply'], 'apply', (string) $plan['digest'] );
			self::assertSame( hash( 'sha256', (string) $credential ), TestSite::job_document( (string) $jobs['apply'] )['data']['maintenance_grant'] ?? null, 'The grant of the job is the credential of the review.' );
		} finally {
			foreach ( $jobs as $job ) {
				self::end( $job );
			}
			self::loud();
			foreach ( $lives as $restore => $live ) {
				@unlink( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where the test passed.
				TempDir::remove( TestSite::private_dir() . '/restores/' . $restore );
			}
			foreach ( array_filter( [ ...array_keys( $lives ), ...array_values( $jobs ) ] ) as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
		}
	}

	/**
	 * Only a login session whose cookies authenticated a request holds a credential (the review of
	 * #117). A client that something else authenticates gets none from its review, whatever cookies
	 * it keeps from a login before, and the answer to its confirmation carries the token of its
	 * job: a client with an application password next to the cookies of a login whose session has
	 * ended, one with an application password next to a logged-in cookie that WordPress refuses
	 * although its session is live, and one that a plugin of the site authenticates by a header of
	 * its own next to the cookies of a login whose session has ended.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_client_that_no_login_session_authenticated_gets_the_token_of_its_job_in_the_answer(): void {
		$restore = '20261207T230800Z-0a9308';
		$live    = TestSite::root() . '/bfr-control-without-session.txt';
		$plugin  = TestSite::root() . '/wp-content/mu-plugins/bfr-header-authentication.php';
		TestSite::staged_file( $restore, $live, "Staged for clients without a login session.\n" );
		$ended   = static function ( BrowserSession $client ): void {
			// As after a logout in another browser, or the session's expiry: the client keeps its cookies.
			TestSite::php( 'WP_Session_Tokens::get_instance( 1 )->destroy_all();' );
		};
		$refused = static function ( BrowserSession $client ): void {
			// The signature of each authentication cookie breaks, as WordPress's own check sees it: the
			// session that the cookies name stays live.
			foreach ( $client->cookies() as $name => $value ) {
				if ( str_starts_with( $name, 'wordpress_' ) && 'wordpress_test_cookie' !== $name ) {
					$client->set_cookie( $name, (string) preg_replace( '/[0-9a-f]{64}\z/', str_repeat( '0', 64 ), $value ) );
				}
			}
		};
		$cases   = [
			'an application password next to the cookies of an ended session' => [ $ended, TestSite::administrator(), [] ],
			'an application password next to a refused cookie of a live session' => [ $refused, TestSite::administrator(), [] ],
			'a header that a plugin takes next to the cookies of an ended session' => [ $ended, null, [ 'X-BFR-Test-User: admin' ] ],
		];
		$jobs    = [];
		self::quiet();
		try {
			// A plugin that authenticates a request by a header of its own, after the cookies and the
			// application passwords of WordPress.
			file_put_contents( $plugin, '<?php add_filter( "determine_current_user", static fn ( $user ) => empty( $user ) && "admin" === ( $_SERVER["HTTP_X_BFR_TEST_USER"] ?? "" ) ? 1 : $user, 30 );' );
			foreach ( $cases as $case => [ $prepare, $application_password, $headers ] ) {
				$client = BrowserSession::login();
				$prepare( $client );
				$client->authenticate_otherwise( $application_password, $headers );
				[ $status, $plan, $raw ] = self::review( $client, $restore );
				self::assertSame( 200, $status, $case . ': ' . $raw );
				self::assertNull( $client->cookie( 'bfr_file_control' ), $case . ': the review gives no credential.' );
				[ $status, $started, $raw ] = $client->api( 'POST', '/restores/' . $restore . '/apply', self::confirmation( $plan ) );
				self::assertSame( 201, $status, $case . ': ' . $raw );
				$jobs[ $case ] = $started['job']['id'] ?? null;
				$token         = $started['control_token'] ?? null;
				self::assertIsString( $token, $case . ': the answer carries the token of the job: ' . $raw );
				self::assertSame( hash( 'sha256', $token ), TestSite::job_document( (string) $jobs[ $case ] )['data']['maintenance_grant'] ?? null, $case );
				self::assertSame( $token, $client->cookie( 'bfr_file_control' ), $case . ': and the cookie, as before.' );
				self::end( $jobs[ $case ] );
			}
		} finally {
			foreach ( $jobs as $job ) {
				self::end( $job );
			}
			self::loud();
			@unlink( $plugin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where the test failed before it wrote it.
			@unlink( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where the test passed.
			foreach ( array_filter( [ $restore, ...array_values( $jobs ) ] ) as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
			TempDir::remove( TestSite::private_dir() . '/restores/' . $restore );
		}
	}

	/**
	 * The control cookie goes with the cookies that other code sets in the same answer (the review
	 * of #117): a plugin of the site sets one of its own on `init`, and the answers to the review
	 * and to the confirmation carry both. Before, the control cookie took its place.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_the_control_cookie_leaves_a_cookie_that_another_plugin_sets_in_the_same_answer(): void {
		$restore = '20261207T230900Z-0a9309';
		$live    = TestSite::root() . '/bfr-control-next-to-another-cookie.txt';
		$plugin  = TestSite::root() . '/wp-content/mu-plugins/bfr-another-cookie.php';
		TestSite::staged_file( $restore, $live, "Staged for answers with two cookies.\n" );
		$job = null;
		self::quiet();
		try {
			// A plugin that sets a cookie of its own in the requests for the plugin's restores, as the
			// session of a shop or a consent banner does in every request.
			file_put_contents( $plugin, '<?php add_action( "init", static function (): void { if ( str_starts_with( (string) ( $_GET["rest_route"] ?? "" ), "/backups-for-restic/v1/restores/" ) ) { setcookie( "bfr_test_another_cookie", "kept", [ "path" => "/" ] ); } } );' );
			$browser                 = BrowserSession::login();
			[ $status, $plan, $raw ] = self::review( $browser, $restore );
			self::assertSame( 200, $status, $raw );
			self::assertEqualsCanonicalizing( [ 'bfr_test_another_cookie', 'bfr_file_control' ], $browser->answer_cookies(), 'The answer to the review carries both cookies.' );
			[ $status, $started, $raw ] = $browser->api( 'POST', '/restores/' . $restore . '/apply', self::confirmation( $plan ) );
			self::assertSame( 201, $status, $raw );
			$job = $started['job']['id'] ?? null;
			self::assertEqualsCanonicalizing( [ 'bfr_test_another_cookie', 'bfr_file_control' ], $browser->answer_cookies(), 'So does the answer to the confirmation.' );
			self::assertSame( hash( 'sha256', (string) $browser->cookie( 'bfr_file_control' ) ), TestSite::job_document( (string) $job )['data']['maintenance_grant'] ?? null );
		} finally {
			self::end( $job );
			self::loud();
			@unlink( $plugin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where the test failed before it wrote it.
			@unlink( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where no apply created it.
			foreach ( array_filter( [ $restore, $job ] ) as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
			TempDir::remove( TestSite::private_dir() . '/restores/' . $restore );
		}
	}

	/**
	 * The review of an apply of a restore's files, as the page asks for it.
	 *
	 * @return array{int, array<mixed>, string} Status, decoded body, raw body.
	 */
	private static function review( BrowserSession $browser, string $restore ): array {
		return $browser->api(
			'POST',
			'/restores/' . $restore . '/apply-plan',
			[
				'plan_job' => null,
				'offset'   => 0,
			]
		);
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
