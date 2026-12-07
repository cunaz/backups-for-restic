<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\UserSpaceFiles;
use PHPUnit\Framework\TestCase;

/**
 * What a download of staged files opens (ADR 0040): one regular file with one name, by its path
 * for a file and by its kind alone for the report, the ZIP and the database report, checked
 * again once it is open, so that a file that another request gives a second name or replaces
 * between the check and the open is not served.
 */
final class StagingDownloadTest extends TestCase {

	private string $directory;

	private string $restores;

	private string $staged;

	private JobStore $jobs;

	private Staging $staging;

	private Job $job;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'staging-download' );
		$this->restores  = $this->directory . '/private/restores';
		mkdir( $this->restores, 0700, true );
		$clock            = new FrozenClock();
		$this->jobs       = new JobStore( $this->directory . '/private/jobs', new Redactor(), new SystemRandom() );
		$this->staging    = new Staging( $this->restores, $this->jobs, $clock );
		$job              = $this->jobs->create( JobType::Restore, 'manual', $clock->seconds - 3600 );
		$job->state       = JobState::Succeeded;
		$job->finished_at = $clock->seconds - 60;
		$this->jobs->save( $job );
		$this->job    = $job;
		$this->staged = $this->restores . '/' . $job->id;
		mkdir( $this->staged . '/files/site', 0700, true );
		file_put_contents( $this->staged . '/files/site/one.txt', 'one!' );
		file_put_contents( $this->staged . '/entries.jsonl', "{}\n" );
		file_put_contents( $this->staged . '/selection.zip', 'archive' );
		file_put_contents( $this->staged . '/database-preview.json', '{}' );
	}

	protected function tearDown(): void {
		UserSpaceFiles::disable();
		TempDir::remove( $this->directory );
	}

	/** Reads and closes what open_download() opened. */
	private static function read( mixed $handle ): string {
		self::assertIsResource( $handle );
		$content = (string) stream_get_contents( $handle );
		fclose( $handle );
		return $content;
	}

	public function test_a_kind_that_is_not_offered_opens_nothing(): void {
		foreach ( [ 'listing', 'entries', 'File', '' ] as $kind ) {
			self::assertNull( $this->staging->open_download( $this->job->id, 24, $kind, '' ), $kind );
			self::assertNull( $this->staging->open_download( $this->job->id, 24, $kind, '/site/one.txt' ), $kind );
		}
	}

	public function test_a_report_an_archive_or_a_database_report_is_named_by_its_kind_alone(): void {
		$contents = [
			'report'          => "{}\n",
			'archive'         => 'archive',
			'database_report' => '{}',
		];
		foreach ( $contents as $kind => $content ) {
			self::assertSame( $content, self::read( $this->staging->open_download( $this->job->id, 24, $kind, '' ) ), $kind );
			// A path with it names nothing, also one that names a staged file.
			foreach ( [ '/site/one.txt', '/', '/entries.jsonl' ] as $path ) {
				self::assertNull( $this->staging->open_download( $this->job->id, 24, $kind, $path ), $kind . ' ' . $path );
			}
		}
	}

	public function test_a_path_whose_last_name_is_too_long_for_a_file_opens_nothing_also_below_a_file(): void {
		$long = str_repeat( 'n', 256 );
		// Not the file before that name, and no error: nothing is there to download.
		self::assertNull( $this->staging->open_download( $this->job->id, 24, 'file', '/site/one.txt/' . $long ) );
		self::assertNull( $this->staging->open_download( $this->job->id, 24, 'file', '/site/' . $long ) );
		self::assertSame( 'one!', self::read( $this->staging->open_download( $this->job->id, 24, 'file', '/site/one.txt' ) ) );
	}

	public function test_a_staged_file_is_offered_whatever_its_permission_bits(): void {
		// Staging makes every file 0600; one that another request gave other bits is still the file.
		chmod( $this->staged . '/files/site/one.txt', 0701 );
		chmod( $this->staged . '/entries.jsonl', 0705 );
		self::assertSame( 'one!', self::read( $this->staging->open_download( $this->job->id, 24, 'file', '/site/one.txt' ) ) );
		self::assertSame( "{}\n", self::read( $this->staging->open_download( $this->job->id, 24, 'report', '' ) ) );
		self::assertSame( 'restores/' . $this->job->id . '/entries.jsonl', $this->staging->listing( 24 )[0]->report );
	}

	public function test_a_staged_file_that_cannot_be_read_opens_nothing(): void {
		chmod( $this->staged . '/files/site/one.txt', 0200 );
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			if ( is_readable( $this->staged . '/files/site/one.txt' ) ) {
				self::markTestSkipped( 'This user bypasses file permissions.' );
			}
			self::assertNull( $this->staging->open_download( $this->job->id, 24, 'file', '/site/one.txt' ) );
		} finally {
			restore_error_handler();
		}
	}

	public function test_a_file_that_gets_a_second_name_right_before_it_is_opened_is_not_served(): void {
		$file  = $this->staged . '/files/site/one.txt';
		$given = false;
		UserSpaceFiles::enable(
			'',
			'',
			null,
			static function ( string $path ) use ( $file, &$given ): void {
				if ( ! $given && $path === $file ) {
					// Another request links the checked file under a second name: it is no longer
					// a file with one name, which is all that a download serves.
					$given = link( $file, $file . '.second' );
				}
			}
		);
		try {
			$handle = $this->staging->open_download( $this->job->id, 24, 'file', '/site/one.txt' );
		} finally {
			UserSpaceFiles::disable();
		}
		self::assertTrue( $given );
		self::assertNull( $handle );
	}

	public function test_a_file_that_another_one_replaces_right_before_it_is_opened_is_not_served(): void {
		$file     = $this->staged . '/files/site/one.txt';
		$replaced = false;
		UserSpaceFiles::enable(
			'',
			'',
			null,
			static function ( string $path ) use ( $file, &$replaced ): void {
				if ( ! $replaced && $path === $file ) {
					// Another file with one name takes the checked one's name: same folder, same
					// file system, another inode.
					file_put_contents( $file . '.new', 'other' );
					$replaced = rename( $file . '.new', $file );
				}
			}
		);
		try {
			$handle = $this->staging->open_download( $this->job->id, 24, 'file', '/site/one.txt' );
		} finally {
			UserSpaceFiles::disable();
		}
		self::assertTrue( $replaced );
		self::assertNull( $handle );
		self::assertSame( 'other', file_get_contents( $file ) );
	}
}
