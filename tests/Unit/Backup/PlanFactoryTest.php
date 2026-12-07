<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Backup;

use BackupsForRestic\Backup\ExcludePattern;
use BackupsForRestic\Backup\PlanFactory;
use BackupsForRestic\Backup\SitePaths;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Engine\Backup\BackupRun;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Engine\Snapshot\Reader;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\ValidationFailed;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Settings\Settings;
use BackupsForRestic\Storage\PrivateDirectory;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a backup's plan leaves out and which roots it walks (issue #92, docs/02-architecture.md
 * §6.1). The site lies at <root>/site with wp-content and uploads inside; the private directory
 * lies outside it, so that no path of these tests is on the way to the private directory.
 */
final class PlanFactoryTest extends TestCase {

	private string $root;

	protected function setUp(): void {
		$this->root = TempDir::create( 'plan-factory' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/**
	 * A site with its content and uploads directories.
	 *
	 * @param string $name    Name of the site's directory below the test's root.
	 * @param string $content Path of the content directory below the site's, as WP_CONTENT_DIR spells it.
	 */
	private function site( string $name = 'site', string $content = '/wp-content' ): SitePaths {
		$site = $this->root . '/' . $name;
		mkdir( $site . $content . '/uploads', 0700, true );
		return new SitePaths( $site, $site . $content, $site . $content . '/uploads', 'https://example.com', 'wp_', '6.7', '0.3.0' );
	}

	/**
	 * The plan of a backup of the site.
	 *
	 * @param SitePaths            $site     Site.
	 * @param array<string, mixed> $settings Stored settings.
	 * @param list<string>         $roots    Additional roots after the filter.
	 * @param list<string>         $excludes Patterns of the filter.
	 */
	private function plan( SitePaths $site, array $settings = [], array $roots = [], array $excludes = [] ): BackupPlan {
		$private = new PrivateDirectory( $this->root . '/private' );
		return ( new PlanFactory( $site, Settings::from_stored( $settings ), $private, $roots, $excludes, null, 'test-job', 1767225600 ) )->plan();
	}

	/**
	 * The site manifest that the plan puts into the spool.
	 *
	 * @param BackupPlan $plan Plan.
	 * @return array<string, mixed> Manifest.
	 */
	private function manifest( BackupPlan $plan ): array {
		$file = $plan->virtual_entries( (string) realpath( $this->root . '/private' ) . '/spool' )['manifest.json'] ?? null;
		self::assertNotNull( $file );
		$data = json_decode( ( $file->source )( null )->read( 1048576 ), true );
		self::assertIsArray( $data );
		return $data;
	}

	/**
	 * Patterns that mean what they meant before: names wherever they lie, paths from "/" with
	 * everything below them, the last names of a path, a trailing slash that changes nothing.
	 *
	 * @return iterable<string, array{string, string, bool}>
	 */
	public static function kept_meanings(): iterable {
		yield 'name, deep down' => [ 'cache', '/wp-content/themes/t/sub/cache', true ];
		yield 'name, not a longer one' => [ 'cache', '/wp-content/cached', false ];
		yield 'name with a wildcard, deep down' => [ '*.log', '/wp-content/plugins/foo/logs/app.log', true ];
		yield 'name with a wildcard, not another ending' => [ '*.log', '/wp-content/debug.log.txt', false ];
		yield 'name of a dot file' => [ '.htaccess', '/.htaccess', true ];
		yield 'trailing slash ignored' => [ 'cache/', '/wp-content/uploads/cache', true ];
		yield 'path from the root' => [ '<site>/wp-content/uploads/videos', '/wp-content/uploads/videos', true ];
		yield 'path from the root, what lies below it' => [ '<site>/wp-content/uploads/videos', '/wp-content/uploads/videos/big.mp4', true ];
		yield 'path from the root, not a longer name' => [ '<site>/wp-content/uploads/videos', '/wp-content/uploads/videos2', false ];
		yield 'path from the root with a trailing slash' => [ '<site>/wp-content/uploads/videos/', '/wp-content/uploads/videos/big.mp4', true ];
		yield 'path from the root ending in a wildcard' => [ '<site>/wp-content/uploads/20*', '/wp-content/uploads/2024/05/photo.jpg', true ];
		yield 'path from the root ending in a wildcard, not another name' => [ '<site>/wp-content/uploads/20*', '/wp-content/uploads/1999', false ];
		yield 'last names' => [ 'wp-content/cache', '/wp-content/cache', true ];
		yield 'last names, not elsewhere' => [ 'wp-content/cache', '/wp-content/uploads/cache', false ];
		yield 'last names, not one level down' => [ 'uploads/tmp', '/wp-content/uploads/2024/tmp', false ];
		yield 'double star first' => [ '**/node_modules', '/wp-content/plugins/foo/node_modules', true ];
		yield 'name of the site directory, inside it' => [ 'site', '/wp-content/plugins/site', true ];
		yield 'name of the site directory, not the site' => [ 'site', '/index.php', false ];
		yield 'escaped wildcard' => [ '\\*.log', '/wp-content/*.log', true ];
		yield 'escaped wildcard, not another name' => [ '\\*.log', '/wp-content/debug.log', false ];
	}

	/**
	 * @param string $pattern  Pattern; <site> stands for the site's path.
	 * @param string $path     Path below the site.
	 * @param bool   $excluded Whether the plan leaves it out.
	 */
	#[DataProvider( 'kept_meanings' )]
	public function test_sensible_patterns_keep_what_they_matched( string $pattern, string $path, bool $excluded ): void {
		$site = $this->site();
		$plan = $this->plan( $site, [ 'backup.excludes' => [ str_replace( '<site>', $site->abspath, $pattern ) ] ] );
		self::assertSame( $excluded, $plan->excluded( $site->abspath . $path, false ) );
	}

	/**
	 * Patterns whose "*" reached across "/" before, because fnmatch() ran on the whole path
	 * without FNM_PATHNAME: "wp-content/*cache*" left out every plugin whose path holds "cache"
	 * somewhere below wp-content. A wildcard now stays within one name, as in restic.
	 *
	 * @return iterable<string, array{string, string, bool}>
	 */
	public static function wildcards_within_one_name(): iterable {
		yield 'path from the root, a plugin with the word in its name' => [ '<site>/wp-content/*cache*', '/wp-content/plugins/litespeed-cache', false ];
		yield 'path from the root, a cache of a theme' => [ '<site>/wp-content/*cache*', '/wp-content/themes/t/cache', false ];
		yield 'path from the root, an entry of the folder itself' => [ '<site>/wp-content/*cache*', '/wp-content/w3tc-cache', true ];
		yield 'last names, a log one level deeper' => [ 'wp-content/*.log', '/wp-content/plugins/foo/logs/app.log', false ];
		yield 'last names, a log in the folder' => [ 'wp-content/*.log', '/wp-content/debug.log', true ];
		yield 'wildcard between names, two levels' => [ 'themes/*/cache', '/wp-content/themes/t/sub/cache', false ];
		yield 'wildcard between names, one level' => [ 'themes/*/cache', '/wp-content/themes/t/cache', true ];
		yield 'question mark stays within a name' => [ '<site>/wp-content?uploads', '/wp-content/uploads/x', false ];
	}

	/**
	 * @param string $pattern  Pattern; <site> stands for the site's path.
	 * @param string $path     Path below the site.
	 * @param bool   $excluded Whether the plan leaves it out.
	 */
	#[DataProvider( 'wildcards_within_one_name' )]
	public function test_a_wildcard_stays_within_one_name( string $pattern, string $path, bool $excluded ): void {
		$site = $this->site();
		$plan = $this->plan( $site, [ 'backup.excludes' => [ str_replace( '<site>', $site->abspath, $pattern ) ] ] );
		self::assertSame( $excluded, $plan->excluded( $site->abspath . $path, false ) );
	}

	/**
	 * "**" stands for any number of names, none included, as in restic. Before, fnmatch() read
	 * it as "*" and needed at least one character between the names around it.
	 */
	public function test_a_double_star_stands_for_any_number_of_names(): void {
		$site = $this->site();
		$plan = $this->plan( $site, [ 'backup.excludes' => [ 'uploads/**/tmp' ] ] );
		foreach ( [ '/wp-content/uploads/tmp', '/wp-content/uploads/2024/tmp', '/wp-content/uploads/a/b/tmp' ] as $path ) {
			self::assertTrue( $plan->excluded( $site->abspath . $path, true ), $path );
		}
		self::assertFalse( $plan->excluded( $site->abspath . '/wp-content/uploads/2024/tmp2', true ) );
		self::assertFalse( $plan->excluded( $site->abspath . '/wp-content/tmp', true ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function content_paths(): iterable {
		yield 'plain' => [ 'site', '/wp-content' ];
		yield 'brackets' => [ 'si[t]e', '/wp-content' ];
		yield 'star' => [ 'a*b', '/wp-content' ];
		yield 'question mark' => [ 'q?x', '/wp-content' ];
		yield 'backslash' => [ 'back\\slash', '/wp-content' ];
		yield 'unbalanced bracket' => [ 'x[y', '/wp-content' ];
		yield 'double slash in WP_CONTENT_DIR' => [ 'site', '//wp-content' ];
	}

	/**
	 * Issue #92: the folders left out by default were patterns of WP_CONTENT_DIR's path, so a
	 * "[", "\" or "//" in it lost them, and a "*" or "?" left out other folders too. They are
	 * paths now, compared with the start of each path.
	 *
	 * @param string $name    Name of the site's directory.
	 * @param string $content Content directory below it, as WP_CONTENT_DIR spells it.
	 */
	#[DataProvider( 'content_paths' )]
	public function test_the_default_exclusions_hold_whatever_the_path_of_the_content_directory_holds( string $name, string $content ): void {
		$site      = $this->site( $name, $content );
		$plan      = $this->plan( $site );
		$directory = $this->root . '/' . $name . '/wp-content';
		foreach ( PlanFactory::DEFAULT_EXCLUDES as $default ) {
			self::assertTrue( $plan->excluded( $directory . '/' . $default, true ), $default );
			self::assertTrue( $plan->excluded( $directory . '/' . $default . '/page.html', false ), $default . ' and what lies in it' );
		}
		self::assertFalse( $plan->excluded( $directory . '/uploads/cache', true ), 'Only the folder directly in the content directory.' );
		self::assertFalse( $plan->excluded( $directory . '/cache-old', true ) );
		$manifest = $this->manifest( $plan );
		$recorded = ExcludePattern::literal( $directory . '/cache' );
		self::assertContains( $recorded, $manifest['excludes'] ?? null, 'The manifest records the folder as a pattern that matches it alone.' );
		self::assertTrue( ( new ExcludePattern( $recorded ) )->matches( $directory . '/cache' ) );
	}

	public function test_a_wildcard_in_the_path_of_the_content_directory_leaves_out_nothing_else(): void {
		$site = $this->site( 'a*b' );
		mkdir( $this->root . '/aXb/wp-content/cache', 0700, true );
		$plan = $this->plan( $site, [], [ $this->root . '/aXb' ] );
		self::assertTrue( $plan->excluded( $this->root . '/a*b/wp-content/cache', true ) );
		self::assertFalse( $plan->excluded( $this->root . '/aXb/wp-content/cache', true ), 'Another root whose name the star would match.' );
		self::assertFalse( $plan->excluded( $this->root . '/a*b/wp-content/plugins/p/b/wp-content/cache', true ), 'A folder deep inside whose path the star would match.' );
	}

	public function test_a_default_exclusion_that_is_a_root_or_holds_one_is_backed_up(): void {
		$site = $this->site();
		mkdir( $site->content_dir . '/cache/keep', 0700, true );
		mkdir( $site->content_dir . '/upgrade', 0700, true );
		$plan = $this->plan( $site, [], [ $site->content_dir . '/cache/keep', $site->content_dir . '/upgrade' ] );
		self::assertFalse( $plan->excluded( $site->content_dir . '/cache', true ), 'The folder holds an additional root.' );
		self::assertFalse( $plan->excluded( $site->content_dir . '/upgrade', true ), 'The folder is an additional root.' );
		self::assertTrue( $plan->excluded( $site->content_dir . '/updraft', true ), 'The other default exclusions stay.' );
	}

	/**
	 * A root spelled with "//" counts as its clean path, and a root whose name only starts with
	 * the name of a folder left out by default does not lie in that folder.
	 */
	public function test_a_default_exclusion_compares_the_clean_roots_name_by_name(): void {
		$site = $this->site();
		mkdir( $site->content_dir . '/cache/keep', 0700, true );
		mkdir( $site->content_dir . '/upgrade-old', 0700, true );
		$plan = $this->plan( $site, [], [ $site->content_dir . '//cache/keep', $site->content_dir . '/upgrade-old' ] );
		self::assertFalse( $plan->excluded( $site->content_dir . '/cache', true ), 'The folder holds an additional root spelled with "//".' );
		self::assertTrue( $plan->excluded( $site->content_dir . '/upgrade', true ), 'A root whose name starts with the name of the folder.' );
	}

	/**
	 * The manifest lists each folder left out by default and then the patterns, each once: a
	 * pattern that names a folder exactly as the manifest records it is not listed twice.
	 */
	public function test_the_manifest_lists_the_default_folders_and_the_patterns_once(): void {
		$site     = $this->site();
		$folders  = array_map( static fn ( string $name ): string => ExcludePattern::literal( $site->content_dir . '/' . $name ), PlanFactory::DEFAULT_EXCLUDES );
		$manifest = $this->manifest( $this->plan( $site, [ 'backup.excludes' => [ $folders[0], '*.log' ] ] ) );
		self::assertSame( [ ...$folders, '*.log' ], $manifest['excludes'] ?? null );
	}

	/** Every pattern counts, from the settings and from the filter alike. */
	public function test_every_pattern_leaves_out_what_it_matches(): void {
		$site = $this->site();
		$plan = $this->plan( $site, [ 'backup.excludes' => [ '*.log', '*.tmp' ] ], [], [ '*.bak' ] );
		foreach ( [ '/debug.log', '/upload.tmp', '/wp-config.bak' ] as $path ) {
			self::assertTrue( $plan->excluded( $site->abspath . $path, false ), $path );
		}
		self::assertFalse( $plan->excluded( $site->abspath . '/index.php', false ) );
	}

	public function test_the_roots_are_the_configured_directories_that_exist(): void {
		$site = $this->site();
		mkdir( $this->root . '/shared', 0700 );
		self::assertSame(
			[ $site->abspath, $site->content_dir, $site->uploads_dir, $this->root . '/shared' ],
			PlanFactory::roots( $site, [ '', $this->root . '/missing', $this->root . '/shared' ] )
		);
	}

	/**
	 * Patterns that would leave out a root of the backup, or everything in one, from the
	 * settings and from the filter (issue #92). Each fails the plan with a code of its own and
	 * names the pattern and the folder.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function refused_patterns(): iterable {
		yield 'the file system root' => [ '/', '' ];
		yield 'slashes alone' => [ '///', '' ];
		yield 'everything from the root' => [ '/*', '' ];
		yield 'every name' => [ '*', '' ];
		yield 'every name of one character or more' => [ '?*', '' ];
		yield 'every name below another' => [ '*/*', '' ];
		yield 'any number of names' => [ '**', '' ];
		yield 'every name, from the root' => [ '/**', '' ];
		yield 'a folder above the site' => [ '<root>', '' ];
		yield 'the site itself' => [ '<site>', '' ];
		yield 'everything in the site' => [ '<site>/*', '' ];
		yield 'everything in the site, as last names' => [ 'site/*', '' ];
		yield 'the content directory by name' => [ 'wp-content', '/wp-content' ];
		yield 'the content directory by path' => [ '<site>/wp-content', '/wp-content' ];
		yield 'every name but dot files, the content directory among them' => [ '[!.]*', '/wp-content' ];
		yield 'every name of two characters or more' => [ '??*', '/wp-content' ];
		yield 'everything two levels down' => [ '<site>/*/*', '/wp-content' ];
		yield 'everything two levels down in the content directory' => [ '<site>/wp-content/*/*', '/wp-content/uploads' ];
		yield 'the uploads directory by name' => [ 'uploads', '/wp-content/uploads' ];
		yield 'the uploads directory by last names' => [ 'wp-content/uploads', '/wp-content/uploads' ];
		yield 'everything in the uploads directory' => [ '<site>/wp-content/uploads/*', '/wp-content/uploads' ];
		yield 'the uploads directory and below' => [ 'uploads/**', '/wp-content/uploads' ];
	}

	/**
	 * @param string $pattern Pattern; <site> and <root> stand for the site's path and its parent's.
	 * @param string $folder  The folder below the site that is named.
	 */
	#[DataProvider( 'refused_patterns' )]
	public function test_a_pattern_that_would_leave_out_a_root_fails_the_plan( string $pattern, string $folder ): void {
		$site    = $this->site();
		$pattern = str_replace( [ '<site>', '<root>' ], [ $site->abspath, $this->root ], $pattern );
		$sources = [
			'setting' => [ [ 'backup.excludes' => [ 'cache', $pattern ] ], [] ],
			'filter'  => [ [], [ '*.log', $pattern ] ],
		];
		foreach ( $sources as $source => [ $settings, $excludes ] ) {
			try {
				$this->plan( $site, $settings, [], $excludes );
				self::fail( 'The plan was built with ' . $pattern . ' from the ' . $source . '.' );
			} catch ( InvalidArgument $error ) {
				self::assertSame(
					[
						'code'    => 'exclude_too_broad',
						'pattern' => $pattern,
						'folder'  => $site->abspath . $folder,
					],
					$error->context(),
					$source
				);
				self::assertSame( 'exclude_too_broad', JobError::from_throwable( $error, JobType::Backup )->code );
			}
		}
	}

	/**
	 * An additional root is left out as a whole by a pattern that matches everything in it. A
	 * pattern that matches the root's own name alone leaves out nothing of it: the walk compares
	 * the patterns with what it finds in the roots, not with the roots themselves.
	 */
	public function test_a_pattern_that_would_leave_out_an_additional_root_fails_the_plan(): void {
		$site   = $this->site();
		$shared = $this->root . '/shared';
		mkdir( $shared . '/media', 0700, true );
		foreach ( [ 'shared/*', 'shared/**', $shared, $shared . '/*' ] as $pattern ) {
			try {
				$this->plan( $site, [ 'backup.excludes' => [ $pattern ] ], [ $shared ] );
				self::fail( 'The plan was built with ' . $pattern . '.' );
			} catch ( InvalidArgument $error ) {
				self::assertSame( $shared, $error->context()['folder'] ?? null, $pattern );
			}
		}
		foreach ( [ 'shared', '/*/shared', 'media/*' ] as $pattern ) {
			$plan = $this->plan( $site, [ 'backup.excludes' => [ $pattern ] ], [ $shared ] );
			self::assertFalse( $plan->excluded( $shared . '/media', true ), $pattern );
		}
	}

	/**
	 * Patterns that leave out less than a whole root: the name of the site's own directory,
	 * which no pattern is compared with; some names of every folder; names of one character.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function kept_patterns(): iterable {
		yield 'name of the site directory' => [ 'site' ];
		yield 'dot files' => [ '.*' ];
		yield 'names of one character' => [ '?' ];
		yield 'names of one character but a dot' => [ '[!.]' ];
		yield 'a slash between brackets still ends a name' => [ '[!/]*' ];
		yield 'PHP files' => [ '*.php' ];
		yield 'one file of the site' => [ '<site>/index.php' ];
		yield 'everything in the themes folder' => [ '<site>/wp-content/themes/*' ];
		yield 'a folder in the content directory' => [ 'wp-content/cache' ];
		yield 'a name below any folder' => [ '*/cache' ];
	}

	/**
	 * @param string $pattern Pattern; <site> stands for the site's path.
	 */
	#[DataProvider( 'kept_patterns' )]
	public function test_a_pattern_that_leaves_out_less_than_a_root_is_kept( string $pattern ): void {
		$site    = $this->site();
		$pattern = str_replace( '<site>', $site->abspath, $pattern );
		$plan    = $this->plan( $site, [ 'backup.excludes' => [ $pattern ] ] );
		self::assertContains( $pattern, $this->manifest( $plan )['excludes'] ?? null );
	}

	/**
	 * Issue #92: a root below another, with a sibling between them in byte order, was a path
	 * of its own in the plan and the snapshot. The walk read its files once, inside its parent.
	 */
	public function test_a_root_below_another_is_not_a_path_of_its_own(): void {
		$site = $this->site( 'wp' );
		mkdir( $this->root . '/wp-shared', 0700 );
		file_put_contents( $this->root . '/wp-shared/shared.txt', 'shared' );
		file_put_contents( $site->uploads_dir . '/photo.jpg', 'photo' );
		$plan = $this->plan( $site, [], [ $this->root . '/wp-shared' ] );
		self::assertSame( [ (string) realpath( $this->root . '/private' ) . '/spool', $this->root . '/wp', $this->root . '/wp-shared' ], $plan->paths );

		$clock      = new FrozenClock();
		$identity   = new Identity( $site->hostname() );
		$repository = Repository::initialize( new InMemoryBackend(), 'test password', $identity, new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$run        = BackupRun::start( $repository, $plan, $this->root . '/work', $identity, $clock );
		self::assertTrue( $run->advance( INF ) );
		$id = $run->snapshot_id();
		self::assertNotNull( $id );
		$reader = new Reader( $repository, $identity, $clock );
		self::assertSame( $plan->paths, $reader->snapshot( $id )->paths );
		self::assertSame( [ 'uploads' ], array_map( static fn ( Node $node ): string => $node->name, $reader->directory( $id, $site->content_dir ) ) );
		self::assertSame( [ 'photo.jpg' ], array_map( static fn ( Node $node ): string => $node->name, $reader->directory( $id, $site->uploads_dir ) ) );
	}

	/**
	 * The check when the settings are saved: a pattern that would leave out a root is refused on
	 * the field that changed, and a pattern stored before blocks no other setting.
	 */
	public function test_saved_settings_with_a_pattern_that_would_leave_out_a_root_are_refused_on_the_changed_field(): void {
		$site  = $this->site();
		$roots = PlanFactory::roots( $site, [] );
		try {
			PlanFactory::check( Settings::from_stored( [ 'backup.excludes' => [ 'cache', '/*' ] ] ), [ 'backup.excludes' => "cache\n/*" ], $roots );
			self::fail( 'The patterns were accepted.' );
		} catch ( ValidationFailed $error ) {
			self::assertSame(
				[
					'backup.excludes' => [
						'code'    => 'exclude_too_broad',
						'pattern' => '/*',
						'folder'  => $site->abspath,
					],
				],
				$error->errors()
			);
		}

		mkdir( $this->root . '/shared', 0700 );
		$settings = Settings::from_stored(
			[
				'backup.excludes'    => [ 'shared/*' ],
				'backup.extra_roots' => [ $this->root . '/shared' ],
			]
		);
		try {
			PlanFactory::check( $settings, [ 'backup.extra_roots' => $this->root . '/shared' ], PlanFactory::roots( $site, [ $this->root . '/shared' ] ) );
			self::fail( 'The additional root was accepted.' );
		} catch ( ValidationFailed $error ) {
			self::assertSame( [ 'backup.extra_roots' ], array_keys( $error->errors() ) );
			self::assertSame( $this->root . '/shared', $error->errors()['backup.extra_roots']['folder'] ?? null );
		}

		PlanFactory::check( $settings, [ 'schedule.backup.hour' => 4 ], PlanFactory::roots( $site, [ $this->root . '/shared' ] ) );
		PlanFactory::check( Settings::from_stored( [ 'backup.excludes' => [ 'cache' ] ] ), [ 'backup.extra_roots' => "/\nrelative" ], [ '/', 'relative', $site->abspath ] );
		self::assertSame( [ $site->abspath, $site->content_dir, $site->uploads_dir ], $roots, 'Every root that is a directory, as configured.' );
	}

	/**
	 * A root that the plan refuses by itself, such as a relative one, leaves the check of the
	 * roots after it as it is.
	 */
	public function test_the_check_covers_the_roots_after_one_that_the_plan_refuses(): void {
		$site = $this->site();
		try {
			PlanFactory::check( Settings::from_stored( [ 'backup.excludes' => [ '/*' ] ] ), [ 'backup.excludes' => '/*' ], [ 'relative', $site->abspath ] );
			self::fail( 'The pattern was accepted.' );
		} catch ( ValidationFailed $error ) {
			self::assertSame( $site->abspath, $error->errors()['backup.excludes']['folder'] ?? null );
		}
	}
}
