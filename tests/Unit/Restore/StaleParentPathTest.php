<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Engine\Restore\Files as RestoreFiles;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\Apply\PlanBuild;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Restore\ApplyManifest;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\ChunkDigest;
use BackupsForRestic\Restore\DirectorySpellings;
use BackupsForRestic\Restore\DiskFilePlan;
use BackupsForRestic\Restore\FileChange;
use BackupsForRestic\Restore\FileMaintenance;
use BackupsForRestic\Restore\FileVerification;
use BackupsForRestic\Restore\KeptList;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Support\Bytes;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\ParentSwap;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The checks of the restore code that use a path only at its canonical path, with its real path,
 * after this process resolved it. PHP keeps the real path of every folder that it resolved for
 * two minutes (realpath_cache_ttl), and clearing the cache for one path leaves the real paths of
 * its parents. A parent that another process replaced with a link after this process resolved
 * the path must make the check fail: what lies below the link may be anywhere.
 */
final class StaleParentPathTest extends TestCase {

	private const string RESTORE = '20261120T000000Z-123456';
	private const string PLAN    = '20261120T000100Z-abcdef';

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'stale-parent' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/**
	 * A kept entry, as an undo writes one.
	 *
	 * @return array<string, mixed>
	 */
	private static function row( int $number ): array {
		return ApplyManifest::row( Bytes::base64url_encode( '/site/file-' . $number ), '/site/file-' . $number, 'keep', 'changed_since_apply' );
	}

	/**
	 * The live file of a verification, which this process has read once.
	 *
	 * @return array{string, string} The file and the SHA-256 of its content.
	 */
	private function live_file(): array {
		$folder = $this->directory . '/site/wp-content';
		mkdir( $folder, 0700, true );
		$file = $folder . '/page.html';
		file_put_contents( $file, str_repeat( 'live content ', 100 ) );
		return [ $file, hash( 'sha256', (string) file_get_contents( $file ) ) ];
	}

	/**
	 * Expects a refusal with the given exception and text.
	 *
	 * @param class-string<\Throwable> $type    Exception.
	 * @param string                   $message Its text.
	 * @param \Closure(): mixed        $call    What must refuse.
	 */
	private static function refused( string $type, string $message, \Closure $call ): void {
		try {
			$call();
			self::fail( 'A path below a link may be anywhere: ' . $message );
		} catch ( \Throwable $refused ) {
			self::assertInstanceOf( $type, $refused );
			self::assertSame( $message, $refused->getMessage() );
		}
	}

	public function test_an_incremental_verification_refuses_a_file_below_a_parent_that_became_a_link(): void {
		[ $file ] = $this->live_file();
		$cursor   = [];
		self::assertTrue( ChunkDigest::valid( (string) ChunkDigest::advance( $file, microtime( true ) + 30, $cursor ) ) );
		ParentSwap::replace_with_link( $this->directory . '/site' );

		$cursor = [];
		self::refused( StorageFailed::class, 'A file selected for verification is no longer regular.', static fn () => ChunkDigest::advance( $file, microtime( true ) + 30, $cursor ) );
	}

	public function test_a_verification_does_not_match_a_file_below_a_parent_that_became_a_link(): void {
		[ $file, $digest ] = $this->live_file();
		mkdir( $this->directory . '/private', 0700 );
		$verification = new FileVerification( $this->directory . '/private', 'job' );
		self::assertTrue( $verification->matches( $file, $digest, 1 ) );
		ParentSwap::replace_with_link( $this->directory . '/site' );

		self::assertFalse( $verification->matches( $file, $digest, 1 ), 'A file below a link may be anywhere.' );
	}

	public function test_the_kept_entries_refuse_a_page_below_a_parent_that_became_a_link(): void {
		$kept = $this->directory . '/apply/kept';
		mkdir( $kept, 0700, true );
		$list   = new KeptList( $kept );
		$digest = $list->append( 0, null, self::row( 0 ) );
		// The second entry reads the counted page: this process resolves it, its parents with it.
		$digest = $list->append( 1, $digest, self::row( 1 ) );
		ParentSwap::replace_with_link( $this->directory . '/apply' );

		self::refused( StorageFailed::class, 'A file of the kept entries is missing or unreadable.', static fn () => $list->append( 2, $digest, self::row( 2 ) ) );
	}

