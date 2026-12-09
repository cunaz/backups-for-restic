<?php
/**
 * Continuous WordPress maintenance mode during a live file job.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Storage\Files;
use BackupsForRestic\WordPress\FileMaintenanceGate;

defined( 'ABSPATH' ) || exit;

/** Publishes its marker exclusively and leaves another updater's marker untouched. */
final readonly class FileMaintenance {

	/** Readable by every PHP process of the site, as core's own marker is. */
	private const int MODE = 0644;

	/** Largest marker the job publishes and later removes. */
	private const int MAX_BYTES = 8192;

	/** Longest wait in a request for OPcache to notice a marker that it would not drop. */
	private const int MAX_STALE_SECONDS = 5;

	/**
	 * The current Unix time in whole seconds, as the maintenance gate of a request that boots now
	 * compares it with the marker's.
	 *
	 * @var \Closure():int
	 */
	private \Closure $clock;

	/**
	 * Names the live WordPress root.
	 *
	 * @param string                $root WordPress installation directory.
	 * @param string                $plugin Plugin basename.
	 * @param string                $api Namespace URL of this installation.
	 * @param string                $admin Admin page URL.
	 * @param (\Closure():int)|null $clock Current time; time() unless a test sets one.
	 */
	public function __construct( private string $root, private string $plugin = 'backups-for-restic/backups-for-restic.php', private string $api = '', private string $admin = '', ?\Closure $clock = null ) {
		$this->clock = $clock ?? static fn (): int => time();
	}

	/**
	 * Takes or refreshes the same marker without an unprotected gap between ticks. Core
	 * recovers from an abandoned marker ten minutes after its last refresh.
	 *
	 * @param string $id Job ID.
	 * @param string $directory Private job directory.
	 * @param string $grant SHA-256 of the scoped control token, empty for CLI.
	 * @param int    $expiry Seconds after a renewal at which the marker stops holding the site in maintenance, at most core's ten minutes (FileMaintenanceGate::stamp()). The first tick renders it into the marker.
	 * @throws StorageFailed If the job cannot take or refresh maintenance, or this server could keep running an earlier marker.
	 */
	public function enter( string $id, string $directory, string $grant, int $expiry = FileMaintenanceGate::CORE_EXPIRY ): void {
		$this->require_directory( $id, $directory );
		if ( '' !== $grant && 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $grant ) ) {
			StorageFailed::raise( 'The maintenance control grant is invalid.', [ 'code' => 'maintenance_failed' ] );
		}
		$marker = $this->root . '/.maintenance';
		$temp   = $directory . '/maintenance.php';
		$proof  = $directory . '/maintenance.sha256';
		clearstatcache( true );
		if ( ! is_file( $temp ) ) {
			if ( file_exists( $marker ) || is_link( $marker ) ) {
				StorageFailed::raise( 'Another updater owns the maintenance marker.', [ 'code' => 'maintenance_busy' ] );
			}
			// The marker is rendered once, by the job's first tick. Later ticks boot under it,
			// without the theme and ordinary plugins, whose filters can change these URLs.
			$gate = dirname( __DIR__ ) . '/WordPress/FileMaintenanceGate.php';
			// Every value comes from the authorized job or site configuration. var_export
			// produces PHP string literals even when a path contains quote characters.
			// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generate quoted PHP literals for the core maintenance file.
			$args   = array_map( static fn ( string $value ): string => var_export( $value, true ), [ $id, $grant, $this->plugin, $this->api, $this->admin ] );
			$script = '<?php $upgrading = (float) filemtime(__FILE__); if (is_file(' . var_export( $gate, true ) . ')) { require_once ' . var_export( $gate, true ) . '; $upgrading = \BackupsForRestic\WordPress\FileMaintenanceGate::stamp(' . implode( ',', $args ) . ',(int) $upgrading' . ( FileMaintenanceGate::CORE_EXPIRY === $expiry ? '' : ',' . $expiry ) . '); }' . "\n";
			// phpcs:enable WordPress.PHP.DevelopmentFunctions.error_log_var_export
			Files::write_atomic( $proof, hash( 'sha256', $script ) );
			Files::write_atomic( $temp, $script );
		}
		$expected = is_file( $proof ) && ! is_link( $proof ) ? file_get_contents( $proof, false, null, 0, 65 ) : false;
		$ours     = is_file( $temp ) && ! is_link( $temp ) ? lstat( $temp ) : false;
		if ( ! is_string( $expected ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $expected ) || false === $ours || 0100000 !== ( $ours['mode'] & 0170000 ) || $ours['size'] >= self::MAX_BYTES || ! hash_equals( $expected, (string) hash_file( 'sha256', $temp ) ) ) {
			StorageFailed::raise( 'The private maintenance marker is unavailable.', [ 'code' => 'maintenance_failed' ] );
		}
		// Core reads the marker in every request, also in PHP processes of other system
		// users, and writes its own marker readable for all of them. This one holds no
		// secret: the grant is a hash. It is the same inode as the private copy, which the
		// owner-only job directory keeps out of reach.
		if ( self::MODE !== ( $ours['mode'] & 0777 ) && ! chmod( $temp, self::MODE ) ) {
			StorageFailed::raise( 'The maintenance marker could not be made readable.', [ 'code' => 'maintenance_failed' ] );
		}
		$linked = false;
		if ( ! file_exists( $marker ) && ! is_link( $marker ) ) {
			if ( ! function_exists( 'link' ) || ! link( $temp, $marker ) ) {
				StorageFailed::raise( 'Maintenance requires writable WordPress and private storage on the same filesystem.', [ 'code' => 'maintenance_failed' ] );
			}
			$linked = true;
		}
		clearstatcache( true );
		$active = is_file( $marker ) && ! is_link( $marker ) ? lstat( $marker ) : false;
		if ( false === $active || $ours['dev'] !== $active['dev'] || $ours['ino'] !== $active['ino'] || ! touch( $temp ) ) {
			StorageFailed::raise( 'The active WordPress maintenance marker has changed.', [ 'code' => 'maintenance_failed' ] );
		}
		self::refresh( $marker, $linked );
	}

	/**
	 * Whether this job's marker holds the site in maintenance now, as the maintenance gate finds
	 * it for a request that boots now (FileMaintenanceGate::stamp()): the active marker is this
	 * job's own, and its last renewal is less than the expiry ago. This says nothing of the time
	 * before the last renewal; renews() does, for a renewal that follows it.
	 *
	 * @param string $id Job ID.
	 * @param string $directory Private job directory.
	 * @param int    $expiry Seconds after a renewal at which the marker stops holding the site, as rendered into it.
	 * @return bool Whether the marker holds the site; false once it expired or was removed.
	 * @throws StorageFailed If the job identity or root is invalid, or, with the code maintenance_failed, another marker took the place of this job's or it was changed in place.
	 */
	public function holds( string $id, string $directory, int $expiry ): bool {
		$renewed = $this->renewed( $id, $directory );
		return null !== $renewed && ( $this->clock )() - $renewed < self::window( $expiry );
	}

	/**
	 * Renews this job's marker where it still holds the site, in one step with the look at it: it
	 * reads the time of the last renewal, renews the marker, reads the clock again, and answers
	 * that the marker held only where that second reading is still within the expiry of the time
	 * read first. Where the process was held up between the look and the renewal for longer than
	 * the expiry, the marker lapsed meanwhile and requests may have booted with every plugin: the
	 * renewal that came too late shows in the same call, and no later look can mistake the renewed
	 * marker for one that held. A marker that has lapsed already is not renewed. The renewal
	 * touches the private name, which renews the public marker only while that is the same file:
	 * where the marker went between the look and the renewal, the call looks again after it and
	 * answers false, and where another marker took its place or it was changed in place, it
	 * raises, as the first look does. Until 2026-12-07 it answered true there. No look closes
	 * what follows the last one: a marker removed right after it leaves the site up while the
	 * caller goes on as in maintenance, until its next renewal looks; under the write barrier
	 * right before the RENAME of a database exchange, a request that boots then waits for the
	 * barrier and reads the generation that the RENAME brings live (TableExchange::run()). Where
	 * the call answers true, the marker held the site from its last renewal until this one, and
	 * from the entry on where each renewal since was made by this call.
	 *
	 * @param string $id Job ID.
	 * @param string $directory Private job directory.
	 * @param int    $expiry Seconds after a renewal at which the marker stops holding the site, as rendered into it.
	 * @return bool Whether the marker held the site without a gap until this renewal.
	 * @throws StorageFailed If the job identity or root is invalid, or, with the code maintenance_failed, another marker took the place of this job's, it was changed in place, or it could not be renewed.
	 */
	public function renews( string $id, string $directory, int $expiry ): bool {
		$renewed = $this->renewed( $id, $directory );
		$window  = self::window( $expiry );
		if ( null === $renewed || ( $this->clock )() - $renewed >= $window ) {
			return false;
		}
		if ( ! touch( $directory . '/maintenance.php' ) ) {
			StorageFailed::raise( 'The maintenance marker could not be renewed.', [ 'code' => 'maintenance_failed' ] );
		}
		return null !== $this->renewed( $id, $directory ) && ( $this->clock )() - $renewed < $window;
	}

	/**
	 * The time of the last renewal of this job's marker, where it is the active one: the same file
	 * as the job's private marker, with the bytes that the job rendered into it, as its proof
	 * (maintenance.sha256) has them, under MAX_BYTES, as enter() and release() take them. A marker
	 * edited in place, as `echo > .maintenance` edits it, keeps the inode and gets a fresh time,
	 * while WordPress runs what was written into it and may no longer hold the site: it is not
	 * the job's maintenance. Until 2026-12-07 its time was taken for a renewal of the job's. The
	 * bytes are read and hashed at each look, about once a second while an attempt of a database
	 * exchange waits for earlier requests (SessionDrain::wait()): a read of the marker, about half
	 * a kilobyte, and of its proof, and one SHA-256, which take microseconds.
	 *
	 * @param string $id Job ID.
	 * @param string $directory Private job directory.
	 * @return int|null Unix time in whole seconds, or null where the marker is gone.
	 * @throws StorageFailed If the job identity or root is invalid, or, with the code maintenance_failed, another marker took the place of this job's or it was changed in place.
	 */
	private function renewed( string $id, string $directory ): ?int {
		$this->require_directory( $id, $directory );
		$temp   = $directory . '/maintenance.php';
		$marker = $this->root . '/.maintenance';
		clearstatcache( true );
		$ours = is_file( $temp ) && ! is_link( $temp ) ? lstat( $temp ) : false;
		if ( false === $ours || ( ! file_exists( $marker ) && ! is_link( $marker ) ) ) {
			return null;
		}
		$active = is_file( $marker ) && ! is_link( $marker ) ? lstat( $marker ) : false;
		if ( false === $active || $ours['dev'] !== $active['dev'] || $ours['ino'] !== $active['ino'] ) {
			StorageFailed::raise( 'The active WordPress maintenance marker has changed.', [ 'code' => 'maintenance_failed' ] );
		}
		$proof    = $directory . '/maintenance.sha256';
		$expected = is_file( $proof ) && ! is_link( $proof ) ? file_get_contents( $proof, false, null, 0, 65 ) : false;
		if ( ! is_string( $expected ) || $ours['size'] >= self::MAX_BYTES || ! hash_equals( $expected, (string) hash_file( 'sha256', $temp ) ) ) {
			StorageFailed::raise( 'The active WordPress maintenance marker has changed.', [ 'code' => 'maintenance_failed' ] );
		}
		return $active['mtime'];
	}

	/**
	 * Seconds after a renewal at which a marker stops holding the site, as the gate takes them.
	 *
	 * @param int $expiry Expiry rendered into the marker.
	 * @return int Seconds.
	 */
	private static function window( int $expiry ): int {
		return max( 1, min( FileMaintenanceGate::CORE_EXPIRY, $expiry ) );
	}

	/**
	 * Clears only the inode hard-linked to this job's private marker. A killed worker
	 * leaves its private name intact for a later tick, including cancellation cleanup.
	 *
	 * @param string $id Job identifier.
	 * @param string $directory Private job directory.
	 * @throws StorageFailed If an owned maintenance marker cannot be removed.
	 */
	public function release( string $id, string $directory ): void {
		$this->require_directory( $id, $directory );
		$temp   = $directory . '/maintenance.php';
		$marker = $this->root . '/.maintenance';
		clearstatcache( true );
		if ( ! is_file( $temp ) || is_link( $temp ) ) {
			return;
		}
		$ours      = lstat( $temp );
		$proof     = $directory . '/maintenance.sha256';
		$expected  = is_file( $proof ) && ! is_link( $proof ) ? file_get_contents( $proof, false, null, 0, 65 ) : false;
		$unchanged = is_string( $expected ) && false !== $ours && $ours['size'] < self::MAX_BYTES && hash_equals( $expected, (string) hash_file( 'sha256', $temp ) );
		$active    = is_file( $marker ) && ! is_link( $marker ) ? lstat( $marker ) : false;
		if ( $unchanged && false !== $active && $ours['dev'] === $active['dev'] && $ours['ino'] === $active['ino'] ) {
			// OPcache finds a cached script only while its file exists. A refusal does not keep
			// the site in maintenance: the next marker is checked when it is published.
			if ( null !== self::opcode_cache() ) {
				self::invalidate( $marker );
			}
			if ( ! unlink( $marker ) ) {
				StorageFailed::raise( 'The site could not leave maintenance mode.', [ 'code' => 'maintenance_stuck' ] );
			}
		}
		if ( ! unlink( $temp ) ) {
			throw new StorageFailed( 'The private maintenance marker could not be removed.' );
		}
	}

	/**
	 * Makes this server's opcode cache run the marker just verified. Every job publishes its
	 * marker under the same name, so the cache can still hold an earlier job's marker, or
	 * core's own from a past update, whose old time ends maintenance while files change. A
	 * command-line process checks only its own cache, which says nothing about the web
	 * server's.
	 *
	 * @param string $marker Live marker path.
	 * @param bool   $linked Whether this call published the marker.
	 * @throws StorageFailed If OPcache refused and could keep running an earlier marker.
	 */
	private static function refresh( string $marker, bool $linked ): void {
		$cache = self::opcode_cache();
		if ( null === $cache || self::invalidate( $marker ) ) {
			return;
		}
		// opcache.restrict_api refused the call. Without timestamp checks the server runs the
		// compiled earlier marker for as long as it runs.
		$wait = $cache['revalidate'] + 1;
		if ( ! $cache['validate'] || $wait > self::MAX_STALE_SECONDS ) {
			StorageFailed::raise( 'OPcache refused to invalidate the maintenance marker and could keep running an earlier one.', [ 'code' => 'maintenance_opcache' ] );
		}
		if ( $linked ) {
			// OPcache compares the file's time again at most revalidate_freq seconds later. No
			// live change may start before every new request runs this marker.
			$until = microtime( true ) + $wait;
			while ( microtime( true ) < $until ) {
				usleep( 100000 );
			}
		}
	}

	/**
	 * Whether this process has an opcode cache, and how it notices a changed file. On the
	 * command line it has one only with opcache.enable_cli.
	 *
	 * @return array{validate: bool, revalidate: int}|null Timestamp checks and their interval in seconds, or null without a cache.
	 */
	private static function opcode_cache(): ?array {
		$on = static fn ( string $setting ): bool => filter_var( ini_get( $setting ), FILTER_VALIDATE_BOOLEAN );
		if ( ! function_exists( 'opcache_invalidate' ) || ! $on( 'opcache.enable' ) || ( in_array( php_sapi_name(), [ 'cli', 'phpdbg' ], true ) && ! $on( 'opcache.enable_cli' ) ) ) {
			return null;
		}
		return [
			'validate'   => $on( 'opcache.validate_timestamps' ),
			'revalidate' => max( 0, (int) ini_get( 'opcache.revalidate_freq' ) ),
		];
	}

	/**
	 * Drops a compiled marker from this server's OPcache.
	 *
	 * @param string $marker Live marker path.
	 * @return bool False if OPcache refused, as opcache.restrict_api does outside its path.
	 */
	private static function invalidate( string $marker ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The caller acts on the refusal that PHP also reports as a warning.
		return @opcache_invalidate( $marker, true );
	}

	/**
	 * Checks local paths before using a job-owned marker.
	 *
	 * @param string $id Job ID.
	 * @param string $directory Canonical job directory.
	 * @throws StorageFailed If the job or installation directory is ambiguous.
	 */
	private function require_directory( string $id, string $directory ): void {
		if ( 1 !== preg_match( JobStore::ID_PATTERN, $id ) || basename( $directory ) !== $id || Files::real_path( $directory ) !== $directory || Files::real_path( $this->root ) !== $this->root ) {
			throw new StorageFailed( 'The maintenance job identity or root is invalid.' );
		}
	}
}
