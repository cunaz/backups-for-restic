<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\DirectorySpellings;
use BackupsForRestic\Restore\FileWorkPending;
use BackupsForRestic\Tests\Support\EquatingHost;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The review of live folders whose file systems take other spellings for one name than ext4's
 * casefolding does (EquatingPlanTestCase), with their rules in PHP (EquatingHost): NTFS, which
 * takes a dotless i for an i and finds an entry by its short name, and a case-insensitive APFS.
 * The review never guesses a rule: it refuses a name that the folder does not list while the file
 * system finds an entry under it, and names the entry that has the same device and inode, first
 * among the names that compare alike with protected paths, then among the others of a folder of
 * up to 2048 names; in a wider folder, which a background review indexes, only among the names
 * that compare alike and only until the deadline of its tick, also where the folder shrank since.
 * Each test runs in a process of its own, which stands in for the functions by which the
 * review finds an entry, and in one test also for the worker's clock
 * (tests/Fixtures/restore-file-host.php).
 */
#[RunTestsInSeparateProcesses]
final class PlannerEquatingHostTest extends TestCase {

	private string $host = '';
	private string $live;
	private string $files;
	private string $staged;

	protected function tearDown(): void {
		if ( '' !== $this->host ) {
			TempDir::remove( $this->host );
		}
	}

	/**
	 * Makes the live folder of a file system with a rule, and the staging folder beside it.
	 *
	 * @param \Closure(string):string $rule  Key of a name under the rule.
	 * @param array<string, string>   $short Short names of the live folder's entries.
	 */
	private function host( \Closure $rule, array $short = [] ): void {
		[ $this->live, $apart, $this->host ] = EquatingHost::create( 'planner', $rule, $short );
		$this->files                         = $apart . '/stage';
		$this->staged                        = $this->files . $this->live;
		mkdir( $this->staged, 0700, true );
	}

	/**
	 * The decision on a snapshot name that the live folder holds under another spelling.
	 *
	 * @param string|null $held The live spelling that the decision names, null for none.
	 * @return array<string, string|null>
	 */
	private function refused( string $name, ?string $held ): array {
		return [
			'path'        => $this->live . '/' . $name,
			'destination' => $this->live . '/' . $name,
			'action'      => 'refuse',
			'reason'      => 'equated_destination',
		] + ( null === $held ? [] : [ 'spelling' => $this->live . '/' . $held ] );
	}

	/**
	 * The decision of a background review on a path, over as many of its ticks as it takes to
	 * index the folders on the way: a reading waits for the second of a folder's last change to
	 * pass.
	 *
	 * @return array<string, string|null>
	 */
	private function reviewed( ApplyPlan $plan, string $path ): array {
		$until = microtime( true ) + 10.0;
		while ( true ) {
			try {
				return $plan->inspect( $this->files, $path, new DirectorySpellings( $this->host . '/review', microtime( true ) + 2.0 ) );
			} catch ( FileWorkPending ) {
				self::assertLessThan( $until, microtime( true ), 'The review did not index the folder within 10 seconds.' );
				usleep( 50000 );
			}
		}
	}

	public function test_ntfs_takes_a_dotless_i_for_an_i_and_the_review_names_the_entry(): void {
		$this->host( EquatingHost::ntfs() );
		file_put_contents( $this->live . '/info.txt', 'live' );
		file_put_contents( $this->staged . "/\u{131}nfo.txt", 'snapshot' );
		$plan = new ApplyPlan( [ $this->live ], [] );
		self::assertSame( $this->refused( "\u{131}nfo.txt", 'info.txt' ), $plan->inspect( $this->files, $this->live . "/\u{131}nfo.txt" ) );
		self::assertSame( 'live', file_get_contents( $this->live . '/info.txt' ) );
	}

