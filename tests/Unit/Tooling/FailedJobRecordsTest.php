<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Tooling;

use BackupsForRestic\Tests\Support\FailedJobRecords;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The records of the jobs that a failed integration test touched, which the integration job's
 * artifact carries (tests/Support/FailedJobRecords.php, .github/workflows/integration.yml).
 * Before, the job's step that collects the logs looked for them only after the suite, whose last
 * class removes the plugin's private directory, and the artifact of an exchange that failed on
 * CI on 2026-12-07 held no event of its job.
 */
final class FailedJobRecordsTest extends TestCase {

	private string $scratch;

	protected function setUp(): void {
		$this->scratch = TempDir::create( 'failed-job-records' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->scratch );
	}

	public function test_the_document_and_the_event_log_of_each_job_changed_since_the_test_began_are_kept(): void {
		$jobs = $this->scratch . '/jobs';
		$this->job(
			$jobs,
			'earlier',
			[
				'job.json'   => 1000,
				'events.log' => 1000,
			]
		);
		$this->job(
			$jobs,
			'touched',
			[
				'job.json'     => 3000,
				'events.log'   => 3000,
				'undo.journal' => 3000,
			]
		);
		$this->job(
			$jobs,
			'logged',
			[
				'job.json'   => 1000,
				'events.log' => 3000,
			]
		);
		$this->job( $jobs, 'unwritten', [ 'job.json' => 3000 ] );
		file_put_contents( $jobs . '/stray', '' );
		$kept = $this->scratch . '/kept/01-Test';
		self::assertSame( [ 'logged', 'touched', 'unwritten' ], FailedJobRecords::copy( $jobs, $kept, 2000 ) );
		self::assertSame( [ 'events.log', 'job.json' ], self::names( $kept . '/touched' ), 'Only the document and the event log: an undo journal stays where it is.' );
		self::assertSame( 'touched/events.log', file_get_contents( $kept . '/touched/events.log' ) );
		self::assertSame( [ 'events.log', 'job.json' ], self::names( $kept . '/logged' ), 'A job whose log changed is kept whole.' );
		self::assertSame( [ 'job.json' ], self::names( $kept . '/unwritten' ) );
		self::assertSame( [ 'logged', 'touched', 'unwritten' ], self::names( $kept ), 'A job that did not change since the test began is not kept.' );
	}

	public function test_a_site_without_jobs_keeps_nothing(): void {
		self::assertSame( [], FailedJobRecords::copy( $this->scratch . '/jobs', $this->scratch . '/kept', 0 ) );
		self::assertDirectoryDoesNotExist( $this->scratch . '/kept' );
	}

	public function test_the_integration_suite_keeps_the_records_of_a_failed_test(): void {
		$config = simplexml_load_string( (string) file_get_contents( dirname( __DIR__, 3 ) . '/phpunit-integration.xml.dist' ) );
		self::assertNotFalse( $config );
		$classes = $config->xpath( '/phpunit/extensions/bootstrap/@class' );
		self::assertIsArray( $classes );
		self::assertSame( [ FailedJobRecords::class ], array_map( 'strval', $classes ) );
	}

	public function test_the_integration_job_puts_the_kept_records_into_its_artifact(): void {
		$workflow = (string) file_get_contents( dirname( __DIR__, 3 ) . '/.github/workflows/integration.yml' );
		self::assertSame( 1, preg_match( '/ {6}- name: Collect logs\n(?: {8}(?!run:).*\n)* {8}run: \|\n((?: {10}.*\n|\n)+)/', $workflow, $match ), 'The integration job has a step that collects its logs.' );
		file_put_contents( $this->scratch . '/step.sh', (string) preg_replace( '/^ {10}/m', '', $match[1] ) );
		$this->job(
			$this->scratch . '/.tools/failed-jobs/01-DatabaseExchangeRequestTest-test_x',
			'a1',
			[
				'job.json'   => 1000,
				'events.log' => 1000,
			]
		);
		$process = proc_open(
			[ 'bash', '--noprofile', '--norc', '-eo', 'pipefail', $this->scratch . '/step.sh' ],
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes,
			$this->scratch,
			[ 'PATH' => (string) getenv( 'PATH' ) ]
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		self::assertSame( 0, proc_close( $process ), $output );
		self::assertSame( 'a1/events.log', file_get_contents( $this->scratch . '/logs/failed-jobs/01-DatabaseExchangeRequestTest-test_x/a1/events.log' ), 'The artifact holds the records that the failed test left.' );
		self::assertFileExists( $this->scratch . '/logs/failed-jobs/01-DatabaseExchangeRequestTest-test_x/a1/job.json' );
	}

	/**
	 * Writes the files of a job, each with its path under the jobs as its content, changed at the
	 * given time.
	 *
	 * @param array<string,int> $files Names and times.
	 */
	private function job( string $jobs, string $id, array $files ): void {
		mkdir( $jobs . '/' . $id, 0700, true );
		foreach ( $files as $name => $time ) {
			file_put_contents( $jobs . '/' . $id . '/' . $name, $id . '/' . $name );
			touch( $jobs . '/' . $id . '/' . $name, $time );
		}
	}

	/**
	 * The names in a directory, sorted.
	 *
	 * @return list<string>
	 */
	private static function names( string $directory ): array {
		$names = array_values( array_diff( (array) scandir( $directory ), [ '.', '..' ] ) );
		$names = array_map( 'strval', $names );
		sort( $names, SORT_STRING );
		return $names;
	}
}
