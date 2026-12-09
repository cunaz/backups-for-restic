<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\WordPress;

use BackupsForRestic\Database\Restore\ServerFloor;
use BackupsForRestic\Doctor\Doctor;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\WordPress\Messages;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The texts of a database server below the oldest releases that a database rehearsal and a
 * table exchange run on (ServerFloor): they name the version that the server reports where it
 * is known, the oldest supported releases, and what the administrator can do. Messages calls
 * WordPress's __(), so each test loads a stub in a process of its own.
 */
final class DatabaseServerMessagesTest extends TestCase {

	private static function translations(): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/WordPress/translate.php';
	}

	#[RunInSeparateProcess]
	public function test_a_refused_rehearsal_or_exchange_names_the_oldest_releases_and_what_to_do(): void {
		self::translations();
		$texts = Messages::job_error( ServerFloor::UNSUPPORTED );

		self::assertSame( 'The database server of this site is older than MySQL 8.0 and MariaDB 10.6, the oldest releases on which the plugin rehearses and exchanges a database.', $texts['message'] );
		self::assertStringContainsString( 'MySQL ' . ServerFloor::MYSQL . ' and MariaDB ' . ServerFloor::MARIADB . ',', $texts['message'] );
		self::assertStringContainsString( 'Nothing was written to the database. Backups go on and keep the database as plain SQL files.', $texts['hint'] );
		self::assertStringContainsString( 'do it by hand with the command-line client, as the recovery guide describes', $texts['hint'] );
		self::assertStringContainsString( 'Or move the site to MySQL 8.0 or MariaDB 10.6 or later, where the rehearsal runs; the table exchange needs MySQL 8.0.22 or later.', $texts['hint'] );
		self::assertSame( $texts, Messages::job_error( ServerFloor::UNSUPPORTED, 'restore' ) );
		self::assertSame( $texts, Messages::job_error( ServerFloor::UNSUPPORTED, 'database_apply' ) );
	}

	#[RunInSeparateProcess]
	public function test_the_refusal_names_the_version_that_the_server_reports(): void {
		self::translations();
		$general = Messages::job_error( ServerFloor::UNSUPPORTED );

		$named = Messages::unsupported_server( '5.7.44-log' );

		self::assertSame( 'The database server of this site reports version 5.7.44-log, which is older than MySQL 8.0 and MariaDB 10.6, the oldest releases on which the plugin rehearses and exchanges a database.', $named['message'] );
		self::assertSame( $general['hint'], $named['hint'] );
		self::assertSame( $general, Messages::unsupported_server( '' ), 'Without a version the texts of the code.' );
	}

	#[RunInSeparateProcess]
	public function test_a_refused_rehearsal_names_the_version_that_its_job_kept(): void {
		self::translations();
		$job        = new Job( '20261208T120000Z-0c0e12', JobType::Restore, 'manual', 1_800_000_000 );
		$job->state = JobState::Failed;
		$job->error = new JobError( ServerFloor::UNSUPPORTED, 'The database server is older than MySQL 8.0 and MariaDB 10.6, the oldest releases that a database rehearsal runs on.', false );
		self::assertSame( Messages::job_error( ServerFloor::UNSUPPORTED, 'restore' ), Messages::job_failure( $job ), 'Without the version the general text.' );

		$job->data['database_server'] = '10.5.29-MariaDB';

		self::assertSame( Messages::unsupported_server( '10.5.29-MariaDB' ), Messages::job_failure( $job ) );
		// The version of another code's job is not used.
		$job->error = new JobError( 'database_restore_format', 'The SQL dump could not be verified.', false );
		self::assertSame( Messages::job_error( 'database_restore_format', 'restore' ), Messages::job_failure( $job ) );
	}

	#[RunInSeparateProcess]
	public function test_the_environment_names_the_version_and_says_what_goes_on_below_the_floor(): void {
		self::translations();
		$texts = static fn ( string $version ): array => Messages::check( Doctor::database_server( ServerFloor::of( $version ) ) );

		self::assertSame(
			[
				'label'       => 'The database server is supported',
				'description' => 'It reports version 8.4.13.',
			],
			$texts( '8.4.13' )
		);
		$dump = $texts( '5.7.44-log' );
		self::assertSame( 'The database server is older than MySQL 8.0 and MariaDB 10.6', $dump['label'] );
		self::assertStringStartsWith( 'It reports version 5.7.44-log. Backups go on and keep the database as plain SQL files, which the command-line client imports as the recovery guide describes; the database dump is tested on this release.', $dump['description'] );
		$untested = $texts( '10.5.29-MariaDB' );
		self::assertSame( $dump['label'], $untested['label'] );
		self::assertStringContainsString( 'It reports version 10.5.29-MariaDB.', $untested['description'] );
		self::assertStringContainsString( 'but the database dump is not tested on this release; it is tested from MySQL 5.7 and MariaDB 10.6 on.', $untested['description'] );
		$unknown = $texts( 'unknown' );
		self::assertSame( 'The version of the database server is not known', $unknown['label'] );
		self::assertStringContainsString( 'so database rehearsals and table exchanges are not refused for it.', $unknown['description'] );
		foreach ( [ $dump, $untested, $unknown ] as $below ) {
			self::assertStringContainsString( 'MySQL 8.0 or MariaDB 10.6 or later, and the table exchange needs MySQL 8.0.22 or later.', $below['description'] );
		}
	}
}
