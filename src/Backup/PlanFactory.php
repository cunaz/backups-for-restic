<?php
/**
 * What a backup of this site contains.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Backup;

use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Engine\Backup\VirtualFile;
use BackupsForRestic\Engine\Snapshot\Manifest;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Exception\ValidationFailed;
use BackupsForRestic\Settings\Settings;
use BackupsForRestic\Storage\Files;
use BackupsForRestic\Storage\PrivateDirectory;
use BackupsForRestic\Support\ByteSource;
use BackupsForRestic\Support\Rfc3339;
use BackupsForRestic\Support\StringByteSource;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the plan of one backup (docs/02-architecture.md §6, ADR 0009): the distinct roots
 * ABSPATH, WP_CONTENT_DIR, uploads and extra roots; the excludes; and the virtual spool/
 * tree inside the private directory with the site manifest and the database dump. The rest
 * of the private directory is never backed up.
 */
final class PlanFactory {

	public const string TAG = 'backups-for-restic';

	/**
	 * Folders below WP_CONTENT_DIR left out by default: page caches, update leftovers, and
	 * archives of other backup plugins, which are large and deduplicate badly.
	 */
	public const array DEFAULT_EXCLUDES = [ 'cache', 'upgrade', 'upgrade-temp-backup', 'updraft', 'ai1wm-backups', 'backups-dup-lite', 'backups-dup-pro' ];

	private const string CACHEDIR_SIGNATURE = 'Signature: 8a477f597d28d172789f06886806bc55';

	/**
	 * Prepares the plan.
	 *
	 * @param SitePaths                            $site     Site facts.
	 * @param Settings                             $settings Settings.
	 * @param PrivateDirectory                     $private_dir  Private directory.
	 * @param list<string>                         $roots    Roots after filters, in addition to the standard ones.
	 * @param list<string>                         $excludes Exclude patterns after filters.
	 * @param (\Closure(): list<VirtualFile>)|null $database Files of the database dump, or null if disabled.
	 * @param string                               $job_id   Job, recorded as a run tag.
	 * @param int                                  $time     Start of the backup.
	 */
	public function __construct(
		private readonly SitePaths $site,
		private readonly Settings $settings,
		private readonly PrivateDirectory $private_dir,
		private readonly array $roots,
		private readonly array $excludes,
		private readonly ?\Closure $database,
		private readonly string $job_id,
		private readonly int $time
	) {
	}