	public function test_a_short_name_of_ntfs_is_named_by_the_identity_of_its_entry(): void {
		$this->host( EquatingHost::ntfs(), [ 'PHOTOG~1.JPG' => 'Photograph.jpeg' ] );
		file_put_contents( $this->live . '/Photograph.jpeg', 'live' );
		file_put_contents( $this->live . '/Other.jpeg', 'live' );
		file_put_contents( $this->staged . '/PHOTOG~1.JPG', 'snapshot' );
		$plan = new ApplyPlan( [ $this->live ], [] );
		self::assertSame( $this->refused( 'PHOTOG~1.JPG', 'Photograph.jpeg' ), $plan->inspect( $this->files, $this->live . '/PHOTOG~1.JPG' ) );
	}

	public function test_a_short_name_in_a_folder_of_more_names_than_the_review_compares_is_refused_unnamed(): void {
		$this->host( EquatingHost::ntfs(), [ 'PHOTOG~1.JPG' => 'Photograph.jpeg' ] );
		// The entry, "." and ".." and 2046 photos: 2049 names that no key compares with the
		// snapshot's, one more than the review compares by their identity.
		for ( $number = 0; $number < 2046; ++$number ) {
			touch( $this->live . '/photo-' . $number . '.jpg' );
		}
		file_put_contents( $this->live . '/Photograph.jpeg', 'live' );
		file_put_contents( $this->staged . '/PHOTOG~1.JPG', 'snapshot' );
		$plan = new ApplyPlan( [ $this->live ], [] );
		self::assertSame( $this->refused( 'PHOTOG~1.JPG', null ), $plan->inspect( $this->files, $this->live . '/PHOTOG~1.JPG' ) );
		// One name fewer, and the review compares each of them.
		unlink( $this->live . '/photo-0.jpg' );
		self::assertSame( $this->refused( 'PHOTOG~1.JPG', 'Photograph.jpeg' ), $plan->inspect( $this->files, $this->live . '/PHOTOG~1.JPG' ) );
	}

