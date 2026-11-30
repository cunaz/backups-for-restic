<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\DirectorySpellings;
use BackupsForRestic\Restore\SiteLayout;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * What the planner admits, refuses or skips for one staged entry, and why: the live roots that
 * hold a destination, a destination that the fresh-site layout cannot map, the type of a staged
 * source, a live file where the destination needs a folder, a folder whose names cannot be read,
 * names that have a second spelling, and the first name of a protected location.
 */
final class PlannerAdmissionTest extends TestCase {

	private string $root;
	private string $live;
	private string $files;
	private string $staged;

	protected function setUp(): void {
		$this->root   = TempDir::create( 'planner-admission' );
		$this->live   = $this->root . '/live';
		$this->files  = $this->root . '/stage';
		$this->staged = $this->files . $this->live;
		mkdir( $this->live, 0700 );
		mkdir( $this->staged, 0700, true );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	public function test_the_first_live_root_that_holds_a_destination_checks_every_folder_below_it(): void {
		// As Container::apply_plan() lists them: ABSPATH first, then the content and uploads
		// directories, which usually lie inside it.
		mkdir( $this->live . '/content/uploads', 0700, true );
		mkdir( $this->staged . '/content/uploads', 0700, true );
		$plan = new ApplyPlan( [ $this->live, $this->live . '/content', $this->live . '/content/uploads' ], [] );
		self::assertSame( 'live_root', $plan->inspect( $this->files, $this->live )['reason'] );
		// The inner roots are folders of the outer one, which the review keeps as they are.
		foreach ( [ '/content', '/content/uploads' ] as $suffix ) {
			self::assertSame( [ 'keep', 'existing_directory' ], self::verdict( $plan->inspect( $this->files, $this->live . $suffix ) ), $suffix );
		}
		file_put_contents( $this->staged . '/content/uploads/photo.jpg', 'staged' );
		self::assertSame( [ 'create', 'missing_destination' ], self::verdict( $plan->inspect( $this->files, $this->live . '/content/uploads/photo.jpg' ) ) );
		// Another spelling of the content folder's name in the outer root refuses every entry
		// below it, although neither inner root holds another spelling of anything.
		mkdir( $this->live . '/CONTENT' );
		self::assertSame( [ 'refuse', 'ambiguous_destination' ], self::verdict( $plan->inspect( $this->files, $this->live . '/content/uploads/photo.jpg' ) ) );
		self::assertSame( [ 'refuse', 'ambiguous_destination' ], self::verdict( $plan->inspect( $this->files, $this->live . '/content/uploads' ) ) );
	}

	public function test_a_snapshot_path_that_the_layout_cannot_map_uniquely_is_refused_without_a_destination(): void {
		$layout = self::layout( '/old/content', '/media/files', $this->live, $this->live . '/uploads' );
		$plan   = new ApplyPlan( [ $this->live ], [], [], false, $layout );
		mkdir( $this->files . '/old/content/uploads/2026', 0700, true );
		file_put_contents( $this->files . '/old/content/uploads/2026/photo.jpg', 'staged' );
		file_put_contents( $this->files . '/old/content/theme.css', 'staged' );
		// The snapshot's content tree has a folder named like the receiving uploads tree, whose
		// files come from the snapshot's uploads: two snapshot paths would claim each live file.
		foreach ( [ '/old/content/uploads', '/old/content/uploads/2026/photo.jpg' ] as $path ) {
			self::assertSame(
				[
					'path'        => $path,
					'destination' => null,
					'action'      => 'refuse',
					'reason'      => 'ambiguous_destination',
				],
				$plan->inspect( $this->files, $path )
			);
		}
		// A preview lists the folder so, never enters it, and goes on with the other entries.
		$rows = array_column( iterator_to_array( $plan->actions( $this->files ) ), null, 'path' );
		self::assertSame( [ 'refuse', 'ambiguous_destination' ], self::verdict( $rows['/old/content/uploads'] ) );
		self::assertArrayNotHasKey( '/old/content/uploads/2026', $rows );
		self::assertSame( [ 'create', 'missing_destination' ], self::verdict( $rows['/old/content/theme.css'] ) );
		self::assertSame( $this->live . '/theme.css', $rows['/old/content/theme.css']['destination'] );
	}

	public function test_a_staged_regular_file_is_admitted_whatever_its_permission_bits(): void {
		$plan = new ApplyPlan( [ $this->live ], [] );
		// Scripts and tools of a site keep their execute bits, for others as well.
		foreach ( [ 0600, 0644, 0700, 0701, 0755, 0777 ] as $mode ) {
			$name = sprintf( 'tool-%o', $mode );
			file_put_contents( $this->staged . '/' . $name, 'staged' );
			chmod( $this->staged . '/' . $name, $mode );
			clearstatcache( true );
			self::assertSame( $mode, fileperms( $this->staged . '/' . $name ) & 0777 );
			self::assertSame( [ 'create', 'missing_destination' ], self::verdict( $plan->inspect( $this->files, $this->live . '/' . $name ) ), $name );
		}
	}

	public function test_a_staged_pipe_is_refused_as_an_unsafe_source(): void {
		if ( ! function_exists( 'posix_mkfifo' ) ) {
			self::markTestSkipped( 'The POSIX extension is not loaded.' );
		}
		$plan = new ApplyPlan( [ $this->live ], [] );
		self::assertTrue( posix_mkfifo( $this->staged . '/queue', 0600 ) );
		try {
			// The apply would read the pipe as the file's content and wait for a writer.
			self::assertSame( [ 'refuse', 'unsafe_source' ], self::verdict( $plan->inspect( $this->files, $this->live . '/queue' ) ) );
			$rows = array_column( iterator_to_array( $plan->actions( $this->files ) ), null, 'path' );
			self::assertSame( [ 'refuse', 'unsafe_source' ], self::verdict( $rows[ $this->live . '/queue' ] ) );
			// With a live file of that name it is the same.
			file_put_contents( $this->live . '/queue', 'live' );
			self::assertSame( [ 'refuse', 'unsafe_source' ], self::verdict( $plan->inspect( $this->files, $this->live . '/queue' ) ) );
		} finally {
			// TempDir removes files, links and folders, not pipes.
			unlink( $this->staged . '/queue' );
		}
	}

	public function test_a_live_file_where_the_destination_needs_a_folder_refuses_the_entries_below_it(): void {
		$plan = new ApplyPlan( [ $this->live ], [] );
		mkdir( $this->staged . '/plugins/tool', 0700, true );
		file_put_contents( $this->staged . '/plugins/tool/main.php', 'staged' );
		file_put_contents( $this->live . '/plugins', 'a file where the snapshot has a folder' );
		mkdir( $this->root . '/review' );
		$review = new DirectorySpellings( $this->root . '/review', microtime( true ) + 60 );
		foreach ( [ '/plugins/tool', '/plugins/tool/main.php' ] as $suffix ) {
			// The writer's recheck and a background review alike.
			self::assertSame( [ 'refuse', 'unsafe_destination_parent' ], self::verdict( $plan->inspect( $this->files, $this->live . $suffix ) ), $suffix );
			self::assertSame( [ 'refuse', 'unsafe_destination_parent' ], self::verdict( $plan->inspect( $this->files, $this->live . $suffix, $review ) ), $suffix );
		}
		// The file itself is in the way of the staged folder.
		self::assertSame( [ 'refuse', 'type_conflict' ], self::verdict( $plan->inspect( $this->files, $this->live . '/plugins' ) ) );
	}

	public function test_a_live_folder_whose_names_cannot_be_read_refuses_the_entries_in_it(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Root reads every folder.' );
		}
		$plan = new ApplyPlan( [ $this->live ], [] );
		mkdir( $this->live . '/locked' );
		mkdir( $this->staged . '/locked' );
		file_put_contents( $this->staged . '/locked/file', 'staged' );
		// Writable and searchable, not readable: another spelling of the name may be there.
		chmod( $this->live . '/locked', 0300 );
		try {
			clearstatcache( true );
			self::assertFalse( is_readable( $this->live . '/locked' ) );
			$rows = array_column( iterator_to_array( $plan->actions( $this->files ) ), null, 'path' );
			self::assertSame( [ 'keep', 'existing_directory' ], self::verdict( $rows[ $this->live . '/locked' ] ) );
			self::assertSame( [ 'refuse', 'ambiguous_destination' ], self::verdict( $rows[ $this->live . '/locked/file' ] ) );
			mkdir( $this->root . '/review' );
			$review = new DirectorySpellings( $this->root . '/review', microtime( true ) + 60 );
			self::assertSame( [ 'refuse', 'ambiguous_destination' ], self::verdict( $plan->inspect( $this->files, $this->live . '/locked/file', $review ) ) );
		} finally {
			chmod( $this->live . '/locked', 0700 );
		}
	}

