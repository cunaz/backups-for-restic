<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\FileChange;
use BackupsForRestic\Restore\SiteLayout;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * Where the site maps an entry now. A fresh-site restore maps the snapshot's content tree into
 * the receiving one: an undo keeps an entry whose snapshot path the site now maps to another
 * live path (destination_changed, ADR 0041). An entry without a snapshot path of its own is
 * its own source, and the reason of a refusal that maps nothing stays its own. A staging that is
 * gone is refused before the site maps anything, and keeps its reason for either kind of entry.
 */
final class FileChangeMappingTest extends TestCase {

	private string $root;
	private string $site;
	private string $files;

	protected function setUp(): void {
		$this->root  = TempDir::create( 'file-change-mapping' );
		$this->site  = $this->root . '/site';
		$this->files = $this->root . '/files';
		mkdir( $this->site . '/content/themes', 0700, true );
		mkdir( $this->site . '/moved/themes', 0700, true );
		mkdir( $this->root . '/journals' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/**
	 * The plan of a site whose layout maps the snapshot's content tree into the given one.
	 *
	 * @param string $snapshot_content Content tree in the snapshot.
	 * @param string $content Content tree of the site now.
	 */
	private function plan( string $snapshot_content, string $content ): ApplyPlan {
		$snapshot  = str_repeat( 'a', 64 );
		$job       = new Job( '20270115T030000Z-abcdef', JobType::Restore, 'manual', 1800000000 );
		$job->data = [
			'fresh_install' => true,
			'snapshot'      => $snapshot,
			'site_layout'   => SiteLayout::bind(
				$snapshot,
				[
					'database' => true,
					'content'  => $snapshot_content,
					'uploads'  => $snapshot_content . '/uploads',
				],
				'/old/private/spool/manifest.json'
			),
		];
		$layout    = SiteLayout::from_job( $job, $content, $content . '/uploads' );
		self::assertNotNull( $layout );
		return new ApplyPlan( [ $this->site ], [ $this->root . '/journals' ], [], false, $layout );
	}

	public function test_an_entry_that_the_site_now_maps_elsewhere_is_kept(): void {
		$source = '/old/content/themes/theme.php';
		$path   = $this->site . '/content/themes/theme.php';
		mkdir( $this->files . '/old/content/themes', 0700, true );
		file_put_contents( $this->files . $source, 'theme' );
		$journal = $this->root . '/journals/item-0';
		$applied = new FileChange( $this->plan( '/old/content', $this->site . '/content' ), $this->files, $journal, $source );
		self::assertTrue( $applied->apply( $path, 'create', hash( 'sha256', 'theme' ), null, INF ) );
		self::assertSame( 'remove', $applied->undo_action( $path, 'create' ) );
		// The site's content tree is another one now: the snapshot path maps there, not to the
		// file that the apply created.
		$moved = new FileChange( $this->plan( '/old/content', $this->site . '/moved' ), $this->files, $journal, $source, 'undo' );
		self::assertSame(
			[
				'action' => 'keep',
				'reason' => 'destination_changed',
			],
			$moved->undo_review( $path, 'create' )
		);
		self::assertSame(
			[
				'outcome' => 'kept',
				'reason'  => 'destination_changed',
			],
			$moved->undo( $path, 'create', INF, 'remove' )
		);
		self::assertSame( 'theme', file_get_contents( $path ) );
	}

	public function test_an_entry_without_a_snapshot_path_of_its_own_is_mapped_as_its_live_path(): void {
		// Applied without a layout, the live path is its own snapshot path.
		$path = $this->site . '/content/themes/plain.php';
		mkdir( $this->files . $this->site . '/content/themes', 0700, true );
		file_put_contents( $this->files . $path, 'plain' );
		$journal = $this->root . '/journals/item-1';
		$plain   = new FileChange( new ApplyPlan( [ $this->site ], [ $this->root . '/journals' ] ), $this->files, $journal );
		self::assertTrue( $plain->apply( $path, 'create', hash( 'sha256', 'plain' ), null, INF ) );
		// A layout that maps that path to another live path: the entry is kept.
		$moved = new FileChange( $this->plan( $this->site . '/content', $this->site . '/moved' ), $this->files, $journal, null, 'undo' );
		self::assertSame(
			[
				'action' => 'keep',
				'reason' => 'destination_changed',
			],
			$moved->undo_review( $path, 'create' )
		);
		// A refusal that maps nothing, such as a staging that is gone, keeps its own reason.
		TempDir::remove( $this->files );
		self::assertSame(
			[
				'action' => 'keep',
				'reason' => 'staging_unavailable',
			],
			$plain->undo_review( $path, 'create' )
		);
		self::assertSame( 'plain', file_get_contents( $path ) );
	}

	public function test_a_staging_that_is_gone_keeps_its_own_reason_for_an_entry_with_a_snapshot_path_of_its_own(): void {
		$source = '/old/content/themes/kept.php';
		$path   = $this->site . '/content/themes/kept.php';
		mkdir( $this->files . '/old/content/themes', 0700, true );
		file_put_contents( $this->files . $source, 'kept' );
		$journal = $this->root . '/journals/item-2';
		$plan    = $this->plan( '/old/content', $this->site . '/content' );
		self::assertTrue( ( new FileChange( $plan, $this->files, $journal, $source ) )->apply( $path, 'create', hash( 'sha256', 'kept' ), null, INF ) );
		// The site still maps the snapshot path to the file that the apply created; only the
		// staging is gone, which the plan refuses before it maps anything.
		TempDir::remove( $this->files );
		self::assertTrue( $plan->maps( $source, $path ) );
		$undo = new FileChange( $plan, $this->files, $journal, $source, 'undo' );
		self::assertSame(
			[
				'action' => 'keep',
				'reason' => 'staging_unavailable',
			],
			$undo->undo_review( $path, 'create' )
		);
		self::assertSame(
			[
				'outcome' => 'kept',
				'reason'  => 'staging_unavailable',
			],
			$undo->undo( $path, 'create', INF, 'remove' )
		);
		self::assertSame( 'kept', file_get_contents( $path ) );
	}

	public function test_a_staging_that_goes_away_right_before_the_rename_of_an_undo_keeps_its_own_reason(): void {
		$source = '/old/content/themes/settings.php';
		$path   = $this->site . '/content/themes/settings.php';
		mkdir( $this->files . '/old/content/themes', 0700, true );
		file_put_contents( $this->files . $source, 'new' );
		file_put_contents( $path, 'old' );
		$journal = $this->root . '/journals/item-3';
		$plan    = $this->plan( '/old/content', $this->site . '/content' );
		self::assertTrue( ( new FileChange( $plan, $this->files, $journal, $source ) )->apply( $path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		self::assertSame( 'restore', ( new FileChange( $plan, $this->files, $journal, $source, 'undo' ) )->undo_action( $path, 'replace' ) );
		// The staging is removed after the undo decided to restore the original, right after
		// the record that precedes the rename: the last check before the rename keeps the entry.
		$removed  = false;
		$observer = function ( string $step, string $on ) use ( &$removed ): void {
			if ( ! $removed && 'journal' === $step && 'restore' === $on ) {
				$removed = true;
				TempDir::remove( $this->files );
			}
		};
		self::assertSame(
			[
				'outcome' => 'kept',
				'reason'  => 'staging_unavailable',
			],
			( new FileChange( $plan, $this->files, $journal, $source, 'undo', $observer ) )->undo( $path, 'replace', INF, 'restore' )
		);
		self::assertTrue( $removed );
		self::assertSame( 'new', file_get_contents( $path ) );
	}
}
