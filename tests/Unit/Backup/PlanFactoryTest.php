<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Backup;

use BackupsForRestic\Backup\PlanFactory;
use BackupsForRestic\Backup\SitePaths;
use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Settings\Settings;
use BackupsForRestic\Storage\PrivateDirectory;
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
}