	public function test_a_file_plan_refuses_its_sealed_header_below_a_parent_that_became_a_link(): void {
		$directory = $this->directory . '/apply/plan';
		mkdir( $directory, 0700, true );
		$plan = new DiskFilePlan( $directory );
		$plan->put( 'rows', 0, self::row( 0 ) );
		$digest = $plan->seal( 'apply', 'restore', true, false, [ 'rows' => 1 ], 1, 0, 0 );
		$open   = new DiskFilePlan( $directory );
		self::assertSame( 1, $open->open( $digest )['entries'] );
		ParentSwap::replace_with_link( $this->directory . '/apply' );

		self::refused( StorageFailed::class, 'A bounded private file plan component is unreadable.', static fn () => $open->open( $digest ) );
	}

	public function test_a_spelling_index_below_a_parent_that_became_a_link_is_refused(): void {
		$folder = $this->directory . '/site/uploads';
		mkdir( $folder, 0700, true );
		touch( $folder . '/a.txt' );
		touch( $folder . '/b.txt' );
		$workspace = $this->directory . '/apply/spelling';
		mkdir( $workspace, 0700, true );
		// The first worker reads the folder's names once the second of its last change is over and
		// leaves the index. A second one, made before the swap, resolved the workspace then, and
		// opens the index after it.
		self::assertTrue( ( new DirectorySpellings( $workspace, microtime( true ) + 30 ) )->unique( $folder, 'c.txt' ) );
		$worker = new DirectorySpellings( $workspace, microtime( true ) + 30 );
		ParentSwap::replace_with_link( $this->directory . '/apply' );

		self::refused( StorageFailed::class, 'A directory spelling index is no longer a private regular file.', static fn () => $worker->unique( $folder, 'c.txt' ) );
	}

	public function test_the_working_directories_of_a_review_refuse_a_parent_that_became_a_link(): void {
		$apply = $this->directory . '/apply';
		foreach ( [ 'kept', 'plan', 'spelling' ] as $name ) {
			mkdir( $apply . '/' . $name, 0700, true );
		}
		// Made once, as a worker makes them: this process resolves each folder.
		new KeptList( $apply . '/kept' );
		new DiskFilePlan( $apply . '/plan' );
		new DirectorySpellings( $apply . '/spelling', microtime( true ) + 30 );
		ParentSwap::replace_with_link( $apply );

		self::refused( StorageFailed::class, 'The private file plan directory is unavailable.', static fn () => new KeptList( $apply . '/kept' ) );
		self::refused( StorageFailed::class, 'The private file plan directory is unavailable.', static fn () => new DiskFilePlan( $apply . '/plan' ) );
		self::refused( StorageFailed::class, 'The file preview name-index directory is unavailable.', static fn () => new DirectorySpellings( $apply . '/spelling', microtime( true ) + 30 ) );
	}

	public function test_the_removal_of_a_preview_deletes_nothing_below_a_parent_that_became_a_link(): void {
		$restores = $this->directory . '/private/restores';
		$data     = $restores . '/' . self::RESTORE . '/plans/' . self::PLAN;
		mkdir( $data, 0700, true );
		file_put_contents( $data . '/sealed.json', '{}' );
		$staging = new Staging( $restores, new JobStore( $this->directory . '/private/jobs', new Redactor(), new SystemRandom() ), new FrozenClock() );
		self::assertSame( dirname( $data ), realpath( dirname( $data ) ) );
		ParentSwap::replace_with_link( $restores . '/' . self::RESTORE );

		self::refused( StorageFailed::class, 'The preview storage parent is not canonical.', static fn () => $staging->remove_plan( self::RESTORE, self::PLAN, INF ) );
		self::assertFileExists( $restores . '/' . self::RESTORE . '.moved/plans/' . self::PLAN . '/sealed.json' );
	}

