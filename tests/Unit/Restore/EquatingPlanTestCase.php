<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\DirectorySpellings;
use BackupsForRestic\Restore\FileWorkPending;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The review of a live folder that takes several spellings for one name as ext4 and f2fs with
 * casefold do: an entry that the folder does not list with the bytes of the snapshot's name,
 * although the file system finds one under that name, is another entry's alias. The review
 * refuses it and names the spelling that the folder holds, in a folder that it reads in memory,
 * in one whose names it indexes on disk, and in the writer's rechecks. A name that the folder
 * lists with exactly its bytes, and a name that the file system finds nowhere, are decided as
 * before. EquatingFolderPlanTest runs these tests on a real file system, EquatingHostPlanTest
 * on any with the rule in PHP (EquatingHost).
 */
abstract class EquatingPlanTestCase extends TestCase {

	protected string $live;
	protected string $root;
	private string $files;
	private string $staged;

	/**
	 * Makes the folder that takes several spellings for one name.
	 *
	 * @return string The folder.
	 */
	abstract protected function equating_folder(): string;

	/** Removes what equating_folder() made. */
	abstract protected function remove_equating_folder(): void;

	protected function setUp(): void {
		$this->live   = $this->equating_folder();
		$this->root   = TempDir::create( 'equating-plan' );
		$this->files  = $this->root . '/stage';
		$this->staged = $this->files . $this->live;
		mkdir( $this->staged, 0700, true );
		mkdir( $this->root . '/review' );
	}

	protected function tearDown(): void {
		// A test without an equating folder was skipped before it had folders.
		if ( isset( $this->root ) ) {
			$this->remove_equating_folder();
			TempDir::remove( $this->root );
		}
	}

	/**
	 * Names that ext4's casefolding takes for one, which simple case folding keeps apart.
	 *
	 * @return array<string, array{string, string}> The name the folder holds, and the snapshot's.
	 */
	public static function equated(): array {
		return [
			'sharp s'                 => [ 'strasse.jpg', 'straße.jpg' ],
			'composed and decomposed' => [ "caf\u{e9}.jpg", "cafe\u{301}.jpg" ],
			'a soft hyphen'           => [ 'photo.jpg', "pho\u{ad}to.jpg" ],
		];
	}

	#[DataProvider( 'equated' )]
	public function test_a_file_that_the_folder_holds_under_another_spelling_is_refused_and_named( string $held, string $name ): void {
		file_put_contents( $this->live . '/' . $held, 'live' );
		file_put_contents( $this->live . '/kept.jpg', 'live' );
		file_put_contents( $this->staged . '/' . $name, 'snapshot' );
		file_put_contents( $this->staged . '/kept.jpg', 'snapshot' );
		file_put_contents( $this->staged . '/new.jpg', 'snapshot' );
		$plan = new ApplyPlan( [ $this->live ], [] );
		$rows = $this->review( $plan );
		// The name that the folder lists with its bytes is replaced, a new one created, as before.
		self::assertSame( [ 'replace', 'existing_file' ], [ $rows['/kept.jpg']['action'], $rows['/kept.jpg']['reason'] ] );
		self::assertSame( [ 'create', 'missing_destination' ], [ $rows['/new.jpg']['action'], $rows['/new.jpg']['reason'] ] );
		$refused = [
			'path'        => $this->live . '/' . $name,
			'destination' => $this->live . '/' . $name,
			'action'      => 'refuse',
			'reason'      => 'equated_destination',
			'spelling'    => $this->live . '/' . $held,
		];
		self::assertSame( $refused, $rows[ '/' . $name ], 'The review planned to change the live file ' . json_encode( $held ) . ' through the name ' . json_encode( $name ) . '.' );
		// The writer's rechecks and a background review decide alike.
		self::assertSame( $refused, $plan->inspect( $this->files, $this->live . '/' . $name ) );
		self::assertSame( $refused, $this->background( $plan, $this->live . '/' . $name ) );
		// Also a background review whose tick has run out: it reads a folder that its index does
		// not hold to the end.
		self::assertSame( $refused, $plan->inspect( $this->files, $this->live . '/' . $name, new DirectorySpellings( $this->root . '/review', microtime( true ) - 1.0 ) ) );
		self::assertSame( 'live', file_get_contents( $this->live . '/' . $held ) );
	}

