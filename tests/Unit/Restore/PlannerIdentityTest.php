<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The identity that writes the replacements, ApplyPlan::process(), on hosts that the test machine
 * is not: one that disables one of the POSIX functions it asks, and a PHP that runs as root. The
 * review refuses a replacement that the apply could not finish with that identity (ADR 0041).
 *
 * Each test runs in a process of its own, which stands in for those functions as the classes of
 * BackupsForRestic\Restore call them (tests/Fixtures/posix-host.php). PlannerPolicyTest checks the
 * first kind of host with PHP's own disable_functions, in a child process that loads the classes
 * from disk.
 */
final class PlannerIdentityTest extends TestCase {

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function posix_functions(): iterable {
		yield 'posix_geteuid' => [ 'posix_geteuid' ];
		yield 'posix_getegid' => [ 'posix_getegid' ];
		yield 'posix_getgroups' => [ 'posix_getgroups' ];
	}

	#[RunInSeparateProcess]
	#[DataProvider( 'posix_functions' )]
	public function test_a_host_that_disables_one_of_the_posix_functions_gives_the_review_no_identity( string $disabled ): void {
		self::host( [ 'disabled' => [ $disabled ] ] );
		$root = TempDir::create( 'planner-identity' );
		try {
			self::assertFalse( ApplyPlan::process() );
			self::assertFalse( ApplyPlan::process( $root ) );
			// The check before each replacement is then the only one: the review asks no owner.
			mkdir( $root . '/live' );
			mkdir( $root . '/stage' . $root . '/live', 0700, true );
			file_put_contents( $root . '/stage' . $root . '/live/index.php', 'staged' );
			file_put_contents( $root . '/live/index.php', 'live' );
			$plan = new ApplyPlan( [ $root . '/live' ], [] );
			self::assertSame( 'existing_file', $plan->inspect( $root . '/stage', $root . '/live/index.php' )['reason'] );
		} finally {
			TempDir::remove( $root );
		}
	}

	#[RunInSeparateProcess]
	public function test_a_php_that_runs_as_root_may_give_a_replacement_any_group(): void {
		self::host( [ 'euid' => 0 ] );
		$root = TempDir::create( 'planner-identity' );
		try {
			$any = [
				'uid'    => 0,
				'groups' => null,
			];
			self::assertSame( $any, ApplyPlan::process() );
			// Also below a private directory whose group root is no member of.
			self::assertSame( $any, ApplyPlan::process( $root ) );
			// Root owns the copies it writes, so a live file of another owner stays as it is.
			mkdir( $root . '/live' );
			mkdir( $root . '/stage' . $root . '/live', 0700, true );
			file_put_contents( $root . '/stage' . $root . '/live/index.php', 'staged' );
			file_put_contents( $root . '/live/index.php', 'live' );
			$plan = new ApplyPlan( [ $root . '/live' ], [] );
			self::assertSame( [ 'refuse', 'foreign_owner' ], array_values( array_intersect_key( $plan->inspect( $root . '/stage', $root . '/live/index.php' ), array_flip( [ 'action', 'reason' ] ) ) ) );
		} finally {
			TempDir::remove( $root );
		}
	}

	/**
	 * Makes this process a host as described (tests/Fixtures/posix-host.php).
	 *
	 * @param array{disabled?: list<string>, euid?: int} $host Host.
	 */
	private static function host( array $host ): void {
		if ( ! \function_exists( 'posix_geteuid' ) ) {
			self::markTestSkipped( 'The POSIX extension is not loaded.' );
		}
		$GLOBALS['backups_for_restic_test_posix'] = $host;
		require_once dirname( __DIR__, 2 ) . '/Fixtures/posix-host.php';
	}
}
