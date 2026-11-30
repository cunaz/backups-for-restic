<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The planner reads the staging and the site as they are now, not as this process saw them a
 * moment before. PHP keeps the last stat() of a path and, for two minutes, what realpath() found
 * for every folder on the way. Another program, such as a deploy script or a worker of another
 * request, does not clear that cache when it puts a link in the place of a folder; PHP's own
 * rename(), unlink() and rmdir() do. So each change here is made by another process, and each
 * test first has this process read the paths that the change concerns.
 */
final class PlannerFreshReadingTest extends TestCase {

	private string $root;
	private string $live;
	private string $files;
	private string $staged;

	protected function setUp(): void {
		$this->root   = TempDir::create( 'planner-fresh' );
		$this->live   = $this->root . '/live';
		$this->files  = $this->root . '/stage';
		$this->staged = $this->files . $this->live;
		mkdir( $this->live, 0700 );
		mkdir( $this->staged, 0700, true );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	public function test_a_staging_that_another_program_put_a_link_in_place_of_is_unavailable_to_the_next_recheck(): void {
		$plan = $this->read_staging();
		// The same files, now behind a link: no longer the canonical directory they were.
		self::link_in_place( $this->files, $this->files . '-before' );
		self::assertSame(
			[
				'path'        => $this->live . '/file',
				'destination' => null,
				'action'      => 'refuse',
				'reason'      => 'staging_unavailable',
			],
			$plan->inspect( $this->files, $this->live . '/file' )
		);
	}

	public function test_a_staging_that_another_program_put_a_link_in_place_of_is_unavailable_to_the_next_preview(): void {
		$plan = $this->read_staging();
		self::link_in_place( $this->files, $this->files . '-before' );
		try {
			iterator_to_array( $plan->actions( $this->files ) );
			self::fail( 'A preview read the staging through a link.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The staged tree is unavailable.', $refused->getMessage() );
		}
	}

	public function test_a_preview_never_enters_a_staged_folder_that_another_program_put_a_link_in_place_of(): void {
		$plan = new ApplyPlan( [ $this->live ], [] );
		mkdir( $this->staged . '/theme' );
		file_put_contents( $this->staged . '/theme/style.css', 'staged' );
		mkdir( $this->root . '/elsewhere' );
		file_put_contents( $this->root . '/elsewhere/secret.php', 'not staged' );
		$rows = [];
		try {
			foreach ( $plan->actions( $this->files ) as $row ) {
				$rows[ $row['path'] ] = $row;
				if ( $this->live . '/theme' === $row['path'] ) {
					// Between the folder's row and the preview's step into it.
					self::link_in_place( $this->staged . '/theme', $this->root . '/elsewhere' );
				}
			}
			self::fail( 'The preview went on into a link: ' . implode( ', ', array_keys( $rows ) ) );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A staged directory changed during the preview.', $refused->getMessage() );
		}
		self::assertSame( 'mkdir', $rows[ $this->live . '/theme' ]['action'] );
		self::assertArrayNotHasKey( $this->live . '/theme/secret.php', $rows );
	}

	public function test_a_preview_refuses_the_rest_of_a_staged_folder_that_another_program_put_a_link_in_place_of_meanwhile(): void {
		$plan = new ApplyPlan( [ $this->live ], [] );
		mkdir( $this->staged . '/theme' );
		mkdir( $this->root . '/copy' );
		foreach ( [ 'a.css', 'b.css' ] as $name ) {
			file_put_contents( $this->staged . '/theme/' . $name, 'staged' );
			file_put_contents( $this->root . '/copy/' . $name, 'a copy that is not staged' );
		}
		$inside = [];
		foreach ( $plan->actions( $this->files ) as $row ) {
			if ( dirname( $row['path'] ) === $this->live . '/theme' ) {
				$inside[] = $row;
				if ( 1 === count( $inside ) ) {
					// The preview goes on reading the folder that it opened, but the names in it now
					// lead through a link to files that the restore did not stage.
					self::link_in_place( $this->staged . '/theme', $this->root . '/copy' );
				}
			}
		}
		self::assertCount( 2, $inside );
		self::assertSame( 'create', $inside[0]['action'] );
		self::assertSame( [ 'refuse', 'missing_or_linked_source' ], [ $inside[1]['action'], $inside[1]['reason'] ] );
	}

	public function test_a_new_plan_protects_the_folder_that_a_linked_location_leads_to_now(): void {
		mkdir( $this->live . '/content' );
		mkdir( $this->live . '/moved' );
		symlink( $this->live . '/content', $this->root . '/content-link' );
		// A must-use plugins folder configured through a link, which does not exist yet.
		$bootstrap = [ $this->root . '/content-link/mu-plugins' ];
		$before    = new ApplyPlan( [ $this->live ], [], [], false, null, $bootstrap );
		// A deploy, in a process of its own, points the link at another folder; then the worker
		// of the next request, this process, builds its plan.
		self::retarget( $this->root . '/content-link', $this->live . '/moved' );
		$after = new ApplyPlan( [ $this->live ], [], [], false, null, $bootstrap );
		self::assertSame( 'offline_restore_required', $before->inspect( $this->files, $this->live . '/content/mu-plugins/loader.php' )['reason'] );
		self::assertSame( 'offline_restore_required', $after->inspect( $this->files, $this->live . '/moved/mu-plugins/loader.php' )['reason'] );
		self::assertSame( 'missing_or_linked_source', $after->inspect( $this->files, $this->live . '/content/mu-plugins/loader.php' )['reason'] );
	}

	/**
	 * A plan that has checked a staged file and previewed the staging, so that this process has
	 * read every folder on the way to it.
	 */
	private function read_staging(): ApplyPlan {
		$plan = new ApplyPlan( [ $this->live ], [] );
		file_put_contents( $this->staged . '/file', 'staged' );
		self::assertSame( 'create', $plan->inspect( $this->files, $this->live . '/file' )['action'] );
		$rows = array_column( iterator_to_array( $plan->actions( $this->files ) ), 'action', 'path' );
		self::assertSame( 'create', $rows[ $this->live . '/file' ] );
		return $plan;
	}

	/**
	 * Moves a path aside to the same name with "-before" and puts a link to a folder in its
	 * place, in another process.
	 */
	private static function link_in_place( string $path, string $target ): void {
		self::elsewhere( sprintf( 'exit( rename( %1$s, %1$s . "-before" ) && symlink( %2$s, %1$s ) ? 0 : 1 );', var_export( $path, true ), var_export( $target, true ) ) );
	}

	/**
	 * Points a link at another folder, in another process.
	 */
	private static function retarget( string $link, string $target ): void {
		self::elsewhere( sprintf( 'exit( unlink( %1$s ) && symlink( %2$s, %1$s ) ? 0 : 1 );', var_export( $link, true ), var_export( $target, true ) ) );
	}

	/**
	 * Runs PHP code in a process of its own and waits for it.
	 */
	private static function elsewhere( string $code ): void {
		$process = proc_open(
			[ PHP_BINARY, '-n', '-r', $code ],
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes
		);
		self::assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), $output );
	}
}
