<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\DirectorySpellings;
use BackupsForRestic\Restore\FileWorkPending;
use BackupsForRestic\Restore\LiveSpellings;
use BackupsForRestic\Restore\SiteLayout;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * How the planner reads the names of a folder to find another spelling of a name: where an
 * inline preview defers to a background review (more than 2,048 entries) and a review needs its
 * index on disk (the same), what one preview and one review keep of their readings and for how
 * long, and that the writer's rechecks read through an index of their own. A folder's entries
 * include the two dot entries that readdir() lists; the tests count them on this file system.
 */
final class PlannerSpellingIndexTest extends TestCase {

	private string $root;
	private string $live;
	private string $files;
	private string $staged;

	protected function setUp(): void {
		$this->root   = TempDir::create( 'planner-spellings' );
		$this->live   = $this->root . '/live';
		$this->files  = $this->root . '/stage';
		$this->staged = $this->files . $this->live;
		mkdir( $this->live, 0700 );
		mkdir( $this->staged, 0700, true );
		mkdir( $this->root . '/review' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	public function test_an_inline_preview_reads_a_folder_of_up_to_2048_entries_and_defers_a_wider_one(): void {
		$album = $this->album( 2048 );
		$plan  = new ApplyPlan( [ $this->live ], [] );
		self::assertSame( 'create', $this->rows( $plan->actions( $this->files, false, true ) )[ $album . '/photo' ]['action'] );
		touch( $album . '/one-more' );
		try {
			iterator_to_array( $plan->actions( $this->files, false, true ) );
			self::fail( 'An inline preview read a folder of 2,049 entries.' );
		} catch ( InvalidArgument $deferred ) {
			self::assertSame( 'file_plan_large', $deferred->context()['code'] ?? null );
		}
		// Every other preview reads it: the one that WP-CLI streams compares contents as well.
		self::assertSame( 'create', $this->rows( $plan->actions( $this->files ) )[ $album . '/photo' ]['action'] );
		self::assertSame( 'create', $this->rows( $plan->actions( $this->files, true ) )[ $album . '/photo' ]['action'] );
	}

	public function test_a_review_decides_a_folder_of_up_to_2048_entries_in_memory_and_needs_its_index_on_disk_for_a_wider_one(): void {
		$album = $this->album( 2048 );
		$plan  = new ApplyPlan( [ $this->live ], [] );
		// A tick whose time is up still decides what it can decide in memory.
		$spent = new DirectorySpellings( $this->root . '/review', 0.0 );
		self::assertSame( 'missing_destination', $plan->inspect( $this->files, $album . '/photo', $spent )['reason'] );
		self::assertFalse( $spent->known( $album ) );
		touch( $album . '/one-more' );
		try {
			$plan->inspect( $this->files, $album . '/photo', $spent );
			self::fail( 'A review decided a folder of 2,049 entries without its index.' );
		} catch ( FileWorkPending ) {
			self::assertTrue( $spent->known( $album ) );
		}
	}

	public function test_a_writers_recheck_leaves_the_read_only_checks_of_its_plan_to_their_own_readings(): void {
		$album = $this->album( 2050 );
		$plan  = new ApplyPlan( [ $this->live ], [] );
		// The writer's rechecks of a request read folders through an index of their own.
		self::assertSame( 'missing_destination', $plan->inspect( $this->files, $album . '/photo' )['reason'] );
		// A preview with the same plan still defers the wide folder to a background review ...
		try {
			iterator_to_array( $plan->actions( $this->files, false, true ) );
			self::fail( 'An inline preview read a wide folder through the index of the writer.' );
		} catch ( InvalidArgument $deferred ) {
			self::assertSame( 'file_plan_large', $deferred->context()['code'] ?? null );
		}
		// ... and a review still needs its own index on disk for it.
		try {
			$plan->inspect( $this->files, $album . '/photo', new DirectorySpellings( $this->root . '/review', 0.0 ) );
			self::fail( 'A review read a wide folder through the index of the writer.' );
		} catch ( FileWorkPending ) {
			self::assertSame( 'missing_destination', $plan->inspect( $this->files, $album . '/photo' )['reason'] );
		}
	}

	public function test_a_preview_reads_a_live_folder_of_up_to_16384_entries_once_and_a_wider_one_for_each_entry(): void {
		$wide = $this->live . '/wide';
		mkdir( $wide );
		mkdir( $this->staged . '/wide' );
		foreach ( [ 'a.css', 'b.css' ] as $name ) {
			touch( $this->staged . '/wide/' . $name );
		}
		$plan = new ApplyPlan( [ $this->live ], [] );
		foreach ( [
			$this->dots() => [ 'create', 'missing_destination' ],
			16384         => [ 'create', 'missing_destination' ],
			16385         => [ 'refuse', 'ambiguous_destination' ],
		] as $entries => $later ) {
			self::top_up( $wide, $entries );
			$inside = [];
			foreach ( $plan->actions( $this->files ) as $row ) {
				if ( dirname( $row['path'] ) === $wide ) {
					$inside[] = [ $row['action'], $row['reason'] ];
					if ( 1 === count( $inside ) ) {
						// Another program adds a second spelling of both names once the preview
						// has read the folder for the first of them.
						touch( $wide . '/A.css' );
						touch( $wide . '/B.css' );
					}
				}
			}
			// A preview of a folder up to that size answers each entry from its one reading of
			// the folder; it reads a wider one again, as it keeps none of its names.
			self::assertSame( [ [ 'create', 'missing_destination' ], $later ], $inside, (string) $entries );
			// The writer's recheck before each change reads the folder as it is.
			foreach ( [ 'a.css', 'b.css' ] as $name ) {
				self::assertSame( 'ambiguous_destination', $plan->inspect( $this->files, $wide . '/' . $name )['reason'], $name );
			}
			unlink( $wide . '/A.css' );
			unlink( $wide . '/B.css' );
		}
	}

	public function test_a_review_keeps_the_names_of_at_most_32_folders_and_32768_names_while_the_folders_stay_as_they_were(): void {
		$dots = $this->dots();
		// A fresh site, so that the staged chain is the same on every machine: the staging root,
		// /old, /old/content and one folder below it for each entry.
		$plan = new ApplyPlan( [ $this->live ], [], [], false, self::layout( $this->live ) );
		$full = 2048;
		$big  = 9;
		for ( $i = 1; $i <= $big; ++$i ) {
			mkdir( $this->files . '/old/content/F' . $i, 0700, true );
			mkdir( $this->live . '/F' . $i );
		}
		for ( $j = 1; $j <= 20; ++$j ) {
			mkdir( $this->files . '/old/content/S' . $j );
			touch( $this->files . '/old/content/S' . $j . '/entry' );
			mkdir( $this->live . '/S' . $j );
			touch( $this->live . '/S' . $j . '/ls' . $j . '-0' );
		}
		// Every entry shares four folders: the staging root, /old, /old/content and the live root.
		$shared = 0;
		foreach ( [ $this->files, $this->files . '/old', $this->files . '/old/content', $this->live ] as $folder ) {
			$shared += count( (array) scandir( $folder ) );
		}
		// The eighth live folder brings the names that the review keeps to exactly 32,768.
		$last = 32768 - $shared - 8 * $full - 7 * $full;
		self::assertGreaterThan( $dots, $last );
		for ( $i = 1; $i <= $big; ++$i ) {
			touch( $this->files . '/old/content/F' . $i . '/entry' );
			self::fill( $this->files . '/old/content/F' . $i, 's' . $i, $full - $dots - 1 );
			self::fill( $this->live . '/F' . $i, 'l' . $i, ( 8 === $i ? $last : $full ) - $dots );
		}
		// A review keeps a reading only once the second of the folder's last change is over.
		$built = microtime( true );
		while ( microtime( true ) < floor( $built ) + 1 + LiveSpellings::CLOCK_MARGIN ) {
			usleep( 10000 );
		}
		$review = new DirectorySpellings( $this->root . '/review', microtime( true ) + 600 );
		$kept   = new \ReflectionProperty( ApplyPlan::class, 'review_names' );
		for ( $i = 1; $i <= 8; ++$i ) {
			self::assertSame( 'missing_destination', $plan->inspect( $this->files, '/old/content/F' . $i . '/entry', $review )['reason'] );
		}
		// Exactly 32,768 names: every folder that the review read is kept.
		$readings = (array) $kept->getValue( $plan );
		self::assertSame( 32768, self::names( $readings ) );
		self::assertCount( 4 + 2 * 8, $readings );
		// One more entry: the review lets the oldest readings go until the rest fits again, and
		// keeps those of the latest entries.
		self::assertSame( 'missing_destination', $plan->inspect( $this->files, '/old/content/F9/entry', $review )['reason'] );
		$readings = (array) $kept->getValue( $plan );
		self::assertLessThanOrEqual( 32768, self::names( $readings ) );
		for ( $i = 3; $i <= $big; ++$i ) {
			self::assertTrue( self::holds( $readings, 's' . $i . '-0' ), 'staged F' . $i );
			self::assertTrue( self::holds( $readings, 'l' . $i . '-0' ), 'live F' . $i );
		}
		// Small folders after them: at most 32 readings, the latest among them.
		for ( $j = 1; $j <= 20; ++$j ) {
			self::assertSame( 'missing_destination', $plan->inspect( $this->files, '/old/content/S' . $j . '/entry', $review )['reason'] );
			$readings = (array) $kept->getValue( $plan );
			self::assertLessThanOrEqual( 32, count( $readings ), 'S' . $j );
			self::assertLessThanOrEqual( 32768, self::names( $readings ), 'S' . $j );
			self::assertTrue( self::holds( $readings, 'ls' . $j . '-0' ), 'live S' . $j );
		}
		// A folder that changed after the review read it is read again, also once the second of
		// that change is over.
		touch( $this->live . '/S20/ENTRY' );
		clearstatcache( true );
		$changed = lstat( $this->live . '/S20' )['ctime'];
		while ( time() <= $changed ) {
			usleep( 10000 );
		}
		self::assertSame( 'ambiguous_destination', $plan->inspect( $this->files, '/old/content/S20/entry', $review )['reason'] );
	}

	public function test_an_undo_review_keeps_the_entries_of_a_folder_that_kept_changing_also_once_it_holds_few_names(): void {
		$wide = $this->live . '/wide';
		mkdir( $wide );
		mkdir( $this->staged . '/wide' );
		touch( $this->staged . '/wide/photo' );
		self::fill( $wide, 'entry', 2050 );
		$plan = new ApplyPlan( [ $this->live ], [] );
		$path = $wide . '/photo';
		// A reading of the folder's names begins and leaves its checkpoint.
		try {
			$plan->inspect( $this->files, $path, new DirectorySpellings( $this->root . '/review', 0.0, true ) );
			self::fail( 'A reading without time completed.' );
		} catch ( FileWorkPending ) {
			$head = glob( $this->root . '/review/spell-*.head' );
			self::assertIsArray( $head );
			self::assertCount( 1, $head );
		}
		// Four readings in a row were cut short, and the folder changed again (as in
		// PlannerPolicyTest): it keeps changing. Meanwhile most of its names went.
		$body = (string) file_get_contents( $head[0] );
		$body = substr_replace( $body, str_repeat( "\0", 32 ), strlen( "BFRNAMES1\0" ), 32 );
		file_put_contents( $head[0], substr( $body, 0, -1 ) . chr( 4 ) );
		for ( $i = 0; $i < 2000; ++$i ) {
			unlink( $wide . '/entry-' . $i );
		}
		$review = new DirectorySpellings( $this->root . '/review', microtime( true ) + 10, true );
		$entry  = $plan->inspect( $this->files, $path, $review );
		self::assertSame( [ 'refuse', 'destination_changing' ], [ $entry['action'], $entry['reason'] ] );
		self::assertTrue( $review->changing( $wide ) );
	}

	public function test_a_preview_stops_at_a_staged_folder_whose_names_cannot_be_read(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Root reads every folder.' );
		}
		$plan = new ApplyPlan( [ $this->live ], [] );
		mkdir( $this->staged . '/locked' );
		touch( $this->staged . '/locked/file' );
		chmod( $this->staged . '/locked', 0300 );
		// opendir() warns of the refusal as well.
		set_error_handler( static fn ( int $severity ): bool => E_WARNING === $severity );
		try {
			iterator_to_array( $plan->actions( $this->files ) );
			self::fail( 'A preview went on without the names of a staged folder.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A staged directory could not be read.', $refused->getMessage() );
		} finally {
			restore_error_handler();
			chmod( $this->staged . '/locked', 0700 );
		}
	}

	/**
	 * A live folder album with the number of entries given and nothing named photo, and a staged
	 * photo for it.
	 */
	private function album( int $entries ): string {
		$album = $this->live . '/album';
		mkdir( $album );
		mkdir( $this->staged . '/album' );
		touch( $this->staged . '/album/photo' );
		self::top_up( $album, $entries );
		return $album;
	}

	/**
	 * The entries that readdir() lists in an empty folder on this file system.
	 */
	private function dots(): int {
		$empty = $this->root . '/empty';
		mkdir( $empty );
		$entries = scandir( $empty );
		rmdir( $empty );
		self::assertIsArray( $entries );
		return count( $entries );
	}

	/**
	 * Adds empty files until the folder has the number of entries given.
	 */
	private static function top_up( string $directory, int $entries ): void {
		$listed = scandir( $directory );
		self::assertIsArray( $listed );
		self::assertLessThanOrEqual( $entries, count( $listed ) );
		self::fill( $directory, 'filler-' . count( $listed ), $entries - count( $listed ) );
		$listed = scandir( $directory );
		self::assertIsArray( $listed );
		self::assertCount( $entries, $listed );
	}

	/**
	 * Adds empty files named prefix-0, prefix-1 and so on.
	 */
	private static function fill( string $directory, string $prefix, int $count ): void {
		for ( $i = 0; $i < $count; ++$i ) {
			touch( $directory . '/' . $prefix . '-' . $i );
		}
	}

	/**
	 * The rows of a preview by snapshot path.
	 *
	 * @param \Generator<int, array{path: string, destination: string|null, action: string, reason: string}> $preview Preview.
	 * @return array<string, array{path: string, destination: string|null, action: string, reason: string}> Rows.
	 */
	private function rows( \Generator $preview ): array {
		return array_column( iterator_to_array( $preview ), null, 'path' );
	}

	/**
	 * The names that the readings of a review hold.
	 *
	 * @param array<array-key, mixed> $readings Readings.
	 */
	private static function names( array $readings ): int {
		return array_sum( array_map( static fn ( mixed $names ): int => count( (array) $names ), $readings ) );
	}

	/**
	 * Whether a reading that holds the name is among the readings, whatever the folder's key.
	 *
	 * @param array<array-key, mixed> $readings Readings.
	 */
	private static function holds( array $readings, string $name ): bool {
		foreach ( $readings as $names ) {
			if ( is_array( $names ) && ( $names[ ApplyPlan::fold( $name ) ] ?? null ) === $name ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A fresh-site layout from a snapshot whose content was /old/content, with its uploads in it,
	 * onto a site whose content is the given folder.
	 */
	private static function layout( string $content ): SiteLayout {
		$snapshot  = str_repeat( 'e', 64 );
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
		$layout    = SiteLayout::from_job( $job, $content, $content . '/uploads' );
		self::assertNotNull( $layout );
		return $layout;
	}
}