	/**
	 * The plan.
	 *
	 * @return BackupPlan Plan.
	 */
	public function plan(): BackupPlan {
		// The archiver does not enter a symbolic link, so every directory it reports is free of
		// links. Everything that is compared with those paths, and the manifest locator, uses
		// the resolved private directory: a path through a link would never match, and as a
		// root of its own it would be recorded as a link without the manifest below it. For a
		// clean path without links the resolved path is the same string.
		$real        = Files::real_path( $this->private_dir->path );
		$private_dir = false !== $real ? $real : BackupPlan::normalize( [ $this->private_dir->path ] )[0];
		// The lexically normalized form remains for a directory that does not exist yet or that
		// open_basedir keeps realpath() from resolving; it is the form the archiver walks.
		$spool    = $private_dir . '/spool';
		$database = $spool . '/database';
		$this->ensure( $spool );
		if ( null !== $this->database ) {
			$this->ensure( $database );
		}

		$roots = self::roots( $this->site, $this->roots );
		// The walk compares clean paths: a root spelled with "//" or "/./" is walked without them.
		$clean       = array_map( static fn ( string $root ): string => BackupPlan::normalize( [ $root ] )[0], $roots );
		$patterns    = $this->patterns( $clean );
		$directories = $this->default_exclusions( $clean );
		$caches      = $this->settings->bool( 'backup.exclude_caches' );
		$excluded    = static function ( string $path, bool $is_dir ) use ( $directories, $patterns, $caches ): bool {
			if ( $is_dir && $caches && self::is_cache( $path ) ) {
				return true;
			}
			foreach ( $directories as $directory ) {
				if ( $path === $directory || str_starts_with( $path, $directory . '/' ) ) {
					return true;
				}
			}
			if ( [] !== $patterns ) {
				$names = explode( '/', substr( $path, 1 ) );
				foreach ( $patterns as $pattern ) {
					if ( $pattern->matches_names( $names ) ) {
						return true;
					}
				}
			}
			return false;
		};

		// If a normal exclusion covers the virtual dump, walk only the chain of directories
		// leading to it. Its siblings still belong to the excluded subtree. Determine this
		// from the plan on every tick, since a tick can resume inside that subtree.
		$excluded_parent = null;
		$inside          = false;
		foreach ( BackupPlan::normalize( $roots ) as $root ) {
			if ( str_starts_with( $private_dir . '/', $root . '/' ) ) {
				$inside = true;
				for ( $dir = $private_dir; $dir !== $root; $dir = dirname( $dir ) ) {
					if ( $excluded( $dir, true ) ) {
						$excluded_parent = $dir;
					}
				}
				break;
			}
		}
		if ( ! $inside ) {
			$roots[] = $spool;
		}

		$dump_dir = null === $this->database ? null : $database;
		$exclude  = static function ( string $path, bool $is_dir ) use ( $private_dir, $spool, $dump_dir, $excluded_parent, $excluded ): bool {
			if ( str_starts_with( $path, $private_dir . '/' ) ) {
				// Everything else under spool is virtual, including the database files.
				return $path !== $spool && $path !== $dump_dir;
			}
			if ( str_starts_with( $private_dir . '/', $path . '/' ) ) {
				return false;
			}
			return ( null !== $excluded_parent && str_starts_with( $path, $excluded_parent . '/' ) ) || $excluded( $path, $is_dir );
		};

		// The manifest lists the folders left out by default as patterns that match them alone.
		$manifest = $this->manifest( $roots, array_values( array_unique( [ ...array_map( ExcludePattern::literal( ... ), $directories ), ...array_map( static fn ( ExcludePattern $pattern ): string => $pattern->pattern, $patterns ) ] ) ) );
		$files    = $this->database;
		$time     = $this->time;
		$virtual  = static function ( string $directory ) use ( $spool, $database, $manifest, $files, $time ): array {
			if ( $directory === $spool ) {
				return [ new VirtualFile( 'manifest.json', static fn (): ByteSource => new StringByteSource( $manifest ), $time, 0600 ) ];
			}
			return $directory === $database && null !== $files ? $files() : [];
		};

		$tags = [ self::TAG, $this->site->site_tag(), 'run:' . $this->job_id ];
		try {
			$tags[] = Manifest::tag( $spool . '/manifest.json' );
		} catch ( InvalidArgument ) {
			// A path too long or too deep for a locator must not fail the backup. The reader
			// refuses such a path as well, so this snapshot's manifest is read with other tools.
			$tags = array_slice( $tags, 0, 3 );
		}
		return new BackupPlan( $roots, $tags, $exclude, $virtual );
	}

	/**
	 * The roots of a backup: ABSPATH, WP_CONTENT_DIR, the uploads directory and the additional
	 * ones, those that are directories, as configured.
	 *
	 * @param SitePaths    $site  Site facts.
	 * @param list<string> $extra Additional roots after filters.
	 * @return list<string> Roots.
	 */
	public static function roots( SitePaths $site, array $extra ): array {
		$roots = array_merge( [ $site->abspath, $site->content_dir, $site->uploads_dir ], $extra );
		return array_values( array_filter( $roots, static fn ( string $root ): bool => '' !== $root && is_dir( $root ) ) );
	}

	/**
	 * Refuses a list of exclude patterns of which one would leave out a root of the backup, or
	 * everything in one, when the patterns or the additional directories change. The error
	 * belongs to the field that changed, where the settings page and WP-CLI show it.
	 *
	 * @param Settings             $settings Settings with the changes.
	 * @param array<string, mixed> $changes  Changes by dotted path.
	 * @param list<string>         $roots    Roots of a backup with these settings (roots()).
	 * @throws ValidationFailed If a pattern would leave out a root.
	 */
	public static function check( Settings $settings, array $changes, array $roots ): void {
		$field = array_key_exists( 'backup.excludes', $changes ) ? 'backup.excludes' : 'backup.extra_roots';
		if ( ! array_key_exists( $field, $changes ) ) {
			return;
		}
		$clean = [];
		foreach ( $roots as $root ) {
			try {
				$clean[] = BackupPlan::normalize( [ $root ] )[0];
			} catch ( InvalidArgument ) {
				// The plan refuses such a root by itself.
				continue;
			}
		}
		foreach ( $settings->list( 'backup.excludes' ) as $pattern ) {
			$folder = ( new ExcludePattern( $pattern ) )->leaves_out( $clean );
			if ( null !== $folder ) {
				ValidationFailed::raise_for(
					[
						$field => [
							'code'    => 'exclude_too_broad',
							'pattern' => $pattern,
							'folder'  => $folder,
						],
					]
				);
			}
		}
	}

