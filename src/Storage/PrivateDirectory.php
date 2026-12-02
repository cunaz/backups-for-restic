<?php
/**
 * The plugin's private working directory.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Storage;

use BackupsForRestic\Crypto\RandomSource;
use BackupsForRestic\Exception\StorageFailed;

defined( 'ABSPATH' ) || exit;

/**
 * Where jobs, caches, packs under construction and the scrypt table live (ADR 0007).
 *
 * Created with owner-only permissions and deny rules for Apache and IIS. Deny files are a
 * second line of defence only: the Doctor fetches a probe file over HTTP and blocks setup
 * and backups while the directory is reachable from the web.
 *
 * The plugin works with one form of the path: the canonical one, with every symbolic link on
 * the way resolved. A host can name the directory through a link, as a mounted data
 * volume often is one, and the checks that refuse a path whose real location differs from its spelling
 * (staging, file previews, the restore engine) must hold for everything below it. The form
 * that was configured is kept for what depends on how a path is written: whether it is
 * absolute and free of dot segments, and where a web server maps it.
 */
final readonly class PrivateDirectory {

	public const string NAME = 'backups-for-restic';

	public const array SUBDIRECTORIES = [ 'jobs', 'cache', 'tmp', 'kdf', 'logs', 'probe', 'restores' ];

	/** Identifies a directory initialized by this plugin before any recursive cleanup. */
	private const string OWNER = '.backups-for-restic';

	private const string INDEX = "<?php\n// Silence is golden.\n";

	private const string HTACCESS = "# Nothing in this directory may be served.\nRequire all denied\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

	private const string WEB_CONFIG = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n";

	/**
	 * The path as it was configured or located. A symbolic link on the way makes it differ
	 * from $path; it is what a web server maps to a URL.
	 *
	 * @var string
	 */
	public string $configured;

	/**
	 * The canonical path: the configured one with every symbolic link, double slash and
	 * trailing slash resolved, or the configured one where it is not absolute or has dot
	 * segments, which ensure() refuses. Every file of the plugin lies below it.
	 *
	 * @var string
	 */
	public string $path;

	/**
	 * Uses a directory.
	 *
	 * @param string $path Absolute path without trailing slash.
	 */
	public function __construct( string $path ) {
		$this->configured = $path;
		$this->path       = self::canonical( $path );
	}

	/**
	 * Resolves a path that may not exist yet: its longest existing part by realpath(), and
	 * the parts that do not exist yet appended as they are written. They cannot be links, so
	 * the directories that ensure() creates there have this path.
	 *
	 * @param string $path Configured path.
	 * @return string Canonical path, or the path itself if it is not absolute and clean.
	 */
	private static function canonical( string $path ): string {
		if ( ! self::clean( $path ) ) {
			return $path;
		}
		$missing = '';
		// The whole cache: a parent that another process replaced with a link would keep its old
		// real path otherwise (Files::real_path()); realpath() below goes up from there.
		clearstatcache( true );
		for ( $existing = $path; ; $existing = dirname( $existing ) ) {
			// An ancestor outside open_basedir cannot be resolved, and PHP warns about it.
			$real = @realpath( $existing ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A host's open_basedir may hide the ancestors of the directory.
			if ( false !== $real ) {
				return '' === $missing ? $real : rtrim( $real, '/' . DIRECTORY_SEPARATOR ) . $missing;
			}
			if ( dirname( $existing ) === $existing ) {
				return $path;
			}
			$missing = '/' . basename( $existing ) . $missing;
		}
	}

	/**
	 * Whether a path is written as an absolute path without NUL bytes and dot segments.
	 *
	 * @param string $path Path as configured.
	 * @return bool True if it can name a directory without depending on the current one.
	 */
	private static function clean( string $path ): bool {
		$path = str_replace( DIRECTORY_SEPARATOR, '/', $path );
		if ( '' === $path || str_contains( $path, "\0" ) || 1 === preg_match( '~(?:^|/)[.]{1,2}(?:/|$)~', $path ) ) {
			return false;
		}
		return str_starts_with( $path, '/' ) || ( '\\' === DIRECTORY_SEPARATOR && 1 === preg_match( '~^[A-Za-z]:/~', $path ) );
	}

	/**
	 * Chooses the location: the constant if defined, otherwise wp-content, otherwise uploads.
	 *
	 * @param string|null $configured  BACKUPS_FOR_RESTIC_PRIVATE_DIR, if defined.
	 * @param string      $content_dir WP_CONTENT_DIR.
	 * @param string      $uploads_dir Base directory of uploads.
	 * @return self Directory.
	 */
	public static function locate( ?string $configured, string $content_dir, string $uploads_dir ): self {
		if ( null !== $configured && '' !== trim( $configured ) ) {
			return new self( rtrim( $configured, '/' ) );
		}
		$preferred = rtrim( $content_dir, '/' ) . '/' . self::NAME;
		if ( is_dir( $preferred ) || is_writable( $content_dir ) ) {
			return new self( $preferred );
		}
		return new self( rtrim( $uploads_dir, '/' ) . '/' . self::NAME );
	}

	/**
	 * Creates the directory, its deny files and subdirectories. Safe to call on every request.
	 * restores/ and every staging directory in it get the deny files and the index.php of the
	 * root as well: where a web server ignores the deny files and lists directories, the
	 * index.php keeps it from listing the job IDs and the staged names.
	 *
	 * @throws StorageFailed If the directory cannot be created.
	 */
	public function ensure(): void {
		$umask = umask( 0077 );
		try {
			$this->claim();
			$this->make_directory( $this->path );
			$this->protect( $this->path );
			foreach ( self::SUBDIRECTORIES as $name ) {
				if ( is_link( $this->subdirectory( $name ) ) ) {
					StorageFailed::raise( 'A private subdirectory is a symbolic link.', [ 'file' => $name ] );
				}
				$this->make_directory( $this->path . '/' . $name );
			}
			$this->protect( $this->subdirectory( 'restores' ) );
			$this->protect_staging();
		} finally {
			umask( $umask );
		}
	}

	/**
	 * Gives a directory the deny files and the index.php of the root, where they are missing.
	 * A restore job calls it for the staging directory it has just created.
	 *
	 * @param string $directory A directory inside the private directory.
	 * @throws StorageFailed If a file cannot be written.
	 */
	public function protect( string $directory ): void {
		foreach ( [
			'.htaccess'  => self::HTACCESS,
			'web.config' => self::WEB_CONFIG,
			'index.php'  => self::INDEX,
		] as $name => $content ) {
			if ( ! is_file( $directory . '/' . $name ) ) {
				Files::write_atomic( $directory . '/' . $name, $content );
			}
		}
	}

	/**
	 * Protects every staging directory in restores/ that lacks the deny files, such as one
	 * staged before this was done. Nothing here may stop the request: a directory that a
	 * removal renames or deletes at the same moment is passed over, and so are links and the
	 * names that start with a dot, among them those set aside for removal.
	 */
	private function protect_staging(): void {
		$restores = $this->subdirectory( 'restores' );
		$entries  = scandir( $restores );
		foreach ( false === $entries ? [] : $entries as $name ) {
			$directory = $restores . '/' . $name;
			if ( str_starts_with( $name, '.' ) || is_link( $directory ) || ! is_dir( $directory ) ) {
				continue;
			}
			try {
				$this->protect( $directory );
			} catch ( StorageFailed ) {
				continue;
			}
		}
	}

	/**
	 * Claims an empty directory or recognizes an installation from before the marker existed.
	 * Check before chmod or creating protection files: a mistaken configuration must never
	 * change the site's root or turn a shared cache into this plugin's uninstall target.
	 *
	 * @throws StorageFailed If the configured location is unsuitable.
	 */
	private function claim(): void {
		if ( ! $this->dedicated_path() ) {
			throw new StorageFailed( 'A dedicated private directory is required.' );
		}
		if ( ! is_dir( $this->path ) ) {
			$this->make_directory( $this->path );
		}
		if ( $this->marked() ) {
			return;
		}
		$entries = scandir( $this->path );
		if ( [ '.', '..' ] !== $entries && ! $this->legacy_directory() && ! $this->marked() ) {
			throw new StorageFailed( 'Choose an empty directory for private backup files.' );
		}
		// Empty marker, visible in one operation. A concurrent initializer may have created it.
		$marker = $this->path . '/' . self::OWNER;
		// The exclusive open also refuses dangling symlinks and a concurrently created marker.
		$handle = @fopen( $marker, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A concurrent initializer may own this marker.
		if ( false !== $handle ) {
			fclose( $handle );
		}
		if ( ! $this->marked() ) {
			throw new StorageFailed( 'The private directory could not be marked as owned.' );
		}
	}

	/**
	 * Rejects relative paths, dot segments, filesystem roots and aliases of roots before
	 * creating directories, changing their permissions or cleaning an installation. The
	 * spelling is checked as configured, the roots as configured and as resolved.
	 *
	 * @return bool Whether this path can name a dedicated directory.
	 */
	private function dedicated_path(): bool {
		if ( ! self::clean( $this->configured ) ) {
			return false;
		}
		$real = Files::real_path( $this->path );
		return dirname( $this->configured ) !== $this->configured && dirname( $this->path ) !== $this->path && ( false === $real || dirname( $real ) !== $real );
	}

	/**
	 * Whether this installation has recorded ownership.
	 *
	 * @phpstan-impure Other requests can claim this directory between checks.
	 * @return bool True for a regular marker.
	 */
	private function marked(): bool {
		$marker = $this->path . '/' . self::OWNER;
		clearstatcache( true, $marker );
		return ! is_link( $marker ) && is_file( $marker ) && 0 === filesize( $marker );
	}

	/**
	 * Recognizes the previous directory layout by its plugin-specific protection file and
	 * working directories. Unrelated directories may also contain jobs/ or cache/.
	 *
	 * @return bool Whether a previous installation initialized the directory.
	 */
	private function legacy_directory(): bool {
		return is_dir( $this->subdirectory( 'jobs' ) ) && is_dir( $this->subdirectory( 'probe' ) )
			&& ( $this->matches( '.htaccess', self::HTACCESS ) || $this->matches( 'web.config', self::WEB_CONFIG ) );
	}

	/**
	 * Checks a small file for the exact content written by this plugin.
	 *
	 * @param string $name    File name.
	 * @param string $content Expected bytes.
	 * @return bool Whether the file is ours.
	 */
	private function matches( string $name, string $content ): bool {
		$file = $this->path . '/' . $name;
		return ! is_link( $file ) && is_file( $file ) && is_readable( $file ) && strlen( $content ) === filesize( $file ) && $content === file_get_contents( $file );
	}

	/**
	 * Absolute path of a subdirectory.
	 *
	 * @param string $name One of SUBDIRECTORIES.
	 * @return string Path.
	 */
	public function subdirectory( string $name ): string {
		return $this->path . '/' . $name;
	}

	/**
	 * Whether the directory lies inside another one, such as the web root. A web server that
	 * follows links serves it under the root that its configured path names, too.
	 *
	 * @param string $root Absolute path.
	 * @return bool True if inside or equal.
	 */
	public function is_inside( string $root ): bool {
		$real_path = Files::real_path( $this->path );
		$real_root = Files::real_path( $root );
		return str_starts_with( $this->configured . '/', rtrim( $root, '/' ) . '/' )
			|| str_starts_with( $this->path . '/', rtrim( $root, '/' ) . '/' )
			|| ( false !== $real_path && false !== $real_root && str_starts_with( $real_path . DIRECTORY_SEPARATOR, rtrim( $real_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) );
	}

	/**
	 * Writes a probe file with random content. The Doctor requests its URL; if the content
	 * comes back, the directory is exposed.
	 *
	 * @param RandomSource $random Randomness for name and content.
	 * @return array{file: string, token: string} Absolute path and expected content.
	 * @throws StorageFailed If the file cannot be written.
	 */
	public function write_probe( RandomSource $random ): array {
		$this->ensure();
		$token = bin2hex( $random->bytes( 16 ) );
		$file  = $this->subdirectory( 'probe' ) . '/' . bin2hex( $random->bytes( 8 ) ) . '.txt';
		Files::write_atomic( $file, $token );
		return [
			'file'  => $file,
			'token' => $token,
		];
	}

	/**
	 * The CA certificate that an administrator uploaded for a server with a certificate of its
	 * own authority (ca.pem). Whoever asks expects it to be there: restic cannot reach such a
	 * server without it.
	 *
	 * @return string PEM text.
	 * @throws StorageFailed With the code ca_certificate_missing if the file is missing, unreadable or empty.
	 */
	public function ca_certificate(): string {
		$file = $this->path . '/ca.pem';
		$pem  = is_file( $file ) && is_readable( $file ) ? file_get_contents( $file ) : false;
		if ( false === $pem || '' === trim( $pem ) ) {
			StorageFailed::raise( 'The CA certificate of the repository server is missing from the private directory.', [ 'code' => 'ca_certificate_missing' ] );
		}
		return trim( $pem );
	}

	/**
	 * Checks the installation marker or its previous protection files without claiming a path.
	 *
	 * @return bool Whether the plugin owns its working files here.
	 */
	public function owns_contents(): bool {
		return $this->dedicated_path() && is_dir( $this->path ) && ( $this->marked() || $this->legacy_directory() );
	}

	/**
	 * Deletes everything the plugin put into the directory, then the directory if it is empty.
	 * Only known names are touched, so a directory chosen with BACKUPS_FOR_RESTIC_PRIVATE_DIR that
	 * also holds other files keeps them.
	 */
	public function remove_contents(): void {
		if ( ! $this->owns_contents() ) {
			return;
		}
		foreach ( [ ...self::SUBDIRECTORIES, 'spool' ] as $name ) {
			Files::remove_tree( $this->path . '/' . $name );
		}
		foreach ( [
			'.htaccess'  => self::HTACCESS,
			'web.config' => self::WEB_CONFIG,
			'index.php'  => self::INDEX,
		] as $name => $content ) {
			if ( $this->matches( $name, $content ) ) {
				unlink( $this->path . '/' . $name );
			}
		}
		foreach ( [ 'runner.lock', 'state.lock', 'notify.lock', 'staging.lock', 'ca.pem', self::OWNER ] as $name ) {
			if ( is_file( $this->path . '/' . $name ) ) {
				unlink( $this->path . '/' . $name );
			}
		}
		$entries = is_dir( $this->path ) ? scandir( $this->path ) : false;
		// A directory that the configuration names through a link of its own stays, as the link does.
		if ( [ '.', '..' ] === $entries && ! is_link( $this->configured ) && ! is_link( $this->path ) ) {
			rmdir( $this->path );
		}
	}

	/**
	 * Free disk space where the directory lives.
	 *
	 * @return int|null Bytes, or null if the host does not tell.
	 */
	public function free_space(): ?int {
		$free = function_exists( 'disk_free_space' ) ? disk_free_space( $this->path ) : false;
		return false === $free ? null : (int) $free;
	}

	/**
	 * Creates one directory with owner-only permissions.
	 *
	 * @param string $directory Path.
	 * @throws StorageFailed If it cannot be created.
	 */
	private function make_directory( string $directory ): void {
		if ( ! is_dir( $directory ) && ! @mkdir( $directory, 0700, true ) && ! is_dir( $directory ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An occupied or unwritable filesystem is reported below.
			StorageFailed::raise( 'The private directory could not be created.', [ 'path' => $directory ] );
		}
		if ( ! @chmod( $directory, 0700 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The exception reports a read-only directory without printing its private path.
			StorageFailed::raise( 'The private directory could not be made owner-only.', [ 'path' => $directory ] );
		}
	}
}