	/**
	 * FileChange::at() holds without a clearing of its own: each step reads its record first
	 * (read(), regular()), which clears the whole cache, and the later checks come after
	 * current_directory(). This shows it for the proof of a restore of a stopped undo.
	 */
	public function test_a_stopped_undo_counts_no_restore_below_a_parent_that_became_a_link(): void {
		$site    = $this->directory . '/site';
		$path    = $site . '/selected.php';
		$files   = $this->directory . '/files';
		$journal = $this->directory . '/journal';
		mkdir( $site, 0700 );
		mkdir( $files . $site, 0700, true );
		$plan   = new ApplyPlan( [ $site ], [ $journal ] );
		$worker = static fn ( ?\Closure $observer = null ): FileChange => new FileChange( $plan, $files, $journal, null, 'undo', $observer );
		file_put_contents( $path, 'old' );
		file_put_contents( $files . $path, 'new' );
		self::assertTrue( ( new FileChange( $plan, $files, $journal ) )->apply( $path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		// The undo stops after it renamed the saved file back, before the record that completes it.
		$stop = static function ( string $done, string $on ) use ( $path ): void {
			if ( 'rename' === $done && $path === $on ) {
				throw new \DomainException( 'The worker was killed.' );
			}
		};
		try {
			$worker( $stop )->undo( $path, 'replace', INF, 'restore' );
			self::fail( 'The worker must stop.' );
		} catch ( \DomainException $stopped ) {
			self::assertSame( 'The worker was killed.', $stopped->getMessage() );
		}
		self::assertSame( 'old', file_get_contents( $path ) );
		self::assertSame( $path, realpath( $path ) );
		ParentSwap::replace_with_link( $site );

		// The saved file at the live path proves the restore only at the canonical path.
		self::assertNull( $worker()->reverted( $path, 'replace' ) );
		self::assertSame( 'restore', json_decode( (string) file_get_contents( $journal . '/entry.json' ), true, flags: JSON_THROW_ON_ERROR )['phase'] );
	}

	public function test_an_undo_review_keeps_a_created_folder_below_a_parent_that_became_a_link(): void {
		$site   = $this->directory . '/site';
		$target = $site . '/created';
		mkdir( $target, 0700, true );
		mkdir( $this->directory . '/plan', 0700 );
		$disk   = new DiskFilePlan( $this->directory . '/plan' );
		$cursor = [];
		self::assertTrue( PlanBuild::children_removable( $disk, $target, microtime( true ) + 30, $cursor ) );
		ParentSwap::replace_with_link( $site );

		$cursor = [];
		self::assertSame( 'new_children', PlanBuild::children_removable( $disk, $target, microtime( true ) + 30, $cursor ), 'A folder below a link may be anywhere.' );
	}

	public function test_a_restore_directory_below_a_parent_that_became_a_link_has_changed(): void {
		$directory = $this->directory . '/private/restores/' . self::RESTORE . '/files';
		mkdir( $directory, 0700, true );
		$bound = RestoreFiles::bind( $directory );
		self::assertSame( $directory, $bound['path'] );
		RestoreFiles::verify( $bound );
		ParentSwap::replace_with_link( $this->directory . '/private' );

		self::refused( FormatException::class, 'A restore directory has changed since the run started.', static fn () => RestoreFiles::verify( $bound ) );
		self::assertSame( $this->directory . '/private.moved/restores/' . self::RESTORE . '/files', RestoreFiles::bind( $directory )['path'] );
	}

	public function test_maintenance_refuses_a_job_directory_below_a_parent_that_became_a_link(): void {
		$root      = $this->directory . '/site';
		$directory = $root . '/jobs/' . self::RESTORE;
		mkdir( $directory, 0700, true );
		$maintenance = new FileMaintenance( $root );
		$maintenance->enter( self::RESTORE, $directory, '' );
		$maintenance->release( self::RESTORE, $directory );
		// The release's unlink() cleared this process's cache; a later request resolves the job's
		// folder and the root again, as here.
		self::assertSame( $directory, realpath( $directory ) );
		self::assertSame( $root, realpath( $root ) );
		ParentSwap::replace_with_link( $root . '/jobs' );

		self::refused( StorageFailed::class, 'The maintenance job identity or root is invalid.', static fn () => $maintenance->enter( self::RESTORE, $directory, '' ) );
		self::assertFileDoesNotExist( $root . '/.maintenance' );
	}

	public function test_maintenance_refuses_a_job_directory_that_is_not_named_after_the_job(): void {
		$root = $this->directory . '/site';
		mkdir( $root . '/jobs/' . self::PLAN, 0700, true );
		$maintenance = new FileMaintenance( $root );

		self::refused( StorageFailed::class, 'The maintenance job identity or root is invalid.', static fn () => $maintenance->enter( self::RESTORE, $root . '/jobs/' . self::PLAN, '' ) );
		self::assertFileDoesNotExist( $root . '/.maintenance' );
	}
}
