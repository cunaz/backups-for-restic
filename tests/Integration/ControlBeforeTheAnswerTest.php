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
	 * Every answer of a login session sets the same control (the third review of #117): the browser
	 * sends two reviews before either answer has set the cookie, as two tabs do, or a slow preview
	 * and a quick one in one tab. The answer to the first arrives only after the confirmation of the
	 * second, whose answer is lost, took its job into maintenance; then the browser follows that
	 * job and cancels it, with the cookie that the late answer set. Before, each review that
	 * presented no cookie drew a credential of its own, and the late answer's took the place of the
	 * one that the job needed.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_review_answer_that_arrives_after_a_later_confirmation_leaves_the_browser_the_control_of_its_job(): void {
		$restores = [
			'20261208T000100Z-0a9311' => TestSite::root() . '/bfr-control-late-review.txt',
			'20261208T000200Z-0a9312' => TestSite::root() . '/bfr-control-confirmed-review.txt',
		];
		foreach ( $restores as $restore => $live ) {
			TestSite::staged_file( $restore, $live, 'Staged for the review of ' . $restore . ".\n" );
		}
		[ $late, $confirmed ] = array_keys( $restores );
		$job                  = null;
		self::quiet();
		try {
			$browser                     = BrowserSession::login();
			[ $status, , $raw, $answer ] = $browser->api_answered_late(
				'POST',
				'/restores/' . $late . '/apply-plan',
				[
					'plan_job' => null,
					'offset'   => 0,
				]
			);
			self::assertSame( 200, $status, $raw );
			self::assertNull( $browser->cookie( 'bfr_file_control' ), 'The browser holds no control while the first answer is under way.' );
			[ $status, $plan, $raw ] = self::review( $browser, $confirmed );
			self::assertSame( 200, $status, $raw );
			self::assertTrue( $plan['applicable'] ?? null, $raw );
			$browser->api_losing_the_answer( 'POST', '/restores/' . $confirmed . '/apply', self::confirmation( $plan ) );
			self::in_maintenance( $job );
			$browser->deliver( $answer );
			self::assertContains( 'bfr_file_control', $browser->answer_cookies(), 'The late answer sets the control cookie.' );
			self::follow_and_cancel( $browser, (string) $job, 'apply', (string) $plan['digest'] );
			self::assertFileDoesNotExist( $restores[ $confirmed ], 'The apply was cancelled before it created the file.' );
		} finally {
			self::end( $job );
			self::loud();
			foreach ( $restores as $restore => $live ) {
				@unlink( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent where the test passed.
				TempDir::remove( TestSite::private_dir() . '/restores/' . $restore );
			}
			foreach ( array_filter( [ ...array_keys( $restores ), $job ] ) as $id ) {
				TempDir::remove( TestSite::private_dir() . '/jobs/' . $id );
			}
		}
	}

	/**
	 * One login session has one control, and another session or user another (the third review of
	 * #117). Each review of the session sets the same value: one that presents no cookie, another
	 * one after the browser lost the cookie, one that presents a value of no job, and one that
	 * presents the value. A confirmation whose answer arrives sets it again and carries no token. A
	 * second login of the same user and a login of another administrator get values of their own;
	 * presented with a confirmation of the first session whose answer is lost, each admits nothing:
	 * the job's grant is the control of the confirming session, whatever the request presented.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_login_session_has_one_control_and_another_session_or_user_another_that_admits_nothing(): void {
		$restore  = '20261208T000000Z-0a9310';
		$live     = TestSite::root() . '/bfr-control-of-a-session.txt';
		$password = 'second-admin-password-test-only';
		TestSite::staged_file( $restore, $live, "Staged for the controls of login sessions.\n" );
		TestSite::php( 'require_once ABSPATH . "wp-admin/includes/user.php"; $user = get_user_by( "login", "bfr-second-admin" ); if ( $user ) { wp_delete_user( $user->ID ); } wp_insert_user( [ "user_login" => "bfr-second-admin", "user_pass" => $arguments[0], "user_email" => "bfr-second-admin@example.com", "role" => "administrator" ] );', [ $password ] );
		$jobs = [];
		self::quiet();
		try {
			$browser     = BrowserSession::login();
			$review      = static function ( BrowserSession $from, string $label ) use ( $restore ): array {
				[ $status, $plan, $raw ] = self::review( $from, $restore );
				self::assertSame( 200, $status, $label . ': ' . $raw );
				self::assertContains( 'bfr_file_control', $from->answer_cookies(), $label . ': the review sets the control.' );
				$value = $from->cookie( 'bfr_file_control' );
				self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', (string) $value, $label );
				return [ (string) $value, $plan ];
			};
			[ $control ] = $review( $browser, 'a review that presents no cookie' );
			$browser->set_cookie( 'bfr_file_control', null );
			self::assertSame( $control, $review( $browser, 'a review after the browser lost the cookie' )[0] );
			$browser->set_cookie( 'bfr_file_control', str_repeat( '0', 64 ) );
			self::assertSame( $control, $review( $browser, 'a review that presents a value of no job' )[0] );
			[ $value, $plan ] = $review( $browser, 'a review that presents the value' );
			self::assertSame( $control, $value );
			[ $status, $started, $raw ] = $browser->api( 'POST', '/restores/' . $restore . '/apply', self::confirmation( $plan ) );
			self::assertSame( 201, $status, $raw );
			$jobs[] = $started['job']['id'] ?? null;
			self::assertArrayNotHasKey( 'control_token', $started, 'The answer repeats the control nowhere that script reads: ' . $raw );
			self::assertContains( 'bfr_file_control', $browser->answer_cookies(), 'The answer to the confirmation sets the control again.' );
			self::assertSame( $control, $browser->cookie( 'bfr_file_control' ) );
			self::assertSame( hash( 'sha256', $control ), TestSite::job_document( (string) end( $jobs ) )['data']['maintenance_grant'] ?? null );
			self::end( end( $jobs ) );
			$values = [ 'this session' => $control ];
			$others = [
				'another login session of the user' => BrowserSession::login(),
				'a login of another administrator'  => BrowserSession::login( 'bfr-second-admin', $password ),
			];
			foreach ( $others as $case => $other ) {
				[ $value ] = $review( $other, $case );
				self::assertNotContains( $value, $values, $case . ': a value of its own.' );
				$values[ $case ] = $value;
				[ , $plan ]      = $review( $browser, 'the review of the first session' );
				$browser->set_cookie( 'bfr_file_control', $value );
				$browser->api_losing_the_answer( 'POST', '/restores/' . $restore . '/apply', self::confirmation( $plan ) );
				$job = null;
				self::in_maintenance( $job );
				$jobs[] = $job;
				self::assertSame( hash( 'sha256', $control ), TestSite::job_document( (string) $job )['data']['maintenance_grant'] ?? null, $case . ': the grant is the control of the confirming session.' );
				[ $status, , $raw ] = $browser->api( 'GET', '/status' );
				self::assertSame( 503, $status, $case . ': its value admits nothing: ' . substr( $raw, 0, 200 ) );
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
	 * The control of the login session serves every review of a browser (the review of #117): the
	 * browser previews the files of two restores, as the Restores tab shows them side by side, then
	 * confirms the first one, whose answer is lost, follows its job in maintenance and cancels it,
	 * and then the second one the same way, each with the cookie that the first review set.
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
			$control = $browser->cookie( 'bfr_file_control' );
			foreach ( $restores as $restore => $live ) {
				$browser->api_losing_the_answer( 'POST', '/restores/' . $restore . '/apply', self::confirmation( $plans[ $restore ] ) );
				self::in_maintenance( $jobs[ $restore ] );
				self::follow_and_cancel( $browser, (string) $jobs[ $restore ], 'apply', (string) $plans[ $restore ]['digest'] );
				self::assertSame( hash( 'sha256', (string) $control ), TestSite::job_document( (string) $jobs[ $restore ] )['data']['maintenance_grant'] ?? null, 'The grant of the job is the control that the first review set.' );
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
	 * A review made while a job is at work sets the control of the session, unless the cookie that
	 * the browser presents is the control of that job and another value, which the review would take
	 * from it (the third review of #117): the control of a login session before this one, as after
	 * the user logged out and in again in the same browser, or the token of a client, as a
	 * confirmation of the version before set it. Such a review sets nothing. Once that job has
	 * ended, a review while a backup waits in its queue sets the control of the session, with which
	 * the browser follows and cancels the apply of that review after a lost answer.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_review_while_a_job_that_another_control_holds_is_at_work_replaces_nothing(): void {
		$first  = '20261208T000300Z-0a9313';
		$second = '20261208T000400Z-0a9314';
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
			$browser = BrowserSession::login();
			$holders = [
				'the control of a login session before this one' => static function () use ( $first, &$jobs ): string {
					$before                  = BrowserSession::login();
					[ $status, $plan, $raw ] = self::review( $before, $first );
					self::assertSame( 200, $status, $raw );
					[ $status, $started, $raw ] = $before->api( 'POST', '/restores/' . $first . '/apply', self::confirmation( $plan ) );
					self::assertSame( 201, $status, $raw );
					$jobs[] = $started['job']['id'] ?? null;
					return (string) $before->cookie( 'bfr_file_control' );
				},
				'the token of a client' => static function () use ( $first, &$jobs ): string {
					[ $status, $plan, $raw ] = TestSite::api(
						'POST',
						'/restores/' . $first . '/apply-plan',
						[
							'plan_job' => null,
							'offset'   => 0,
						]
					);
					self::assertSame( 200, $status, $raw );
					[ $status, $started, $raw ] = TestSite::api( 'POST', '/restores/' . $first . '/apply', self::confirmation( $plan ) );
					self::assertSame( 201, $status, $raw );
					$jobs[] = $started['job']['id'] ?? null;
					return (string) ( $started['control_token'] ?? '' );
				},
			];
			$held    = '';
			foreach ( $holders as $case => $start ) {
				$held = $start();
				self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $held, $case );
				self::assertSame( hash( 'sha256', $held ), TestSite::job_document( (string) end( $jobs ) )['data']['maintenance_grant'] ?? null, $case );
				$browser->set_cookie( 'bfr_file_control', $held );
				[ $status, , $raw ] = self::review( $browser, $second );
				self::assertSame( 200, $status, $case . ': ' . $raw );
				self::assertNotContains( 'bfr_file_control', $browser->answer_cookies(), $case . ': the review sets no control.' );
				self::assertSame( $held, $browser->cookie( 'bfr_file_control' ), $case . ': the browser keeps the control of the job at work.' );
				self::end( end( $jobs ) );
			}

			[ $status, $backup, $raw ] = TestSite::api( 'POST', '/jobs', [ 'type' => 'backup' ] );
			self::assertSame( 201, $status, $raw );
			$jobs[]                  = $backup['job']['id'] ?? null;
			[ $status, $plan, $raw ] = self::review( $browser, $second );
			self::assertSame( 200, $status, $raw );
			$control = $browser->cookie( 'bfr_file_control' );
			self::assertNotSame( $held, $control, 'A review while a backup is queued sets the control of the session: the token is the control of no job at work.' );
			self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', (string) $control );
			self::end( end( $jobs ) );

			$apply = null;
			$browser->api_losing_the_answer( 'POST', '/restores/' . $second . '/apply', self::confirmation( $plan ) );
			self::in_maintenance( $apply );
			$jobs[] = $apply;
			self::follow_and_cancel( $browser, (string) $apply, 'apply', (string) $plan['digest'] );
			self::assertSame( hash( 'sha256', (string) $control ), TestSite::job_document( (string) $apply )['data']['maintenance_grant'] ?? null, 'The grant of the job is the control of the session.' );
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
	 * Only a login session whose cookies authenticated a request has a control (the review of #117).
	 * A client that something else authenticates gets none from its review, whatever cookies it
	 * keeps from a login before, and the answer to its confirmation carries the token of its job:
	 * a client with an application password next to the cookies of a login whose session has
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
				self::assertNull( $client->cookie( 'bfr_file_control' ), $case . ': the review sets no control.' );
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
	 * A confirmation whose answer cannot set a cookie, as where another plugin's page has begun
	 * its output and then dispatches the route (headers_sent()): the browser that presents the
	 * control of its login session, which a review of the session set, gets no control_token,
	 * and that control is the job's grant; one that presents none, or another value, gets a token
	 * of the job in control_token, as before, and that token is the grant. Whoever holds the grant
	 * passes the job's maintenance. A review in that state sets no cookie either: the browser keeps
	 * what it held. The control of the login session is in no answer and no log.
	 */
	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_confirmation_that_cannot_set_a_cookie_takes_the_presented_control_of_the_session_or_else_answers_a_token(): void {
		$restore = '20261208T100000Z-0a930c';
		$live    = TestSite::root() . '/bfr-control-after-output.txt';
		$plugin  = TestSite::root() . '/wp-content/mu-plugins/bfr-output-first.php';
		$output  = "<p>Output first.</p>\n";
		TestSite::staged_file( $restore, $live, "Staged for confirmations after output.\n" );
		$jobs = [];
		self::quiet();
		try {
			// A page that has sent its first output when it dispatches a route of the restore, the
			// review (apply-plan) or the confirmation (apply), as one that renders a form's result
			// around the route's answer. Hook on parse_request (where WordPress itself handles REST
			// routes, after init/auth and before WP::query_posts()) so the front-page query does
			// not load the 300 MiB acceptance database fixture into memory before the route runs.
			file_put_contents( $plugin, '<?php add_action( "parse_request", static function (): void { $route = $_GET["bfr_output_first"] ?? null; if ( ! in_array( $route, [ "apply-plan", "apply" ], true ) ) { return; } echo ' . var_export( $output, true ) . '; while ( ob_get_level() > 0 ) { ob_end_flush(); } flush(); $request = new WP_REST_Request( "POST", "/backups-for-restic/v1/restores/' . $restore . '/" . $route ); $request->set_header( "Content-Type", "application/json" ); $request->set_body( (string) file_get_contents( "php://input" ) ); $response = rest_do_request( $request ); echo wp_json_encode( [ "headers_sent" => headers_sent(), "status" => $response->get_status(), "data" => $response->get_data() ] ); exit; } );' );
			$cases = [
				'a browser that presents the control of its session' => 'its own',
				'a browser that presents none'          => 'none',
				'a browser that presents another value' => 'another',
			];
			foreach ( $cases as $case => $presents ) {
				$browser                 = BrowserSession::login();
				[ $status, $plan, $raw ] = self::review( $browser, $restore );
				self::assertSame( 200, $status, $case . ': ' . $raw );
				$session = $browser->cookie( 'bfr_file_control' );
				self::assertIsString( $session, $case . ': the review set the control of the session.' );
				// What the browser holds from now on: another value is as the control of an earlier
				// login session, or the token of an earlier job.
				$held = [
					'its own' => $session,
					'none'    => null,
					'another' => bin2hex( random_bytes( 32 ) ),
				][ $presents ];
				$browser->set_cookie( 'bfr_file_control', $held );
				// A review after output sets no cookie, and the browser keeps what it held.
				[ $reviewed, $review ] = self::after_output(
					$browser,
					'apply-plan',
					[
						'plan_job' => null,
						'offset'   => 0,
					],
					200,
					$output,
					$case
				);
				self::assertSame( $held, $browser->cookie( 'bfr_file_control' ), $case . ': the review changed nothing that the browser holds.' );
				[ $answer, $printed ] = self::after_output( $browser, 'apply', self::confirmation( $reviewed ), 201, $output, $case );
				self::assertSame( $held, $browser->cookie( 'bfr_file_control' ), $case . ': the confirmation changed nothing that the browser holds.' );
				$jobs[ $case ] = $answer['job']['id'] ?? null;
				self::assertIsString( $jobs[ $case ], $case . ': ' . $printed );
				$grant = TestSite::job_document( $jobs[ $case ] )['data']['maintenance_grant'] ?? null;
				if ( 'its own' === $presents ) {
					self::assertArrayNotHasKey( 'control_token', $answer, $case . ': the browser holds the control already.' );
					self::assertSame( hash( 'sha256', $session ), $grant, $case . ': the control of the session is the grant.' );
				} else {
					$token = $answer['control_token'] ?? null;
					self::assertIsString( $token, $case . ': the answer carries a token of the job: ' . $printed );
					self::assertNotContains( $token, [ $session, $held ], $case );
					self::assertSame( hash( 'sha256', $token ), $grant, $case . ': the token is the grant.' );
					// The client that reads the answer holds the token from now on.
					$browser->set_cookie( 'bfr_file_control', $token );
				}
				self::in_maintenance( $jobs[ $case ] );
				self::follow_and_cancel( $browser, $jobs[ $case ], 'apply', (string) $reviewed['digest'] );
				self::nowhere( $session, $case, $review, $printed, TestSite::job_log( $jobs[ $case ] ) );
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
	 * Sends a request to the page that begins its output before it dispatches a route of the
	 * restore, and reads the route's answer after that output, which sets no cookie.
	 *
	 * @param array<string, mixed> $body JSON body of the route.
	 * @return array{array<mixed>, string} The data of the route's answer, and all that the page printed.
	 */
	private static function after_output( BrowserSession $browser, string $route, array $body, int $expected, string $output, string $label ): array {
		[ $status, $printed ] = $browser->page( 'POST', '/?bfr_output_first=' . $route, (string) json_encode( $body ), [ 'Content-Type: application/json' ] );
		self::assertSame( 200, $status, $label . ', ' . $route . ': ' . $printed );
		self::assertStringStartsWith( $output, $printed, $label . ', ' . $route );
		$answer = json_decode( substr( $printed, strlen( $output ) ), true );
		self::assertIsArray( $answer, $label . ', ' . $route . ': ' . $printed );
		self::assertSame( [ true, $expected ], [ $answer['headers_sent'] ?? null, $answer['status'] ?? null ], $label . ', ' . $route . ': ' . $printed );
		self::assertIsArray( $answer['data'] ?? null, $label . ', ' . $route . ': ' . $printed );
		self::assertSame( [], $browser->answer_cookies(), $label . ', ' . $route . ': the answer sets no cookie.' );
		return [ $answer['data'], $printed ];
	}

	/**
	 * That the control of a login session is in none of these texts, nor in the site's logs: the
	 * PHP error log and the request log of bin/test-site.sh and WordPress's debug.log.
	 */
	private static function nowhere( string $control, string $label, string ...$texts ): void {
		foreach ( [ TestSite::tools_dir() . '/php-errors.log', TestSite::tools_dir() . '/requests.log', TestSite::root() . '/wp-content/debug.log' ] as $log ) {
			$texts[] = is_file( $log ) ? (string) file_get_contents( $log ) : '';
		}
		foreach ( $texts as $text ) {
			self::assertStringNotContainsString( $control, $text, $label . ': the control of the session goes into no answer and no log.' );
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
