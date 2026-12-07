<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage;

use BackupsForRestic\Backup\PlanFactory;
use BackupsForRestic\Backup\SitePaths;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Backup\BackupRun;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Engine\Snapshot\Reader;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Settings\Settings;
use BackupsForRestic\Storage\BrowserProbe;
use BackupsForRestic\Storage\PrivateDirectory;
use BackupsForRestic\Storage\SiteState;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\InMemoryOptions;
use BackupsForRestic\Tests\Support\ParentSwap;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * What the plugin derives from the real path of its private directory: the canonical path it
 * works with, whether the directory lies below a web root, the key of a probe's observation and
 * what a backup leaves out. PHP keeps the real paths that it resolved for two minutes, in a
 * PHP-FPM worker across requests: a parent that another process replaced with a link in the
 * meantime must count as what it is now.
 */
final class PrivateDirectoryStaleParentPathTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'private-stale-parent' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	public function test_the_canonical_path_follows_a_parent_that_became_a_link(): void {
		$parent     = $this->directory . '/data';
		$configured = $parent . '/acme/private';
		mkdir( $configured, 0700, true );
		self::assertSame( $configured, ( new PrivateDirectory( $configured ) )->path );
		ParentSwap::replace_with_link( $parent );

		self::assertSame( $parent . '.moved/acme/private', ( new PrivateDirectory( $configured ) )->path );
	}

	public function test_a_directory_whose_parent_became_a_link_into_a_web_root_lies_inside_it(): void {
		$root = $this->directory . '/www';
		mkdir( $root . '/data/private', 0700, true );
		$outside = $this->directory . '/outside';
		mkdir( $outside . '/private', 0700, true );
		$private = new PrivateDirectory( $outside . '/private' );
		self::assertFalse( $private->is_inside( $root ) );
		ParentSwap::replace_with_link( $outside, $root . '/data' );

		self::assertTrue( $private->is_inside( $root ), 'A web server that follows the link serves the directory below its root.' );
	}

	public function test_a_probe_observation_belongs_to_the_real_path_through_a_parent_that_became_a_link(): void {
		$parent = $this->directory . '/data';
		mkdir( $parent . '/private', 0700, true );
		$probe  = new BrowserProbe( new PrivateDirectory( $parent . '/private' ), new SiteState( new InMemoryOptions() ), new SystemRandom(), new FrozenClock() );
		$before = $probe->location( 'https://example.com/private' );
		self::assertSame( hash( 'sha256', $parent . '/private' . "\0" . 'https://example.com/private' ), $before );
		ParentSwap::replace_with_link( $parent );

		self::assertSame( hash( 'sha256', $parent . '.moved/private' . "\0" . 'https://example.com/private' ), $probe->location( 'https://example.com/private' ) );
	}

	public function test_a_backup_leaves_out_a_private_directory_that_a_parent_link_moved_into_the_site(): void {
		$root = $this->directory;
		mkdir( $root . '/site/content/uploads', 0700, true );
		$paths   = new SitePaths( $root . '/site', $root . '/site/content', $root . '/site/content/uploads', 'https://old.example.com', 'old_', '6.7', '0.3.0' );
		$outside = $root . '/outside';
		mkdir( $outside . '/private/work', 0700, true );
		$private = PrivateDirectory::locate( $outside . '/private', $paths->content_dir, $paths->uploads_dir );
		$clock   = new FrozenClock();
		$factory = static fn (): PlanFactory => new PlanFactory( $paths, Settings::from_stored( [ 'repository.format_version' => 1 ] ), $private, [], [], null, 'test-job', $clock->seconds );
		// A first plan: this process resolves the private directory and its parents.
		$factory()->plan();
		// The host moves the folder into the site's content and leaves a link in its place.
		$hosted = $root . '/site/content/hosted';
		mkdir( $hosted . '/private/work', 0700, true );
		file_put_contents( $hosted . '/private/work/secret', 'not part of a backup' );
		ParentSwap::replace_with_link( $outside, $hosted );

		$plan       = $factory()->plan();
		$identity   = new Identity( $paths->hostname() );
		$repository = Repository::initialize( new InMemoryBackend(), 'test password', $identity, new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$run        = BackupRun::start( $repository, $plan, $root . '/work', $identity, $clock );
		self::assertTrue( $run->advance( INF ) );
		$id = $run->snapshot_id();
		self::assertNotNull( $id );
		$names = array_map( static fn ( Node $node ): string => $node->name, ( new Reader( $repository, $identity, $clock ) )->directory( $id, $hosted . '/private' ) );
		self::assertSame( [ 'spool' ], $names, 'The rest of the private directory stays out of the backup.' );
	}
}
