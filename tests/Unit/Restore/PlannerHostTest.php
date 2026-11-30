<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The planner on hosts that the test machine is not. The identity that writes the replacements,
 * ApplyPlan::process(), on a host that disables one of the POSIX functions it asks and on a PHP
 * that runs as root: the review refuses a replacement that the apply could not finish with that
 * identity (ADR 0041). And the comparison of names with protected locations where the intl
 * extension cannot fold them as a case-insensitive file system does.
 *
 * Each test runs in a process of its own, which stands in for those functions as the classes of
 * BackupsForRestic\Restore call them (tests/Fixtures/restore-host.php). PlannerPolicyTest checks
 * the first kind of host with PHP's own disable_functions, in a child process that loads the
 * classes from disk.
 */
final class PlannerHostTest extends TestCase {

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
		$root = TempDir::create( 'planner-host' );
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
		$root = TempDir::create( 'planner-host' );
		try {
			$any = [
				'uid'    => 0,
				'groups' => null,
			];
			self::assertSame( $any, ApplyPlan::process() );
			// Also below a private directory whose group root is no member of.
			self::assertSame( $any, ApplyPlan::process( $root ) );
		} finally {
			TempDir::remove( $root );
		}
	}

	#[RunInSeparateProcess]
	public function test_a_php_that_runs_as_root_leaves_a_live_file_of_another_owner_as_it_is(): void {
		self::host( [ 'euid' => 0 ] );
		$root = TempDir::create( 'planner-host' );
		try {
			// Root owns the copies it writes, so a live file of another owner stays as it is.
			mkdir( $root . '/live' );
			mkdir( $root . '/stage' . $root . '/live', 0700, true );
			file_put_contents( $root . '/stage' . $root . '/live/index.php', 'staged' );
			file_put_contents( $root . '/live/index.php', 'live' );
			// The live file has to belong to another user than the root that this process stands
			// in for. It does where another user runs the tests. Where root itself runs them, root
			// gives the file away; where it may not, as in a container without that capability
			// or one that knows no other user, there is no file of another owner to ask about.
			if ( 0 === \posix_geteuid() ) {
				set_error_handler( static fn (): bool => true );
				try {
					$given = chown( $root . '/live/index.php', 65534 );
				} finally {
					restore_error_handler();
				}
				if ( ! $given ) {
					self::markTestSkipped( 'Root may not give a file to another user here.' );
				}
				clearstatcache( true );
			}
			self::assertNotSame( 0, fileowner( $root . '/live/index.php' ) );
			$plan = new ApplyPlan( [ $root . '/live' ], [] );
			self::assertSame( [ 'refuse', 'foreign_owner' ], array_values( array_intersect_key( $plan->inspect( $root . '/stage', $root . '/live/index.php' ), array_flip( [ 'action', 'reason' ] ) ) ) );
		} finally {
			TempDir::remove( $root );
		}
	}

	#[RunInSeparateProcess]
	public function test_a_php_whose_intl_cannot_casefold_compares_protected_names_as_without_intl(): void {
		if ( ! class_exists( \Normalizer::class ) ) {
			self::markTestSkipped( 'The intl extension is not loaded.' );
		}
		// intl defines NFKC_Casefold only when it was built with ICU 56 or later.
		self::host( [ 'undefined' => [ 'Normalizer::FORM_KC_CF' ] ] );
		$root = TempDir::create( 'planner-host' );
		try {
			mkdir( $root . '/live' );
			mkdir( $root . '/stage' . $root . '/live', 0700, true );
			// A plan that finds out itself whether to normalize names, as the container's does.
			$plan = new ApplyPlan( [ $root . '/live' ], [ $root . "/live/priv\u{00E9}" ] );
			// A decomposed é may name the protected folder; only normalization could tell.
			$entry = $plan->inspect( $root . '/stage', $root . "/live/prive\u{0301}/key" );
			self::assertSame( [ 'refuse', 'unverified_name' ], [ $entry['action'], $entry['reason'] ] );
			// The same spelling needs no normalization, and a name of ASCII alone none either.
			self::assertSame( 'protected', $plan->inspect( $root . '/stage', $root . "/live/priv\u{00E9}/key" )['reason'] );
			self::assertSame( 'missing_or_linked_source', $plan->inspect( $root . '/stage', $root . '/live/prive/key' )['reason'] );
		} finally {
			TempDir::remove( $root );
		}
	}

	/**
	 * Makes this process a host as described (tests/Fixtures/restore-host.php).
	 *
	 * @param array{disabled?: list<string>, euid?: int, undefined?: list<string>} $host Host.
	 */
	private static function host( array $host ): void {
		if ( ( isset( $host['disabled'] ) || isset( $host['euid'] ) ) && ! \function_exists( 'posix_geteuid' ) ) {
			self::markTestSkipped( 'The POSIX extension is not loaded.' );
		}
		$GLOBALS['backups_for_restic_test_host'] = $host;
		require_once dirname( __DIR__, 2 ) . '/Fixtures/restore-host.php';
		// Infection ends a mutant's PHPUnit process at its timeout, but not this process of the
		// test's own: a loop that a mutant makes endless ends here after 10 s of CPU time.
		set_time_limit( 10 );
	}
}
