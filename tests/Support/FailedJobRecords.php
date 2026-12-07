<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use PHPUnit\Event\Code\Test;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Keeps the records of the jobs that a failed integration test touched: the document and the
 * event log of each job whose files changed since the test began, under failed-jobs/ in the test
 * site's tools directory, a directory per test, which the integration job's artifact carries
 * (.github/workflows/integration.yml). The suite's last class removes the plugin's private
 * directory with every job in it (UninstallTest), so the job's step that collected the logs after
 * the suite found none. Only job.json and events.log, as that step takes them where the suite
 * stops early: undo journals and staged bytes stay where they are. Registered in
 * phpunit-integration.xml.dist; nothing is kept where the copy fails.
 */
final class FailedJobRecords implements Extension {

	/** The records of a job that are kept. */
	private const array FILES = [ 'job.json', 'events.log' ];

	/** Unix time at which the current test began its preparation. */
	private static int $began = 0;

	/** How many tests' records were kept, which orders the directories. */
	private static int $kept = 0;

	public function bootstrap( Configuration $configuration, Facade $facade, ParameterCollection $parameters ): void {
		$facade->registerSubscribers(
			new class() implements PreparationStartedSubscriber {
				public function notify( PreparationStarted $event ): void {
					FailedJobRecords::began( time() );
				}
			},
			new class() implements FailedSubscriber {
				public function notify( Failed $event ): void {
					FailedJobRecords::keep( $event->test() );
				}
			},
			new class() implements ErroredSubscriber {
				public function notify( Errored $event ): void {
					FailedJobRecords::keep( $event->test() );
				}
			}
		);
	}

	/** Notes when the current test began. */
	public static function began( int $now ): void {
		self::$began = $now;
	}

	/**
	 * Keeps the records of the jobs that the given test touched, which failed or errored, under a
	 * directory of its own.
	 */
	public static function keep( Test $test ): void {
		$name = $test instanceof TestMethod ? substr( (string) strrchr( '\\' . $test->className(), '\\' ), 1 ) . '-' . $test->methodName() . ( $test->testData()->hasDataFromDataProvider() ? '-' . $test->testData()->dataFromDataProvider()->dataSetName() : '' ) : $test->name();
		$name = substr( trim( (string) preg_replace( '/[^A-Za-z0-9_.-]+/', '-', (string) $name ), '-' ), 0, 160 );
		self::copy( TestSite::private_dir() . '/jobs', TestSite::tools_dir() . '/failed-jobs/' . sprintf( '%02d', ++self::$kept ) . '-' . $name, self::$began );
	}

	/**
	 * Copies job.json and events.log of each job under the given directory whose records changed
	 * at or after the given time into the destination, a directory per job.
	 *
	 * @param string $jobs        The plugin's directory of jobs.
	 * @param string $destination Where the copies go.
	 * @param int    $since       Unix time from which on a change counts.
	 * @return list<string> The IDs of the jobs whose records were copied.
	 */
	public static function copy( string $jobs, string $destination, int $since ): array {
		$entries = @scandir( $jobs );
		$copied  = [];
		foreach ( false === $entries ? [] : $entries as $id ) {
			if ( '.' === $id || '..' === $id || ! is_dir( $jobs . '/' . $id ) ) {
				continue;
			}
			$changed = [];
			foreach ( self::FILES as $file ) {
				$time = @filemtime( $jobs . '/' . $id . '/' . $file );
				if ( false !== $time ) {
					$changed[ $file ] = $time;
				}
			}
			if ( [] === $changed || max( $changed ) < $since || ( ! is_dir( $destination . '/' . $id ) && ! @mkdir( $destination . '/' . $id, 0700, true ) ) ) {
				continue;
			}
			foreach ( array_keys( $changed ) as $file ) {
				@copy( $jobs . '/' . $id . '/' . $file, $destination . '/' . $id . '/' . $file );
			}
			$copied[] = $id;
		}
		sort( $copied, SORT_STRING );
		return $copied;
	}
}
