<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\SiteLayout;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The command line's listing (`wp backups-for-restic apply-plan`) is the whole of its preview:
 * it compares the new entries of each staged folder with one another as it lists them, and
 * refuses the later of two that a file system may take for one, naming the earlier, as a
 * background review does. A synchronous preview's manifest compares them itself, so its walk
 * does not. The folder lists its names in an order of the file system's, which the tests read
 * from the listing.
 */
final class PlannerStreamingTest extends TestCase {

	private string $root;
	private string $live;
	private string $files;
	private string $staged;

	protected function setUp(): void {
		$this->root   = TempDir::create( 'planner-streaming' );
		$this->live   = $this->root . '/live';
		$this->files  = $this->root . '/stage';
		$this->staged = $this->files . $this->live;
		mkdir( $this->live, 0700 );
		mkdir( $this->staged, 0700, true );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/**
	 * The rows of a walk below a snapshot folder, by their path below it, in the walk's order.
	 *
	 * @param iterable<array{path: string, destination: string|null, action: string, reason: string, spelling?: string}> $rows Walk.
	 * @param string                                                                                                    $below Snapshot folder.
	 * @return array<string, list<string|null>> Action, reason and the spelling that a refusal names.
	 */
	private static function below( iterable $rows, string $below ): array {
		$found = [];
		foreach ( $rows as $row ) {
			if ( str_starts_with( $row['path'], $below . '/' ) ) {
				$found[ substr( $row['path'], strlen( $below ) + 1 ) ] = [ $row['action'], $row['reason'], $row['spelling'] ?? null ];
			}
		}
		return $found;
	}

	/**
	 * Stages new files below the live folder.
	 *
	 * @param list<string> $names Paths below the live folder.
	 */
	private function stage( array $names ): void {
		foreach ( $names as $name ) {
			file_put_contents( $this->staged . '/' . $name, 'staged' );
		}
	}

	public function test_the_listing_refuses_the_later_of_new_files_that_a_file_system_may_take_for_one_and_names_the_earlier(): void {
		// Names that differ in their simple case folding, which the review compares the names of
		// one folder by, and share the key strasse.txt, with or without intl.
		$names = [ 'straße.txt', 'strasse.txt', "\u{FB06}rasse.txt" ];
		$this->stage( [ ...$names, 'other.txt', 'kept.txt' ] );
		file_put_contents( $this->live . '/kept.txt', 'live' );
		$plan = new ApplyPlan( [ $this->live ], [] );
		$rows = self::below( $plan->actions( $this->files, true ), $this->live );
		self::assertSame( [ 'create', 'missing_destination', null ], $rows['other.txt'] );
		self::assertSame( [ 'replace', 'existing_file', null ], $rows['kept.txt'] );
		$equatable = array_values( array_intersect( array_keys( $rows ), $names ) );
		self::assertCount( 3, $equatable );
		// The first of them in the listing is created; each later one names it, the one that
		// holds the key, and not the second.
		self::assertSame( [ 'create', 'missing_destination', null ], $rows[ $equatable[0] ] );
		foreach ( [ $equatable[1], $equatable[2] ] as $later ) {
			self::assertSame( [ 'refuse', 'equatable_destinations', $this->live . '/' . $equatable[0] ], $rows[ $later ], $later );
		}
		// A synchronous preview's walk leaves the comparison to its manifest, which refuses all.
		$walk = self::below( $plan->actions( $this->files ), $this->live );
		foreach ( $equatable as $name ) {
			self::assertSame( [ 'create', 'missing_destination', null ], $walk[ $name ], $name );
		}
	}

	public function test_the_listing_refuses_the_later_of_two_new_folders_that_a_file_system_may_take_for_one_and_does_not_enter_it(): void {
		foreach ( [ 'Straße', 'STRASSE' ] as $folder ) {
			mkdir( $this->staged . '/' . $folder );
			$this->stage( [ $folder . '/photo.jpg', $folder . '/' . strtolower( $folder ) . '.jpg' ] );
		}
		$rows    = self::below( ( new ApplyPlan( [ $this->live ], [] ) )->actions( $this->files, true ), $this->live );
		$folders = array_values( array_intersect( array_keys( $rows ), [ 'Straße', 'STRASSE' ] ) );
		self::assertCount( 2, $folders );
		[ $earlier, $later ] = $folders;
		$photo               = $earlier . '/photo.jpg';
		$own                 = $earlier . '/' . strtolower( $earlier ) . '.jpg';
		self::assertSame( [ 'mkdir', 'missing_destination', null ], $rows[ $earlier ] );
		self::assertSame( [ 'create', 'missing_destination', null ], $rows[ $photo ] );
		self::assertSame( [ 'create', 'missing_destination', null ], $rows[ $own ] );
		self::assertSame( [ 'refuse', 'equatable_destinations', $this->live . '/' . $earlier ], $rows[ $later ] );
		// Nothing below the refused folder is listed: an entry there has the key of the earlier
		// folder's entry, and no apply would create it.
		self::assertEqualsCanonicalizing( [ $earlier, $photo, $own, $later ], array_keys( $rows ) );
	}

	public function test_two_new_names_that_the_key_keeps_apart_are_both_created(): void {
		mkdir( $this->staged . '/one' );
		mkdir( $this->staged . '/two' );
		// An accent, other letters, and one name in two folders.
		$this->stage( [ 'café.txt', 'cafe.txt', 'cofe.txt', 'one/a.txt', 'two/A.txt' ] );
		self::assertSame(
			[
				'cafe.txt'  => [ 'create', 'missing_destination', null ],
				'café.txt'  => [ 'create', 'missing_destination', null ],
				'cofe.txt'  => [ 'create', 'missing_destination', null ],
				'one'       => [ 'mkdir', 'missing_destination', null ],
				'one/a.txt' => [ 'create', 'missing_destination', null ],
				'two'       => [ 'mkdir', 'missing_destination', null ],
				'two/A.txt' => [ 'create', 'missing_destination', null ],
			],
			self::sorted( self::below( ( new ApplyPlan( [ $this->live ], [] ) )->actions( $this->files, true ), $this->live ) )
		);
	}

	public function test_the_refusal_names_the_live_path_of_the_earlier_entry_where_the_snapshot_had_another_folder(): void {
		$snapshot  = str_repeat( 'd', 64 );
		$job       = new Job( '20270115T030000Z-abcdef', JobType::Restore, 'manual', 1800000000 );
		$job->data = [
			'fresh_install' => true,
			'snapshot'      => $snapshot,
			'site_layout'   => SiteLayout::bind(
				$snapshot,
				[
					'database' => true,
					'content'  => '/old/content',
					'uploads'  => '/old/content/uploads',
				],
				'/old/private/spool/manifest.json'
			),
		];
		mkdir( $this->live . '/uploads' );
		$layout = SiteLayout::from_job( $job, $this->live, $this->live . '/uploads' );
		self::assertNotNull( $layout );
		mkdir( $this->files . '/old/content/uploads', 0700, true );
		foreach ( [ 'straße.jpg', 'STRASSE.jpg' ] as $name ) {
			file_put_contents( $this->files . '/old/content/uploads/' . $name, 'staged' );
		}
		$rows      = self::below( ( new ApplyPlan( [ $this->live ], [], [], false, $layout ) )->actions( $this->files, true ), '/old/content/uploads' );
		$equatable = array_keys( $rows );
		self::assertCount( 2, $equatable );
		self::assertSame( [ 'create', 'missing_destination', null ], $rows[ $equatable[0] ] );
		self::assertSame( [ 'refuse', 'equatable_destinations', $this->live . '/uploads/' . $equatable[0] ], $rows[ $equatable[1] ] );
	}

	public function test_the_listing_holds_the_new_names_of_a_folder_and_those_above_it_up_to_16384_and_refuses_a_further_one(): void {
		// Three new folders, each with one entry, and below them as many new files as a folder's
		// index of names holds with its own entries, the dot entries, at most.
		$deepest = $this->staged . '/W/X/Y';
		mkdir( $deepest, 0700, true );
		for ( $index = 0; $index < 16382; ++$index ) {
			touch( sprintf( '%s/%05d.txt', $deepest, $index ) );
		}
		$refused = [];
		$created = 0;
		foreach ( ( new ApplyPlan( [ $this->live ], [] ) )->actions( $this->files, true ) as $row ) {
			if ( 'refuse' === $row['action'] ) {
				$refused[] = $row['reason'];
			} elseif ( in_array( $row['action'], [ 'create', 'mkdir' ], true ) ) {
				++$created;
			}
		}
		// W, X, Y and the first 16381 files make 16384 names at once; the last file is one more.
		self::assertSame( [ 'uncompared_destination' ], $refused );
		self::assertSame( 3 + 16381, $created );
	}

	/**
	 * Rows by their path, in byte order.
	 *
	 * @param array<string, list<string|null>> $rows Rows.
	 * @return array<string, list<string|null>> The same rows.
	 */
	private static function sorted( array $rows ): array {
		ksort( $rows, SORT_STRING );
		return $rows;
	}
}
