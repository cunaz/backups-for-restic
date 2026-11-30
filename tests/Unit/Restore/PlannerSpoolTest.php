<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * How the planner tells a snapshot's spool, which no apply writes, from another folder named
 * spool: it reads only what a backup writes there, never through a staged link, at most 4 KiB of
 * a manifest, and decides each staged spool once per plan. ApplyPlanTest has the cases of a
 * backup's spool and of other folders that are named so.
 */
final class PlannerSpoolTest extends TestCase {

	private const string SITE_FORMAT = '"format":"backups-for-restic-site\/1"';

	private string $temp;
	private string $files;
	private string $live;
	private string $stage;

	protected function setUp(): void {
		$this->temp  = TempDir::create( 'planner-spool' );
		$this->files = $this->temp . '/staged';
		$this->live  = $this->temp . '/live';
		$this->stage = $this->files . $this->live;
		mkdir( $this->live );
		mkdir( $this->stage, 0700, true );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->temp );
	}

	public function test_a_staged_link_named_spool_is_refused_as_a_link_and_never_read_through(): void {
		// The link leads to a folder that holds what a backup's spool holds.
		mkdir( $this->stage . '/copy' );
		file_put_contents( $this->stage . '/copy/manifest.json', '{' . self::SITE_FORMAT . '}' );
		symlink( $this->stage . '/copy', $this->stage . '/spool' );
		$plan = $this->plan();
		foreach ( [ '/spool', '/spool/manifest.json' ] as $suffix ) {
			self::assertSame( [ 'refuse', 'missing_or_linked_source' ], self::verdict( $plan->inspect( $this->files, $this->live . $suffix ) ), $suffix );
		}
		$rows = array_column( iterator_to_array( $this->plan()->actions( $this->files ) ), null, 'path' );
		self::assertSame( [ 'refuse', 'missing_or_linked_source' ], self::verdict( $rows[ $this->live . '/spool' ] ) );
		self::assertArrayNotHasKey( $this->live . '/spool/manifest.json', $rows );
		// The folder it leads to is not named spool, and is applied as usual.
		self::assertSame( 'mkdir', $rows[ $this->live . '/copy' ]['action'] );
		self::assertSame( 'create', $rows[ $this->live . '/copy/manifest.json' ]['action'] );
	}

	public function test_a_link_named_like_a_dumps_file_is_not_read_through(): void {
		mkdir( $this->stage . '/exports/spool/database', 0700, true );
		file_put_contents( $this->stage . '/exports/dump.sql', "-- backups-for-restic-dump/1 table `wp_users`\n" );
		symlink( $this->stage . '/exports/dump.sql', $this->stage . '/exports/spool/database/010-wp_users.sql' );
		$rows = array_column( iterator_to_array( $this->plan()->actions( $this->files ) ), null, 'path' );
		// Nothing that the spool holds itself is the dump's: it is applied as any folder, and the
		// link in it is refused as a link.
		self::assertSame( [ 'mkdir', 'missing_destination' ], self::verdict( $rows[ $this->live . '/exports/spool' ] ) );
		self::assertSame( [ 'mkdir', 'missing_destination' ], self::verdict( $rows[ $this->live . '/exports/spool/database' ] ) );
		self::assertSame( [ 'refuse', 'missing_or_linked_source' ], self::verdict( $rows[ $this->live . '/exports/spool/database/010-wp_users.sql' ] ) );
		self::assertSame( [ 'create', 'missing_destination' ], self::verdict( $rows[ $this->live . '/exports/dump.sql' ] ) );
		// The same bytes in the spool's own file make it the backup's.
		unlink( $this->stage . '/exports/spool/database/010-wp_users.sql' );
		copy( $this->stage . '/exports/dump.sql', $this->stage . '/exports/spool/database/010-wp_users.sql' );
		self::assertSame( [ 'skip', 'snapshot_spool' ], self::verdict( $this->plan()->inspect( $this->files, $this->live . '/exports/spool' ) ) );
	}

	public function test_a_file_whose_first_line_only_begins_like_the_dumps_does_not_make_a_spool(): void {
		$database = $this->stage . '/exports/spool/database';
		mkdir( $database, 0700, true );
		// Another tool's dumps, named as the plugin names its table files.
		file_put_contents( $database . '/010-wp_users.sql', "-- backups-for-restic-dumps of another tool\n" );
		file_put_contents( $database . '/020-wp_posts.sql', "-- backups-for-restic-dump\n" );
		self::assertSame( [ 'mkdir', 'missing_destination' ], self::verdict( $this->plan()->inspect( $this->files, $this->live . '/exports/spool' ) ) );
		file_put_contents( $database . '/030-wp_options.sql', "-- backups-for-restic-dump/1 table `wp_options`\n" );
		self::assertSame( [ 'skip', 'snapshot_spool' ], self::verdict( $this->plan()->inspect( $this->files, $this->live . '/exports/spool' ) ) );
	}

	public function test_a_file_named_like_a_dumps_table_file_is_read_whatever_its_name_holds(): void {
		$database = $this->stage . '/backups-for-restic/spool/database';
		mkdir( $database, 0700, true );
		// Three digits, a hyphen and a name that ends in .sql, a line break in it included.
		file_put_contents( $database . "/010-wp\nusers.sql", "-- backups-for-restic-dump/1 table `wp\nusers`\n" );
		file_put_contents( $database . '/notes.txt', 'beside the dump' );
		$plan = $this->plan();
		self::assertSame( [ 'skip', 'snapshot_spool' ], self::verdict( $plan->inspect( $this->files, $this->live . '/backups-for-restic/spool' ) ) );
		self::assertSame( [ 'skip', 'snapshot_spool' ], self::verdict( $plan->inspect( $this->files, $this->live . '/backups-for-restic/spool/database/notes.txt' ) ) );
	}

	public function test_a_manifest_declares_its_format_within_its_first_4096_bytes(): void {
		// The format is the manifest's first member; whitespace before it moves its end.
		foreach ( [
			4096 => [ 'skip', 'snapshot_spool' ],
			4097 => [ 'mkdir', 'missing_destination' ],
		] as $end => $verdict ) {
			$spool = $this->stage . '/end-' . $end . '/spool';
			mkdir( $spool, 0700, true );
			$manifest = '{' . str_repeat( ' ', $end - 1 - strlen( self::SITE_FORMAT ) ) . self::SITE_FORMAT . "}\n";
			self::assertSame( $end, strpos( $manifest, self::SITE_FORMAT ) + strlen( self::SITE_FORMAT ) );
			file_put_contents( $spool . '/manifest.json', $manifest );
			self::assertSame( $verdict, self::verdict( $this->plan()->inspect( $this->files, $this->live . '/end-' . $end . '/spool' ) ), (string) $end );
		}
	}

	public function test_a_plan_decides_each_staged_spool_once(): void {
		foreach ( [ 'mailer', 'queue' ] as $folder ) {
			mkdir( $this->stage . '/' . $folder . '/spool', 0700, true );
			file_put_contents( $this->stage . '/' . $folder . '/spool/message', 'queued' );
		}
		$plan = $this->plan();
		self::assertSame( 'create', $plan->inspect( $this->files, $this->live . '/mailer/spool/message' )['action'] );
		self::assertSame( 'create', $plan->inspect( $this->files, $this->live . '/queue/spool/message' )['action'] );
		// The staging holds what a completed restore wrote. A plan reads a spool for its first
		// entry and keeps the answer for every other entry below it, which can be thousands.
		file_put_contents( $this->stage . '/mailer/spool/manifest.json', '{' . self::SITE_FORMAT . '}' );
		self::assertSame( 'create', $plan->inspect( $this->files, $this->live . '/mailer/spool/message' )['action'] );
		self::assertSame( 'snapshot_spool', $this->plan()->inspect( $this->files, $this->live . '/mailer/spool/message' )['reason'] );
	}

	public function test_a_plan_remembers_at_most_256_spools_also_right_after_the_257th(): void {
		$plan       = $this->plan();
		$remembered = new \ReflectionProperty( ApplyPlan::class, 'spools' );
		for ( $i = 1; $i <= 257; $i++ ) {
			mkdir( $this->stage . '/queue-' . $i . '/spool', 0700, true );
			file_put_contents( $this->stage . '/queue-' . $i . '/spool/job', 'queued' );
			self::assertSame( 'create', $plan->inspect( $this->files, $this->live . '/queue-' . $i . '/spool/job' )['action'] );
			$count = count( (array) $remembered->getValue( $plan ) );
			self::assertLessThanOrEqual( 256, $count, (string) $i );
			self::assertGreaterThan( 0, $count );
		}
	}

	private function plan(): ApplyPlan {
		return new ApplyPlan( [ $this->live ], [ $this->live . '/private' ], [ $this->live . '/wp-config.php' ] );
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
}