	public function test_a_short_name_in_a_folder_that_a_background_review_found_wide_is_refused_unnamed_also_after_it_shrank(): void {
		$this->host( EquatingHost::ntfs(), [ 'PHOTOG~1.JPG' => 'Photograph.jpeg' ] );
		for ( $number = 0; $number < 2100; ++$number ) {
			touch( $this->live . '/photo-' . $number . '.jpg' );
		}
		file_put_contents( $this->live . '/Photograph.jpeg', 'live' );
		file_put_contents( $this->staged . '/PHOTOG~1.JPG', 'snapshot' );
		mkdir( $this->host . '/review' );
		$plan = new ApplyPlan( [ $this->live ], [] );
		$path = $this->live . '/PHOTOG~1.JPG';
		self::assertSame( $this->refused( 'PHOTOG~1.JPG', null ), $this->reviewed( $plan, $path ) );
		// The folder shrinks to fewer names than a reading compares each of. The review still
		// knows it as wide, and its reading, which has the deadline of the tick, compares only the
		// names that share the key: no comparison runs after that deadline.
		for ( $number = 0; $number < 2100; ++$number ) {
			unlink( $this->live . '/photo-' . $number . '.jpg' );
		}
		self::assertSame( $this->refused( 'PHOTOG~1.JPG', null ), $this->reviewed( $plan, $path ) );
		// A review without an index of the folder compares each of its names.
		self::assertSame( $this->refused( 'PHOTOG~1.JPG', 'Photograph.jpeg' ), $plan->inspect( $this->files, $path ) );
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function normalizers(): array {
		return [
			'with intl'    => [ true ],
			'without intl' => [ false ],
		];
	}

	#[DataProvider( 'normalizers' )]
	public function test_apfs_takes_a_decomposed_name_for_the_composed_one_which_is_named_before_a_hard_link( bool $normalizer ): void {
		$this->host( EquatingHost::apfs() );
		file_put_contents( $this->live . "/Caf\u{e9}.jpg", 'live' );
		// Hard links of the entry under an unrelated name and under one that only lacks the
		// accent, which no file system takes for the name asked; tmpfs lists both first.
		link( $this->live . "/Caf\u{e9}.jpg", $this->live . '/copy.jpg' );
		link( $this->live . "/Caf\u{e9}.jpg", $this->live . '/caf.jpg' );
		file_put_contents( $this->staged . "/cafe\u{301}.jpg", 'snapshot' );
		$plan = new ApplyPlan( [ $this->live ], [], normalizer: $normalizer );
		self::assertSame( $this->refused( "cafe\u{301}.jpg", "Caf\u{e9}.jpg" ), $plan->inspect( $this->files, $this->live . "/cafe\u{301}.jpg" ) );
	}

	public function test_a_link_that_the_folder_holds_under_another_spelling_is_refused_and_named(): void {
		$this->host( EquatingHost::casefold() );
		symlink( $this->live . '/missing', $this->live . '/strasse.png' );
		file_put_contents( $this->staged . '/straße.png', 'snapshot' );
		$plan = new ApplyPlan( [ $this->live ], [] );
		self::assertSame( $this->refused( 'straße.png', 'strasse.png' ), $plan->inspect( $this->files, $this->live . '/straße.png' ) );
		self::assertTrue( is_link( $this->live . '/strasse.png' ) );
	}

	public function test_a_folder_that_the_review_lists_once_answers_each_name_it_lacks_as_the_file_system_does(): void {
		$this->host( EquatingHost::casefold() );
		file_put_contents( $this->live . '/strasse.jpg', 'live' );
		file_put_contents( $this->live . "/caf\u{e9}.jpg", 'live' );
		file_put_contents( $this->live . '/kept.jpg', 'live' );
		file_put_contents( $this->live . '/also.jpg', 'live' );
		foreach ( [ 'straße.jpg', "cafe\u{301}.jpg", 'kept.jpg', 'also.jpg', 'new.jpg' ] as $name ) {
			file_put_contents( $this->staged . '/' . $name, 'snapshot' );
		}
		// A folder whose last change lies a second back keeps its listing for the walk.
		clearstatcache();
		while ( time() <= filectime( $this->live ) ) {
			usleep( 10000 );
		}
		$rows = [];
		foreach ( ( new ApplyPlan( [ $this->live ], [] ) )->actions( $this->files ) as $row ) {
			$rows[ $row['path'] ] = $row;
		}
		self::assertSame( $this->refused( 'straße.jpg', 'strasse.jpg' ), $rows[ $this->live . '/straße.jpg' ] );
		self::assertSame( $this->refused( "cafe\u{301}.jpg", "caf\u{e9}.jpg" ), $rows[ $this->live . "/cafe\u{301}.jpg" ] );
		self::assertSame( [ 'replace', 'existing_file' ], [ $rows[ $this->live . '/kept.jpg' ]['action'], $rows[ $this->live . '/kept.jpg' ]['reason'] ] );
		self::assertSame( [ 'replace', 'existing_file' ], [ $rows[ $this->live . '/also.jpg' ]['action'], $rows[ $this->live . '/also.jpg' ]['reason'] ] );
		self::assertSame( [ 'create', 'missing_destination' ], [ $rows[ $this->live . '/new.jpg' ]['action'], $rows[ $this->live . '/new.jpg' ]['reason'] ] );
		// One reading answers every name of the walk, whether the folder lists it or not, and
		// each refusal reads the folder once more for the spelling that it names.
		self::assertSame( 3, EquatingHost::$readings[ $this->live ] ?? 0 );
	}

	public function test_an_entry_that_went_before_the_review_named_it_is_refused_unnamed(): void {
		$this->host( EquatingHost::casefold() );
		file_put_contents( $this->live . '/strasse.jpg', 'live' );
		file_put_contents( $this->staged . '/straße.jpg', 'snapshot' );
		// The file system found an entry under the name, which is gone when the review looks
		// for its spelling.
		EquatingHost::$gone[ $this->live . '/straße.jpg' ] = true;
		$plan = new ApplyPlan( [ $this->live ], [] );
		self::assertSame( $this->refused( 'straße.jpg', null ), $plan->inspect( $this->files, $this->live . '/straße.jpg' ) );
	}

	public function test_an_entry_that_went_while_the_review_compared_the_others_is_passed_over(): void {
		$this->host( EquatingHost::ntfs(), [ 'PHOTOG~1.JPG' => 'Photograph.jpeg' ] );
		file_put_contents( $this->live . '/Photograph.jpeg', 'live' );
		file_put_contents( $this->live . '/Other.jpeg', 'live' );
		file_put_contents( $this->staged . '/PHOTOG~1.JPG', 'snapshot' );
		// Listed, and gone when the review compares its identity; tmpfs lists it first.
		EquatingHost::$gone[ $this->live . '/Other.jpeg' ] = true;
		$plan = new ApplyPlan( [ $this->live ], [] );
		self::assertSame( $this->refused( 'PHOTOG~1.JPG', 'Photograph.jpeg' ), $plan->inspect( $this->files, $this->live . '/PHOTOG~1.JPG' ) );
	}

	public function test_a_live_folder_that_went_while_a_background_review_walked_is_refused(): void {
		$this->host( EquatingHost::casefold() );
		mkdir( $this->live . '/album' );
		file_put_contents( $this->live . '/album/photo.jpg', 'live' );
		mkdir( $this->staged . '/album' );
		file_put_contents( $this->staged . '/album/photo.jpg', 'snapshot' );
		mkdir( $this->host . '/review' );
		// The folder is there when the review finds it in the live folder, and gone when the
		// review reads what it is before it reads its names.
		EquatingHost::$gone[ $this->live . '/album' ] = true;

		$review   = new DirectorySpellings( $this->host . '/review', microtime( true ) + 10 );
		$decision = ( new ApplyPlan( [ $this->live ], [] ) )->inspect( $this->files, $this->live . '/album/photo.jpg', $review );
		self::assertSame( [ 'refuse', 'ambiguous_destination' ], [ $decision['action'], $decision['reason'] ] );
	}

	public function test_a_tick_at_its_deadline_reads_a_wide_folder_for_no_spelling(): void {
		// The worker's clock of this process, loaded before any class of the review asks it. A
		// loop that a mutant makes endless ends here after 10 s of CPU time, which Infection's
		// timeout does not end in a process of the test's own.
		require_once dirname( __DIR__, 2 ) . '/Fixtures/restore-file-host.php';
		set_time_limit( 10 );
		$this->host( EquatingHost::casefold() );
		mkdir( $this->live . '/album' );
		mkdir( $this->staged . '/album' );
		for ( $number = 0; $number < 2100; ++$number ) {
			touch( $this->live . '/album/photo-' . $number . '.jpg' );
		}
		file_put_contents( $this->live . '/album/strasse.jpg', 'live' );
		file_put_contents( $this->staged . '/album/straße.jpg', 'snapshot' );
		mkdir( $this->host . '/review' );
		$plan = new ApplyPlan( [ $this->live ], [] );
		$path = $this->live . '/album/straße.jpg';
		self::assertSame( $this->refused( 'album/straße.jpg', 'album/strasse.jpg' ), $this->reviewed( $plan, $path ) );
		// A tick whose clock shows its deadline has no time left: it refuses the name from the
		// index that it holds and reads the folder for no spelling.
		$deadline = microtime( true ) + 60.0;

		$GLOBALS['backups_for_restic_file_host']['microtime'] = $deadline;
		self::assertSame( $this->refused( 'album/straße.jpg', null ), $plan->inspect( $this->files, $path, new DirectorySpellings( $this->host . '/review', $deadline ) ) );
	}
}