	public function test_a_folder_that_the_live_folder_holds_under_another_spelling_is_refused_with_every_entry_below_it(): void {
		mkdir( $this->live . '/strasse' );
		file_put_contents( $this->live . '/strasse/photo.jpg', 'live' );
		mkdir( $this->staged . '/straße' );
		file_put_contents( $this->staged . '/straße/photo.jpg', 'snapshot' );
		file_put_contents( $this->staged . '/straße/new.jpg', 'snapshot' );
		$plan = new ApplyPlan( [ $this->live ], [] );
		foreach ( [ '/straße', '/straße/photo.jpg', '/straße/new.jpg' ] as $path ) {
			self::assertSame(
				[
					'path'        => $this->live . $path,
					'destination' => $this->live . $path,
					'action'      => 'refuse',
					'reason'      => 'equated_destination',
					'spelling'    => $this->live . '/strasse',
				],
				$plan->inspect( $this->files, $this->live . $path ),
				$path
			);
		}
		// A preview lists the folder so and never enters it.
		$rows = $this->review( $plan );
		self::assertSame( 'equated_destination', $rows['/straße']['reason'] );
		self::assertArrayNotHasKey( '/straße/photo.jpg', $rows );
		self::assertSame( 'live', file_get_contents( $this->live . '/strasse/photo.jpg' ) );
	}

	public function test_a_wide_folder_is_asked_as_well_and_its_entry_is_named(): void {
		mkdir( $this->live . '/album' );
		mkdir( $this->staged . '/album' );
		for ( $number = 0; $number < 2100; ++$number ) {
			touch( $this->live . '/album/photo-' . $number . '.jpg' );
		}
		file_put_contents( $this->live . '/album/strasse.jpg', 'live' );
		file_put_contents( $this->staged . '/album/straße.jpg', 'snapshot' );
		$plan    = new ApplyPlan( [ $this->live ], [] );
		$refused = [
			'path'        => $this->live . '/album/straße.jpg',
			'destination' => $this->live . '/album/straße.jpg',
			'action'      => 'refuse',
			'reason'      => 'equated_destination',
			'spelling'    => $this->live . '/album/strasse.jpg',
		];
		// The review reads the folder's names into its index on disk, the writer into its own.
		self::assertSame( $refused, $this->background( $plan, $this->live . '/album/straße.jpg' ) );
		self::assertSame( $refused, $plan->inspect( $this->files, $this->live . '/album/straße.jpg' ) );
		// A review whose tick has run out refuses the name from the index that it holds, and
		// reads the folder for its spelling only until the tick's deadline.
		unset( $refused['spelling'] );
		self::assertSame( $refused, $plan->inspect( $this->files, $this->live . '/album/straße.jpg', new DirectorySpellings( $this->root . '/review', microtime( true ) - 1.0 ) ) );
		self::assertSame( 'live', file_get_contents( $this->live . '/album/strasse.jpg' ) );
	}

	/**
	 * The rows of an inline preview below the live root, by their path below it.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function review( ApplyPlan $plan ): array {
		$rows = [];
		foreach ( $plan->actions( $this->files ) as $row ) {
			if ( str_starts_with( $row['path'], $this->live . '/' ) ) {
				$rows[ substr( $row['path'], strlen( $this->live ) ) ] = $row;
			}
		}
		return $rows;
	}

	/**
	 * Decides an entry as a background review does, with ticks until its index of a wide folder is
	 * complete: a reading waits for the second of the folder's last change to pass.
	 *
	 * @return array<string, mixed>
	 */
	private function background( ApplyPlan $plan, string $path ): array {
		$until = microtime( true ) + 10.0;
		do {
			try {
				return $plan->inspect( $this->files, $path, new DirectorySpellings( $this->root . '/review', microtime( true ) + 2.0 ) );
			} catch ( FileWorkPending ) {
				usleep( 50000 );
			}
		} while ( microtime( true ) < $until );
		self::fail( 'The review did not decide ' . $path . ' within 10 seconds.' );
	}
}