	/**
	 * The exclude patterns of the settings and the filter. One that would leave out a root of
	 * the backup, or everything in one, is refused here too, not only when the settings are
	 * saved: the filter, or a setting stored before that check existed, can bring one in, and the
	 * backup must not then run without the root.
	 *
	 * @param list<string> $roots Clean roots.
	 * @return list<ExcludePattern> Patterns.
	 * @throws InvalidArgument If a pattern would leave out a root.
	 */
	private function patterns( array $roots ): array {
		$patterns = [];
		foreach ( array_values( array_unique( array_merge( $this->settings->list( 'backup.excludes' ), $this->excludes ) ) ) as $text ) {
			$pattern = new ExcludePattern( $text );
			$folder  = $pattern->leaves_out( $roots );
			if ( null !== $folder ) {
				InvalidArgument::raise(
					'An exclude pattern would leave out a folder of the backup, or everything in it.',
					[
						'code'    => 'exclude_too_broad',
						'pattern' => $text,
						'folder'  => $folder,
					]
				);
			}
			$patterns[] = $pattern;
		}
		return $patterns;
	}

	/**
	 * The folders below WP_CONTENT_DIR that are left out by default, compared as paths and not
	 * as patterns, so that "[", "*", "?" or "\" in the path of the content directory mean
	 * themselves. A folder that is a root of the backup, or that holds one, is backed up after
	 * all.
	 *
	 * @param list<string> $roots Clean roots.
	 * @return list<string> Clean absolute paths.
	 */
	private function default_exclusions( array $roots ): array {
		try {
			$content = BackupPlan::normalize( [ $this->site->content_dir ] )[0];
		} catch ( InvalidArgument ) {
			// Without an absolute content directory no path of the walk lies below it.
			return [];
		}
		$directories = [];
		foreach ( self::DEFAULT_EXCLUDES as $name ) {
			$directory = $content . '/' . $name;
			foreach ( $roots as $root ) {
				if ( $root === $directory || str_starts_with( $root, $directory . '/' ) ) {
					continue 2;
				}
			}
			$directories[] = $directory;
		}
		return $directories;
	}

	/**
	 * Whether a directory carries a cache marker: CACHEDIR.TAG with the standard signature,
	 * or .nobackup.
	 *
	 * @param string $path Directory.
	 * @return bool True if marked.
	 */
	private static function is_cache( string $path ): bool {
		if ( is_file( $path . '/.nobackup' ) ) {
			return true;
		}
		$tag = is_file( $path . '/CACHEDIR.TAG' ) ? file_get_contents( $path . '/CACHEDIR.TAG', false, null, 0, 43 ) : false;
		return self::CACHEDIR_SIGNATURE === $tag;
	}

	/**
	 * The site manifest (ADR 0009), so that a restore on another layout can map paths.
	 *
	 * @param list<string> $roots    Roots.
	 * @param list<string> $excludes Exclude patterns.
	 * @return string JSON.
	 */
	private function manifest( array $roots, array $excludes ): string {
		return (string) json_encode(
			[
				'format'     => Manifest::FORMAT,
				'created'    => Rfc3339::format( $this->time ),
				'home_url'   => $this->site->home_url,
				'abspath'    => $this->site->abspath,
				'content'    => $this->site->content_dir,
				'uploads'    => $this->site->uploads_dir,
				'roots'      => $roots,
				'excludes'   => $excludes,
				'prefix'     => $this->site->table_prefix,
				'database'   => null !== $this->database,
				'versions'   => [
					'plugin'    => $this->site->plugin_version,
					'wordpress' => $this->site->wordpress_version,
					'php'       => PHP_VERSION,
				],
				'repository' => [ 'format' => $this->settings->int( 'repository.format_version' ) ],
			],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		) . "\n";
	}

	/**
	 * Creates a spool directory, which exists only so that the backup walks into it.
	 *
	 * @param string $path Directory.
	 * @throws StorageFailed If the directory cannot be created.
	 */
	private function ensure( string $path ): void {
		if ( ! is_dir( $path ) && ! mkdir( $path, 0700, true ) && ! is_dir( $path ) ) {
			StorageFailed::raise( 'A spool directory could not be created in the private directory.', [ 'directory' => basename( $path ) ] );
		}
	}
}