	public function test_a_preview_refuses_every_staged_name_that_has_another_spelling_beside_it(): void {
		$plan = new ApplyPlan( [ $this->live ], [] );
		// Whichever of them the preview reads first, it answers the others from that reading.
		foreach ( [ 'readme', 'README', 'notes', 'NOTES', 'changelog' ] as $name ) {
			file_put_contents( $this->staged . '/' . $name, 'staged' );
		}
		$rows = array_column( iterator_to_array( $plan->actions( $this->files ) ), null, 'path' );
		foreach ( [ 'readme', 'README', 'notes', 'NOTES' ] as $name ) {
			self::assertSame( [ 'refuse', 'ambiguous_source' ], self::verdict( $rows[ $this->live . '/' . $name ] ), $name );
		}
		self::assertSame( [ 'create', 'missing_destination' ], self::verdict( $rows[ $this->live . '/changelog' ] ) );
	}

	public function test_a_protected_location_covers_only_paths_that_begin_with_its_own_first_name(): void {
		$plan = new ApplyPlan( [ $this->live ], [ $this->live . '/private' ], [ $this->live . '/wp-config.php' ], false, null, [ $this->live . '/wp-settings.php' ] );
		self::assertSame( [ 'skip', 'protected' ], self::verdict( $plan->inspect( $this->files, $this->live . '/wp-config.php' ) ) );
		self::assertSame( [ 'skip', 'offline_restore_required' ], self::verdict( $plan->inspect( $this->files, $this->live . '/wp-settings.php' ) ) );
		// The same names below a first folder that differs in its first letter only.
		$first     = explode( '/', $this->live )[1];
		$neighbour = '/' . ( 'x' === strtolower( $first[0] ) ? 'y' : 'x' ) . substr( $this->live, 2 );
		self::assertNotSame( strtolower( $first ), strtolower( explode( '/', $neighbour )[1] ) );
		foreach ( [ '/wp-config.php', '/wp-settings.php', '/private/key' ] as $suffix ) {
			self::assertSame( [ 'skip', 'outside_roots' ], self::verdict( $plan->inspect( $this->files, $neighbour . $suffix ) ), $suffix );
		}
	}

	/**
	 * The action and reason of a decision.
	 *
	 * @param array{path: string, destination: string|null, action: string, reason: string} $decision Decision.
	 * @return list<string> Action and reason.
	 */
	private static function verdict( array $decision ): array {
		return [ $decision['action'], $decision['reason'] ];
	}

	/**
	 * A fresh-site layout of a verified snapshot whose private directory was /old/private.
	 */
	private static function layout( string $content, string $uploads, string $to_content, string $to_uploads ): SiteLayout {
		$snapshot  = str_repeat( 'd', 64 );
		$job       = new Job( '20270115T030000Z-abcdef', JobType::Restore, 'manual', 1800000000 );
		$job->data = [
			'fresh_install' => true,
			'snapshot'      => $snapshot,
			'site_layout'   => SiteLayout::bind(
				$snapshot,
				[
					'database' => true,
					'content'  => $content,
					'uploads'  => $uploads,
				],
				'/old/private/spool/manifest.json'
			),
		];
		$layout    = SiteLayout::from_job( $job, $to_content, $to_uploads );
		self::assertNotNull( $layout );
		return $layout;
	}
}
